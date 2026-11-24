<?php

declare(strict_types=1);

namespace App\Hosting\Package;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Filters;
use App\Api\Op;
use App\Api\Page;
use App\Api\Plan;
use App\Api\ProblemException;
use App\Entity\ProjectPackage;
use App\Entity\StoreSource;
use App\Entity\User;
use App\Hosting\ConditionalReauth;
use App\Job\JobQueue;
use App\Notification\Delivery\UnsafeWebhookUrl;
use App\Notification\Delivery\UrlGuard;
use App\Security\Secrets;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Store sources (operators): where packages and software come from. https only, no internal addresses, credentials write-only. */
final class StoreSourceController extends ApiController
{
    private const SNAPSHOT = '/^[0-9]{8}T[0-9]{6}Z$/';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UrlGuard $urls,
        private readonly Secrets $secrets,
        private readonly ConditionalReauth $reauth,
        private readonly JobQueue $jobs,
    ) {
    }

    #[Op('GET', '/system/store/sources', 'listStoreSources', 'storesource.read')]
    public function list(Request $request): JsonResponse
    {
        $qb = Filters::apply($this->em->createQueryBuilder()->select('s')->from(StoreSource::class, 's'), $request, ['type' => 's.type']);
        if (is_string($enabled = $request->query->get('enabled'))) {
            $qb->andWhere('s.enabled = :enabled')->setParameter('enabled', filter_var($enabled, FILTER_VALIDATE_BOOLEAN));
        }

        return $this->json(Page::from($request)->query($qb, 's', ['s.name'], ['name' => 's.name', 'type' => 's.type', 'trust' => 's.trust'], 'name', static fn (StoreSource $s) => $s->toArray()));
    }

    #[Op('POST', '/system/store/sources', 'createStoreSource', 'storesource.manage')]
    public function create(Request $request): JsonResponse
    {
        $b = Body::from($request);
        $name = $b->string('name', 1, 80);
        $type = $this->enum($b->string('type'), StoreSource::KINDS, 'type');
        $trust = $this->enum($b->string('trust'), StoreSource::TRUST, 'trust');
        $fingerprint = $b->optionalString('signingKeyFingerprint', 8, 200);
        in_array($type, ['apt-snapshot', 'oci-registry'], true) && $fingerprint === null && throw ProblemException::invalid('signingKeyFingerprint', 'required for '.$type);
        $this->em->getRepository(StoreSource::class)->findOneBy(['name' => $name]) === null || throw ProblemException::conflict('storesource.exists');
        $credential = $b->optionalString('credential', 1, 1024);
        $source = new StoreSource($name, $type, $this->url($b->string('url', 1, 2048)), $trust, $b->optionalBool('enabled') ?? true, $credential === null ? null : $this->secrets->encrypt($credential), $fingerprint, $b->optionalString('suite', 1, 100), $this->snapshot($b->optionalString('snapshotDate')), $this->allowlist($b));
        $this->em->persist($source);
        $this->em->flush();

        return $this->json($source->toArray(), 201);
    }

    #[Op('GET', '/system/store/sources/{storeSourceId}', 'getStoreSource', 'storesource.read')]
    public function show(string $storeSourceId): JsonResponse
    {
        return $this->json($this->find($storeSourceId)->toArray());
    }

    #[Op('PATCH', '/system/store/sources/{storeSourceId}', 'updateStoreSource', 'storesource.manage')]
    public function update(string $storeSourceId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $source = $this->find($storeSourceId);
        $b = Body::from($request);
        foreach (['url', 'trust', 'credential', 'signingKeyFingerprint'] as $sensitive) {
            $b->has($sensitive) && $this->reauth->require($request, $user);
        }
        $name = $b->optionalString('name', 1, 80);
        $existing = $name === null ? null : $this->em->getRepository(StoreSource::class)->findOneBy(['name' => $name]);
        $existing === null || $existing->getId() === $source->getId() || throw ProblemException::conflict('storesource.exists');
        if ($b->has('credential')) {
            $credential = $b->optionalString('credential', 0, 1024) ?? '';
            $source->setCredential($credential === '' ? null : $this->secrets->encrypt($credential));
        }
        $trust = $b->optionalString('trust');
        $source->change(
            $name, $b->has('url') ? $this->url($b->string('url', 1, 2048)) : null, $trust === null ? null : $this->enum($trust, StoreSource::TRUST, 'trust'), $b->optionalBool('enabled'),
            $b->optionalString('signingKeyFingerprint', 8, 200), $b->optionalString('suite', 1, 100), $this->snapshot($b->optionalString('snapshotDate')), $b->has('allowlist') ? $this->allowlist($b) : null,
        );
        $this->em->flush();

        return $this->json($source->toArray());
    }

    #[Op('DELETE', '/system/store/sources/{storeSourceId}', 'deleteStoreSource', 'storesource.manage')]
    public function delete(string $storeSourceId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $source = $this->find($storeSourceId);
        $this->em->getRepository(ProjectPackage::class)->count(['sourceId' => $source->getId()]) > 0 && throw ProblemException::conflict('storesource.in_use');

        return $this->planOrJob(
            $request,
            new Plan('store.source.delete', [['plan.store_source_delete', ['name' => $source->getName()]]], true),
            fn () => $this->jobs->enqueue('store.source_delete', $user, $source->getName(), ['sourceId' => $source->getId()], null, ['type' => 'storesource', 'id' => $source->getId()]),
        );
    }

    #[Op('POST', '/system/store/sources/{storeSourceId}/sync', 'syncStoreSource', 'storesource.manage')]
    public function sync(string $storeSourceId, #[CurrentUser] User $user): JsonResponse
    {
        $source = $this->find($storeSourceId);
        $source->isEnabled() || throw ProblemException::conflict('storesource.disabled');

        return $this->accepted($this->jobs->enqueue('store.source_sync', $user, $source->getName(), ['sourceId' => $source->getId()], null, ['type' => 'storesource', 'id' => $source->getId()]));
    }

    private function find(string $id): StoreSource
    {
        return $this->em->find(StoreSource::class, $id) ?? throw ProblemException::notFound('storesource.not_found');
    }

    private function url(string $url): string
    {
        try {
            $this->urls->check($url);
        } catch (UnsafeWebhookUrl) {
            throw new ProblemException(422, 'storesource.url_forbidden');
        }

        return $url;
    }

    /** @param list<string> $allowed */
    private function enum(string $value, array $allowed, string $field): string
    {
        return in_array($value, $allowed, true) ? $value : throw ProblemException::invalid($field, 'one of: '.implode(', ', $allowed));
    }

    private function snapshot(?string $date): ?string
    {
        return $date === null || preg_match(self::SNAPSHOT, $date) === 1 ? $date : throw ProblemException::invalid('snapshotDate', 'YYYYMMDDTHHMMSSZ');
    }

    /** @return list<string> */
    private function allowlist(Body $b): array
    {
        return array_map(static fn ($e) => is_string($e) && $e !== '' && strlen($e) <= 214 ? $e : throw ProblemException::invalid('allowlist', 'package names'), $b->optionalList('allowlist', 0, 500) ?? []);
    }
}
