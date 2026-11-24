<?php

declare(strict_types=1);

namespace App\Bulk;

use App\Api\ProblemException;
use App\Entity\Job;
use App\Entity\Service;
use App\Entity\User;
use App\Hosting\Php\PhpController;
use App\Hosting\Php\PhpInventory;
use App\Project\Environments;
use App\Security\Access;
use App\Security\Visibility;
use App\Service\DeploymentController;
use App\Service\ServiceController;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;

/** `POST /bulk/services`: start, stop, restart, redeploy and update of the PHP patch level, each through the single action of the service. */
final class ServiceBulk extends AbstractBulkHandler
{
    private const ACTIONS = ['start' => 'service.control', 'stop' => 'service.control', 'restart' => 'service.control', 'redeploy' => 'service.deploy', 'update_software' => 'software.update'];

    public function __construct(
        EntityManagerInterface $em,
        BulkCall $call,
        private readonly ServiceController $services,
        private readonly DeploymentController $deployments,
        private readonly PhpController $php,
        private readonly PhpInventory $inventory,
        private readonly Access $access,
    ) {
        parent::__construct($em, $call);
    }

    public function resource(): string
    {
        return 'services';
    }

    public function actions(): array
    {
        return self::ACTIONS;
    }

    protected function params(): array
    {
        return ['update_software' => ['toVersion']];
    }

    protected function optional(): array
    {
        return ['update_software' => ['toVersion']];
    }

    public function resolve(User $user, array $filter): array
    {
        $qb = Visibility::environments($this->em->createQueryBuilder()->select('s')->from(Service::class, 's')->join('s.environment', 'e'), 'e', $user); // joins the project as vis_p and the subscription as vis_s
        foreach (['kind' => 's.kind', 'status' => 's.status', 'environmentId' => 'e.id'] as $name => $field) {
            ($v = self::text($filter, $name)) !== null && $qb->andWhere("{$field} = :{$name}")->setParameter($name, $v);
        }
        ($v = self::text($filter, 'projectId')) !== null && $qb->andWhere('vis_p.id = :projectId')->setParameter('projectId', $v);
        ($v = self::text($filter, 'subscriptionId')) !== null && $qb->andWhere('IDENTITY(vis_p.subscription) = :subscriptionId')->setParameter('subscriptionId', $v);
        ($q = self::text($filter, 'q')) !== null && $qb->andWhere('LOWER(s.name) LIKE :q')->setParameter('q', '%'.addcslashes(mb_strtolower($q), '%_\\').'%');

        return $this->ids($qb->orderBy('s.name'), 's');
    }

    public function inspect(User $user, string $action, string $id, array $params, Request $base): array
    {
        $service = $this->access->load(Service::class, $id, self::ACTIONS[$action]); // 404 when hidden, 403 without the capability
        Environments::assertUsable($service->getEnvironment());
        in_array($service->getStatus(), ['provisioning', 'deleting'], true) && throw ProblemException::conflict('service.not_running');
        $preview = [];
        switch ($action) {
            case 'start':
                $service->getStatus() === 'online' && throw ProblemException::conflict('service.already_running');
                break;
            case 'stop':
                $service->getStatus() === 'stopped' && throw ProblemException::conflict('service.not_running');
                break;
            case 'restart':
                $service->getStatus() === 'stopped' && throw ProblemException::conflict('service.not_running');
                break;
            case 'redeploy':
                $service->isDatabase() && throw ProblemException::conflict('service.kind_invalid');
                break;
            default:
                PhpInventory::isPhp($service) || throw new ProblemException(409, 'software.template_unsupported');
                $service->getStatus() === 'online' || throw ProblemException::conflict('service.not_running');
                $row = $this->inventory->describe($service);
                $row['upgrade']['patch'] === null && throw ProblemException::conflict('php.already_current');
                isset($params['toVersion']) && $params['toVersion'] !== $row['upgrade']['patch'] && throw ProblemException::conflict('update.version_changed', ['available' => $row['upgrade']['patch']]);
                $preview = ['from' => $row['patchVersion'], 'to' => $row['upgrade']['patch']];
        }

        return ['name' => $service->getName(), 'preview' => $preview];
    }

    public function execute(User $user, string $action, string $id, array $params, Request $base): ?Job
    {
        $cap = self::ACTIONS[$action];
        $response = $this->call->run($base, $cap, ['confirm' => true] + ($action === 'update_software' ? ['target' => 'patch'] : []), fn (Request $r) => match ($action) {
            'start' => $this->services->start($id, $user),
            'stop' => $this->services->stop($id, $user),
            'restart' => $this->services->restart($id, $user),
            'redeploy' => $this->deployments->create($id, $r, $user),
            default => $this->php->upgrade($id, $r, $user),
        });

        return $this->jobOf($response);
    }
}
