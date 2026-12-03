<?php

declare(strict_types=1);

namespace App\Tests\Update;

use App\Update\FeedInvalid;
use App\Update\FeedSource;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** Bounded feed download (L5): redirects, timeouts and a streamed size cap; a failure counts as "feed unavailable". */
final class FeedSourceTest extends TestCase
{
    public function testSmallFeedIsReadAndRequestIsBounded(): void
    {
        $options = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $o) use (&$options): MockResponse {
            $options = $o;

            return new MockResponse(str_ends_with($url, '.sig') ? "c2ln\n" : '{"a":1}');
        });

        [$body, $sig] = (new FeedSource('https://feed.example.test/latest/download', $client, '/'))->fetch(\App\Update\Channel::Stable);

        self::assertSame('{"a":1}', $body);
        self::assertSame('c2ln', $sig);
        self::assertSame(5, $options['max_redirects']);
        self::assertSame(10.0, (float) $options['timeout']);
        self::assertSame(30.0, (float) $options['max_duration']);
    }

    public function testOversizedStreamIsRejectedAsUnavailable(): void
    {
        $client = new MockHttpClient(static fn () => new MockResponse(static function () {
            for ($i = 0; $i < 5; ++$i) {
                yield str_repeat('a', 1024 * 1024); // 5 MiB without a Content-Length: more than the 4 MiB update feed cap
            }
        }));

        $this->expectException(FeedInvalid::class);
        $this->expectExceptionMessage('unavailable');
        (new FeedSource('https://feed.example.test', $client, '/'))->fetch(\App\Update\Channel::Stable);
    }

    public function testDeclaredContentLengthBeyondTheCapIsRejected(): void
    {
        $client = new MockHttpClient(new MockResponse('x', ['response_headers' => ['content-length' => (string) (17 * 1024 * 1024)]]));

        $this->expectExceptionMessage('unavailable');
        (new FeedSource('https://feed.example.test', $client, '/'))->fetchNamed('vulnerabilities');
    }

    public function testVulnerabilityFeedMayBeLargerThanTheUpdateFeed(): void
    {
        $client = new MockHttpClient(static fn (string $m, string $url) => new MockResponse(str_ends_with($url, '.sig') ? 'c2ln' : str_repeat('a', 5 * 1024 * 1024)));

        [$body] = (new FeedSource('https://feed.example.test', $client, '/'))->fetchNamed('vulnerabilities');

        self::assertSame(5 * 1024 * 1024, strlen($body));
    }

    public function testHttpErrorIsUnavailable(): void
    {
        $client = new MockHttpClient(new MockResponse('', ['http_code' => 404]));

        $this->expectExceptionMessage('unavailable');
        (new FeedSource('https://feed.example.test', $client, '/'))->fetch(\App\Update\Channel::Stable);
    }

    public function testLocalFileBeyondTheCapIsUnavailable(): void
    {
        $dir = sys_get_temp_dir().'/feedsrc-'.bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir.'/stable.json', str_repeat('a', FeedSource::MAX_UPDATE_FEED_BYTES + 1));
        file_put_contents($dir.'/stable.json.sig', 'c2ln');
        try {
            $this->expectExceptionMessage('unavailable');
            (new FeedSource($dir, new MockHttpClient(), '/'))->fetch(\App\Update\Channel::Stable);
        } finally {
            array_map('unlink', glob($dir.'/*'));
            rmdir($dir);
        }
    }
}
