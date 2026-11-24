<?php

declare(strict_types=1);

namespace App\System\Settings;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Registers sections of `/system/settings`. Other areas implement this interface (the tag is applied automatically) to store their
 * settings generically: they only describe the fields, `SettingsEngine` does read, validate, version, audit and secrets.
 *
 * A section is `['key' => storage key, 'fields' => list<field>]`; a field is `['path', 'type', 'default', 'min', 'max', 'maxLength', 'pattern',
 * 'options', 'nullable', 'secret', 'reauth', 'appliesTo', 'dependsOn']` (see `SectionDefinitions`). Texts follow `settings.<section>.<path>.label|hint|help|example`
 * (options: `…<path>.option.<value>`), section texts `settings.<section>.title|hint|help`; put them in `components/ui/src/i18n/parts/`.
 */
#[AutoconfigureTag('app.settings_section')]
interface SettingsSectionProvider
{
    /** @return array<string, array{key: string, fields: list<array<string, mixed>>, capability?: string}> section id => definition */
    public function sections(): array;
}
