<?php

declare(strict_types=1);

namespace App\Tests\Nexusd;

use PHPUnit\Framework\TestCase;

/**
 * The phpMyAdmin router nexusd writes into a database cell, run in the real PHP built-in server (nexusd itself never starts a
 * process). Host E2E 2026-12-03: through the edge phpMyAdmin stayed a blank page that loaded for minutes; the edge forwards
 * `/dbadmin/<token>/…` unchanged and the router looked for the prefixed path below the document root, so every stylesheet and
 * script ran index.php. Source: components/nexusd/testdata/dbadmin-router.php (kept current by a Go test).
 */
final class DbAdminRouterTest extends TestCase
{
    private string $tmp;
    /** @var resource|null */
    private $server;
    private string $base;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir().'/dbadmin-router-'.bin2hex(random_bytes(4));
        $root = $this->tmp.'/pma';
        foreach ([$root.'/js/vendor', $root.'/themes', $this->tmp.'/session', $this->tmp.'/lib'] as $dir) {
            mkdir($dir, 0o755, true);
        }
        file_put_contents($root.'/index.php', "<?php echo 'INDEX ', \$_SERVER['SCRIPT_NAME'], ' ', \$_GET['route'] ?? '';");
        file_put_contents($root.'/themes/a.css', 'body{}');
        file_put_contents($this->tmp.'/lib/jquery.js', 'jq()');
        symlink($this->tmp.'/lib/jquery.js', $root.'/js/vendor/jquery.js'); // like Debian's links to /usr/share/javascript
        file_put_contents($this->tmp.'/secret.txt', 'secret');
        file_put_contents($this->tmp.'/session/token.sha256', hash('sha256', str_repeat('k', 43))."\n");
        $router = (string) file_get_contents(\dirname(__DIR__, 3).'/nexusd/testdata/dbadmin-router.php');
        file_put_contents($this->tmp.'/session/router.php', str_replace('"__PMA_ROOT__"', var_export($root, true), $router));

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $addr = stream_socket_get_name($socket, false);
        fclose($socket);
        $this->base = 'http://'.$addr;
        $this->server = proc_open([PHP_BINARY, '-S', $addr, '-t', $root, $this->tmp.'/session/router.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', (int) substr($addr, strrpos($addr, ':') + 1)) === false; ++$i) {
            usleep(50_000);
        }
    }

    protected function tearDown(): void
    {
        if (\is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        exec('rm -rf '.escapeshellarg($this->tmp));
    }

    /** @return array{int, string, string} status, content type, body */
    private function get(string $path): array
    {
        $body = @file_get_contents($this->base.$path, false, stream_context_create(['http' => ['ignore_errors' => true, 'follow_location' => 0]]));
        $headers = $http_response_header ?? [];
        preg_match('#^HTTP/\S+ (\d+)#', $headers[0] ?? '', $m);
        $type = '';
        foreach ($headers as $h) {
            if (stripos($h, 'Content-Type:') === 0) {
                $type = strtolower(trim(explode(';', substr($h, 13))[0])); // PHP adds the charset to text/*
            }
        }

        return [(int) ($m[1] ?? 0), $type, (string) $body];
    }

    public function testFilesAndScriptsAreServedBelowTheSessionPrefix(): void
    {
        $p = '/dbadmin/'.str_repeat('k', 43);
        self::assertSame([200, 'INDEX '.$p.'/index.php '], [$this->get($p.'/')[0], $this->get($p.'/')[2]]);
        self::assertSame('INDEX '.$p.'/index.php /sql', $this->get($p.'/index.php?route=/sql')[2]);
        self::assertSame([200, 'text/css', 'body{}'], $this->get($p.'/themes/a.css'));
        self::assertSame([200, 'text/javascript', 'jq()'], $this->get($p.'/js/vendor/jquery.js'), 'a Debian library link');
        self::assertSame(302, $this->get($p)[0], 'without the slash: redirect so relative links resolve');
    }

    public function testNothingOutsideTheDocumentRootAndNoForeignToken(): void
    {
        $p = '/dbadmin/'.str_repeat('k', 43);
        self::assertSame(404, $this->get($p.'/../secret.txt')[0]);
        self::assertSame(404, $this->get($p.'/themes/../../secret.txt')[0]);
        self::assertSame(404, $this->get($p.'/missing.js')[0]);
        self::assertSame(403, $this->get('/dbadmin/'.str_repeat('x', 43).'/')[0]);
    }
}
