<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** The https receiver of the audit copy, in memory: remembers what is written, refuses deletions unless told to accept them (a receiver without delete protection). */
final class FakeAuditReceiver extends MockHttpClient
{
    /** @var array<string, string> object name => content */
    public array $objects = [];
    /** @var list<array{string, string}> method and URL of every request */
    public array $requests = [];
    public bool $allowDelete = false;
    public bool $down = false;
    /** @var list<string> Authorization headers seen */
    public array $authorization = [];

    public function __construct()
    {
        parent::__construct($this->respond(...));
    }

    /** @param array<string, mixed> $options */
    private function respond(string $method, string $url, array $options): MockResponse
    {
        $this->requests[] = [$method, $url];
        $this->authorization[] = implode(',', (array) ($options['normalized_headers']['authorization'] ?? []));
        if ($this->down) {
            return new MockResponse('', ['http_code' => 503]);
        }
        $name = rawurldecode(basename(parse_url($url, PHP_URL_PATH) ?: ''));
        if ($method === 'PUT') {
            $this->objects[$name] = (string) ($options['body'] ?? '');

            return new MockResponse('', ['http_code' => 201]);
        }
        if ($method === 'DELETE') {
            if ($this->allowDelete) {
                unset($this->objects[$name]);

                return new MockResponse('', ['http_code' => 204]);
            }

            return new MockResponse('', ['http_code' => 403]);
        }

        return new MockResponse('', ['http_code' => 405]);
    }
}
