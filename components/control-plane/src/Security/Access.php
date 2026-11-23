<?php

declare(strict_types=1);

namespace App\Security;

use App\Api\ProblemException;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The one place that decides access. Hidden resources answer 404, visible ones without the capability 403.
 * The capability defaults to the `x-capability` of the current operation (route default `_cap`).
 */
final readonly class Access
{
    public function __construct(
        private EntityManagerInterface $em,
        private Security $security,
        private RequestStack $requests,
    ) {
    }

    public function user(): User
    {
        $user = $this->security->getUser();

        return $user instanceof User ? $user : throw new ProblemException(401, 'auth.unauthorized');
    }

    public function grants(): Grants
    {
        return $this->user()->grants();
    }

    /**
     * Loads a resource the user may see and act on.
     *
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    public function load(string $class, string $id, ?string $capability = null): object
    {
        $entity = $this->em->find($class, $id);
        if ($entity === null || $entity instanceof Scoped && !$this->grants()->canSee($entity)) {
            throw ProblemException::notFound(strtolower((new \ReflectionClass($class))->getShortName()).'.not_found');
        }
        $this->require($entity instanceof Scoped ? $entity : null, $capability);

        return $entity;
    }

    /** @throws ProblemException 403 */
    public function require(?Scoped $subject = null, ?string $capability = null): void
    {
        $capability ??= (string) $this->requests->getCurrentRequest()?->attributes->get('_cap');
        if (!$this->grants()->has($capability, $subject)) {
            throw new ProblemException(403, 'auth.forbidden', ['capability' => $capability]);
        }
    }

    public function can(string $capability, ?Scoped $subject = null): bool
    {
        return $this->grants()->has($capability, $subject);
    }

    /**
     * @param list<string> $prefixes capability families relevant for the resource, e.g. ['service.']
     *
     * @return list<string>
     */
    public function permissions(?Scoped $subject, array $prefixes): array
    {
        return $this->grants()->at($subject, $prefixes);
    }
}
