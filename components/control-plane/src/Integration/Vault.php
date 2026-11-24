<?php

declare(strict_types=1);

namespace App\Integration;

use App\Entity\Integration;
use App\Entity\IntegrationSecret;
use App\Security\Secrets;
use Doctrine\ORM\EntityManagerInterface;

/** The secrets of integrations: write-only, encrypted at rest (`Secrets`). The value is read only here, only to put it on an outgoing request or to verify an incoming one. */
final readonly class Vault
{
    public function __construct(private EntityManagerInterface $em, private Secrets $secrets)
    {
    }

    public function has(Integration|string $integration, string $name): bool
    {
        return $this->row($integration, $name) !== null;
    }

    /** The plain value, or null when it is not set. Marks the secret as used. */
    public function get(Integration|string $integration, string $name): ?string
    {
        $row = $this->row($integration, $name);
        if ($row === null) {
            return null;
        }
        if ($row->lastUsedAt === null || $row->lastUsedAt < new \DateTimeImmutable('-1 minute')) {
            $row->lastUsedAt = new \DateTimeImmutable();
            $this->em->flush();
        }

        return $this->secrets->decrypt($row->valueEnc);
    }

    public function set(Integration $integration, string $name, string $value): IntegrationSecret
    {
        $row = $this->row($integration, $name);
        if ($row === null) {
            $row = new IntegrationSecret($integration->id, $name, $this->secrets->encrypt($value));
            $this->em->persist($row);
        } else {
            $row->valueEnc = $this->secrets->encrypt($value);
            $row->updatedAt = new \DateTimeImmutable();
        }
        $this->em->flush();

        return $row;
    }

    public function remove(Integration $integration, string $name): void
    {
        $row = $this->row($integration, $name);
        if ($row !== null) {
            $this->em->remove($row);
            $this->em->flush();
        }
    }

    /** @return array<string, IntegrationSecret> name => row */
    public function all(Integration $integration): array
    {
        $out = [];
        foreach ($this->em->getRepository(IntegrationSecret::class)->findBy(['integrationId' => $integration->id]) as $row) {
            $out[$row->name] = $row;
        }

        return $out;
    }

    /** A random value of 256 bits (URL-safe) */
    public static function generate(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    private function row(Integration|string $integration, string $name): ?IntegrationSecret
    {
        return $this->em->getRepository(IntegrationSecret::class)->findOneBy(['integrationId' => $integration instanceof Integration ? $integration->id : $integration, 'name' => $name]);
    }
}
