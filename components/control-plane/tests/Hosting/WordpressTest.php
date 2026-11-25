<?php

declare(strict_types=1);

namespace App\Tests\Hosting;

use App\Entity\Event;
use App\Entity\Job;
use App\Entity\WordpressInstall;
use App\Tests\Support\FakeWordpress;
use App\Wordpress\WordpressMaintenance;

/** WordPress toolkit (Q17): detection, update with snapshot and rollback, hardening, maintenance, one-time password, search and replace. */
final class WordpressTest extends HostingTestCase
{
    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = "/environments/{$this->environment->getId()}/wordpress";
    }

    private function wp(): FakeWordpress
    {
        return $this->nexusd->hosting->wordpress;
    }

    /** @return array<string, mixed> the first site of customer A after an installation from the store template and a scan */
    private function site(string $hardening = 'recommended'): array
    {
        $plan = $this->api('POST', $this->base, $this->owner, ['siteTitle' => 'Mein Shop', 'adminEmail' => 'chef@example.test']);
        self::assertSame(200, $this->statusCode(), json_encode($plan));
        self::assertSame('plan.wordpress_install', $plan['steps'][0]['key']);
        $job = $this->api('POST', $this->base, $this->owner, ['siteTitle' => 'Mein Shop', 'adminEmail' => 'chef@example.test', 'hardening' => $hardening, 'confirm' => true]);
        self::assertSame(202, $this->statusCode(), json_encode($job));
        self::assertSame('succeeded', $job['status'], json_encode($job));
        $scan = $this->api('POST', $this->base.'/scan', $this->owner);
        self::assertSame(202, $this->statusCode(), json_encode($scan));
        self::assertSame('succeeded', $scan['status'], json_encode($scan));
        $items = $this->items($this->base, $this->owner);
        self::assertCount(1, $items);

        return $items[0];
    }

    private function sync(): void
    {
        $this->api('POST', '/system/vulnerability-feeds/sync', $this->operator, ['rematch' => true]);
    }

    /** @return list<string> */
    private function events(string $key): array
    {
        return array_map(static fn (Event $e) => $e->getKey(), $this->em->getRepository(Event::class)->findBy(['key' => $key]));
    }

    public function testInstallFromTheTemplateIsFoundAndHardenedAndShownToItsOwnerOnly(): void
    {
        $site = $this->site();
        self::assertSame('6.4.2', $site['version']);
        self::assertSame('6.7.1', $site['updateVersion']);
        self::assertTrue($site['fromStoreTemplate']);
        self::assertSame(['core' => true, 'plugins' => 3, 'themes' => 1], $site['updatesAvailable']);
        $hardening = array_column($site['hardening'], 'status', 'id');
        self::assertSame('ok', $hardening['xmlrpc_disabled'], 'the recommended hardening of a new installation is applied with the first scan');
        self::assertSame('fail', $hardening['default_admin'], 'advice only: nothing to fix automatically');
        self::assertTrue(array_column($site['hardening'], 'fixable', 'id')['debug_off']);
        self::assertSame('wordpress.summary.updates', $site['summaryKey']['key']);
        $contact = array_values(array_filter($site['plugins'], static fn (array $p) => $p['slug'] === 'contact-form-7'))[0];
        self::assertSame('Contact Form 7', $contact['name']);
        self::assertFalse($contact['updateBreaking']);
        self::assertTrue(array_values(array_filter($site['plugins'], static fn (array $p) => $p['slug'] === 'woocommerce'))[0]['updateBreaking']);
        self::assertContains('wordpress.update_available', $this->events('wordpress.update_available') === [] ? [] : ['wordpress.update_available']);

        $one = $this->api('GET', $this->base.'/'.$site['id'], $this->owner);
        self::assertSame($site['id'], $one['id']);
        $this->api('GET', $this->base.'/'.$site['id'], $this->other);
        self::assertSame(404, $this->statusCode(), 'a foreign customer must not even learn that the environment exists');
        $this->api('GET', "/environments/{$this->foreign->getId()}/wordpress/{$site['id']}", $this->other);
        self::assertSame(404, $this->statusCode(), 'a site is addressed through its own environment only');
    }

    public function testScanIsLimitedToOneInEveryFiveMinutes(): void
    {
        $this->site();
        $this->api('POST', $this->base.'/scan', $this->owner);
        self::assertSame(429, $this->statusCode());
        self::assertSame('wordpress.scan_rate_limited', $this->lastProblem()['code'] ?? $this->lastProblem()['type'] ?? null);
    }

    public function testVulnerabilitiesOfTheCoreComeFromTheMatcherAndShowOnTheSite(): void
    {
        $site = $this->site();
        $this->sync();
        $one = $this->api('GET', $this->base.'/'.$site['id'], $this->owner);
        self::assertSame(1, $one['vulnerabilityCounts']['high']);
        self::assertSame('wordpress.summary.security_updates', $one['summaryKey']['key']);
        $affected = $this->api('GET', '/vulnerabilities/CVE-2024-31210/affected', $this->owner);
        self::assertSame($site['id'], $affected['items'][0]['resourceId']);
        self::assertSame('wordpress_core', $affected['items'][0]['resourceType']);
        // the update centre lists the site as an app package with the same target id
        $updates = $this->api('GET', '/software/updates?kind=app_package', $this->owner);
        self::assertSame($site['id'], $updates['items'][0]['targetId']);
        self::assertTrue($updates['items'][0]['breaking'], '6.4 to 6.7 is a major WordPress release');
    }

    public function testUpdatePlansFirstNeedsAcknowledgementForMajorsAndTakesASnapshot(): void
    {
        $site = $this->site();
        $plan = $this->api('POST', $this->base.'/'.$site['id'].'/updates', $this->owner, ['plugins' => ['akismet'], 'themes' => ['*']]);
        self::assertSame(200, $this->statusCode(), json_encode($plan));
        self::assertSame('plan.backup_before', $plan['steps'][0]['key']);
        self::assertSame(['component' => 'akismet', 'from' => '5.3', 'to' => '5.3.5'], $plan['steps'][1]['params']);

        $this->api('POST', $this->base.'/'.$site['id'].'/updates', $this->owner, ['core' => true]);
        self::assertSame(422, $this->statusCode());
        self::assertSame('wordpress.breaking_not_acknowledged', $this->lastProblem()['code'] ?? null);

        $before = count(array_filter($this->nexusd->log, static fn (string $op) => $op === 'snapshot.create'));
        $job = $this->api('POST', $this->base.'/'.$site['id'].'/updates', $this->owner, ['core' => true, 'plugins' => ['akismet'], 'acknowledgeBreaking' => true, 'confirm' => true]);
        self::assertSame(202, $this->statusCode(), json_encode($job));
        self::assertSame('succeeded', $job['status'], json_encode($job));
        self::assertSame($before + 1, count(array_filter($this->nexusd->log, static fn (string $op) => $op === 'snapshot.create')), 'a snapshot before the update');
        self::assertSame(2, count($job['result']['updated']));
        $after = $this->api('GET', $this->base.'/'.$site['id'], $this->owner);
        self::assertSame('6.7.1', $after['version']);
        self::assertNull($after['updateVersion']);
        self::assertSame(['core' => false, 'plugins' => 2, 'themes' => 1], $after['updatesAvailable']);
        self::assertCount(1, $this->events('wordpress.updated'));

        $this->api('POST', $this->base.'/'.$site['id'].'/updates', $this->owner, ['core' => true, 'confirm' => true]);
        self::assertSame(422, $this->statusCode());
        self::assertSame('wordpress.nothing_to_do', $this->lastProblem()['code'] ?? null);
    }

    public function testAnUpdateThatBreaksTheSiteIsRolledBackFromTheSnapshot(): void
    {
        $site = $this->site();
        $this->wp()->breakAfterUpdate = true;
        $job = $this->api('POST', $this->base.'/'.$site['id'].'/updates', $this->owner, ['plugins' => ['akismet'], 'confirm' => true]);
        self::assertSame(202, $this->statusCode());
        self::assertSame('failed', $job['status'], json_encode($job));
        self::assertSame('wordpress.update_failed', $job['error']['code']);
        self::assertSame('yes', $job['error']['params']['rolledBack']);
        self::assertContains('snapshot.restore', $this->nexusd->log);
        self::assertCount(1, $this->events('wordpress.update_failed'));
    }

    public function testAPluginThatCannotBeUpdatedIsReportedNotRolledBack(): void
    {
        $site = $this->site();
        $this->wp()->failing['plugin:akismet'] = true;
        $job = $this->api('POST', $this->base.'/'.$site['id'].'/updates', $this->owner, ['plugins' => ['akismet', 'contact-form-7'], 'confirm' => true]);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        self::assertSame(['akismet'], array_column($job['result']['failed'], 'slug'));
        self::assertNotContains('snapshot.restore', $this->nexusd->log);
    }

    public function testDeactivatingAPluginAndMaintenanceMode(): void
    {
        $site = $this->site();
        $job = $this->api('PATCH', $this->base.'/'.$site['id'].'/plugins/woocommerce', $this->owner, ['active' => false]);
        self::assertSame(202, $this->statusCode(), json_encode($job));
        self::assertSame('succeeded', $job['status']);
        $one = $this->api('GET', $this->base.'/'.$site['id'], $this->owner);
        self::assertFalse(array_values(array_filter($one['plugins'], static fn (array $p) => $p['slug'] === 'woocommerce'))[0]['active']);
        $this->api('PATCH', $this->base.'/'.$site['id'].'/plugins/nope', $this->owner, ['active' => true]);
        self::assertSame(404, $this->statusCode());

        $job = $this->api('POST', $this->base.'/'.$site['id'].'/maintenance', $this->owner, ['enabled' => true, 'maxMinutes' => 30]);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        $one = $this->api('GET', $this->base.'/'.$site['id'], $this->owner);
        self::assertTrue($one['maintenance']['enabled']);
        self::assertNotNull($one['maintenance']['endsAt']);

        // forgotten maintenance ends by itself
        $install = $this->em->find(WordpressInstall::class, $site['id']);
        $install->setMaintenance(true, new \DateTimeImmutable('-1 minute'));
        $this->em->flush();
        $run = static::getContainer()->get(WordpressMaintenance::class)->run();
        self::assertSame(1, $run['maintenanceEnded']);
        self::assertFalse($this->api('GET', $this->base.'/'.$site['id'], $this->owner)['maintenance']['enabled']);
    }

    public function testHardeningListsWhatChangesAndAppliesOnlyTheFailingChecks(): void
    {
        $site = $this->site('none');
        $plan = $this->api('POST', $this->base.'/'.$site['id'].'/hardening', $this->owner, ['checks' => ['disallow_file_edit']]);
        self::assertSame(200, $this->statusCode(), json_encode($plan));
        self::assertSame('plan.wordpress_hardening_item', $plan['steps'][0]['key']);
        $this->api('POST', $this->base.'/'.$site['id'].'/hardening', $this->owner, ['checks' => ['default_admin']]);
        self::assertSame(422, $this->statusCode(), 'advice only checks cannot be applied');
        $job = $this->api('POST', $this->base.'/'.$site['id'].'/hardening', $this->owner, ['confirm' => true]);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        $status = array_column($this->api('GET', $this->base.'/'.$site['id'], $this->owner)['hardening'], 'status', 'id');
        self::assertSame('ok', $status['disallow_file_edit']);
        $this->api('POST', $this->base.'/'.$site['id'].'/hardening', $this->owner, ['confirm' => true]);
        self::assertSame(422, $this->statusCode(), 'nothing left to fix');
    }

    public function testThePasswordIsShownOnceAndNeverLogged(): void
    {
        $site = $this->site();
        $job = $this->api('POST', $this->base.'/'.$site['id'].'/reset-admin-password', $this->owner, ['userLogin' => 'redaktion']);
        self::assertSame(202, $this->statusCode(), json_encode($job));
        self::assertSame([], (array) ($job['result']['secrets'] ?? []), 'the POST response never carries the secret');
        $first = $this->api('GET', '/jobs/'.$job['id'], $this->owner);
        self::assertSame('redaktion', $first['result']['secrets']['userLogin']);
        self::assertStringStartsWith('Fake-', $first['result']['secrets']['password']);
        self::assertSame([], (array) $this->api('GET', '/jobs/'.$job['id'], $this->owner)['result']['secrets'], 'second read: empty');
        $stored = json_encode($this->em->find(Job::class, $job['id'])->getPayload()).json_encode($this->em->find(Job::class, $job['id'])->getResult());
        self::assertStringNotContainsString('Fake-', $stored);
        $this->api('POST', $this->base.'/'.$site['id'].'/reset-admin-password', $this->owner, ['userLogin' => '-x']);
        self::assertSame(422, $this->statusCode());
    }

    public function testSearchReplacePlansWithTheCountAndOnlyAcceptsAddressText(): void
    {
        $site = $this->site();
        $path = $this->base.'/'.$site['id'].'/search-replace';
        $plan = $this->api('POST', $path, $this->owner, ['search' => 'https://shop.example.test', 'replace' => 'https://shop.example.com']);
        self::assertSame(200, $this->statusCode(), json_encode($plan));
        self::assertTrue($plan['destructive']);
        self::assertSame('plan.backup_before', $plan['steps'][0]['key']);
        self::assertSame(15, $plan['steps'][1]['params']['matches']);
        foreach (['-x', 'a b', "a'; DROP TABLE x", str_repeat('a', 256)] as $bad) {
            $this->api('POST', $path, $this->owner, ['search' => $bad, 'replace' => 'x']);
            self::assertContains($this->statusCode(), [422, 400], $bad);
        }
        $job = $this->api('POST', $path, $this->owner, ['search' => 'https://shop.example.test', 'replace' => 'https://shop.example.com', 'confirm' => true]);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        self::assertSame(15, $job['result']['replacements']);
        $stored = $this->em->find(Job::class, $job['id'])->getPayload();
        self::assertSame('[redacted]', \App\Audit\Redactor::redact($stored)['values'], 'the audit trail keeps the length, never the text');
        self::assertSame(25, $stored['searchLength']);
    }

    public function testCloneToStagingPlansClonesAndReplacesTheAddress(): void
    {
        $site = $this->site();
        $path = $this->base.'/'.$site['id'].'/clone-to-staging';
        $plan = $this->api('POST', $path, $this->owner, []);
        self::assertSame(200, $this->statusCode(), json_encode($plan));
        self::assertSame(['plan.wordpress_clone', 'plan.secrets_not_copied'], array_column($plan['steps'], 'key'));

        $job = $this->api('POST', $path, $this->owner, ['confirm' => true]);
        self::assertSame(202, $this->statusCode(), json_encode($job));
        self::assertSame('succeeded', $job['status'], json_encode($job));
        $staging = $this->em->find(\App\Entity\Environment::class, $job['result']['stagingEnvironmentId']);
        self::assertSame('staging', $staging->getKind());
        self::assertTrue($staging->isActive());
        self::assertStringStartsWith('https://', $job['result']['url']);
        self::assertNotSame('https://shop.example.test', $job['result']['url']);
        self::assertSame(['discourageIndexing', 'disableMail'], $job['result']['pending'], 'needs the nexusd op wp.clone');
        self::assertSame($staging->getId(), $this->em->find(WordpressInstall::class, $site['id'])->getStagingEnvironmentId());
        $clone = $this->em->find(WordpressInstall::class, $job['result']['stagingInstallId']);
        self::assertSame($job['result']['url'], rtrim($clone->getSiteUrl(), '/'), 'the address is replaced in the copy');
        self::assertSame('https://shop.example.test', $this->em->find(WordpressInstall::class, $site['id'])->getSiteUrl(), 'production keeps its address');

        // a second clone replaces the first one and needs `overwrite`
        $again = $this->api('POST', $path, $this->owner, ['confirm' => true]);
        self::assertContains($this->statusCode(), [422, 409], json_encode($again));
        $plan = $this->api('POST', $path, $this->owner, ['overwrite' => true]);
        self::assertContains('plan.wordpress_overwrite_staging', array_column($plan['steps'], 'key'));
        self::assertTrue($plan['destructive']);
        $second = $this->api('POST', $path, $this->owner, ['overwrite' => true, 'confirm' => true]);
        self::assertSame('succeeded', $second['status'], json_encode($second));
        self::assertNotSame($staging->getId(), $second['result']['stagingEnvironmentId']);
        self::assertSame('pending_deletion', $this->em->find(\App\Entity\Environment::class, $staging->getId())->getStatus());
    }

    public function testCloneToStagingWithoutRoomInTheLimitIsRefused(): void
    {
        $site = $this->site();
        foreach (['p1', 'p2'] as $name) { // the plan allows two environments besides production
            $preview = new \App\Entity\Environment($this->em->find(\App\Entity\Project::class, $this->environment->getProject()->getId()), 'preview', $name);
            $preview->setStatus('active');
            $this->em->persist($preview);
        }
        $this->em->flush();
        $this->api('POST', $this->base.'/'.$site['id'].'/clone-to-staging', $this->owner, ['confirm' => true]);
        self::assertSame(409, $this->statusCode());
    }

    public function testATrialUpdateRunsOnTheStagingCloneOnly(): void
    {
        $site = $this->site();
        $plan = $this->api('POST', $this->base.'/'.$site['id'].'/updates', $this->owner, ['core' => true, 'trialInStaging' => true, 'acknowledgeBreaking' => true]);
        self::assertSame(200, $this->statusCode(), json_encode($plan));
        self::assertSame('plan.wordpress_clone', $plan['steps'][0]['key']);
        self::assertContains('plan.wordpress_trial_only_staging', array_column($plan['steps'], 'key'));
        $job = $this->api('POST', $this->base.'/'.$site['id'].'/updates', $this->owner, ['core' => true, 'trialInStaging' => true, 'acknowledgeBreaking' => true, 'confirm' => true]);
        self::assertSame('succeeded', $job['status'], json_encode($job));
        self::assertSame(['core'], array_keys(array_filter(['core' => $job['result']['trial']['updated'] !== []])), json_encode($job['result']));
        $production = $this->em->find(WordpressInstall::class, $site['id']);
        $this->em->refresh($production);
        self::assertSame('6.4.2', $production->getVersion(), 'production is untouched');
        self::assertSame('6.7.1', $this->em->find(WordpressInstall::class, $job['result']['stagingInstallId'])->getVersion());
    }

    public function testAutomaticUpdatesFollowThePolicyInsideTheMaintenanceWindow(): void
    {
        $site = $this->site();
        $this->sync();
        $this->api('PUT', '/system/maintenance', $this->operator, ['window' => ['weekday' => null, 'start' => '00:00', 'durationMinutes' => 1440, 'timezone' => 'UTC'], 'autoApplySecurity' => true]); // open all the time
        $section = $this->api('GET', '/system/settings/updates', $this->operator);
        $this->api('PATCH', '/system/settings/updates', $this->operator, ['version' => $section['version'], 'changes' => ['customerAutoMax' => 'minor']]);
        self::assertSame(200, $this->statusCode());
        $this->api('PUT', "/subscriptions/{$this->subscription->getId()}/update-policy", $this->owner, ['auto' => 'minor']);
        $run = static::getContainer()->get(WordpressMaintenance::class)->run();
        // only non-breaking updates run alone: akismet, contact-form-7 and the theme; WooCommerce 9 and the 6.7 core release wait for a person
        self::assertSame(1, $run['updatesStarted'], json_encode($run));
        $one = $this->api('GET', $this->base.'/'.$site['id'], $this->owner);
        self::assertSame(['core' => true, 'plugins' => 1, 'themes' => 0], $one['updatesAvailable']);
        self::assertSame(0, static::getContainer()->get(WordpressMaintenance::class)->run()['updatesStarted'], 'one attempt per set of versions');
    }
}
