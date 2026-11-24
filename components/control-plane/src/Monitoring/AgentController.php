<?php

declare(strict_types=1);

namespace App\Monitoring;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\ProblemException;
use App\Entity\Monitor;
use App\Entity\MonitorLocation;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * The two calls of the check agent `nexus-check` (scheme `checkAgent`, Bearer `nxca_…`). They sit outside the user firewall (`security.yaml`): the
 * token is looked up here by its hash, and it opens nothing else. The agent only receives targets and expectations (never customer secrets),
 * and the server only accepts results for monitors of the agent's own location, with timestamps within 5 minutes of the server clock.
 */
final class AgentController extends ApiController
{
    public const MAX_BATCH = 500;
    public const MAX_SKEW_SECONDS = 300;

    public function __construct(private readonly EntityManagerInterface $em, private readonly Locations $locations, private readonly Results $results)
    {
    }

    #[Op('GET', '/monitoring/agent/checks', 'getAgentChecks', 'agent')]
    public function checks(Request $request): JsonResponse
    {
        $location = $this->authenticate($request);
        $location->seen(new \DateTimeImmutable(), $this->version($request));
        $this->em->flush();
        $checks = [];
        foreach ($this->locations->monitorsUsing($location->getId()) as $monitor) {
            $monitor->isPaused() || $checks[] = ['monitorId' => $monitor->getId(), 'type' => $monitor->getType(), 'spec' => $monitor->getSpec(), 'intervalSeconds' => $monitor->getIntervalSeconds()];
        }

        return $this->json(['etag' => substr(sha1(json_encode($checks, JSON_THROW_ON_ERROR)), 0, 16), 'checks' => $checks]);
    }

    #[Op('POST', '/monitoring/agent/results', 'postAgentResults', 'agent')]
    public function results(Request $request): JsonResponse
    {
        $location = $this->authenticate($request);
        $key = $request->headers->get('Idempotency-Key');
        $key === null || strlen($key) <= 200 || throw ProblemException::invalid('Idempotency-Key', 'at most 200 characters');
        $items = Body::from($request)->optionalList('results', 0, self::MAX_BATCH) ?? throw ProblemException::invalid('results', 'required');
        $now = time();
        $parsed = [];
        foreach ($items as $i => $raw) {
            $parsed[] = $this->item($raw, $i, $now);
        }
        $location->seen(new \DateTimeImmutable('@'.$now), $this->version($request));
        $this->em->flush();

        // Replaying a batch (same Idempotency-Key or a retry) changes nothing: (monitor, location, time) is unique
        $monitors = [];
        usort($parsed, static fn (array $a, array $b) => $a['ts'] <=> $b['ts']);
        foreach ($parsed as $item) {
            $monitor = $monitors[$item['monitorId']] ??= $this->em->find(Monitor::class, $item['monitorId']);
            if ($monitor === null || !in_array($location->getId(), $monitor->getLocations(), true) || $monitor->isPaused()) {
                continue; // only monitors of this location
            }
            $this->results->record($monitor, $location->getId(), $item['ts'], $item['result']);
        }

        return new JsonResponse(null, 202);
    }

    /** @throws ProblemException 401 */
    private function authenticate(Request $request): MonitorLocation
    {
        $header = (string) $request->headers->get('Authorization');
        $token = str_starts_with($header, 'Bearer ') ? substr($header, 7) : '';

        return $this->locations->byToken($token) ?? throw new ProblemException(401, 'auth.unauthorized');
    }

    private function version(Request $request): ?string
    {
        $agent = (string) $request->headers->get('User-Agent');

        return preg_match('#^nexus-check/([0-9A-Za-z.+-]{1,40})#', $agent, $m) === 1 ? $m[1] : null;
    }

    /**
     * @return array{monitorId: string, ts: int, result: ProbeResult}
     *
     * @throws ProblemException 422
     */
    private function item(mixed $raw, int $index, int $now): array
    {
        $field = static fn (string $name) => "results[{$index}].{$name}";
        is_array($raw) && !array_is_list($raw) || throw ProblemException::invalid("results[{$index}]", 'object');
        $item = Body::of($raw);
        $monitorId = $item->string('monitorId', 1, 26);
        $time = \DateTimeImmutable::createFromFormat(DATE_ATOM, $item->string('time', 20, 40)) ?: \DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s.uP', (string) ($raw['time'] ?? '')) ?: throw ProblemException::invalid($field('time'), 'date-time');
        abs($time->getTimestamp() - $now) <= self::MAX_SKEW_SECONDS || throw new ProblemException(422, 'monitor.timestamp_skew', ['field' => $field('time'), 'maxSeconds' => self::MAX_SKEW_SECONDS]);
        is_bool($raw['ok'] ?? null) || throw ProblemException::invalid($field('ok'), 'boolean');
        $error = $item->optionalString('errorKey', 1, 40);
        $ms = $item->optionalInt('responseMs', 0, 3_600_000);
        $status = $item->optionalInt('statusCode', 100, 599);
        $days = $item->optionalInt('tlsDaysLeft', -3650, 3650);
        // Nothing else of the item is read: an agent cannot smuggle a body or text into the store

        return ['monitorId' => $monitorId, 'ts' => $time->getTimestamp(), 'result' => new ProbeResult($raw['ok'], $ms, $status, $raw['ok'] ? null : ($error !== null && in_array($error, \App\Entity\MonitorResult::ERRORS, true) ? $error : 'other'), $days)];
    }
}
