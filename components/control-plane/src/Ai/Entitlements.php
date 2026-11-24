<?php

declare(strict_types=1);

namespace App\Ai;

use App\Api\ProblemException;
use App\Entity\AiAssignment;
use App\Entity\AiModel;
use App\Entity\AiUsage;
use Doctrine\ORM\EntityManagerInterface;

/** Which assignment is in force for a subscription (subscription before customer), what it allows and how much of the monthly quota is used. */
final readonly class Entitlements
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function effective(string $customerId, ?string $subscriptionId): ?AiAssignment
    {
        $repo = $this->em->getRepository(AiAssignment::class);
        if ($subscriptionId !== null && ($own = $repo->findOneBy(['customerId' => $customerId, 'subscriptionId' => $subscriptionId])) !== null) {
            return $own;
        }

        return $repo->findOneBy(['customerId' => $customerId, 'subscriptionId' => null]);
    }

    /** @return 'subscription'|'customer' */
    public function scope(AiAssignment $assignment): string
    {
        return $assignment->subscriptionId() === null ? 'customer' : 'subscription';
    }

    /** @return list<AiModel> assigned models that still exist (in the order of the assignment) */
    public function models(AiAssignment $assignment): array
    {
        $found = [];
        foreach ($this->em->getRepository(AiModel::class)->findBy(['id' => $assignment->getModelIds()]) as $model) {
            $found[$model->getId()] = $model;
        }

        return array_values(array_filter(array_map(static fn (string $id) => $found[$id] ?? null, $assignment->getModelIds())));
    }

    /** `null` if the model is not part of the assignment */
    public function model(AiAssignment $assignment, string $id): ?AiModel
    {
        return in_array($id, $assignment->getModelIds(), true) ? $this->em->find(AiModel::class, $id) : null;
    }

    public function modelBySlug(AiAssignment $assignment, string $slug): ?AiModel
    {
        foreach ($this->models($assignment) as $model) {
            if ($model->getSlug() === $slug) {
                return $model;
            }
        }

        return null;
    }

    /** In how many assignments a model is used */
    public function assignmentCount(AiModel $model): int
    {
        return count(array_filter($this->em->getRepository(AiAssignment::class)->findAll(), static fn (AiAssignment $a) => in_array($model->getId(), $a->getModelIds(), true)));
    }

    /** The external providers of the assignment (those the consent must name) @return list<string> */
    public function externalProviderIds(AiAssignment $assignment): array
    {
        $ids = [];
        foreach ($this->models($assignment) as $model) {
            $model->getLocation() === 'external' && $ids[$model->getProvider()->getId()] = true;
        }
        $ids = array_keys($ids);
        sort($ids);

        return $ids;
    }

    public function consentRequired(AiAssignment $assignment): bool
    {
        return array_diff($this->externalProviderIds($assignment), $assignment->getConsent()['providerIds'] ?? []) !== [];
    }

    /**
     * Use this month in the scope of the assignment: its subscription, or the whole customer for a customer-wide assignment
     *
     * @return array{requests: int, tokensIn: int, tokensOut: int}
     */
    public function used(AiAssignment $assignment, string $month): array
    {
        $qb = $this->em->createQueryBuilder()->select('COALESCE(SUM(u.requests),0) AS requests, COALESCE(SUM(u.tokensIn),0) AS tokensIn, COALESCE(SUM(u.tokensOut),0) AS tokensOut')
            ->from(AiUsage::class, 'u')->where('u.period = :m AND u.customerId = :c')->setParameter('m', $month)->setParameter('c', $assignment->customerId());
        $assignment->subscriptionId() === null || $qb->andWhere('u.subscriptionId = :s')->setParameter('s', $assignment->subscriptionId());
        $row = $qb->getQuery()->getSingleResult();

        return ['requests' => (int) $row['requests'], 'tokensIn' => (int) $row['tokensIn'], 'tokensOut' => (int) $row['tokensOut']];
    }

    /**
     * Everything that must hold before a call: model assigned and usable, purpose allowed, consent for external models, quota left.
     *
     * @throws ProblemException `ai.model_not_assigned`, `ai.purpose_not_allowed`, `ai.consent_required` (403), `ai.quota_exceeded` (429)
     */
    public function assertUsable(AiAssignment $assignment, AiModel $model, string $purpose): void
    {
        in_array($model->getId(), $assignment->getModelIds(), true) && $model->isEnabled() && $model->getProvider()->isEnabled() || throw new ProblemException(403, 'ai.model_not_assigned');
        in_array($purpose, $assignment->getPurposes(), true) || throw new ProblemException(403, 'ai.purpose_not_allowed');
        $model->getLocation() === 'external' && !in_array($model->getProvider()->getId(), $assignment->getConsent()['providerIds'] ?? [], true) && throw new ProblemException(403, 'ai.consent_required');
        $quota = $assignment->getMonthlyTokenQuota();
        if ($quota !== null) {
            $used = $this->used($assignment, gmdate('Y-m'));
            $used['tokensIn'] + $used['tokensOut'] >= $quota && throw new ProblemException(429, 'ai.quota_exceeded', ['used' => $used['tokensIn'] + $used['tokensOut'], 'quota' => $quota]);
        }
    }
}
