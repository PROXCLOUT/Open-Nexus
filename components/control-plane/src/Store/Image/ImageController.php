<?php

declare(strict_types=1);

namespace App\Store\Image;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\User;
use App\Hosting\HostingErrors;
use App\Hosting\Platform;
use App\Nexusd\Actor;
use App\Store\LocalStore;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Image services, operator side (ADR-0028): the registry allowlist and the resolution of an image to its digest for the curation of store templates.
 * No credentials anywhere (phase 1: public images only). **The allowlist is not a trust control.**
 */
final class ImageController extends ApiController
{
    public function __construct(private readonly ImageRegistries $registries, private readonly Platform $platform, private readonly Audit $audit, private readonly Actor $actor, private readonly LocalStore $local, private readonly ImageApprovals $approvals)
    {
    }

    // priority: `/system/store/sources/registries` must win over `/system/store/sources/{storeSourceId}`
    #[Op('GET', '/system/store/sources/registries', 'getStoreRegistries', 'storesource.read', priority: 10)]
    public function registries(): JsonResponse
    {
        return $this->json(['registries' => $this->registries->all()]);
    }

    #[Op('PUT', '/system/store/sources/registries', 'setStoreRegistries', 'storesource.manage', priority: 10)]
    public function setRegistries(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $b = Body::from($request);
        array_diff(array_keys($b->all()), ['registries']) === [] || throw ProblemException::invalid('registries', 'only the list of registries');
        $before = array_column($this->registries->all(), 'allowed', 'host');
        $list = $this->registries->replace($b->optionalList('registries', 0, 50) ?? throw ProblemException::invalid('registries', 'list'));
        $after = array_column($list, 'allowed', 'host');
        $this->audit->recordIds($user->getEmail(), 'store.source.updated', 'registries', [
            'kind' => 'image_registries', 'added' => implode(',', array_keys(array_diff_key($after, $before))), 'removed' => implode(',', array_keys(array_diff_key($before, $after))),
            'allowed' => implode(',', array_keys(array_filter($after))),
        ]);

        return $this->json(['registries' => $list]);
    }

    /**
     * Resolves a tag to a digest and returns metadata only (nexusd `image.resolve`): nothing is started or pulled. Everything the image says about itself
     * (entrypoint, ports, volumes) is data: it is cut to size and stripped of control characters, the UI shows it escaped.
     */
    #[Op('POST', '/images/resolve', 'resolveImage', 'storesource.manage')]
    public function resolve(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $user->isOperator() || throw new ProblemException(403, 'image.operator_only');
        $b = Body::from($request);
        array_diff(array_keys($b->all()), ['name', 'tag', 'digest']) === [] || throw ProblemException::invalid('body', 'name and tag or digest');
        $name = $b->string('name', 1, 255);
        preg_match('/^[a-z0-9]([a-z0-9._-]*[a-z0-9])?(:[0-9]{1,5})?(\/[a-z0-9]([a-z0-9._-]*[a-z0-9])?)*$/', $name) === 1 || throw ProblemException::invalid('name', 'image name without tag or digest, lower case');
        $tag = $b->optionalString('tag', 1, 128);
        $digest = $b->optionalString('digest', 1, 71);
        ($tag === null) !== ($digest === null) || throw ProblemException::invalid('tag', 'exactly one of tag or digest');
        $tag === null || preg_match('/^[A-Za-z0-9_][A-Za-z0-9._-]{0,127}$/', $tag) === 1 || throw ProblemException::invalid('tag', 'image tag');
        $digest === null || preg_match('/^sha256:[0-9a-f]{64}$/', $digest) === 1 || throw ProblemException::invalid('digest', 'sha256:… (64 hex digits)');
        $host = ImageRegistries::hostOf($name);
        ImageRegistries::validHost($host) && $this->registries->allows($host) || throw new ProblemException(422, 'image.registry_forbidden', ['host' => $host]);

        // nexusd accepts image.resolve only from a system actor; the operator is named in our audit below
        $info = HostingErrors::guard(fn () => $this->actor->asSystem(fn () => $this->platform->call(null, 'image.resolve', ['name' => $name] + ($tag !== null ? ['tag' => $tag] : ['digest' => $digest]))));
        $view = self::view($info, $name);
        $this->audit->log('image.resolved', [
            'actor' => ['type' => 'user', 'id' => $user->getId()], 'category' => 'configuration',
            'resource' => ['type' => 'image', 'id' => $view['name']], 'metadata' => ['name' => $view['name'], 'digest' => $view['digest'], 'operator' => $user->getEmail()], // never env or labels of the image
        ]);

        return $this->json($view);
    }

