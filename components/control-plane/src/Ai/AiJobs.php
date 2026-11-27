<?php

declare(strict_types=1);

namespace App\Ai;

use App\Ai\Provider\ProviderClient;
use App\Ai\Provider\ProviderException;
use App\Ai\Runtime\AiRuntime;
use App\Ai\Runtime\AiRuntimeException;
use App\Entity\AiAssignment;
use App\Entity\AiKey;
use App\Entity\AiModel;
use App\Entity\AiProvider;
use App\Entity\Job;
use App\Job\JobAction;
use App\Job\JobFailure;
use Doctrine\ORM\EntityManagerInterface;

/** The jobs behind the confirmed KI actions: deleting providers, assignments and keys, loading and removing local Ollama models, runtime install/remove. All are idempotent. */
final readonly class AiJobs implements JobAction
{
    public function __construct(
        private EntityManagerInterface $em,
        private ProviderClient $client,
        private Entitlements $entitlements,
        private AiRuntime $runtime,
    ) {
    }

    public static function types(): array
    {
        return ['ai.provider_delete', 'ai.model_pull', 'ai.model_purge', 'ai.assignment_delete', 'ai.key_revoke', 'ai.runtime_install', 'ai.runtime_remove'];
    }

    public function run(Job $job): ?array
    {
        $p = $job->getPayload();

        return match ($job->getType()) {
            'ai.provider_delete' => $this->deleteProvider((string) $p['providerId']),
            'ai.model_pull' => $this->pull((string) $p['providerId'], (string) $p['model']),
            'ai.model_purge' => $this->purge((string) $p['modelId']),
            'ai.assignment_delete' => $this->remove(AiAssignment::class, (string) $p['assignmentId']),
            'ai.runtime_install' => $this->runtimeInstall(),
            'ai.runtime_remove' => $this->runtimeRemove(),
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
            $this->runtime->assertLocalReady($provider);
        } catch (\App\Api\ProblemException $e) {
            throw new JobFailure($e->errorCode);
        }
        try {
            // the local runtime is p-ai: nexusd opens the registry for the duration of the pull only (ADR-0026)
            AiRuntime::isLocal($provider) ? $this->runtime->pullModel($name) : $this->client->pull($provider, $name);
        } catch (ProviderException|AiRuntimeException $e) {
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
                $this->runtime->assertLocalReady($model->getProvider());
            } catch (\App\Api\ProblemException $e) {
                throw new JobFailure($e->errorCode);
            }
            try {
                AiRuntime::isLocal($model->getProvider()) ? $this->runtime->deleteModel($model->getModelId()) : $this->client->delete($model->getProvider(), $model->getModelId());
            } catch (ProviderException|AiRuntimeException $e) {
                throw new JobFailure($e->errorCode);
            }
            $this->em->remove($model);
            $this->em->flush();
        }

        return null;
    }

    private function runtimeInstall(): ?array
    {
        try {
            $this->runtime->install();
        } catch (AiRuntimeException $e) {
            throw new JobFailure($e->errorCode);
        }
        $this->ensureLocalProvider();

        return $this->runtime->view();
    }

    /**
     * Installing the local runtime also sets up its provider (operator wish: nobody should have to add "ollama without URL"
     * by hand). Idempotent: an existing local provider (ollama without URL) is kept as it is, also when an operator disabled it.
     */
    private function ensureLocalProvider(): void
    {
        foreach ($this->em->getRepository(AiProvider::class)->findBy(['type' => 'ollama']) as $p) {
            if (AiRuntime::isLocal($p)) {
                return;
            }
        }
        $name = 'Lokale KI (Ollama)';
        for ($i = 2; $this->em->getRepository(AiProvider::class)->findOneBy(['name' => $name]) !== null; ++$i) {
            $name = 'Lokale KI (Ollama) '.$i;
        }
        $this->em->persist(new AiProvider('ollama', $name, null, 'local', true));
        $this->em->flush();
    }

    private function runtimeRemove(): ?array
    {
        try {
            $this->runtime->remove();
        } catch (AiRuntimeException $e) {
            throw new JobFailure($e->errorCode);
        }

        return $this->runtime->view();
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
