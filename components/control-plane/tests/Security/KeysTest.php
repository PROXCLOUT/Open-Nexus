<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Security\Keys;
use App\Security\Secrets;
use App\Tests\ApiTestCase;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/** HP-07: one key per purpose, key id and AAD in the ciphertext, the legacy APP_SECRET key stays readable, rewrap without loss. */
final class KeysTest extends ApiTestCase
{
    private const SECRET = 'test-secret-with-enough-length-for-the-guard-0123456789';

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/keys-'.bin2hex(random_bytes(4));
        mkdir($this->dir, 0o700);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir.'/*') ?: []);
        @rmdir($this->dir);
        parent::tearDown();
    }

    /** The format before HP-07, byte for byte */
    private static function legacy(string $plain): string
    {
        $key = hash_hkdf('sha256', self::SECRET, 32, 'opennexus.secrets');
        $iv = random_bytes(12);
        $c = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);

        return base64_encode($iv.$tag.$c);
    }

    private function ring(string ...$lines): Keys
    {
        foreach (Keys::PURPOSES as $p) {
            file_put_contents($this->dir.'/'.$p.'.keys', implode("\n", $lines)."\n");
            chmod($this->dir.'/'.$p.'.keys', 0o600);
        }

        return new Keys(self::SECRET, $this->dir);
    }

    public function testWithoutKeyringEverythingStaysAsBefore(): void
    {
        $keys = new Keys(self::SECRET);
        self::assertSame(Keys::LEGACY_KID, $keys->activeKid(Keys::SECRETS));
        self::assertSame(hash_hkdf('sha256', self::SECRET, 32, 'opennexus.reauth'), $keys->key(Keys::REAUTH));
        self::assertNotSame($keys->key(Keys::REAUTH), $keys->key(Keys::SIGNED_LINKS));
        $secrets = new Secrets($keys);
        self::assertSame('old', $secrets->decrypt(self::legacy('old')));
        self::assertStringStartsWith('v2.d0.', $secrets->encrypt('new'));
    }

    public function testKeyIdAadAndRotation(): void
    {
        $first = Keys::line('ka');
        $secrets = new Secrets($this->ring($first));
        $c = $secrets->encrypt('pw', 'dns_providers.token');
        self::assertStringStartsWith('v2.ka.', $c);
        self::assertSame('pw', $secrets->decrypt($c, 'dns_providers.token'));
        self::assertNull($secrets->tryDecrypt($c), 'another context does not decrypt');
        self::assertNull($secrets->tryDecrypt(str_replace('v2.ka.', 'v2.d0.', $c), 'dns_providers.token'), 'the key id is bound');
        self::assertSame('old', $secrets->decrypt(self::legacy('old')), 'legacy stays readable with a keyring');
        self::assertTrue($secrets->needsRewrap(self::legacy('old')));
        self::assertFalse($secrets->needsRewrap($c, 'dns_providers.token'));

        $rotated = new Secrets($this->ring(Keys::line('kb'), $first));
        self::assertSame('pw', $rotated->decrypt($c, 'dns_providers.token'), 'older keys stay readable');
        self::assertTrue($rotated->needsRewrap($c, 'dns_providers.token'));
        self::assertStringStartsWith('v2.kb.', $rotated->encrypt('x'));
        self::assertNull((new Secrets($this->ring(Keys::line('kc'))))->tryDecrypt($c, 'dns_providers.token'), 'a removed key reads nothing');
    }

    public function testKeyFilesAreChecked(): void
    {
        $keys = $this->ring(Keys::line('ka'));
        chmod($this->dir.'/secrets.keys', 0o644);
        try {
            $keys->key(Keys::SECRETS);
            self::fail('a world-readable key file must be refused');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('readable by others', $e->getMessage());
        }
        foreach (['', "ka short\n", 'd0 '.base64_encode(random_bytes(32)), Keys::line('ka')."\n".Keys::line('ka')] as $bad) {
            try {
                Keys::parse($bad);
                self::fail('accepted: '.$bad);
            } catch (\RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
        unlink($this->dir.'/csrf.keys');
        $this->expectException(\RuntimeException::class);
        (new Keys(self::SECRET, $this->dir))->key(Keys::CSRF);
    }

    public function testRewrapMovesLegacySecretsAndLeavesTheRestAlone(): void
    {
        $secrets = static::getContainer()->get(Secrets::class);
        $db = static::getContainer()->get(Connection::class);
        $legacy = (string) json_encode(['token' => $secrets->encrypt('a'), 'nested' => ['k' => self::legacyWithContainerKey('b')], 'plain' => str_repeat('A', 60)]);
        $db->insert('system_settings', ['name' => 'test.rewrap', 'value' => $legacy]);
        $db->insert('system_settings', ['name' => 'test.rewrap2', 'value' => self::legacyWithContainerKey('c')]);
        $db->insert('system_settings', ['name' => 'test.untouched', 'value' => str_repeat('QUJD', 20)]);

        $tester = new CommandTester((new Application($this->client->getKernel()))->find('nexus:secrets:rewrap'));
        $tester->execute(['--dry-run' => true]);
        self::assertSame($legacy, $db->fetchOne("SELECT value FROM system_settings WHERE name = 'test.rewrap'"));
        $tester->execute([]);
        self::assertSame(0, $tester->getStatusCode());

        $data = json_decode((string) $db->fetchOne("SELECT value FROM system_settings WHERE name = 'test.rewrap'"), true);
        self::assertSame('a', $secrets->decrypt($data['token']));
        self::assertStringStartsWith('v2.', $data['nested']['k']);
        self::assertSame('b', $secrets->decrypt($data['nested']['k']));
        self::assertSame(str_repeat('A', 60), $data['plain']);
        $two = (string) $db->fetchOne("SELECT value FROM system_settings WHERE name = 'test.rewrap2'");
        self::assertStringStartsWith('v2.', $two);
        self::assertSame('c', $secrets->decrypt($two));
        self::assertSame(str_repeat('QUJD', 20), $db->fetchOne("SELECT value FROM system_settings WHERE name = 'test.untouched'"));

        $tester->execute([]);
        self::assertStringContainsString('0 value(s) re-encrypted', $tester->getDisplay(), 'idempotent');
    }

    private static function legacyWithContainerKey(string $plain): string
    {
        $key = hash_hkdf('sha256', (string) static::getContainer()->getParameter('kernel.secret'), 32, 'opennexus.secrets');
        $iv = random_bytes(12);
        $c = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);

        return base64_encode($iv.$tag.$c);
    }
}
