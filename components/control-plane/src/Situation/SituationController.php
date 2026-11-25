<?php

declare(strict_types=1);

namespace App\Situation;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Page;
use App\Api\ProblemException;
use App\Entity\ApiToken;
use App\Entity\User;
use App\Hosting\ConditionalReauth;
use App\Metrics\LiveConnections;
use App\SecurityOps\SecAudit;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * The situation centre ("Welt"): threat map, origin and address details, the live stream, anomalies and the situation report (ADR-0016).
 * Everything is aggregated from real events and the LOCAL GeoIP data; customers only ever see their own sites and services.
 */
final class SituationController extends ApiController
{
    private const HEARTBEAT = 20;
    private const POLL = 2;
    /** Events a resuming client may still get replayed (older ones are reported as one `summary` with `gap`) */
    private const REPLAY = 600;

    public function __construct(
        private readonly ThreatMaps $maps,
        private readonly IpDetails $ips,
        private readonly Anomalies $anomalies,
        private readonly SituationReports $reports,
        private readonly Signals $signals,
        private readonly LiveConnections $connections,
        private readonly ConditionalReauth $reauth,
        private readonly SecAudit $audit,
        private readonly \App\System\Settings\SettingsEngine $settings,
        #[Autowire('%env(int:NEXUS_LIVE_SLEEP)%')]
        private readonly int $sleep,
        #[Autowire('%env(int:NEXUS_LIVE_MAX_TICKS)%')]
        private readonly int $maxTicks,
        #[Autowire('%env(int:NEXUS_LIVE_MAX_SECONDS)%')]
        private readonly int $maxSeconds,
    ) {
    }

    #[Op('GET', '/security/threat-map', 'getThreatMap', 'security.read')]
    public function map(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $nodeId = $request->query->get('nodeId');
        $customerId = $request->query->get('customerId');

        return $this->json($this->maps->build(
            $user,
            Period::from($request),
            $this->kinds($request->query->get('kinds')),
            is_string($nodeId) && $nodeId !== '' ? $nodeId : null,
            is_string($customerId) && $customerId !== '' && $user->grants()->operator ? $customerId : null,
        ));
    }

    #[Op('GET', '/security/threat-map/origins/{originId}', 'getThreatOrigin', 'security.read')]
    public function origin(string $originId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $unmask = in_array($request->query->get('unmask'), ['true', '1'], true);
        $reason = null;
        if ($unmask) {
            $user->grants()->operator || throw new ProblemException(403, 'auth.forbidden', ['capability' => 'security.ip.read']);
            $reason = $request->query->get('reason');
            is_string($reason) && mb_strlen(trim($reason)) >= 5 && mb_strlen($reason) <= 200 || throw new ProblemException(422, 'security.ip_reason_required');
            $this->reauth->require($request, $user);
        }
        $detail = $this->maps->origin($user, $originId, Period::from($request), $unmask);
        $unmask && $this->audit->log($user, 'security.ip.unmasked', $originId, ['reason' => trim((string) $reason), 'ips' => count($detail['topIps'])], null, 'data_export');

        return $this->json($detail);
    }

    #[Op('GET', '/security/ip/{ip}', 'getSecurityIp', 'security.ip.read')]
    public function ip(string $ip, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $reason = $request->query->get('reason');
        is_string($reason) && mb_strlen(trim($reason)) >= 5 && mb_strlen($reason) <= 200 || throw new ProblemException(422, 'security.ip_reason_required');
        $period = Period::from($request, null, ['24h', '7d', '30d'], '7d');
        $detail = $this->ips->of($ip, $period);
        $this->audit->log($user, 'security.ip.viewed', $detail['ip'], ['reason' => trim($reason), 'range' => $period->label], null, 'data_export');

        return $this->json($detail);
    }

