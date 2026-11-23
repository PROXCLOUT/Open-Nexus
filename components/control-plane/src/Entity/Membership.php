<?php

declare(strict_types=1);

namespace App\Entity;

use App\Security\Role;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'memberships')]
#[ORM\UniqueConstraint(columns: ['user_id', 'project_id'])]
class Membership
{
    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    public function __construct(
        #[ORM\ManyToOne(inversedBy: 'memberships')]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private User $user,
        #[ORM\ManyToOne(inversedBy: 'memberships')]
        #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
        private ?Project $project,
        #[ORM\Column(enumType: Role::class, length: 20)]
        private Role $role,
    ) {
        $this->id = Wire::id();
        $user->addMembership($this);
        $project?->addMembership($this);
    }

    public function getUser(): User
    {
        return $this->user;
    }

    /** null = platform-wide */
    public function getProject(): ?Project
    {
        return $this->project;
    }

    public function getRole(): Role
    {
        return $this->role;
    }
}
