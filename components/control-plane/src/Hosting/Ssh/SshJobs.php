<?php

declare(strict_types=1);

namespace App\Hosting\Ssh;

use App\Entity\Job;
use App\Entity\SshUser;
use App\Job\JobAction;
use App\Nexusd\Cells;
use Doctrine\ORM\EntityManagerInterface;

final readonly class SshJobs implements JobAction
{
    public function __construct(private EntityManagerInterface $em, private Cells $cells)
    {
    }

    public static function types(): array
    {
        return ['ssh.user_delete'];
    }

    public function run(Job $job): ?array
    {
        $user = $this->em->find(SshUser::class, $job->getPayload()['sshUserId']);
        if ($user === null) {
            return null;
        }
        $environment = $user->getEnvironment();
        $this->cells->call($environment, 'ssh.user.delete', ['login' => $user->getUsername().'@'.SshGateway::slug($environment)], $job->step('ssh.user.delete'));
        $this->em->remove($user);
        $this->em->flush();

        return null;
    }

    public function failed(Job $job): void
    {
    }
}
