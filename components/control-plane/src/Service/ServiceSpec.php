<?php

declare(strict_types=1);

namespace App\Service;

use App\Api\Body;
use App\Api\ProblemException;
use App\Hosting\Runtime\BinarySpec;
use App\Hosting\Runtime\RuntimeSpecs;
use App\Store\Store;
use App\Entity\Service;

/** Validates the kind-specific part of `ServiceInput` / `ServiceUpdate` and turns it into the stored spec. */
final class ServiceSpec
{
    public const NAME_PATTERN = '/^[a-z][a-z0-9-]{0,39}[a-z0-9]$/';
    private const RUNTIMES = ['static', 'php', 'php-legacy'];
    private const BUILDS = ['dockerfile', 'compose', 'auto'];
    private const ENGINES = ['mariadb', 'postgres'];

    /**
     * @return array{kind: string, spec: array<string, mixed>, secrets: array<string, string>} `secrets`: catalog inputs of type secret (kept in the environment, not in the spec)
     *
     * @throws ProblemException 422 validation.failed, 404 catalog.not_found
     */
    /**
     * @param callable(string): (array<string, mixed>|null)|null $resolveTemplate defaults to {@see Store::template()}
     *
     * @return array{kind: string, spec: array<string, mixed>, secrets: array<string, string>}
     */
    public static function parse(Body $body, string $name, ?callable $resolveTemplate = null): array
    {
        $kind = $body->string('kind');
        in_array($kind, Service::KINDS, true) || throw ProblemException::invalid('kind', 'one of: '.implode(', ', Service::KINDS));
        foreach (array_diff(Service::KINDS, [$kind]) as $other) {
            $body->has($other) && throw ProblemException::invalid($other, 'must be absent for kind '.$kind);
        }
        $part = $body->object($kind);
        $template = $resolveTemplate ?? static fn (string $id): ?array => Store::template($id);

        return match ($kind) {
            'website' => ['kind' => $kind, 'spec' => self::website(Body::of($part)), 'secrets' => []],
            'app' => ['kind' => $kind, 'spec' => self::app(Body::of($part)), 'secrets' => []],
            'database' => ['kind' => $kind, 'spec' => self::database(Body::of($part), $name), 'secrets' => []],
            default => self::catalog(Body::of($part), $template),
        };
    }

    /**
     * Changes of an existing service (`ServiceUpdate`): the object for its kind replaces the spec; `kind` and database `engine` are fixed.
     *
     * @return array<string, mixed> the new spec
     */
    public static function update(Service $service, Body $body, ?callable $resolveTemplate = null): array
    {
        $template = $resolveTemplate ?? static fn (string $id): ?array => Store::template($id);
        foreach (['website', 'app', 'database', 'catalog'] as $part) {
            $part !== $service->getKind() && $body->has($part) && throw ProblemException::invalid($part, 'does not match kind '.$service->getKind());
        }
        $spec = $service->getSpec();

        $keep = array_intersect_key($spec, ['web' => 1, 'maintenance' => 1, 'appliedPublicUrl' => 1]); // own endpoints: PATCH never drops them

        return match ($service->getKind()) {
            'website' => $body->has('website') ? self::website(Body::of($body->object('website')), $spec['php']['version'] ?? null, DocumentRoot::stored($spec['documentRoot'] ?? null)) + array_intersect_key($spec, ['phpState' => 1]) + $keep : $spec,
            'app' => $body->has('app') ? self::app(Body::of($body->object('app')), ($spec['source']['type'] ?? '') === 'image') + $keep : $spec,
            'catalog' => $body->has('catalog') ? ['inputs' => self::catalogInputs($template($spec['catalogId']) ?? [], Body::of($body->object('catalog')))['plain']] + $spec : $spec,
            default => $body->has('database') ? throw ProblemException::invalid('database', 'immutable') : $spec,
        };
    }

