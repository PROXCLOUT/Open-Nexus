<?php

declare(strict_types=1);

namespace App\Audit;

use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * An https receiver: `PUT <url>/<name>` with a bearer token. Delete protection is tested by trying to delete the test object: a receiver that
 * accepts the deletion is refused (401/403/405 = refused). The control plane only ever writes.
 */
final class HttpsExportTransport implements ExportTransport
{
    public function __construct(private readonly HttpClientInterface $http)
    {
    }

    public function type(): string
    {
        return 'https';
    }

    public function check(array $config): array
    {
        $name = 'nexus-audit-test-'.bin2hex(random_bytes(4)).'.txt';
        $checks = [];
        try {
            $this->request('PUT', $config, $name, 'OpenNexus audit export test');
            $checks[] = ['id' => 'reachable', 'ok' => true];
            $checks[] = ['id' => 'write', 'ok' => true];
        } catch (\Throwable $e) {
            return [['id' => 'reachable', 'ok' => $e instanceof \RuntimeException, 'detail' => $e->getMessage()], ['id' => 'write', 'ok' => false, 'detail' => $e->getMessage()], ['id' => 'delete_protected', 'ok' => false], ['id' => 'credentials_write_only', 'ok' => false]];
        }
        try {
            $this->request('DELETE', $config, $name);
            $refused = false; // the deletion went through: not protected
        } catch (\RuntimeException) {
            $refused = true;
        } catch (\Throwable) {
            $refused = false;
        }
        $checks[] = ['id' => 'delete_protected', 'ok' => $refused, 'detail' => $refused ? '' : 'the receiver accepts deletions'];
        $checks[] = ['id' => 'credentials_write_only', 'ok' => $refused];

        return $checks;
    }

    public function write(array $config, string $name, string $content): void
    {
        $this->request('PUT', $config, $name, $content);
    }

    /** @param array{target: array<string, mixed>, credentials: array<string, string>} $config */
    private function request(string $method, array $config, string $name, ?string $body = null): void
    {
        $url = rtrim((string) ($config['target']['url'] ?? ''), '/').'/'.rawurlencode($name);
        str_starts_with($url, 'https://') || throw new \RuntimeException('only https targets are allowed');
        $headers = ['Authorization' => 'Bearer '.($config['credentials']['bearerToken'] ?? '')];
        $response = $this->http->request($method, $url, ['headers' => $headers, 'body' => $body ?? '', 'timeout' => 15, 'max_redirects' => 0]);
        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300) {
            throw new \RuntimeException('HTTP '.$status);
        }
    }
}
