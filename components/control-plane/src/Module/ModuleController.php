<?php

declare(strict_types=1);

namespace App\Module;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\User;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * `/system/modules`: the module switches (HP-10). Reading needs `settings.read`, switching `settings.manage` plus a fresh re-authentication
 * (`x-reauth`). Every change is audited (`module.enabled` / `module.disabled`). Data is never touched: a switched-off module only stops answering.
 */
final class ModuleController extends ApiController
{
    public function __construct(private readonly Modules $modules, private readonly Audit $audit)
    {
    }

    #[Op('GET', '/system/modules', 'listModules', 'settings.read')]
    public function list(): JsonResponse
    {
        return $this->json(['items' => $this->items()]);
    }

    #[Op('PUT', '/system/modules/{moduleId}', 'setModule', 'settings.manage')]
    public function set(string $moduleId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        Modules::exists($moduleId) || throw ProblemException::notFound('module.not_found');
        $enabled = Body::from($request)->optionalBool('enabled') ?? throw ProblemException::invalid('enabled', 'boolean');
        if ($this->modules->set($moduleId, $enabled)) {
            $this->audit->log($enabled ? 'module.enabled' : 'module.disabled', [
                'category' => 'configuration', 'actor' => ['type' => 'user', 'id' => $user->getId()], 'resource' => ['type' => 'module', 'id' => $moduleId],
                'metadata' => ['module' => $moduleId, 'default' => Modules::DEFAULTS[$moduleId]],
            ]);
        }

        return $this->json(array_values(array_filter($this->items(), static fn (array $m) => $m['id'] === $moduleId))[0]);
    }

    /** @return list<array{id: string, enabled: bool, default: bool}> */
    private function items(): array
    {
        $items = [];
        foreach ($this->modules->states() as $id => $enabled) {
            $items[] = ['id' => $id, 'enabled' => $enabled, 'default' => Modules::DEFAULTS[$id]];
        }

        return $items;
    }
}
