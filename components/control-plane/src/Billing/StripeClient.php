<?php

declare(strict_types=1);

namespace App\Billing;

use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpException;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The only door to Stripe. The host is fixed (`api.stripe.com`, https): there is no URL from users or settings anywhere, so no SSRF surface.
 * No redirects are followed, time and size are limited, the key only leaves in the Authorization header, and errors are reduced to a code
 * (no text of the provider is passed on).
 */
class StripeClient
{
    public const BASE = 'https://api.stripe.com';
    private const MAX_BYTES = 2 * 1024 * 1024;

    public function __construct(private readonly HttpClientInterface $http, private readonly BillingConfig $config)
    {
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array<string, mixed>
     *
     * @throws BillingException
     */
    public function get(string $path, array $query = []): array
    {
        return $this->call('GET', $path, ['query' => $query]);
    }

    /**
     * @param array<string, mixed> $params nested arrays become `a[b][0]=c` as Stripe expects
     *
     * @return array<string, mixed>
     *
     * @throws BillingException
     */
    public function post(string $path, array $params = [], ?string $idempotencyKey = null): array
    {
        return $this->call('POST', $path, ['body' => $params, 'headers' => $idempotencyKey === null ? [] : ['Idempotency-Key' => $idempotencyKey]]);
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array<string, mixed>
     *
     * @throws BillingException
     */
    public function delete(string $path, array $query = []): array
    {
        return $this->call('DELETE', $path, ['query' => $query]);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private function call(string $method, string $path, array $options): array
    {
        $key = $this->config->secretKey() ?? throw new BillingException('billing.key_invalid');
        preg_match('#^/v1/[A-Za-z0-9_/.-]+$#', $path) === 1 || throw new \InvalidArgumentException('Invalid Stripe path');
        $options['headers'] = ($options['headers'] ?? []) + ['Authorization' => 'Bearer '.$key, 'Stripe-Version' => '2024-06-20'];
        $options += ['timeout' => 15, 'max_duration' => 25, 'max_redirects' => 0];
        try {
            $response = $this->http->request($method, self::BASE.$path, $options);
            $status = $response->getStatusCode();
            $raw = $response->getContent(false);
            if (strlen($raw) > self::MAX_BYTES) {
                throw new BillingException('billing.provider_error');
            }
            $data = json_decode($raw, true);
        } catch (HttpException) {
            throw new BillingException('billing.provider_unreachable');
        }
        if ($status === 401 || $status === 403) {
            throw new BillingException('billing.key_invalid');
        }
        if ($status === 404) {
            throw new BillingException('billing.provider_not_found');
        }
        if ($status >= 400 || !is_array($data)) {
            throw new BillingException($status >= 500 || $status === 429 ? 'billing.provider_unreachable' : 'billing.provider_error');
        }

        return $data;
    }
}
