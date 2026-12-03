<?php

declare(strict_types=1);

namespace App\Tests\Nexusd;

use App\Entity\Node;
use App\Nexusd\Actor;
use App\Nexusd\HttpNexusdClients;
use App\Nexusd\Signer;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A production panel reaches nexusd over a unix socket (unix:///run/nexusd/nexusd.sock). Real VPS 2026-12-03: Symfony 8
 * refused the socket option the client used, every call failed as nexusd.unavailable before anything was sent, and the
 * node stayed offline. Here the client talks to a real unix socket.
 */
final class HttpNexusdClientsSocketTest extends KernelTestCase
{
    private string $dir;
    /** @var resource|null */
    private $server;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/nx-sock-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        array_map('unlink', glob($this->dir.'/*') ?: []);
        rmdir($this->dir);
        parent::tearDown();
    }

    public function testTheClientReachesNexusdOverAUnixSocket(): void
    {
        $sock = $this->dir.'/nexusd.sock';
        $log = $this->dir.'/requests.log';
        $this->server = $this->serve($sock, $log);
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        openssl_pkey_export($key, $pem);
        file_put_contents($this->dir.'/client.key', $pem);

        self::bootKernel();
        $clients = new HttpNexusdClients(new Signer($this->dir.'/client.key', $this->dir), self::getContainer()->get(Actor::class));
        $info = $clients->for(new Node('local', ['web'], 'unix://'.$sock, true))->call('node.info');

        self::assertSame('n-1', $info['nodeId'] ?? null);
        self::assertStringContainsString('POST /v1/ops', (string) file_get_contents($log));
    }

    /** @return resource a tiny HTTP server on the unix socket (one JSON answer per request) */
    private function serve(string $sock, string $log)
    {
        $code = <<<'PHP'
            [$sock, $log] = array_slice($argv, 1);
            $srv = stream_socket_server('unix://'.$sock, $errno, $errstr);
            while ($c = @stream_socket_accept($srv, 30)) {
                $head = '';
                while (!str_contains($head, "\r\n\r\n") && ($chunk = fread($c, 1)) !== false && $chunk !== '') { $head .= $chunk; }
                preg_match('/content-length:\s*(\d+)/i', $head, $m);
                $len = (int) ($m[1] ?? 0);
                $body = $len > 0 ? stream_get_contents($c, $len) : '';
                file_put_contents($log, strtok($head, "\r\n")."\n", FILE_APPEND);
                $out = '{"ok":true,"result":{"nodeId":"n-1"}}';
                fwrite($c, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: ".strlen($out)."\r\nConnection: close\r\n\r\n".$out);
                fclose($c);
            }
            PHP;
        $proc = proc_open([PHP_BINARY, '-r', $code, $sock, $log], [], $pipes);
        for ($i = 0; $i < 50 && !file_exists($sock); ++$i) {
            usleep(100_000);
        }
        self::assertFileExists($sock, 'test server did not start');

        return $proc;
    }
}
