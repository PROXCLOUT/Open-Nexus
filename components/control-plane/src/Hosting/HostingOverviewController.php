<?php

declare(strict_types=1);

namespace App\Hosting;

use App\Api\ApiController;
use App\Api\Op;
use App\Api\Page;
use App\Entity\CronJob;
use App\Entity\CronRun;
use App\Entity\Node;
use App\Entity\SshUser;
use App\Hosting\Ssh\SshGateway;
use App\Hosting\Ssh\SshPassword;
use App\System\Settings;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/** Operator overviews across all subscriptions (settings hub): SSH/SFTP logins with the gateway status, cron jobs with last runs and failures. Read only. */
final class HostingOverviewController extends ApiController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly SshGateway $gateway,
        private readonly SshPassword $passwords,
        private readonly Settings $settings,
    ) {
    }

    #[Op('GET', '/system/ssh', 'getSshOverview', 'ssh.system.read')]
    public function ssh(Request $request): JsonResponse
    {
        $count = fn (string $where = '1 = 1') => (int) $this->em->createQuery('SELECT COUNT(u.id) FROM '.SshUser::class." u WHERE {$where}")->getSingleScalarResult();
        $s = $this->gateway->settings();
        $applied = $this->settings->getJson('ssh.applied') ?? [];
        $qb = $this->em->createQueryBuilder()->select('u')->from(SshUser::class, 'u')->join('u.environment', 'e')->join('e.project', 'p')->join('p.subscription', 's')->join('s.customer', 'c');

        $page = Page::from($request)->query(
            $qb,
            'u',
            ['u.username', 'e.name', 'p.name', 's.name', 'c.name'],
            ['username' => 'u.username', 'createdAt' => 'u.createdAt', 'lastLoginAt' => 'u.lastLoginAt'],
            'username',
            static function (SshUser $u): array {
                $e = $u->getEnvironment();
                $sub = $e->getSubscription();
                $wire = $u->toArray();

                return [
                    'id' => $u->getId(), 'username' => $u->getUsername(), 'environmentId' => $e->getId(), 'environmentName' => $e->getName(),
                    'projectId' => $e->projectId(), 'projectName' => $e->getProject()->getName(), 'subscriptionId' => $sub->getId(), 'subscriptionName' => $sub->getName(),
                    'customerName' => $sub->getCustomer()->getName(), 'shell' => $u->hasShell(), 'passwordAuth' => $u->hasPasswordAuth(), 'keyCount' => count($u->getPublicKeys()),
                    'enabled' => $u->isEnabled(), 'status' => $wire['status'], 'lastLoginAt' => $wire['lastLoginAt'], 'createdAt' => $wire['createdAt'],
                ];
            },
        );

        return $this->json([
            'gateway' => [
                'enabled' => $s['enabled'], 'host' => $this->gateway->host(), 'port' => $s['port'], 'allowedKeyTypes' => $s['allowedKeyTypes'],
                'ftp' => ($s['ftps']['enabled'] ?? false) ? 'ftps' : 'off', 'allowPasswordAuth' => $this->passwords->allowed(), 'hostKeyFingerprints' => $this->gateway->hostKeys(),
                'nodes' => array_map(static fn (Node $n) => ['id' => $n->getId(), 'name' => $n->getName(), 'configured' => in_array($n->getId(), $applied, true)], $this->em->getRepository(Node::class)->findBy([], ['name' => 'ASC'])),
            ],
            'totals' => ['users' => $count(), 'enabled' => $count('u.enabled = true'), 'shell' => $count('u.shell = true'), 'passwordAuth' => $count('u.passwordAuth = true'), 'neverLoggedIn' => $count('u.lastLoginAt IS NULL')],
        ] + $page);
    }

    #[Op('GET', '/system/cron', 'getCronOverview', 'cron.system.read')]
    public function cron(Request $request): JsonResponse
    {
        $count = fn (string $where = '1 = 1') => (int) $this->em->createQuery('SELECT COUNT(j.id) FROM '.CronJob::class." j WHERE {$where}")->getSingleScalarResult();
        $failing = 'j.enabled = true AND j.lastExitCode IS NOT NULL AND j.lastExitCode <> 0';
        $qb = $this->em->createQueryBuilder()->select('j')->from(CronJob::class, 'j')->join('j.environment', 'e')->join('e.project', 'p')->join('p.subscription', 's')->join('s.customer', 'c');
        if ($request->query->getBoolean('failing')) {
            $qb->andWhere($failing);
        }
        $place = static function (CronJob $j): array {
            $e = $j->getEnvironment();
            $sub = $e->getSubscription();

            return ['environmentName' => $e->getName(), 'projectId' => $e->projectId(), 'projectName' => $e->getProject()->getName(), 'subscriptionId' => $sub->getId(), 'subscriptionName' => $sub->getName(), 'customerName' => $sub->getCustomer()->getName()];
        };

        $page = Page::from($request)->query(
            $qb,
            'j',
            ['j.name', 'j.command', 'e.name', 'p.name', 's.name', 'c.name'],
            ['name' => 'j.name', 'createdAt' => 'j.createdAt', 'lastRunAt' => 'j.lastRunAt'],
            'name',
            static function (CronJob $j) use ($place): array {
                $wire = $j->toArray();

                return $wire + $place($j) + ['lastStatus' => match (true) { $wire['lastExitCode'] === null => null, $wire['lastExitCode'] === 0 => 'success', $wire['lastExitCode'] === 124 => 'timeout', default => 'failed' }];
            },
        );
        /** @var list<CronRun> $runs */
        $runs = $this->em->createQuery('SELECT r FROM '.CronRun::class.' r WHERE r.exitCode <> 0 ORDER BY r.startedAt DESC')->setMaxResults(10)->getResult();

        return $this->json([
            'totals' => ['jobs' => $count(), 'enabled' => $count('j.enabled = true'), 'failing' => $count($failing), 'neverRun' => $count('j.lastRunAt IS NULL')],
            'recentFailures' => array_map(static function (CronRun $r) use ($place): array {
                $j = $r->getJob();
                $run = $r->toArray();

                return ['jobId' => $j->getId(), 'jobName' => $j->getName(), 'environmentId' => $j->getEnvironment()->getId()] + $place($j)
                    + ['startedAt' => $run['startedAt'], 'status' => $run['status'], 'exitCode' => $run['exitCode'], 'outputTail' => mb_substr((string) $run['outputTail'], -400)];
            }, $runs),
        ] + $page);
    }
}
