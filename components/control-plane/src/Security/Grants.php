<?php

declare(strict_types=1);

namespace App\Security;

/** What one user may do: the roles of their active memberships on platform, customers and subscriptions. */
final readonly class Grants
{
    /**
     * @param array<string, Role> $customers     customer id => owner|admin
     * @param array<string, Role> $subscriptions subscription id => developer|editor|readonly
     */
    public function __construct(
        public bool $operator,
        public array $customers,
        public array $subscriptions,
        /** @var list<string>|null personal API token: only these capabilities (a subset of what the roles grant) */
        public ?array $allowed = null,
        /** personal API token bound to one project: nothing of other projects */
        public ?string $projectId = null,
        /** @var list<string>|null operator role (ADR-0021): only these capabilities; null = administrator (all) */
        public ?array $operatorCaps = null,
    ) {
    }

    /** Without a subject: held anywhere (the result is then restricted to what the user may see). */
    public function has(string $capability, ?Scoped $subject = null): bool
    {
        if ($this->allowed !== null && !in_array($capability, $this->allowed, true)) {
            return false;
        }
        if ($subject instanceof InProject && $this->projectId !== null && $subject->projectId() !== $this->projectId) {
            return false;
        }
        if ($this->operator) {
            return $this->operatorCaps === null || in_array($capability, $this->operatorCaps, true);
        }
        $roles = $subject === null ? [...$this->customers, ...$this->subscriptions] : $this->rolesAt($subject);
        foreach ($roles as $role) {
            if (Capabilities::granted($role, $capability)) {
                return true;
            }
        }

        return false;
    }

    /** An operator with the full role (all capabilities, including `content.access`) */
    public function isAdministrator(): bool
    {
        return $this->operator && $this->operatorCaps === null;
    }

    /** Hidden resources answer 404, visible but forbidden ones 403. */
    public function canSee(Scoped $subject): bool
    {
        if ($subject instanceof InProject && $this->projectId !== null && $subject->projectId() !== $this->projectId) {
            return false;
        }

        return $this->operator || $this->rolesAt($subject) !== [];
    }

    /** @return list<string> the capabilities of the user at this subject, optionally only those starting with one of the prefixes */
    public function at(?Scoped $subject, array $prefixes = []): array
    {
        $caps = array_filter(
            Capabilities::all(),
            fn (string $c) => $this->has($c, $subject) && ($prefixes === [] || array_filter($prefixes, static fn (string $p) => str_starts_with($c, $p)) !== []),
        );

        return array_values($caps);
    }

    /** @return list<Role> */
    private function rolesAt(Scoped $subject): array
    {
        $roles = [];
        if (isset($this->customers[$subject->customerId()])) {
            $roles[] = $this->customers[$subject->customerId()];
        }
        if ($subject->subscriptionId() !== null && isset($this->subscriptions[$subject->subscriptionId()])) {
            $roles[] = $this->subscriptions[$subject->subscriptionId()];
        }

        return $roles;
    }
}
