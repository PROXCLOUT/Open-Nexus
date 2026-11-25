<?php

declare(strict_types=1);

namespace App\Store;

use App\Entity\StoreItem;
use App\Entity\User;

/**
 * The Store as customers and installation jobs see it: the signed catalog of the image (`Store`, static) plus the entries of the
 * operator (`LocalStore`, ADR-0018). Both have the same array shape, so extension code does not care where an entry comes from.
 */
final readonly class StoreCatalog
{
    public function __construct(private LocalStore $local)
    {
    }

    /** @return list<array<string, mixed>> */
    public function all(User $user): array
    {
        return [...Store::all(), ...$this->local->catalogFor($user)];
    }

    /**
     * Any entry that can be resolved, including disabled local ones (installed extensions still need their releases). Installing
     * checks `local.status` and the visibility itself.
     *
     * @return array<string, mixed>|null
     */
    public function find(string $id): ?array
    {
        $static = Store::find($id);
        if ($static !== null || !str_starts_with($id, 'local.')) {
            return $static;
        }
        $item = $this->local->entity($id);

        return $item === null ? null : $this->local->catalogItem($item);
    }

    /** One-click templates including local script-based entries (`ServiceSpec`, `ServiceCreator`). @return array<string, mixed>|null */
    public function template(string $id): ?array
    {
        if (($item = Store::template($id)) !== null) {
            return $item;
        }
        if (!str_starts_with($id, 'local.')) {
            return null;
        }
        $entity = $this->local->entity($id);

        return $entity !== null && $entity->getKind() === 'template' && $entity->getPublishedVersion() !== null
            ? $this->local->catalogItem($entity)
            : null;
    }

    /** What the customer Store shows: static entries, and local ones only when published, enabled and visible to the user. @return array<string, mixed>|null */
    public function findVisible(string $id, User $user): ?array
    {
        $item = $this->find($id);
        if ($item === null || ($item['trust'] ?? null) !== 'local') {
            return $item;
        }
        $entity = $this->local->entity($id);

        return $entity !== null && $entity->getStatus() === 'published' && $this->local->visibleTo($entity, $user) ? $this->local->catalogItem($entity, $user) : null;
    }

    public function entity(string $id): ?StoreItem
    {
        return $this->local->entity($id);
    }

    /** Public representation (`StoreItem`) @param array<string, mixed> $item @return array<string, mixed> */
    public static function view(array $item): array
    {
        unset($item['local']);
        $view = Store::view($item);
        $view += ['description' => null];

        return $view;
    }
}
