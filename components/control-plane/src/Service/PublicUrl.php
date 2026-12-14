<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Domain;
use App\Entity\Service;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The address of a service and the variables the platform sets for an uploaded Node.js app: `PORT` (nexusd), `PUBLIC_URL` (the primary address) and
 * `TRUST_PROXY=1` (TLS always ends at the edge). A customer cannot set them (they win over every other source).
 */
final readonly class PublicUrl
{
    /** Names the platform owns for an uploaded app */
    public const INJECTED = ['PORT', 'PUBLIC_URL', 'TRUST_PROXY'];

    public function __construct(private EntityManagerInterface $em)
    {
    }

    /** The primary address: a verified own domain wins over a temporary address, that over the platform address (same order as the service page shows). */
    public function of(Service $service): ?string
    {
        $domains = array_values(array_filter($this->em->getRepository(Domain::class)->findBy(['service' => $service], ['createdAt' => 'ASC']), static fn (Domain $d) => $d->isVerified()));
        $rank = static fn (Domain $d): int => match ($d->kind()) { 'custom' => 0, 'temporary' => 1, default => 2 };
        usort($domains, static fn (Domain $a, Domain $b) => $rank($a) <=> $rank($b));

        return $domains === [] ? null : 'https://'.$domains[0]->getHostname();
    }

    /** @return array<string, string> what the app gets on top of its own variables (PORT only as a display value: nexusd sets the real one) */
    public function injected(Service $service): array
    {
        $env = [];
        $url = $this->of($service);
        $url === null || $env['PUBLIC_URL'] = $url;
        $env['TRUST_PROXY'] = '1';

        return $env;
    }

    /** The variables the platform sets for an uploaded app, for display: PORT, PUBLIC_URL (if an address exists) and TRUST_PROXY */
    public function display(Service $service): array
    {
        return ['PORT' => (string) ($service->getSpec()['port'] ?? '')] + $this->injected($service);
    }
}
