<?php

namespace App;

use App\Security\AppSecretGuard;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    /** Refuses to boot in `prod` with the public default or a weak `APP_SECRET` (B-08) */
    public function boot(): void
    {
        $booted = $this->booted;
        parent::boot();
        $booted || AppSecretGuard::assertUsable($this->environment, (string) $this->getContainer()->getParameter('kernel.secret'));
    }

    /**
     * @return list<string> An array of allowed values for APP_ENV
     */
    private function getAllowedEnvs(): array
    {
        return ['prod', 'dev', 'test'];
    }
}
