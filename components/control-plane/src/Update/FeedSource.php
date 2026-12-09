<?php

declare(strict_types=1);

namespace App\Update;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Path;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Reads `{channel}.json` and `{channel}.json.sig` from a directory or a URL. */
final readonly class FeedSource
{
    public function __construct(
        private string $feedBase,
        private HttpClientInterface $http,
        #[Autowire('%kernel.project_dir%')]
        private string $projectDir,
    ) {
    }

    /** @return array{string, string} raw feed bytes and base64 signature */
    public function fetch(Channel $channel): array
    {
        return $this->fetchNamed($channel->value);
    }

    /**
     * Any other signed feed next to the channels (`vulnerabilities.json`, same signature scheme).
     *
     * @return array{string, string} raw feed bytes and base64 signature
     */
    public function fetchNamed(string $name): array
    {
        preg_match('/^[a-z][a-z0-9-]{0,40}$/', $name) === 1 || throw new FeedInvalid('name');
        $file = $name.'.json';

        return [$this->read($file), trim($this->read($file.'.sig'))];
    }

    /**
     * The ML-DSA-65 signature next to a feed (`<name>.json.mldsa.sig`, Base64; HP-08), null if it cannot be read. Whether it is
     * required is decided by the key set (App\Security\HybridSignature), never by its presence.
     */
    public function fetchPqSignature(string $name): ?string
    {
        preg_match('/^[a-z][a-z0-9-]{0,40}$/', $name) === 1 || throw new FeedInvalid('name');
        try {
            return trim($this->read($name.'.json.mldsa.sig'));
        } catch (FeedInvalid) {
            return null;
        }
    }

    /** Size caps in bytes: a feed (or its signature) larger than this is treated like a feed that cannot be read. */
    public const MAX_SIGNATURE_BYTES = 65_536;
    public const MAX_UPDATE_FEED_BYTES = 4 * 1024 * 1024;
    public const MAX_VULNERABILITY_FEED_BYTES = 16 * 1024 * 1024;

    private function read(string $name): string
    {
        if (preg_match('#^http://#i', $this->feedBase)) {
            throw new FeedInvalid('insecure'); // a feed over plain http can be swapped on the way
        }
        $max = $this->maxBytes($name);
        try {
            if (preg_match('#^https://#i', $this->feedBase)) {
                return $this->download(rtrim($this->feedBase, '/').'/'.$name, $max);
            }
            $content = @file_get_contents(Path::join(Path::makeAbsolute($this->feedBase, $this->projectDir), $name), false, null, 0, $max + 1);
        } catch (\Throwable $e) {
            throw new FeedInvalid('unavailable', previous: $e);
        }

        return $content === false || strlen($content) > $max ? throw new FeedInvalid('unavailable') : $content;
    }

    private function maxBytes(string $name): int
    {
        return match (true) {
            str_ends_with($name, '.sig') => self::MAX_SIGNATURE_BYTES,
            str_starts_with($name, 'vulnerabilities') => self::MAX_VULNERABILITY_FEED_BYTES,
            default => self::MAX_UPDATE_FEED_BYTES,
        };
    }

    /** A bounded download: at most 5 redirects, 10 s of silence, 30 s in total and `$max` bytes, read as a stream and cut off when exceeded. */
    private function download(string $url, int $max): string
    {
        $response = $this->http->request('GET', $url, ['max_redirects' => 5, 'timeout' => 10, 'max_duration' => 30]);
        if ($response->getStatusCode() >= 400) {
            throw new FeedInvalid('unavailable');
        }
        $length = $response->getHeaders(false)['content-length'][0] ?? null;
        if (is_numeric($length) && (int) $length > $max) {
            $response->cancel();
            throw new FeedInvalid('unavailable');
        }
        $body = '';
        foreach ($this->http->stream($response) as $chunk) {
            $body .= $chunk->getContent();
            if (strlen($body) > $max) {
                $response->cancel();
                throw new FeedInvalid('unavailable');
            }
        }

        return $body;
    }
}
