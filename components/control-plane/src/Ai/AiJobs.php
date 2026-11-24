<?php

declare(strict_types=1);

namespace App\Ai;

use App\Ai\Provider\ProviderClient;
use App\Ai\Provider\ProviderException;
use App\Entity\AiAssignment;
use App\Entity\AiKey;
use App\Entity\AiModel;
use App\Entity\AiProvider;
use App\Entity\Job;
use App\Job\JobAction;
use App\Job\JobFailure;
use Doctrine\ORM\EntityManagerInterface;

/** The jobs behind the confirmed KI actions: deleting providers, assignments and keys, loading and removing local Ollama models. All are idempotent. */
final readonly class AiJobs implements JobAction
{
    public function __construct(private EntityManagerInterface $em, private ProviderClient $client, private Entitlements $entitlements)
    {
    }

    public static function types(): array
    {
        return ['ai.provider_delete', 'ai.model_pull', 'ai.model_purge', 'ai.assignment_delete', 'ai.key_revoke'];
    }

    public function run(Job $job): ?array
    {
        $p = $job->getPayload();

        return match ($job->getType()) {
            'ai.provider_delete' => $this->deleteProvider((string) $p['providerId']),
            'ai.model_pull' => $this->pull((string) $p['providerId'], (string) $p['model']),
            'ai.model_purge' => $this->purge((string) $p['modelId']),
            'ai.assignment_delete' => $this->remove(AiAssignment::class, (string) $p['assignmentId']),
            default => $this->revokeKey((string) $p['keyId']),
        };
    }

    public function failed(Job $job): void
    {
    }

    private function deleteProvider(string $id): ?array
    {
        $provider = $this->em->find(AiProvider::class, $id);
        if ($provider !== null) {
            $models = $this->em->getRepository(AiModel::class)->findBy(['provider' => $provider]);
            foreach ($models as $model) {
                $this->entitlements->assignmentCount($model) === 0 || throw new JobFailure('ai.model_assigned');
            }
            foreach ($models as $model) {
                $this->em->remove($model);
            }
            $this->em->remove($provider);
            $this->em->flush();
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function pull(string $providerId, string $name): array
    {
        $provider = $this->em->find(AiProvider::class, $providerId) ?? throw new JobFailure('aiprovider.not_found');
        try {
            $this->client->pull($provider, $name);
        } catch (ProviderException $e) {
            throw new JobFailure($e->errorCode);
        }
        $repo = $this->em->getRepository(AiModel::class);
        $model = $repo->findOneBy(['provider' => $provider, 'modelId' => $name]);
        if ($model === null) {
            $slug = strtolower($name);
            preg_match('/^[a-z0-9][a-z0-9._:-]{0,63}$/', $slug) === 1 || $slug = 'model-'.substr(bin2hex(random_bytes(4)), 0, 8);
            $repo->findOneBy(['slug' => $slug]) === null || $slug = substr($slug, 0, 55).'-'.substr($provider->getId(), -6);
            $this->em->persist($model = new AiModel($provider, $name, strtolower($slug), mb_substr($name, 0, 80), ['chat']));
            $this->em->flush();
        }

        return ['modelId' => $model->getId()];
    }

    private function purge(string $id): ?array
    {
        $model = $this->em->find(AiModel::class, $id);
        if ($model !== null) {
            $this->entitlements->assignmentCount($model) === 0 || throw new JobFailure('ai.model_assigned');
            try {
                $this->client->delete($model->getProvider(), $model->getModelId());
            } catch (ProviderException $e) {
                throw new JobFailure($e->errorCode);
            }
            $this->em->remove($model);
            $this->em->flush();
        }

        return null;
    }

    /** @param class-string $class */
    private function remove(string $class, string $id): ?array
    {
        $entity = $this->em->find($class, $id);
        if ($entity !== null) {
            $this->em->remove($entity);
            $this->em->flush();
        }

        return null;
    }

    private function revokeKey(string $id): ?array
    {
        $key = $this->em->find(AiKey::class, $id);
        if ($key !== null) {
            $key->revoke();
            $this->em->flush();
        }

        return null;
    }
}
