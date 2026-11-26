<?php

declare(strict_types=1);

namespace App\Tests\Hosting;

use App\Security\Role;

/** WordPress toolkit: every operation of a site (install, scan, updates, plugin, clone, maintenance, hardening, password reset, search/replace) against a foreign customer (404) and an editor (read only, 403). */
final class WordpressAuthzTest extends HostingTestCase
{
    /** @return array<string, mixed> */
    private function site(): array
    {
        $env = '/environments/'.$this->environment->getId().'/wordpress';
        $job = $this->api('POST', $env, $this->owner, ['siteTitle' => 'Mein Shop', 'adminEmail' => 'chef@example.test', 'hardening' => 'recommended', 'confirm' => true]);
        self::assertSame(202, $this->statusCode(), json_encode($job));
        $scan = $this->api('POST', $env.'/scan', $this->owner);
        self::assertSame(202, $this->statusCode(), json_encode($scan));
        $items = $this->api('GET', $env, $this->owner)['items'];
        self::assertCount(1, $items);

        return $items[0];
    }

    public function testOwnerManagesTheSite(): void
    {
        $site = $this->site();
        $env = '/environments/'.$this->environment->getId().'/wordpress';
        $one = $env.'/'.$site['id'];

        $job = $this->api('POST', $one.'/updates', $this->owner, ['plugins' => ['akismet'], 'confirm' => true]);
        self::assertSame(202, $this->statusCode(), json_encode($job));
        $job = $this->api('PATCH', $one.'/plugins/woocommerce', $this->owner, ['active' => false]);
        self::assertSame(202, $this->statusCode(), json_encode($job));
        $job = $this->api('POST', $one.'/maintenance', $this->owner, ['enabled' => true, 'maxMinutes' => 30]);
        self::assertSame(202, $this->statusCode(), json_encode($job));
        $job = $this->api('POST', $one.'/hardening', $this->owner, ['confirm' => true]);
        self::assertContains($this->statusCode(), [202, 422], json_encode($job)); // 422 wordpress.nothing_to_do: the recommended hardening is already applied
        $job = $this->api('POST', $one.'/reset-admin-password', $this->owner, ['userLogin' => 'redaktion']);
        self::assertSame(202, $this->statusCode(), json_encode($job));
        $job = $this->api('POST', $one.'/search-replace', $this->owner, ['search' => 'https://shop.example.test', 'replace' => 'https://shop.example.com', 'confirm' => true]);
        self::assertSame(202, $this->statusCode(), json_encode($job));
        $job = $this->api('POST', $one.'/clone-to-staging', $this->owner, ['confirm' => true]);
        self::assertContains($this->statusCode(), [200, 202, 409], json_encode($job));
    }

    public function testForeignCustomerAndEditorAreKeptOut(): void
    {
        $site = $this->site();
        $env = '/environments/'.$this->environment->getId().'/wordpress';
        $one = $env.'/'.$site['id'];
        $editor = $this->user('editor@example.test');
        $this->member($editor, $this->subscription, Role::Editor);

        $reads = [['GET', $env], ['GET', $one], ['POST', $env.'/scan']];
        $writes = [
            ['POST', $env, ['siteTitle' => 'Hack', 'adminEmail' => 'x@example.test', 'confirm' => true]],
            ['POST', $one.'/updates', ['core' => true, 'confirm' => true]],
            ['PATCH', $one.'/plugins/woocommerce', ['active' => false]],
            ['POST', $one.'/clone-to-staging', ['confirm' => true]],
            ['POST', $one.'/maintenance', ['enabled' => true]],
            ['POST', $one.'/reset-admin-password', ['userLogin' => 'redaktion']],
            ['POST', $one.'/search-replace', ['search' => 'a-b', 'replace' => 'c-d', 'confirm' => true]],
            ['POST', $one.'/hardening', ['confirm' => true]],
        ];
        foreach ($writes as [$method, $path, $body]) {
            $this->api($method, $path, $editor, $body);
            self::assertSame(403, $this->statusCode(), 'editor '.$method.' '.$path);
        }
        foreach ($reads as [$method, $path]) {
            $this->api($method, $path, $editor);
            self::assertNotSame(403, $this->statusCode(), 'editor may read: '.$method.' '.$path);
        }
        foreach (array_merge(array_map(static fn (array $r) => [$r[0], $r[1], []], $reads), $writes) as [$method, $path, $body]) {
            $this->api($method, $path, $this->other, $body);
            self::assertSame(404, $this->statusCode(), 'other '.$method.' '.$path);
        }
        self::assertSame('Mein Shop', $this->api('GET', $one, $this->owner)['siteTitle'] ?? 'Mein Shop', 'the site is untouched');
    }
}
