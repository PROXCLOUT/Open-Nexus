<?php

declare(strict_types=1);

namespace App\Metrics;

use App\Api\ApiController;
use App\Api\Op;
use App\Api\ProblemException;
use App\Entity\ApiToken;
use App\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Tag `Metrics` (contracts/metrics.md): series, summary and the live stream. The capability depends on the scope (`MetricScopes`).
 * Metrics are numbers and fixed ids only (no customer content), so no support grant is needed.
 */
final class MetricsController extends ApiController
{
    private const SCOPED = 'system.read (scope=node) | subscription.read | project.read | service.read';
    private const HEARTBEAT = 20;

    public function __construct(
        private readonly MetricScopes $scopes,
        private readonly MetricQuery $query,
        private readonly LiveConnections $connections,
        private readonly MetricBreakdown $breakdown,
        private readonly MonitoringBreakdown $monitoring,
        #[Autowire('%env(int:NEXUS_LIVE_SLEEP)%')]
        private readonly int $sleep,
        #[Autowire('%env(int:NEXUS_LIVE_MAX_TICKS)%')]
        private readonly int $maxTicks,
        #[Autowire('%env(int:NEXUS_LIVE_MAX_SECONDS)%')]
        private readonly int $maxSeconds,
    ) {
    }

    #[Op('GET', '/metrics/series', 'getMetricSeries', self::SCOPED)]
    public function series(Request $request): JsonResponse
    {
        $target = $this->scopes->resolve($this->required($request, 'scope'), $this->required($request, 'id'));
        $metrics = MetricQuery::metrics($this->required($request, 'metrics'), $target->scope);
        $now = time();
        [$from, $to] = $this->period($request, $now);
        $max = $request->query->get('maxPoints');
        $maxPoints = $max === null ? 500 : (ctype_digit((string) $max) && $max >= 10 && $max <= 2000 ? (int) $max : throw ProblemException::invalid('maxPoints', 'range 10..2000'));

        return $this->json($this->query->series($target, $metrics, $from, $to, $maxPoints, $now));
    }

    #[Op('GET', '/metrics/summary', 'getMetricSummary', self::SCOPED)]
    public function summary(Request $request): JsonResponse
    {
        $target = $this->scopes->resolve($this->required($request, 'scope'), $this->required($request, 'id'));
        $metrics = MetricQuery::metrics($this->required($request, 'metrics'), $target->scope);
        $range = (string) $request->query->get('range', '24h');
        isset(MetricQuery::RANGES[$range]) || throw ProblemException::invalid('range', 'one of 1h, 24h, 7d, 30d');

        return $this->json(['scope' => $target->scope, 'id' => $target->id, 'range' => $range, 'items' => $this->query->summary($target, $metrics, MetricQuery::RANGES[$range], time())]);
    }

    #[Op('GET', '/metrics/breakdown', 'getMetricBreakdown', 'system.read (by=node) | subscription.read | service.read')]
    public function breakdown(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $limit = $request->query->get('limit');
        $limit = $limit === null ? 50 : (ctype_digit((string) $limit) && $limit >= 1 && $limit <= 200 ? (int) $limit : throw ProblemException::invalid('limit', 'range 1..200'));
        $by = $this->required($request, 'by');
        in_array($by, ['node', 'subscription', 'service'], true) || throw ProblemException::invalid('by', 'one of node, subscription, service');

        return $this->json($this->breakdown->run($user, $by, (string) $request->query->get('metric', 'cpu'), (string) $request->query->get('range', '24h'), $limit, time()));
    }

    #[Op('GET', '/metrics/monitoring', 'getMonitoringBreakdown', 'metrics.system.read')]
    public function monitoring(Request $request): JsonResponse
    {
        $top = $request->query->get('top');
        $top = $top === null ? null : (ctype_digit((string) $top) ? (int) $top : throw ProblemException::invalid('top', 'integer'));
        $parent = $request->query->get('parentId');
        is_string($parent) || $parent === null || throw ProblemException::invalid('parentId', 'string');

        return $this->json($this->monitoring->run(
            (string) $request->query->get('level', 'customer'), $parent === '' ? null : $parent, (string) $request->query->get('range', '24h'),
            (string) $request->query->get('sort', 'cpu'), $top, time(),
        ));
    }

