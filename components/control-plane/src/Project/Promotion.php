<?php

declare(strict_types=1);

namespace App\Project;

use App\Entity\Environment;
use App\Entity\Service;
use Doctrine\ORM\EntityManagerInterface;

/** Which services of a staging or preview environment go to production: same name, has a deployment, no databases (no data, no secrets). */
final class Promotion
{
    /**
     * @param list<string>|null $only service ids of the source environment; null = all
     *
     * @return list<array{source: Service, target: Service}>
     */
    public static function pairs(EntityManagerInterface $em, Environment $from, Environment $to, ?array $only): array
    {
        $targets = [];
        foreach ($em->getRepository(Service::class)->findBy(['environment' => $to]) as $service) {
            $targets[$service->getName()] = $service;
        }
        $pairs = [];
        foreach ($em->getRepository(Service::class)->findBy(['environment' => $from], ['name' => 'ASC']) as $source) {
            $target = $targets[$source->getName()] ?? null;
            if ($source->isDatabase() || $source->getCurrentDeploymentId() === null || $target === null || $target->isDatabase() || $target->getKind() !== $source->getKind()) {
                continue;
            }
            if ($only === null || in_array($source->getId(), $only, true)) {
                $pairs[] = ['source' => $source, 'target' => $target];
            }
        }

        return $pairs;
    }
}
