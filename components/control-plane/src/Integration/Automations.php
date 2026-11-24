<?php

declare(strict_types=1);

namespace App\Integration;

use App\Entity\Automation;
use Doctrine\ORM\EntityManagerInterface;

/** Which automations use an integration (trigger `integration_route`, steps `integration_action` and `lookup_ref`): the plan of a deletion names them. */
final readonly class Automations
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    /**
     * @param string|null $actionKey narrows to the steps that call this action
     * @param string|null $routeKey  narrows to the triggers on this route
     *
     * @return list<Automation>
     */
    public function usingIntegration(string $integrationKey, ?string $actionKey = null, ?string $routeKey = null): array
    {
        $out = [];
        foreach ($this->em->getRepository(Automation::class)->findAll() as $automation) {
            $trigger = $automation->getTrigger();
            $hit = ($trigger['type'] ?? '') === 'integration_route' && ($trigger['integrationKey'] ?? '') === $integrationKey && ($routeKey === null || ($trigger['routeKey'] ?? '') === $routeKey) && $actionKey === null;
            foreach ($automation->getSteps() as $step) {
                $c = $step['config'] ?? [];
                $stepHit = ($c['integrationKey'] ?? null) === $integrationKey && match ($step['type']) {
                    'integration_action' => $routeKey === null && ($actionKey === null || ($c['actionKey'] ?? null) === $actionKey),
                    'lookup_ref' => $routeKey === null && $actionKey === null,
                    default => false,
                };
                $hit = $hit || $stepHit;
            }
            $hit && $out[] = $automation;
        }

        return $out;
    }

    /** Switches the automations off (their definition stays, so nothing is lost) */
    public function disable(array $automations): void
    {
        foreach ($automations as $automation) {
            $automation->setEnabled(false);
        }
        $this->em->flush();
    }
}
