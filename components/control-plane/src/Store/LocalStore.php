<?php

declare(strict_types=1);

namespace App\Store;

use App\Api\Body;
use App\Api\ProblemException;
use App\Entity\ExtensionInstallation;
use App\Entity\StoreItem;
use App\Entity\StoreItemVersion;
use App\Entity\Subscription;
use App\Entity\User;
use App\Hosting\Runtime\BinarySpec;
use App\Security\Capabilities;
use App\Security\Visibility;
use App\Store\Image\ImageRegistries;
use App\Store\Image\ImageSpec;
use App\Store\Stack\StackSpec;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The Store entries of the operator (ADR-0018): validation of the content, the versioning rules, and the views (admin and customer).
 *
 * Versions: the working copy (`headVersion`) is changed in place as long as it is not sealed; publishing seals it. A change of
 * code-relevant fields to a sealed head creates the next version. Text fields never create one.
 */
final readonly class LocalStore
{
    public const CATEGORIES = ['cms', 'files', 'automation', 'monitoring', 'analytics', 'security', 'development', 'integration', 'other'];
    private const INPUT_TYPES = ['text', 'password', 'number', 'bool', 'select'];
    private const SOURCES = ['script', 'compose', 'npm', 'apt', 'binary', 'image'];
    private const RESERVED_ENV = ['PATH', 'HOME', 'IFS', 'ENV', 'BASH_ENV', 'SHELL', 'USER', 'LOGNAME', 'PWD', 'OLDPWD', 'SHELLOPTS', 'PS4', 'CDPATH', 'GLOBIGNORE', 'LANG', 'LC_ALL'];
    private const CODE_FIELDS = ['source', 'inputs', 'permissions', 'egress', 'resources', 'scripts', 'timeoutSeconds', 'stack', 'ports'];
    private const INPUT_TO_CATALOG = ['text' => 'string', 'password' => 'secret', 'number' => 'int', 'bool' => 'bool', 'select' => 'select'];

    public function __construct(private EntityManagerInterface $em, private ScriptChecker $checker, private StoreEntitlements $entitlements, private ImageRegistries $registries)
    {
    }

    // ───────── validation ─────────

    /**
     * Code-relevant fields present in the body, validated and normalized.
     *
     * @return array<string, mixed> only the keys that were sent
     */
    public function parseContent(Body $b): array
    {
        $out = [];
        $b->has('source') && $out['source'] = $this->source($b->object('source'));
        $b->has('inputs') && $out['inputs'] = $this->inputs($b->optionalList('inputs', 0, 40) ?? []);
        $b->has('permissions') && $out['permissions'] = $this->permissions($b->optionalList('permissions', 0, 100) ?? []);
        $b->has('egress') && $out['egress'] = $this->egress($b->optionalList('egress', 0, 100) ?? []);
        $b->has('resources') && $out['resources'] = $this->resources($b->object('resources'));
        $b->has('scripts') && $out['scripts'] = $this->scripts($b->object('scripts'));
        $b->has('timeoutSeconds') && $out['timeoutSeconds'] = $b->int('timeoutSeconds', 1, 1800);
        $b->has('stack') && $out['stack'] = StackSpec::parse($b->optionalObject('stack'));
        $b->has('ports') && $out['ports'] = $this->ports($b->optionalList('ports', 0, 10) ?? []);
        // an image service's exact egress hosts are part of the entry's network rights too: publishing shows them as added egress
        ($out['source']['type'] ?? '') === 'image' && $out['egress'] = $out['source']['network']['egress'];

        return $out;
    }

    /** Changes onto a content: top-level fields are replaced, `scripts` per phase (a phase set to null is removed). @param array<string, mixed> $content @param array<string, mixed> $changes @return array<string, mixed> */
    public static function merge(array $content, array $changes): array
    {
        isset($changes['scripts']) && $changes['scripts'] = array_replace($content['scripts'] ?? [], $changes['scripts']);

        return array_replace($content, $changes);
    }

    /** @return array<string, mixed> */
    public static function defaults(): array
    {
        return [
            'source' => ['type' => 'script'], 'inputs' => [], 'permissions' => [], 'egress' => [], 'resources' => ['memoryMB' => 0, 'diskGB' => 0, 'cpu' => 0],
            'scripts' => ['install' => null, 'update' => null, 'uninstall' => null, 'healthcheck' => null], 'timeoutSeconds' => 300,
        ];
    }

    /** @param array<string, mixed> $source @return array<string, mixed> */
    private function source(array $source): array
    {
        $type = $source['type'] ?? null;
        in_array($type, self::SOURCES, true) || throw ProblemException::invalid('source.type', 'one of: '.implode(', ', self::SOURCES));
        $text = static fn (string $key, int $max = 300): string => is_string($source[$key] ?? null) && $source[$key] !== '' && strlen($source[$key]) <= $max ? $source[$key] : throw ProblemException::invalid('source.'.$key, 'text');
        switch ($type) {
            case 'image':
                return ImageSpec::parse($source, $this->registries);
            case 'npm':
                preg_match('/^sha512-[A-Za-z0-9+\/=]+$/', $text('integrity')) === 1 || throw ProblemException::invalid('source.integrity', 'sha512-…');

                return ['type' => 'npm', 'package' => $text('package', 214), 'version' => $text('version', 80), 'integrity' => $source['integrity']] + (isset($source['registry']) ? ['registry' => $text('registry', 40)] : []);
            case 'apt':
                preg_match('/^[0-9]{8}T[0-9]{6}Z$/', $text('snapshot')) === 1 || throw ProblemException::invalid('source.snapshot', 'YYYYMMDDTHHMMSSZ');

                return ['type' => 'apt', 'package' => $text('package', 100), 'version' => $text('version', 80), 'snapshot' => $source['snapshot'], 'sha256' => $text('sha256', 64)] + (isset($source['suite']) ? ['suite' => $text('suite', 40)] : []);
            case 'binary':
                // a prebuilt release program (runtime binary): no script runs, nexusd downloads, verifies and supervises it
                $health = isset($source['healthPath']) ? $text('healthPath', 200) : '/';
                $health[0] === '/' && preg_match('/[\s\x00-\x1f]/', $health) !== 1 || throw ProblemException::invalid('source.healthPath', 'path starting with /');
                is_int($source['port'] ?? null) && $source['port'] >= 1 && $source['port'] <= 65535 || throw ProblemException::invalid('source.port', '1..65535');
                is_bool($source['exclusiveVolume'] ?? true) || throw ProblemException::invalid('source.exclusiveVolume', 'bool');

                return ['type' => 'binary'] + BinarySpec::parse($source, 'source') + ['port' => $source['port'], 'healthPath' => $health, 'exclusiveVolume' => $source['exclusiveVolume'] ?? true];
            case 'compose':
                preg_match('/^sha256:[0-9a-f]{64}$/', $text('digest')) === 1 || throw ProblemException::invalid('source.digest', 'sha256:…');
                $images = [];
                foreach (is_array($source['images'] ?? null) ? $source['images'] : [] as $i => $image) {
                    is_array($image) && is_string($image['name'] ?? null) && preg_match('/^sha256:[0-9a-f]{64}$/', (string) ($image['digest'] ?? '')) === 1 || throw ProblemException::invalid("source.images.{$i}", 'name and digest');
                    $images[] = ['name' => $image['name'], 'digest' => $image['digest']];
                }
                $images !== [] || throw ProblemException::invalid('source.images', 'at least one image with digest');

                return ['type' => 'compose', 'digest' => $source['digest'], 'images' => $images];
            default:
                $out = ['type' => 'script'];
                if (isset($source['git'])) {
                    $git = is_array($source['git']) ? $source['git'] : [];
                    is_string($git['url'] ?? null) && str_starts_with($git['url'], 'https://') && strlen($git['url']) <= 500 || throw ProblemException::invalid('source.git.url', 'https URL');
                    is_string($git['ref'] ?? null) && preg_match('/^[A-Za-z0-9._\/-]{1,100}$/', $git['ref']) === 1 || throw ProblemException::invalid('source.git.ref', 'tag, branch or commit');
                    $out['git'] = ['url' => $git['url'], 'ref' => $git['ref']];
                }
                if (isset($source['image'])) {
                    $image = is_array($source['image']) ? $source['image'] : [];
                    is_string($image['name'] ?? null) && preg_match('/^[a-z0-9][a-z0-9._\/:-]{0,200}$/', $image['name']) === 1 || throw ProblemException::invalid('source.image.name', 'image name');
                    is_string($image['digest'] ?? null) && preg_match('/^sha256:[0-9a-f]{64}$/', $image['digest']) === 1 || throw ProblemException::invalid('source.image.digest', 'sha256:…');
                    $out['image'] = ['name' => $image['name'], 'digest' => $image['digest']];
                }

                return $out;
        }
    }

    /** @param list<mixed> $list @return list<array<string, mixed>> */
    private function inputs(array $list): array
    {
        $out = [];
        $seen = [];
        foreach ($list as $i => $field) {
            is_array($field) || throw ProblemException::invalid("inputs.{$i}", 'object');
            $key = $field['key'] ?? null;
            is_string($key) && preg_match('/^[A-Z][A-Z0-9_]{0,63}$/', $key) === 1 && !in_array($key, self::RESERVED_ENV, true) && !str_starts_with($key, 'LD_') && !str_starts_with($key, 'NEXUS_')
                || throw ProblemException::invalid("inputs.{$i}.key", 'environment variable name, upper case');
            isset($seen[$key]) && throw ProblemException::invalid("inputs.{$i}.key", 'unique');
            $key === 'DATABASE_URL' && throw ProblemException::invalid("inputs.{$i}.key", 'not DATABASE_URL: the connection string is built by the control plane (stack.requires), never typed');
            $seen[$key] = true;
            $type = $field['type'] ?? null;
            in_array($type, self::INPUT_TYPES, true) || throw ProblemException::invalid("inputs.{$i}.type", 'one of: '.implode(', ', self::INPUT_TYPES));
            $text = static fn (string $k, int $max, bool $required = false): ?string => match (true) {
                !isset($field[$k]) || $field[$k] === '' => $required ? throw ProblemException::invalid("inputs.{$i}.{$k}", 'required') : null,
                is_string($field[$k]) && mb_strlen($field[$k]) <= $max => $field[$k],
                default => throw ProblemException::invalid("inputs.{$i}.{$k}", "text up to {$max} characters"),
            };
            $options = [];
            if ($type === 'select') {
                foreach (is_array($field['options'] ?? null) ? $field['options'] : [] as $option) {
                    is_string($option) && $option !== '' && strlen($option) <= 100 || throw ProblemException::invalid("inputs.{$i}.options", 'list of texts');
                    $options[] = $option;
                }
                $options !== [] || throw ProblemException::invalid("inputs.{$i}.options", 'at least one option');
            }
            $default = $field['default'] ?? null;
            is_scalar($default) || $default === null || throw ProblemException::invalid("inputs.{$i}.default", 'scalar');
            ($type === 'password' && $default !== null) && throw ProblemException::invalid("inputs.{$i}.default", 'no default for a password');
            $hidden = ($field['hidden'] ?? false) === true;
            $hidden && $default === null && throw ProblemException::invalid("inputs.{$i}.hidden", 'a default value for a hidden input');
            $links = self::links($field['links'] ?? null, $i);
            $out[] = [
                'key' => $key, 'type' => $type, 'label' => $text('label', 120, true), 'hint' => $text('hint', 200), 'help' => $text('help', 1000), 'example' => $text('example', 200),
                'required' => ($field['required'] ?? false) === true, 'default' => $default,
            ] + ($type === 'select' ? ['options' => $options] : []) + ($hidden ? ['hidden' => true] : []) + ($links === [] ? [] : ['links' => $links]);
        }

        return $out;
    }

    /**
     * Help links of an input: at most 5, `https` only (no `javascript:`, `http:`, credentials in the URL), label up to 80 characters.
     *
     * @return list<array{label: string, url: string}>
     */
    private static function links(mixed $links, int|string $i): array
    {
        $links === null && $links = [];
        is_array($links) && array_is_list($links) && count($links) <= 5 || throw ProblemException::invalid("inputs.{$i}.links", 'list of up to 5 links');
        $out = [];
        foreach ($links as $n => $link) {
            $label = is_array($link) ? ($link['label'] ?? null) : null;
            $url = is_array($link) ? ($link['url'] ?? null) : null;
            is_string($label) && trim($label) !== '' && mb_strlen($label) <= 80 || throw ProblemException::invalid("inputs.{$i}.links.{$n}.label", 'text up to 80 characters');
            $parts = is_string($url) ? parse_url($url) : false;
            is_string($url) && strlen($url) <= 500 && str_starts_with($url, 'https://') && preg_match('/[\s\x00-\x1f<>"\\\\]/', $url) !== 1
                && is_array($parts) && ($parts['scheme'] ?? '') === 'https' && ($parts['host'] ?? '') !== '' && !isset($parts['user']) && !isset($parts['pass'])
                || throw ProblemException::invalid("inputs.{$i}.links.{$n}.url", 'https URL');
            $out[] = ['label' => $label, 'url' => $url];
        }

        return $out;
    }

    /** @param list<mixed> $list @return list<string> */
    private function permissions(array $list): array
    {
        $out = [];
        foreach ($list as $permission) {
            is_string($permission) && Capabilities::exists($permission) && !in_array($permission, Capabilities::META, true) || throw ProblemException::invalid('permissions', 'known capabilities');
            $out[] = $permission;
        }
        sort($out);

        return array_values(array_unique($out));
    }

    /** @param list<mixed> $list @return list<string> */
    private function egress(array $list): array
    {
        $out = [];
        foreach ($list as $entry) {
            is_string($entry) || throw ProblemException::invalid('egress', 'list of host:port');
            $problem = ScriptChecker::egressProblem($entry);
            $problem === null || throw new ProblemException(422, 'storeitem.script_invalid', ['phase' => '', 'rule' => $problem, 'entry' => $entry]);
            $out[] = $entry;
        }
        sort($out);

        return array_values(array_unique($out));
    }

    /**
     * Public ports the template asks for at install (`ports[]`: `name`, `protocol`, `targetPort`, `preferredPublicPort?`): requested within the limits of the
     * subscription, never forced (see `ServicePorts::requestAll`). At most 10.
     *
     * @param list<mixed> $list
     *
     * @return list<array{name: string, protocol: string, targetPort: int, preferredPublicPort?: int}>
     */
    private function ports(array $list): array
    {
        $out = [];
        foreach ($list as $i => $entry) {
            is_array($entry) && is_string($entry['name'] ?? null) && $entry['name'] !== '' && strlen($entry['name']) <= 60 || throw ProblemException::invalid("ports.{$i}.name", 'text of 1 to 60 characters');
            in_array($entry['protocol'] ?? null, \App\Hosting\Ports\ServicePorts::PROTOCOLS, true) || throw ProblemException::invalid("ports.{$i}.protocol", 'tcp or udp');
            is_int($entry['targetPort'] ?? null) && $entry['targetPort'] >= 1 && $entry['targetPort'] <= 65535 || throw ProblemException::invalid("ports.{$i}.targetPort", '1 to 65535');
            $port = ['name' => $entry['name'], 'protocol' => $entry['protocol'], 'targetPort' => $entry['targetPort']];
            if (isset($entry['preferredPublicPort'])) {
                is_int($entry['preferredPublicPort']) && $entry['preferredPublicPort'] >= 1024 && $entry['preferredPublicPort'] <= 65535 || throw ProblemException::invalid("ports.{$i}.preferredPublicPort", '1024 to 65535');
                $port['preferredPublicPort'] = $entry['preferredPublicPort'];
            }
            $out[] = $port;
        }

        return $out;
    }

    /** @param array<string, mixed> $r @return array{memoryMB: int, diskGB: int, cpu: float|int} */
    private function resources(array $r): array
    {
        $int = static fn (string $k, int $max): int => is_int($r[$k] ?? 0) && $r[$k] >= 0 && ($r[$k] ?? 0) <= $max ? ($r[$k] ?? 0) : throw ProblemException::invalid("resources.{$k}", "0..{$max}");

        $cpu = $r['cpu'] ?? 0;

        return ['memoryMB' => $int('memoryMB', 65536), 'diskGB' => $int('diskGB', 4096), 'cpu' => is_numeric($cpu) && $cpu >= 0 && $cpu <= 64 ? $cpu + 0 : throw ProblemException::invalid('resources.cpu', '0..64')];
    }

    /** @param array<string, mixed> $s @return array<string, string|null> */
    private function scripts(array $s): array
    {
        $out = [];
        foreach ($s as $phase => $text) {
            in_array($phase, ScriptChecker::PHASES, true) || throw ProblemException::invalid('scripts.'.$phase, 'install, update, uninstall or healthcheck');
            $text === null || is_string($text) || throw ProblemException::invalid('scripts.'.$phase, 'text');
            $out[$phase] = $text === null || trim($text) === '' ? null : str_replace("\r\n", "\n", $text);
        }

        return $out;
    }

    /** @return array{mode: string, planIds: list<string>} */
    public function parseVisibility(Body $b): array
    {
        $v = $b->object('visibility');
        $mode = $v['mode'] ?? null;
        in_array($mode, StoreItem::VISIBILITY, true) || throw ProblemException::invalid('visibility.mode', 'one of: '.implode(', ', StoreItem::VISIBILITY));
        $plans = array_values(array_unique(array_map(static fn ($p) => is_string($p) && $p !== '' ? $p : throw ProblemException::invalid('visibility.planIds', 'plan ids'), is_array($v['planIds'] ?? null) ? $v['planIds'] : [])));
        $mode === 'plans' && $plans === [] && throw ProblemException::invalid('visibility.planIds', 'at least one plan');

        return ['mode' => $mode, 'planIds' => $mode === 'plans' ? $plans : []];
    }

    public function parseKind(Body $b, ?string $current = null): string
    {
        if (!$b->has('kind')) {
            return $current ?? 'extension';
        }
        $kind = $b->string('kind');
        in_array($kind, StoreItem::KINDS, true) || throw ProblemException::invalid('kind', 'one of: '.implode(', ', StoreItem::KINDS));

        return $kind;
    }

    /** @param array<string, mixed> $content */
    public function assertKindWithContent(string $kind, array $content): void
    {
        ($kind !== 'template' || in_array($content['source']['type'] ?? '', ['script', 'binary', 'image'], true)) || throw ProblemException::invalid('source.type', 'script, binary or image required for a template');
        if (($content['source']['type'] ?? '') === 'image') {
            // an image service runs the image as it is: no script, no stack (a database or website next to it is a separate service), env only from declared inputs
            $kind === 'template' || throw ProblemException::invalid('source.type', 'image only for a template');
            array_filter($content['scripts'] ?? []) === [] || throw ProblemException::invalid('scripts', 'none for source image');
            ($content['stack'] ?? null) === null || throw ProblemException::invalid('stack', 'none for source image');
            $keys = array_column($content['inputs'] ?? [], 'key');
            foreach ($content['source']['env'] as $name => $def) {
                !isset($def['input']) || in_array($def['input'], $keys, true) || throw ProblemException::invalid('source.env.'.$name.'.input', 'key of an input of the template');
            }
        }
        ($kind === 'template' || ($content['stack'] ?? null) === null) || throw ProblemException::invalid('stack', 'only for a template');
        if (($app = ($content['stack'] ?? null)['app'] ?? null) !== null) {
            // the Node.js service of a stack is built in the cell by the template's own install script: source script, install required
            ($content['source']['type'] ?? '') === 'script' || throw ProblemException::invalid('stack.app', 'only for source script');
            isset($content['scripts']['install']) || throw ProblemException::invalid('scripts.install', 'required for stack.app');
        }
        if (($content['source']['type'] ?? '') === 'binary') {
            // a program has no script of its own; scripts are allowed only to build the website of its stack (Lodestone dashboard): they run in the website cell
            // before the program is deployed. A database cannot be linked (the program gets no connection string).
            $scripts = array_filter($content['scripts'] ?? []);
            $website = ($content['stack'] ?? null)['website'] ?? null;
            ($content['stack']['requires'] ?? []) === [] || throw ProblemException::invalid('stack.requires', 'empty for source binary');
            $scripts === [] || $website !== null || throw ProblemException::invalid('scripts', 'only with stack.website for source binary');
            $website === null || isset($scripts['install']) || throw ProblemException::invalid('scripts.install', 'required for a stack website of source binary');
        }
    }

    /** Image services are curated by operators only (ADR-0028, phase 1): a definition with source `image` is refused for anybody else, whatever role a path might allow. @param array<string, mixed> $content */
    public function assertImageOperator(User $user, array $content): void
    {
        ($content['source']['type'] ?? '') === 'image' && !$user->isOperator() && throw new ProblemException(403, 'image.operator_only');
    }

    /** Publishing checks the image source again (the registry allowlist may have changed since it was saved). @param array<string, mixed> $content */
    public function assertPublishable(array $content): void
    {
        if (($content['source']['type'] ?? '') === 'image') {
            ImageSpec::parse($content['source'], $this->registries);
        }
    }

    /** Errors block (422 `storeitem.script_invalid`), warnings are returned. @param array<string, mixed> $content @return list<array<string, mixed>> */
    public function assertValid(array $content): array
    {
        $clash = array_intersect(StackSpec::writtenKeys($content['stack'] ?? null), array_column($content['inputs'], 'key'));
        $clash === [] || throw ProblemException::invalid('stack', 'variables that are not inputs of the entry ('.implode(', ', $clash).')');
        $findings = $this->checker->check($content['scripts'], $content['egress']);
        foreach ($findings as $f) {
            $f['severity'] === 'error' && throw new ProblemException(422, 'storeitem.script_invalid', ['phase' => $f['phase'] ?? '', 'rule' => $f['rule']] + $f['params']);
        }

        return $findings;
    }

    // ───────── versions ─────────

    public function entity(string $id): ?StoreItem
    {
        return $this->em->find(StoreItem::class, $id);
    }

    public function find(string $id): StoreItem
    {
        return $this->em->find(StoreItem::class, $id) ?? throw ProblemException::notFound('storeitem.not_found');
    }

    public function version(StoreItem|string $item, string $version): StoreItemVersion
    {
        return $this->em->getRepository(StoreItemVersion::class)->findOneBy(['itemId' => $item instanceof StoreItem ? $item->getId() : $item, 'version' => $version]) ?? throw ProblemException::notFound('storeitem.not_found');
    }

    public function head(StoreItem $item): StoreItemVersion
    {
        return $this->version($item, $item->getHeadVersion());
    }

    /** @return list<StoreItemVersion> oldest first */
    public function versions(StoreItem|string $item): array
    {
        return $this->em->getRepository(StoreItemVersion::class)->findBy(['itemId' => $item instanceof StoreItem ? $item->getId() : $item], ['createdAt' => 'ASC', 'id' => 'ASC']);
    }

    /**
     * Applies code changes to the working copy.
     *
     * @param array<string, mixed> $changes validated code fields (`parseContent`)
     *
     * @return bool true if a new version was created
     */
    public function applyContent(StoreItem $item, array $changes, ?string $changelog, bool $hasChangelog, ?string $requestedVersion, User|string $by): bool
    {
        $head = $this->head($item);
        $content = self::merge($head->getContent(), $changes);
        $changed = $content !== $head->getContent();
        if (!$changed && !($hasChangelog && !$head->isSealed())) {
            return false;
        }
        if (!$head->isSealed()) {
            $head->change($content, $hasChangelog ? $changelog : $head->getChangelog());

            return false;
        }
        if (!$changed) {
            return false;
        }
        $next = $requestedVersion ?? $this->nextVersion($item);
        preg_match('/^[0-9]+\.[0-9]+\.[0-9]+$/', $next) === 1 || throw ProblemException::invalid('version', 'x.y.z');
        $this->em->getRepository(StoreItemVersion::class)->findOneBy(['itemId' => $item->getId(), 'version' => $next]) === null || throw ProblemException::conflict('storeitem.version_immutable');
        $this->em->persist(new StoreItemVersion($item->getId(), $next, $content, $hasChangelog ? $changelog : null, $by instanceof User ? $by->getEmail() : $by));
        $item->setHeadVersion($next);

        return true;
    }

    private function nextVersion(StoreItem $item): string
    {
        $highest = [1, 0, -1];
        foreach ($this->versions($item) as $v) {
            $parts = array_map('intval', explode('.', $v->getVersion()));
            $parts > $highest && $highest = $parts;
        }

        return sprintf('%d.%d.%d', $highest[0], $highest[1], $highest[2] + 1);
    }

    // ───────── counts and installations ─────────

    public function installationCount(string $itemId, ?string $version = null): int
    {
        $criteria = ['storeItemId' => $itemId] + ($version === null ? [] : ['version' => $version]);

        return $this->em->getRepository(ExtensionInstallation::class)->count($criteria);
    }

    // ───────── views ─────────

    /** @param list<string> $permissions @return array<string, mixed> `StoreItemAdmin` */
    public function adminView(StoreItem $item, array $permissions): array
    {
        return [
            'id' => $item->getId(), 'kind' => $item->getKind(), 'name' => $item->getName(), 'description' => $item->getDescription(), 'icon' => $item->getIcon(),
            'category' => $item->getCategory(), 'trust' => 'local', 'status' => $item->getStatus(), 'visibility' => $item->getVisibility(), 'pricing' => $this->entitlements->adminView($item),
            'headVersion' => $item->getHeadVersion(), 'publishedVersion' => $item->getPublishedVersion(), 'versions' => count($this->versions($item)),
            'installations' => $this->installationCount($item->getId()), 'createdAt' => $item->getCreatedAt()->format('Y-m-d\TH:i:s\Z'),
            'updatedAt' => $item->getUpdatedAt()->format('Y-m-d\TH:i:s\Z'), 'createdBy' => $item->getCreatedBy(), 'permissions' => $permissions,
        ];
    }

    /** @return array<string, mixed> `StoreItemVersionSummary` */
    public function versionSummary(StoreItemVersion $v): array
    {
        $c = $v->getContent();

        return [
            'version' => $v->getVersion(), 'digest' => $v->getDigest(), 'sealed' => $v->isSealed(), 'changelog' => $v->getChangelog(),
            'createdAt' => $v->getCreatedAt()->format('Y-m-d\TH:i:s\Z'), 'createdBy' => $v->getCreatedBy(),
            'publishedAt' => $v->getPublishedAt()?->format('Y-m-d\TH:i:s\Z'), 'installations' => $this->installationCount($v->getItemId(), $v->getVersion()),
            'hasScripts' => array_filter($c['scripts']) !== [], 'permissions' => $c['permissions'], 'egress' => $c['egress'],
        ];
    }

    /** @return array<string, mixed> `StoreItemVersion` */
    public function versionView(StoreItemVersion $v): array
    {
        $c = $v->getContent();

        return $this->versionSummary($v) + [
            'source' => $c['source'], 'inputs' => $c['inputs'], 'resources' => $c['resources'], 'scripts' => $c['scripts'], 'timeoutSeconds' => $c['timeoutSeconds'], 'runAs' => 'project', 'stack' => $c['stack'] ?? null, 'ports' => $c['ports'] ?? [],
            'scriptSha256' => (object) array_map(static fn (string $s) => hash('sha256', $s), array_filter($c['scripts'], static fn (?string $s) => $s !== null)),
        ];
    }

    /** The entry as the customer Store shows it (the shape of `Store::all()` items, with `releases` of the published versions) @return array<string, mixed>|null */
    public function catalogItem(StoreItem $item, ?User $user = null): ?array
    {
        if ($item->getPublishedVersion() === null) {
            return null;
        }
        $releases = [];
        foreach ($this->versions($item) as $v) {
            if ($v->isSealed()) {
                $c = $v->getContent();
                $releases[] = ['version' => $v->getVersion(), 'digest' => $v->getDigest(), 'permissions' => $c['permissions'], 'egress' => $c['egress']];
            }
        }
        $latest = $this->version($item, $item->getPublishedVersion());
        $c = $latest->getContent();
        $base = [
            'id' => $item->getId(), 'kind' => $item->getKind(), 'name' => $item->getName(), 'category' => $item->getCategory(), 'descriptionKey' => 'store.local.description',
            'description' => $item->getDescription(), 'version' => $latest->getVersion(), 'icon' => $item->getIcon(), 'trust' => 'local', 'publisher' => null, 'channel' => 'stable',
            'digest' => $latest->getDigest(), 'minResources' => ['memoryMB' => ($c['source']['resources'] ?? $c['resources'])['memoryMB'], 'diskGB' => ($c['source']['resources'] ?? $c['resources'])['diskGB']],
            'source' => $c['source'], 'local' => ['status' => $item->getStatus(), 'visibility' => $item->getVisibility()], 'releases' => $releases,
            'pricing' => $this->entitlements->listing($item, $user),
        ];
        if ($item->getKind() === 'template') {
            return $base + [
                'inputs' => $this->catalogInputs($c['inputs']), 'databases' => 0, 'manifest' => null, 'port' => match ($c['source']['type'] ?? '') { 'binary' => $c['source']['port'], 'image' => ImageSpec::routePort($c['source']), default => null }, 'stack' => $c['stack'] ?? null,
            ];
        }
        $hex = substr($latest->getDigest(), 7);

        return $base + [
            'inputs' => $c['inputs'],
            'manifest' => [
                'id' => $item->getId(), 'name' => $item->getName(), 'version' => $latest->getVersion(), 'class' => 'connector', 'publisher' => 'local',
                'source' => ['repository' => 'local:'.$item->getId(), 'commit' => substr($hex, 0, 40)], 'license' => 'proprietary', 'digest' => $latest->getDigest(),
                'compatibility' => ['opennexus' => '>=1.0 <2.0', 'api' => 'v1'], 'permissions' => $c['permissions'], 'network' => ['egress' => $c['egress']],
                'resources' => ['memory_mb' => $c['resources']['memoryMB'], 'cpu' => $c['resources']['cpu']], 'trust' => 'local', 'channel' => 'stable', 'support' => 'maintained',
            ],
        ];
    }

    /** @param list<array<string, mixed>> $inputs @return list<array<string, mixed>> */
    private function catalogInputs(array $inputs): array
    {
        $out = [];
        foreach ($inputs as $field) {
            $type = self::INPUT_TO_CATALOG[$field['type']] ?? throw new \LogicException('unknown input type');
            $out[] = ['key' => $field['key'], 'type' => $type, 'required' => $field['required'], 'default' => $field['default']]
                + ($type === 'select' ? ['options' => $field['options']] : [])
                + ['label' => $field['label'], 'hint' => $field['hint'] ?? null, 'help' => $field['help'] ?? null, 'example' => $field['example'] ?? null, 'hidden' => ($field['hidden'] ?? false) === true]
                + (($field['links'] ?? []) === [] ? [] : ['links' => $field['links']]);
        }

        return $out;
    }

    /** @return list<array<string, mixed>> published and enabled entries visible to the user (catalog shape) */
    public function catalogFor(User $user): array
    {
        $items = [];
        foreach ($this->em->getRepository(StoreItem::class)->findBy(['status' => 'published'], ['name' => 'ASC']) as $item) {
            $this->visibleTo($item, $user) && ($shape = $this->catalogItem($item, $user)) !== null && $items[] = $shape;
        }

        return $items;
    }

    public function visibleTo(StoreItem $item, User $user): bool
    {
        $visibility = $item->getVisibility();
        if ($user->operatorCan('store.read')) {
            return true;
        }

        return match ($visibility['mode']) {
            'all' => true,
            'plans' => array_intersect($visibility['planIds'], $this->planIdsOf($user)) !== [],
            default => false,
        };
    }

    /** Whether a subscription's plan may install the entry (a project of this subscription). */
    public function installableFor(StoreItem $item, Subscription $subscription, User $user): bool
    {
        $visibility = $item->getVisibility();

        return match (true) {
            $user->operatorCan('store.read') => true,
            $visibility['mode'] === 'all' => true,
            $visibility['mode'] === 'plans' => in_array($subscription->getPlan()->getId(), $visibility['planIds'], true),
            default => false,
        };
    }

    /** @return list<string> */
    private function planIdsOf(User $user): array
    {
        $qb = $this->em->createQueryBuilder()->select('DISTINCT IDENTITY(s.plan) AS plan')->from(Subscription::class, 's');
        Visibility::subscriptions($qb, 's', $user);

        return array_map(static fn (array $row) => (string) $row['plan'], $qb->getQuery()->getArrayResult());
    }
}
