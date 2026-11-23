<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\Membership;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final readonly class UserFactory
{
    public function __construct(private EntityManagerInterface $em, private UserPasswordHasherInterface $hasher)
    {
    }

    /** `$password` null creates an account that cannot log in until an invitation is accepted. */
    public function create(string $email, string $name, ?string $password, string $locale = 'de', bool $operator = false): User
    {
        $user = new User($email, $name, $locale);
        $password === null || $this->setPassword($user, $password);
        $this->em->persist($user);
        if ($operator) {
            $this->em->persist(new Membership($user, Role::Operator));
        }
        $this->em->flush();

        return $user;
    }

    public function setPassword(User $user, string $password): void
    {
        $user->setPasswordHash($this->hasher->hashPassword($user, $password));
    }
}
