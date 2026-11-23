<?php

declare(strict_types=1);

namespace App\Api;

use App\Entity\Wire;

/** "Plan, then confirm": what would happen, as i18n keys. */
final readonly class Plan
{
    /**
     * @param list<array{string, array<string, scalar|null>}|string> $steps  key or [key, params]
     * @param array<string, mixed>|null                              $impact `PlanImpact`: what a restore or rollback loses (N2)
     */
    public function __construct(private string $action, private array $steps, private bool $destructive = false, private ?array $impact = null)
    {
    }

    /** Same plan for the manual and the automatic system update */
    public static function systemUpdate(string $version): self
    {
        return new self('system.update', [['plan.apply_update', ['version' => $version]], 'plan.reboot_required']);
    }

    public function toArray(): array
    {
        return [
            'action' => $this->action,
            'steps' => array_map(
                static fn (array|string $step) => is_string($step)
                    ? ['key' => $step, 'params' => new \stdClass()]
                    : ['key' => $step[0], 'params' => Wire::object($step[1])],
                $this->steps,
            ),
            'destructive' => $this->destructive,
            'impact' => $this->impact,
        ];
    }
}
