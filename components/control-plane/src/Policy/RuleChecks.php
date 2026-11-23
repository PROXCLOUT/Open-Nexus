<?php

declare(strict_types=1);

namespace App\Policy;

use App\Audit\AuditChain;
use App\Audit\AuditCheckpoints;
use App\Audit\AuditExport;
use App\Entity\Backup;
use App\Entity\Domain;
use App\Entity\Environment;
use App\Entity\ExtensionInstallation;
use App\Entity\Finding;
use App\Entity\Node;
use App\Entity\Project;
use App\Entity\Service;
use App\Entity\Subscription;
use App\Entity\User;
use App\Nexusd\NexusdClients;
use App\Security\SecuritySettings;
use App\Subscription\Usage;
use App\Update\UpdateChecker;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The check functions of the detective rules. Each answers `{ok, severity, text, params}` from real data (a node's baseline, the audit chain, MFA state, limits,
 * backups, certificates) or `null` when it has nothing to say (a node that does not answer, no data): no result means no green. `text` is the evidence.
 */
final class RuleChecks
{
    /** @var array<string, array<string, mixed>> baseline per node id, cached for one run */
    private array $baselines = [];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly NexusdClients $clients,
        private readonly AuditChain $chain,
        private readonly AuditCheckpoints $checkpoints,
        private readonly AuditExport $export,
        private readonly SecuritySettings $security,
        private readonly Usage $usage,
        private readonly UpdateChecker $updates,
    ) {
    }

    public function forget(): void
    {
        $this->baselines = [];
    }

    /** @return array{ok: bool, severity: string, text: string, params: array<string, scalar|null>}|null */
    public function check(string $ruleId, ?Subscription $subscription, ?Project $project): ?array
    {
        return match ($ruleId) {
            'node.baseline_passed' => $this->baseline(null),
            'node.unexpected_ports' => $this->baseline('ports.expected'),
            'node.image_verified' => $this->baseline('image.verified'),
            'node.management_isolated' => $this->baseline('management.isolated'),
            'node.identity_pinned' => $this->identity(),
            'update.security_applied' => $this->securityUpdates(),
            'audit.chain_intact' => $this->chainIntact(),
            'audit.offsite_copy' => $this->offsite(),
            'mfa.required_for_admins' => $subscription === null ? null : $this->mfa($subscription),
            'quota.within_limits' => $subscription === null ? null : $this->quota($subscription),
            'db.never_public' => $project === null ? null : $this->databasesPrivate($project),
            'tls.required' => $project === null ? null : $this->tls($project),
            'backup.recent_and_tested' => $project === null ? null : $this->backups($project),
            'findings.no_critical_open' => $project === null ? null : $this->criticalFindings($project),
            'extension.pinned_and_trusted' => $project === null ? null : $this->extensions($project),
            default => null, // no data source yet (e.g. repository scan results, runtime support dates): never green
        };
    }

    /** @return array{ok: bool, severity: string, text: string, params: array<string, scalar|null>} */
    private static function result(bool $ok, string $text, string $severity = 'warning', array $params = []): array
    {
        return ['ok' => $ok, 'severity' => $severity, 'text' => $text, 'params' => $params];
    }

    /** One check of `node.baseline` over all online nodes (all must pass); null = no node answered */
    private function baseline(?string $checkId): ?array
    {
        $failing = [];
        $asked = 0;
        foreach ($this->em->getRepository(Node::class)->findAll() as $node) {
            if (!$node->isOnline() || !$node->hasRole('web') && !$node->isLocal()) {
                continue;
            }
            try {
                $baseline = $this->baselines[$node->getId()] ??= $this->clients->for($node)->call('node.baseline');
            } catch (\Throwable) {
                continue; // unreachable: the node monitor reports that
            }
            ++$asked;
            $bad = $checkId === null ? ($baseline['ok'] ?? false ? [] : array_column(array_filter($baseline['checks'] ?? [], static fn (array $c) => !($c['ok'] ?? false)), 'id')) : array_column(array_filter($baseline['checks'] ?? [], static fn (array $c) => ($c['id'] ?? null) === $checkId && !($c['ok'] ?? false)), 'id');
            $bad === [] || $failing[] = $node->getName().': '.implode(', ', $bad);
        }

        return $asked === 0 ? null : self::result($failing === [], $failing === [] ? "node.baseline: {$asked} node(s) passed" : implode('; ', $failing), 'critical', ['nodes' => count($failing)]);
    }

    private function identity(): ?array
    {
        $bad = [];
        $nodes = 0;
        foreach ($this->em->getRepository(Node::class)->findAll() as $node) {
            ++$nodes;
            if ($node->isLocal()) {
                continue; // the local node is reached over a socket or loopback: there is no key to swap
            }
            try {
                $reported = $this->clients->for($node)->call('node.info')['publicKey'] ?? null;
            } catch (\Throwable) {
                continue;
            }
            $pinned = $node->getPublicKey();
            $pinned !== null && $pinned !== '' && $reported === $pinned || $bad[] = $node->getName();
        }

        return $nodes === 0 ? null : self::result($bad === [], $bad === [] ? "node keys match the pinned keys ({$nodes} node(s))" : 'key differs: '.implode(', ', $bad), 'critical', ['nodes' => count($bad)]);
    }

    private function securityUpdates(): array
    {
        $available = $this->updates->status()['available'] ?? null;
        $overdue = is_array($available) && ($available['security'] ?? false) === true && isset($available['publishedAt']) && strtotime((string) $available['publishedAt']) < strtotime('-7 days');

        return self::result(!$overdue, $overdue ? 'security update '.$available['version'].' pending since '.$available['publishedAt'] : 'no security update older than 7 days is pending', 'warning', ['version' => $available['version'] ?? null]);
    }

    private function chainIntact(): array
    {
        $result = $this->chain->verify($this->checkpoints->latest()?->getSeq() ?? 1);

        return self::result($result['ok'], $result['ok'] ? 'chain intact up to seq '.$result['toSeq'] : 'chain broken at seq '.$result['brokenAt']['seq'].' ('.$result['brokenAt']['reason'].')', 'critical', ['seq' => $result['brokenAt']['seq'] ?? null]);
    }

    private function offsite(): array
    {
        $s = $this->export->state();
        $ok = $s['enabled'] && $s['protected'] && $s['lagEvents'] < 1000 && $s['error'] === null;

        return self::result($ok, $ok ? 'copy outside the server is current ('.$s['lagEvents'].' events behind), delete-protected' : ($s['enabled'] ? 'copy behind or not delete-protected (lag '.$s['lagEvents'].', error '.($s['error'] ?? 'none').')' : 'no copy outside the server is configured'), 'warning', ['lagEvents' => $s['lagEvents']]);
    }

    private function mfa(Subscription $subscription): array
    {
        $required = $this->security->view($subscription)['mfaRequirement'];
        if ($required === 'none') {
            return self::result(true, 'MFA is not required by this subscription');
        }
        $missing = 0;
        $people = 0;
        $seen = [];
        foreach ($this->em->getRepository(User::class)->findAll() as $user) {
            if (isset($seen[$user->getId()]) || $user->isOperator()) {
                continue;
            }
            foreach ($this->security->subscriptionsOf($user) as [$s, $admin]) {
                if ($s->getId() === $subscription->getId() && ($required === 'all' || $admin)) {
                    ++$people;
                    $seen[$user->getId()] = true;
                    $this->hasSecondFactor($user) || ++$missing;
                }
            }
        }

        return self::result($missing === 0, $missing === 0 ? "{$people} person(s) required to use MFA, all have it" : "{$missing} of {$people} required person(s) have no second factor", 'warning', ['missing' => $missing]);
    }

    private function hasSecondFactor(User $user): bool
    {
        return $this->em->getRepository(\App\Entity\TotpCredential::class)->count(['user' => $user]) > 0 && null !== $this->em->getRepository(\App\Entity\TotpCredential::class)->findOneBy(['user' => $user])?->getConfirmedAt()
            || $this->em->getRepository(\App\Entity\Passkey::class)->count(['user' => $user]) > 0;
    }

    private function quota(Subscription $subscription): array
    {
        $exceeded = $this->usage->exceeded($subscription);

        return self::result($exceeded === [], $exceeded === [] ? 'usage is within the limits' : 'over the limit: '.implode(', ', array_map(static fn ($e) => is_array($e) ? (string) ($e['limit'] ?? json_encode($e)) : (string) $e, $exceeded)), 'warning', ['limits' => count($exceeded)]);
    }

    private function databasesPrivate(Project $project): array
    {
        $public = [];
        foreach ($this->em->getRepository(Domain::class)->findAll() as $domain) {
            $service = $domain->getService();
            $service !== null && $domain->projectId() === $project->getId() && $service->getKind() === 'database' && $public[] = $domain->getHostname();
        }

        return self::result($public === [], $public === [] ? 'no database is routed to the internet' : 'database routed: '.implode(', ', $public), 'critical', ['routes' => count($public)]);
    }

    private function tls(Project $project): array
    {
        $bad = [];
        foreach ($this->em->getRepository(Domain::class)->findAll() as $domain) {
            $domain->projectId() === $project->getId() && $domain->isVerified() && $domain->getCertificate() !== 'active' && $bad[] = $domain->getHostname().' ('.$domain->getCertificate().')';
        }

        return self::result($bad === [], $bad === [] ? 'every verified domain has a valid certificate' : 'no valid certificate: '.implode(', ', $bad), 'warning', ['domains' => count($bad)]);
    }

    private function backups(Project $project): array
    {
        $services = 0;
        $recent = false;
        $proven = false;
        foreach ($this->em->getRepository(Environment::class)->findBy(['project' => $project]) as $environment) {
            $services += $this->em->getRepository(Service::class)->count(['environment' => $environment]);
            foreach ($this->em->getRepository(Backup::class)->findBy(['environment' => $environment]) as $backup) {
                $backup->isReady() && $backup->getCreatedAt() > new \DateTimeImmutable('-7 days') && $recent = true;
                $backup->isRestoreProven() && $proven = true;
            }
        }
        if ($services === 0) {
            return self::result(true, 'no services: nothing to back up');
        }

        return self::result($recent && $proven, $recent && $proven ? 'a backup from the last 7 days exists and a restore test passed' : (($recent ? '' : 'no backup in the last 7 days; ').($proven ? '' : 'no backup with a passed restore test')), 'warning', ['recent' => $recent, 'tested' => $proven]);
    }

    private function criticalFindings(Project $project): array
    {
        $late = 0;
        foreach ($this->em->getRepository(Finding::class)->findBy(['severity' => 'critical']) as $finding) {
            ($finding->getScope()['projectId'] ?? null) === $project->getId() && $finding->overdue() && ++$late;
        }

        return self::result($late === 0, $late === 0 ? 'no critical finding is overdue' : "{$late} critical finding(s) overdue", 'warning', ['overdue' => $late]);
    }

    private function extensions(Project $project): array
    {
        $unpinned = [];
        foreach ($this->em->getRepository(ExtensionInstallation::class)->findBy(['project' => $project]) as $installation) {
            $installation->getDigest() === '' && $unpinned[] = $installation->getName();
        }

        return self::result($unpinned === [], $unpinned === [] ? 'all installed extensions are pinned to a checksum' : 'not pinned: '.implode(', ', $unpinned), 'warning', ['unpinned' => count($unpinned)]);
    }
}
