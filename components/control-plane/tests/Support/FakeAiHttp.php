<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

/** The HTTP client of the KI providers in tests: answers from a queue of `MockResponse`s and records every request. Never touches the network. */
final class FakeAiHttp implements HttpClientInterface
{
    /** @var list<array{method: string, url: string, options: array<string, mixed>}> */
    public array $requests = [];
    /** @var list<MockResponse> */
    private array $queue = [];
    private MockHttpClient $inner;

    public function __construct()
    {
        $this->inner = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->requests[] = ['method' => $method, 'url' => $url, 'options' => $options];

            return array_shift($this->queue) ?? new MockResponse('', ['http_code' => 500]);
        });
    }

    /** @param array<string, mixed>|string $body */
    public function json(array|string $body, int $status = 200): void
    {
        $this->queue[] = new MockResponse(is_string($body) ? $body : json_encode($body), ['http_code' => $status, 'response_headers' => ['Content-Type: application/json']]);
    }

    /** @param list<string> $chunks raw body pieces of a streamed (SSE) answer */
    public function sse(array $chunks): void
    {
        $this->queue[] = new MockResponse($chunks, ['http_code' => 200, 'response_headers' => ['Content-Type: text/event-stream']]);
    }

    /** Any prepared answer, e.g. a redirect */
    public function queueRaw(MockResponse $response): void
    {
        $this->queue[] = $response;
    }

    public function status(int $status): void
    {
        $this->queue[] = new MockResponse('', ['http_code' => $status]);
    }

    public function reset(): void
    {
        $this->requests = [];
        $this->queue = [];
    }

    /** @return array<string, mixed> JSON body of the n-th request */
    public function body(int $index = 0): array
    {
        return json_decode((string) ($this->requests[$index]['options']['body'] ?? ''), true) ?? [];
    }

    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        return $this->inner->request($method, $url, $options);
    }

    public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
    {
        return $this->inner->stream($responses, $timeout);
    }

    public function withOptions(array $options): static
    {
        return $this;
    }
}