    /** @return array<string, mixed> */
    private static function website(Body $b, ?string $keepVersion = null, ?string $keepRoot = null): array
    {
        // the start directory changes through `PUT /services/{id}/document-root` (plan, confirm, job), never as a side effect of this update
        $keepRoot !== null && $b->optionalString('documentRoot', 0, 255) !== null && DocumentRoot::normalize($b->optionalString('documentRoot', 0, 255), 'website.documentRoot') !== $keepRoot
            && throw ProblemException::invalid('website.documentRoot', 'change it with PUT /services/{serviceId}/document-root');
        $runtime = $b->string('runtime');
        in_array($runtime, self::RUNTIMES, true) || throw ProblemException::invalid('website.runtime', 'one of: '.implode(', ', self::RUNTIMES));

        $php = in_array($runtime, ['php', 'php-legacy'], true) ? ['php' => RuntimeSpecs::php($b->optionalObject('php'), $runtime, null, $keepVersion)] : [];
        $php === [] && $b->optionalObject('php') !== null && throw ProblemException::invalid('website.php', 'only with runtime php or php-legacy');

        return [
            'runtime' => $runtime,
            'source' => $b->has('source') && $b->optionalObject('source') !== null ? self::git(Body::of($b->object('source')), 'website.source') : null,
            'documentRoot' => $keepRoot ?? DocumentRoot::normalize($b->optionalString('documentRoot', 0, 255) ?? '.', 'website.documentRoot'),
        ] + $php;
    }

    /** An app that is deployed from an uploaded archive (ZIP or tar.gz), see {@see UploadPackages} */
    public static function isUpload(Service $service): bool
    {
        return $service->getKind() === 'app' && ($service->getSpec()['source']['type'] ?? '') === 'upload';
    }

    /**
     * The Node.js app of a store template with a stack app (`stack.app`): its code is built in the cell by the template's install script, so
     * it has no source of its own (`source.type` stack). Created by the stack installer only, never from a customer request.
     */
    public static function isStackApp(Service $service): bool
    {
        return $service->getKind() === 'app' && ($service->getSpec()['source']['type'] ?? '') === 'stack';
    }

    /** A Node.js app whose `PORT`, `PUBLIC_URL` and `TRUST_PROXY` the platform sets: an uploaded archive or the app of a store stack. */
    public static function hasPlatformEnv(Service $service): bool
    {
        return self::isUpload($service) || self::isStackApp($service);
    }

    /** @return array<string, mixed> */
    private static function app(Body $b, bool $keepsImage = false): array
    {
        $runtime = $b->optionalString('runtime') ?? 'container';
        // a free image for a customer is never accepted (ADR-0028, phase 1): image services come only from curated store templates (a catalog service)
        $runtime === 'image' && throw new ProblemException(403, 'image.operator_only');
        $b->has('image') && throw ProblemException::invalid('app.image', 'only with runtime image');
        in_array($runtime, ['container', 'node', 'binary'], true) || throw ProblemException::invalid('app.runtime', 'container, node or binary');
        if ($runtime === 'binary') {
            return self::binaryApp($b);
        }
        $b->optionalObject('binary') !== null && throw ProblemException::invalid('app.binary', 'only with runtime binary');
        $source = Body::of($b->object('source'));
        $type = $source->string('type');
        // customers use operator templates only: a free image is refused (`image.template_required`); a service that already runs one keeps its settings editable
        $type === 'image' && !$keepsImage && throw new ProblemException(422, 'image.template_required');
        $build = $b->optionalString('build') ?? 'auto';
        in_array($build, self::BUILDS, true) || throw ProblemException::invalid('app.build', 'one of: '.implode(', ', self::BUILDS));

        $node = [];
        $type === 'upload' && $runtime !== 'node' && throw ProblemException::invalid('app.source.type', 'upload only with runtime node');
        if ($runtime === 'node') {
            in_array($type, ['git', 'upload'], true) || throw ProblemException::invalid('app.source.type', 'git or upload for runtime node');
            $node = ['node' => RuntimeSpecs::node($b->object('node'), null, $type === 'upload')];
        } elseif ($b->optionalObject('node') !== null) {
            throw ProblemException::invalid('app.node', 'only with runtime node');
        }

        return [
            'runtime' => $runtime,
            'source' => match ($type) {
                'git' => self::git($source, 'app.source'),
                'image' => self::image($source),
                'upload' => ['type' => 'upload'], // the archive itself comes with every deployment (`POST /services/{id}/upload-link`)
                default => throw ProblemException::invalid('app.source.type', 'git, image or upload'),
            },
            'build' => $build,
            'dockerfilePath' => $b->optionalString('dockerfilePath', 1, 255) ?? 'Dockerfile',
            'composeFile' => $b->optionalString('composeFile', 1, 255) ?? 'compose.yaml',
            'port' => $b->int('port', 1, 65535),
            'healthCheck' => self::healthCheck($b->optionalObject('healthCheck') ?? []),
            'exclusiveVolume' => $b->optionalBool('exclusiveVolume') ?? false,
        ] + $node;
    }

