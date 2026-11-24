<?php

declare(strict_types=1);

namespace App\Integration\ServiceAccount;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Page;
use App\Api\Plan;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\Integration;
use App\Entity\ServiceAccount;
use App\Entity\ServiceAccountToken;
use App\Entity\User;
use App\Event\Events;
use App\Job\JobQueue;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Service accounts and their tokens (contracts/integrations.md, section 9). Operators only; the secret of a token is shown once. */
final class ServiceAccountController extends ApiController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ServiceAccounts $accounts,
        private readonly JobQueue $jobs,
        private readonly Audit $audit,
        private readonly Events $events,
    ) {
    }

    #[Op('GET', '/system/service-accounts', 'listServiceAccounts', 'serviceaccount.read')]
    public function list(Request $request): JsonResponse
    {
        $qb = $this->em->createQueryBuilder()->select('s')->from(ServiceAccount::class, 's');

        return $this->json(Page::from($request)->query($qb, 's', ['s.name', 's.description'], ['name' => 's.name', 'createdAt' => 's.createdAt', 'lastUsedAt' => 's.lastUsedAt'], 'name', $this->accounts->view(...)));
    }

    #[Op('POST', '/system/service-accounts', 'createServiceAccount', 'serviceaccount.manage')]
    public function create(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $d = $this->accounts->validate(Body::from($request)->all(), $user);
        $this->integrationExists($d['integrationId']);
        $sa = new ServiceAccount($d['name'], $d['description'], $d['integrationId'], $d['capabilities'], $d['scope'], $d['ipAllowlist'], $d['tokenTtlMax'], $d['rateLimitPerMinute'], $d['enabled'], $user->getId(), $user->getEmail());
        $this->em->persist($sa);
        $this->em->flush();
        $this->audit->record($user->getEmail(), 'service_account.created', $sa->id, ['name' => $sa->name, 'capabilities' => count($sa->capabilities), 'scope' => $sa->scope['level']]);

        return $this->json($this->accounts->view($sa), 201);
    }

    #[Op('GET', '/system/service-accounts/{serviceAccountId}', 'getServiceAccount', 'serviceaccount.read')]
    public function show(string $serviceAccountId): JsonResponse
    {
        return $this->json($this->accounts->view($this->find($serviceAccountId)));
    }

    #[Op('PUT', '/system/service-accounts/{serviceAccountId}', 'updateServiceAccount', 'serviceaccount.manage')]
    public function update(string $serviceAccountId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $sa = $this->find($serviceAccountId);
        $d = $this->accounts->validate(Body::from($request)->all(), $user);
        $this->integrationExists($d['integrationId']);
        $sa->name = $d['name'];
        $sa->description = $d['description'];
        $sa->integrationId = $d['integrationId'];
        $sa->capabilities = $d['capabilities'];
        $sa->scope = $d['scope'];
        $sa->ipAllowlist = $d['ipAllowlist'];
        $sa->tokenTtlMax = $d['tokenTtlMax'];
        $sa->rateLimitPerMinute = $d['rateLimitPerMinute'];
        $sa->enabled = $d['enabled']; // switching it off makes all its tokens useless at once (401 serviceaccount.disabled)
        $sa->updatedAt = new \DateTimeImmutable();
        $this->em->flush();
        $this->audit->record($user->getEmail(), 'service_account.updated', $sa->id, ['name' => $sa->name, 'enabled' => $sa->enabled, 'capabilities' => count($sa->capabilities), 'scope' => $sa->scope['level']]);

        return $this->json($this->accounts->view($sa));
    }

    #[Op('DELETE', '/system/service-accounts/{serviceAccountId}', 'deleteServiceAccount', 'serviceaccount.manage')]
    public function delete(string $serviceAccountId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $sa = $this->find($serviceAccountId);
        $active = $this->accounts->view($sa)['activeTokens'];

        return $this->planOrJob($request, new Plan('service_account.delete', [['plan.delete_service_account', ['name' => $sa->name]], ['plan.revoke_service_account_tokens', ['count' => $active]]], true), fn () => $this->jobs->enqueue('service_account.delete', $user, $sa->name, ['serviceAccountId' => $sa->id], null, ['type' => 'service_account', 'id' => $sa->id]));
    }

    #[Op('GET', '/system/service-accounts/{serviceAccountId}/tokens', 'listServiceAccountTokens', 'serviceaccount.read')]
    public function tokens(string $serviceAccountId, Request $request): JsonResponse
    {
        $sa = $this->find($serviceAccountId);
        $rows = $this->em->getRepository(ServiceAccountToken::class)->findBy(['serviceAccountId' => $sa->id], ['createdAt' => 'DESC']);

        return $this->json(Page::from($request)->slice(array_map($this->accounts->tokenView(...), $rows), static fn (array $t) => $t['name'].' '.$t['prefix']));
    }

    #[Op('POST', '/system/service-accounts/{serviceAccountId}/tokens', 'createServiceAccountToken', 'serviceaccount.manage')]
    public function createToken(string $serviceAccountId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $sa = $this->find($serviceAccountId);
        $b = Body::from($request);
        $days = $b->int('expiresInDays', 1, 90);
        $days <= $sa->tokenTtlMax || throw new ProblemException(422, 'token.max_ttl', ['maxDays' => $sa->tokenTtlMax]);
        $reminder = $b->optionalInt('rotationReminderDays', 1, 60);
        $issued = $this->accounts->issue($sa, $b->string('name', 1, 80), $days, $reminder);
        $this->audit->record($user->getEmail(), 'service_account.token.created', $issued['row']->id, ['service_account_id' => $sa->id, 'prefix' => $issued['row']->prefix, 'expires_in_days' => $days]);
        $this->events->publish('service_account.token_created', ['serviceAccount' => $sa->name, 'token' => $issued['row']->name], ['serviceAccountId' => $sa->id]);

        return $this->json($this->accounts->tokenView($issued['row']) + ['token' => $issued['token']], 201);
    }

    #[Op('DELETE', '/system/service-accounts/{serviceAccountId}/tokens/{serviceAccountTokenId}', 'revokeServiceAccountToken', 'serviceaccount.manage')]
    public function revokeToken(string $serviceAccountId, string $serviceAccountTokenId, #[CurrentUser] User $user): Response
    {
        $sa = $this->find($serviceAccountId);
        $token = $this->em->find(ServiceAccountToken::class, $serviceAccountTokenId);
        $token !== null && $token->serviceAccountId === $sa->id || throw ProblemException::notFound('serviceaccounttoken.not_found');
        if ($token->revokedAt === null) { // takes effect at once, no plan
            $token->revokedAt = new \DateTimeImmutable();
            $this->em->flush();
            $this->audit->record($user->getEmail(), 'service_account.token.revoked', $token->id, ['service_account_id' => $sa->id, 'prefix' => $token->prefix]);
            $this->events->publish('service_account.token_revoked', ['serviceAccount' => $sa->name, 'token' => $token->name], ['serviceAccountId' => $sa->id]);
        }

        return new Response(status: 204);
    }

    private function find(string $id): ServiceAccount
    {
        return $this->em->find(ServiceAccount::class, $id) ?? throw ProblemException::notFound('serviceaccount.not_found');
    }

    private function integrationExists(mixed $id): void
    {
        $id === null || is_string($id) && $this->em->find(Integration::class, $id) !== null || throw ProblemException::invalid('integrationId', 'ID of an integration');
    }
}
