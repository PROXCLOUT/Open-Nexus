<?php

declare(strict_types=1);

namespace App\Job\Action;

use App\Entity\Job;
use App\Entity\Notification;
use App\Nexusd\NexusdClientInterface;
use App\Notification\Notifier;
use App\System\Settings;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem(index: 'system.update')]
final class ApplySystemUpdate extends AbstractAction
{
    public function __construct(
        EntityManagerInterface $em,
        private readonly NexusdClientInterface $nexusd,
        private readonly Notifier $notifier,
        private readonly Settings $settings,
    ) {
        parent::__construct($em);
    }

    public function run(Job $job): void
    {
        $version = $job->getPayload()['version'];
        $result = self::idempotent(fn () => $this->nexusd->call('system.update.apply', ['version' => $version], self::requestId($job, 'system.update.apply')));

        $this->settings->setJson('update.available', null);
        foreach ($this->em->getRepository(Notification::class)->findBy(['key' => ['update.available', 'update.security_available']]) as $pending) {
            if (version_compare((string) $pending->getParams()['version'], $version, '<=')) {
                $pending->resolve();
            }
        }
        $this->em->flush();
        $this->notifier->notify(
            'update.applied',
            ['version' => $version, 'previous' => $result['previous'] ?? null, 'rebootRequired' => $result['rebootRequired'] ?? false],
            'info',
            'operator',
            null,
            '/operator/updates',
            'update.applied:'.$job->getId(),
        );
    }

    public function failed(Job $job): void
    {
        $this->notifier->notify(
            'update.failed',
            ['version' => $job->getPayload()['version'], 'code' => $job->getErrorCode()],
            'critical',
            'operator',
            null,
            '/operator/updates',
            'update.failed:'.$job->getId(),
        );
    }
}
