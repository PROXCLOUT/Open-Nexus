<?php

declare(strict_types=1);

namespace App\Ai;

use App\Ai\Runtime\AiRuntime;
use App\Audit\Audit;
use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Plan;
use App\Api\ProblemException;
use App\Entity\User;
use App\Job\JobQueue;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Lokale KI-Runtime in der Plattformzelle p-ai (ADR-0026): Stand, Installieren/Limits anwenden und Entfernen (Settings `ai` hält Schalter und Limits). */
final class RuntimeController extends ApiController
{
    public function __construct(private readonly AiRuntime $runtime, private readonly JobQueue $jobs, private readonly Audit $audit)
    {
    }

    #[Op('GET', '/system/ai/runtime', 'getAiRuntime', 'ai.manage')]
    public function get(): JsonResponse
    {
        return $this->json($this->runtime->view());
    }

    #[Op('POST', '/system/ai/runtime', 'mutateAiRuntime', 'ai.manage')]
    public function mutate(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $action = Body::from($request)->string('action', 1, 16);
        in_array($action, ['install', 'remove'], true) || throw ProblemException::invalid('action', 'install or remove');

        if ($action === 'install') {
            $this->runtime->enabled() || throw ProblemException::conflict('ai.runtime_disabled');

            $this->audit->record($user->getEmail(), 'ai.runtime_install', 'p-ai', ['limits' => $this->runtime->limits()]);

            return $this->accepted($this->jobs->enqueue('ai.runtime_install', $user, 'local', [], null, ['type' => 'ai_runtime', 'id' => 'local']));
        }

        return $this->planOrJob(
            $request,
            new Plan('ai.runtime.remove', ['plan.stop_ai_runtime', 'plan.delete_ai_models'], true),
            function () use ($user) {
                $this->audit->record($user->getEmail(), 'ai.runtime_remove', 'p-ai', []);

                return $this->jobs->enqueue('ai.runtime_remove', $user, 'local', [], null, ['type' => 'ai_runtime', 'id' => 'local']);
            },
        );
    }
}
