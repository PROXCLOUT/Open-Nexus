<?php

declare(strict_types=1);

namespace App\Update;

use App\Nexusd\NexusdClientInterface;
use App\Notification\Notifier;
use App\System\Settings;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Path;

/** See contracts/update-feed.md */
final readonly class UpdateChecker
{
    private const LINK = '/operator/updates';

    /** @param string $pubkey PEM text or path to a PEM file (relative to the project) */
    public function __construct(
        private FeedSource $feed,
        private NexusdClientInterface $nexusd,
        private Settings $settings,
        private Notifier $notifier,
        private string $pubkey,
        private int $maxAgeDays,
        #[Autowire('%kernel.project_dir%')]
        private string $projectDir,
    ) {
        $pubkey !== '' || throw new \LogicException('NEXUS_UPDATE_PUBKEY is not set: updates cannot be verified. Set it to the vendor public key (PEM or path).');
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
            $this->settings->set('update.feedValid', '0');
            $this->settings->setJson('update.available', null);
            $this->notifier->notify('update.feed_invalid', ['channel' => $channel->value, 'reason' => $e->getMessage()], 'warning', 'operator', null, self::LINK, 'update.feed_invalid:'.$channel->value.':'.date('Y-m-d'));

            return;
        }
        $this->settings->set('update.feedValid', '1');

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
        $this->notifier->notify(
            $security ? 'update.security_available' : 'update.available',
            ['version' => $latest['version'], 'channel' => $channel->value],
            $security ? 'critical' : 'info',
            'operator',
            null,
            self::LINK,
            'update:'.$channel->value.':'.$latest['version'],
        );
    }

    /** @return array<string, mixed> UpdateStatus */
    public function status(): array
    {
        return [
            'current' => $this->currentVersion(),
            'channel' => $this->channel()->value,
            'lastCheckedAt' => $this->settings->get('update.lastCheckedAt'),
            'feedValid' => $this->settings->get('update.feedValid', '1') === '1',
            'available' => $this->settings->getJson('update.available'),
        ];
    }

    private function currentVersion(): string
    {
        return $this->nexusd->call('host.info')['version'];
    }

    /** @return list<array{version: string, publishedAt: string, security: bool, notes: array<string, string>}> */
    private function releases(Channel $channel): array
    {
        [$body, $signature] = $this->feed->fetch($channel);

        $key = openssl_pkey_get_public($this->publicKeyPem());
        $raw = base64_decode($signature, true);
        if ($key === false || $raw === false || openssl_verify($body, $raw, $key, 0) !== 1) {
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
        if (str_contains($this->pubkey, '-----BEGIN')) {
            return $this->pubkey;
        }

        return (string) @file_get_contents(Path::makeAbsolute($this->pubkey, $this->projectDir));
    }
}
