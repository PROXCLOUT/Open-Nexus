<?php

declare(strict_types=1);

namespace App\Download;

use App\Api\ApiController;
use App\Api\Op;
use App\Api\ProblemException;
use App\Entity\Backup;
use App\Entity\Evidence;
use App\Entity\User;
use App\Security\Access;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Backup and evidence downloads: `POST …/download` makes a one-time link (re-authentication and, for operators, a support grant are enforced by
 * the listeners from the contract flags), `GET /downloads/{token}` streams the archive to the person who asked for it.
 */
final class DownloadController extends ApiController
{
    public function __construct(
        private readonly Access $access,
        private readonly Downloads $downloads,
        private readonly EntityManagerInterface $em,
    ) {
    }

    #[Op('POST', '/backups/{backupId}/download', 'downloadBackup', 'backup.manage')]
    public function backup(string $backupId, #[CurrentUser] User $user): JsonResponse
    {
        return $this->json($this->downloads->forBackup($this->access->load(Backup::class, $backupId, 'backup.manage'), $user));
    }

    #[Op('POST', '/security/evidence/{evidenceId}/download', 'downloadEvidence', 'security.evidence.read')]
    public function evidence(string $evidenceId, #[CurrentUser] User $user): JsonResponse
    {
        $evidence = $this->em->find(Evidence::class, $evidenceId) ?? throw ProblemException::notFound('evidence.not_found');

        return $this->json($this->downloads->forEvidence($evidence, $user));
    }

    #[Op('GET', '/downloads/{downloadToken}', 'downloadTransfer', 'authenticated')]
    public function transfer(string $downloadToken, #[CurrentUser] User $user): Response
    {
        $ticket = $this->downloads->ticket($downloadToken, $user);
        // the sender may have lost the right in the meantime (membership removed, role changed): check it again
        match ($ticket->getKind()) {
            'backup' => $this->access->load(Backup::class, $ticket->getResourceId(), 'backup.manage'),
            default => $this->access->require(null, 'security.evidence.read'),
        };
        $chunks = $this->downloads->stream($ticket);
        $chunks->current(); // starts the stream: an unreachable node fails here as problem+json, before the first byte

        return new StreamedResponse(static function () use ($chunks): void {
            for (; $chunks->valid(); $chunks->next()) {
                echo $chunks->current();
                flush();
            }
        }, 200, [
            'Content-Type' => 'application/gzip',
            'Content-Disposition' => 'attachment; filename="'.$ticket->getFileName().'"',
            'Content-Length' => (string) $ticket->getSizeBytes(),
            'X-Nexus-Sha256' => $ticket->getSha256(),
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
