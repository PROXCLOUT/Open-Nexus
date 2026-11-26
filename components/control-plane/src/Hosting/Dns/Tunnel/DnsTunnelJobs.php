<?php

declare(strict_types=1);

namespace App\Hosting\Dns\Tunnel;

use App\Entity\DnsTunnel;
use App\Entity\DnsTunnelHostname;
use App\Entity\Job;
use App\Hosting\Dns\ProviderException;
use App\Job\JobAction;
use App\Job\JobFailure;
use Doctrine\ORM\EntityManagerInterface;

/** Jobs of the Cloudflare Tunnel hostnames: `dns.tunnel_assign`, `dns.tunnel_unassign`, `dns.tunnel_sync` (read only). */
final readonly class DnsTunnelJobs implements JobAction
{
    public function __construct(private EntityManagerInterface $em, private Tunnels $tunnels)
    {
    }

    public static function types(): array
    {
        return ['dns.tunnel_assign', 'dns.tunnel_unassign', 'dns.tunnel_sync'];
    }

    public function run(Job $job): ?array
    {
        $p = $job->getPayload();
        if ($job->getType() === 'dns.tunnel_sync') {
            return $this->sync($p['providerId'] ?? null);
        }
        $hostname = $this->em->find(DnsTunnelHostname::class, $p['hostnameId']);
        if ($hostname === null) {
            if ($job->getType() === 'dns.tunnel_unassign') {
                return null; // already gone
            }
            throw new JobFailure('dnstunnel.hostname_not_found');
        }
        $job->getType() === 'dns.tunnel_assign' ? $this->tunnels->assign($hostname, $job) : $this->tunnels->unassign($hostname, $job);

        return null;
    }

    public function failed(Job $job): void
    {
        $hostname = isset($job->getPayload()['hostnameId']) ? $this->em->find(DnsTunnelHostname::class, $job->getPayload()['hostnameId']) : null;
        if ($hostname !== null) {
            $hostname->failed((string) $job->getErrorCode());
            $this->em->flush();
        }
    }

    /** @return array{tunnels: int} */
    private function sync(?string $providerId): array
    {
        $providers = $this->tunnels->providers($providerId);
        $providers === [] && throw new JobFailure('dns.tunnel_no_provider');
        $count = 0;
        foreach ($providers as $provider) {
            try {
                $count += $this->tunnels->discover($provider);
            } catch (ProviderException $e) {
                throw new JobFailure($e->getMessage(), [], $e->retryable());
            }
            foreach ($this->em->getRepository(DnsTunnel::class)->findBy(['provider' => $provider]) as $tunnel) {
                $this->tunnels->check($tunnel);
            }
        }

        return ['tunnels' => $count];
    }
}
