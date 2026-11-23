<?php

declare(strict_types=1);

namespace App\Hosting\Ingress;

use App\Security\Secrets;
use App\System\Settings;

/** The stored ingress configuration (`GET/PUT /system/ingress`): mode, tunnel details; tokens only encrypted. */
final readonly class IngressSettings
{
    private const KEY = 'hosting.ingress';

    public function __construct(private Settings $settings, private Secrets $secrets)
    {
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        return $this->settings->getJson(self::KEY) ?? ['mode' => 'direct'];
    }

    /** @param array<string, mixed> $values */
    public function save(array $values): void
    {
        $this->settings->setJson(self::KEY, $values);
    }

    public function mode(): string
    {
        return $this->all()['mode'] === 'tunnel' ? 'tunnel' : 'direct';
    }

    public function token(string $name): ?string
    {
        $encrypted = $this->all()[$name] ?? null;

        return is_string($encrypted) && $encrypted !== '' ? $this->secrets->decrypt($encrypted) : null;
    }
}
