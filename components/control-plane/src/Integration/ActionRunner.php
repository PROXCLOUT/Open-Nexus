<?php

declare(strict_types=1);

namespace App\Integration;

use App\Audit\Audit;
use App\Automation\Redact;
use App\Entity\Integration;
use App\Entity\IntegrationAction;
use App\Event\Events;
use App\Integration\Net\Outbound;
use App\Integration\Net\OutboundFailure;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Runs a named action of an integration ("custom API query"): validates the input, renders the logic-free request template, sends it through
 * `Outbound` (SSRF guard, limits, authentication) and maps the answer with JSONPath. The answer of the external system is data: only the mapped
 * fields and the status code leave this class, never the whole answer, and never an instruction.
 */
final class ActionRunner
{
    public function __construct(
        private readonly Outbound $outbound,
        private readonly Integrations $integrations,
        private readonly Vault $vault,
        private readonly EntityManagerInterface $em,
        private readonly Audit $audit,
        private readonly Events $events,
    ) {
    }

    /**
     * @param array<string, mixed> $input   the `input.*` values
     * @param array<string, mixed> $context `run` and `step` for the idempotency key
     *
     * @return array{status: int, output: array<string, mixed>, durationMs: int, response: array{json: mixed, body: string}}
     *
     * @throws OutboundFailure
     */
    public function run(Integration $integration, IntegrationAction $action, array $input, array $context = [], bool $sleep = false, string $actor = 'system', bool $test = false, ?int $timeoutCap = null): array
    {
        $test || $integration->enabled || throw new OutboundFailure('integration.disabled');
        $test || $action->enabled || throw new OutboundFailure('integrationaction.disabled');
        $def = $action->def;
        $this->assertInput($def, $input);
        $request = $this->render($integration, $def, $input, $context);
        $attempts = max(1, 1 + (int) ($def['retries']['max'] ?? 0));
        $on = (array) ($def['retries']['on'] ?? []);
        $result = null;
        $failure = null;
        for ($attempt = 1; $attempt <= $attempts; ++$attempt) {
            try {
                $result = $this->outbound->send($integration, $def['method'], $request['path'], $request['query'], $request['headers'], $request['body'], (string) $def['bodyContentType'], $timeoutCap === null ? ($def['timeoutSeconds'] ?? null) : min($timeoutCap, $def['timeoutSeconds'] ?? $integration->timeoutSeconds), (int) $def['responseMaxBytes']);
                $ok = $def['successStatus'] === [] ? $result['status'] >= 200 && $result['status'] < 300 : in_array($result['status'], $def['successStatus'], true);
                if ($ok) {
                    $failure = null;
                    break;
                }
                $retry = $result['status'] === 429 ? in_array('http_429', $on, true) : ($result['status'] >= 500 && in_array('http_5xx', $on, true));
                $failure = new OutboundFailure('integration.action_failed', ['httpStatus' => $result['status']], $result['status'] >= 500 || $result['status'] === 429);
                if (!$retry) {
                    break;
                }
            } catch (OutboundFailure $e) {
                $failure = $e;
                $retry = ($e->errorCode === 'integration.timeout' && in_array('timeout', $on, true)) || ($e->errorCode === 'integration.unreachable' && in_array('transport', $on, true));
                if (!$retry) {
                    break;
                }
            }
            $sleep && $attempt < $attempts && sleep(min((int) ($def['retries']['backoffSeconds'] ?? 5), 30));
        }
        $this->record($integration, $action, $def, $result['status'] ?? null, $result['durationMs'] ?? 0, $failure, $actor);
        if ($failure !== null) {
            throw $failure;
        }
        $json = $result['json'];

        return [
            'status' => $result['status'],
            'output' => JsonPath::map($def['responseMapping'], $json) + ['httpStatus' => $result['status']],
            'durationMs' => $result['durationMs'],
            'response' => ['json' => $json, 'body' => $result['body']],
        ];
    }

    /**
     * The request as it would be sent: secrets are `***`, the rest rendered. No network.
     *
     * @param array<string, mixed> $def
     * @param array<string, mixed> $input
     * @param array<string, mixed> $context
     *
     * @return array{path: string, query: array<string, string>, headers: array<string, string>, body: mixed}
     */
    public function render(Integration $integration, array $def, array $input, array $context): array
    {
        $ctx = ['input' => $input, 'run' => ['id' => (string) ($context['run'] ?? 'run')], 'step' => ['id' => (string) ($context['step'] ?? 'step')]];
        $path = (string) Render::value($def['pathTemplate'], $ctx, null, true);
        $query = [];
        foreach ((array) $def['query'] as $name => $tpl) {
            $v = Render::value($tpl, $ctx);
            is_scalar($v) && (string) $v !== '' && $query[(string) $name] = (string) $v;
        }
        $headers = Outbound::cleanHeaders(array_map(static fn ($tpl) => Render::value($tpl, $ctx), (array) $def['headers']));
        $key = $def['idempotencyKeyTemplate'] ?? null;
        $key !== null && $headers[(string) ($def['idempotencyHeader'] ?? 'Idempotency-Key')] = (string) Render::value($key, $ctx);
        $body = $def['body'] === null ? null : Render::value($def['body'], $ctx);

        return ['path' => $path, 'query' => $query, 'headers' => $headers, 'body' => $body];
    }

