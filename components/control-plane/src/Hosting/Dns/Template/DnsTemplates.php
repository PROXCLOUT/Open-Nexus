<?php

declare(strict_types=1);

namespace App\Hosting\Dns\Template;

use App\Entity\DnsTemplate;
use App\Entity\DnsTemplateAssignment;
use App\Entity\DnsTemplateVersion;
use App\Entity\DnsZone;
use Doctrine\ORM\EntityManagerInterface;

/** Storage and rules of visibility of DNS templates: built-ins, versions, who may use which template for which zone (ADR-0025 §4). */
final readonly class DnsTemplates
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    /** Creates the built-in templates once (global, unchangeable) */
    public function ensureBuiltins(): void
    {
        $existing = array_map(static fn (DnsTemplate $t) => $t->getKind(), $this->em->getRepository(DnsTemplate::class)->findBy(['builtin' => true]));
        $created = false;
        foreach (TemplateRules::builtins() as $kind => $def) {
            if (in_array($kind, $existing, true)) {
                continue;
            }
            $template = new DnsTemplate($def['name'], $kind, 'global', TemplateRules::normalize($def['records']), $def['description'], builtin: true);
            $this->em->persist($template);
            $this->em->persist(new DnsTemplateVersion($template->getId(), 1, $template->getRecords(), 'system'));
            $created = true;
        }
        $created && $this->em->flush();
    }

    /** @param list<array<string, mixed>> $records already normalized */
    public function create(string $name, string $kind, string $scope, array $records, ?string $description, ?string $customerId, ?string $planId, bool $default, string $actor): DnsTemplate
    {
        $default && $this->clearDefault();
        $template = new DnsTemplate($name, $kind, $scope, $records, $description, $customerId, $planId, $default);
        $this->em->persist($template);
        $this->em->persist(new DnsTemplateVersion($template->getId(), 1, $records, $actor));
        $this->em->flush();

        return $template;
    }

    /** @param list<array<string, mixed>> $records already normalized */
    public function revise(DnsTemplate $template, array $records, string $actor): void
    {
        $template->revise($records);
        $this->em->persist(new DnsTemplateVersion($template->getId(), $template->getVersion(), $records, $actor));
    }

    public function clearDefault(): void
    {
        foreach ($this->em->getRepository(DnsTemplate::class)->findBy(['isDefault' => true]) as $other) {
            $other->setDefault(false);
        }
    }

    /** @return list<array<string, mixed>> the rules of a version (`null` = current) */
    public function rules(DnsTemplate $template, ?int $version): array
    {
        if ($version === null || $version === $template->getVersion()) {
            return $template->getRecords();
        }
        $row = $this->em->getRepository(DnsTemplateVersion::class)->findOneBy(['templateId' => $template->getId(), 'version' => $version]);

        return $row?->getRecords() ?? $template->getRecords();
    }

    /** May this template be assigned to this zone? Global ones always, customer ones to that customer's zones, plan ones to subscriptions of that plan */
    public function usable(DnsTemplate $template, DnsZone $zone): bool
    {
        return !$template->isArchived() && match ($template->getScope()) {
            'global' => true,
            'customer' => $template->getCustomerId() === $zone->customerId(),
            'plan' => $template->getPlanId() === $zone->getSubscription()->getPlan()->getId(),
            default => false,
        };
    }

    /** The default template for new zones, if one is set and usable */
    public function defaultFor(DnsZone $zone): ?DnsTemplate
    {
        $default = $this->em->getRepository(DnsTemplate::class)->findOneBy(['isDefault' => true, 'archived' => false]);

        return $default !== null && $this->usable($default, $zone) ? $default : null;
    }

    public function zoneCount(DnsTemplate $template): int
    {
        return $this->em->getRepository(DnsTemplateAssignment::class)->count(['template' => $template]);
    }

    /** @return list<DnsTemplateAssignment> */
    public function assignments(DnsZone $zone): array
    {
        return $this->em->getRepository(DnsTemplateAssignment::class)->findBy(['zone' => $zone], ['createdAt' => 'ASC', 'id' => 'ASC']);
    }
}
