<?php

declare(strict_types=1);

namespace App\Monitoring;

use App\Notification\Delivery\UrlGuard;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\TimeoutExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Checks from the control plane (the `builtin` location): `http` (Symfony HttpClient), `tcp` and `tls_expiry` (stream sockets); `dns` is not supported.
 *
 * SSRF guard (same idea as `UrlGuard` for webhooks): every address of the target must be public, otherwise nothing is sent. The connection goes to the
 * vetted address only (no second DNS lookup, so rebinding cannot slip past), every redirect target is vetted the same way, and only the first 64 KiB
 * of an answer are read to look for `expectedBody`: the text is compared and thrown away, never stored. Private targets are only reachable with the
 * development flag (`NEXUS_WEBHOOK_ALLOW_PRIVATE`, ignored when not in debug) or for platform monitors of operators.
 */
final readonly class NetworkProbe implements Probe
{
    private const BODY_LIMIT = 65536;
    private const MAX_REDIRECTS = 5;

    public function __construct(
        private HttpClientInterface $http,
        #[Autowire('%env(bool:NEXUS_WEBHOOK_ALLOW_PRIVATE)%')]
        private bool $devAllowPrivate = false,
        #[Autowire('%kernel.debug%')]
        private bool $debug = false,
        private ?\Closure $resolver = null,
    ) {
    }

    public function run(string $type, array $spec, bool $allowPrivate): ProbeResult
    {
        $allowPrivate = $allowPrivate || ($this->devAllowPrivate && $this->debug);
        $timeout = max(1, min(30, (int) ($spec['timeoutSeconds'] ?? 10)));

        return match ($type) {
            'http' => $this->http($spec, $timeout, $allowPrivate),
            'tcp' => $this->tcp($spec, $timeout, $allowPrivate),
            'tls_expiry' => $this->tls($spec, $timeout, $allowPrivate),
            default => ProbeResult::failed('other'),
        };
    }

    private function http(array $spec, int $timeout, bool $allowPrivate): ProbeResult
    {
        $url = (string) ($spec['url'] ?? '');
        $method = ($spec['method'] ?? 'GET') === 'HEAD' ? 'HEAD' : 'GET';
        $follow = ($spec['followRedirects'] ?? true) !== false;
        $expected = array_map('intval', $spec['expectedStatus'] ?? [200]) ?: [200];
        $needle = isset($spec['expectedBody']) && $spec['expectedBody'] !== '' ? (string) $spec['expectedBody'] : null;
        $started = hrtime(true);

        for ($hop = 0; $hop <= self::MAX_REDIRECTS; ++$hop) {
            $parts = parse_url($url);
            if ($parts === false || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || !isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
                return ProbeResult::failed('other');
            }
            $host = trim($parts['host'], '[]');
            $ips = $this->addresses($host, $allowPrivate);
            if ($ips === null) {
                return ProbeResult::failed('other'); // refused by the SSRF guard: nothing was sent
            }
            if ($ips === []) {
                return ProbeResult::failed('dns_failed');
            }
            $options = ['timeout' => $timeout, 'max_duration' => $timeout * 2, 'max_redirects' => 0, 'headers' => ['User-Agent' => 'OpenNexus-Monitor/1.0']];
            if (!filter_var($host, FILTER_VALIDATE_IP)) {
                $options['resolve'] = [$host => $ips[0]];
            }

            try {
                $response = $this->http->request($method, $url, $options);
                $status = $response->getStatusCode();
                if ($follow && $status >= 300 && $status < 400 && ($location = $response->getHeaders(false)['location'][0] ?? null) !== null) {
                    $url = self::absolute($url, $location);
                    $response->cancel();
                    continue;
                }
                $ms = (int) round((hrtime(true) - $started) / 1_000_000);
                if (!in_array($status, $expected, true)) {
                    $response->cancel();

                    return ProbeResult::failed('unexpected_status', $ms, $status);
                }
                if ($needle !== null && $method === 'GET') {
                    $found = false;
                    $read = '';
                    $total = 0;
                    foreach ($this->http->stream($response) as $chunk) {
                        $total += strlen($content = $chunk->getContent());
                        $read .= $content;
                        if (str_contains($read, $needle)) {
                            $found = true;
                            break;
                        }
                        if ($total >= self::BODY_LIMIT) {
                            break;
                        }
                        $read = substr($read, -strlen($needle)); // keep only the overlap: the text is never accumulated
                    }
                    $response->cancel();
                    unset($read);
                    if (!$found) {
                        return ProbeResult::failed('unexpected_body', $ms, $status);
                    }
                } else {
                    $response->cancel();
                }

                return new ProbeResult(true, $ms, $status);
            } catch (TimeoutExceptionInterface) {
                return ProbeResult::failed('timeout');
            } catch (TransportExceptionInterface $e) {
                return ProbeResult::failed(self::classify($e->getMessage()));
            } catch (\Throwable) {
                return ProbeResult::failed('other');
            }
        }

        return ProbeResult::failed('other'); // too many redirects
    }

    private function tcp(array $spec, int $timeout, bool $allowPrivate): ProbeResult
    {
        $host = (string) ($spec['host'] ?? '');
        $port = (int) ($spec['port'] ?? 0);
        $ips = $this->addresses($host, $allowPrivate);
        if ($ips === null || $port < 1 || $port > 65535) {
            return ProbeResult::failed('other');
        }
        if ($ips === []) {
            return ProbeResult::failed('dns_failed');
        }
        $started = hrtime(true);
        $socket = @stream_socket_client(self::endpoint('tcp', $ips[0], $port), $errno, $error, $timeout);
        $ms = (int) round((hrtime(true) - $started) / 1_000_000);
        if ($socket === false) {
            return ProbeResult::failed($ms >= $timeout * 1000 - 50 ? 'timeout' : ($errno === 111 || stripos($error, 'refused') !== false ? 'connection_refused' : 'timeout'), $ms);
        }
        fclose($socket);

        return new ProbeResult(true, $ms);
    }

    private function tls(array $spec, int $timeout, bool $allowPrivate): ProbeResult
    {
        $host = (string) ($spec['host'] ?? '');
        $port = (int) ($spec['port'] ?? 443);
        $ips = $this->addresses($host, $allowPrivate);
        if ($ips === null || $port < 1 || $port > 65535) {
            return ProbeResult::failed('other');
        }
        if ($ips === []) {
            return ProbeResult::failed('dns_failed');
        }
        $started = hrtime(true);
        $verified = true;
        $socket = $this->tlsConnect($ips[0], $port, $host, $timeout, true, $errno, $error);
        if ($socket === false) { // not trusted (expired, wrong name, self-signed): still read the certificate for the days left
            $verified = false;
            $socket = $this->tlsConnect($ips[0], $port, $host, $timeout, false, $errno, $error);
        }
        $ms = (int) round((hrtime(true) - $started) / 1_000_000);
        if ($socket === false) {
            return ProbeResult::failed($errno === 111 ? 'connection_refused' : ($ms >= $timeout * 1000 - 50 ? 'timeout' : 'tls_invalid'), $ms);
        }
        $cert = stream_context_get_params($socket)['options']['ssl']['peer_certificate'] ?? null;
        fclose($socket);
        $parsed = $cert === null ? false : openssl_x509_parse($cert);
        if ($parsed === false) {
            return ProbeResult::failed('tls_invalid', $ms);
        }
        $days = (int) floor(($parsed['validTo_time_t'] - time()) / 86400);

        return $verified && $days >= 0 ? new ProbeResult(true, $ms, null, null, $days) : ProbeResult::failed('tls_invalid', $ms, null, $days);
    }

    /** @return resource|false */
    private function tlsConnect(string $ip, int $port, string $host, int $timeout, bool $verify, ?int &$errno, ?string &$error): mixed
    {
        $context = stream_context_create(['ssl' => ['capture_peer_cert' => true, 'verify_peer' => $verify, 'verify_peer_name' => $verify, 'peer_name' => $host, 'SNI_enabled' => true, 'SNI_server_name' => $host]]);

        return @stream_socket_client(self::endpoint('tls', $ip, $port), $errno, $error, $timeout, STREAM_CLIENT_CONNECT, $context);
    }

    private static function endpoint(string $scheme, string $ip, int $port): string
    {
        return $scheme.'://'.(str_contains($ip, ':') ? '['.$ip.']' : $ip).':'.$port;
    }

    /**
     * The addresses of a host, all vetted. null = at least one address is not public (and private targets are not allowed), [] = no answer.
     *
     * @return list<string>|null
     */
    private function addresses(string $host, bool $allowPrivate): ?array
    {
        $ips = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : $this->resolve($host);
        foreach ($ips as $ip) {
            if (!$allowPrivate && !UrlGuard::isPublic($ip)) {
                return null;
            }
        }

        return $ips;
    }

    /** @return list<string> */
    private function resolve(string $host): array
    {
        if ($this->resolver !== null) {
            return ($this->resolver)($host);
        }
        $ips = [];
        foreach (@dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $record) {
            $ips[] = $record['ip'] ?? $record['ipv6'] ?? null;
        }
        if ($ips === []) { // names from the hosts file (localhost, development)
            $ips = @gethostbynamel($host) ?: [];
        }

        return array_values(array_filter($ips));
    }

    private static function classify(string $message): string
    {
        $m = strtolower($message);

        return match (true) {
            str_contains($m, 'resolve') || str_contains($m, 'name or service') => 'dns_failed',
            str_contains($m, 'refused') => 'connection_refused',
            str_contains($m, 'ssl') || str_contains($m, 'tls') || str_contains($m, 'certificate') => 'tls_invalid',
            str_contains($m, 'timed out') || str_contains($m, 'timeout') => 'timeout',
            default => 'other',
        };
    }

    private static function absolute(string $base, string $location): string
    {
        if (preg_match('#^https?://#i', $location) === 1) {
            return $location;
        }
        $parts = parse_url($base);
        $origin = $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
        if (str_starts_with($location, '//')) {
            return $parts['scheme'].':'.$location;
        }

        return $origin.(str_starts_with($location, '/') ? $location : '/'.$location);
    }
}
