<?php

declare(strict_types=1);

namespace App\Integration;

use App\Entity\ExternalRef;
use App\Entity\Integration;
use App\Entity\IntegrationAction;
use App\Entity\IntegrationCard;
use App\Entity\IntegrationDelivery;
use App\Entity\IntegrationRoute;
use App\Entity\IntegrationSecret;
use App\Entity\IntegrationSubscription;
use App\Entity\Job;
use App\Job\JobAction;
use Doctrine\ORM\EntityManagerInterface;

/** The job behind the confirmed deletion of an integration: everything of it goes, automations that use it are switched off first. Idempotent. */
final readonly class IntegrationJobs implements JobAction
{
    public function __construct(private EntityManagerInterface $em, private Automations $automations)
    {
    }

    public static function types(): array
    {
        return ['integration.delete', 'integration.route_delete', 'integration.action_delete', 'service_account.delete'];
    }

    public function run(Job $job): ?array
    {
        $payload = $job->getPayload();
        if ($job->getType() === 'service_account.delete') {
            $this->em->createQuery('DELETE '.\App\Entity\ServiceAccountToken::class.' t WHERE t.serviceAccountId = :s')->setParameter('s', (string) $payload['serviceAccountId'])->execute();
            $this->em->createQuery('DELETE '.\App\Entity\ServiceAccount::class.' s WHERE s.id = :s')->setParameter('s', (string) $payload['serviceAccountId'])->execute();

            return null;
        }
        if ($job->getType() !== 'integration.delete') {
            $class = $job->getType() === 'integration.route_delete' ? IntegrationRoute::class : IntegrationAction::class;
            $part = $this->em->find($class, (string) $payload[$job->getType() === 'integration.route_delete' ? 'routeId' : 'actionId']);
            if ($part !== null) {
                $integration = $this->em->find(Integration::class, $part->integrationId);
                $integration === null || $this->automations->disable($this->automations->usingIntegration($integration->key, $part instanceof IntegrationAction ? $part->key : null, $part instanceof IntegrationRoute ? $part->key : null));
                if ($part instanceof IntegrationAction) { // cards and subscriptions that use the action rest (switched off)
                    foreach ([IntegrationCard::class => 'actionKey', IntegrationSubscription::class => null] as $class => $field) {
                        foreach ($this->em->getRepository($class)->findBy(['integrationId' => $part->integrationId]) as $use) {
                            ($field === null ? ($use->def['target']['actionKey'] ?? null) : ($use->def[$field] ?? null)) === $part->key && $use->enabled = false;
                        }
                    }
                }
                $this->em->remove($part);
                $this->em->flush();
            }

            return null;
        }
        $integration = $this->em->find(Integration::class, (string) $payload['integrationId']);
        if ($integration === null) {
            return null;
        }
        $this->automations->disable($this->automations->usingIntegration($integration->key));
        foreach ([IntegrationRoute::class, IntegrationAction::class, IntegrationCard::class, IntegrationSubscription::class, IntegrationSecret::class, IntegrationDelivery::class, ExternalRef::class] as $class) {
            $this->em->createQuery('DELETE '.$class.' x WHERE x.integrationId = :i')->setParameter('i', $integration->id)->execute();
        }
        $this->em->remove($integration);
        $this->em->flush();

        return null;
    }

    public function failed(Job $job): void
    {
    }
}
