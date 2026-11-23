<?php

declare(strict_types=1);

namespace App\Api;

use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/** Loads project-scoped entities; hides what the user may not read (404), denies what they may not do (403). */
final readonly class Access
{
    public function __construct(private EntityManagerInterface $em, private AuthorizationCheckerInterface $auth)
    {
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    public function load(string $class, string $id, string $capability): object
    {
        $entity = $this->em->find($class, $id);
        $notFound = ProblemException::notFound(strtolower((new \ReflectionClass($class))->getShortName()).'.not_found');
        if ($entity === null || !$this->auth->isGranted('project.read', $entity)) {
            throw $notFound;
        }
        $this->require($capability, $entity);

        return $entity;
    }

    public function require(string $capability, ?object $subject = null): void
    {
        if (!$this->auth->isGranted($capability, $subject)) {
            throw new ProblemException(403, 'auth.forbidden', ['capability' => $capability]);
        }
    }
}
