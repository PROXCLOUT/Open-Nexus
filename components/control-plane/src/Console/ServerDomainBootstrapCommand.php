<?php

declare(strict_types=1);

namespace App\Console;

use App\Api\ProblemException;
use App\Audit\Audit;
use App\Domain\ServerDomains;
use App\Entity\DnsProvider;
use App\Entity\Job;
use App\Entity\ServerDomain;
use App\Hosting\Dns\DnsBackend;
use App\Hosting\HostingErrors;
use App\Job\JobQueue;
use App\Node\Nodes;
use App\Security\Secrets;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Installer hook (ADR-0019): connects the default server domain (e.g. `apps.<base>`) of the local node with a Cloudflare token that is
 * read from standard input (never an argument or the environment). Does what `POST /system/nodes/{id}/domains` does, without a login:
 * the provider (token encrypted), the server domain as default, the same `serverdomain.connect` job. Idempotent.
 *
 * Exit codes: 0 done or already there, 1 refused (name, token), 2 node not reachable / not ready (the installer goes on, connect it in the panel).
 * Works with the `dns` module off: it uses neither the DNS controllers nor `dns.*` jobs.
 */
#[AsCommand('nexus:server-domain:bootstrap', 'Connect the default server domain of the local node (Cloudflare token from standard input)')]
final readonly class ServerDomainBootstrapCommand
{
    private const PROVIDER_NAME = 'Cloudflare (Installer)';

    public function __construct(
        private EntityManagerInterface $em,
        private ServerDomains $serverDomains,
        private Secrets $secrets,
        private DnsBackend $backend,
        private Nodes $nodes,
        private JobQueue $jobs,
        private Audit $audit,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('Server domain, e.g. apps.example.com')] string $hostname,
        #[Option('Read the Cloudflare API token (Zone > DNS > Edit) from standard input')] bool $tokenStdin = false,
        #[Option('DNS zone at the provider (default: the parents of the name are tried)')] ?string $zone = null,
    ): int {
        if (!$tokenStdin) {
            $io->error('Das Token wird nur über die Standardeingabe gelesen (--token-stdin).');

            return 1;
        }

        return $this->run($io, $hostname, trim((string) stream_get_contents(\STDIN)), $zone);
    }

    public function run(SymfonyStyle $io, string $hostname, #[\SensitiveParameter] string $token, ?string $zone = null): int
    {
        $hostname = mb_strtolower(rtrim(trim($hostname), '.'));
        $existing = $this->em->getRepository(ServerDomain::class)->findOneBy(['hostname' => $hostname]);
        if ($existing !== null) {
            if ($existing->getStatus() === 'error' || (!$existing->isReady() && !$this->connectPending($existing))) {
                // a failed (or never started) connect is tried again: every step of the job is idempotent
                $this->jobs->enqueue('serverdomain.connect', JobQueue::SYSTEM, $existing->getHostname(), ['serverDomainId' => $existing->getId()], null, ['type' => 'server_domain', 'id' => $existing->getId()]);
                $io->writeln("Die Domain {$hostname} war nicht verbunden (Status: {$existing->getStatus()}). Der Verbindungsauftrag läuft erneut.");

                return 0;
            }
            $io->writeln("Die Domain {$hostname} ist schon verbunden (Status: {$existing->getStatus()}). Nichts zu tun.");

            return 0;
        }
        if ($token === '' || preg_match('/\s/', $token) === 1 || strlen($token) > 512) {
            $io->error('Das Token auf der Standardeingabe ist leer oder ungültig.');

            return 1;
        }

        try {
            $node = $this->em->find(\App\Entity\Node::class, $this->nodes->local()->getId()) ?? throw new \RuntimeException("no local node"); // managed copy (the Nodes cache may predate a cleared entity manager)
            $hostname = $this->serverDomains->normalize($hostname);
            $provider = $this->provider($token);
        } catch (ProblemException $e) {
            $io->error("Abgelehnt: {$e->errorCode}".($e->errorCode === 'dns.provider_auth_failed' ? ' (Cloudflare-Token ungültig oder ohne Recht Zone > DNS > Edit)' : ''));

            return $e->status >= 500 ? 2 : 1;
        } catch (\Throwable $e) {
            $io->warning('Der Server ist noch nicht bereit ('.$e::class.'). Bitte später im Panel verbinden: Einstellungen > Server > Domains.');

            return 2;
        }

        $domain = new ServerDomain($node, $hostname, $provider->getId(), 'temporary', true, false);
        $domain->setZone($zone === null ? null : mb_strtolower($zone));
        $this->em->persist($domain);
        foreach ($this->serverDomains->ofNode($node) as $other) {
            $other->change($other->getId() === $domain->getId(), $other->isCustomerSelectable());
        }
        $this->em->flush();
        $this->audit->record(JobQueue::SYSTEM, 'server_domain.connect_requested', $hostname, ['nodeId' => $node->getId(), 'serverDomainId' => $domain->getId(), 'provider' => 'cloudflare', 'source' => 'installer']);
        $this->jobs->enqueue('serverdomain.connect', JobQueue::SYSTEM, $hostname, ['serverDomainId' => $domain->getId()], null, ['type' => 'server_domain', 'id' => $domain->getId()]);
        $io->success("Server-Domain {$hostname} wird verbunden (Platzhalter-Eintrag und -Zertifikat, dauert wenige Minuten).");

        return 0;
    }

    /** Is a connect job queued or running for the domain? (a waiting `verifying` domain is continued by the reconcile run) */
    private function connectPending(ServerDomain $domain): bool
    {
        foreach ($this->em->getRepository(Job::class)->findBy(['type' => 'serverdomain.connect', 'status' => ['queued', 'running']]) as $job) {
            if (($job->getPayload()['serverDomainId'] ?? null) === $domain->getId()) {
                return true;
            }
        }

        return $domain->getStatus() === 'verifying';
    }

    /** The installer's Cloudflare provider: reused when it exists, else created with the token encrypted and verified like the API does. */
    private function provider(#[\SensitiveParameter] string $token): DnsProvider
    {
        $provider = $this->em->getRepository(DnsProvider::class)->findOneBy(['name' => self::PROVIDER_NAME, 'type' => 'cloudflare']);
        if ($provider !== null) {
            return $provider;
        }
        $provider = new DnsProvider(self::PROVIDER_NAME, 'cloudflare', $this->secrets->encrypt($token), mb_substr($token, 0, 4));
        foreach (HostingErrors::guard(fn () => $this->backend->test($provider)) as $check) {
            $check['ok'] || throw new ProblemException(($check['code'] ?? '') === 'dns.provider_unreachable' ? 502 : 422, $check['code'] ?? 'dns.provider_auth_failed');
        }
        $provider->recordCheck(true, null);
        $this->em->persist($provider);
        $this->em->flush();

        return $provider;
    }
}
