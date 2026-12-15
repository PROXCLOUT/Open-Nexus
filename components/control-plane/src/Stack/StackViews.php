<?php

declare(strict_types=1);

namespace App\Stack;

use App\Entity\Stack;
use App\Entity\StackRevision;
use App\Entity\Wire;
use Doctrine\ORM\EntityManagerInterface;

/** The wire shape of a stack (`Stack` of contracts/openapi.yaml): decisions, key, the last inspection, what is missing before a deploy. Never a value of a variable. */
final readonly class StackViews
{
    public function __construct(private EntityManagerInterface $em, private StackVariables $variables)
    {
    }

    /** @return array<string, mixed> */
    public function view(Stack $stack, bool $detail = true): array
    {
        $inspected = $stack->getInspected();
        $current = $stack->getCurrentRevisionId() === null ? null : $this->em->find(StackRevision::class, $stack->getCurrentRevisionId());
        $config = $stack->getConfig();
        $pending = $config['pendingKey'] ?? null;
        unset($config['pendingKey']);

        $out = [
            'id' => $stack->getId(), 'stackId' => $stack->stackId(), 'name' => $stack->getName(), 'repo' => $stack->getRepo(), 'ref' => $stack->getRef(), 'status' => $stack->getStatus(),
            'environmentId' => $stack->getEnvironment()->getId(), 'projectId' => $stack->projectId(), 'subscriptionId' => $stack->subscriptionId(), 'customerId' => $stack->customerId(),
            'currentRevision' => $current === null ? null : ['id' => $current->getId(), 'number' => $current->getNumber(), 'commit' => $current->getCommit(), 'finishedAt' => $current->toArray()['finishedAt']],
            'inspectedCommit' => $inspected['commit'] ?? null, 'envDirty' => $stack->isEnvDirty(), 'diagnosis' => $stack->getDiagnosis(),
            'keyFingerprint' => $stack->getKeyFingerprint(), 'createdAt' => Wire::iso($stack->getCreatedAt()),
        ];
        if (!$detail) {
            return $out;
        }

        return $out + [
            'config' => $this->wireConfig($config),
            'key' => $stack->getKeyPublic() === null ? null : ['publicKey' => $stack->getKeyPublic(), 'fingerprint' => $stack->getKeyFingerprint(), 'pending' => is_array($pending) ? ['publicKey' => $pending['publicKey'], 'fingerprint' => $pending['fingerprint']] : null],
            'inspection' => $inspected === null ? null : $this->inspection($stack, $inspected),
            'approveCommand' => StackRefs::approveCommand($stack),
            'readiness' => $this->readiness($stack),
        ];
    }

    /**
     * What stands between the operator and a deploy: nothing inspected yet, violations of the file, variables the file needs, images the server does
     * not approve (as of the last inspection), no route (allowed: a stack without a web service), no deploy key.
     *
     * @return array<string, mixed>
     */
    public function readiness(Stack $stack): array
    {
        $inspected = $stack->getInspected();
        $compose = $inspected['compose'] ?? null;
        $images = array_values(array_filter($inspected['images'] ?? [], static fn ($i): bool => is_array($i) && ($i['approved'] ?? false) !== true));
        $keys = array_map(static fn (array $i): string => self::imageKey($i), $images);

        return [
            'key' => $stack->getKeyPublic() !== null, 'inspected' => $inspected !== null, 'commit' => $inspected['commit'] ?? null,
            'violations' => count($inspected['violations'] ?? []), 'missingVariables' => $compose === null ? [] : $this->variables->missing($stack, $compose),
            'unapprovedImages' => $keys, 'imagesCommand' => $keys === [] ? null : StackRefs::imagesCommand($keys),
            'route' => ($stack->getConfig()['route'] ?? null) !== null, 'ready' => $inspected !== null && ($inspected['violations'] ?? []) === [] && $compose !== null && $stack->getKeyPublic() !== null,
        ];
    }

    /** @return array<string, mixed> */
    public function revisionList(Stack $stack, array $revisions, array $targets): array
    {
        $ids = array_map(static fn (StackRevision $r): string => $r->getId(), $targets);

        return ['items' => array_map(static fn (StackRevision $r): array => $r->toArray() + ['rollbackTarget' => in_array($r->getId(), $ids, true), 'current' => $r->getId() === $stack->getCurrentRevisionId()], $revisions)];
    }

    /** @param array<string, mixed> $config @return array<string, mixed> */
    private function wireConfig(array $config): array
    {
        return [
            'services' => (object) $config['services'], 'volumes' => (object) $config['volumes'], 'route' => $config['route'],
            'egress' => array_values($config['egress']), 'buildHosts' => array_values($config['buildHosts']),
        ];
    }

    /** @param array<string, mixed> $i @return array<string, mixed> */
    private function inspection(Stack $stack, array $i): array
    {
        $compose = $i['compose'] ?? null;
        $services = [];
        foreach (StackModel::services($compose) as $s) {
            $services[] = [
                'name' => (string) $s['name'], 'image' => $s['image'] ?? null, 'build' => isset($s['build']),
                'ports' => StackModel::ports($s), 'webPort' => (int) ($s['webPort'] ?? 0) ?: null, 'volumes' => array_values(array_map(static fn (array $m): string => (string) $m['volume'], $s['mounts'] ?? [])),
                'dependsOn' => array_values(array_map(static fn (array $d): string => (string) $d['service'], $s['dependsOn'] ?? [])),
                'hasHealthcheck' => isset($s['healthcheck']) || isset($s['health']),
            ];
        }
        $required = StackModel::required($compose);
        $have = [];
        foreach ($this->variables->list($stack) as $v) {
            $have[$v['service'].'.'.$v['name']] = true;
        }

        return [
            'ref' => $i['ref'] ?? null, 'commit' => $i['commit'] ?? '', 'composeSha256' => $i['composeSha256'] ?? '', 'at' => $i['at'] ?? null,
            'services' => $services,
            'volumes' => array_map(static fn (string $n, array $v): array => ['name' => $n] + $v, array_keys(StackModel::volumes($compose)), array_values(StackModel::volumes($compose))),
            'images' => array_values(array_map(static fn (array $im): array => ['service' => (string) ($im['service'] ?? ''), 'ref' => (string) ($im['ref'] ?? ''), 'digest' => (string) ($im['digest'] ?? ''), 'approved' => (bool) ($im['approved'] ?? false), 'key' => self::imageKey($im)], array_filter($i['images'] ?? [], 'is_array'))),
            'builds' => array_values($i['builds'] ?? []), 'warnings' => array_values($i['warnings'] ?? []), 'violations' => array_values($i['violations'] ?? []),
            'ignored' => array_values($compose['ignored'] ?? []),
            'required' => array_map(static fn (array $r): array => $r + ['set' => isset($have[$r['service'].'.'.$r['name']])], $required),
        ];
    }

    /** `registry/name@sha256:…`, the key of the server's list of approved images (nexusd normalises Docker Hub names itself) */
    private static function imageKey(array $image): string
    {
        $ref = (string) ($image['ref'] ?? '');
        $name = preg_replace('/(@sha256:[0-9a-f]{64})$/', '', $ref) ?? $ref;
        $name = preg_replace('/:[A-Za-z0-9._-]+$/', '', $name) ?? $name; // the tag does not count, the digest does

        return $name.'@'.($image['digest'] ?? '');
    }
}
