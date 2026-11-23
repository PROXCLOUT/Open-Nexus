<?php

declare(strict_types=1);

namespace App\Api;

use App\Entity\AuditEntry;
use App\Nexusd\NexusdClientInterface;
use App\Reconcile\Reconciler;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/** Operator view: everything here needs `system.read`. */
final class SystemController extends ApiController
{
    public function __construct(
        private readonly Access $access,
        private readonly NexusdClientInterface $nexusd,
        private readonly Reconciler $reconciler,
        private readonly EntityManagerInterface $em,
    ) {
    }

    #[Route('/system/nodes', methods: 'GET')]
    public function nodes(): JsonResponse
    {
        $this->access->require('system.read');
        $info = $this->nexusd->call('host.info');
        $health = $this->nexusd->call('host.health');

        return $this->json([[
            'name' => $info['hostname'],
            'version' => $info['version'],
            'channel' => $info['channel'],
            'backend' => $info['backend'],
            'healthy' => $health['ok'],
            'checks' => $health['checks'] ?? [],
            'cpuCount' => $info['cpuCount'],
            'memoryTotalMB' => $info['memoryTotalMB'],
            'memoryUsedMB' => $info['memoryUsedMB'],
            'uptimeSeconds' => $info['uptimeSeconds'],
            'cells' => count($this->nexusd->call('cell.list')['cells'] ?? []),
        ]]);
    }

    #[Route('/system/cells', methods: 'GET')]
    public function cells(): JsonResponse
    {
        $this->access->require('system.read');

        return $this->json($this->reconciler->scan());
    }

    #[Route('/system/audit', methods: 'GET')]
    public function audit(Request $request): JsonResponse
    {
        $this->access->require('system.read');
        $limit = min(500, max(1, $request->query->getInt('limit', 100)));
        $entries = $this->em->getRepository(AuditEntry::class)->findBy([], ['at' => 'DESC', 'id' => 'DESC'], $limit);

        return $this->json(array_map(static fn (AuditEntry $e) => $e->toArray(), $entries));
    }
}
