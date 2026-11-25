<?php

declare(strict_types=1);

namespace App\Download;

use App\Api\ProblemException;
use App\Entity\Node;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Pulls the export stream from the node that made it; nothing is buffered: the chunks go straight on to the browser. */
final readonly class HttpExportReader implements ExportReader
{
    public function __construct(private HttpClientInterface $http)
    {
    }

    public function read(Node $node, string $exportId, string $transferToken): \Generator
    {
        try {
            $response = $this->http->request('GET', 'http://'.$node->exportAddress().'/v1/exports/'.rawurlencode($exportId), [
                'headers' => ['X-Nexus-Transfer-Token' => $transferToken],
                'timeout' => 15,
                'max_duration' => 0,
            ]);
            $response->getStatusCode() === 200 || throw new ProblemException(502, 'download.unavailable');
            foreach ($this->http->stream($response, 30) as $chunk) {
                if ($chunk->isTimeout()) {
                    throw new ProblemException(502, 'download.unavailable');
                }
                yield $chunk->getContent();
            }
        } catch (ProblemException $e) {
            throw $e;
        } catch (\Throwable) {
            throw new ProblemException(502, 'download.unavailable');
        }
    }
}
