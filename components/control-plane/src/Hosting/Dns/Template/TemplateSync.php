<?php

declare(strict_types=1);

namespace App\Hosting\Dns\Template;

use App\Api\Body;
use App\Api\ProblemException;
use App\Entity\DnsRecord;
use App\Entity\DnsTemplateAssignment;
use App\Entity\DnsZone;
use App\Hosting\Dns\ProviderRecord;
use App\Hosting\Dns\RecordData;
use App\Hosting\Dns\ZoneRecords;
use App\Hosting\Dns\ZoneSnapshots;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Template synchronization of a zone (ADR-0025 §4): resolves the assigned templates to the wanted records, settles conflicts deterministically,
 * compares them with the records of the zone and either describes ({@see self::plan}) or performs ({@see self::apply}) the difference.
 *
 * Rank of a wanted record (higher wins, per name and type): 3 = rule of a subdomain (`selected_subdomains`, `specific_hostname`) or of an `override`
 * assignment, 2 = inherited rule (`apex`, `all_subdomains`). Above them stand records of the platform's own modules and explicit records of people
 * (`is_custom`, `user`, `external`, locked): the template never changes or replaces those (`skipped`), and below nothing is changed automatically.
 * `A`, `AAAA` and `CNAME` never coexist with a conflicting record of the name (a CNAME only with nothing else, except at a Cloudflare apex next to non-address records).
 */
