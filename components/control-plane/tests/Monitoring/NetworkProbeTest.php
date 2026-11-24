<?php

declare(strict_types=1);

namespace App\Tests\Monitoring;

use App\Monitoring\NetworkProbe;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** The real probe against a mocked HTTP client: SSRF guard, redirects, body is compared and dropped. */
final class NetworkProbeTest extends TestCase
{
    private function probe(\Closure $responses, array $hosts, ?int &$requests = null): NetworkProbe
    {
        $requests = 0;
        $count = &$requests;
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use ($responses, &$count) {
            ++$count;

            return $responses($url, $options);
        });

        return new NetworkProbe($client, false, false, static fn (string $host) => $hosts[$host] ?? []);
    }

    public function testPrivateTargetsAreRefusedWithoutSendingAnything(): void
    {
        foreach (['127.0.0.1', '10.0.0.5', '169.254.169.254', '192.168.1.1', '100.64.0.1', '::1', 'fd00::1'] as $ip) {
            $probe = $this->probe(static fn () => new MockResponse(''), ['evil.test' => [$ip]], $requests);
            self::assertFalse($probe->run('http', ['url' => 'http://evil.test/'], false)->ok, $ip);
            self::assertFalse($probe->run('http', ['url' => 'http://'.(str_contains($ip, ':') ? '['.$ip.']' : $ip).'/'], false)->ok, $ip);
            self::assertSame(0, $requests, "nothing sent to {$ip}");
            self::assertFalse($probe->run('tcp', ['host' => 'evil.test', 'port' => 80], false)->ok);
        }
    }

    public function testOneBadAddressAmongPublicOnesRefusesTheTarget(): void
    {
        $probe = $this->probe(static fn () => new MockResponse(''), ['mixed.test' => ['93.184.216.34', '10.0.0.1']], $requests);
        self::assertFalse($probe->run('http', ['url' => 'https://mixed.test/'], false)->ok);
        self::assertSame(0, $requests);
    }

    public function testRedirectsToPrivateAddressesAreNotFollowed(): void
    {
        $probe = $this->probe(static fn (string $url) => new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location: http://internal.test/admin']]), ['pub.test' => ['93.184.216.34'], 'internal.test' => ['10.1.2.3']], $requests);
        $result = $probe->run('http', ['url' => 'https://pub.test/', 'followRedirects' => true], false);
        self::assertFalse($result->ok);
        self::assertSame(1, $requests, 'the redirect target was never contacted');
    }

    public function testPublicTargetsWorkAndRedirectsAreFollowedWhenWanted(): void
    {
        $probe = $this->probe(static fn (string $url) => str_contains($url, 'pub.test/old') ? new MockResponse('', ['http_code' => 301, 'response_headers' => ['Location: /new']]) : new MockResponse('hello', ['http_code' => 200]), ['pub.test' => ['93.184.216.34']], $requests);
        $ok = $probe->run('http', ['url' => 'https://pub.test/old', 'followRedirects' => true], false);
        self::assertTrue($ok->ok);
        self::assertSame(200, $ok->statusCode);
        self::assertSame(2, $requests);
        $noFollow = $probe->run('http', ['url' => 'https://pub.test/old', 'followRedirects' => false, 'expectedStatus' => [200]], false);
        self::assertFalse($noFollow->ok);
        self::assertSame('unexpected_status', $noFollow->errorKey);
        self::assertSame(301, $noFollow->statusCode);
    }

    public function testExpectedBodyIsComparedButNeverReturned(): void
    {
        $probe = $this->probe(static fn () => new MockResponse('<html>Willkommen im Shop SECRET-TOKEN-123</html>', ['http_code' => 200]), ['pub.test' => ['93.184.216.34']]);
        $found = $probe->run('http', ['url' => 'https://pub.test/', 'expectedBody' => 'Willkommen'], false);
        self::assertTrue($found->ok);
        $missing = $probe->run('http', ['url' => 'https://pub.test/', 'expectedBody' => 'Fehlt'], false);
        self::assertFalse($missing->ok);
        self::assertSame('unexpected_body', $missing->errorKey);
        // the result type has room for numbers and an error key only
        foreach ([$found, $missing] as $result) {
            self::assertStringNotContainsString('SECRET-TOKEN', json_encode(get_object_vars($result)));
            self::assertSame(['ok', 'responseMs', 'statusCode', 'errorKey', 'tlsDaysLeft'], array_keys(get_object_vars($result)));
        }
    }

    public function testUnresolvableAndUnsupportedTargets(): void
    {
        $probe = $this->probe(static fn () => new MockResponse(''), []);
        self::assertSame('dns_failed', $probe->run('http', ['url' => 'https://nowhere.test/'], false)->errorKey);
        self::assertFalse($probe->run('http', ['url' => 'file:///etc/passwd'], false)->ok);
        self::assertFalse($probe->run('dns', ['host' => 'x'], false)->ok);
    }
}
