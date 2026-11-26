<?php

declare(strict_types=1);

namespace App\Overview;

use App\Api\ApiController;
use App\Api\Op;
use App\Entity\Backup;
use App\Entity\Customer;
use App\Entity\Domain;
use App\Entity\HelpRequest;
use App\Entity\Job;
use App\Entity\Node;
use App\Entity\Project;
use App\Entity\Service;
use App\Entity\Subscription;
use App\Entity\User;
use App\Entity\Wire;
use App\Node\Nodes;
use App\Notification\NotificationFeed;
use App\Security\Visibility;
use App\Update\UpdateChecker;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** The start page in one call: platform view for operators, "how are my subscriptions" for everybody else. */
final class OverviewController extends ApiController
{
    /** DQL: ids of the environments of the subscription `s` of the outer query */
    private const ENVIRONMENTS = 'SELECT env.id FROM App\\Entity\\Environment env JOIN env.project envp WHERE envp.subscription = s';

    private const MEMBER_SUBSCRIPTIONS = 50;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly NotificationFeed $feed,
        private readonly UpdateChecker $updates,
        private readonly Nodes $nodes,
    ) {
    }

    #[Op('GET', '/overview', 'getOverview')]
    public function overview(#[CurrentUser] User $user): JsonResponse
    {
        $operator = $user->isOperator();
        $count = static fn (QueryBuilder $qb, string $alias): int => (int) $qb->select("COUNT({$alias}.id)")->getQuery()->getSingleScalarResult();
        $subscriptions = fn () => Visibility::subscriptions($this->em->createQueryBuilder()->from(Subscription::class, 's'), 's', $user);

        $counts = [
            'subscriptions' => $count($subscriptions(), 's'),
            'projects' => $count($subscriptions()->from(Project::class, 'pr')->andWhere('pr.subscription = s'), 'pr'),
            'services' => $count($subscriptions()->from(Service::class, 'x')->andWhere('x.environment IN ('.self::ENVIRONMENTS.')'), 'x'),
            'domains' => $count($subscriptions()->from(Domain::class, 'd')->andWhere('d.environment IN ('.self::ENVIRONMENTS.')'), 'd'),
            'pendingApprovals' => 0,
            'openHelpRequests' => $count($subscriptions()->from(HelpRequest::class, 'h')->andWhere("h.subscription = s AND h.status <> 'resolved'"), 'h'),
            'unreadNotifications' => $this->feed->unreadCount($user),
        ];
        $alerts = $this->alerts($user, $subscriptions);
        $overview = ['audience' => $operator ? 'operator' : 'member'];

        if ($operator) {
            $this->nodes->local();
            $counts += [
                'customers' => $this->em->getRepository(Customer::class)->count([]),
                'nodes' => $this->em->getRepository(Node::class)->count([]),
                'nodesOffline' => $this->em->getRepository(Node::class)->count(['status' => 'offline']),
            ];
            $overview['updates'] = $this->updates->status();
        } else {
            $overview['subscriptions'] = array_map($this->health(...), array_slice($subscriptions()->select('s')->orderBy('s.name')->getQuery()->getResult(), 0, self::MEMBER_SUBSCRIPTIONS));
        }

        return $this->json($overview + ['counts' => $counts, 'alerts' => $alerts, 'recentJobs' => $this->recentJobs($user)]);
    }

    /** @return list<array<string, mixed>> */
    private function alerts(User $user, \Closure $subscriptions): array
    {
        $alerts = [];
        foreach ($subscriptions()->select('s')->andWhere("s.status = 'error'")->getQuery()->getResult() as $s) {
            $alerts[] = ['key' => 'alert.subscription_error', 'params' => ['subscription' => $s->getName()], 'severity' => 'critical', 'link' => '/subscriptions/'.$s->getId()];
        }
        $broken = $subscriptions()->select('x')->from(Service::class, 'x')->andWhere("x.environment IN (".self::ENVIRONMENTS.") AND x.status = 'error'")->getQuery()->getResult();
        foreach ($broken as $x) {
            $alerts[] = ['key' => 'alert.service_error', 'params' => ['service' => $x->getName(), 'subscription' => $x->getSubscription()->getName()], 'severity' => 'warning', 'link' => '/services/'.$x->getId()];
        }
        if ($user->operatorCan('system.read')) {
            foreach ($this->em->getRepository(Node::class)->findBy(['status' => 'offline']) as $node) {
                $alerts[] = ['key' => 'node.offline', 'params' => ['node' => $node->getName(), 'reason' => 'unreachable'], 'severity' => 'critical', 'link' => '/system/nodes'];
            }
            if (($available = $this->updates->status()['available'] ?? null) !== null) {
                $alerts[] = ['key' => $available['security'] ? 'update.security_available' : 'update.available', 'params' => ['version' => $available['version'], 'channel' => $this->updates->channel()->value], 'severity' => $available['security'] ? 'critical' : 'info', 'link' => '/system/updates'];
            }
        }

        return $alerts;
    }

    /** @return array<string, mixed> SubscriptionHealthSummary */
    private function health(Subscription $subscription): array
    {
        $services = $this->em->createQuery('SELECT x FROM '.Service::class.' x JOIN x.environment e JOIN e.project p WHERE p.subscription = :s')->setParameter('s', $subscription)->getResult();
        $unhealthy = array_filter($services, static fn (Service $s) => $s->getStatus() === 'error' || ($s->healthArray()['status'] ?? '') === 'unhealthy');
        $backups = $this->em->createQuery('SELECT b FROM '.Backup::class." b JOIN b.environment e JOIN e.project p WHERE p.subscription = :s AND b.status = 'ready' ORDER BY b.createdAt DESC")->setParameter('s', $subscription)->getResult();
        $tested = array_filter(array_map(static fn (Backup $b) => $b->isRestoreProven() ? $b->getRestoreTestedAt() : null, $backups));

        return [
            'id' => $subscription->getId(),
            'name' => $subscription->getName(),
            'customerName' => $subscription->getCustomer()->getName(),
            'status' => $subscription->getStatus(),
            'health' => match (true) {
                $services === [] || $subscription->getStatus() !== 'active' => 'unknown',
                count($unhealthy) === count($services) => 'down',
                $unhealthy !== [] => 'degraded',
                default => 'healthy',
            },
            'servicesTotal' => count($services),
            'servicesUnhealthy' => count($unhealthy),
            'lastBackupAt' => Wire::iso(($backups[0] ?? null)?->getCreatedAt()),
            'lastRestoreTestAt' => Wire::iso($tested === [] ? null : max($tested)),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function recentJobs(User $user): array
    {
        $qb = $this->em->createQueryBuilder()->select('j')->from(Job::class, 'j')->orderBy('j.createdAt', 'DESC')->addOrderBy('j.id', 'DESC')->setMaxResults(10);
        $grants = $user->grants();
        if (!$grants->operator) {
            $qb->where('j.customerId IN (:vc) OR j.subscriptionId IN (:vs)')
                ->setParameter('vc', array_keys($grants->customers) ?: [''])->setParameter('vs', array_keys($grants->subscriptions) ?: ['']);
        }

        return array_map(static fn (Job $j) => $j->toArray(), $qb->getQuery()->getResult());
    }
}
