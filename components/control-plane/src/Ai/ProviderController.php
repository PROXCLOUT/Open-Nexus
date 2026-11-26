<?php

declare(strict_types=1);

namespace App\Ai;

use App\Ai\Net\AiTargetGuard;
use App\Ai\Net\UnsafeTarget;
use App\Ai\Provider\ProviderClient;
use App\Ai\Provider\ProviderException;
use App\Ai\Runtime\AiRuntime;
use App\Api\ApiController;
use App\Api\Body;
use App\Api\Filters;
use App\Api\Op;
use App\Api\Page;
use App\Api\Plan;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\AiModel;
use App\Entity\AiProvider;
use App\Entity\User;
use App\Event\Events;
use App\Job\JobQueue;
use App\Security\Secrets;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** KI providers (operators): CRUD, connection check, loading local Ollama models. The API key is write-only and encrypted (`Secrets`). */
final class ProviderController extends ApiController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Secrets $secrets,
        private readonly ProviderClient $client,
        private readonly AiTargetGuard $guard,
        private readonly Entitlements $entitlements,
        private readonly JobQueue $jobs,
        private readonly Audit $audit,
        private readonly Events $events,
        private readonly AiRuntime $runtime,
    ) {
    }

    #[Op('GET', '/system/ai/providers', 'listAiProviders', 'ai.manage')]
    public function list(Request $request): JsonResponse
    {
        $qb = Filters::apply($this->em->createQueryBuilder()->select('p')->from(AiProvider::class, 'p'), $request, ['type' => 'p.type', 'location' => 'p.location']);

        return $this->json(Page::from($request)->query($qb, 'p', ['p.name'], ['name' => 'p.name', 'type' => 'p.type', 'status' => 'p.status'], 'name', $this->view(...)));
    }

    #[Op('POST', '/system/ai/providers', 'createAiProvider', 'ai.manage')]
    public function create(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $b = Body::from($request);
        $type = $b->string('type');
        in_array($type, AiProvider::TYPES, true) || throw ProblemException::invalid('type', 'one of: '.implode(', ', AiProvider::TYPES));
        $name = $b->string('name', 2, 60);
        $this->em->getRepository(AiProvider::class)->findOneBy(['name' => $name]) === null || throw ProblemException::conflict('ai.provider_exists');
        $location = $b->string('location');
        $baseUrl = $this->baseUrl($b, $type);
        $this->assertLocation($type, $location, $baseUrl);
        $key = $b->optionalString('apiKey', 1, 512);
        in_array($type, ['anthropic', 'openai'], true) && $key === null && throw ProblemException::invalid('apiKey', 'required');

        $provider = new AiProvider($type, $name, $baseUrl, $location, $b->optionalBool('enabled') ?? false, $key === null ? null : $this->secrets->encrypt($key));
        $this->em->persist($provider);
        $this->em->flush();
        $this->audit->record($user->getEmail(), 'ai.provider_created', $provider->getId(), ['type' => $type, 'name' => $name, 'location' => $location]);

        return $this->json($this->view($provider), 201);
    }

    #[Op('GET', '/system/ai/providers/{providerId}', 'getAiProvider', 'ai.manage')]
    public function show(string $providerId): JsonResponse
    {
        return $this->json($this->view($this->find($providerId)));
    }

    #[Op('PATCH', '/system/ai/providers/{providerId}', 'updateAiProvider', 'ai.manage')]
    public function update(string $providerId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $provider = $this->find($providerId);
        $b = Body::from($request);
        $b->has('type') && $b->string('type') !== $provider->getType() && throw ProblemException::invalid('type', 'immutable');
        $name = $b->optionalString('name', 2, 60) ?? $provider->getName();
        $same = $this->em->getRepository(AiProvider::class)->findOneBy(['name' => $name]);
        $same === null || $same->getId() === $provider->getId() || throw ProblemException::conflict('ai.provider_exists');
        $baseUrl = $b->has('baseUrl') ? $this->baseUrl($b, $provider->getType()) : $provider->getBaseUrl();
        $location = $b->optionalString('location') ?? $provider->getLocation();
        $this->assertLocation($provider->getType(), $location, $baseUrl);
        if ($b->has('apiKey')) {
            $provider->setApiKey($this->secrets->encrypt($b->string('apiKey', 1, 512)));
        }
        $provider->change($name, $baseUrl, $location, $b->optionalBool('enabled') ?? $provider->isEnabled());
        $this->em->flush();
        $this->audit->record($user->getEmail(), 'ai.provider_updated', $provider->getId(), ['name' => $name, 'location' => $location, 'enabled' => $provider->isEnabled(), 'key_replaced' => $b->has('apiKey')]);

        return $this->json($this->view($provider));
    }

    #[Op('DELETE', '/system/ai/providers/{providerId}', 'deleteAiProvider', 'ai.manage')]
    public function delete(string $providerId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $provider = $this->find($providerId);
        foreach ($this->models($provider) as $model) {
            $this->entitlements->assignmentCount($model) === 0 || throw ProblemException::conflict('ai.model_assigned');
        }

        return $this->planOrJob(
            $request,
            new Plan('ai.provider.delete', [['plan.delete_ai_provider', ['name' => $provider->getName()]], ['plan.delete_ai_models', ['count' => count($this->models($provider))]]], true),
            fn () => $this->jobs->enqueue('ai.provider_delete', $user, $provider->getName(), ['providerId' => $provider->getId()], null, ['type' => 'ai_provider', 'id' => $provider->getId()]),
        );
    }

    #[Op('POST', '/system/ai/providers/{providerId}/check', 'checkAiProvider', 'ai.manage')]
    public function check(string $providerId): JsonResponse
    {
        $provider = $this->find($providerId);
        $started = hrtime(true);
        try {
            $models = $this->client->listModels($provider);
            $latency = (int) round((hrtime(true) - $started) / 1_000_000);
            $firstCheck = $provider->getStatus() === 'unknown';
            $provider->recordCheck('ok', null);
            $firstCheck && $provider->change($provider->getName(), $provider->getBaseUrl(), $provider->getLocation(), true); // enabled after the first successful check
            $this->em->flush();

            return $this->json(['ok' => true, 'status' => 'ok', 'latencyMs' => $latency, 'models' => $models, 'error' => null, 'checkedAt' => gmdate('Y-m-d\TH:i:s\Z')]);
        } catch (ProviderException $e) {
            $provider->recordCheck($e->status(), $e->errorCode);
            $this->em->flush();
            $this->events->publish('ai.provider_unreachable', ['provider' => $provider->getName(), 'code' => $e->errorCode], [], 'ai.provider_unreachable:'.$provider->getId().':'.date('YmdH'));

            return $this->json(['ok' => false, 'status' => $e->status(), 'latencyMs' => null, 'models' => [], 'error' => ['code' => $e->errorCode, 'params' => new \stdClass()], 'checkedAt' => gmdate('Y-m-d\TH:i:s\Z')]);
        }
    }

    #[Op('POST', '/system/ai/providers/{providerId}/pull', 'pullAiModel', 'ai.manage')]
    public function pull(string $providerId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $provider = $this->find($providerId);
        $provider->getType() === 'ollama' || throw new ProblemException(422, 'ai.provider_not_ollama');
        $this->runtime->assertLocalReady($provider);
        $model = Body::from($request)->string('model', 1, 200);
        preg_match('#^([a-z0-9][a-z0-9_-]{0,38}/)?[a-z0-9][a-z0-9._-]{0,62}(:[A-Za-z0-9][A-Za-z0-9._-]{0,62})?$#', $model) === 1 || throw ProblemException::invalid('model', 'model name');

        return $this->accepted($this->jobs->enqueue('ai.model_pull', $user, $model, ['providerId' => $provider->getId(), 'model' => $model], null, ['type' => 'ai_provider', 'id' => $provider->getId()]));
    }

    private function find(string $id): AiProvider
    {
        return $this->em->find(AiProvider::class, $id) ?? throw ProblemException::notFound('aiprovider.not_found');
    }

    /** @return list<AiModel> */
    private function models(AiProvider $provider): array
    {
        return $this->em->getRepository(AiModel::class)->findBy(['provider' => $provider]);
    }

    /** @return array<string, mixed> */
    private function view(AiProvider $provider): array
    {
        return $provider->toArray($this->em->getRepository(AiModel::class)->count(['provider' => $provider]));
    }

    /** `baseUrl` of the body, vetted by the SSRF guard (null: the default of the type) */
    private function baseUrl(Body $b, string $type): ?string
    {
        $url = $b->optionalString('baseUrl', 1, 2048);
        if ($url === null) {
            $type === 'openai-compatible' && throw ProblemException::invalid('baseUrl', 'required');

            return null;
        }
        try {
            return $this->guard->check($url)['url'];
        } catch (UnsafeTarget) {
            throw new ProblemException(422, 'ai.provider_url_forbidden');
        }
    }

    /** anthropic and openai are always external; ollama without its own URL is the AI cell (local) */
    private function assertLocation(string $type, string $location, ?string $baseUrl): void
    {
        in_array($location, AiProvider::LOCATIONS, true) || throw ProblemException::invalid('location', 'one of: '.implode(', ', AiProvider::LOCATIONS));
        if (in_array($type, ['anthropic', 'openai'], true) && $location !== 'external' || $type === 'ollama' && $baseUrl === null && $location !== 'local') {
            throw new ProblemException(422, 'ai.location_invalid');
        }
    }
}
