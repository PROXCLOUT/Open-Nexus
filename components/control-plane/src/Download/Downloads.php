<?php

declare(strict_types=1);

namespace App\Download;

use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\Backup;
use App\Entity\DownloadTicket;
use App\Entity\Evidence;
use App\Entity\Node;
use App\Entity\User;
use App\Entity\Wire;
use App\Nexusd\Cells;
use App\Nexusd\NexusdClients;
use App\Nexusd\NexusdException;
use App\Security\Secrets;
use App\System\Settings\SettingsEngine;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Downloads of a backup snapshot or an evidence snapshot: `cell.export` of nexusd makes the archive (size and SHA-256 come with it), the control plane
 * keeps a one-time ticket (15 minutes, the person who asked) and streams the archive on redemption, capped by `settings.backups.downloadLimitMB`.
 */
final readonly class Downloads
{
    public function __construct(
        private EntityManagerInterface $em,
        private Cells $cells,
        private NexusdClients $clients,
        private Secrets $secrets,
        private SettingsEngine $settings,
        private ExportReader $reader,
        private Audit $audit,
    ) {
    }

    public function limitBytes(): int
    {
        return max(1, (int) $this->settings->value('backups', 'downloadLimitMB')) * 1048576;
    }

    /** @return array{url: string, expiresAt: string, sha256: string, sizeBytes: int} `DownloadLink` */
    public function forBackup(Backup $backup, User $user): array
    {
        $backup->isReady() && $backup->getNexusdId() !== null || throw ProblemException::conflict('backup.not_ready');
        $size = $backup->toArray()['sizeBytes'] ?? null;
        $size === null || $size <= $this->limitBytes() || throw new ProblemException(413, 'download.too_large', ['maxMB' => intdiv($this->limitBytes(), 1048576)]);
        $environment = $backup->getEnvironment();
        $node = $this->cells->node($backup);
        $link = $this->issue('backup', $backup->getId(), $user, $node, $this->clients->for($node), $environment->cellId(), (string) $backup->getNexusdId(), 'backup-'.substr($backup->getId(), -8).'.tar.gz');
        $this->audit->recordIds($user->getEmail(), 'backup.downloaded', $backup->getId(), ['sizeBytes' => $link['sizeBytes'], 'sha256' => $link['sha256']], $backup->customerId(), $backup->subscriptionId(), $backup->projectId());

        return $link;
    }

    /** @return array{url: string, expiresAt: string, sha256: string, sizeBytes: int} `DownloadLink` */
    public function forEvidence(Evidence $evidence, User $user): array
    {
        $evidence->getType() === 'filesystem_snapshot' && $evidence->getRef() !== null && $evidence->getCellId() !== null || throw ProblemException::conflict('evidence.not_downloadable', ['type' => $evidence->getType()]);
        $node = $this->em->find(Node::class, $evidence->getNodeId()) ?? throw ProblemException::notFound('node.not_found');
        $link = $this->issue('evidence', $evidence->getId(), $user, $node, $this->clients->for($node), (string) $evidence->getCellId(), (string) $evidence->getRef(), 'evidence-'.substr($evidence->getId(), -8).'.tar.gz');
        $this->audit->log('evidence.downloaded', [
            'category' => 'data_export', 'severity' => 'warning', 'actor' => ['type' => 'user', 'id' => $user->getId()], 'resource' => ['type' => 'evidence', 'id' => $evidence->getId()],
            'subscription_id' => $evidence->getSubscriptionId(), 'project_id' => $evidence->getProjectId(),
            'metadata' => ['type' => $evidence->getType(), 'quarantine' => $evidence->getQuarantineId(), 'sizeBytes' => $link['sizeBytes'], 'sha256' => $link['sha256']],
        ]);

        return $link;
    }

    /**
     * Looks the ticket up for redemption: unknown, used, expired and foreign tickets are all the same 404.
     *
     * @throws ProblemException 404 download.expired
     */
    public function ticket(string $token, User $user): DownloadTicket
    {
        $ticket = $this->em->find(DownloadTicket::class, hash('sha256', $token));

        return $ticket !== null && $ticket->isUsable() && $ticket->getUserId() === $user->getId() ? $ticket : throw ProblemException::notFound('download.expired');
    }

    /**
     * Marks the ticket as used and returns the archive chunks, at most the limit (a longer stream is cut and fails).
     *
     * @return \Generator<int, string>
     */
    public function stream(DownloadTicket $ticket): \Generator
    {
        $node = $this->em->find(Node::class, $ticket->getNodeId()) ?? throw new ProblemException(502, 'download.unavailable');
        $ticket->markUsed();
        $this->em->flush();
        $limit = min($this->limitBytes(), $ticket->getSizeBytes() > 0 ? $ticket->getSizeBytes() : $this->limitBytes());
        $sent = 0;
        foreach ($this->reader->read($node, $ticket->getExportId(), $this->secrets->decrypt($ticket->getTransferToken())) as $chunk) {
            $sent += strlen($chunk);
            if ($sent > $limit) {
                throw new ProblemException(502, 'download.unavailable');
            }
            yield $chunk;
        }
    }

    /** @return array{url: string, expiresAt: string, sha256: string, sizeBytes: int} */
    private function issue(string $kind, string $resourceId, User $user, Node $node, \App\Nexusd\NexusdClientInterface $client, string $cell, string $snapshotId, string $fileName): array
    {
        try {
            $export = $client->call('cell.export', ['name' => $cell, 'snapshotId' => $snapshotId]);
        } catch (NexusdException $e) {
            throw $e->httpStatus === 404 ? ProblemException::notFound('download.source_missing') : new ProblemException(502, 'download.unavailable', ['code' => $e->errorCode]);
        }
        $size = (int) ($export['sizeBytes'] ?? 0);
        $size <= $this->limitBytes() || throw new ProblemException(413, 'download.too_large', ['maxMB' => intdiv($this->limitBytes(), 1048576)]);
        $sha = (string) ($export['sha256'] ?? '');
        $sha !== '' && isset($export['exportId'], $export['transferToken']) || throw new ProblemException(502, 'download.unavailable');
        $token = bin2hex(random_bytes(24));
        $expires = new \DateTimeImmutable('+'.DownloadTicket::TTL_MINUTES.' minutes');
        $this->em->persist(new DownloadTicket(hash('sha256', $token), $kind, $resourceId, $user->getId(), $node->getId(), (string) $export['exportId'], $this->secrets->encrypt((string) $export['transferToken']), $sha, $size, $fileName, $expires));
        $this->em->flush();

        return ['url' => '/api/v1/downloads/'.$token, 'expiresAt' => Wire::iso($expires) ?? '', 'sha256' => $sha, 'sizeBytes' => $size];
    }
}
