<?php

declare(strict_types=1);

namespace App\SecurityOps;

use App\Api\Body;
use App\Entity\User;
use App\Event\Events;

/** The shared part of `PATCH /system/waf` and `PATCH /system/intrusion-prevention`: merge patch with version, audit (`settings.section.changed`, never write-only values) and `settings.changed`. */
final readonly class SectionChanges
{
    /** Fields whose value never goes into the audit log */
    private const SECRET = ['console.enrollmentKey'];

    public function __construct(private SecAudit $audit, private Events $events)
    {
    }

    /**
     * @param \Closure(): array<string, mixed>                          $view  the section as shown
     * @param \Closure(int, array<string, mixed>): void                 $apply patch(version, changes)
     *
     * @return array<string, mixed> the section after the change
     */
    public function patch(string $section, Body $body, User $user, \Closure $view, \Closure $apply): array
    {
        $version = $body->int('version', 0);
        $changes = $body->object('changes');
        $before = self::flat($view());
        $apply($version, $changes);
        $after = $view();
        $flat = self::flat($after);
        $fields = array_keys(array_filter($flat, static fn (mixed $v, string $k) => $k !== 'version' && ($before[$k] ?? null) !== $v, ARRAY_FILTER_USE_BOTH));
        foreach (self::SECRET as $secret) {
            in_array($secret, array_keys(self::flat($changes)), true) && $fields[] = $secret;
        }
        $fields = array_values(array_unique($fields));
        $plain = array_values(array_diff($fields, self::SECRET));
        $this->audit->log($user, 'settings.section.changed', $section, [
            'section' => $section,
            'fields' => implode(',', $fields),
            'before' => json_encode(array_intersect_key($before, array_flip($plain))),
            'after' => json_encode(array_intersect_key($flat, array_flip($plain))),
        ]);
        $this->events->publish('settings.changed', ['section' => $section, 'by' => $user->getName()], []);

        return $after;
    }

    /** @param array<string, mixed> $data @return array<string, mixed> dotted paths; lists stay values */
    private static function flat(array $data, string $prefix = ''): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            is_array($value) && $value !== [] && !array_is_list($value) ? $out += self::flat($value, $prefix.$key.'.') : $out[$prefix.$key] = $value;
        }

        return $out;
    }
}