    #[Op('GET', '/security/anomalies', 'listSecurityAnomalies', 'security.read')]
    public function anomalies(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $page = Page::from($request);
        $sort = $page->sortField(['startedAt', 'severity'], '-startedAt');
        $kind = $request->query->get('kind');
        $kind === null || is_string($kind) && in_array($kind, ['traffic_spike', 'new_origin', 'ban_burst', 'error_rate', 'capacity'], true) || throw ProblemException::invalid('kind', 'one of traffic_spike, new_origin, ban_burst, error_rate, capacity');
        $items = $this->anomalies->detect($user, Period::from($request), Signal::KINDS, is_string($kind) ? $kind : null);
        $rank = ['info' => 0, 'warning' => 1, 'critical' => 2];
        $desc = str_starts_with($sort, '-');
        usort($items, static fn (array $a, array $b) => ltrim($sort, '-') === 'severity'
            ? ($desc ? $rank[$b['severity']] <=> $rank[$a['severity']] : $rank[$a['severity']] <=> $rank[$b['severity']])
            : ($desc ? strcmp($b['startedAt'], $a['startedAt']) : strcmp($a['startedAt'], $b['startedAt'])));

        return $this->json($page->slice($items, static fn (array $a) => $a['kind'].' '.($a['target']['label'] ?? '').' '.$a['metric']));
    }

    #[Op('POST', '/security/situation-report', 'createSituationReport', 'security.read')]
    public function report(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $b = Body::from($request);
        $range = $b->optionalString('range', 2, 3) ?? '24h';
        isset(Period::RANGES[$range]) || throw ProblemException::invalid('range', 'one of 1h, 24h, 7d, 30d');
        $focus = $b->optionalObject('focus');
        if ($focus !== null) {
            is_string($focus['type'] ?? null) && in_array($focus['type'], ['node', 'domain', 'service', 'origin'], true) && is_string($focus['id'] ?? null) && $focus['id'] !== '' || throw ProblemException::invalid('focus', 'type (node, domain, service, origin) and id');
            $focus = ['type' => $focus['type'], 'id' => $focus['id']];
        }

        return $this->json($this->reports->create($user, $range, $focus, $b->optionalString('modelId', 1, 26), $b->optionalBool('refresh') ?? false, $request->getLocale()));
    }

