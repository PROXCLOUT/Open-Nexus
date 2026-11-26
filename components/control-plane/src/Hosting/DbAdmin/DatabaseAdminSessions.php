<?php

declare(strict_types=1);

namespace App\Hosting\DbAdmin;

use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\DatabaseAdminSession;
use App\Entity\Domain;
use App\Entity\Service;
use App\Entity\User;
use App\Hosting\HostingErrors;
use App\Nexusd\Cells;
use App\Nexusd\NexusdException;
use App\System\Settings;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityNotFoundException;

/**
 * Database administration in the browser: starts phpMyAdmin (MariaDB/MySQL) or Adminer (PostgreSQL) in the cell of the database, behind a short-lived
 * token. Only the SHA-256 of the token is stored (and handed to nobody); the database password never leaves the cell: nexusd signs in with the
 * password stored there (`credentialRef`), the browser only ever sees the token address.
 */
final readonly class DatabaseAdminSessions
{
    /** Default tool per engine; a tool that does not fit the engine is refused */
    private const TOOLS = ['mariadb' => ['phpmyadmin'], 'mysql' => ['phpmyadmin'], 'postgres' => ['adminer']];
    private const MAX_TTL_SECONDS = 28800;

    public function __construct(private EntityManagerInterface $em, private Cells $cells, private Settings $settings, private Audit $audit)
    {
    }

    /** @return array{tool: string, url: string, session: DatabaseAdminSession} */
    public function start(Service $service, User $user, ?string $tool, bool $readOnly): array
    {
        $service->isDatabase() || throw ProblemException::conflict('service.kind_invalid');
        $settings = $this->config();
        $settings['enabled'] || throw new ProblemException(403, 'dbadmin.disabled');
        $fits = self::TOOLS[(string) ($service->getSpec()['engine'] ?? '')] ?? [];
        $tool ??= $fits[0] ?? null;
        $tool !== null && in_array($tool, $fits, true) && in_array($tool, $settings['tools'], true) || throw new ProblemException(422, 'dbadmin.tool_unsupported', ['tool' => (string) $tool]);
        $service->getStatus() === 'online' && $service->getEnvironment()->isActive() || throw ProblemException::conflict('database.not_ready');

        $this->stopActive($service, $user, 'replaced');

        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $ttl = $settings['maxSessionMinutes'] * 60;
        $session = new DatabaseAdminSession($service, $user->getId(), $tool, hash('sha256', $token), $readOnly, $settings['idleMinutes'], new \DateTimeImmutable("+{$ttl} seconds"));
        $this->em->persist($session);
        HostingErrors::guard(fn () => $this->cells->call($service, 'dbadmin.start', [
            'tool' => $tool, 'sessionToken' => $token, 'ttlSeconds' => $ttl, 'idleSeconds' => $settings['idleMinutes'] * 60, 'readOnly' => $readOnly,
            'credentialRef' => 'cell-secret:'.$service->getWorkload().'/DB_PASSWORD', // a reference inside the cell, never the password
        ]));
        $this->em->flush();
        $this->audit('database.admin_session.started', $service, $user->getEmail(), ['tool' => $tool, 'readOnly' => $readOnly, 'ttlSeconds' => $ttl]);

        return ['tool' => $tool, 'url' => $this->edgeBase($service).'/dbadmin/'.$token.'/', 'session' => $session];
    }

    /**
     * The edge serves /dbadmin/<token>/ on the hostnames it routes (nexusd-ops `dbadmin.start`); the panel hostname goes
     * straight to the panel, not through the edge (found on the first real host: the link opened the dev relay page). So the
     * link uses a hostname of the environment – a temporary address first, as it always exists. Without one it stays relative.
     */
    private function edgeBase(Service $service): string
    {
        $hosts = [];
        foreach ($this->em->getRepository(Domain::class)->findBy(['environment' => $service->getEnvironment()]) as $domain) {
            if ($domain->getService() !== null && preg_match('/^[a-z0-9.-]+$/', $domain->getHostname()) === 1) {
                $hosts[($domain->isTemporary() ? '0' : '1').$domain->getHostname()] = $domain->getHostname();
            }
        }
        ksort($hosts);

        return $hosts === [] ? '' : 'https://'.reset($hosts);
    }

    /** Ends the active sessions of the service (the tool runs once per service); true when there was one */
    public function stopActive(Service $service, ?User $by, string $reason): bool
    {
        $active = array_filter($this->em->getRepository(DatabaseAdminSession::class)->findBy(['service' => $service]), static fn (DatabaseAdminSession $s) => !$s->isEnded());
        if ($active === []) {
            return false;
        }
        $this->cells->idempotent($service, 'dbadmin.stop');
        foreach ($active as $session) {
            $session->end();
            $this->audit('database.admin_session.ended', $service, $by?->getEmail() ?? 'system', ['tool' => $session->getTool(), 'reason' => $reason]);
        }
        $this->em->flush();

        return true;
    }

    /** `nexus:reconcile`: sessions past their end are stopped in the cell (nexusd ends the tool by itself, this closes the record) */
    public function expire(?\DateTimeImmutable $now = null): int
    {
        $now ??= new \DateTimeImmutable();
        $done = [];
        foreach ($this->em->getRepository(DatabaseAdminSession::class)->findAll() as $session) {
            if ($session->isEnded() || $session->getExpiresAt() > $now) {
                continue;
            }
            try {
                $service = $session->getService();
                $environment = $service->getEnvironment();
                // a cell in deletion (or being built) runs no tool: nothing to stop there, the record is simply closed
                if (!in_array($environment->getStatus(), ['pending_deletion', 'deleting'], true)) {
                    $this->cells->idempotent($service, 'dbadmin.stop');
                }
            } catch (EntityNotFoundException) {
                $this->em->remove($session); // the service is gone (found on the real host: it stopped `nexus:reconcile` every run)
                $done[] = $session->getId();
                continue;
            } catch (NexusdException $e) {
                if ($e->errorCode !== 'cell.pending_deletion') {
                    continue; // node unreachable: try again at the next run
                }
            }
            $session->end();
            $this->audit('database.admin_session.ended', $service, 'system', ['tool' => $session->getTool(), 'reason' => 'expired']);
            $done[] = $session->getId();
        }
        $this->em->flush();

        return count($done);
    }

    /** The session behind the address token (hash comparison), only while it runs */
    public function find(string $token): ?DatabaseAdminSession
    {
        $session = $this->em->getRepository(DatabaseAdminSession::class)->findOneBy(['tokenHash' => hash('sha256', $token)]);

        return $session !== null && $session->isActive() ? $session : null;
    }

    /** @return array{enabled: bool, tools: list<string>, maxSessionMinutes: int, idleMinutes: int} `database.adminTools` with the defaults of `SettingsDatabaseAdmin` */
    private function config(): array
    {
        $c = $this->settings->getJson('database.adminTools') ?? [];
        $tools = is_array($c['tools'] ?? null) ? array_values(array_filter($c['tools'], 'is_string')) : ['phpmyadmin', 'adminer'];
        $max = min(480, max(5, (int) ($c['maxSessionMinutes'] ?? 60)));

        return ['enabled' => ($c['enabled'] ?? true) !== false, 'tools' => $tools, 'maxSessionMinutes' => $max, 'idleMinutes' => min($max, 120, max(5, (int) ($c['idleMinutes'] ?? 15)))];
    }

    /** @param array<string, mixed> $params never the token */
    private function audit(string $action, Service $service, string $actor, array $params): void
    {
        $this->audit->record($actor, $action, $service->getId(), ['environmentId' => $service->getEnvironment()->getId(), 'projectId' => $service->projectId()] + $params, $service->getEnvironment()->getSubscription());
    }
}
