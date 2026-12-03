<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * A public TCP or UDP port of a service (a game server, a custom protocol): `publicPort` of the node leads to `targetPort` inside the cell.
 * The desired state lives here; nexusd (`port.set`) carries it out and the reconcile run repairs drift (Hosting/Ports/PortReconciler).
 */
#[ORM\Entity]
#[ORM\Table(name: 'service_ports')]
#[ORM\Index(columns: ['service_id'])]
#[ORM\UniqueConstraint(columns: ['service_id', 'protocol', 'target_port'])]
class ServicePort
{
    #[ORM\Id, ORM\Column(length: 26)]
    private string $id;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Service $service,
        /** tcp|udp */
        #[ORM\Column(length: 3)]
        private string $protocol,
        #[ORM\Column]
        private int $publicPort,
        #[ORM\Column]
        private int $targetPort,
        /** Label from the store template (`ports[].name`) or the customer; shown in the list */
        #[ORM\Column(length: 60, nullable: true)]
        private ?string $name = null,
    ) {
        $this->id = Wire::id();
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getService(): Service
    {
        return $this->service;
    }

    public function getProtocol(): string
    {
        return $this->protocol;
    }

    public function getPublicPort(): int
    {
        return $this->publicPort;
    }

    public function getTargetPort(): int
    {
        return $this->targetPort;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    /** @return array<string, mixed> `ServicePort` of the API (`host` is added by the caller: it belongs to the node) */
    public function toArray(?string $host = null): array
    {
        return [
            'id' => $this->id,
            'serviceId' => $this->service->getId(),
            'name' => $this->name,
            'protocol' => $this->protocol,
            'publicPort' => $this->publicPort,
            'targetPort' => $this->targetPort,
            'host' => $host,
            'address' => $host === null ? null : $host.':'.$this->publicPort,
            'createdAt' => Wire::iso($this->createdAt),
        ];
    }
}