    /**
     * Server-Sent Events. Everything that can fail (kinds, severity, connection limit) fails BEFORE the stream starts, as problem+json. Backpressure: equal events
     * within 5 s become one `summary` with a count, at most `liveMaxEventsPerSecond` single events per second and connection (`LiveBatcher`); `heartbeat` every
     * 20 s of silence; `end` at token expiry or after the longest duration (the client reconnects with `Last-Event-ID`).
     */
    #[Op('GET', '/security/live', 'streamSecurityLive', 'security.read')]
    public function live(Request $request, #[CurrentUser] User $user): Response
    {
        $kinds = $this->kinds($request->query->get('kinds'));
        $min = $request->query->get('minSeverity', 'info');
        is_string($min) && in_array($min, ['info', 'warning', 'critical'], true) || throw ProblemException::invalid('minSeverity', 'one of info, warning, critical');
        $nodeId = is_string($n = $request->query->get('nodeId')) && $n !== '' ? $n : null;
        $last = $request->headers->get('Last-Event-ID') ?: $request->query->get('lastEventId');
        $cursor = is_string($last) && preg_match('/^\d{10}-[0-9A-Za-z]{1,40}$/', $last) === 1 ? $last : null;
        $operator = $user->grants()->operator;
        $token = $request->attributes->get('_token');
        $expires = $token instanceof ApiToken ? $token->getExpiresAt()->getTimestamp() : null;
        $perSecond = max(1, (int) $this->settings->value('security', 'threatMap.liveMaxEventsPerSecond'));

        try {
            $connection = $this->connections->acquire('sec:'.$user->getId());
        } catch (ProblemException) {
            throw new ProblemException(429, 'security.live_limit', ['limit' => LiveConnections::LIMIT, 'retryAfter' => 5]);
        }
        $this->audit->log($user, 'security.live.opened', 'live', ['kinds' => $kinds === Signal::KINDS ? 'all' : implode(',', $kinds), 'resume' => $cursor !== null], null, 'security');

        return new StreamedResponse(function () use ($user, $kinds, $min, $nodeId, $cursor, $operator, $expires, $perSecond, $connection): void {
            $level = ob_get_level();
            $emit = static function (string $event, mixed $data, ?string $id = null) use ($level): void {
                echo ($id === null ? '' : "id: {$id}\n")."event: {$event}\ndata: ".json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n\n";
                ob_get_level() > $level && ob_flush();
                flush();
            };
            ignore_user_abort(false);
            set_time_limit(0);
            $batcher = new LiveBatcher($perSecond, $operator);
            $started = $lastWrite = time();
            $cursorId = $cursor ?? sprintf('%010d-~', $started);
            try {
                echo "retry: 3000\n\n";
                ob_get_level() > $level && ob_flush();
                flush();
                if ($cursor !== null && (int) substr($cursor, 0, 10) < $started - self::REPLAY) { // too old to replay: one summary, then go on from now
                    $emit('summary', ['type' => 'summary', 'time' => gmdate('Y-m-d\TH:i:s\Z'), 'severity' => 'info', 'count' => 0, 'gap' => true, 'messageKey' => 'security.live.gap'], sprintf('%010d-~', $started));
                    $cursorId = sprintf('%010d-~', $started);
                }
                for ($tick = 0;; ++$tick) {
                    $now = time();
                    if ($expires !== null && $now >= $expires) {
                        $emit('end', ['type' => 'end', 'reason' => 'token_expired', 'time' => gmdate('Y-m-d\TH:i:s\Z'), 'severity' => 'info']);

                        return;
                    }
                    if ($now - $started >= $this->maxSeconds || ($this->maxTicks > 0 && $tick >= $this->maxTicks)) {
                        $emit('end', ['type' => 'end', 'reason' => 'max_duration', 'time' => gmdate('Y-m-d\TH:i:s\Z'), 'severity' => 'info']);

                        return;
                    }
                    $fresh = array_filter(
                        $this->signals->collect($user, (int) substr($cursorId, 0, 10), $now, $kinds, $nodeId, null, true),
                        static fn (Signal $s) => strcmp($s->id, $cursorId) > 0,
                    );
                    if ($fresh !== []) {
                        $fresh = array_reverse(array_values($fresh)); // oldest first
                        $cursorId = $fresh[array_key_last($fresh)]->id;
                        $wanted = array_values(array_filter($fresh, static fn (Signal $s) => LiveBatcher::atLeast($s->severity, $min)));
                        foreach ($batcher->batch($wanted) as $e) {
                            $emit($e['event'], $e['data'], $e['id']);
                            $lastWrite = $now;
                        }
                    }
                    if ($now - $lastWrite >= self::HEARTBEAT) {
                        $emit('heartbeat', ['type' => 'heartbeat', 'time' => gmdate('Y-m-d\TH:i:s\Z'), 'severity' => 'info']);
                        $lastWrite = $now;
                    }
                    $this->connections->touch($connection);
                    if (connection_aborted()) {
                        return;
                    }
                    $this->sleep === 0 || sleep(self::POLL);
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
    }

    /** @return list<string> */
    private function kinds(mixed $raw): array
    {
        if ($raw === null || $raw === '') {
            return Signal::KINDS;
        }
        is_string($raw) || throw ProblemException::invalid('kinds', 'comma separated list');
        $kinds = array_values(array_unique(array_filter(explode(',', $raw), static fn (string $k) => $k !== '')));
        $kinds !== [] && array_diff($kinds, Signal::KINDS) === [] || throw ProblemException::invalid('kinds', 'subset of '.implode(', ', Signal::KINDS));

        return $kinds;
    }
}