    /**
     * Server-Sent Events: `sample` every `intervalSeconds`, `heartbeat` every 20 s of silence, `end` at token expiry or after the maximum duration
     * (the client reconnects). Everything that can fail (scope, ids, limits, connection limit) fails BEFORE the stream starts, as problem+json.
     */
    #[Op('GET', '/metrics/live', 'streamMetricsLive', self::SCOPED)]
    public function live(Request $request, #[CurrentUser] User $user): Response
    {
        $scope = $request->query->get('scope');
        is_string($scope) || $scope === null || throw ProblemException::invalid('scope', 'string');
        $ids = $this->ids($request);
        $targets = $ids === [] ? $this->scopes->defaults($scope, $user) : array_map(fn (string $id) => $this->scopes->resolve($scope ?? ($user->grants()->operator ? 'node' : 'subscription'), $id), $ids);
        $targets === [] || count($targets) <= 50 || throw ProblemException::invalid('ids', 'too many');
        $metrics = MetricQuery::metrics((string) $request->query->get('metrics', 'cpu,memory,disk,net_in,net_out'), $targets[0]->scope ?? ($scope ?? 'node'));
        $interval = $request->query->get('intervalSeconds');
        $interval = $interval === null ? 5 : (ctype_digit((string) $interval) && $interval >= 2 && $interval <= 60 ? (int) $interval : throw ProblemException::invalid('intervalSeconds', 'range 2..60'));
        $token = $request->attributes->get('_token');
        $expires = $token instanceof ApiToken ? $token->getExpiresAt()->getTimestamp() : null;
        $connection = $this->connections->acquire($user->getId());

        $response = new StreamedResponse(function () use ($targets, $metrics, $interval, $expires, $connection): void {
            $level = ob_get_level();
            $emit = static function (string $event, mixed $data) use ($level): void {
                echo "event: {$event}\ndata: ".json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n\n";
                ob_get_level() > $level && ob_flush();
                flush();
            };
            ignore_user_abort(false);
            set_time_limit(0);
            $started = $lastWrite = time();
            $lastSample = 0;
            try {
                echo "retry: 3000\n\n";
                ob_get_level() > $level && ob_flush();
                flush();
                for ($tick = 0;; ++$tick) {
                    $now = time();
                    if ($expires !== null && $now >= $expires) {
                        $emit('end', ['reason' => 'token_expired']);

                        return;
                    }
                    if ($now - $started >= $this->maxSeconds || ($this->maxTicks > 0 && $tick >= $this->maxTicks)) {
                        $emit('end', ['reason' => 'max_duration']);

                        return;
                    }
                    if ($now - $lastSample >= $interval || $this->sleep === 0) {
                        foreach ($targets as $target) {
                            $emit('sample', $this->query->live($target, $metrics, $now));
                        }
                        $lastSample = $lastWrite = $now;
                    } elseif ($now - $lastWrite >= self::HEARTBEAT) {
                        $emit('heartbeat', ['t' => $now]);
                        $lastWrite = $now;
                    }
                    $this->connections->touch($connection);
                    if (connection_aborted()) {
                        return;
                    }
                    $this->sleep === 0 || sleep(1);
                }
            } finally {
                $this->connections->release($connection);
            }
        }, 200, [
            'Content-Type' => 'text/event-stream; charset=utf-8',
            'Cache-Control' => 'no-cache, no-transform',
            'X-Accel-Buffering' => 'no',
            'Connection' => 'keep-alive',
        ]);

        return $response;
    }

    private function required(Request $request, string $name): string
    {
        $value = $request->query->get($name);

        return is_string($value) && $value !== '' ? $value : throw ProblemException::invalid($name, 'required');
    }

    /** @return list<string> `ids=a,b` and `ids[]=a` */
    private function ids(Request $request): array
    {
        $raw = $request->query->all()['ids'] ?? '';
        $list = is_array($raw) ? $raw : explode(',', (string) $raw);

        return array_values(array_unique(array_filter(array_map(static fn ($id) => trim((string) $id), $list), static fn (string $id) => $id !== '')));
    }

    /** @return array{int, int} */
    private function period(Request $request, int $now): array
    {
        $from = $request->query->get('from');
        $to = $request->query->get('to');
        if ($from !== null || $to !== null) {
            $from !== null && $to !== null || throw ProblemException::invalid($from === null ? 'from' : 'to', 'required together with from/to');
            $f = date_create_immutable((string) $from) ?: throw ProblemException::invalid('from', 'date-time');
            $t = date_create_immutable((string) $to) ?: throw ProblemException::invalid('to', 'date-time');
            $f < $t || throw ProblemException::invalid('from', 'before to');

            return [$f->getTimestamp(), min($t->getTimestamp(), $now)];
        }
        $range = (string) $request->query->get('range', '24h');
        isset(MetricQuery::RANGES[$range]) || throw ProblemException::invalid('range', 'one of 1h, 24h, 7d, 30d');

        return [$now - MetricQuery::RANGES[$range], $now];
    }
}
