<?php

declare(strict_types=1);

namespace App\SecurityOps\Ips;

use App\Api\Body;
use App\Api\Plan;
use App\Api\ProblemException;
use App\Entity\IpsDecision;
use App\Entity\Node;
use App\Hosting\Platform;
use App\Nexusd\NexusdException;
use App\System\Settings;
use Doctrine\ORM\EntityManagerInterface;

/** One engine per node (CrowdSec default, Fail2Ban): configuration sent to nexusd (`ips.config.set`), scenarios/jails as one list, status, engine switch plan. */
final readonly class IpsEngine
{
    /** @var array<string, list<array<string, mixed>>> engine => [id, kind, source, maxRetry, findTimeSeconds, banDurationSeconds] */
    private const CATALOG = [
        'fail2ban' => [
            ['sshd', 'ssh', 5, 600, 3600], ['sftp', 'ssh', 5, 600, 3600], ['panel-login', 'panel', 5, 300, 1800], ['dovecot', 'mail', 5, 600, 3600],
            ['postfix', 'mail', 5, 600, 3600], ['wordpress-login', 'http', 10, 300, 3600], ['waf-repeat', 'http', 10, 600, 7200],
        ],
        'crowdsec' => [
            ['ssh-bf', 'ssh', 5, 600, 14400], ['ssh-slow-bf', 'ssh', 10, 3600, 14400], ['http-bf-wordpress', 'http', 10, 300, 14400], ['http-probing', 'http', 10, 10, 14400],
            ['http-sensitive-files', 'http', 5, 60, 14400], ['http-bad-user-agent', 'http', 5, 60, 14400], ['http-path-traversal-probing', 'http', 5, 60, 14400],
            ['http-sqli-probing', 'http', 5, 60, 14400], ['http-xss-probing', 'http', 5, 60, 14400], ['http-backdoors-attempts', 'http', 3, 60, 14400],
            ['postfix-spam', 'mail', 5, 600, 14400], ['dovecot-spam', 'mail', 5, 600, 14400], ['panel-login-bf', 'panel', 5, 300, 14400], ['waf-repeat', 'http', 10, 600, 14400],
        ],
    ];
    /** What each engine can change on a scenario; CrowdSec derives the window from its own leaky bucket */
    private const FIELDS = ['fail2ban' => ['enabled', 'maxRetry', 'findTimeSeconds', 'banDurationSeconds'], 'crowdsec' => ['enabled', 'maxRetry', 'banDurationSeconds']];
    private const OVERRIDES = 'ips.scenarioOverrides';

    public function __construct(
        private IpsSettings $ips,
        private IpsAllowlist $allowlist,
        private Platform $platform,
        private EntityManagerInterface $em,
        private Settings $settings,
    ) {
    }

    public static function fields(string $engine): array
    {
        return self::FIELDS[$engine];
    }

    /** @return list<array<string, mixed>> `IpsScenario` of the engine in use */
    public function scenarios(?string $engine = null): array
    {
        $engine ??= $this->ips->engine();
        $overrides = $this->settings->getJson(self::OVERRIDES) ?? [];
        $since = new \DateTimeImmutable('-24 hours');
        $counts = [];
        /** @var IpsDecision $d */
        foreach ($this->em->getRepository(IpsDecision::class)->findBy(['origin' => 'local']) as $d) {
            $d->createdAt >= $since && $d->scenario !== null && $counts[$d->scenario] = ($counts[$d->scenario] ?? 0) + 1;
        }
        $out = [];
        foreach (self::CATALOG[$engine] as [$id, $source, $retry, $find, $ban]) {
            $o = $overrides[$id] ?? [];
            $out[] = [
                'id' => $id, 'kind' => $engine === 'crowdsec' ? 'scenario' : 'jail', 'titleKey' => "ips.scenario.{$id}.title", 'source' => $source,
                'enabled' => $o['enabled'] ?? true, 'maxRetry' => $o['maxRetry'] ?? $retry,
                'findTimeSeconds' => $engine === 'crowdsec' ? null : ($o['findTimeSeconds'] ?? $find), 'banDurationSeconds' => $o['banDurationSeconds'] ?? $ban,
                'triggeredLast24h' => $counts[$id] ?? 0,
            ];
        }

        return $out;
    }

    /**
     * @return array<string, mixed> the changed scenario
     *
     * @throws ProblemException 404 ips_scenario.not_found, 422 ips.field_unsupported
     */
    public function updateScenario(string $id, Body $body): array
    {
        $engine = $this->ips->engine();
        in_array($id, array_column($this->scenarios($engine), 'id'), true) || throw ProblemException::notFound('ips_scenario.not_found');
        $change = [];
        foreach (['enabled' => null, 'maxRetry' => [1, 1000], 'findTimeSeconds' => [10, 604800], 'banDurationSeconds' => [60, 2592000]] as $field => $range) {
            if (!$body->has($field)) {
                continue;
            }
            in_array($field, self::FIELDS[$engine], true) || throw new ProblemException(422, 'ips.field_unsupported', ['field' => $field, 'engine' => $engine]);
            $change[$field] = $range === null ? ($body->optionalBool($field) ?? throw ProblemException::invalid($field, 'boolean')) : $body->int($field, $range[0], $range[1]);
        }
        $overrides = $this->settings->getJson(self::OVERRIDES) ?? [];
        $overrides[$id] = $change + ($overrides[$id] ?? []);
        $this->settings->setJson(self::OVERRIDES, $overrides);
        $this->push();

        return array_values(array_filter($this->scenarios($engine), static fn (array $s) => $s['id'] === $id))[0];
    }

    /**
     * Sends the configuration to the node(s). A node that does not answer is skipped (the next push catches up) unless it is the local one.
     *
     * @param list<Node>|null $nodes
     *
     * @return array<string, array<string, mixed>> node id => result
     */
    public function push(?array $nodes = null, ?string $engine = null, ?string $requestId = null): array
    {
        $results = [];
        foreach ($nodes ?? $this->em->getRepository(Node::class)->findAll() as $node) {
            try {
                $results[$node->getId()] = $this->platform->call($node, 'ips.config.set', $this->args($engine ?? $this->ips->engineOf($node->getId())), $requestId === null ? null : mb_substr($requestId.'-'.$node->getId(), 0, 64));
            } catch (NexusdException $e) {
                ($node->isLocal() || $engine !== null) && throw $e;
            }
        }
        foreach ($results as $nodeId => $result) {
            $this->remember($nodeId, $result);
        }

        return $results;
    }

    /** @return array<string, mixed> arguments of `ips.config.set` */
    public function args(string $engine): array
    {
        $key = (string) $this->ips->section()->raw('console.enrollmentKey', '');
        $enabled = (bool) $this->ips->section()->raw('console.enabled');

        return [
            'engine' => $engine,
            'scenarios' => array_map(static fn (array $s) => array_filter(['id' => $s['id'], 'enabled' => $s['enabled'], 'maxRetry' => $s['maxRetry'], 'findTimeSeconds' => $s['findTimeSeconds'], 'banDurationSeconds' => $s['banDurationSeconds']], static fn (mixed $v) => $v !== null), $this->scenarios($engine)),
            'banDurationSeconds' => $this->ips->int('banDurationSeconds'),
            'allowlist' => $this->allowlist->cidrs(),
            'communityBlocklist' => $engine === 'crowdsec' && (bool) $this->ips->section()->raw('communityBlocklist'),
            'shareSignals' => $engine === 'crowdsec' && (bool) $this->ips->section()->raw('shareSignals'),
            'console' => $engine === 'crowdsec' && ($enabled || $key !== '') ? array_filter(['enabled' => $enabled, 'enrollmentKey' => $key !== '' ? $key : null], static fn (mixed $v) => $v !== null) : null,
            'protectedServices' => array_values((array) $this->ips->section()->raw('protectedServices')),
        ];
    }

    /** @return array<string, mixed> `IpsStatus` */
    public function status(?string $yourIp): array
    {
        $nodes = [];
        foreach ($this->em->getRepository(Node::class)->findAll() as $node) {
            $state = (array) ($this->ips->section()->raw('_state.nodes', [])[$node->getId()] ?? []);
            $engine = $this->ips->engineOf($node->getId());
            try {
                $this->platform->call($node, 'ips.decisions.list', ['active' => true, 'limit' => 1]);
                $healthy = true;
            } catch (NexusdException) {
                $healthy = false;
            }
            $community = $this->em->createQuery('SELECT MAX(d.createdAt) FROM '.IpsDecision::class." d WHERE d.origin = 'community'")->getSingleScalarResult();
            $nodes[] = [
                'nodeId' => $node->getId(), 'nodeName' => $node->getName(), 'engine' => $engine, 'version' => $state['version'] ?? null, 'healthy' => $healthy,
                'activeDecisions' => (int) $this->em->createQuery('SELECT COUNT(d.id) FROM '.IpsDecision::class.' d WHERE d.active = true AND d.expiresAt > :n')->setParameter('n', new \DateTimeImmutable())->getSingleScalarResult(),
                'lastCommunitySyncAt' => $engine === 'crowdsec' && $community !== null ? (new \DateTimeImmutable((string) $community))->format('Y-m-d\TH:i:s\Z') : null,
                'bouncers' => ['edge', 'nftables'], 'consoleEnrolled' => (bool) ($state['consoleEnrolled'] ?? false), 'diagnosis' => null,
            ];
        }

        return ['yourIp' => $yourIp, 'nodes' => $nodes];
    }

    /**
     * Plan of an engine switch: what is taken over, what is lost, the short gap.
     *
     * @param list<Node> $nodes
     */
    public function switchPlan(string $to, array $nodes): Plan
    {
        $from = $this->ips->engine();
        $active = $this->em->createQuery('SELECT d FROM '.IpsDecision::class.' d WHERE d.active = true AND d.expiresAt > :n')->setParameter('n', new \DateTimeImmutable())->getResult();
        $carried = count(array_filter($active, static fn (IpsDecision $d) => in_array($d->origin, $to === 'fail2ban' ? ['manual', 'local'] : ['manual', 'local', 'community', 'console'], true)));
        $lost = $to === 'fail2ban' ? ['community_blocklist', 'console', 'scenarios_without_jail'] : ['jail_filters'];
        $steps = [['plan.ips_switch_engine', ['from' => $from, 'to' => $to, 'nodes' => count($nodes)]], ['plan.ips_decisions_carried', ['count' => $carried]]];
        $steps[] = ['plan.ips_features_lost', ['list' => implode(',', $lost)]];
        $steps[] = ['plan.ips_gap_seconds', ['seconds' => 5]];

        return new Plan('ips.engine.switch', $steps);
    }

    private function remember(string $nodeId, array $result): void
    {
        $state = (array) $this->ips->section()->raw('_state.nodes', []);
        $state[$nodeId] = ['version' => is_string($result['version'] ?? null) ? $result['version'] : ($state[$nodeId]['version'] ?? null), 'consoleEnrolled' => (bool) ($result['consoleEnrolled'] ?? false)];
        $this->ips->section()->put('_state.nodes', $state);
    }
}
