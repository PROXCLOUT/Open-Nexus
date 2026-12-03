<?php

declare(strict_types=1);

namespace App\Store;

use App\Api\Body;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\StoreItem;
use App\Entity\StoreItemVersion;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Export and import of store templates as a one-file bundle (`opennexus-store-item`, format version 1).
 *
 * The bundle carries only portable content: name, texts, icon, kind, inputs (never default values of password inputs), stack,
 * source, permissions, egress, resources and the four scripts. Visibility, prices, entitlements, installations, ratings and audit
 * data are bound to the installation and are never exported. An import always lands in the draft (head) of a local item and goes
 * through the same validation as a normal edit; it never publishes.
 */
final readonly class StoreBundle
{
    public const FORMAT = 'opennexus-store-item';
    public const FORMAT_VERSION = 1;
    public const MAX_BYTES = 2 * 1024 * 1024;
    private const ID_PATTERN = '/^local\.[a-z0-9][a-z0-9-]{1,60}$/';
    private const CONTENT_KEYS = ['source', 'inputs', 'permissions', 'egress', 'resources', 'scripts', 'timeoutSeconds', 'stack', 'ports'];

    public function __construct(private LocalStore $local, private EntityManagerInterface $em, private Audit $audit)
    {
    }

    // ───────── export ─────────

    /**
     * @param string $which `head`, `published` or a version number
     *
     * @return array<string, mixed> the bundle
     */
    public function export(StoreItem $item, string $which = 'head'): array
    {
        $version = match ($which) {
            'head' => $this->local->head($item),
            'published' => $item->getPublishedVersion() === null ? throw ProblemException::conflict('storeitem.invalid_state', ['status' => 'not_published']) : $this->local->version($item, $item->getPublishedVersion()),
            default => $this->local->version($item, $which),
        };
        $content = $version->getContent();
        $inputs = array_map(static function (array $input): array {
            ($input['type'] ?? '') === 'password' && $input['default'] = null;

            return $input;
        }, $content['inputs'] ?? []);
        $portable = array_filter(['inputs' => $inputs] + array_intersect_key($content, array_flip(self::CONTENT_KEYS)), static fn ($v) => $v !== null);

        return [
            'format' => self::FORMAT,
            'formatVersion' => self::FORMAT_VERSION,
            'exportedAt' => gmdate('Y-m-d\TH:i:s\Z'),
            'source' => ['id' => $item->getId(), 'version' => $version->getVersion()],
            'item' => [
                'name' => $item->getName(), 'description' => $item->getDescription(), 'icon' => $item->getIcon(), 'category' => $item->getCategory(),
                'kind' => $item->getKind(), 'changelog' => $version->getChangelog(),
            ] + $portable,
        ];
    }

    public static function fileName(array $bundle): string
    {
        return sprintf('%s-%s.opennexus-store.json', $bundle['source']['id'], $bundle['source']['version']);
    }

    // ───────── import ─────────

    /** @return array<string, mixed> the decoded bundle, structurally checked (content is validated on import) */
    public function decode(string $json): array
    {
        strlen($json) <= self::MAX_BYTES || throw new ProblemException(413, 'storeitem.bundle_too_large');
        $data = json_decode($json, true);
        is_array($data) && !array_is_list($data) || throw ProblemException::invalid('bundle', 'JSON object');

        return $this->check($data);
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    public function check(array $data): array
    {
        ($data['format'] ?? null) === self::FORMAT || throw ProblemException::invalid('format', self::FORMAT);
        ($data['formatVersion'] ?? null) === self::FORMAT_VERSION || throw ProblemException::invalid('formatVersion', (string) self::FORMAT_VERSION);
        is_array($data['item'] ?? null) && !array_is_list($data['item']) || throw ProblemException::invalid('item', 'object');
        $id = $data['source']['id'] ?? null;
        is_string($id) && preg_match(self::ID_PATTERN, $id) === 1 || throw ProblemException::invalid('source.id', 'local.<name>');
        $version = $data['source']['version'] ?? null;
        is_string($version) && preg_match('/^[0-9A-Za-z.+-]{1,40}$/', $version) === 1 || throw ProblemException::invalid('source.version', 'version');

        return $data;
    }

    /**
     * What an import would do, without changing anything.
     *
     * @param array<string, mixed> $bundle
     *
     * @return array<string, mixed>
     */
    public function preview(array $bundle, ?string $newId = null): array
    {
        $item = $bundle['item'];
        $id = $bundle['source']['id'];
        $existing = $this->local->entity($id);
        $this->validate($item, $existing?->getKind());
        $suggested = $newId === null ? null : $this->targetId($newId);

        return [
            'id' => $id, 'name' => is_string($item['name'] ?? null) ? $item['name'] : '', 'version' => $bundle['source']['version'], 'kind' => $item['kind'] ?? 'extension',
            'exists' => $existing !== null, 'builtIn' => $this->builtIn($id), 'existingName' => $existing?->getName(), 'publishedVersion' => $existing?->getPublishedVersion(),
            'newIdFree' => $suggested === null ? null : $this->free($suggested), 'hasScripts' => array_filter($item['scripts'] ?? []) !== [],
        ];
    }

    /**
     * Writes the bundle into the draft of the item. `update`: the existing item (id of the bundle or `$newId`); `new`: a new item with
     * visibility "operators only".
     *
     * @param array<string, mixed> $bundle
     *
     * @return array{item: StoreItem, created: bool, versionCreated: bool}
     */
    public function import(array $bundle, string $mode, ?string $newId, User|string $by): array
    {
        in_array($mode, ['update', 'new'], true) || throw ProblemException::invalid('mode', 'update or new');
        $id = $newId === null ? $bundle['source']['id'] : $this->targetId($newId);
        $this->builtIn($id) && throw ProblemException::conflict('storeitem.not_editable');
        $data = $bundle['item'];
        $actor = $by instanceof User ? $by->getEmail() : $by;
        if ($mode === 'new') {
            $this->free($id) || throw ProblemException::conflict('storeitem.id_exists');
            $item = $this->create($id, $data, $actor);
            $created = true;
            $versionCreated = false;
        } else {
            $item = $this->local->find($id);
            $versionCreated = $this->update($item, $data, $by);
            $created = false;
        }
        $this->em->flush();
        $this->audit->recordIds($actor, 'store.item.imported', $item->getId(), [
            'version' => $item->getHeadVersion(), 'mode' => $mode, 'source_id' => $bundle['source']['id'], 'source_version' => $bundle['source']['version'],
        ]);

        return ['item' => $item, 'created' => $created, 'versionCreated' => $versionCreated];
    }

    /** The target id from a bare name or a full `local.<name>` id. */
    public function targetId(string $id): string
    {
        $id = str_starts_with($id, 'local.') ? $id : 'local.'.$id;
        preg_match(self::ID_PATTERN, $id) === 1 || throw ProblemException::invalid('newId', 'lower case letters, digits and dashes (2-61)');

        return $id;
    }

    private function free(string $id): bool
    {
        return $this->local->entity($id) === null && !$this->builtIn($id);
    }

    private function builtIn(string $id): bool
    {
        return Store::find($id) !== null;
    }

    /**
     * The same checks as `PATCH /system/store/items/{id}` (create: `POST /system/store/items`).
     *
     * @param array<string, mixed> $data
     *
     * @return array{Body, array<string, mixed>, string}
     */
    private function validate(array $data, ?string $currentKind = null): array
    {
        $body = Body::of(array_diff_key($data, array_flip(['visibility', 'pricing', 'slug', 'version', 'id'])));
        $changes = $this->local->parseContent($body);
        $kind = $this->local->parseKind($body, $currentKind ?? 'extension');
        $this->local->assertKindWithContent($kind, LocalStore::merge(LocalStore::defaults(), $changes));
        $body->string('name', 1, 80);
        $body->optionalString('description', 0, 8000);
        $icon = $body->optionalString('icon', 0, 60);
        $icon === null || $icon === '' || preg_match('/^[a-z0-9][a-z0-9-]{0,59}$/', $icon) === 1 || throw ProblemException::invalid('icon', 'name of a Lucide icon');
        $category = $body->optionalString('category');
        $category === null || in_array($category, LocalStore::CATEGORIES, true) || throw ProblemException::invalid('category', 'one of: '.implode(', ', LocalStore::CATEGORIES));
        $this->local->assertValid(LocalStore::merge(LocalStore::defaults(), $changes));

        return [$body, $changes, $kind];
    }

    /** @param array<string, mixed> $data */
    private function create(string $id, array $data, string $actor): StoreItem
    {
        [$body, $changes, $kind] = $this->validate($data);
        $content = LocalStore::merge(LocalStore::defaults(), $changes);
        $icon = $body->optionalString('icon', 0, 60);
        $item = new StoreItem(substr($id, 6), $body->string('name', 1, 80), $body->optionalString('description', 0, 8000), $icon === '' ? null : $icon, $body->optionalString('category') ?? 'other',
            ['mode' => 'operators', 'planIds' => []], '1.0.0', $actor, $kind);
        $this->em->persist($item);
        $this->em->persist(new StoreItemVersion($item->getId(), '1.0.0', $content, $body->optionalString('changelog', 0, 2000), $actor));

        return $item;
    }

    /** @param array<string, mixed> $data @return bool whether a new version was created (head was sealed) */
    private function update(StoreItem $item, array $data, User|string $by): bool
    {
        [$body, $changes, $kind] = $this->validate($data, $item->getKind());
        $this->local->assertValid(LocalStore::merge($this->local->head($item)->getContent(), $changes));
        $icon = $body->optionalString('icon', 0, 60);
        $item->describe($body->optionalString('name', 1, 80), true, $body->optionalString('description', 0, 8000), true, $icon === '' ? null : $icon, $body->optionalString('category'), null, $kind);

        return $this->local->applyContent($item, $changes, $body->optionalString('changelog', 0, 2000), $body->has('changelog'), null, $by);
    }
}
