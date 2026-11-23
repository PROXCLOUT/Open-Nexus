<?php

declare(strict_types=1);

namespace App\Hosting\Ingress;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Plan;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\Certificate;
use App\Entity\Domain;
use App\Entity\User;
use App\Event\Events;
use App\Hosting\Dns\Lookup;
use App\Hosting\HostingDiagnosis;
use App\Hosting\HostingErrors;
use App\Hosting\Platform;
use App\Nexusd\NexusdException;
use App\Security\Secrets;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Ingress (operators): how the world reaches the edge, `tunnel` (Cloudflare Tunnel, token write-only, `cloudflared` on the node) or `direct`
 * (public address). Tunnel hostnames in Cloudflare and their DNS records are NOT published yet (needs the Cloudflare API client): `published` stays false.
 */
final class IngressController extends ApiController
{
    private const ORIGIN_PORT = 8080;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly IngressSettings $settings,
        private readonly Platform $platform,
        private readonly Secrets $secrets,
        private readonly Events $events,
        private readonly Lookup $lookup,
        private readonly Audit $audit,
    ) {
    }

    #[Op('GET', '/system/ingress', 'getIngress', 'ingress.read')]
    public function show(): JsonResponse
    {
        return $this->json($this->view($this->refresh()));
    }

    #[Op('PUT', '/system/ingress', 'updateIngress', 'ingress.manage')]
    public function update(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $b = Body::from($request);
        $current = $this->settings->all();
        $configured = isset($current['configured']);
        $mode = $b->string('mode');
        in_array($mode, ['tunnel', 'direct'], true) || throw ProblemException::invalid('mode', 'tunnel or direct');
        $new = ['mode' => $mode, 'configured' => true] + $current;
        $new['mode'] = $mode;

        if ($mode === 'tunnel') {
            $token = $b->optionalString('tunnelToken', 20, 2048);
            $token === null && ($current['tunnelToken'] ?? null) === null && throw ProblemException::invalid('tunnelToken', 'required');
            $token === null || preg_match('/^[A-Za-z0-9_=-]{20,2048}$/', $token) === 1 || throw new ProblemException(422, 'ingress.token_invalid');
            $apiToken = $b->optionalString('apiToken', 1, 1024);
            $apiToken === null && ($current['apiToken'] ?? null) === null && throw ProblemException::invalid('apiToken', 'required');
            foreach (['accountId', 'tunnelId'] as $field) {
                $value = $b->has($field) ? $b->optionalString($field, 1, 100) : ($current[$field] ?? null);
                $value === null && throw ProblemException::invalid($field, 'required');
                $new[$field] = $value;
            }
            $token === null || $new['tunnelToken'] = $this->secrets->encrypt($token);
            $apiToken === null || $new['apiToken'] = $this->secrets->encrypt($apiToken);
        } else {
            foreach (['publicIPv4' => FILTER_FLAG_IPV4, 'publicIPv6' => FILTER_FLAG_IPV6] as $field => $flag) {
                $value = $b->has($field) ? $b->optionalString($field, 1, 45) : ($current[$field] ?? null);
                $value === null || filter_var($value, FILTER_VALIDATE_IP, $flag) !== false || throw ProblemException::invalid($field, 'IP address');
                $new[$field] = $value;
            }
            ($new['publicIPv4'] ?? null) === null && ($new['publicIPv6'] ?? null) === null && throw ProblemException::invalid('publicIPv4', 'publicIPv4 or publicIPv6 required');
        }

        if ($configured && ($current['mode'] ?? 'direct') !== $mode) {
            $steps = [['plan.ingress_switch', ['count' => count($this->hostnames()), 'mode' => $mode]]];
            if (!$b->confirmed()) {
                $b->has('confirm') && throw ProblemException::conflict('ingress.switch_needs_confirm');

                return $this->json((new Plan('ingress.update', $steps, false))->toArray());
            }
        }

        $this->apply($new, $user);
        $this->settings->save($new);
        $this->audit->record($user->getEmail(), 'settings.ingress', 'ingress', ['mode' => $mode]);

        return $this->json($this->view($this->refresh()));
    }

    #[Op('POST', '/system/ingress/test', 'testIngress', 'ingress.manage')]
    public function test(): JsonResponse
    {
        $settings = $this->settings->all();
        isset($settings['configured']) || throw ProblemException::conflict('ingress.not_configured');
        $checks = [];
        $tunnel = $settings['mode'] === 'tunnel';
        if ($tunnel) {
            $status = $this->status();
            $checks[] = ['id' => 'tunnel_connected', 'ok' => ($status['state'] ?? '') === 'connected', 'hostname' => null, 'detail' => (string) ($status['state'] ?? 'unknown')];
            $checks[] = ['id' => 'api_permissions', 'ok' => ($settings['apiToken'] ?? null) !== null, 'hostname' => null, 'detail' => null];
        }
        $cells = HostingErrors::guard(fn () => $this->platform->call(null, 'platform.cell.status', ['role' => 'edge'])['cells'] ?? []);
        $checks[] = ['id' => 'edge_cell', 'ok' => $cells !== [] && ($cells[0]['health'] ?? 'ok') === 'ok', 'hostname' => null, 'detail' => null];
        foreach ($this->hostnames() as $host) {
            $found = [...$this->lookup->records($host, 'A'), ...$this->lookup->records($host, 'AAAA'), ...$this->lookup->records($host, 'CNAME')];
            $checks[] = ['id' => 'hostname_dns', 'ok' => $found !== [], 'hostname' => $host, 'detail' => $found[0] ?? null];
            $cert = $this->em->getRepository(Certificate::class)->findOneBy(['hostname' => $host]);
            $checks[] = ['id' => 'hostname_tls', 'ok' => $cert?->getStatus() === 'issued', 'hostname' => $host, 'detail' => $cert?->getStatus()];
        }

        return $this->json(['ok' => array_filter($checks, static fn (array $c) => !$c['ok']) === [], 'checks' => $checks]);
    }

    /** `ingress.tunnel.set` (token goes to nexusd only), `node.ports.set` for the edge, the edge cell */
    private function apply(array $new, User $user): void
    {
        $tunnel = $new['mode'] === 'tunnel';
        HostingErrors::guard(function () use ($new, $tunnel): void {
            $this->platform->ensure(null, 'edge');
            $args = ['enabled' => $tunnel, 'originUrl' => 'http://127.0.0.1:'.self::ORIGIN_PORT];
            $tunnel && isset($new['tunnelToken']) && $args['tunnelToken'] = $this->secrets->decrypt($new['tunnelToken']);
            $this->platform->call(null, 'ingress.tunnel.set', $args);
            $forwards = $tunnel ? [] : [['role' => 'edge', 'proto' => 'tcp', 'hostPort' => 80, 'cellPort' => 80], ['role' => 'edge', 'proto' => 'tcp', 'hostPort' => 443, 'cellPort' => 443], ['role' => 'edge', 'proto' => 'udp', 'hostPort' => 443, 'cellPort' => 443]];
            $this->platform->call(null, 'node.ports.set', ['forwards' => $forwards]);
        });
    }

    /** @return array<string, mixed> the stored settings with the live tunnel state merged in */
    private function refresh(): array
    {
        $settings = $this->settings->all();
        if (($settings['mode'] ?? 'direct') !== 'tunnel' || !isset($settings['configured'])) {
            return $settings;
        }
        $status = $this->status();
        $state = (string) ($status['state'] ?? 'disconnected');
        $before = $settings['state'] ?? null;
        $settings = ['state' => $state, 'connections' => $status['connections'] ?? null, 'version' => $status['version'] ?? null, 'lastConnectedAt' => $status['lastConnectedAt'] ?? ($settings['lastConnectedAt'] ?? null)] + $settings;
        $settings['state'] = $state;
        if ($before !== $state) {
            $node = $this->platform->node()->getName();
            if ($state === 'connected' && $before !== null) {
                $this->events->publish('ingress.tunnel_recovered', ['node' => $node], [], 'ingress.tunnel_recovered:'.gmdate('YmdHi'));
            } elseif (in_array($state, ['error', 'stopped', 'connecting'], true) && $before === 'connected') {
                $this->events->publish('ingress.tunnel_down', ['node' => $node], [], 'ingress.tunnel_down:'.gmdate('YmdHi'));
            }
            $this->settings->save($settings);
        }

        return $settings;
    }

    /** @return array<string, mixed> */
    private function status(): array
    {
        try {
            return $this->platform->call(null, 'ingress.tunnel.status');
        } catch (NexusdException) {
            return ['state' => 'error'];
        }
    }

    /** @return list<string> hostnames of verified domains with a service */
    private function hostnames(): array
    {
        return array_values(array_map(static fn (Domain $d) => $d->getHostname(), array_filter($this->em->getRepository(Domain::class)->findAll(), static fn (Domain $d) => $d->isVerified() && $d->getService() !== null)));
    }

    /** @param array<string, mixed> $s @return array<string, mixed> `Ingress` */
    private function view(array $s): array
    {
        $configured = isset($s['configured']);
        $tunnel = ($s['mode'] ?? 'direct') === 'tunnel';
        $state = (string) ($s['state'] ?? 'unconfigured');
        $status = match (true) {
            !$configured => 'unconfigured',
            !$tunnel => 'connected',
            default => match ($state) { 'connected' => 'connected', 'connecting' => 'connecting', 'stopped' => 'disconnected', 'error' => 'error', default => 'disconnected' },
        };
        $diagnosis = $configured && $tunnel && in_array($status, ['disconnected', 'error'], true) ? HostingDiagnosis::of('ingress.tunnel_down') : null;
        $hostnames = [];
        foreach ($this->em->getRepository(Domain::class)->findAll() as $d) {
            if ($d->isVerified() && $d->getService() !== null) {
                $hostnames[] = ['hostname' => $d->getHostname(), 'domainId' => $d->getId(), 'published' => !$tunnel && $configured, 'dns' => $tunnel ? 'pending' : 'external', 'dnsTarget' => $tunnel && isset($s['tunnelId']) ? $s['tunnelId'].'.cfargotunnel.com' : null];
            }
        }

        return [
            'mode' => $s['mode'] ?? 'direct', 'status' => $status, 'diagnosis' => $diagnosis, 'tokenSet' => isset($s['tunnelToken']), 'apiTokenSet' => isset($s['apiToken']),
            'accountId' => $s['accountId'] ?? null, 'tunnelId' => $s['tunnelId'] ?? null, 'publicIPv4' => $s['publicIPv4'] ?? null, 'publicIPv6' => $s['publicIPv6'] ?? null,
            'connections' => $s['connections'] ?? null, 'cloudflaredVersion' => $s['version'] ?? null, 'lastConnectedAt' => $s['lastConnectedAt'] ?? null, 'hostnames' => $hostnames, 'mailAndDnsNote' => $tunnel,
        ];
    }
}
