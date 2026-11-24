<?php

declare(strict_types=1);

namespace App\Automation\Action;

use App\Automation\StepFailure;
use App\Notification\Delivery\UnsafeWebhookUrl;
use App\Notification\Delivery\UrlGuard;
use Symfony\Contracts\HttpClient\Exception\TimeoutExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Step `http`: a request to the outside. Only https, never to private or internal addresses (SSRF guard of the webhooks, connected to the vetted
 * address so a second DNS answer cannot redirect it), no redirects, bounded time and answer size. The answer is data and never an instruction.
 */
final readonly class HttpAction
{
    public const MAX_RESPONSE_BYTES = 262144;

    public function __construct(private HttpClientInterface $http, private UrlGuard $guard)
    {
    }

    /**
     * @param array<string, mixed> $config resolved config: method, url, headers, body, timeoutSeconds
     *
     * @return array{input: array<string, mixed>, output: array<string, mixed>}
     *
     * @throws StepFailure
     */
    public function run(array $config): array
    {
        $method = (string) $config['method'];
        $url = (string) $config['url'];
        try {
            $target = $this->guard->check($url);
        } catch (UnsafeWebhookUrl $e) {
            throw new StepFailure('automation.http_url_forbidden', ['reason' => $e->reason]);
        }
        $headers = [];
        foreach (is_array($config['headers'] ?? null) ? $config['headers'] : [] as $name => $value) {
            is_string($name) && is_scalar($value) && preg_match('/^[A-Za-z0-9-]{1,60}$/', $name) === 1 && !preg_match('/[\r\n]/', (string) $value) && $headers[$name] = (string) $value;
        }
        $options = ['timeout' => (int) ($config['timeoutSeconds'] ?? 10), 'max_duration' => (int) ($config['timeoutSeconds'] ?? 10) + 5, 'max_redirects' => 0, 'headers' => $headers + ['User-Agent' => 'OpenNexus-Automation'],
            'on_progress' => static function (int $downloaded): void {
                $downloaded > self::MAX_RESPONSE_BYTES && throw new StepFailure('automation.http_response_too_large');
            }];
        if (array_key_exists('body', $config) && $config['body'] !== null && $method !== 'GET') {
            if (is_array($config['body'])) {
                $options['json'] = $config['body'];
            } else {
                $options['body'] = (string) $config['body'];
            }
        }
        if (!filter_var($target['host'], FILTER_VALIDATE_IP)) {
            $options['resolve'] = [$target['host'] => $target['ips'][0]];
        }

        try {
            $response = $this->http->request($method, $url, $options);
            $status = $response->getStatusCode();
            $content = mb_substr($response->getContent(false), 0, 20000);
            $type = $response->getHeaders(false)['content-type'][0] ?? '';
        } catch (TimeoutExceptionInterface) {
            throw new StepFailure('automation.http_timeout', [], true);
        } catch (TransportExceptionInterface) {
            throw new StepFailure('automation.http_unreachable', [], true);
        }

        $input = ['method' => $method, 'url' => $url] + ($headers === [] ? [] : ['headers' => $headers]);
        if ($status >= 400) {
            throw new StepFailure('automation.http_status', ['status' => $status], $status >= 500 || $status === 429);
        }
        $decoded = str_contains($type, 'json') ? json_decode($content, true) : null;

        return ['input' => $input, 'output' => ['status' => $status, 'body' => is_array($decoded) ? $decoded : $content]];
    }
}
