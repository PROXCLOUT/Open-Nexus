<?php

declare(strict_types=1);

namespace App\Ai;

use App\Entity\AiAssignment;
use App\Entity\AiModel;
use App\Entity\AiUsage;
use App\Entity\Subscription;
use App\Event\Events;
use Doctrine\ORM\EntityManagerInterface;

/** Counts what a call used (tokens in/out, cost by the price of the model) per month, customer, subscription, model and purpose. Never stores prompts or answers. */
final readonly class Metering
{
    public function __construct(private EntityManagerInterface $em, private Entitlements $entitlements, private Events $events)
    {
    }

    /**
     * `$assignment` is null for the operator's own use (customer id `platform`, no quota).
     *
     * @return float cost in EUR
     */
    public function record(string $customerId, ?string $subscriptionId, ?AiAssignment $assignment, AiModel $model, string $purpose, int $tokensIn, int $tokensOut): float
    {
        $month = gmdate('Y-m');
        $quota = $assignment?->getMonthlyTokenQuota();
        $before = $quota === null || $assignment === null ? 0 : array_sum(array_intersect_key($this->entitlements->used($assignment, $month), ['tokensIn' => 1, 'tokensOut' => 1]));
        $cost = $model->cost($tokensIn, $tokensOut);
        $key = ['period' => $month, 'customerId' => $customerId, 'subscriptionId' => $subscriptionId ?? '', 'modelId' => $model->getId(), 'purpose' => $purpose];
        $row = $this->em->getRepository(AiUsage::class)->findOneBy($key) ?? new AiUsage($month, $key['customerId'], $key['subscriptionId'], $key['modelId'], $purpose);
        $row->add($tokensIn, $tokensOut, $cost);
        $this->em->persist($row);
        $this->em->flush();

        if ($assignment !== null && $quota !== null && $quota > 0) {
            $after = $before + $tokensIn + $tokensOut;
            $subscription = $subscriptionId === null ? null : $this->em->find(Subscription::class, $subscriptionId);
            $params = ['subscription' => $subscription?->getName() ?? '', 'used' => $after, 'quota' => $quota, 'month' => $month];
            $ids = array_filter(['customerId' => $customerId, 'subscriptionId' => $subscriptionId]);
            if ($before < $quota && $after >= $quota) {
                $this->events->publish('subscription.ai_quota_exceeded', $params, $ids, 'ai_quota_exceeded:'.$assignment->getId().':'.$month);
            } elseif ($before < $quota * 0.8 && $after >= $quota * 0.8) {
                $this->events->publish('subscription.ai_quota_warning', $params, $ids, 'ai_quota_warning:'.$assignment->getId().':'.$month);
            }
        }

        return $cost;
    }
}
