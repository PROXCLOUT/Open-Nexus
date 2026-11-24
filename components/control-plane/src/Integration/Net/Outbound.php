<?php

declare(strict_types=1);

namespace App\Integration\Net;

use App\Entity\Integration;
use App\Integration\Render;
use App\Integration\Vault;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Contracts\HttpClient\Exception\TimeoutExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Every call of the control plane to an external system goes through here (actions, tests, cards, subscriptions). Per call: the SSRF guard
 * (https, public addresses, host of the integration), the connection goes to the vetted address only, no redirects, hard time and size limits,
 * the rate limit of the integration, and the authentication of the integration (secrets are read here and nowhere else).
 */
final class Outbound
{
    public const FORBIDDEN_HEADERS = ['authorization', 'cookie', 'host', 'content-length', 'transfer-encoding', 'connection', 'upgrade', 'te', 'trailer', 'proxy-authorization'];

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly EgressGuard $guard,
        private readonly Vault $vault,
        private readonly CacheItemPoolInterface $cache,
    ) {
    }

    /**
     * @param array<string, scalar|null> $query
     * @param array<string, string>      $headers
     *
     * @return array{status: int, headers: array<string, string>, body: string, json: mixed, durationMs: int}
     *
     * @throws OutboundFailure
     */
    public function send(Integration $integration, string $method, string $path, array $query = [], array $headers = [], mixed $body = null, string $contentType = 'json', ?int $timeout = null, int $maxBytes = 1048576, bool $retryAuth = true): array
    {
        $base = rtrim($integration->baseUrl, '/');
        $this->assertPath($path);
        $this->rateLimit($integration);
        $queryString = http_build_query(array_filter($query, static fn ($v) => $v !== null && $v !== ''), '', '&', PHP_QUERY_RFC3986);
        $raw = $this->encodeBody($body, $contentType, $headers, $method);

        $auth = $integration->auth;
        $authQuery = [];
        $authHeaders = [];
        $type = (string) ($auth['type'] ?? 'none');
        if ($type === 'api_key') {
            $key = $this->secret($integration, (string) $auth['secretRef']);
            ($auth['in'] ?? 'header') === 'query' ? $authQuery[(string) $auth['name']] = $key : $authHeaders[(string) $auth['name']] = $key;
        } elseif ($type === 'bearer') {
            $authHeaders['Authorization'] = 'Bearer '.$this->secret($integration, (string) $auth['secretRef']);
        } elseif ($type === 'basic') {
            $authHeaders['Authorization'] = 'Basic '.base64_encode((string) ($auth['username'] ?? '').':'.$this->secret($integration, (string) $auth['secretRef']));
        } elseif ($type === 'oauth2_client_credentials') {
            $authHeaders['Authorization'] = 'Bearer '.$this->oauthToken($integration, !$retryAuth);
        } elseif ($type === 'hmac') {
            $authHeaders += $this->sign($integration, $method, $path, $queryString, $raw ?? '');
        }

        $fullQuery = $queryString.($authQuery === [] ? '' : ($queryString === '' ? '' : '&').http_build_query($authQuery, '', '&', PHP_QUERY_RFC3986));
        $url = $base.$path.($fullQuery === '' ? '' : '?'.$fullQuery);
        $target = $this->guarded($integration, $url);

        $all = self::cleanHeaders($this->defaultHeaders($integration)) + [];
        foreach (self::cleanHeaders($headers) as $name => $value) {
            $all[$name] = $value;
        }
        foreach ($authHeaders as $name => $value) { // the authentication of the integration comes last and cannot be overridden by a template
            $all[$name] = $value;
        }
        $timeout ??= $integration->timeoutSeconds;
        [$status, $responseHeaders, $content, $duration] = $this->request($method, $url, $target, $all, $raw, $timeout, $maxBytes);
        if ($status === 401 && $type === 'oauth2_client_credentials' && $retryAuth) {
            return $this->send($integration, $method, $path, $query, $headers, $body, $contentType, $timeout, $maxBytes, false); // one renewal of the token
        }
        $decoded = str_contains($responseHeaders['content-type'] ?? '', 'json') || ($content !== '' && in_array($content[0], ['{', '['], true)) ? json_decode($content, true) : null;

        return ['status' => $status, 'headers' => $responseHeaders, 'body' => $content, 'json' => $decoded, 'durationMs' => $duration];
    }

    /** @throws OutboundFailure `integration.url_forbidden` when the base URL (or the token URL) is not allowed to be reached */
    public function check(Integration $integration, string $url): array
    {
        return $this->guarded($integration, $url);
    }

    /** @return list<string> host names the integration may talk to */
    public static function allowedHosts(Integration $integration): array
    {
        $own = strtolower((string) parse_url($integration->baseUrl, PHP_URL_HOST));

        return array_values(array_unique([$own, ...array_map('strtolower', $integration->egress)]));
    }

    /** Header names and values that cannot break the request apart (no line breaks, no forbidden names; the authentication of the integration is added after this, never passed through it) */
    public static function cleanHeaders(array $headers, bool $allowForbidden = false): array
    {
        $out = [];
        foreach ($headers as $name => $value) {
            if (is_string($name) && preg_match('/^[A-Za-z0-9-]{1,60}$/', $name) === 1 && ($allowForbidden || !in_array(strtolower($name), self::FORBIDDEN_HEADERS, true)) && is_scalar($value) && preg_match('/[\r\n\0]/', (string) $value) !== 1) {
                $out[$name] = (string) $value;
            }
        }

        return $out;
    }

    private function assertPath(string $path): void
    {
        // A path is a path: no host, no scheme, no `//`, no backslash, no line breaks (`host_in_path`)
        if ($path === '' || $path[0] !== '/' || str_starts_with($path, '//') || str_contains($path, '\\') || str_contains($path, '://') || preg_match('/[\r\n\0 ]/', $path) === 1 || str_contains($path, '/../') || str_ends_with($path, '/..')) {
            throw new OutboundFailure('integration.url_forbidden', ['reason' => 'host_in_path']);
        }
    }

    /** @return array{url: string, scheme: string, host: string, port: int, ips: list<string>} */
    private function guarded(Integration $integration, string $url): array
    {
        try {
            return $this->guard->check($url, self::allowedHosts($integration));
        } catch (UnsafeEgress $e) {
            throw new OutboundFailure('integration.url_forbidden', ['reason' => $e->reason]);
        }
    }

    /** At most `rateLimit.outboundPerMinute` calls per minute for the whole integration (actions, subscriptions, cards) */
    private function rateLimit(Integration $integration): void
    {
        $limit = (int) ($integration->rateLimit['outboundPerMinute'] ?? 60);
        $item = $this->cache->getItem('integration_out_'.$integration->id.'_'.intdiv(time(), 60));
        $count = $item->isHit() ? (int) $item->get() : 0;
        if ($count >= $limit) {
            throw new OutboundFailure('integration.rate_limited', ['limit' => $limit], true);
        }
        $this->cache->save($item->set($count + 1)->expiresAfter(120));
    }

    /**
     * @param array<string, string> $headers
     *
     * @return array{int, array<string, string>, string, int}
     */
    private function request(string $method, string $url, array $target, array $headers, ?string $raw, int $timeout, int $maxBytes): array
    {
        $tooLarge = false;
        $options = [
            'headers' => self::cleanHeaders($headers, true) + ['User-Agent' => 'OpenNexus-Integration', 'Accept' => 'application/json'],
            'timeout' => $timeout,
            'max_duration' => $timeout + 5,
            'max_redirects' => 0,
            'on_progress' => static function (int $downloaded) use ($maxBytes, &$tooLarge): void {
                if ($downloaded > $maxBytes) {
                    $tooLarge = true;
                    throw new \RuntimeException('response too large');
                }
            },
        ];
        if (!filter_var($target['host'], FILTER_VALIDATE_IP)) {
            $options['resolve'] = [$target['host'] => $target['ips'][0]]; // connect to the vetted address only
        }
        $raw !== null && $method !== 'GET' && $options['body'] = $raw;
        $started = hrtime(true);
        try {
            $response = $this->http->request($method, $url, $options);
            $status = $response->getStatusCode();
            $content = $response->getContent(false);
            $responseHeaders = [];
            foreach ($response->getHeaders(false) as $name => $values) {
                $responseHeaders[strtolower((string) $name)] = (string) ($values[0] ?? '');
            }
        } catch (TimeoutExceptionInterface) {
            throw new OutboundFailure('integration.timeout', [], true);
        } catch (TransportExceptionInterface|\RuntimeException $e) {
            throw $tooLarge ? new OutboundFailure('integration.response_too_large', ['limit' => $maxBytes]) : ($e instanceof OutboundFailure ? $e : new OutboundFailure('integration.unreachable', [], true));
        }
        strlen($content) > $maxBytes && throw new OutboundFailure('integration.response_too_large', ['limit' => $maxBytes]);

        return [$status, $responseHeaders, $content, (int) round((hrtime(true) - $started) / 1_000_000)];
    }

    /**
     * @param array<string, string> $headers set by reference: Content-Type
     */
    private function encodeBody(mixed $body, string $contentType, array &$headers, string $method): ?string
    {
        if ($body === null || $method === 'GET') {
            return null;
        }
        if ($contentType === 'form' && is_array($body)) {
            $headers['Content-Type'] = 'application/x-www-form-urlencoded';

            return http_build_query($body, '', '&', PHP_QUERY_RFC3986);
        }
        $headers['Content-Type'] = 'application/json';

        return is_string($body) ? $body : (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @return array<string, string> */
    private function defaultHeaders(Integration $integration): array
    {
        $out = [];
        foreach ($integration->defaultHeaders as $name => $value) {
            $out[$name] = (string) Render::value($value, [], fn (string $secret): string => $this->vault->get($integration, $secret) ?? throw new OutboundFailure('integration.secret_missing', ['name' => $secret]));
        }

        return $out;
    }

    private function secret(Integration $integration, string $name): string
    {
        return $this->vault->get($integration, $name) ?? throw new OutboundFailure('integration.secret_missing', ['name' => $name]);
    }

    /** `client_credentials` token, kept until shortly before it ends */
    private function oauthToken(Integration $integration, bool $fresh): string
    {
        $auth = $integration->auth;
        $key = 'integration_oauth_'.$integration->id;
        $item = $this->cache->getItem($key);
        if (!$fresh && $item->isHit()) {
            return (string) $item->get();
        }
        $tokenUrl = (string) ($auth['tokenUrl'] ?? '');
        $target = $this->guarded($integration, $tokenUrl);
        $form = ['grant_type' => 'client_credentials', 'client_id' => (string) ($auth['clientId'] ?? ''), 'client_secret' => $this->secret($integration, (string) $auth['secretRef'])]
            + (($auth['scopes'] ?? []) === [] ? [] : ['scope' => implode(' ', (array) $auth['scopes'])]);
        [$status, , $content] = $this->request('POST', $tokenUrl, $target, ['Content-Type' => 'application/x-www-form-urlencoded'], http_build_query($form, '', '&', PHP_QUERY_RFC3986), min($integration->timeoutSeconds, 15), 65536);
        $data = json_decode($content, true);
        if ($status >= 400 || !is_array($data) || !is_string($data['access_token'] ?? null) || $data['access_token'] === '') {
            throw new OutboundFailure('integration.auth_failed', ['httpStatus' => $status]);
        }
        $ttl = max(30, min(3600, (int) ($data['expires_in'] ?? 300)) - 30);
        $this->cache->save($item->set($data['access_token'])->expiresAfter($ttl));

        return $data['access_token'];
    }

    /** @return array<string, string> signature header (and timestamp header) of an outbound request */
    private function sign(Integration $integration, string $method, string $path, string $query, string $body): array
    {
        $auth = $integration->auth;
        $timestamp = (string) time();
        $values = ['method' => strtoupper($method), 'path' => $path, 'query' => $query, 'timestamp' => $timestamp, 'body' => $body];
        $parts = array_map(static fn (string $p): string => $values[$p] ?? '', array_values(array_filter((array) ($auth['signedParts'] ?? []), 'is_string')));
        $algorithm = ($auth['algorithm'] ?? 'hmac-sha256') === 'hmac-sha512' ? 'sha512' : 'sha256';
        $raw = hash_hmac($algorithm, implode("\n", $parts), $this->secret($integration, (string) $auth['secretRef']), true);
        $signature = match ($auth['signatureFormat'] ?? 'hex') {
            'base64' => base64_encode($raw),
            'prefixed_hex' => $algorithm.'='.bin2hex($raw),
            default => bin2hex($raw),
        };

        return [(string) $auth['header'] => $signature] + (in_array('timestamp', (array) ($auth['signedParts'] ?? []), true) ? ['X-Nexus-Timestamp' => $timestamp] : []);
    }
}
