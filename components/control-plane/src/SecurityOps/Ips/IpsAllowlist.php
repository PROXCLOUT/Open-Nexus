<?php

declare(strict_types=1);

namespace App\SecurityOps\Ips;

use App\Api\ProblemException;
use App\Entity\Wire;
use App\SecurityOps\Cidr;
use App\System\Settings;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The allowlist („vertrauenswürdige Adressen“): stored entries of the operators (section `intrusionPrevention`, `allowlist`) plus the floor
 * (operator and control plane addresses, never removable). Expiry is enforced here: expired entries are dropped and the list is sent to the nodes again.
 */
final readonly class IpsAllowlist
{
    public function __construct(private IpsSettings $ips, private EntityManagerInterface $em, private Settings $settings)
    {
    }

    /** @throws ProblemException 422 ips.range_too_broad */
    public static function assertNarrow(string $cidr): void
    {
        $prefix = Cidr::prefix($cidr) ?? 0;
        $limit = Cidr::isV6($cidr) ? 32 : 16;
        $prefix >= $limit || throw new ProblemException(422, 'ips.range_too_broad', ['minPrefix' => $limit]);
    }

    /**
     * All entries incl. the floor; expired stored entries are not part of it.
     *
     * @return list<array<string, mixed>> `IpsAllowlistEntry`
     */
    public function entries(?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable();
        $out = $this->ips->floor();
        foreach ($this->stored() as $e) {
            $expires = isset($e['expiresAt']) ? new \DateTimeImmutable($e['expiresAt']) : null;
            if ($expires !== null && $expires <= $now) {
                continue;
            }
            $out[] = [
                'id' => $e['id'] ?? 'al_'.substr(sha1($e['cidr']), 0, 20), 'cidr' => $e['cidr'], 'note' => $e['note'] ?? null, 'source' => $e['source'] ?? 'manual', 'removable' => true,
                'expiresAt' => $e['expiresAt'] ?? null, 'createdBy' => $e['createdBy'] ?? null, 'createdAt' => $e['createdAt'] ?? '2026-01-01T00:00:00Z',
            ];
        }

        return $out;
    }

    /** @return list<string> addresses nexusd gets */
    public function cidrs(?\DateTimeImmutable $now = null): array
    {
        return array_values(array_unique(array_column($this->entries($now), 'cidr')));
    }

    /** The target touches an allowlisted address or range */
    public function covers(string $target, ?\DateTimeImmutable $now = null): bool
    {
        foreach ($this->cidrs($now) as $cidr) {
            if (Cidr::overlaps($cidr, $target)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed>|null */
    public function find(string $id): ?array
    {
        foreach ($this->entries() as $entry) {
            if ($entry['id'] === $id) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed> the new entry
     *
     * @throws ProblemException 422 validation.failed, ips.range_too_broad; 409 ips.allowlist_exists
     */
    public function add(string $cidr, string $note, ?\DateTimeImmutable $expiresAt, string $source, string $by): array
    {
        $normal = Cidr::normalize($cidr) ?? throw ProblemException::invalid('cidr', 'IPv4/IPv6 address or CIDR range');
        self::assertNarrow($normal);
        foreach ($this->entries() as $entry) {
            $entry['cidr'] === $normal && throw ProblemException::conflict('ips.allowlist_exists');
        }
        $entry = [
            'id' => Wire::id(), 'cidr' => $normal, 'note' => $note, 'expiresAt' => Wire::iso($expiresAt), 'source' => $source, 'createdBy' => $by, 'createdAt' => Wire::iso(new \DateTimeImmutable()),
        ];
        $this->save([...$this->stored(), $entry]);

        return ['removable' => true] + $entry;
    }

    /** @throws ProblemException 422 ips.allowlist_required, 404 */
    public function remove(string $id): array
    {
        $entry = $this->find($id) ?? throw ProblemException::notFound('ips_allowlist.not_found');
        $entry['removable'] === false && throw new ProblemException(422, 'ips.allowlist_required');
        $this->save(array_values(array_filter($this->stored(), static fn (array $e) => ($e['id'] ?? null) !== $id)));

        return $entry;
    }

    /** Drops expired entries; true when something changed (the caller sends the list to the nodes again) */
    public function prune(?\DateTimeImmutable $now = null): bool
    {
        $now ??= new \DateTimeImmutable();
        $kept = array_values(array_filter($this->stored(), static fn (array $e) => !isset($e['expiresAt']) || new \DateTimeImmutable($e['expiresAt']) > $now));
        if (count($kept) === count($this->stored())) {
            return false;
        }
        $this->save($kept);

        return true;
    }

    /**
     * Brings a list from the settings form in shape: floor entries are ignored (they are never removable), the rest gets ids, source and normalized addresses.
     *
     * @param list<array<string, mixed>> $items
     *
     * @return list<array<string, mixed>>
     */
    public function fromSettings(array $items, string $by): array
    {
        $existing = [];
        foreach ($this->stored() as $e) {
            $existing[$e['cidr']] = $e;
        }
        $floor = array_column($this->ips->floor(), 'cidr');
        $out = [];
        foreach ($items as $item) {
            $normal = Cidr::normalize((string) ($item['cidr'] ?? ''));
            if ($normal === null || in_array($normal, $floor, true) || isset($out[$normal])) {
                continue;
            }
            self::assertNarrow($normal);
            $out[$normal] = ($existing[$normal] ?? ['id' => Wire::id(), 'source' => 'manual', 'createdBy' => $by, 'createdAt' => Wire::iso(new \DateTimeImmutable())])
                + [] + ['cidr' => $normal, 'note' => $item['note'] ?? null, 'expiresAt' => $item['expiresAt'] ?? null];
            $out[$normal]['note'] = $item['note'] ?? $out[$normal]['note'] ?? null;
            $out[$normal]['expiresAt'] = $item['expiresAt'] ?? null;
            $out[$normal]['cidr'] = $normal;
        }

        return array_values($out);
    }

    /** @return list<array<string, mixed>> */
    private function stored(): array
    {
        return array_values((array) $this->ips->section()->raw('allowlist', []));
    }

    /** @param list<array<string, mixed>> $list */
    private function save(array $list): void
    {
        $this->ips->section()->put('allowlist', $list);
    }
}