    /**
     * An app of runtime `binary`: a prebuilt release program (no source, no build). The spec has no `source`.
     *
     * @return array<string, mixed>
     */
    private static function binaryApp(Body $b): array
    {
        foreach (['source', 'node', 'build', 'dockerfilePath', 'composeFile'] as $other) {
            $b->has($other) && throw ProblemException::invalid('app.'.$other, 'not allowed with runtime binary');
        }

        return [
            'runtime' => 'binary',
            'binary' => BinarySpec::parse($b->object('binary')),
            'port' => $b->int('port', 1, 65535),
            'healthCheck' => self::healthCheck($b->optionalObject('healthCheck') ?? []),
            'exclusiveVolume' => $b->optionalBool('exclusiveVolume') ?? false,
        ];
    }

    /** Answered by the web server of every website cell (nexusd Caddyfile), independent of the application */
    public const LIVENESS_PATH = '/.well-known/opennexus-live';

    /**
     * Health check of a deployment (N10): defaults are the main route answering 2xx and 60 seconds of observation.
     *
     * @param array<string, mixed> $raw
     *
     * @return array{path: string, expectedStatus: string, timeoutSeconds: int, observeSeconds: int}
     */
    public static function healthCheck(array $raw): array
    {
        $b = Body::of($raw);
        $path = $b->optionalString('path', 1, 255) ?? '/';
        $path[0] === '/' && !preg_match('/[\s\x00-\x1f]/', $path) || throw ProblemException::invalid('app.healthCheck.path', 'path starting with /');
        $status = $b->optionalString('expectedStatus', 3, 3) ?? '2xx';
        preg_match('/^(2xx|[1-5][0-9]{2})$/', $status) === 1 || throw ProblemException::invalid('app.healthCheck.expectedStatus', '2xx or a status code');

        return ['path' => $path, 'expectedStatus' => $status, 'timeoutSeconds' => $b->optionalInt('timeoutSeconds', 1, 60) ?? 5, 'observeSeconds' => $b->optionalInt('observeSeconds', 10, 600) ?? 60];
    }

    /** @return array<string, mixed> */
    private static function database(Body $b, string $name): array
    {
        $engine = $b->string('engine');
        in_array($engine, self::ENGINES, true) || throw ProblemException::invalid('database.engine', 'one of: '.implode(', ', self::ENGINES));
        $database = $b->optionalString('databaseName', 1, 63) ?? str_replace('-', '_', $name);
        preg_match('/^[a-z][a-z0-9_]{0,62}$/', $database) === 1 || throw ProblemException::invalid('database.databaseName', 'a-z, 0-9, _');

        return ['engine' => $engine, 'version' => $b->string('version', 1, 20), 'databaseName' => $database, 'sizeMB' => null, 'passwordRotatedAt' => null];
    }

    /**
     * @param callable(string): (array<string, mixed>|null) $resolveTemplate
     *
     * @return array{kind: string, spec: array<string, mixed>, secrets: array<string, string>}
     */
    private static function catalog(Body $b, callable $resolveTemplate): array
    {
        $item = $resolveTemplate($b->string('catalogId')) ?? throw ProblemException::notFound('catalog.not_found');
        $inputs = self::catalogInputs($item, $b);

        // an entry of source `binary` installs a service that runs a workload (a prebuilt program at nexusd), not a script
        $binary = ($item['source']['type'] ?? '') === 'binary'
            ? ['binary' => BinarySpec::parse($item['source'], 'source'), 'healthCheck' => self::healthCheck(['path' => $item['source']['healthPath'] ?? '/']), 'exclusiveVolume' => (bool) ($item['source']['exclusiveVolume'] ?? true)]
            : [];

        // an entry of source `image` is a container service of its own (ADR-0028): the curated, already validated definition is copied into the spec
        $image = ($item['source']['type'] ?? '') === 'image' ? ['image' => ImageService::specOf($item['source'], $inputs)] : [];

        return [
            'kind' => 'catalog',
            'spec' => ['catalogId' => $item['id'], 'version' => $item['version'], 'inputs' => $inputs['plain'], 'port' => $item['port'] ?? null] + $binary + $image,
            'secrets' => $inputs['secret'],
        ];
    }

