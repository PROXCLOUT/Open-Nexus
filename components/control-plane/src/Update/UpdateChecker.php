<?php

declare(strict_types=1);

namespace App\Update;

use App\Api\ProblemException;
use App\Event\Events;
use App\Node\Nodes;
use App\Nexusd\NexusdClients;
use App\Security\HybridSignature;
use App\System\Settings;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Path;

/** See contracts/update-feed.md */
final readonly class UpdateChecker
{
    /** @param string $pubkey PEM text or path to a PEM file (relative to the project) */
    public function __construct(
        private FeedSource $feed,
        private NexusdClients $clients,
        private Nodes $nodes,
        private Settings $settings,
        private Events $events,
        private string $pubkey,
        private int $maxAgeDays,
        #[Autowire('%kernel.project_dir%')]
        private string $projectDir,
    ) {
        // no check here: a constructor that throws breaks every service that depends on this one, among them the job
        // actions of the worker (real VPS 2026-12-03: no job ran at all). Without a key every check fails as an invalid feed.
    }

    public function channel(): Channel
    {
        return Channel::tryFrom((string) $this->settings->get('update.channel')) ?? Channel::Stable;
    }

    public function switchChannel(Channel $channel): void
    {
        $this->settings->set('update.channel', $channel->value);
        $this->check();
    }

    /** Fetches, verifies and compares the feed; notifies once per new version. */
    public function check(): void
    {
        $channel = $this->channel();
        $this->settings->set('update.lastCheckedAt', (new \DateTimeImmutable())->format(DATE_ATOM));

        try {
            $releases = $this->releases($channel);
        } catch (FeedInvalid $e) {
            // A feed that is only missing or unreachable (404 right after a release until feeds.yml has uploaded stable.json, network
            // error, timeout, size cap) is transient: within the grace period after the last valid feed nothing changes. Anything
            // that is wrong with the content (signature, shape, stale, rollback) is never transient.
            if ($e->getMessage() === 'unavailable' && $this->withinGrace()) {
                return;
            }
            $this->settings->set('update.feedValid', '0');
            $this->settings->setJson('update.available', null);
            $this->events->publish('update.feed_invalid', ['channel' => $channel->value, 'reason' => $e->getMessage()], [], 'update.feed_invalid:'.$channel->value.':'.date('Y-m-d'));

            return;
        }
        $this->settings->set('update.feedValid', '1');
        $this->settings->set('update.feedOkAt', (new \DateTimeImmutable())->format(DATE_ATOM));

        $current = $this->currentVersion();
        $newer = array_values(array_filter($releases, static fn (array $r) => version_compare($r['version'], $current, '>')));
        usort($newer, static fn (array $a, array $b) => version_compare($b['version'], $a['version']));
        if ($newer === []) {
            $this->settings->setJson('update.available', null);

            return;
        }

        $latest = $newer[0];
        // Updating to the latest also installs every skipped security fix
        $security = in_array(true, array_column($newer, 'security'), true);
        $this->settings->setJson('update.available', [
            'version' => $latest['version'],
            'security' => $security,
            'publishedAt' => $latest['publishedAt'],
            'notes' => $latest['notes'],
        ]);
        $this->events->publish($security ? 'update.security_available' : 'update.available', ['version' => $latest['version'], 'channel' => $channel->value], [], 'update:'.$channel->value.':'.$latest['version']);
    }

    /** An unavailable feed is tolerated for this long after the last valid one (contracts/update-feed.md) */
    public const UNAVAILABLE_GRACE_HOURS = 48;

    private function withinGrace(): bool
    {
        $ok = $this->settings->get('update.feedOkAt');
        if ($ok === null || $ok === '') {
            return false; // never had a valid feed: nothing to keep, report it
        }
        try {
            return new \DateTimeImmutable($ok) > (new \DateTimeImmutable())->modify('-'.self::UNAVAILABLE_GRACE_HOURS.' hours');
        } catch (\Exception) {
            return false;
        }
    }

    /** @return array<string, mixed> UpdateStatus */
    public function status(): array
    {
        return [
            'current' => $this->currentVersion(),
            'channel' => $this->channel()->value,
            'lastCheckedAt' => $this->settings->get('update.lastCheckedAt'),
            'feedValid' => $this->settings->get('update.feedValid', '1') === '1',
            'postponedUntil' => $this->postponedUntil()?->format('Y-m-d\TH:i:s\Z'),
            'autoApply' => 'security_only', // never more than security fixes are applied automatically
            'available' => $this->settings->getJson('update.available'),
        ];
    }

    /** Automatic application is paused until then (announcements stay); null = not postponed or expired */
    public function postponedUntil(?\DateTimeImmutable $now = null): ?\DateTimeImmutable
    {
        $until = $this->settings->get('update.postponedUntil');
        $until = $until === null || $until === '' ? null : new \DateTimeImmutable($until);

        return $until !== null && $until > ($now ?? new \DateTimeImmutable()) ? $until : null;
    }

    /** @throws ProblemException 422 update.postpone_too_long|validation.failed */
    public function postpone(\DateTimeImmutable $until, string $reason): void
    {
        $now = new \DateTimeImmutable();
        $until > $now || throw ProblemException::invalid('until', 'a time in the future');
        $until > $now->modify('+30 days') && throw new ProblemException(422, 'update.postpone_too_long', ['maxDays' => 30]);
        $this->settings->set('update.postponedUntil', $until->format(DATE_ATOM));
        $this->events->publish('update.postponed', ['until' => $until->format('Y-m-d\TH:i:s\Z')], [], 'update.postponed:'.$until->getTimestamp().':'.md5($reason));
    }

    public function cancelPostponement(): void
    {
        $this->settings->set('update.postponedUntil', '');
    }

    private function currentVersion(): string
    {
        return $this->clients->for($this->nodes->local())->call('host.info')['version'];
    }

    /** @return list<array{version: string, publishedAt: string, security: bool, notes: array<string, string>}> */
    private function releases(Channel $channel): array
    {
        [$body, $signature] = $this->feed->fetch($channel);

        // HP-08: key set Ed25519 [+ ML-DSA-65]; with the ML-DSA-65 key both signatures must hold
        $pem = $this->publicKeyPem();
        $pq = HybridSignature::requiresPq($pem) ? $this->feed->fetchPqSignature($channel->value) : null;
        if (!HybridSignature::verify($pem, $body, $signature, $pq)) {
            throw new FeedInvalid('signature');
        }

        $data = json_decode($body, true);
        if (!is_array($data) || ($data['channel'] ?? null) !== $channel->value || !is_array($data['releases'] ?? null)) {
            throw new FeedInvalid('shape');
        }
        $this->assertFresh($channel, $data['generatedAt'] ?? null);

        $releases = array_map(static function (mixed $r): array {
            if (!is_array($r) || !is_string($r['version'] ?? null) || !preg_match('/^\d+\.\d+\.\d+([-+][0-9A-Za-z.-]+)?$/', $r['version'])
                || !is_array($r['notes'] ?? []) || !is_bool($r['security'] ?? false) || !is_string($r['publishedAt'] ?? '')) {
                throw new FeedInvalid('release');
            }

            return [
                'version' => $r['version'],
                'publishedAt' => $r['publishedAt'] ?? '',
                'security' => $r['security'] ?? false,
                'notes' => $r['notes'] ?? [],
            ];
        }, $data['releases']);

        $this->settings->set(self::seenKey($channel), (string) $data['generatedAt']);

        return $releases;
    }

    /** The feed must be recent and never older than one already seen (no rollback to a feed that hides a security fix). */
    private function assertFresh(Channel $channel, mixed $generatedAt): void
    {
        if (!is_string($generatedAt) || !preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(\.\d+)?(Z|[+-]\d\d:\d\d)$/i', $generatedAt)) {
            throw new FeedInvalid('generatedAt');
        }
        try {
            $at = new \DateTimeImmutable($generatedAt);
        } catch (\Exception) {
            throw new FeedInvalid('generatedAt');
        }
        $now = new \DateTimeImmutable();
        if ($at > $now->modify('+1 day')) {
            throw new FeedInvalid('generatedAt');
        }
        if ($at < $now->modify("-{$this->maxAgeDays} days")) {
            throw new FeedInvalid('stale');
        }
        $seen = $this->settings->get(self::seenKey($channel));
        if ($seen !== null && $at < new \DateTimeImmutable($seen)) {
            throw new FeedInvalid('rollback');
        }
    }

    private static function seenKey(Channel $channel): string
    {
        return 'update.generatedAt.'.$channel->value;
    }

    private function publicKeyPem(): string
    {
        $this->pubkey !== '' || throw new FeedInvalid('NEXUS_UPDATE_PUBKEY is not set: updates cannot be verified');
        if (str_contains($this->pubkey, '-----BEGIN')) {
            return $this->pubkey;
        }

        return (string) @file_get_contents(Path::makeAbsolute($this->pubkey, $this->projectDir));
    }
}
