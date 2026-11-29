<?php

declare(strict_types=1);

namespace App\Support;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Decides whether demo data and simulators may exist at all. They are the test harness and the dev stack on the FAKE nexusd,
 * never the product: against a real nexusd (any NEXUSD_URL other than the fake backend of `make -C components/nexusd run-dev`,
 * or NEXUS_REAL_NEXUSD=1) and in production, nothing fabricated is created or shown.
 */
final readonly class FakeBackendGuard
{
    /** The fake nexusd backend of the dev stack (components/nexusd `run-dev`) */
    public const FAKE_URLS = ['http://127.0.0.1:7701', 'http://localhost:7701'];

    public function __construct(
        #[Autowire('%kernel.environment%')]
        private string $environment,
        #[Autowire('%env(NEXUSD_URL)%')]
        private string $nexusdUrl,
        #[Autowire('%env(default::NEXUS_REAL_NEXUSD)%')]
        private ?string $realFlag = null,
    ) {
    }

    /** True in the test environment, and in dev while the fake nexusd is the backend. */
    public function allowsDemoData(): bool
    {
        if ($this->environment === 'test') {
            return true;
        }

        return $this->environment === 'dev' && !$this->isReal();
    }

    /** Real nexusd (or production): a host with real cells and, one day, real customers. */
    public function isReal(): bool
    {
        if ($this->environment === 'prod' || $this->realFlag === '1') {
            return true;
        }

        return !in_array(rtrim($this->nexusdUrl, '/'), self::FAKE_URLS, true);
    }

    /** Why demo data is refused (for console output) */
    public function refusal(): string
    {
        return 'Refused: a real nexusd is configured (or this is production). Demo data and simulators only run in the test environment or in the dev stack on the fake nexusd (scripts/dev.sh without NEXUS_REAL_NEXUSD=1). Create the first operator with bin/console nexus:user:create.';
    }
}