    /**
     * @param array<string, mixed> $item
     *
     * @return array{plain: array<string, mixed>, secret: array<string, string>}
     */
    private static function catalogInputs(array $item, Body $b): array
    {
        $values = $b->optionalObject('inputs') ?? [];
        $plain = $secret = [];
        foreach ($item['inputs'] as $field) {
            $key = $field['key'];
            $value = ($field['hidden'] ?? false) === true ? $field['default'] : ($values[$key] ?? $field['default']); // hidden: the operator's default, never the client's value
            if ($value === null || $value === '') {
                $field['required'] && throw ProblemException::invalid("inputs.{$key}", 'required');
                continue;
            }
            $ok = match ($field['type']) {
                'bool' => is_bool($value),
                'int' => is_int($value),
                'email' => is_string($value) && filter_var($value, FILTER_VALIDATE_EMAIL) !== false,
                'select' => in_array($value, $field['options'] ?? [], true),
                default => is_string($value) && mb_strlen($value) <= 1000,
            };
            $ok || throw ProblemException::invalid("inputs.{$key}", $field['type']);
            $field['type'] === 'secret' ? $secret[$key] = (string) $value : $plain[$key] = $value;
        }
        array_diff_key($values, array_column($item['inputs'], null, 'key')) === [] || throw ProblemException::invalid('inputs', 'unknown input');

        return ['plain' => $plain, 'secret' => $secret];
    }

    /** @return array<string, mixed> */
    private static function git(Body $b, string $field): array
    {
        $b->string('type') === 'git' || throw ProblemException::invalid($field.'.type', 'git');
        $private = $b->optionalBool('private') ?? false;
        try {
            $url = GitUrl::normalize($b->string('url', 1, 500), $private);
        } catch (\InvalidArgumentException $e) {
            // credentials in the URL are forbidden everywhere (ADR-0031); the value is never echoed
            throw match ($e->getMessage()) {
                GitUrl::CREDENTIALS => new ProblemException(422, 'git.url_credentials', ['field' => $field.'.url']),
                GitUrl::PRIVATE_HOST => new ProblemException(422, 'git.private_host_unsupported', ['field' => $field.'.url']),
                default => ProblemException::invalid($field.'.url', 'https:// or ssh:// URL'),
            };
        }
        $branch = $b->optionalString('branch', 1, 255) ?? 'main';
        self::ref($branch) || throw ProblemException::invalid($field.'.branch', 'valid branch, tag or commit');

        return ['type' => 'git', 'url' => $url, 'branch' => $branch] + ($private ? ['private' => true] : []);
    }

    /** @return array<string, mixed> */
    private static function image(Body $b): array
    {
        $image = $b->string('image', 1, 255);
        $tag = $b->optionalString('tag', 1, 128) ?? 'latest';
        preg_match('#^[a-z0-9][a-z0-9._/:@-]*$#', $image) === 1 || throw ProblemException::invalid('app.source.image', 'image name');
        preg_match('/^[A-Za-z0-9_][A-Za-z0-9._-]*$/', $tag) === 1 || throw ProblemException::invalid('app.source.tag', 'image tag');

        return ['type' => 'image', 'image' => $image, 'tag' => $tag];
    }

    /** A git ref: not empty, no leading dash, no whitespace or control characters, no `..` */
    public static function ref(string $ref): bool
    {
        return $ref !== '' && $ref[0] !== '-' && !str_contains($ref, '..') && preg_match('/[\s\x00-\x1f]/', $ref) !== 1;
    }
}
