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

    public function create(string $email, string $name, string $password, string $locale = 'de', bool $operator = false): User
    {
        $user = new User($email, $name, $locale);
        $user->setPasswordHash($this->hasher->hashPassword($user, $password));
        $this->em->persist($user);
        if ($operator) {
            $this->em->persist(new Membership($user, null, Role::Operator));
        }
        $this->em->flush();

        return $user;
    }
}
