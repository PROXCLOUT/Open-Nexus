<?php

declare(strict_types=1);

namespace App\Hosting\Mail;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Filters;
use App\Api\Op;
use App\Api\Page;
use App\Api\Plan;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\MailDomain;
use App\Entity\MailServer;
use App\Entity\Node;
use App\Entity\User;
use App\Hosting\ConditionalReauth;
use App\Hosting\Dns\Lookup;
use App\Hosting\HostingDiagnosis;
use App\Hosting\HostingErrors;
use App\Hosting\Platform;
use App\Job\JobQueue;
use App\Node\PublicAddresses;
use App\Security\Secrets;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Mail servers (operators): the cell `p-mail` on a node or an external provider. Relay credentials are write-only. */
final class MailServerController extends ApiController
{
    private const HOSTNAME = '/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$/';
    private const CHECK_IDS = ['smtp_listening' => 'port25_inbound', 'outbound25' => 'port25_outbound', 'submission' => 'submission', 'imaps' => 'imaps', 'tls_valid' => 'tls', 'rspamd' => 'rspamd'];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Platform $platform,
        private readonly MailDomains $domains,
        private readonly Secrets $secrets,
        private readonly ConditionalReauth $reauth,
        private readonly JobQueue $jobs,
        private readonly Lookup $lookup,
        private readonly Audit $audit,
        private readonly MailRelayTester $relayTester,
        private readonly MailHostDns $hostDns,
        private readonly PublicAddresses $addresses,
        #[Autowire('%env(NEXUS_BASE_DOMAIN)%')]
        private readonly string $baseDomain,
    ) {
    }

    #[Op('GET', '/mail/servers', 'listMailServers', 'mailserver.read')]
    public function list(Request $request): JsonResponse
    {
        $qb = Filters::apply($this->em->createQueryBuilder()->select('s')->from(MailServer::class, 's'), $request, ['type' => 's.type', 'status' => 's.status']);

        return $this->json(Page::from($request)->query($qb, 's', ['s.name', 's.hostname'], ['name' => 's.name', 'hostname' => 's.hostname', 'createdAt' => 's.createdAt'], 'name', $this->view(...)));
    }

    #[Op('POST', '/mail/servers', 'createMailServer', 'mailserver.manage')]
    public function create(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $b = Body::from($request);
        $type = $b->string('type');
        in_array($type, MailServer::TYPES, true) || throw ProblemException::invalid('type', 'one of: '.implode(', ', MailServer::TYPES));
        $name = $b->string('name', 1, 80);
        $this->em->getRepository(MailServer::class)->findOneBy(['name' => $name]) === null || throw ProblemException::conflict('mailserver.exists');
        $hostname = $this->hostname($b->string('hostname', 3, 253));
        $nodeId = $type === 'external-provider' ? null : $this->platform->node($type === 'local-cell' ? null : ($b->optionalString('nodeId', 1, 26) ?? throw ProblemException::invalid('nodeId', 'required')))->getId();
        $managed = $type === 'external-provider' ? false : ($b->optionalBool('managedMailboxes') ?? true);
        $server = new MailServer($name, $type, $nodeId, $hostname, $this->relay($b->optionalObject('relay'), null), $b->optionalInt('sendLimitPerHour', 1, 100000) ?? 500, $managed, $b->optionalBool('isDefault') ?? false);
        $server->isDefault() && $this->clearDefault();
        $this->em->persist($server);
        $this->em->flush();

        return $this->accepted($this->jobs->enqueue('mail.server_create', $user, $name, ['serverId' => $server->getId()], null, ['type' => 'mailserver', 'id' => $server->getId()]));
    }

    /**
     * "Mail-Server einrichten": the local server `p-mail` on this node with the usual defaults (job `mail.server_create`:
     * `platform.cell.ensure {role: mail}`, certificate, `node.ports.set`). The host name defaults to the public host name of the node, else `mail.<base domain>`.
     */
    #[Op('POST', '/mail/servers/local', 'setupLocalMailServer', 'mailserver.manage')]
    public function setupLocal(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $b = Body::from($request);
        $this->em->getRepository(MailServer::class)->findOneBy(['type' => 'local-cell']) === null || throw ProblemException::conflict('mailserver.exists');
        $node = $this->platform->node(null);
        $hostname = $this->hostname($b->optionalString('hostname', 3, 253) ?? $node->getPublicHostname() ?? 'mail.'.$this->baseDomain);
        $server = new MailServer('p-mail', 'local-cell', $node->getId(), $hostname, $this->relay(null, null), 500, true, true);
        $this->clearDefault($server);
        $this->em->persist($server);
        $this->em->flush();

        return $this->accepted($this->jobs->enqueue('mail.server_create', $user, $server->getName(), ['serverId' => $server->getId()], null, ['type' => 'mailserver', 'id' => $server->getId()]));
    }

    #[Op('GET', '/mail/servers/{mailServerId}', 'getMailServer', 'mailserver.read')]
    public function show(string $mailServerId): JsonResponse
    {
        return $this->json($this->view($this->find($mailServerId)));
    }

    #[Op('PATCH', '/mail/servers/{mailServerId}', 'updateMailServer', 'mailserver.manage')]
    public function update(string $mailServerId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $server = $this->find($mailServerId);
        $b = Body::from($request);
        $relayInput = $b->optionalObject('relay');
        ($b->has('hostname') || $relayInput !== null && (array_key_exists('password', $relayInput) || array_key_exists('username', $relayInput))) && $this->reauth->require($request, $user);
        $name = $b->optionalString('name', 1, 80);
        $existing = $name === null ? null : $this->em->getRepository(MailServer::class)->findOneBy(['name' => $name]);
        $existing === null || $existing->getId() === $server->getId() || throw ProblemException::conflict('mailserver.exists');
        $b->has('type') && $b->optionalString('type') !== $server->getType() && throw ProblemException::invalid('type', 'immutable');

        $server->change($name, $b->has('hostname') ? $this->hostname($b->string('hostname', 3, 253)) : null, $relayInput === null ? null : $this->relay($relayInput, $server->getRelay()), $b->optionalInt('sendLimitPerHour', 1, 100000), $b->optionalBool('isDefault'));
        $server->isDefault() && $this->clearDefault($server);
        $this->em->flush();
        if ($relayInput !== null) {
            // never the password: only that it changed
            $this->audit->log('mail.relay.updated', [
                'category' => 'configuration', 'actor' => ['type' => 'user', 'id' => $user->getId()], 'resource' => ['type' => 'mailserver', 'id' => $server->getId()],
                'metadata' => ['mode' => $server->getRelay()['mode'], 'host' => (string) $server->getRelay()['host'], 'port' => (int) $server->getRelay()['port'], 'passwordChanged' => array_key_exists('password', $relayInput)],
            ]);
        }
        $b->has('hostname') && $this->hostDns->publish($server);
        // the relay lives in the Postfix of the cell: without this push it keeps delivering directly (real host 2026-11-26: queue "deferred: timeout")
        if ($relayInput !== null && !$server->isExternal()) {
            foreach ($this->em->getRepository(MailDomain::class)->findBy(['server' => $server, 'status' => ['active', 'degraded']]) as $domain) {
                HostingErrors::guard(fn () => $this->domains->push($domain));
            }
        }

        return $this->json($this->view($server));
    }

    /** Sends a test message through the relay (smarthost) of the server; the answer never contains credentials */
    #[Op('POST', '/mail/servers/{mailServerId}/relay/test', 'testMailRelay', 'mailserver.manage')]
    public function testRelay(string $mailServerId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $server = $this->find($mailServerId);
        $to = Body::from($request)->email('to');
        $recipient = $this->em->getRepository(User::class)->findOneBy(['email' => $to]);
        $recipient instanceof User && $recipient->grants()->operator || throw ProblemException::invalid('to', 'operator');
        $this->relayTester->send($server, $to);
        $this->audit->log('mail.relay.tested', [
            'category' => 'configuration', 'actor' => ['type' => 'user', 'id' => $user->getId()], 'resource' => ['type' => 'mailserver', 'id' => $server->getId()],
            'metadata' => ['host' => (string) $server->getRelay()['host'], 'port' => (int) $server->getRelay()['port']],
        ]);

        return $this->json(['sent' => true]);
    }

    #[Op('DELETE', '/mail/servers/{mailServerId}', 'deleteMailServer', 'mailserver.manage')]
    public function delete(string $mailServerId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $server = $this->find($mailServerId);
        $this->domainCount($server) > 0 && throw ProblemException::conflict('mailserver.in_use');

        return $this->planOrJob(
            $request,
            new Plan('mail.server.delete', [['plan.mail_server_delete', ['name' => $server->getName()]], 'plan.backup_before'], true),
            fn () => $this->jobs->enqueue('mail.server_delete', $user, $server->getName(), ['serverId' => $server->getId()], null, ['type' => 'mailserver', 'id' => $server->getId()]),
        );
    }

    #[Op('POST', '/mail/servers/{mailServerId}/check', 'checkMailServer', 'mailserver.manage')]
    public function check(string $mailServerId): JsonResponse
    {
        $server = $this->find($mailServerId);
        $checks = [];
        $hostA = [...$this->lookup->records($server->getHostname(), 'A'), ...$this->lookup->records($server->getHostname(), 'AAAA')];
        $checks[] = ['id' => 'hostname_dns', 'ok' => $hostA !== [], 'detail' => $hostA[0] ?? null, 'evidence' => null];
        if (!$server->isExternal()) {
            $selftest = HostingErrors::guard(fn () => $this->platform->call($this->domains->node($server), 'mail.selftest', ['hostname' => $server->getHostname()])['checks'] ?? []);
            foreach ($selftest as $c) {
                isset(self::CHECK_IDS[$c['id']]) && $checks[] = ['id' => self::CHECK_IDS[$c['id']], 'ok' => (bool) $c['ok'], 'detail' => $c['detail'] ?? null, 'evidence' => null];
            }
        }
        $failed = array_values(array_filter($checks, static fn (array $c) => !$c['ok']));
        $diagnosis = null;
        if ($failed !== []) {
            $map = ['port25_outbound' => 'mail.port25_blocked', 'port25_inbound' => 'mail.port25_blocked', 'hostname_dns' => 'mail.server_offline'];
            $diagnosis = HostingDiagnosis::of($map[$failed[0]['id']] ?? 'mail.server_offline', [], ['mailServerId' => $server->getId()]);
        }
        $server->setStatus($failed === [] ? 'online' : 'degraded');
        $server->setDiagnosis($diagnosis);
        $this->em->flush();

        return $this->json(['checkedAt' => gmdate('Y-m-d\TH:i:s\Z'), 'ok' => $failed === [], 'checks' => $checks, 'diagnosis' => $diagnosis]);
    }

    #[Op('PUT', '/mail/servers/{mailServerId}/replication', 'setMailReplication', 'mailserver.manage')]
    public function replication(string $mailServerId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $server = $this->find($mailServerId);
        $b = Body::from($request);
        $b->has('standbyServerId') || throw ProblemException::invalid('standbyServerId', 'required (null switches it off)');
        $standbyId = $b->optionalString('standbyServerId', 1, 26);
        $server->isExternal() && throw ProblemException::conflict('mail.replication_unsupported');
        $steps = [];
        if ($standbyId !== null) {
            $standby = $this->find($standbyId);
            $standby->isExternal() && throw new ProblemException(422, 'mail.replication_unsupported');
            $standby->getId() === $server->getId() && throw new ProblemException(422, 'mail.replication_same_node');
            $this->domains->node($standby)->getId() === $this->domains->node($server)->getId() && throw new ProblemException(422, 'mail.replication_same_node');
            $steps[] = ['plan.mail_replication_set', ['server' => $server->getName(), 'standby' => $standby->getName()]];
            $steps[] = 'plan.mail_standby_passive';
        } else {
            $steps[] = ['plan.mail_replication_off', ['server' => $server->getName()]];
        }

        return $this->planOrJob($request, new Plan('mail.replication.set', $steps), fn () => $this->jobs->enqueue('mail.replication_set', $user, $server->getName(), ['serverId' => $server->getId(), 'standbyServerId' => $standbyId], null, ['type' => 'mailserver', 'id' => $server->getId()]));
    }

    #[Op('GET', '/mail/servers/{mailServerId}/queue', 'getMailQueue', 'mailserver.read')]
    public function queue(string $mailServerId): JsonResponse
    {
        $server = $this->find($mailServerId);
        $server->isExternal() && throw ProblemException::conflict('mailserver.external');
        $q = HostingErrors::guard(fn () => $this->platform->call($this->domains->node($server), 'mail.queue.status'));

        return $this->json([
            'serverId' => $server->getId(), 'checkedAt' => gmdate('Y-m-d\TH:i:s\Z'), 'active' => (int) ($q['active'] ?? 0), 'deferred' => (int) ($q['deferred'] ?? 0), 'oldestAgeSeconds' => $q['oldestAgeSeconds'] ?? null,
            'topDeferReasons' => array_map(static fn (array $r) => ['reason' => (string) $r['reason'], 'count' => (int) $r['count']], $q['topDeferReasons'] ?? []),
            'replication' => $server->getReplication() + ['role' => 'none'],
        ]);
    }

    private function find(string $id): MailServer
    {
        return $this->em->find(MailServer::class, $id) ?? throw ProblemException::notFound('mailserver.not_found');
    }

    private function domainCount(MailServer $server): int
    {
        return $this->em->getRepository(MailDomain::class)->count(['server' => $server]) + $this->em->getRepository(MailDomain::class)->count(['standbyServer' => $server]);
    }

    /** @return array<string, mixed> */
    private function view(MailServer $server): array
    {
        $view = $server->toArray($this->domainCount($server));
        $node = $server->getNodeId() === null ? null : $this->em->find(Node::class, $server->getNodeId());
        $address = $server->isExternal() ? null : $this->addresses->of($node);
        $view['publicIp'] = $address['ipv4'] ?? $address['ipv6'] ?? null;

        return $view;
    }

    private function hostname(string $h): string
    {
        $h = strtolower(rtrim($h, '.'));

        return preg_match(self::HOSTNAME, $h) === 1 ? $h : throw ProblemException::invalid('hostname', 'hostname');
    }

    /**
     * @param array<string, mixed>|null $input
     * @param array<string, mixed>|null $current
     *
     * @return array{mode: string, host: string|null, port: int|null, username: string|null, password: string|null}
     */
    private function relay(?array $input, ?array $current): array
    {
        $base = $current ?? ['mode' => 'direct', 'host' => null, 'port' => null, 'username' => null, 'password' => null];
        if ($input === null) {
            return $base;
        }
        $b = Body::of($input);
        $mode = $b->optionalString('mode') ?? $base['mode'];
        in_array($mode, ['direct', 'smarthost'], true) || throw ProblemException::invalid('relay.mode', 'direct or smarthost');
        if ($mode === 'direct') {
            return ['mode' => 'direct', 'host' => null, 'port' => null, 'username' => null, 'password' => null];
        }
        $host = $b->has('host') ? $b->optionalString('host', 1, 253) : $base['host'];
        $host === null && throw ProblemException::invalid('relay.host', 'required for smarthost');
        $password = $b->has('password') ? $b->optionalString('password', 1, 512) : null;

        return ['mode' => 'smarthost', 'host' => $host, 'port' => $b->has('port') ? $b->optionalInt('port', 1, 65535) : ($base['port'] ?? 587), 'username' => $b->has('username') ? $b->optionalString('username', 1, 200) : $base['username'], 'password' => $password === null ? $base['password'] : $this->secrets->encrypt($password)];
    }

    private function clearDefault(?MailServer $except = null): void
    {
        foreach ($this->em->getRepository(MailServer::class)->findBy(['isDefault' => true]) as $other) {
            $other === $except || $other->change(null, null, null, null, false);
        }
    }
}
