<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** The rules of one version of a template; never changed after it was written (an assignment can pin it). */
#[ORM\Entity]
#[ORM\Table(name: 'dns_template_versions')]
#[ORM\UniqueConstraint(columns: ['template_id', 'version'])]
class DnsTemplateVersion
{
    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /** @param list<array<string, mixed>> $records */
    public function __construct(
        #[ORM\Column(length: 26)]
        private string $templateId,
        #[ORM\Column]
        private int $version,
        #[ORM\Column(type: 'json')]
        private array $records,
        #[ORM\Column(length: 190, nullable: true)]
        private ?string $createdBy = null,
    ) {
        $this->id = Wire::id();
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getVersion(): int
    {
        return $this->version;
    }

    /** @return list<array<string, mixed>> */
    public function getRecords(): array
    {
        return $this->records;
    }
}
