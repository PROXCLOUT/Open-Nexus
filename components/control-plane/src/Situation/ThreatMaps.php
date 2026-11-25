<?php

declare(strict_types=1);

namespace App\Situation;

use App\Api\ProblemException;
use App\Entity\User;
use App\SecurityOps\Cidr;
use App\System\Settings\SettingsEngine;

/**
 * Aggregates the real events by origin (country, AS) and target for the situation centre. Privacy is built in: the map carries no address; customers see only
 * events on their own sites and services and only origin groups of at least `threatMap.minGroupSize` requests (smaller ones fall together into `XX`); the
 * addresses of an origin are masked for customers and for operators until they unmask with a reason (re-authentication, audit).
 */
final readonly class ThreatMaps
{
    public function __construct(private Signals $signals, private GeoIp $geoip, private SettingsEngine $settings)
    {
    }

    /**
     * @param list<string> $kinds
     *
     * @return array<string, mixed> `ThreatMap`
     */
    public function build(User $user, Period $period, array $kinds, ?string $nodeId, ?string $customerId): array
    {
        $operator = $user->grants()->operator;
        $geo = $this->geoip->status();
        $signals = $this->signals->collect($user, $period->from, $period->to, $kinds, $nodeId, $customerId, $geo !== 'unavailable');
        $cves = $this->signals->cves($user, $customerId);
        $remap = $operator ? [] : $this->smallGroups($signals);

        $totals = ['blocked' => 0, 'detected' => 0, 'bans' => 0, 'loginFailures' => 0, 'malwareFindings' => 0, 'criticalCves' => $cves['critical']];
        $targets = [];
        $flows = [];
        $origins = [];
        foreach ($signals as $s) {
            match ($s->kind.':'.$s->action) {
                'waf:blocked', 'scan:blocked' => ++$totals['blocked'],
                'waf:detected', 'scan:detected' => ++$totals['detected'],
                'ips:ban' => ++$totals['bans'],
                'login:fail' => ++$totals['loginFailures'],
                'malware:found' => ++$totals['malwareFindings'],
                default => null,
            };
            if (($key = $s->targetKey()) !== null) {
                $t = &$targets[$key];
                $t ??= ['type' => $s->targetType, 'id' => $s->targetId, 'label' => $s->targetLabel, 'blocked' => 0, 'detected' => 0, 'bans' => 0, 'malware' => 0];
                match ($s->action) { 'blocked' => ++$t['blocked'], 'detected' => ++$t['detected'], 'ban' => ++$t['bans'], 'found' => ++$t['malware'], default => null };
                unset($t);
            }
            $origin = $this->originOf($s, $remap);
            if ($origin === null) {
                continue;
            }
            $o = &$origins[$origin['id']];
            $o ??= $origin + ['requests' => 0, 'blocked' => 0, 'bans' => 0, 'rules' => []];
            ++$o['requests'];
            $s->action === 'blocked' && ++$o['blocked'];
            $s->action === 'ban' && ++$o['bans'];
            $s->ruleId !== null && $o['rules'][$s->ruleId] = ($o['rules'][$s->ruleId] ?? 0) + 1;
            unset($o);
            if ($s->targetType !== null) {
                $f = $origin['id'].'|'.$s->targetKey().'|'.$s->kind;
                $flows[$f] ??= ['originId' => $origin['id'], 'targetType' => $s->targetType, 'targetId' => $s->targetId, 'kind' => $s->kind, 'count' => 0];
                ++$flows[$f]['count'];
            }
        }
        foreach ($cves['byService'] as $id => $c) {
            $targets['service:'.$id] ??= ['type' => 'service', 'id' => $id, 'label' => $c['label'], 'blocked' => 0, 'detected' => 0, 'bans' => 0, 'malware' => 0];
            $targets['service:'.$id]['cves'] = ['critical' => $c['critical'], 'high' => $c['high']];
        }

        return [
            'generatedAt' => gmdate('Y-m-d\TH:i:s\Z'),
            'range' => $period->label,
            'geoip' => $geo,
            'totals' => $totals,
            'origins' => array_values(array_map(static function (array $o): array {
                arsort($o['rules']);
                $o['topRules'] = array_map(static fn ($id, $n) => ['ruleId' => (string) $id, 'count' => $n], array_keys(array_slice($o['rules'], 0, 5, true)), array_slice($o['rules'], 0, 5, true));
                unset($o['rules']);

                return $o;
            }, $this->sorted($origins, 'requests'))),
            'targets' => array_values($this->sorted($targets, 'blocked')),
            'flows' => array_values(array_slice($this->sorted($flows, 'count'), 0, 500)),
            'timeline' => $this->timeline($signals, $period),
            'recent' => array_map(static fn (Signal $s) => LiveEvents::of($s, false), array_slice($signals, 0, 20)), // the map never carries an address
            'attribution' => GeoIp::ATTRIBUTION,
        ];
    }

    /**
     * @return array<string, mixed> `ThreatOriginDetail`
     *
     * @throws ProblemException 404 threat_origin.not_found, 403 auth.forbidden (unmask by a customer), 422
     */
    public function origin(User $user, string $originId, Period $period, bool $unmask): array
    {
        preg_match('/^(XX|[A-Z]{2}(-AS\d{1,10})?)$/', $originId) === 1 || throw ProblemException::notFound('threat_origin.not_found');
        $operator = $user->grants()->operator;
        $signals = $this->signals->collect($user, $period->from, $period->to, Signal::KINDS, null, null, true);
        $remap = $operator ? [] : $this->smallGroups($signals);
        $match = function (Signal $s) use ($originId, $remap): bool {
            $o = $this->originOf($s, $remap);

            // a country alone (`DE`) takes in every AS of that country
            return $o !== null && ($o['id'] === $originId || (!str_contains($originId, '-') && $originId !== 'XX' && $o['country'] === $originId));
        };
        $mine = array_values(array_filter($signals, $match));
        $mine === [] && throw ProblemException::notFound('threat_origin.not_found');
        $origin = (str_contains($originId, '-') || $originId === 'XX' ? $this->originOf($mine[0], $remap) : ['id' => $originId, 'country' => $originId, 'asn' => null, 'asnName' => null] + Countries::centroid($originId)) + ['requests' => 0, 'blocked' => 0, 'bans' => 0];
        $origin['requests'] = count($mine);
        $origin['blocked'] = count(array_filter($mine, static fn (Signal $s) => $s->action === 'blocked'));
        $origin['bans'] = count(array_filter($mine, static fn (Signal $s) => $s->action === 'ban'));
        $rules = [];
        $asns = [];
        $targets = [];
        $ips = [];
        foreach ($mine as $s) {
            $s->ruleId === null || $rules[$s->ruleId] = ($rules[$s->ruleId] ?? 0) + 1;
            if ($s->asn !== null) {
                $a = &$asns[$s->asn];
                $a ??= ['asn' => $s->asn, 'name' => (string) $s->asnName, 'requests' => 0, 'blocked' => 0];
                ++$a['requests'];
                $s->action === 'blocked' && ++$a['blocked'];
                unset($a);
            }
            if (($key = $s->targetKey()) !== null) {
                $t = &$targets[$key];
                $t ??= ['type' => $s->targetType, 'id' => $s->targetId, 'label' => $s->targetLabel, 'blocked' => 0, 'detected' => 0, 'bans' => 0];
                match ($s->action) { 'blocked' => ++$t['blocked'], 'detected' => ++$t['detected'], 'ban' => ++$t['bans'], default => null };
                unset($t);
            }
            if ($s->ip !== null) {
                // masked addresses are shown per network: all addresses of a /24 (IPv6: /48) are one entry
                $i = &$ips[$unmask && $operator ? $s->ip : Cidr::masked($s->ip)];
                $i ??= ['count' => 0, 'banned' => false];
                ++$i['count'];
                $i['banned'] = $i['banned'] || $s->action === 'ban';
                unset($i);
            }
        }
        arsort($rules);
        $origin['topRules'] = array_map(static fn ($id, $n) => ['ruleId' => (string) $id, 'count' => $n], array_keys(array_slice($rules, 0, 5, true)), array_slice($rules, 0, 5, true));

        $masked = !($operator && $unmask);
        uasort($ips, static fn (array $a, array $b) => $b['count'] <=> $a['count']);
        $topIps = [];
        foreach (array_slice($ips, 0, 10, true) as $ip => $i) {
            $topIps[] = ['ip' => (string) $ip, 'masked' => $masked, 'count' => $i['count'], 'banned' => $i['banned']];
        }
        $timeline = array_map(static fn (array $b) => ['t' => $b['t'], 'blocked' => $b['blocked'], 'bans' => $b['bans']], $this->timeline($mine, $period));

        return [
            'origin' => $origin,
            'asns' => array_values($this->sorted($asns, 'requests')),
            'targets' => array_values($this->sorted($targets, 'blocked')),
            'timeline' => $timeline,
            'topIps' => $topIps,
        ];
    }

    /** `{id, country, asn, asnName, lat, lon}` of the group a signal falls into; null without a known country */
    private function originOf(Signal $s, array $remap): ?array
    {
        $id = $s->originId();
        if ($id === null) {
            return null;
        }
        if (isset($remap[$id])) {
            return ['id' => 'XX', 'country' => 'XX', 'asn' => null, 'asnName' => null, 'lat' => 0.0, 'lon' => 0.0];
        }

        return ['id' => $id, 'country' => (string) $s->country, 'asn' => $s->asn, 'asnName' => $s->asnName] + Countries::centroid((string) $s->country);
    }

    /**
     * Groups below `minGroupSize` requests (customers only): they are not shown on their own.
     *
     * @param list<Signal> $signals
     *
     * @return array<string, true> origin id => true
     */
    private function smallGroups(array $signals): array
    {
        $min = max(1, (int) $this->settings->value('security', 'threatMap.minGroupSize'));
        $count = [];
        foreach ($signals as $s) {
            ($id = $s->originId()) === null || $count[$id] = ($count[$id] ?? 0) + 1;
        }

        return array_map(static fn () => true, array_filter($count, static fn (int $n) => $n < $min));
    }

    /**
     * @param list<Signal> $signals
     *
     * @return list<array{t: string, blocked: int, detected: int, bans: int}>
     */
    private function timeline(array $signals, Period $period): array
    {
        $step = $period->step();
        $start = intdiv($period->from, $step) * $step;
        $buckets = [];
        for ($t = $start; $t <= $period->to; $t += $step) {
            $buckets[$t] = ['t' => gmdate('Y-m-d\TH:i:s\Z', $t), 'blocked' => 0, 'detected' => 0, 'bans' => 0];
        }
        foreach ($signals as $s) {
            $b = intdiv($s->ts, $step) * $step;
            if (!isset($buckets[$b])) {
                continue;
            }
            match ($s->action) { 'blocked' => ++$buckets[$b]['blocked'], 'detected' => ++$buckets[$b]['detected'], 'ban' => ++$buckets[$b]['bans'], default => null };
        }

        return array_values($buckets);
    }

    /** @param array<string|int, array<string, mixed>> $rows @return array<string|int, array<string, mixed>> descending by the field */
    private function sorted(array $rows, string $field): array
    {
        uasort($rows, static fn (array $a, array $b) => ($b[$field] ?? 0) <=> ($a[$field] ?? 0));

        return $rows;
    }
}
