<?php

declare(strict_types=1);

namespace App\Hosting\Mail;

use App\Api\ProblemException;
use App\Entity\MailDomain;
use App\Entity\Mailbox;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Final deletion of a mail domain or mailbox from the trash (`mail.purge`, second signature). Only after the grace period (`purgeAfter`).
 * The approval target is `p-mail/<domain>` or `p-mail/<domain>/<localPart>` (`Auth\Approvals`, op `mail.purge`); nexusd verifies the signature itself.
 * `$now` ("Endgültig löschen", `purgeMailDomainNow`/`purgeMailboxNow`) skips the grace period; nexusd then wants the signature over `mail.purge_now`.
 */
final readonly class MailPurge
{
    public function __construct(private EntityManagerInterface $em, private MailDomains $domains)
    {
    }

    /**
     * @param array<string, mixed> $approval the envelope from `Approvals::envelope()`
     *
     * @throws ProblemException 409 mail.grace_period_active|mail.not_deleted
     */
    public function purge(MailDomain|Mailbox $target, array $approval, string $requestId, bool $now = false): void
    {
        $domain = $target instanceof Mailbox ? $target->getDomain() : $target;
        $purgeAfter = $target->getPurgeAfter();
        ($target instanceof Mailbox ? $target->isPendingDeletion() : $target->getStatus() === 'pending_deletion') || throw ProblemException::conflict('mail.not_deleted');
        $now || $purgeAfter !== null && $purgeAfter > new \DateTimeImmutable() && throw ProblemException::conflict('mail.grace_period_active');
        $args = ['domain' => $domain->getDomain()] + ($target instanceof Mailbox ? ['localPart' => $target->getLocalPart()] : []);
        $domain->getServer()->isExternal() || $this->domains->purgeCall($domain, $args, $requestId, $approval, $now);
        if ($target instanceof Mailbox) {
            $this->em->remove($target);
        } else {
            foreach ($this->em->getRepository(Mailbox::class)->findBy(['domain' => $domain]) as $m) {
                $this->em->remove($m);
            }
            $this->em->remove($domain);
        }
        $this->em->flush();
    }
}
