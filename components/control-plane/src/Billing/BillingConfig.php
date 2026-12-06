<?php

declare(strict_types=1);

namespace App\Billing;

use App\Api\ProblemException;
use App\Security\Secrets;
use App\System\Settings;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The operator's billing connector settings (contracts/billing.md): one JSON document in `system_settings`.
 * `secretKey` and `webhookSecret` are write-only and stored encrypted (`Secrets`); a replaced webhook secret stays valid for 24 hours (rotation).
 */
final readonly class BillingConfig
{
    private const KEY = 'billing.connector';
    private const ROTATION_SECONDS = 86400;
    public const DEFAULTS = [
        'enabled' => false, 'provider' => 'stripe', 'mode' => 'test', 'publishableKey' => null, 'currency' => 'eur', 'taxMode' => 'provider_automatic', 'pricesIncludeTax' => true, 'invoicePrefix' => null,
        'graceDays' => 14, 'reminderDays' => [0, 3, 7, 10], 'graceEndingNoticeDays' => 3, 'reconcileIntervalMinutes' => 60,
    ];

    public function __construct(
        private Settings $settings,
        private \App\Module\Modules $modules,
        private Secrets $secrets,
        private ClockInterface $clock,
        #[Autowire('%env(DEFAULT_URI)%')]
        private string $panelUri,
    ) {
    }

    /** @return array<string, mixed> */
    public function raw(): array
    {
        try {
            return (array) ($this->settings->getJson(self::KEY) ?? []);
        } catch (\JsonException) {
            return [];
        }
    }

    /** @param array<string, mixed> $data */
    public function store(array $data): void
    {
        $data['version'] = (int) ($this->raw()['version'] ?? 0) + 1;
        $this->settings->setJson(self::KEY, $data);
    }

    /** Patches stored runtime state (connection test, last events) without a new `version` @param array<string, mixed> $patch */
    public function patch(array $patch): void
    {
        $this->settings->setJson(self::KEY, $patch + $this->raw());
    }

    public function get(string $key): mixed
    {
        return $this->raw()[$key] ?? self::DEFAULTS[$key] ?? null;
    }

    public function isEnabled(): bool
    {
        return $this->modules->enabled(\App\Module\Modules::BILLING) && $this->get('enabled') === true && $this->secretKey() !== null;
    }

    public function secretKey(): ?string
    {
        return $this->decrypt($this->raw()['secretKey'] ?? null);
    }

    /** @return list<string> the signing secrets that verify a webhook (current, and the replaced one for 24 hours) */
    public function webhookSecrets(): array
    {
        $raw = $this->raw();
        $secrets = array_filter([$this->decrypt($raw['webhookSecret'] ?? null)]);
        $until = (int) ($raw['previousWebhookUntil'] ?? 0);
        if ($until > $this->clock->now()->getTimestamp() && ($previous = $this->decrypt($raw['previousWebhookSecret'] ?? null)) !== null) {
            $secrets[] = $previous;
        }

        return array_values($secrets);
    }

    public function encrypt(string $plain): string
    {
        return $this->secrets->encrypt($plain);
    }

    public function rotationUntil(): int
    {
        return $this->clock->now()->getTimestamp() + self::ROTATION_SECONDS;
    }

    /** `test` or `live` as the prefix of a Stripe key says, null for anything else */
    public static function keyMode(string $key): ?string
    {
        return preg_match('/^(sk|rk)_(test|live)_[A-Za-z0-9]{8,}$/', $key, $m) === 1 ? $m[2] : null;
    }

    /** "rk_live_…a1b2": prefix and last four characters, nothing else */
    public static function hint(string $key): string
    {
        return (preg_match('/^(sk|rk)_(test|live)_/', $key, $m) === 1 ? $m[0] : '').'…'.substr($key, -4);
    }

    /** @return array<string, mixed> */
    public function view(): array
    {
        $raw = $this->raw();
        $key = $this->secretKey();
        $connection = $raw['connection'] ?? [];
        $state = $key === null ? 'unconfigured' : ($connection['state'] ?? 'unreachable');

        return [
            'enabled' => (bool) $this->get('enabled'),
            'provider' => $this->get('provider'),
            'mode' => $this->get('mode'),
            'publishableKey' => $this->get('publishableKey'),
            'secretKeySet' => $key !== null,
            'secretKeyHint' => $key === null ? null : self::hint($key),
            'webhookSecretSet' => $this->webhookSecrets() !== [],
            'webhookUrl' => rtrim($this->panelUri, '/').'/api/v1/billing/webhooks/stripe',
            'currency' => $this->get('currency'),
            'taxMode' => $this->get('taxMode'),
            'pricesIncludeTax' => (bool) $this->get('pricesIncludeTax'),
            'invoicePrefix' => $this->get('invoicePrefix'),
            'graceDays' => (int) $this->get('graceDays'),
            'reminderDays' => array_map('intval', (array) $this->get('reminderDays')),
            'graceEndingNoticeDays' => (int) $this->get('graceEndingNoticeDays'),
            'reconcileIntervalMinutes' => (int) $this->get('reconcileIntervalMinutes'),
            'connection' => $this->connection($state),
            'version' => (int) ($raw['version'] ?? 0),
        ];
    }

    /** @return array<string, mixed> */
    public function connection(?string $state = null): array
    {
        $raw = $this->raw();
        $c = $raw['connection'] ?? [];

        return [
            'state' => $state ?? ($this->secretKey() === null ? 'unconfigured' : ($c['state'] ?? 'unreachable')),
            'checkedAt' => $c['checkedAt'] ?? null,
            'accountName' => $c['accountName'] ?? null,
            'livemode' => $c['livemode'] ?? null,
            'webhookLastEventAt' => $raw['webhookLastEventAt'] ?? null,
            'lastReconciledAt' => $raw['lastReconciledAt'] ?? null,
        ];
    }

    /** @throws ProblemException 409 billing.not_enabled */
    public function requireEnabled(): void
    {
        $this->isEnabled() || throw ProblemException::conflict('billing.not_enabled');
    }

    private function decrypt(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        try {
            return $this->secrets->decrypt($value);
        } catch (\RuntimeException) {
            return null;
        }
    }
}
