<?php

declare(strict_types=1);

namespace App\Tests\Update;

use App\Event\Events;
use App\Node\Nodes;
use App\Nexusd\NexusdClients;
use App\System\Settings;
use App\Tests\ApiTestCase;
use App\Update\FeedSource;
use App\Update\UpdateChecker;

final class UpdateCheckerTest extends ApiTestCase
{
    public function testValidFeedNotifiesOncePerVersion(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $checker = static::getContainer()->get(UpdateChecker::class);

        $checker->check();
        $checker->check();

        $notifications = $this->items('/notifications', $operator);
        self::assertCount(1, $notifications);
        self::assertSame('update.security_available', $notifications[0]['key']); // stable 0.2.0 is a security release
        self::assertSame('critical', $notifications[0]['severity']);
        self::assertSame(['version' => '0.2.0', 'channel' => 'stable'], $notifications[0]['params']);

        $status = $this->api('GET', '/system/updates', $operator);
        self::assertTrue($status['feedValid']);
        self::assertSame('0.2.0', $status['available']['version']);
        self::assertTrue($status['available']['security']);
    }

    public function testNonSecurityReleaseIsInfo(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $this->api('PUT', '/system/updates/channel', $operator, ['channel' => 'edge']);

        $notification = $this->items('/notifications', $operator)[0];
        self::assertSame('update.available', $notification['key']);
        self::assertSame('info', $notification['severity']);
    }

    public function testNotificationsAreHiddenFromCustomersAndReadPerUser(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $kunde = $this->user('kunde@example.test');
        static::getContainer()->get(UpdateChecker::class)->check();

        self::assertSame([], $this->items('/notifications', $kunde));
        $id = $this->items('/notifications', $operator)[0]['id'];
        $this->api('POST', '/notifications/'.$id.'/read', $operator);
        self::assertSame(204, $this->statusCode());
        self::assertSame([], $this->items('/notifications?unread=true', $operator));
        self::assertNotNull($this->items('/notifications', $operator)[0]['readAt']);
    }

    public function testBadSignatureIsRejected(): void
    {
        file_put_contents($this->feedDir.'/stable.json.sig', base64_encode(str_repeat('x', 64)));

        self::assertFeedRejected('signature');
    }

    public function testStaleFeedIsRejected(): void
    {
        $this->writeFeed('stable', ['generatedAt' => gmdate('Y-m-d\\TH:i:s\\Z', strtotime('-15 days'))]);

        self::assertFeedRejected('stale');
    }

    public function testMissingGeneratedAtIsRejected(): void
    {
        $this->writeFeed('stable', ['generatedAt' => 'yesterday']);

        self::assertFeedRejected('generatedAt');
    }

    public function testOlderFeedThanSeenIsRejected(): void
    {
        $checker = static::getContainer()->get(UpdateChecker::class);
        $this->writeFeed('stable', ['generatedAt' => gmdate('Y-m-d\\TH:i:s\\Z', strtotime('-1 hour'))]);
        $checker->check();
        self::assertTrue($checker->status()['feedValid']);

        $this->writeFeed('stable', ['generatedAt' => gmdate('Y-m-d\\TH:i:s\\Z', strtotime('-2 hours'))]);

        self::assertFeedRejected('rollback');
    }

    public function testMalformedReleaseInSignedFeedIsRejected(): void
    {
        $this->writeFeed('stable', ['releases' => ['not-an-object']]);

        self::assertFeedRejected('release');
    }

    /** 404/network right after a release (feeds.yml has not uploaded stable.json yet) keeps the state within the grace period. */
    public function testMissingFeedWithinGraceKeepsTheState(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $checker = static::getContainer()->get(UpdateChecker::class);
        $checker->check();
        self::assertSame('0.2.0', $checker->status()['available']['version']);
        $count = count($this->items('/notifications', $operator));

        rename($this->feedDir.'/stable.json', $this->feedDir.'/stable.json.gone');
        $checker->check();

        self::assertTrue($checker->status()['feedValid']);
        self::assertSame('0.2.0', $checker->status()['available']['version']);
        self::assertCount($count, $this->items('/notifications', $operator));
    }

    public function testMissingFeedAfterGraceIsInvalid(): void
    {
        $checker = static::getContainer()->get(UpdateChecker::class);
        $checker->check();
        static::getContainer()->get(Settings::class)->set('update.feedOkAt', gmdate(DATE_ATOM, strtotime('-3 days')));

        rename($this->feedDir.'/stable.json', $this->feedDir.'/stable.json.gone');

        self::assertFeedRejected('unavailable');
    }

