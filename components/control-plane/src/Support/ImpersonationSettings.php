<?php

declare(strict_types=1);

namespace App\Support;

use App\System\Settings;

/** `security.impersonation` of the global settings (contracts/support-access.md): feature switch, longest session, customer approval for `act`, notifying the customer. */
final readonly class ImpersonationSettings
{
    public const KEY = 'security.impersonation';
    private const DEFAULTS = ['enabled' => true, 'maxMinutes' => 60, 'requireCustomerApprovalForAct' => false, 'notifyCustomer' => true];

    public function __construct(private Settings $settings)
    {
    }

    /** @return array{enabled: bool, maxMinutes: int, requireCustomerApprovalForAct: bool, notifyCustomer: bool} */
    public function get(): array
    {
        $stored = $this->settings->getJson(self::KEY) ?? [];
        $values = array_intersect_key($stored, self::DEFAULTS) + self::DEFAULTS;
        $values['maxMinutes'] = max(5, min(60, (int) $values['maxMinutes']));

        return $values;
    }

    /** @param array<string, mixed> $changes */
    public function set(array $changes): void
    {
        $this->settings->setJson(self::KEY, array_intersect_key($changes, self::DEFAULTS) + $this->get());
    }
}
