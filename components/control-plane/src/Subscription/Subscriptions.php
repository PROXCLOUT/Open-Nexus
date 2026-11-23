<?php

declare(strict_types=1);

namespace App\Subscription;

use App\Api\ProblemException;
use App\Entity\Customer;
use App\Entity\Isolation;
use App\Entity\Job;
use App\Entity\Node;
use App\Entity\ServicePlan;
use App\Entity\Subscription;
use App\Entity\User;
use App\Job\JobQueue;
use App\Node\Nodes;
use Doctrine\ORM\EntityManagerInterface;

/** Booking a service plan for a customer: validation, placement and the provisioning job. */
final readonly class Subscriptions
{
    public const SLUG_PATTERN = '/^[a-z][a-z0-9-]{0,39}[a-z0-9]$/';
    private const TRANSLITERATE = ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss', 'é' => 'e', 'è' => 'e', 'à' => 'a', 'ç' => 'c', 'ñ' => 'n'];

    public function __construct(private EntityManagerInterface $em, private Nodes $nodes, private JobQueue $jobs)
    {
    }

    /**
     * Creates the subscription (status `provisioning`) and enqueues `subscription.provision`.
     *
     * @param string|null $slug explicit cell name; null derives it from the name
     * @param Node|null   $node explicit placement; null lets the platform choose
     *
     * @throws ProblemException 409 customer.suspended|subscription.exists|node.*, 422 validation.failed
     */
    public function create(Customer $customer, ServicePlan $plan, string $name, ?string $slug, ?Node $node, ?Isolation $isolation, User|string $actor): Job
    {
        $customer->isSuspended() && throw ProblemException::conflict('customer.suspended');
        if ($slug !== null) {
            preg_match(self::SLUG_PATTERN, $slug) || throw ProblemException::invalid('slug', self::SLUG_PATTERN);
            $this->taken($slug) && throw ProblemException::conflict('subscription.exists');
        } else {
            $slug = $this->freeSlug(self::slugify($name));
        }
        if ($node !== null) {
            $this->nodes->assertPlaceable($node);
        }

        $subscription = new Subscription($customer, $plan, $node ?? $this->nodes->place(), $name, $slug, $isolation ?? $plan->getIsolation());
        $this->em->persist($subscription);
        $this->em->flush();

        return $this->jobs->enqueue('subscription.provision', $actor, $slug, ['subscriptionId' => $subscription->getId()], $subscription, ['type' => 'subscription', 'id' => $subscription->getId()]);
    }

    /** "Bäckerei Müller" → "baeckerei-mueller" (cell-name rule: 2-41 characters, starts with a letter) */
    public static function slugify(string $text, int $max = 40): string
    {
        $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtr(mb_strtolower($text), self::TRANSLITERATE)) ?? '', '-');
        $slug = rtrim(substr(ltrim($slug, '0123456789-'), 0, $max), '-');

        return strlen($slug) >= 2 ? $slug : 'sub-'.bin2hex(random_bytes(3));
    }

    private function freeSlug(string $slug): string
    {
        for ($i = 1, $candidate = $slug; $this->taken($candidate); ++$i) {
            $candidate = substr($slug, 0, 40 - strlen((string) $i)).'-'.($i + 1);
        }

        return $candidate;
    }

    private function taken(string $slug): bool
    {
        return $this->em->getRepository(Subscription::class)->findOneBy(['slug' => $slug]) !== null;
    }
}
