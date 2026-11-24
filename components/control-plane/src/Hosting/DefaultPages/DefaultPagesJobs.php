<?php

declare(strict_types=1);

namespace App\Hosting\DefaultPages;

use App\Entity\Job;
use App\Entity\Node;
use App\Hosting\Platform;
use App\Job\JobAction;
use Doctrine\ORM\EntityManagerInterface;

/** `default_pages.apply`: sends the finished default pages to every online node (`edge.pages.set` replaces the whole set, so it is idempotent). */
final readonly class DefaultPagesJobs implements JobAction
{
    public function __construct(private DefaultPagesService $pages, private Platform $platform, private EntityManagerInterface $em)
    {
    }

    public static function types(): array
    {
        return ['default_pages.apply'];
    }

    public function run(Job $job): ?array
    {
        $args = $this->pages->edgeArgs();
        $nodes = 0;
        foreach ($this->em->getRepository(Node::class)->findAll() as $node) {
            if (!$node->isOnline()) {
                continue; // a node that is offline gets the pages with the next change
            }
            $this->platform->call($node, 'edge.pages.set', $args, $job->step('pages.'.$node->getId()));
            ++$nodes;
        }
        $this->pages->markApplied();

        return ['nodes' => $nodes];
    }

    public function failed(Job $job): void
    {
    }
}
