<?php

declare(strict_types=1);

namespace App\Ai\Assistant;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\ProblemException;
use App\Entity\AssistantConversation;
use App\Entity\User;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** `POST /assistant/ask` and `POST /services/{id}/diagnose`: the assistant answers with evidence and proposes at most a plan; it never acts. */
final class AssistantController extends ApiController
{
    public function __construct(private readonly Assistant $assistant, private readonly Conversations $conversations)
    {
    }

    #[Op('POST', '/assistant/ask', 'askAssistant', 'ai.use')]
    public function ask(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        [$question, $scope, $modelId] = $this->input($request);
        $conversation = $this->conversation($request, $user);
        $answer = $this->assistant->run($user, $request, $question, $scope, $modelId, false);
        $conversation === null || $this->conversations->append($conversation, LogScrubber::scrub($question, !$user->grants()->operator), $scope, $answer);

        return $this->json($answer);
    }

    /**
     * `POST /assistant/ask/stream`: the same question, answered as Server-Sent Events (`data: {"type": …}` lines): `delta` (`text`), `ping` (keep-alive while the
     * model thinks; Cloudflare cuts a silent response after ~100 s), then `done` (`answer`: the `AssistantAnswer`) or `error` (`status`, `code`, `params`).
     * Everything that can be refused (rights, scope, model) is refused before the stream starts, as an ordinary problem response.
     */
    #[Op('POST', '/assistant/ask/stream', 'askAssistantStream', 'ai.use')]
    public function askStream(Request $request, #[CurrentUser] User $user): Response
    {
        [$question, $scope, $modelId] = $this->input($request);
        $conversation = $this->conversation($request, $user); // a foreign or unknown tab is a plain 404 before the stream starts
        $prepared = $this->assistant->prepare($user, $request, $question, $scope, $modelId, false);

        return new StreamedResponse(function () use ($prepared, $conversation, $scope): void {
            $send = static function (array $event): void {
                echo 'data: '.json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n\n";
                @ob_flush();
                flush();
            };
            $send(['type' => 'ping']); // the headers and a first byte go out at once
            try {
                foreach ($this->assistant->stream($prepared) as $event) {
                    match (true) {
                        isset($event['delta']) => $send(['type' => 'delta', 'text' => $event['delta']]),
                        isset($event['done']) => $send(['type' => 'done', 'answer' => $this->remember($conversation, $prepared->question, $scope, $event['done'])]),
                        default => $send(['type' => 'ping']),
                    };
                }
            } catch (ProblemException $e) {
                $send(['type' => 'error', 'status' => $e->status, 'code' => $e->errorCode, 'params' => (object) $e->params]);
            }
        }, 200, ['Content-Type' => 'text/event-stream', 'Cache-Control' => 'no-cache', 'X-Accel-Buffering' => 'no']);
    }

    private function conversation(Request $request, User $user): ?AssistantConversation
    {
        $id = Body::from($request)->optionalString('conversationId', 1, 26);

        return $id === null ? null : $this->conversations->own($user, $id);
    }

    /**
     * @param array<string, mixed> $scope
     * @param array<string, mixed> $answer
     *
     * @return array<string, mixed> the answer, unchanged
     */
    private function remember(?AssistantConversation $conversation, string $question, array $scope, array $answer): array
    {
        $conversation === null || $this->conversations->append($conversation, $question, $scope, $answer);

        return $answer;
    }

    /** @return array{string, array<string, mixed>, ?string} question, scope (context + mentions), model id */
    private function input(Request $request): array
    {
        $b = Body::from($request);
        $question = $b->string('question', 1, 4000);
        $scope = $b->optionalObject('context') ?? [];
        foreach (['serviceId', 'subscriptionId', 'jobId'] as $key) {
            isset($scope[$key]) && !is_string($scope[$key]) && throw ProblemException::invalid('context.'.$key, 'string');
        }
        (!isset($scope['view']) || $scope['view'] === 'world') || throw ProblemException::invalid('context.view', 'world');
        $mentions = $b->optionalList('mentions', 0, 10) ?? [];
        foreach ($mentions as $i => $m) {
            is_array($m) && in_array($m['type'] ?? null, ['project', 'environment', 'service', 'database', 'domain'], true) && is_string($m['id'] ?? null) && $m['id'] !== '' && strlen($m['id']) <= 26 || throw ProblemException::invalid('mentions.'.$i, '{type: project|environment|service|database|domain, id}');
        }

        return [$question, ['mentions' => $mentions] + $scope, $b->optionalString('modelId', 1, 26)];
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
