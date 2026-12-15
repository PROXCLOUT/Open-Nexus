<?php

declare(strict_types=1);

namespace App\Stack;

use App\Api\ProblemException;
use App\Entity\Stack;
use App\Service\ImageService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The quota of a stack before a deploy (ADR-0030 section 7): the cell, every image service, the other stacks of the environment and this stack
 * (limits of its services plus root disks and volumes) against what the plan of the project allows. nexusd enforces the limits per instance.
 */
final readonly class StackQuota
{
    public function __construct(private EntityManagerInterface $em, private ImageService $images)
    {
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array{cpu: float, memoryMB: int, diskGB: int}
     */
    public static function footprint(array $config): array
    {
        $sum = ['cpu' => 0.0, 'memoryMB' => 0, 'diskGB' => 0];
        foreach ($config['services'] ?? [] as $s) {
            $sum['cpu'] += (float) $s['cpu'];
            $sum['memoryMB'] += (int) $s['memoryMB'];
            $sum['diskGB'] += (int) ($s['diskGB'] ?? 5);
        }
        foreach ($config['volumes'] ?? [] as $v) {
            $sum['diskGB'] += (int) $v['sizeGB'];
        }

        return $sum;
    }

    /**
     * @param array<string, mixed> $config the decisions to check (the stack's own, or a revision's)
     *
     * @return array<string, array<string, float|int>> per resource: cell, services, add, total, max
     *
     * @throws ProblemException 409 limit.exceeded
     */
    public function check(Stack $stack, array $config): array
    {
        $quota = $this->compute($stack, $config);
        foreach (['cpu', 'memoryMB', 'diskGB'] as $resource) {
            $quota[$resource]['total'] > $quota[$resource]['max'] && throw ProblemException::conflict('limit.exceeded', ['limit' => $resource, 'max' => $quota[$resource]['max'], 'need' => $quota[$resource]['total']]);
        }

        return $quota;
    }

    /** What the environment would use with these decisions, against what its plan allows (no check: the panel shows it before a deploy). @param array<string, mixed> $config @return array<string, array<string, float|int>> */
    public function compute(Stack $stack, array $config): array
    {
        $add = self::footprint($config);
        foreach ($this->em->getRepository(Stack::class)->findBy(['environment' => $stack->getEnvironment()]) as $other) {
            if ($other->getId() !== $stack->getId() && $other->getCurrentRevisionId() !== null) {
                foreach (self::footprint($other->getConfig()) as $k => $v) {
                    $add[$k] += $v;
                }
            }
        }

        return $this->images->quota($stack->getEnvironment(), $add);
    }
}
