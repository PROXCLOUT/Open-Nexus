<?php

declare(strict_types=1);

namespace App\Tests\Deploy;

use App\Kernel;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;

/**
 * ADR-0022: the control plane boots in `prod` with what scripts/install-panel.sh writes into /etc/opennexus-panel/panel.env
 * (a generated APP_SECRET, a PostgreSQL DSN on the unix socket of the cell, the nexusd socket, keys outside the repository).
 * Nothing here connects to PostgreSQL: the DSN is only parsed. The kernel gets a temporary cache directory.
 */
final class ProdKernelTest extends TestCase
{
    private const ENV = [
        'DATABASE_URL' => 'postgresql://nexus-cp@localhost/nexus?host=/var/run/postgresql&serverVersion=17&charset=utf8',
        'MESSENGER_TRANSPORT_DSN' => 'doctrine://default?auto_setup=0',
        'NEXUSD_URL' => 'unix:///run/nexusd/nexusd.sock',
        'NEXUSD_KEY' => '/etc/opennexus-cp/nexusd-client.key',
        'NEXUS_AUDIT_KEY' => '/etc/opennexus-cp/audit.key',
        'NEXUS_UPDATE_FEED' => 'https://updates.example.test/feed',
        'NEXUS_UPDATE_PUBKEY' => '/etc/opennexus-cp/update.pub',
        'NEXUS_BASE_DOMAIN' => 'example.test',
        'DEFAULT_URI' => 'https://panel.example.test',
        'NEXUS_ORIGIN' => 'https://panel.example.test',
        'NEXUS_RP_ID' => 'panel.example.test',
        'NEXUS_TRUSTED_PROXIES' => '127.0.0.1,10.77.0.2',
        'RELAY_URL' => 'http://127.0.0.1:7720',
        'MAILER_DSN' => 'null://null',
    ];

    /** @var array<string, string|null> */
    private array $saved = [];
    private string $cache = '';

    protected function setUp(): void
    {
        $this->cache = sys_get_temp_dir().'/nexus-prod-kernel-'.bin2hex(random_bytes(4));
        $env = self::ENV + ['APP_SECRET' => base64_encode(random_bytes(48))];
        foreach ($env as $k => $v) {
            $this->saved[$k] = $_SERVER[$k] ?? $_ENV[$k] ?? (getenv($k) === false ? null : getenv($k));
            $_SERVER[$k] = $_ENV[$k] = $v;
            putenv($k.'='.$v);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $k => $v) {
            if ($v === null) {
                unset($_SERVER[$k], $_ENV[$k]);
                putenv($k);
            } else {
                $_SERVER[$k] = $_ENV[$k] = $v;
                putenv($k.'='.$v);
            }
        }
        Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);
        (new Filesystem())->remove($this->cache);
    }

    private function kernel(): Kernel
    {
        $cache = $this->cache;

        return new class('prod', false, $cache) extends Kernel {
            public function __construct(string $env, bool $debug, private readonly string $cacheRoot)
            {
                parent::__construct($env, $debug);
            }

            public function getCacheDir(): string
            {
                return $this->cacheRoot.'/cache';
            }

            public function getLogDir(): string
            {
                return $this->cacheRoot.'/log';
            }
        };
    }

    public function testBootsInProdWithTheInstalledConfiguration(): void
    {
        $kernel = $this->kernel();
        $kernel->boot();
        $c = $kernel->getContainer();

        self::assertSame('prod', $c->getParameter('kernel.environment'));
        self::assertFalse($c->getParameter('kernel.debug'));

        // the DSN of install-panel.sh: PostgreSQL over the unix socket of the cell, no password, no TCP
        $params = $c->get('doctrine')->getConnection()->getParams();
        self::assertSame('pdo_pgsql', $params['driver']);
        self::assertSame('/var/run/postgresql', $params['host']);
        self::assertSame('nexus-cp', $params['user']);
        self::assertSame('nexus', $params['dbname']);
        self::assertSame('17', (string) $params['serverVersion']);
        self::assertEmpty($params['password'] ?? null, 'peer authentication over the socket: no password in the DSN');
        $kernel->shutdown();
    }

    public function testNoDevelopmentOnlyRoutesInProd(): void
    {
        $kernel = $this->kernel();
        $kernel->boot();
        $routes = $kernel->getContainer()->get('router')->getRouteCollection();
        foreach (['dbadmin_dev_relay', 'webmail_dev_relay', 'default_pages_dev_relay'] as $name) {
            self::assertNull($routes->get($name), "{$name} is a development stand-in for the edge and must not exist in prod");
        }
        foreach ($routes as $name => $route) {
            self::assertStringNotContainsString('_error', (string) $name, 'the error preview of the profiler belongs to dev');
        }
        self::assertNotNull($routes->get('getHealth'));
        $kernel->shutdown();
    }

    public function testServesTheApiInProdAndHidesErrorsDetails(): void
    {
        $kernel = $this->kernel();
        $response = $kernel->handle(Request::create('/api/v1/health'));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"ok":true}', $response->getContent());

        // an unknown path is a plain 404 without a stack trace or the debug page
        $notFound = $kernel->handle(Request::create('/api/v1/does-not-exist'));
        self::assertSame(404, $notFound->getStatusCode());
        self::assertStringNotContainsString('Stack Trace', (string) $notFound->getContent());
        $kernel->shutdown();
    }

    /** Behind Caddy and the edge the client address comes from X-Forwarded-For, but only from the configured peers */
    public function testClientAddressFromTrustedProxiesOnly(): void
    {
        $kernel = $this->kernel();
        $kernel->boot();

        $fromEdge = Request::create('/api/v1/health', 'GET', [], [], [], ['REMOTE_ADDR' => '10.77.0.2', 'HTTP_X_FORWARDED_FOR' => '203.0.113.9']);
        self::assertSame('203.0.113.9', $fromEdge->getClientIp());

        $spoofed = Request::create('/api/v1/health', 'GET', [], [], [], ['REMOTE_ADDR' => '10.77.0.50', 'HTTP_X_FORWARDED_FOR' => '203.0.113.9']);
        self::assertSame('10.77.0.50', $spoofed->getClientIp(), 'a project cell must not be able to choose its address');
        $kernel->shutdown();
    }

    public function testWarmupBuildsTheContainerAndTheOperationFlags(): void
    {
        $kernel = $this->kernel();
        $kernel->boot();
        self::assertFileExists($this->cache.'/cache/nexus-op-flags.php', 'cache:warmup must write the security flags of the contract (OperationFlags)');
        $kernel->shutdown();
    }

    /** The schema must be creatable by the migrations on PostgreSQL: no SQLite-only statements */
    public function testMigrationsHaveNoSqliteOnlyStatements(): void
    {
        $dir = dirname(__DIR__, 2).'/migrations';
        foreach (glob($dir.'/Version*.php') ?: [] as $file) {
            $code = (string) file_get_contents($file);
            self::assertDoesNotMatchRegularExpression('/\bAUTOINCREMENT\b|\bPRAGMA\b|sqlite_master/', $code, basename($file).' would not run on PostgreSQL');
        }
    }
}
