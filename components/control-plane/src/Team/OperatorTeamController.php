<?php

declare(strict_types=1);

namespace App\Team;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Page;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\Membership;
use App\Identity\Members;
use App\Identity\PasswordLinks;
use App\Entity\OperatorRole;
use App\Entity\User;
use App\Security\OperatorRoles;
use App\Security\Role;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Operator team and roles (ADR-0021): built-in roles (`administrator`, `support`, `technician`, `readonly`) and custom roles as a checklist of the
 * operator capability catalog. Changes are for administrators only and can never grant more than the editor holds; the last administrator
 * cannot be demoted. Every change is audited.
 */
final class OperatorTeamController extends ApiController
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly Audit $audit, private readonly PasswordLinks $links, private readonly Members $members)
    {
    }

    #[Op('GET', '/system/operator-capabilities', 'listOperatorCapabilities', 'operator.team.read')]
    public function capabilities(#[CurrentUser] User $user): JsonResponse
    {
        $grants = $user->grants();

        return $this->json(['items' => array_map(static fn (string $c) => OperatorRoles::split($c) + ['id' => $c, 'sensitive' => in_array($c, [OperatorRoles::CONTENT, OperatorRoles::PURGE, OperatorRoles::SHELL], true), 'held' => $grants->has($c)], OperatorRoles::catalog())]);
    }

    #[Op('GET', '/system/operator-roles', 'listOperatorRoles', 'operator.team.read')]
    public function roles(): JsonResponse
    {
        $counts = $this->counts();
        $items = array_map(fn (string $id) => $this->builtinView($id, $counts[$id] ?? 0), OperatorRoles::BUILTIN);
        foreach ($this->em->getRepository(OperatorRole::class)->findBy([], ['name' => 'ASC']) as $role) {
            $items[] = $this->customView($role, $counts[$role->getId()] ?? 0);
        }

        return $this->json(['items' => $items]);
    }

    #[Op('POST', '/system/operator-roles', 'createOperatorRole', 'operator.team.manage')]
    public function create(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $this->administrator($user);
        [$name, $description, $capabilities] = $this->input(Body::from($request), $user);
        $role = new OperatorRole($name, $description, $capabilities);
        $this->em->persist($role);
        $this->em->flush();
        $this->audit->log('operator.role.created', ['actor' => ['type' => 'user', 'id' => $user->getId()], 'resource' => ['type' => 'operator_role', 'id' => $role->getId()], 'metadata' => ['name' => $name, 'capabilities' => $capabilities, 'content_access' => in_array(OperatorRoles::CONTENT, $capabilities, true)]]);

        return $this->json($this->customView($role, 0), 201);
    }

    #[Op('PATCH', '/system/operator-roles/{roleId}', 'updateOperatorRole', 'operator.team.manage')]
    public function update(string $roleId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $this->administrator($user);
        $role = $this->custom($roleId);
        [$name, $description, $capabilities] = $this->input(Body::from($request), $user);
        $before = $role->getCapabilities();
        $role->update($name, $description, $capabilities);
        $this->em->flush();
        foreach ($this->em->getRepository(Membership::class)->findBy(['customRole' => $role]) as $m) {
            $m->getUser()->overrideGrants(null);
        }
        $this->audit->log('operator.role.updated', ['actor' => ['type' => 'user', 'id' => $user->getId()], 'resource' => ['type' => 'operator_role', 'id' => $role->getId()], 'metadata' => ['name' => $name, 'added' => array_values(array_diff($capabilities, $before)), 'removed' => array_values(array_diff($before, $capabilities)), 'content_access' => in_array(OperatorRoles::CONTENT, $capabilities, true)]]);

        return $this->json($this->customView($role, $this->counts()[$role->getId()] ?? 0));
    }

    #[Op('DELETE', '/system/operator-roles/{roleId}', 'deleteOperatorRole', 'operator.team.manage')]
    public function delete(string $roleId, #[CurrentUser] User $user): Response
    {
        $this->administrator($user);
        $role = $this->custom($roleId);
        $count = $this->counts()[$role->getId()] ?? 0;
        $count === 0 || throw ProblemException::conflict('operator.role_in_use', ['count' => $count]);
        $this->em->remove($role);
        $this->em->flush();
        $this->audit->log('operator.role.deleted', ['actor' => ['type' => 'user', 'id' => $user->getId()], 'resource' => ['type' => 'operator_role', 'id' => $roleId], 'metadata' => ['name' => $role->getName()]]);

        return new Response(null, 204);
    }

    #[Op('GET', '/system/operators', 'listOperators', 'operator.team.read')]
    public function operators(Request $request): JsonResponse
    {
        $page = Page::from($request);
        $qb = $this->em->createQueryBuilder()->select('m')->from(Membership::class, 'm')->join('m.user', 'u')->where('m.role = :role')->setParameter('role', Role::Operator);

        return $this->json($page->query($qb, 'm', ['u.email', 'u.name'], ['name' => 'u.name', 'email' => 'u.email'], 'name', fn (Membership $m) => $this->operatorView($m)));
    }

    #[Op('GET', '/system/operators/{userId}', 'getOperator', 'operator.team.read')]
    public function show(string $userId): JsonResponse
    {
        $membership = $this->operator($userId);

        return $this->json($this->operatorView($membership) + ['security' => $this->members->security($membership->getUser())]);
    }

    /** Deactivate / reactivate an operator: the role and the account stay, the access goes. Never the last active administrator, never oneself. */
    #[Op('PATCH', '/system/operators/{userId}', 'updateOperator', 'operator.team.manage')]
    public function updateOperator(string $userId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $this->administrator($user);
        $status = Body::from($request)->string('status', 1, 10);
        in_array($status, ['active', 'disabled'], true) || throw ProblemException::invalid('status', 'active or disabled');
        $membership = $this->operator($userId);
        if ($status !== $membership->getStatus() && $membership->getStatus() !== 'invited') {
            if ($status === 'disabled') {
                $this->assertRemovable($membership, $user);
                $membership->disable();
            } else {
                $membership->activate();
            }
            $membership->getUser()->overrideGrants(null);
            $this->em->flush();
            $this->audit->log('operator.status.changed', ['actor' => ['type' => 'user', 'id' => $user->getId()], 'resource' => ['type' => 'user', 'id' => $userId], 'metadata' => ['status' => $status, 'role' => self::roleOf($membership)['id']]]);
        }

        return $this->json($this->operatorView($membership));
    }

    /** Takes the operator role away (the account and any customer roles stay). Never the last active administrator, never oneself. */
    #[Op('DELETE', '/system/operators/{userId}', 'removeOperator', 'operator.team.manage')]
    public function removeOperator(string $userId, #[CurrentUser] User $user): Response
    {
        $this->administrator($user);
        $membership = $this->operator($userId);
        $this->assertRemovable($membership, $user);
        $role = self::roleOf($membership)['id'];
        $target = $membership->getUser();
        $target->getMemberships()->removeElement($membership);
        $this->em->remove($membership);
        $this->em->flush();
        $target->overrideGrants(null);
        $this->audit->log('operator.removed', ['actor' => ['type' => 'user', 'id' => $user->getId()], 'resource' => ['type' => 'user', 'id' => $userId], 'metadata' => ['role' => $role]]);

        return new Response(null, 204);
    }

    #[Op('PUT', '/system/operators/{userId}/role', 'assignOperatorRole', 'operator.team.manage')]
    public function assign(string $userId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $this->administrator($user);
        $roleId = Body::from($request)->string('roleId', 1, 26);
        $membership = $this->em->getRepository(Membership::class)->findOneBy(['user' => $userId, 'role' => Role::Operator]) ?? throw ProblemException::notFound('operator.not_found');
        $custom = OperatorRoles::isBuiltin($roleId) ? null : $this->custom($roleId);
        $capabilities = OperatorRoles::capabilitiesOf($custom === null ? $roleId : 'custom', $custom);
        $this->assertHeld($user, $capabilities ?? OperatorRoles::catalog());

        $wasAdministrator = $membership->isActive() && $membership->getOperatorRole() === 'administrator';
        if ($wasAdministrator && $roleId !== 'administrator' && $this->administrators() <= 1) {
            throw ProblemException::conflict('operator.last_administrator');
        }
        $from = $membership->getOperatorRole() === 'custom' ? (string) $membership->getCustomRole()?->getId() : $membership->getOperatorRole();
        $membership->setOperatorRole($roleId, $custom);
        $this->em->flush();
        $this->audit->log('operator.role.assigned', ['actor' => ['type' => 'user', 'id' => $user->getId()], 'resource' => ['type' => 'user', 'id' => $userId], 'metadata' => ['from' => $from, 'to' => $roleId, 'content_access' => $capabilities === null || in_array(OperatorRoles::CONTENT, $capabilities, true)]]);

        return $this->json($this->operatorView($membership));
    }

    /** A link to set the password of an operator (new password, forgotten password): by e-mail and/or to copy. Administrators only; the link ends all older ones and the sign-in with it still asks for the second factor. */
    #[Op('POST', '/system/operators/{userId}/password-link', 'createOperatorPasswordLink', 'operator.team.manage')]
    public function passwordLink(string $userId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $this->administrator($user);
        $membership = $this->em->getRepository(Membership::class)->findOneBy(['user' => $userId, 'role' => Role::Operator]) ?? throw ProblemException::notFound('operator.not_found');
        $target = $membership->getUser();
        $options = $this->links->options(Body::from($request), $target);

        return $this->json($this->links->deliver($target, $user, $options, null, null, ['inviter' => $user->getName()]), 201);
    }

    /** @throws ProblemException 404 operator.not_found (also for a user that is only a customer user) */
    private function operator(string $userId): Membership
    {
        return $this->em->getRepository(Membership::class)->findOneBy(['user' => $userId, 'role' => Role::Operator]) ?? throw ProblemException::notFound('operator.not_found');
    }

    /** @throws ProblemException 409 operator.self, 409 operator.last_administrator */
    private function assertRemovable(Membership $membership, User $actor): void
    {
        $membership->getUser()->getId() !== $actor->getId() || throw ProblemException::conflict('operator.self');
        $membership->isActive() && $membership->getOperatorRole() === 'administrator' && $this->administrators() <= 1 && throw ProblemException::conflict('operator.last_administrator');
    }

    /** Roles, assignments and their audit are for administrators of the platform (the full role) */
    private function administrator(User $user): void
    {
        $user->grants()->isAdministrator() || throw new ProblemException(403, 'auth.forbidden', ['capability' => OperatorRoles::MANAGE]);
    }

    /** @param list<string> $capabilities never more than the editor holds himself */
    private function assertHeld(User $user, array $capabilities): void
    {
        $grants = $user->grants();
        $more = array_values(array_filter($capabilities, static fn (string $c) => !$grants->has($c)));
        $more === [] || throw new ProblemException(403, 'operator.role_escalation', ['capabilities' => implode(', ', $more)]);
    }

    /** @return array{string, string|null, list<string>} */
    private function input(Body $body, User $user): array
    {
        $name = $body->string('name', 2, 60);
        $description = $body->optionalString('description', 1, 300);
        $list = $body->optionalList('capabilities', 0, 300) ?? throw ProblemException::invalid('capabilities', 'required');
        $catalog = OperatorRoles::catalog();
        foreach ($list as $c) {
            is_string($c) && in_array($c, $catalog, true) || throw ProblemException::invalid('capabilities', 'known operator capabilities');
        }
        $capabilities = array_values(array_unique($list));
        $this->assertHeld($user, $capabilities);

        return [$name, $description, $capabilities];
    }

    private function custom(string $id): OperatorRole
    {
        if (OperatorRoles::isBuiltin($id)) {
            throw ProblemException::conflict('operator.role_builtin');
        }

        return $this->em->find(OperatorRole::class, $id) ?? throw ProblemException::notFound('operator.role_not_found');
    }

    /** Active administrators: the last one cannot be demoted */
    private function administrators(): int
    {
        return (int) $this->em->createQueryBuilder()->select('COUNT(m.id)')->from(Membership::class, 'm')
            ->where('m.role = :role AND m.operatorRole = :admin AND m.status = :active')
            ->setParameter('role', Role::Operator)->setParameter('admin', 'administrator')->setParameter('active', 'active')->getQuery()->getSingleScalarResult();
    }

    /** @return array<string, int> role id => number of operators */
    private function counts(): array
    {
        $counts = [];
        foreach ($this->em->getRepository(Membership::class)->findBy(['role' => Role::Operator]) as $m) {
            $key = $m->getOperatorRole() === 'custom' ? (string) $m->getCustomRole()?->getId() : $m->getOperatorRole();
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }

        return $counts;
    }

    /** @return array<string, mixed> */
    private function builtinView(string $id, int $count): array
    {
        $capabilities = OperatorRoles::builtinCapabilities($id) ?? OperatorRoles::catalog();

        return ['id' => $id, 'name' => $id, 'description' => null, 'builtin' => true, 'capabilities' => $capabilities, 'grantsContentAccess' => in_array(OperatorRoles::CONTENT, $capabilities, true), 'operatorCount' => $count, 'createdAt' => null];
    }

    /** @return array<string, mixed> */
    private function customView(OperatorRole $role, int $count): array
    {
        $capabilities = OperatorRoles::capabilitiesOf('custom', $role) ?? [];

        return ['id' => $role->getId(), 'name' => $role->getName(), 'description' => $role->getDescription(), 'builtin' => false, 'capabilities' => $capabilities, 'grantsContentAccess' => in_array(OperatorRoles::CONTENT, $capabilities, true), 'operatorCount' => $count, 'createdAt' => $role->getCreatedAt()->format('Y-m-d\TH:i:s\Z')];
    }

    /** @return array<string, mixed> */
    private function operatorView(Membership $m): array
    {
        $user = $m->getUser();

        return ['id' => $user->getId(), 'email' => $user->getEmail(), 'name' => $user->getName(), 'status' => $m->getStatus(), 'role' => self::roleOf($m)];
    }

    /** @return array{id: string, name: string, builtin: bool, grantsContentAccess: bool} the role of an operator membership */
    public static function roleOf(Membership $m): array
    {
        $custom = $m->getCustomRole();
        $capabilities = OperatorRoles::capabilitiesOf($m->getOperatorRole(), $custom);

        return [
            'id' => $custom?->getId() ?? $m->getOperatorRole(), 'name' => $custom?->getName() ?? $m->getOperatorRole(), 'builtin' => $custom === null,
            'grantsContentAccess' => $capabilities === null || in_array(OperatorRoles::CONTENT, $capabilities, true),
        ];
    }
}
