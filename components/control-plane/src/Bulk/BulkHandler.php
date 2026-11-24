<?php

declare(strict_types=1);

namespace App\Bulk;

use App\Entity\Job;
use App\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\HttpFoundation\Request;

/**
 * One kind of resource a bulk action works on. The handler never re-implements an action: `inspect` is the dry run of the single action (its plan, or the same
 * preconditions) and `execute` runs the single action itself, so a bulk action can never do what the single one would refuse (`x-item-capability`).
 * Refusals are `ProblemException`s: 404 becomes `skipped` (`*.not_found`), 403 `forbidden`, 409/422 `skipped` with the problem code.
 */
#[AutoconfigureTag('nexus.bulk_handler')]
interface BulkHandler
{
    /** `subscriptions`, `services`, `domains`, `customers` or `software` */
    public function resource(): string;

    /** @return array<string, string> action => capability of the single action (`x-item-capability`) */
    public function actions(): array;

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed> the parameters as they will be used (and hashed into the plan)
     */
    public function validate(string $action, array $params): array;

    /**
     * @param array<string, mixed> $filter query parameters of the list of the resource
     *
     * @return list<string> ids the user may see, at most one more than the maximum batch (the caller rejects larger sets)
     */
    public function resolve(User $user, array $filter): array;

    /**
     * Dry run of one item.
     *
     * @param array<string, mixed> $params
     *
     * @return array{name: string, preview?: array<string, mixed>, warnings?: list<array{key: string, params?: array<string, mixed>}>}
     */
    public function inspect(User $user, string $action, string $id, array $params, Request $base): array;

    /**
     * Runs one item. A job it starts becomes a child of the operation (`JobQueue::asChildOf`); `null` = done inline.
     *
     * @param array<string, mixed> $params
     */
    public function execute(User $user, string $action, string $id, array $params, Request $base): ?Job;

    /**
     * Seconds before the first item may start (the software handler waits for the maintenance window).
     *
     * @param array<string, mixed> $params
     */
    public function startDelay(array $params): int;

    /**
     * @param array<string, mixed> $params
     *
     * @return list<array{string, array<string, scalar|null>}|string> `plan.*` steps of the whole action
     */
    public function steps(string $action, array $params, int $count): array;
}
