<?php

declare(strict_types=1);

namespace App\Automation\Action;

use App\Automation\Catalog;
use App\Automation\OwnerSession;
use App\Automation\StepFailure;
use App\Entity\User;
use App\Security\Scoped;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\RouterInterface;

/**
 * Step `api`: one operation of the catalog, sent through the real API as a sub-request with the owner as the signed-in user. Every capability,
 * visibility and plan check of the operation applies unchanged; nothing is called "behind" the API. An operation that answers with a plan
 * (it needs a confirmation) is confirmed only after an approved `approval` step (contracts/openapi.yaml, AutomationStep).
 */
final readonly class ApiAction
{
    public function __construct(
        private HttpKernelInterface $kernel,
        private RouterInterface $router,
        private OwnerSession $session,
        private EntityManagerInterface $em,
    ) {
    }

    /**
     * @param array<string, mixed> $config resolved config: operationId, params, body
     *
     * @return array{input: array<string, mixed>, output: array<string, mixed>}
     *
     * @throws StepFailure
     */
    public function run(User $owner, ?string $subscriptionId, array $config, bool $approved): array
    {
        [$operation, $path, $body, $url] = $this->target($subscriptionId, $config);
        $input = ['operationId' => $operation, 'params' => $path] + ($body === [] ? [] : ['body' => $body]);
        [$status, $data] = $this->call($owner, $url, $body);
        if ($status === 200 && is_array($data) && isset($data['action'], $data['steps'])) { // a plan: the operation wants a confirmation
            $approved || throw new StepFailure('automation.approval_required', ['operationId' => $operation]);
            [$status, $data] = $this->call($owner, $url, $body + ['confirm' => true]);
        }
        if ($status >= 400) {
            $code = is_array($data) && is_string($data['code'] ?? null) ? $data['code'] : 'internal.error';
            throw new StepFailure($code, is_array($data['params'] ?? null) ? array_filter($data['params'], 'is_scalar') : [], $status >= 500 || $status === 429);
        }

        return ['input' => $input, 'output' => ['status' => $status] + self::summary($data)];
    }

    /**
     * What the step would do, for the person who approves it: the plan of the operation if it has one (asking for a plan changes nothing),
     * otherwise a one-line plan naming the operation.
     *
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed> `Plan`
     *
     * @throws StepFailure
     */
    public function preview(User $owner, ?string $subscriptionId, array $config, string $stepId): array
    {
        [$operation, , $body, $url] = $this->target($subscriptionId, $config);
        if (Catalog::needsApproval($operation)) {
            [$status, $data] = $this->call($owner, $url, $body);
            if ($status === 200 && is_array($data) && isset($data['action'], $data['steps'])) {
                return $data;
            }
        }

        return ['action' => 'automation.step', 'steps' => [['key' => 'plan.automation_step_api', 'params' => ['stepId' => $stepId, 'operationId' => $operation]]], 'destructive' => false, 'impact' => null];
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array{string, array<string, string>, array<string, mixed>, string} operation, path parameters, body, URL
     *
     * @throws StepFailure
     */
    private function target(?string $subscriptionId, array $config): array
    {
        $operation = (string) ($config['operationId'] ?? '');
        $spec = Catalog::API_OPERATIONS[$operation] ?? throw new StepFailure('automation.operation_unknown');
        $params = is_array($config['params'] ?? null) ? $config['params'] : [];
        $body = is_array($config['body'] ?? null) ? array_intersect_key($config['body'], array_flip($spec['body'])) : [];
        $path = [];
        foreach ($spec['path'] as $name => $class) {
            $value = $params[$name] ?? null;
            is_scalar($value) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', (string) $value) === 1 || throw new StepFailure('automation.target_invalid', ['param' => $name]);
            $path[$name] = (string) $value;
            $class === null || $this->inScope($class, $path[$name], $subscriptionId);
        }
        try {
            return [$operation, $path, $body, $this->router->generate($operation, $path)];
        } catch (RoutingException) {
            throw new StepFailure('automation.operation_unknown');
        }
    }

    /** @param class-string $class */
    private function inScope(string $class, string $id, ?string $subscriptionId): void
    {
        $entity = $this->em->find($class, $id);
        $entity !== null || throw new StepFailure(strtolower((new \ReflectionClass($class))->getShortName()).'.not_found');
        if ($subscriptionId !== null) {
            $entity instanceof Scoped && $entity->subscriptionId() === $subscriptionId || throw new StepFailure('automation.out_of_scope');
        }
        unset($entity);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array{int, mixed}
     */
    private function call(User $owner, string $url, array $body): array
    {
        $request = Request::create($url, 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $body === [] ? '' : json_encode($body, JSON_THROW_ON_ERROR));
        $request->attributes->set('_automation', true);
        $response = $this->session->as($owner, fn () => $this->kernel->handle($request, HttpKernelInterface::SUB_REQUEST, true));

        return [$response->getStatusCode(), json_decode((string) $response->getContent(), true)];
    }

    /**
     * Output of the operation, reduced to what a run record needs: a job becomes id/type/status, other answers keep their scalar fields.
     *
     * @return array<string, mixed>
     */
    private static function summary(mixed $data): array
    {
        if (!is_array($data)) {
            return [];
        }
        $keep = isset($data['type'], $data['status'], $data['id']) ? ['id', 'type', 'status', 'resource'] : array_keys(array_filter($data, 'is_scalar'));

        return array_intersect_key($data, array_flip($keep));
    }
}
