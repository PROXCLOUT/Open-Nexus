<?php

declare(strict_types=1);

namespace App\Security;

use App\System\Settings;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The adjusted permissions of the fixed operator roles `support`, `technician` and `readonly` (HP-10: roles are fixed, their permissions are adjustable).
 * Stored as JSON in `system_settings.operator_role_caps` (`{role: [capability, ...]}`); a role without an entry keeps its shipped permissions.
 * The request listener hands a loader to `OperatorRoles` before routing; the first role check of the request reads the setting once, so every
 * check of the request sees the same state and a request without a role check (health probe) never touches the database.
 */
#[AsEventListener(event: KernelEvents::REQUEST, priority: 32)]
final readonly class OperatorRoleSettings
{
    private const KEY = 'operator_role_caps';

    public function __construct(private Settings $settings)
    {
    }

    public function __invoke(RequestEvent $event): void
    {
        // lazily: only a request that checks a role reads the setting (the health probe must answer without the database)
        OperatorRoles::useAdjustedLoader(fn (): array => $this->stored());
    }

    public function load(): void
    {
        OperatorRoles::useAdjusted($this->stored());
    }

    /** @return array<string, list<string>> */
    public function stored(): array
    {
        $raw = $this->settings->getJson(self::KEY) ?? [];
        $out = [];
        foreach (OperatorRoles::ADJUSTABLE as $role) {
            if (isset($raw[$role]) && is_array($raw[$role])) {
                $out[$role] = array_values(array_filter($raw[$role], 'is_string'));
            }
        }

        return $out;
    }

    /** @param list<string>|null $capabilities null = back to the shipped permissions */
    public function set(string $role, ?array $capabilities): void
    {
        $all = $this->stored();
        if ($capabilities === null) {
            unset($all[$role]);
        } else {
            $all[$role] = array_values(array_unique($capabilities));
        }
        $this->settings->setJson(self::KEY, $all);
        $this->load();
    }
}
