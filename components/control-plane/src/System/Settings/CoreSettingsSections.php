<?php

declare(strict_types=1);

namespace App\System\Settings;

/** The sections of the contract that belong to the platform core (generated definitions). */
final class CoreSettingsSections implements SettingsSectionProvider
{
    public function sections(): array
    {
        return SectionDefinitions::SECTIONS;
    }
}
