<?php

declare(strict_types=1);

namespace App\Ai;

use App\Ai\Runtime\AiRuntime;
use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Page;
use App\Api\Plan;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\AiModel;
use App\Entity\AiProvider;
use App\Entity\User;
use App\Job\JobQueue;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Registered KI models (operators): capabilities, enable/disable, prices; the registration is separate from the weights of local models. */
final class ModelController extends ApiController
{
    public const CAPABILITIES = ['chat', 'logs', 'embeddings'];
    private const SLUG = '/^[a-z0-9][a-z0-9._:-]{0,63}$/';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Entitlements $entitlements,
        private readonly JobQueue $jobs,
        private readonly Audit $audit,
        private readonly AiRuntime $runtime,
    ) {
    }

    #[Op('GET', '/system/ai/models', 'listAiModels', 'ai.manage')]
    public function list(Request $request): JsonResponse
    {
        $qb = $this->em->createQueryBuilder()->select('m')->from(AiModel::class, 'm')->join('m.provider', 'p');
        is_string($provider = $request->query->get('providerId')) && $qb->andWhere('p.id = :provider')->setParameter('provider', $provider);
        is_string($location = $request->query->get('location')) && $qb->andWhere('p.location = :location')->setParameter('location', $location);
        is_string($capability = $request->query->get('capability')) && $qb->andWhere('m.capabilities LIKE :capability')->setParameter('capability', '%"'.addcslashes($capability, '%_\\').'"%');

        return $this->json(Page::from($request)->query($qb, 'm', ['m.displayName', 'm.modelId', 'm.slug'], ['displayName' => 'm.displayName', 'modelId' => 'm.modelId', 'createdAt' => 'm.createdAt'], 'displayName', $this->view(...)));
    }

    #[Op('POST', '/system/ai/models', 'createAiModel', 'ai.manage')]
    public function create(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $b = Body::from($request);
        $provider = $this->em->find(AiProvider::class, $b->string('providerId', 1, 26)) ?? throw ProblemException::notFound('aiprovider.not_found');
        $modelId = $b->string('modelId', 1, 200);
        $slug = $this->slug($b->optionalString('slug', 1, 64) ?? strtolower($modelId));
        $this->em->getRepository(AiModel::class)->findOneBy(['slug' => $slug]) === null && $this->em->getRepository(AiModel::class)->findOneBy(['provider' => $provider, 'modelId' => $modelId]) === null || throw ProblemException::conflict('ai.model_exists');
        $model = new AiModel($provider, $modelId, $slug, $b->string('displayName', 1, 80), $this->capabilities($b, true), $b->optionalBool('enabled') ?? true, $this->price($b, 'priceInPerMTok'), $this->price($b, 'priceOutPerMTok'));
        $this->em->persist($model);
        $this->em->flush();
        $this->audit->record($user->getEmail(), 'ai.model_created', $model->getId(), ['model' => $slug, 'provider' => $provider->getName()]);

        return $this->json($this->view($model), 201);
    }

    #[Op('GET', '/system/ai/models/{aiModelId}', 'getAiModel', 'ai.manage')]
    public function show(string $aiModelId): JsonResponse
    {
        return $this->json($this->view($this->find($aiModelId)));
    }

    #[Op('PATCH', '/system/ai/models/{aiModelId}', 'updateAiModel', 'ai.manage')]
    public function update(string $aiModelId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $model = $this->find($aiModelId);
        $b = Body::from($request);
        $slug = $b->has('slug') ? $this->slug($b->string('slug', 1, 64)) : $model->getSlug();
        $same = $this->em->getRepository(AiModel::class)->findOneBy(['slug' => $slug]);
        $same === null || $same->getId() === $model->getId() || throw ProblemException::conflict('ai.model_exists');
        $model->change(
            $slug,
            $b->optionalString('displayName', 1, 80) ?? $model->getDisplayName(),
            $b->has('capabilities') ? $this->capabilities($b, false) : $model->getCapabilities(),
            $b->optionalBool('enabled') ?? $model->isEnabled(),
            $b->has('priceInPerMTok') ? $this->price($b, 'priceInPerMTok') : $model->getPriceIn(),
            $b->has('priceOutPerMTok') ? $this->price($b, 'priceOutPerMTok') : $model->getPriceOut(),
        );
        $this->em->flush();
        $this->audit->record($user->getEmail(), 'ai.model_updated', $model->getId(), ['model' => $slug, 'enabled' => $model->isEnabled()]);

        return $this->json($this->view($model));
    }

    #[Op('DELETE', '/system/ai/models/{aiModelId}', 'deleteAiModel', 'ai.manage')]
    public function delete(string $aiModelId, #[CurrentUser] User $user): JsonResponse
    {
        $model = $this->find($aiModelId);
        $this->entitlements->assignmentCount($model) === 0 || throw ProblemException::conflict('ai.model_assigned');
        $this->em->remove($model);
        $this->em->flush();
        $this->audit->record($user->getEmail(), 'ai.model_deleted', $aiModelId, ['model' => $model->getSlug()]);

        return new JsonResponse(null, 204);
    }

    #[Op('POST', '/system/ai/models/{aiModelId}/purge', 'purgeAiModel', 'ai.manage')]
    public function purge(string $aiModelId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $model = $this->find($aiModelId);
        $model->getProvider()->getType() === 'ollama' || throw new ProblemException(422, 'ai.provider_not_ollama');
        $this->runtime->assertLocalReady($model->getProvider());
        $this->entitlements->assignmentCount($model) === 0 || throw ProblemException::conflict('ai.model_assigned');

        return $this->planOrJob(
            $request,
            new Plan('ai.model.purge', [['plan.purge_ai_model', ['model' => $model->getDisplayName()]]], true),
            fn () => $this->jobs->enqueue('ai.model_purge', $user, $model->getSlug(), ['modelId' => $model->getId()], null, ['type' => 'ai_model', 'id' => $model->getId()]),
        );
    }

    private function find(string $id): AiModel
    {
        return $this->em->find(AiModel::class, $id) ?? throw ProblemException::notFound('aimodel.not_found');
    }

    /** @return array<string, mixed> */
    private function view(AiModel $model): array
    {
        return $model->toArray($this->entitlements->assignmentCount($model));
    }

    private function slug(string $slug): string
    {
        return preg_match(self::SLUG, $slug) === 1 ? $slug : throw ProblemException::invalid('slug', 'lower case letters, digits and . _ : -');
    }

    /** @return list<string> */
    private function capabilities(Body $b, bool $required): array
    {
        $list = $b->optionalList('capabilities', 1, 3) ?? ($required ? throw ProblemException::invalid('capabilities', 'required') : []);
        foreach ($list as $capability) {
            is_string($capability) && in_array($capability, self::CAPABILITIES, true) || throw ProblemException::invalid('capabilities', 'one of: '.implode(', ', self::CAPABILITIES));
        }

        return array_values(array_unique($list));
    }

    private function price(Body $b, string $key): ?float
    {
        $value = $b->all()[$key] ?? null;
        if ($value === null) {
            return null;
        }

        return (is_int($value) || is_float($value)) && $value >= 0 && $value <= 100000 ? (float) $value : throw ProblemException::invalid($key, 'number 0-100000');
    }
}
