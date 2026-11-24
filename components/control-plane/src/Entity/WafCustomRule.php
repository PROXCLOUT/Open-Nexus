<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * A SecLang rule written by an operator. Lifecycle draft -> validated -> active <-> inactive. `secLang` is the newest text,
 * `activeSecLang` the text that is live (a changed text of an active rule stays a draft until it is validated and activated again).
 */
#[ORM\Entity]
#[ORM\Table(name: 'waf_custom_rules')]
class WafCustomRule
{
    #[ORM\Id, ORM\Column(length: 26)]
    public readonly string $id;

    /** @param list<string> $domainIds */
    public function __construct(
        #[ORM\Column(length: 80)]
        public string $name,
        #[ORM\Column(type: 'text')]
        public string $secLang,
        /** server or domain */
        #[ORM\Column(length: 10)]
        public string $scopeType,
        #[ORM\Column(type: 'json')]
        public array $domainIds,
        /** detect or block */
        #[ORM\Column(length: 10)]
        public string $mode,
        #[ORM\Column(length: 100)]
        public readonly string $createdBy,
        #[ORM\Column(nullable: true)]
        public ?\DateTimeImmutable $expiresAt = null,
        /** draft, validated, active, inactive */
        #[ORM\Column(length: 12)]
        public string $status = 'draft',
        /** @var array<string, mixed>|null the last `WafRuleValidation` */
        #[ORM\Column(type: 'json', nullable: true)]
        public ?array $validation = null,
        #[ORM\Column(length: 64, nullable: true)]
        public ?string $validatedHash = null,
        #[ORM\Column(type: 'text', nullable: true)]
        public ?string $activeSecLang = null,
        #[ORM\Column(nullable: true)]
        public ?int $activeVersion = null,
        #[ORM\Column(nullable: true)]
        public ?int $draftVersion = null,
        #[ORM\Column]
        public int $version = 1,
        #[ORM\Column]
        public readonly \DateTimeImmutable $createdAt = new \DateTimeImmutable(),
        #[ORM\Column(nullable: true)]
        public ?\DateTimeImmutable $updatedAt = null,
    ) {
        $this->id = Wire::id();
    }
}