    /**
     * Dry run of a test: the rendered request without sending it.
     *
     * @param array<string, mixed> $input
     *
     * @return array{request: array<string, mixed>, warnings: list<array<string, mixed>>}
     */
    public function preview(Integration $integration, IntegrationAction $action, array $input): array
    {
        $def = $action->def;
        $warnings = [];
        foreach ((array) ($def['inputSchema']['required'] ?? []) as $name) {
            is_string($name) && !array_key_exists($name, $input) && $warnings[] = ['code' => 'integrationaction.missing_input', 'params' => ['field' => $name]];
        }
        $r = $this->render($integration, $def, $input, ['run' => 'test_run', 'step' => 'test_step']);
        $headers = $r['headers'];
        foreach ($integration->defaultHeaders as $name => $value) {
            $headers[(string) $name] = Render::secretNames($value) === [] ? (string) $value : '***';
        }
        $auth = $integration->auth;
        $query = $r['query'];
        match ($auth['type'] ?? 'none') {
            'bearer', 'basic', 'oauth2_client_credentials' => $headers['Authorization'] = '***',
            'api_key' => ($auth['in'] ?? '') === 'query' ? $query[(string) $auth['name']] = '***' : $headers[(string) $auth['name']] = '***',
            'hmac' => $headers[(string) $auth['header']] = '***',
            default => null,
        };
        $url = rtrim($integration->baseUrl, '/').$r['path'].($query === [] ? '' : '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986));
        $request = ['method' => $def['method'], 'url' => $url, 'headers' => $headers === [] ? new \stdClass() : $headers] + ($r['body'] === null ? [] : ['body' => $r['body']]);
        // A secret typed into a template in plain text would show here: warn and mask it instead of passing it on
        $shown = (string) json_encode($request, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        foreach ($this->integrations->secrets($integration) as $s) {
            $value = $s['set'] ? $this->vault->get($integration, $s['name']) : null;
            $escaped = $value === null ? '' : trim((string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), '"');
            if ($escaped !== '' && strlen($value) >= 8 && str_contains($shown, $escaped)) {
                $warnings[] = ['code' => 'integrationaction.unmasked_secret_suspected', 'params' => ['name' => $s['name']]];
                $shown = str_replace($escaped, '***', $shown);
            }
        }
        $request = json_decode($shown, true);

        return ['request' => $request, 'warnings' => $warnings];
    }

    /**
     * @param array<string, mixed> $def
     * @param array<string, mixed> $input
     *
     * @throws OutboundFailure `integrationaction.input_invalid`
     */
    private function assertInput(array $def, array $input): void
    {
        $schema = $def['inputSchema'] ?? null;
        if (is_array($schema) && ($v = Schema::violations($schema, $input)) !== []) {
            throw new OutboundFailure('integrationaction.input_invalid', ['path' => $v[0]]);
        }
    }

    /** @param array<string, mixed> $def */
    private function record(Integration $integration, IntegrationAction $action, array $def, ?int $status, int $duration, ?OutboundFailure $failure, string $actor): void
    {
        $action->lastCallAt = new \DateTimeImmutable();
        $action->lastStatus = $status;
        $this->audit->log('integration.action.called', [
            'actor' => $actor,
            'category' => 'extension',
            'resource' => ['type' => 'integration', 'id' => $integration->id],
            'metadata' => ['integration' => $integration->key, 'action' => $action->key, 'side_effects' => $def['sideEffects'], 'http_status' => $status, 'duration_ms' => $duration, 'result' => $failure === null ? 'success' : 'failure'],
            'result' => $failure === null ? 'success' : 'failure',
        ]);
        if ($failure === null) {
            $this->integrations->outcome($integration, true);

            return;
        }
        if ($failure->errorCode !== 'integration.rate_limited') { // our own limit says nothing about the health of the other side
            $this->integrations->outcome($integration, false, $failure->errorCode, $failure->params);
            $this->events->publish('integration.action_failed', ['integration' => $integration->name, 'action' => $action->key, 'code' => $failure->errorCode], ['integrationId' => $integration->id], 'integration.action_failed:'.$integration->id.':'.$action->key.':'.date('YmdH'));
        } else {
            $this->em->flush();
        }
    }

    /** A bounded, redacted excerpt of an answer for a test result (at most 4 KiB) */
    public static function excerpt(mixed $json, string $body): mixed
    {
        if (is_array($json)) {
            $redacted = Redact::data($json);
            if (strlen((string) json_encode($redacted)) <= 4096) {
                return $redacted;
            }
        }

        return mb_substr(Redact::text($body), 0, 4096);
    }
}
