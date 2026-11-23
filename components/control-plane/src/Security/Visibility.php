<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use Doctrine\ORM\QueryBuilder;

/** Restricts list queries to what a user may see (the SQL side of `Grants::canSee`). */
final class Visibility
{
    /** @param string $subscription DQL alias of the Subscription */
    public static function subscriptions(QueryBuilder $qb, string $subscription, User $user): QueryBuilder
    {
        $grants = $user->grants();
        if ($grants->operator) {
            return $qb;
        }

        return $qb->andWhere("IDENTITY({$subscription}.customer) IN (:vis_c) OR {$subscription}.id IN (:vis_s)")
            ->setParameter('vis_c', array_keys($grants->customers) ?: [''])
            ->setParameter('vis_s', array_keys($grants->subscriptions) ?: ['']);
    }

    /**
     * Joins project (`vis_p`) and subscription (`vis_s`) of an environment alias and restricts to what the user may see.
     *
     * @param string $environment DQL alias of the Environment
     */
    public static function environments(QueryBuilder $qb, string $environment, User $user): QueryBuilder
    {
        return self::projects($qb->join("{$environment}.project", 'vis_p'), 'vis_p', $user);
    }

    /**
     * Joins the subscription (`vis_s`) of a project alias that is already in the query and restricts to what the user may see.
     *
     * @param string $project DQL alias of the Project
     */
    public static function projects(QueryBuilder $qb, string $project, User $user): QueryBuilder
    {
        return self::subscriptions($qb->join("{$project}.subscription", 'vis_s'), 'vis_s', $user);
    }

    /** @param string $customer DQL alias of the Customer */
    public static function customers(QueryBuilder $qb, string $customer, User $user): QueryBuilder
    {
        $grants = $user->grants();

        return $grants->operator ? $qb : $qb->andWhere("{$customer}.id IN (:vis_c)")->setParameter('vis_c', array_keys($grants->customers) ?: ['']);
    }
}