    public function testMissingFeedWithoutAnyValidFeedBeforeIsInvalid(): void
    {
        rename($this->feedDir.'/stable.json', $this->feedDir.'/stable.json.gone');

        self::assertFeedRejected('unavailable');
    }

    /** A broken signature is never transient, even right after a valid feed. */
    public function testBadSignatureWithinGraceIsStillRejected(): void
    {
        static::getContainer()->get(UpdateChecker::class)->check();
        file_put_contents($this->feedDir.'/stable.json.sig', base64_encode(str_repeat('x', 64)));

        $checker = static::getContainer()->get(UpdateChecker::class);
        $checker->check();
        self::assertFalse($checker->status()['feedValid']);
    }

    public function testPlainHttpFeedIsRejected(): void
    {
        $checker = $this->checker('http://feed.example.test');
        $checker->check();

        self::assertFalse($checker->status()['feedValid']);
    }

    /** A missing key must not break the container (every job action depends on it): the feed counts as invalid. */
    public function testMissingPublicKeyMarksTheFeedInvalid(): void
    {
        $checker = $this->checker($this->feedDir, '');
        $checker->check();

        self::assertFalse($checker->status()['feedValid']);
    }

    public function testApplyIsPlannedThenRuns(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $this->api('POST', '/system/updates/apply', $operator);
        self::assertSame(404, $this->statusCode()); // nothing known yet

        $this->api('POST', '/system/updates/check', $operator);
        $plan = $this->api('POST', '/system/updates/apply', $operator);
        self::assertSame(200, $this->statusCode());
        self::assertSame('0.2.0', $plan['steps'][0]['params']['version']);

        $this->api('POST', '/system/updates/apply', $operator, ['confirm' => true, 'version' => '0.1.5']);
        self::assertSame(409, $this->statusCode());
        self::assertSame('update.version_changed', $this->lastProblem()['code']);
        $this->api('POST', '/system/updates/apply', $operator, ['confirm' => true]);
        self::assertSame(422, $this->statusCode()); // the version is required

        $job = $this->api('POST', '/system/updates/apply', $operator, ['confirm' => true, 'version' => '0.2.0']);
        self::assertSame(202, $this->statusCode());
        self::assertSame('succeeded', $job['status']);
        $keys = array_column($this->items('/notifications', $operator), 'key');
        self::assertContains('update.applied', $keys);
    }

    public function testApplyingUpdateResolvesItsNotifications(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $this->api('POST', '/system/updates/check', $operator);
        self::assertCount(1, $this->items('/notifications?unread=true', $operator));

        $this->api('POST', '/system/updates/apply', $operator, ['confirm' => true, 'version' => '0.2.0']);
        $unread = array_column($this->items('/notifications?unread=true', $operator), 'key');
        self::assertNotContains('update.security_available', $unread);
        self::assertContains('update.applied', $unread);
        self::assertNotNull($this->items('/notifications', $operator)[1]['readAt']);
    }

    private function checker(string $feedBase, ?string $pubkey = null): UpdateChecker
    {
        $container = static::getContainer();

        return new UpdateChecker(
            new FeedSource($feedBase, $container->get('http_client'), '/'),
            $container->get(NexusdClients::class),
            $container->get(Nodes::class),
            $container->get(Settings::class),
            $container->get(Events::class),
            $pubkey ?? $_ENV['NEXUS_UPDATE_PUBKEY'],
            14,
            '/',
        );
    }

    private function assertFeedRejected(string $reason): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $checker = static::getContainer()->get(UpdateChecker::class);
        $checker->check();

        self::assertFalse($checker->status()['feedValid']);
        self::assertNull($checker->status()['available']);
        $notification = $this->items('/notifications', $operator)[0];
        self::assertSame('update.feed_invalid', $notification['key']);
        self::assertSame($reason, $notification['params']['reason']);
    }

    public function testReconcilerReportsNewDriftOnce(): void
    {
        $operator = $this->user('op@example.test', operator: true);
        $environment = $this->environment($this->customer('Kunde'), 'shop');
        unset($this->nexusd->cells[$environment->cellId()]);

        $reconciler = static::getContainer()->get(\App\Reconcile\Reconciler::class);
        $reconciler->run();
        $reconciler->run();

        $cell = $this->items('/system/cells', $operator)[0];
        self::assertTrue($cell['drift']);
        self::assertSame($environment->cellId(), $cell['name']);
        $drift = array_values(array_filter($this->items('/notifications', $operator), static fn ($n) => $n['key'] === 'cell.drift'));
        self::assertCount(1, $drift);
        self::assertSame($environment->cellId(), $drift[0]['params']['name']);
    }
}
