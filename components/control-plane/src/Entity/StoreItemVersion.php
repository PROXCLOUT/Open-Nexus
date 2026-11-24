<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * One version of an operator-written Store entry (ADR-0018). Not sealed: the working copy, changed in place. Sealed (published):
 * immutable; the next change creates the next version. `content` holds the code-relevant fields (source, inputs, permissions,
 * egress, resources, scripts, timeoutSeconds); `digest` is the SHA-256 over their canonical form.
 */
#[ORM\Entity]
#[ORM\Table(name: 'store_item_versions')]
#[ORM\UniqueConstraint(columns: ['item_id', 'version'])]
class StoreItemVersion
{
    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column(length: 100)]
    private string $digest = '';

    #[ORM\Column]
    private bool $sealed = false;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $publishedAt = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /** @param array<string, mixed> $content */
    public function __construct(
        #[ORM\Column(name: 'item_id', length: 100)]
        private string $itemId,
        #[ORM\Column(length: 40)]
        private string $version,
        #[ORM\Column(type: 'json')]
        private array $content,
        #[ORM\Column(type: 'text', nullable: true)]
        private ?string $changelog,
        #[ORM\Column(length: 255)]
        private string $createdBy,
    ) {
        $this->id = Wire::id();
        $this->createdAt = new \DateTimeImmutable();
        $this->digest = self::digestOf($content);
    }

    /** @param array<string, mixed> $content */
    public static function digestOf(array $content): string
    {
        return 'sha256:'.hash('sha256', json_encode(self::canonical($content), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    private static function canonical(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $mapped = array_map(self::canonical(...), $value);
        if (!array_is_list($mapped)) {
            ksort($mapped);
        }

        return $mapped;
    }

    public function getItemId(): string
    {
        return $this->itemId;
    }

    public function getVersion(): string
    {
        return $this->version;
    }

    public function getDigest(): string
    {
        return $this->digest;
    }

    public function isSealed(): bool
    {
        return $this->sealed;
    }

    /** @return array<string, mixed> */
    public function getContent(): array
    {
        return $this->content;
    }

    public function getChangelog(): ?string
    {
        return $this->changelog;
    }

    public function getCreatedBy(): string
    {
        return $this->createdBy;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getPublishedAt(): ?\DateTimeImmutable
    {
        return $this->publishedAt;
    }

    /** Only for a version that is not sealed @param array<string, mixed> $content */
    public function change(array $content, ?string $changelog): void
    {
        $this->sealed && throw new \LogicException('A sealed version is immutable');
        $this->content = $content;
        $this->changelog = $changelog;
        $this->digest = self::digestOf($content);
    }

    public function seal(): void
    {
        $this->sealed = true;
        $this->publishedAt ??= new \DateTimeImmutable();
    }
}
