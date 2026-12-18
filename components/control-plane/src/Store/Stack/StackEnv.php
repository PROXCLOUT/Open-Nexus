<?php

declare(strict_types=1);

namespace App\Store\Stack;

use App\Entity\Domain;
use App\Entity\Service;
use App\Security\Secrets;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The environment values a stack adds to the install script of its template service (ADR-0018, addendum "Stack"): the connection
 * string of the linked database, built here from the credentials the control plane already holds (`database.create` handed the
 * password out once, it is kept encrypted), and the address of the website. The customer never types or sees the connection string:
 * it travels like a `password` input (secret key, redacted in every output, never stored with the job, the audit trail or a log).
 * Nothing is persisted: the value is built again for every run, so a rotated password is picked up.
 */
final readonly class StackEnv
{
    public function __construct(private EntityManagerInterface $em, private Secrets $secrets)
    {
    }

    /**
     * @param array<string, mixed>|null  $stack the `stack` of the pinned version
     * @param array<string, string>      $env   values from the inputs (an input wins over the website address)
     *
     * @return array{env: array<string, string>, secretKeys: list<string>, secretValues: list<string>}
     */
    public function resolve(Service $carrier, ?array $stack, array $env): array
    {
        $link = $carrier->getSpec()['stack'] ?? null;
        $out = ['env' => [], 'secretKeys' => [], 'secretValues' => []];
        if ($stack === null || !is_array($link)) {
            return $out;
        }
        $database = isset($link['databaseId']) ? $this->em->find(Service::class, $link['databaseId']) : null;
        foreach ($stack['requires'] as $require) {
            if ($database === null || !$database->isDatabase() || $database->getSecret() === null) {
                continue; // the run fails at the script with a readable message (variable missing), never with a half-built value
            }
            $spec = $database->getSpec();
            $password = $this->secrets->decrypt((string) $database->getSecret());
            $out['env'][$require['as']] = StackSpec::render($require, ['host' => StackSpec::LOCAL_HOST] + ($spec['connection'] ?? []), $password, (string) ($spec['version'] ?? ''));
            $out['secretKeys'][] = $require['as'];
            $out['secretValues'][] = $out['env'][$require['as']];
            $out['secretValues'][] = $password; // the bare password is redacted too
        }
        if (isset($stack['app']['port'])) {
            $out['env']['PORT'] = (string) $stack['app']['port']; // the port the platform starts the app with: healthcheck and scripts see the same one
        }
        $urlAs = $stack['website']['urlAs'] ?? $stack['app']['urlAs'] ?? null;
        if (is_string($urlAs) && ($env[$urlAs] ?? '') === '' && isset($link['websiteId']) && ($url = $this->address($link['websiteId'])) !== null) {
            $out['env'][$urlAs] = $url;
        }

        return $out;
    }

    /** `https://<host>` of the website: an own verified domain before a temporary address before the platform address (as `Service.url`) */
    private function address(string $websiteId): ?string
    {
        $website = $this->em->find(Service::class, $websiteId);
        if ($website === null) {
            return null;
        }
        $domains = array_values(array_filter($this->em->getRepository(Domain::class)->findBy(['service' => $website], ['createdAt' => 'ASC']), static fn (Domain $d) => $d->isVerified()));
        usort($domains, static fn (Domain $a, Domain $b) => self::rank($a) <=> self::rank($b));

        return $domains === [] ? null : 'https://'.$domains[0]->getHostname();
    }

    private static function rank(Domain $d): int
    {
        return match ($d->kind()) {
            'custom' => 0,
            'temporary' => 1,
            default => 2,
        };
    }
}
