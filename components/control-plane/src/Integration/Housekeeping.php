<?php

declare(strict_types=1);

namespace App\Integration;

use App\Entity\Integration;
use App\Entity\IntegrationDelivery;
use App\Entity\ServiceAccount;
use App\Entity\ServiceAccountToken;
use App\Event\Events;
use Doctrine\ORM\EntityManagerInterface;

/** What has to happen over time: delivery logs are removed after the retention of their integration, and operators are reminded before a service account token expires. */
final readonly class Housekeeping
{
    public function __construct(private EntityManagerInterface $em, private Events $events)
    {
    }

    /** @return array{pruned: int, reminded: int} */
    public function run(): array
    {
        $pruned = 0;
        foreach ($this->em->getRepository(Integration::class)->findAll() as $integration) {
            $pruned += (int) $this->em->createQuery('DELETE '.IntegrationDelivery::class.' d WHERE d.integrationId = :i AND d.receivedAt < :before')
                ->setParameter('i', $integration->id)->setParameter('before', new \DateTimeImmutable("-{$integration->retentionDays} days"))->execute();
        }
        $reminded = 0;
        $now = new \DateTimeImmutable();
        foreach ($this->em->getRepository(ServiceAccountToken::class)->findBy(['reminderSentAt' => null, 'revokedAt' => null]) as $token) {
            if ($token->rotationReminderAt === null || $token->rotationReminderAt > $now || $token->expiresAt <= $now) {
                continue;
            }
            $account = $this->em->find(ServiceAccount::class, $token->serviceAccountId);
            if ($account !== null) {
                $this->events->publish('service_account.token_expiring', ['serviceAccount' => $account->name, 'token' => $token->name, 'expiresAt' => $token->expiresAt->format('Y-m-d')], ['serviceAccountId' => $account->id], 'service_account.token_expiring:'.$token->id);
                ++$reminded;
            }
            $token->reminderSentAt = $now;
        }
        $this->em->flush();

        return ['pruned' => $pruned, 'reminded' => $reminded];
    }
}