    /**
     * Where the image of a template is approved (BC-04): per node `approved`, `pending`, `insecure` or `unreachable`, and the one command the operator runs
     * on a server that still lacks it. Read only: the control plane cannot approve an image, the list of a node is written on the host.
     */
    #[Op('GET', '/system/store/items/{storeItemId}/image-approval', 'getStoreItemImageApproval', 'store.read')]
    public function approval(string $storeItemId, #[CurrentUser] User $user): JsonResponse
    {
        $user->isOperator() || throw new ProblemException(403, 'image.operator_only');
        $item = $this->local->find($storeItemId);
        $head = $this->local->head($item);
        $image = $head->getContent()['source']['image'] ?? null;
        is_array($image) && ($head->getContent()['source']['type'] ?? '') === 'image' || throw ProblemException::notFound('storeitem.not_found');
        $key = ImageApprovals::key($image['name'], $image['digest']);
        $nodes = $this->approvals->status($image['name'], $image['digest']);
        $pending = count(array_filter($nodes, static fn (array $n) => $n['state'] !== 'approved'));
        $this->audit->log('image.approval.checked', [
            'actor' => ['type' => 'user', 'id' => $user->getId()], 'category' => 'configuration',
            'resource' => ['type' => 'image', 'id' => $image['name']], 'metadata' => ['name' => $image['name'], 'digest' => $image['digest'], 'nodes' => count($nodes), 'pending' => $pending, 'operator' => $user->getEmail()],
        ]);

        return $this->json([
            'itemId' => $item->getId(), 'version' => $head->getVersion(), 'image' => ['name' => $image['name'], 'digest' => $image['digest'], 'key' => $key],
            'command' => ImageApprovals::command($key), 'nodes' => $nodes, 'complete' => $nodes !== [] && $pending === 0,
        ]);
    }

    /**
     * `ImageInfo` from the answer of nexusd: only the known fields, lists and strings bounded, control characters removed.
     *
     * @param array<string, mixed> $info
     *
     * @return array<string, mixed>
     */
    public static function view(array $info, string $name): array
    {
        $text = static fn (mixed $v, int $max = 300): string => mb_substr(preg_replace('/[\x00-\x1f\x7f]/u', '', (string) (is_scalar($v) ? $v : '')) ?? '', 0, $max);
        $list = static fn (mixed $v, int $max = 32): array => is_array($v) ? array_values(array_map(static fn ($x) => $text($x), array_slice(array_filter($v, 'is_scalar'), 0, $max))) : [];
        $digest = $text($info['digest'] ?? '', 71);
        preg_match('/^sha256:[0-9a-f]{64}$/', $digest) === 1 || throw new ProblemException(502, 'nexusd.error', ['code' => 'image.digest_invalid']);
        $trust = in_array($info['trust'] ?? null, ImageSpec::TRUST, true) ? $info['trust'] : 'community'; // unknown is never better than community

        return [
            'name' => $text($info['name'] ?? $name, 255), 'digest' => $digest, 'registry' => $text($info['registry'] ?? ImageRegistries::hostOf($name), 253),
            'os' => $text($info['os'] ?? '', 32), 'arch' => $text($info['arch'] ?? '', 32),
            'entrypoint' => $list($info['entrypoint'] ?? []), 'cmd' => $list($info['cmd'] ?? []), 'user' => isset($info['user']) ? $text($info['user'], 128) : null,
            'exposedPorts' => $list($info['exposedPorts'] ?? []), 'volumes' => $list($info['volumes'] ?? []),
            'sizeBytes' => max(0, (int) ($info['sizeBytes'] ?? 0)), 'layerCount' => max(0, (int) ($info['layerCount'] ?? 0)), 'trust' => $trust,
        ];
    }
}
