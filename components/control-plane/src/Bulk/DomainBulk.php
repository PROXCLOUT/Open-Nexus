<?php

declare(strict_types=1);

namespace App\Bulk;

use App\Api\ProblemException;
use App\Domain\DomainController;
use App\Entity\Domain;
use App\Entity\Job;
use App\Entity\User;
use App\Security\Access;
use App\Security\Visibility;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;

/** `POST /bulk/domains`: check the proof of ownership again (`verify`). */
final class DomainBulk extends AbstractBulkHandler
{
    private const ACTIONS = ['verify' => 'domain.manage'];

    public function __construct(EntityManagerInterface $em, BulkCall $call, private readonly DomainController $domains, private readonly Access $access)
    {
        parent::__construct($em, $call);
    }

    public function resource(): string
    {
        return 'domains';
    }

    public function actions(): array
    {
        return self::ACTIONS;
    }

    protected function params(): array
    {
        return [];
    }

    public function resolve(User $user, array $filter): array
    {
        $qb = Visibility::environments($this->em->createQueryBuilder()->select('d')->from(Domain::class, 'd')->join('d.environment', 'e'), 'e', $user);
        ($v = self::text($filter, 'verification')) !== null && $qb->andWhere('d.verificationStatus = :verification')->setParameter('verification', $v);
        ($v = self::text($filter, 'projectId')) !== null && $qb->andWhere('vis_p.id = :projectId')->setParameter('projectId', $v);
        ($v = self::text($filter, 'subscriptionId')) !== null && $qb->andWhere('IDENTITY(vis_p.subscription) = :subscriptionId')->setParameter('subscriptionId', $v);
        ($q = self::text($filter, 'q')) !== null && $qb->andWhere('LOWER(d.hostname) LIKE :q')->setParameter('q', '%'.addcslashes(mb_strtolower($q), '%_\\').'%');

        return $this->ids($qb->orderBy('d.hostname'), 'd');
    }

    public function inspect(User $user, string $action, string $id, array $params, Request $base): array
    {
        $domain = $this->access->load(Domain::class, $id, self::ACTIONS[$action]);
        $domain->getPendingRename() === null && $domain->isVerified() && throw ProblemException::conflict('domain.already_verified');

        return ['name' => $domain->getHostname()];
    }

    public function execute(User $user, string $action, string $id, array $params, Request $base): ?Job
    {
        return $this->jobOf($this->call->run($base, self::ACTIONS[$action], [], fn () => $this->domains->verify($id, $user)));
    }
}
