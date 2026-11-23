<?php

declare(strict_types=1);

namespace App\Api;

use Doctrine\ORM\QueryBuilder;
use Symfony\Component\HttpFoundation\Request;

/** Equality filters of list endpoints: query parameter => DQL field; only strings are accepted, unknown parameters are ignored. */
final class Filters
{
    /** @param array<string, string> $fields */
    public static function apply(QueryBuilder $qb, Request $request, array $fields): QueryBuilder
    {
        foreach ($fields as $param => $field) {
            if (is_string($value = $request->query->get($param))) {
                $qb->andWhere("{$field} = :f_{$param}")->setParameter('f_'.$param, $value);
            }
        }

        return $qb;
    }

    /** The common scope filters of lists below a subscription: needs the aliases of `Visibility::environments` (`vis_p`, `vis_s`). @return array<string, string> */
    public static function scope(string $environment): array
    {
        return ['customerId' => 'IDENTITY(vis_s.customer)', 'subscriptionId' => 'vis_s.id', 'projectId' => 'vis_p.id', 'environmentId' => $environment.'.id'];
    }
}
