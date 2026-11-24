<?php

declare(strict_types=1);

namespace App\Bulk;

use App\Api\ProblemException;
use App\Customer\CustomerController;
use App\Entity\Customer;
use App\Entity\Job;
use App\Entity\User;
use App\Security\Visibility;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;

/** `POST /bulk/customers` (operators): suspend and resume through the single actions of the customer. */
final class CustomerBulk extends AbstractBulkHandler
{
    private const ACTIONS = ['suspend' => 'customer.suspend', 'resume' => 'customer.suspend'];

    public function __construct(EntityManagerInterface $em, BulkCall $call, private readonly CustomerController $customers)
    {
        parent::__construct($em, $call);
    }

    public function resource(): string
    {
        return 'customers';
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
        $qb = Visibility::customers($this->em->createQueryBuilder()->select('c')->from(Customer::class, 'c'), 'c', $user);
        foreach (['status' => 'c.status', 'kind' => 'c.kind'] as $name => $field) {
            ($v = self::text($filter, $name)) !== null && $qb->andWhere("{$field} = :{$name}")->setParameter($name, $v);
        }
        ($q = self::text($filter, 'q')) !== null && $qb->andWhere('LOWER(c.name) LIKE :q')->setParameter('q', '%'.addcslashes(mb_strtolower($q), '%_\\').'%');

        return $this->ids($qb->orderBy('c.name'), 'c');
    }

    public function inspect(User $user, string $action, string $id, array $params, Request $base): array
    {
        $customer = $this->em->find(Customer::class, $id) ?? throw ProblemException::notFound('customer.not_found');
        $response = $this->call->run($base, self::ACTIONS[$action], ['confirm' => false], fn (Request $r) => $action === 'suspend' ? $this->customers->suspend($id, $r, $user) : $this->customers->resume($id, $r, $user));

        return ['name' => $customer->getName(), 'preview' => $this->planned($response)['preview']];
    }

    public function execute(User $user, string $action, string $id, array $params, Request $base): ?Job
    {
        return $this->jobOf($this->call->run($base, self::ACTIONS[$action], ['confirm' => true], fn (Request $r) => $action === 'suspend' ? $this->customers->suspend($id, $r, $user) : $this->customers->resume($id, $r, $user)));
    }
}
