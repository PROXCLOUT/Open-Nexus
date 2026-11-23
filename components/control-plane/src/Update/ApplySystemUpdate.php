<?php

declare(strict_types=1);

namespace App\Update;

use App\Entity\Event;
use App\Entity\Job;
use App\Event\Events;
use App\Job\JobAction;
use App\Nexusd\NexusdClients;
use App\Nexusd\NexusdException;
use App\Node\Nodes;
use App\System\Settings;
use Doctrine\ORM\EntityManagerInterface;

/** `system.update`: applies a version on the local node (`system.update.apply`). */
final readonly class ApplySystemUpdate implements JobAction
{
    public function __construct(
        private EntityManagerInterface $em,
        private NexusdClients $clients,
        private Nodes $nodes,
        private Events $events,
        private Settings $settings,
    ) {
    }

    public static function types(): array
    {
        return ['system.update'];
    }

    public function run(Job $job): ?array
    {
        $version = $job->getPayload()['version'];
        try {
            $result = $this->clients->for($this->nodes->local())->call('system.update.apply', ['version' => $version], $job->step('system.update.apply'));
        } catch (NexusdException $e) {
            if (!in_array($e->httpStatus, [404, 409], true)) {
                throw $e;
            }
            $result = [];
        }

        $this->settings->setJson('update.available', null);
        foreach ($this->em->getRepository(Event::class)->findBy(['key' => ['update.available', 'update.security_available']]) as $pending) {
            if (version_compare((string) $pending->getParams()['version'], $version, '<=')) {
                $pending->resolve();
            }
        }
        $this->em->flush();
        $this->events->publish(
            'update.applied',
            ['version' => $version, 'previous' => $result['previous'] ?? null, 'rebootRequired' => $result['rebootRequired'] ?? false],
            [],
            'update.applied:'.$job->getId(),
        );

        return null;
    }

    public function failed(Job $job): void
    {
        $this->events->publish('update.failed', ['version' => $job->getPayload()['version'], 'code' => $job->getErrorCode()], [], 'update.failed:'.$job->getId());
    }
}
