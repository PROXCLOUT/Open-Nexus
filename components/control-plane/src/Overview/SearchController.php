<?php

declare(strict_types=1);

namespace App\Overview;

use App\Api\ApiController;
use App\Api\Op;
use App\Api\Page;
use App\Api\ProblemException;
use App\Entity\Customer;
use App\Entity\Domain;
use App\Entity\Service;
use App\Entity\Subscription;
use App\Entity\User;
use App\Security\Visibility;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** Command palette (Ctrl+K): customers (operators only), subscriptions, services and domains the user may see. */
final class SearchController extends ApiController
{
    private const TYPES = ['customer', 'subscription', 'service', 'domain'];
    private const PER_TYPE = 50;

    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    #[Op('GET', '/search', 'search')]
    public function search(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $q = trim((string) $request->query->get('q', ''));
        mb_strlen($q) >= 2 && mb_strlen($q) <= 100 || throw ProblemException::invalid('q', 'length 2-100');
        $types = array_filter(explode(',', (string) $request->query->get('types', '')));
        array_diff($types, self::TYPES) === [] || throw ProblemException::invalid('types', 'one of: '.implode(', ', self::TYPES));
        $types = $types ?: self::TYPES;
        $like = '%'.addcslashes(mb_strtolower($q), '%_\\').'%';

        $hits = [];
        if ($user->isOperator() && in_array('customer', $types, true)) {
            foreach ($this->find(Customer::class, 'c', 'c.name', $like) as $c) {
                $hits[] = ['type' => 'customer', 'id' => $c->getId(), 'title' => $c->getName(), 'subtitle' => $c->getContactEmail(), 'link' => '/customers/'.$c->getId()];
            }
        }
        if (in_array('subscription', $types, true)) {
            foreach ($this->visible(Subscription::class, 's', 's', 'LOWER(s.name) LIKE :q OR LOWER(s.slug) LIKE :q', $like, $user) as $s) {
                $hits[] = ['type' => 'subscription', 'id' => $s->getId(), 'title' => $s->getName(), 'subtitle' => $s->getCustomer()->getName(), 'link' => '/subscriptions/'.$s->getId()];
            }
        }
        if (in_array('service', $types, true)) {
            foreach ($this->visible(Service::class, 'x', 'x.subscription', 'LOWER(x.name) LIKE :q', $like, $user) as $x) {
                $hits[] = ['type' => 'service', 'id' => $x->getId(), 'title' => $x->getName(), 'subtitle' => $x->getSubscription()->getName(), 'link' => '/services/'.$x->getId()];
            }
        }
        if (in_array('domain', $types, true)) {
            foreach ($this->visible(Domain::class, 'd', 'd.subscription', 'LOWER(d.hostname) LIKE :q', $like, $user) as $d) {
                $hits[] = ['type' => 'domain', 'id' => $d->getId(), 'title' => $d->getHostname(), 'subtitle' => $d->getSubscription()->getName(), 'link' => '/domains/'.$d->getId()];
            }
        }

        // Relevance: exact title, then prefix, then contains
        $needle = mb_strtolower($q);
        $rank = static fn (array $h): int => match (true) {
            mb_strtolower($h['title']) === $needle => 0,
            str_starts_with(mb_strtolower($h['title']), $needle) => 1,
            default => 2,
        };
        usort($hits, static fn (array $a, array $b) => $rank($a) <=> $rank($b) ?: strcmp($a['title'], $b['title']));

        $page = Page::from($request);

        return $this->json($page->envelope(array_slice($hits, ($page->page - 1) * $page->perPage, $page->perPage), count($hits)));
    }

    /** @return list<object> */
    private function find(string $class, string $alias, string $field, string $like): array
    {
        return $this->em->createQueryBuilder()->select($alias)->from($class, $alias)->where("LOWER({$field}) LIKE :q")->setParameter('q', $like)->setMaxResults(self::PER_TYPE)->getQuery()->getResult();
    }

    /** @return list<object> entities of `$class` below visible subscriptions */
    private function visible(string $class, string $alias, string $subscriptionField, string $where, string $like, User $user): array
    {
        $qb = $this->em->createQueryBuilder()->select($alias)->from($class, $alias);
        if ($class === Subscription::class) {
            $qb->where("({$where})");
            Visibility::subscriptions($qb, 's', $user);
        } else {
            $qb->join($subscriptionField, 'vs')->where("({$where})");
            Visibility::subscriptions($qb, 'vs', $user);
        }

        return $qb->setParameter('q', $like)->setMaxResults(self::PER_TYPE)->getQuery()->getResult();
    }
}
