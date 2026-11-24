<?php

declare(strict_types=1);

namespace App\Monitoring;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Filters;
use App\Api\Op;
use App\Api\Page;
use App\Api\ProblemException;
use App\Entity\Monitor;
use App\Entity\MonitorResult;
use App\Entity\User;
use App\Job\JobQueue;
use App\Security\Access;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Tag `Monitoring`: monitors, their results and availability, run-now. Everything a customer sees is restricted to their subscriptions (platform monitors: operators). */
final class MonitorController extends ApiController
{
    /** Run-now: at most once in this many seconds per monitor */
    public const RUN_INTERVAL = 30;
    private const SORTABLE = ['name' => 'm.name', 'status' => 'm.status', 'createdAt' => 'm.createdAt'];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Access $access,
        private readonly Monitors $monitors,
        private readonly Uptime $uptime,
        private readonly Visible $visible,
        private readonly JobQueue $jobs,
    ) {
    }

    #[Op('GET', '/monitors', 'listMonitors', 'monitor.read')]
    public function list(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $qb = $this->visible->restrict($this->em->createQueryBuilder()->select('m')->from(Monitor::class, 'm'), 'm', $user);
        Filters::apply($qb, $request, ['subscriptionId' => 'm.subscriptionId', 'environmentId' => 'm.environmentId', 'type' => 'm.type', 'status' => 'm.status']);
        if (is_string($domainId = $request->query->get('domainId'))) {
            $qb->andWhere("m.scopeType = 'domain' AND m.scopeId = :domainId")->setParameter('domainId', $domainId);
        }
        $now = time();

        return $this->json(Page::from($request)->query($qb, 'm', ['m.name'], self::SORTABLE, 'name', fn (Monitor $m) => $this->monitors->view($m, $this->uptime, $now)));
    }

    #[Op('POST', '/monitors', 'createMonitor', 'monitor.manage')]
    public function create(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $monitor = $this->monitors->create(Body::from($request), $user);

        return $this->json($this->monitors->view($monitor, $this->uptime), 201);
    }

    #[Op('GET', '/monitors/{monitorId}', 'getMonitor', 'monitor.read')]
    public function show(string $monitorId): JsonResponse
    {
        return $this->json($this->monitors->view($this->access->load(Monitor::class, $monitorId, 'monitor.read'), $this->uptime));
    }

    #[Op('PATCH', '/monitors/{monitorId}', 'updateMonitor', 'monitor.manage')]
    public function update(string $monitorId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $monitor = $this->access->load(Monitor::class, $monitorId, 'monitor.manage');

        return $this->json($this->monitors->view($this->monitors->update($monitor, Body::from($request), $user), $this->uptime));
    }

    #[Op('DELETE', '/monitors/{monitorId}', 'deleteMonitor', 'monitor.manage')]
    public function delete(string $monitorId, #[CurrentUser] User $user): JsonResponse
    {
        $this->monitors->delete($this->access->load(Monitor::class, $monitorId, 'monitor.manage'), $user);

        return new JsonResponse(null, 204);
    }

    #[Op('GET', '/monitors/{monitorId}/results', 'listMonitorResults', 'monitor.read')]
    public function results(string $monitorId, Request $request): JsonResponse
    {
        $monitor = $this->access->load(Monitor::class, $monitorId, 'monitor.read');
        $qb = $this->em->createQueryBuilder()->select('r')->from(MonitorResult::class, 'r')->where('r.monitorId = :monitor')->setParameter('monitor', $monitor->getId());
        Filters::apply($qb, $request, ['locationId' => 'r.locationId']);
        foreach (['from' => 'r.ts >= :from', 'to' => 'r.ts <= :to'] as $param => $clause) {
            if (is_string($raw = $request->query->get($param)) && $raw !== '') {
                $time = \DateTimeImmutable::createFromFormat(DATE_ATOM, $raw) ?: \DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s.uP', $raw) ?: throw ProblemException::invalid($param, 'date-time');
                $qb->andWhere($clause)->setParameter($param, $time->getTimestamp());
            }
        }
        if (is_string($ok = $request->query->get('ok')) && $ok !== '') {
            in_array($ok, ['true', 'false', '1', '0'], true) || throw ProblemException::invalid('ok', 'boolean');
            $qb->andWhere('r.ok = :ok')->setParameter('ok', in_array($ok, ['true', '1'], true));
        }

        return $this->json(Page::from($request)->query($qb, 'r', ['r.errorKey'], ['time' => 'r.ts'], '-time', static fn (MonitorResult $r) => $r->toArray()));
    }

    #[Op('GET', '/monitors/{monitorId}/uptime', 'getMonitorUptime', 'monitor.read')]
    public function uptime(string $monitorId, Request $request): JsonResponse
    {
        $monitor = $this->access->load(Monitor::class, $monitorId, 'monitor.read');
        $range = (string) $request->query->get('range', '24h');

        return $this->json($this->uptime->forMonitor($monitor, $range, time()));
    }

    #[Op('POST', '/monitors/{monitorId}/run', 'runMonitor', 'monitor.manage')]
    public function run(string $monitorId, #[CurrentUser] User $user): JsonResponse
    {
        $monitor = $this->access->load(Monitor::class, $monitorId, 'monitor.manage');
        $now = new \DateTimeImmutable();
        $last = $monitor->getLastRunRequestAt();
        if ($last !== null && $now->getTimestamp() - $last->getTimestamp() < self::RUN_INTERVAL) {
            throw new ProblemException(429, 'monitor.run_rate_limited', ['retryAfter' => self::RUN_INTERVAL - ($now->getTimestamp() - $last->getTimestamp())]);
        }
        $monitor->recordRunRequest($now);
        $this->em->flush();

        return $this->accepted($this->jobs->enqueue('monitor.run', $user, $monitor->getName(), ['monitorId' => $monitor->getId()], $monitor, ['type' => 'monitor', 'id' => $monitor->getId()]));
    }
}
