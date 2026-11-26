<?php

declare(strict_types=1);

namespace App\Hosting\Dns;

use App\Entity\DnsRecord;

/**
 * One record in the neutral shape of our own model (`DnsRecord`): `value` is the data without priority and without the trailing dot of a target,
 * TXT is the plain text, CAA `0 issue "letsencrypt.org"`. `ttl` 1 means "automatic" (Cloudflare, always for proxied records).
 */
final readonly class ProviderRecord
{
    public function __construct(
        public ?string $id,
        public string $name,
        public string $type,
        public string $value,
        public int $ttl = 1,
        public ?int $priority = null,
        public ?int $weight = null,
        public ?int $port = null,
        public ?bool $proxied = null,
        public ?string $comment = null,
    ) {
    }

    public static function fromRecord(DnsRecord $r): self
    {
        $data = $r->toArray();

        return new self($r->getProviderRecordId(), $r->getName(), $r->getType(), $r->getValue(), $data['proxied'] === true ? 1 : $r->getTtl(), $r->getPriority(), $r->getWeight(), $r->getPort(), $data['proxied'], $data['comment']);
    }

    /** Same data (the identity of a record): name, type, value, priority, weight, port. TTL, proxy and comment are attributes. */
    public function sameData(self $other): bool
    {
        return $this->key() === $other->key();
    }

    /** Same data and same attributes (the TTL is ignored where one side is "automatic") */
    public function equals(self $other): bool
    {
        $ttl = $this->ttl === 1 || $other->ttl === 1 || $this->ttl === $other->ttl;

        return $this->sameData($other) && $ttl && (bool) $this->proxied === (bool) $other->proxied;
    }

    public function key(): string
    {
        return implode('|', [strtolower($this->name), $this->type, self::normalize($this->type, $this->value), $this->priority ?? '', $this->weight ?? '', $this->port ?? '']);
    }

    public static function normalize(string $type, string $value): string
    {
        return match ($type) {
            'AAAA' => ($packed = @inet_pton(trim($value))) === false ? strtolower(trim($value)) : (string) inet_ntop($packed),
            'CNAME', 'NS', 'MX', 'SRV' => strtolower(rtrim(trim($value), '.')),
            default => trim($value),
        };
    }
}
