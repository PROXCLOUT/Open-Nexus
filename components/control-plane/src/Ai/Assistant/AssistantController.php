<?php

declare(strict_types=1);

namespace App\Ai\Assistant;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Entity\User;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** `POST /assistant/ask` and `POST /services/{id}/diagnose`: the assistant answers with evidence and proposes at most a plan; it never acts. */
final class AssistantController extends ApiController
{
    public function __construct(private readonly Assistant $assistant)
    {
    }

    #[Op('POST', '/assistant/ask', 'askAssistant', 'ai.use')]
    public function ask(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $b = Body::from($request);
        $question = $b->string('question', 1, 4000);
        $scope = $b->optionalObject('context') ?? [];
        foreach (['serviceId', 'subscriptionId', 'jobId'] as $key) {
            isset($scope[$key]) && !is_string($scope[$key]) && throw \App\Api\ProblemException::invalid('context.'.$key, 'string');
        }
        (!isset($scope['view']) || $scope['view'] === 'world') || throw \App\Api\ProblemException::invalid('context.view', 'world');

        return $this->json($this->assistant->run($user, $request, $question, $scope, $b->optionalString('modelId', 1, 26), false));
    }

    #[Op('POST', '/services/{serviceId}/diagnose', 'diagnoseService', 'ai.use')]
    public function diagnose(string $serviceId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $b = Body::from($request);

        return $this->json($this->assistant->run(
            $user,
            $request,
            'What is going on with this service? Assess its logs and state.',
            ['serviceId' => $serviceId],
            $b->optionalString('modelId', 1, 26),
            true,
            $b->optionalInt('lines', 10, 1000) ?? 200,
            true,
        ));
    }
}
