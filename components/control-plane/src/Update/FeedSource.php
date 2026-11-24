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

    private function read(string $name): string
    {
        if (preg_match('#^http://#i', $this->feedBase)) {
            throw new FeedInvalid('insecure'); // a feed over plain http can be swapped on the way
        }
        try {
            if (preg_match('#^https://#i', $this->feedBase)) {
                return $this->http->request('GET', rtrim($this->feedBase, '/').'/'.$name)->getContent();
            }
            $content = file_get_contents(Path::join(Path::makeAbsolute($this->feedBase, $this->projectDir), $name));
        } catch (\Throwable $e) {
            throw new FeedInvalid('unavailable', previous: $e);
        }

        return $content === false ? throw new FeedInvalid('unavailable') : $content;
    }
}
