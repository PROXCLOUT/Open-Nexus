<?php

declare(strict_types=1);

namespace App\System;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Capacity\CapacitySettings;
use App\Entity\User;
use App\Event\Events;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * `GET|PATCH /system/settings/{section}`. Implemented so far: `capacity`; the other sections are known but answer
 * `501 feature.not_available` until their owners arrive. A change needs the re-authentication of `x-reauth` (the contract's "bedingt"
 * is enforced as always: the gate cannot look at the fields), is audited (`settings.section.changed`, field names and before/after) and raises `settings.changed`.
 */
final class SettingsController extends ApiController
{
    private const SECTIONS = ['general', 'customerDefaults', 'hostingDefaults', 'dns', 'mail', 'backups', 'security', 'notifications', 'updates', 'store', 'legal', 'capacity', 'certificates', 'files', 'terminal', 'ssh', 'waf', 'intrusionPrevention', 'malware', 'vulnerabilities', 'monitoring'];

    public function __construct(private readonly CapacitySettings $capacity, private readonly Audit $audit, private readonly Events $events)
    {
    }

    #[Op('GET', '/system/settings/{section}', 'getSystemSettingsSection', 'settings.read')]
    public function show(string $section): JsonResponse
    {
        return $this->json($this->read($section));
    }

    #[Op('PATCH', '/system/settings/{section}', 'updateSystemSettingsSection', 'settings.manage')]
    public function update(string $section, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $this->read($section); // 404 / 501
        $body = Body::from($request);
        $version = $body->int('version', 0);
        $changes = $body->object('changes');
        $before = $this->capacity->get();
        $after = $this->capacity->patch($version, $changes);
        $fields = array_keys(array_filter($after, static fn (mixed $v, string $k) => $k !== 'version' && $before[$k] !== $v, ARRAY_FILTER_USE_BOTH));
        $this->audit->log('settings.section.changed', [
            'category' => 'configuration', 'actor' => ['type' => 'user', 'id' => $user->getId()], 'resource' => ['type' => 'settings', 'id' => $section],
            'metadata' => ['section' => $section, 'fields' => implode(',', $fields), 'before' => json_encode(array_intersect_key($before, array_flip($fields))), 'after' => json_encode(array_intersect_key($after, array_flip($fields)))],
        ]);
        $this->events->publish('settings.changed', ['section' => $section, 'by' => $user->getName()], []);

        return $this->json($after);
    }

    /** @return array<string, mixed> */
    private function read(string $section): array
    {
        in_array($section, self::SECTIONS, true) || throw ProblemException::notFound('settings.section_not_found');

        return $section === 'capacity' ? $this->capacity->get() : throw new ProblemException(501, 'feature.not_available');
    }
}