final readonly class TemplateSync
{
    private const PROTECTED = ['mail', 'verification', 'certificate', 'ingress', 'system'];
    private const ADDRESS = ['A', 'AAAA', 'CNAME'];

    public function __construct(private EntityManagerInterface $em, private DnsTemplates $templates, private TemplateVariables $variables, private ZoneRecords $records, private ZoneSnapshots $snapshots)
    {
    }

    /**
     * What a synchronization would do.
     *
     * @return list<array<string, mixed>> changes: `action` (create|update|delete|skipped), `reason`, `name`, `type`, `value`, `oldValue`, `recordId`, `templateId`, `templateName`, `templateVersion`, and `entry` (the wanted record, internal)
     *
     * @throws ProblemException `dns.template_variable_unresolved`, `dns.template_invalid`
     */
    public function plan(DnsZone $zone, bool $removeObsolete = false): array
    {
        ['wanted' => $wanted, 'dropped' => $dropped, 'templateIds' => $templateIds] = $this->desired($zone);
        $existing = $this->records->all($zone);
        $byName = [];
        foreach ($existing as $e) {
            $byName[$e->getName()][] = $e;
        }
        $apexCname = $zone->getProvider()->getType() === 'cloudflare';
        $changes = [];
        $touched = [];

        foreach ($dropped as [$entry, $reason]) {
            $changes[] = $this->change('skipped', $entry, $reason);
        }
        foreach ($wanted as $w) {
            $here = $byName[$w['name']] ?? [];
            $identical = null;
            foreach ($here as $e) {
                if ($e->getType() === $w['type'] && ProviderRecord::fromRecord($e)->key() === self::wantedKey($w)) {
                    $identical = $e;
                    break;
                }
            }
            if ($identical !== null) {
                $touched[$identical->getId()] = true;
                $owned = $identical->getManagedBy() === 'template' && $identical->getTemplateId() === $w['templateId'];
                $attrs = $w['ttl'] !== $identical->getTtl() || (bool) $w['proxied'] !== (bool) $identical->isProxied() || $w['comment'] !== $identical->getComment();
                $changes[] = $owned && $attrs && $this->editable($identical) === null
                    ? $this->change('update', $w, null, $identical)
                    : $this->change('skipped', $w, 'exists', $identical);
                continue;
            }
            $atApex = $w['name'] === $zone->getDomain() && $apexCname;
            // CNAME against other records of the name (and the reverse): never both
            $clash = null;
            foreach ($here as $e) {
                $clashes = $w['type'] === 'CNAME' ? $e->getType() !== 'CNAME' && !($atApex && !in_array($e->getType(), ['A', 'AAAA'], true)) : $e->getType() === 'CNAME' && !($atApex && !in_array($w['type'], ['A', 'AAAA'], true));
                if ($clashes) {
                    $clash = $e;
                    break;
                }
            }
            if ($clash !== null) {
                $changes[] = $this->change('skipped', $w, in_array($clash->getManagedBy(), self::PROTECTED, true) ? 'protected' : 'conflict', $clash);
                continue;
            }
            if (in_array($w['type'], self::ADDRESS, true)) {
                $same = array_values(array_filter($here, static fn (DnsRecord $e) => $e->getType() === $w['type']));
                if ($same !== []) {
                    $owned = array_values(array_filter($same, static fn (DnsRecord $e) => $e->getManagedBy() === 'template' && $e->getTemplateId() === $w['templateId']));
                    if (count($owned) === 1 && count($same) === 1) {
                        $touched[$owned[0]->getId()] = true;
                        $changes[] = ($why = $this->editable($owned[0])) === null ? $this->change('update', $w, null, $owned[0]) : $this->change('skipped', $w, $why, $owned[0]);
                    } else {
                        $first = $same[0];
                        $changes[] = $this->change('skipped', $w, in_array($first->getManagedBy(), self::PROTECTED, true) ? 'protected' : 'manual_change', $first); // an explicit record of the name wins
                    }
                    continue;
                }
            }
            $changes[] = $this->change('create', $w);
        }

        foreach ($existing as $e) {
            if ($e->getManagedBy() !== 'template' || $e->getTemplateId() === null || !in_array($e->getTemplateId(), $templateIds, true) || isset($touched[$e->getId()])) {
                continue;
            }
            $why = $this->editable($e);
            $changes[] = $this->obsolete($e, $removeObsolete ? ($why === null ? 'delete' : 'skipped') : 'skipped', $removeObsolete ? $why : 'obsolete_kept');
        }

        return $changes;
    }

    /**
     * Performs the synchronization (snapshot first, nothing without a change).
     *
     * @return array{created: int, updated: int, deleted: int, skipped: int}
     */
    public function apply(DnsZone $zone, bool $removeObsolete, string $actor): array
    {
        $changes = $this->plan($zone, $removeObsolete);
        $count = static fn (string $a): int => count(array_filter($changes, static fn (array $c) => $c['action'] === $a));
        $result = ['created' => $count('create'), 'updated' => $count('update'), 'deleted' => $count('delete'), 'skipped' => $count('skipped')];
        if ($result['created'] + $result['updated'] + $result['deleted'] === 0) {
            return $result;
        }
        $this->records->count($zone) > 0 && $this->snapshots->take($zone, 'template_sync', $actor);
        $keys = [];
        foreach ($changes as $c) {
            $keys[$c['name'].'|'.$c['type']] = [$c['name'], $c['type']];
            $w = $c['entry'] ?? null;
            if ($c['action'] === 'create') {
                $this->em->flush(); // `ZoneRecords::add` looks at the database
                $record = $this->records->add($zone, $w['name'], $w['type'], $w['value'], $w['ttl'], ['priority' => $w['priority'], 'weight' => $w['weight'], 'port' => $w['port'], 'proxied' => $w['proxied'], 'comment' => $w['comment']], 'template');
                $record->fromTemplate($w['templateId'], $w['templateVersion']);
            } elseif ($c['action'] === 'update') {
                $this->em->find(DnsRecord::class, $c['recordId'])?->updateFromTemplate($w['value'], $w['ttl'], $w['priority'], $w['weight'], $w['port'], $w['proxied'], $w['comment'], $w['templateId'], $w['templateVersion']);
            } elseif ($c['action'] === 'delete') {
                $record = $this->em->find(DnsRecord::class, $c['recordId']);
                $record === null || $this->em->remove($record);
            }
        }
        $this->em->flush();
        $this->records->push($zone, array_values($keys));

        return $result;
    }

    /**
     * The public form of a plan for the API, with the summary.
     *
     * @param list<array<string, mixed>> $changes
     *
     * @return array{changes: list<array<string, mixed>>, summary: array<string, int>}
     */
    public static function present(array $changes): array
    {
        $summary = ['create' => 0, 'update' => 0, 'delete' => 0, 'skipped' => 0];
        $out = [];
        foreach ($changes as $c) {
            ++$summary[$c['action']];
            unset($c['entry']);
            $out[] = $c;
        }

        return ['changes' => $out, 'summary' => $summary];
    }

    // ───────────── resolving ─────────────

    /**
     * The wanted records of all assignments after the conflict rules, and what was dropped.
     *
     * @return array{wanted: list<array<string, mixed>>, dropped: list<array{array<string, mixed>, string}>, templateIds: list<string>}
     */
    public function desired(DnsZone $zone): array
    {
        $server = $this->variables->server();
        $entries = [];
        $templateIds = [];
        foreach ($this->templates->assignments($zone) as $assignment) {
            $template = $assignment->getTemplate();
            $templateIds[] = $template->getId();
            $version = $assignment->getPinnedVersion() ?? $template->getVersion();
            foreach ($this->templates->rules($template, $assignment->getPinnedVersion()) as $i => $rule) {
                foreach ($this->targets($zone, $assignment, $rule) as $host) {
                    $entries[] = $this->entry($zone, $assignment, $rule, $host, $server, $version, $i);
                }
            }
        }

        return $this->settle($zone, $entries) + ['templateIds' => array_values(array_unique($templateIds))];
    }

    /** @return list<string> the hosts a rule applies to in this assignment */
    private function targets(DnsZone $zone, DnsTemplateAssignment $assignment, array $rule): array
    {
        $root = $zone->getDomain();
        $host = $assignment->getHost();
        $apex = $host === $root;
        $label = $apex ? '' : substr($host, 0, -(strlen($root) + 1));
        $full = static fn (string $h): string => $h === $root || str_ends_with($h, '.'.$root) ? $h : $h.'.'.$root;

        return match ($rule['scope']) {
            'apex' => $apex ? [$host] : [],
            'all_subdomains' => $apex ? [] : [$host],
            'selected_subdomains' => !$apex && array_filter((array) $rule['hosts'], static fn (string $h) => $h === $label || $full($h) === $host) !== [] ? [$host] : [],
            'specific_hostname' => $apex ? array_values(array_unique(array_map($full, (array) $rule['hosts']))) : [],
            default => [],
        };
    }

    /**
     * @param array<string, string|null> $server
     *
     * @return array<string, mixed>
     */
    private function entry(DnsZone $zone, DnsTemplateAssignment $assignment, array $rule, string $host, array $server, int $version, int $index): array
    {
        $template = $assignment->getTemplate();
        $root = $zone->getDomain();
        $where = ['field' => $template->getName().' #'.($index + 1).' ('.$rule['type'].' '.$rule['name'].')'];
        try {
            $relative = $this->variables->substitute((string) $rule['name'], $server, $host, $host, $root);
            $name = RecordData::name($root, $relative === '@' ? $host : $relative.'.'.$host);
            $content = $this->variables->substitute((string) $rule['content'], $server, $host, $name, $root);
            $fields = RecordData::fields($root, $rule['type'], Body::of(['value' => $content] + array_filter(['priority' => $rule['priority'] ?? null, 'weight' => $rule['weight'] ?? null, 'port' => $rule['port'] ?? null], static fn ($v) => $v !== null)));
        } catch (ProblemException $e) {
            throw $e->errorCode === 'dns.template_variable_unresolved' ? $e : new ProblemException(422, 'dns.template_invalid', $where + ['reason' => (string) ($e->params['reason'] ?? $e->errorCode)]);
        }
        $proxied = $rule['proxied'] ?? null;
        $proxiable = $zone->getProvider()->getType() === 'cloudflare' && in_array($rule['type'], self::ADDRESS, true);

        return [
            'name' => $name, 'type' => $rule['type'], 'value' => $fields['value'], 'ttl' => $rule['ttl'] ?? $this->records->defaultTtl($zone), 'priority' => $fields['priority'], 'weight' => $fields['weight'], 'port' => $fields['port'],
            'proxied' => $proxiable ? $proxied : null, 'comment' => $rule['comment'] ?? null, 'templateId' => $template->getId(), 'templateName' => $template->getName(), 'templateVersion' => $version,
            'rank' => in_array($rule['scope'], ['selected_subdomains', 'specific_hostname'], true) || $assignment->getMode() === 'override' ? 3 : 2,
        ];
    }

    /**
     * Per name and type only the highest rank stays; a CNAME and other records of one name: the higher rank wins, a tie drops the CNAME; two CNAMEs of one name: the first by template id.
     *
     * @param list<array<string, mixed>> $entries
     *
     * @return array{wanted: list<array<string, mixed>>, dropped: list<array{array<string, mixed>, string}>}
     */
    private function settle(DnsZone $zone, array $entries): array
    {
        usort($entries, static fn (array $a, array $b) => [$a['templateId'], $a['name'], $a['type'], $a['value']] <=> [$b['templateId'], $b['name'], $b['type'], $b['value']]);
        $dropped = [];
        $unique = [];
        foreach ($entries as $e) { // the same record wanted twice: the higher rank (at a tie the first by template id) stays
            $key = self::wantedKey($e);
            isset($unique[$key]) && $unique[$key]['rank'] >= $e['rank'] || $unique[$key] = $e;
        }
        $unique = array_values($unique);
        $byName = [];
        foreach ($unique as $e) {
            $byName[$e['name']][$e['type']][] = $e;
        }
        $wanted = [];
        $apexCname = $zone->getProvider()->getType() === 'cloudflare';
        foreach ($byName as $name => $types) {
            foreach ($types as $type => $list) {
                $max = max(array_column($list, 'rank'));
                foreach ($list as $e) {
                    $e['rank'] < $max && $dropped[] = [$e, 'overridden'];
                }
                $types[$type] = array_values(array_filter($list, static fn (array $e) => $e['rank'] === $max));
                if ($type === 'CNAME' && count($types[$type]) > 1) {
                    foreach (array_slice($types[$type], 1) as $e) {
                        $dropped[] = [$e, 'conflict'];
                    }
                    $types[$type] = [$types[$type][0]];
                }
            }
            if (isset($types['CNAME'])) {
                $against = array_values(array_filter(array_keys($types), static fn (string $t) => $t !== 'CNAME' && !($apexCname && $name === $zone->getDomain() && !in_array($t, ['A', 'AAAA'], true))));
                if ($against !== []) {
                    $maxOther = max(array_map(static fn (string $t) => $types[$t][0]['rank'], $against));
                    if ($types['CNAME'][0]['rank'] > $maxOther) {
                        foreach ($against as $t) {
                            foreach ($types[$t] as $e) {
                                $dropped[] = [$e, 'overridden'];
                            }
                            unset($types[$t]);
                        }
                    } else {
                        $dropped[] = [$types['CNAME'][0], 'conflict'];
                        unset($types['CNAME']);
                    }
                }
            }
            foreach ($types as $list) {
                array_push($wanted, ...$list);
            }
        }

        return ['wanted' => $wanted, 'dropped' => $dropped];
    }

    // ───────────── helpers ─────────────

    /** Why a template record may not be changed or removed by a synchronization (`null` = it may) */
    private function editable(DnsRecord $e): ?string
    {
        return match (true) {
            $e->isLocked() => 'locked',
            $e->isCustom() => 'manual_change',
            !$e->isSyncEnabled() => 'excluded',
            $e->getManagedBy() !== 'template' => 'manual_change',
            default => null,
        };
    }

    /** @param array<string, mixed> $w */
    private static function wantedKey(array $w): string
    {
        return implode('|', [strtolower($w['name']), $w['type'], ProviderRecord::normalize($w['type'], (string) $w['value']), $w['priority'] ?? '', $w['weight'] ?? '', $w['port'] ?? '']);
    }

    /** @param array<string, mixed> $w @return array<string, mixed> */
    private function change(string $action, array $w, ?string $reason = null, ?DnsRecord $record = null): array
    {
        return [
            'action' => $action, 'reason' => $reason, 'name' => $w['name'], 'type' => $w['type'], 'value' => self::show($w['value']), 'oldValue' => $action === 'update' ? self::show($record?->getValue() ?? '') : null,
            'recordId' => $record?->getId(), 'templateId' => $w['templateId'], 'templateName' => $w['templateName'], 'templateVersion' => $w['templateVersion'], 'entry' => $w,
        ];
    }

    /** @return array<string, mixed> */
    private function obsolete(DnsRecord $e, string $action, ?string $reason): array
    {
        return [
            'action' => $action, 'reason' => $action === 'skipped' ? $reason : null, 'name' => $e->getName(), 'type' => $e->getType(), 'value' => self::show($e->getValue()), 'oldValue' => null, 'recordId' => $e->getId(),
            'templateId' => $e->getTemplateId(), 'templateName' => null, 'templateVersion' => $e->getTemplateVersion(),
        ];
    }

    private static function show(string $value): string
    {
        return mb_strlen($value) > 120 ? mb_substr($value, 0, 117).'…' : $value;
    }
}
