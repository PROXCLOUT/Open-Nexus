<?php

declare(strict_types=1);

namespace App\Hosting\Files;

use App\Api\ApiController;
use App\Api\Body;
use App\Api\Op;
use App\Api\Plan;
use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\Environment;
use App\Hosting\AccessGate;
use App\Hosting\Stream\StreamRelay;
use App\Entity\Service;
use App\Entity\User;
use App\Event\Events;
use App\Security\Access;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** File manager of an environment (or one of its services): no shell, everything through `files.*` of nexusd. */
final class FilesController extends ApiController
{
    private const OPS = ['mkdir', 'move', 'copy', 'chmod', 'delete', 'extract', 'compress'];

    public function __construct(
        private readonly Access $access,
        private readonly AccessGate $gate,
        private readonly FileGateway $files,
        private readonly SignedLinks $links,
        private readonly Events $events,
        private readonly Audit $audit,
        private readonly StreamRelay $relay,
    ) {
    }

    #[Op('GET', '/environments/{environmentId}/files', 'listEnvironmentFiles', 'files.read')]
    public function list(string $environmentId, Request $request): JsonResponse
    {
        $environment = $this->access->load(Environment::class, $environmentId);
        $this->gate->require($environment, 'files');
        $target = $this->files->target($environment, $this->query($request, 'serviceId'));
        $path = $this->files->path($this->query($request, 'path') ?? '/');
        $result = $this->files->call($target, 'files.list', ['path' => $path, 'limit' => 1000]);
        [$ephemeral, $warning] = $this->files->ephemeral($target);

        return $this->json(['path' => $path, 'entries' => $result['entries'] ?? [], 'truncated' => (bool) ($result['truncated'] ?? false), 'ephemeral' => $ephemeral, 'warningKey' => $warning]);
    }

    #[Op('GET', '/environments/{environmentId}/files/content', 'getEnvironmentFileContent', 'files.read')]
    public function content(string $environmentId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $environment = $this->access->load(Environment::class, $environmentId);
        $this->gate->require($environment, 'files');
        $target = $this->files->target($environment, $this->query($request, 'serviceId'));
        $path = $this->files->path($this->query($request, 'path') ?? throw ProblemException::invalid('path', 'required'));
        $result = $this->files->call($target, 'files.read', ['path' => $path, 'maxBytes' => FileGateway::MAX_TEXT_BYTES]);
        [$ephemeral, $warning] = $this->files->ephemeral($target);
        $size = (int) ($result['size'] ?? 0);
        $binary = (bool) ($result['binary'] ?? false);
        $download = null;
        if (($result['content'] ?? null) === null) {
            if (!$binary && $size <= FileGateway::MAX_TEXT_BYTES) {
                throw new ProblemException(415, 'files.not_text');
            }
            $download = $this->downloadLink($target, $path, $user)['url'];
            $binary || throw new ProblemException(413, 'files.too_large', ['downloadUrl' => $download]);
        }

        return $this->json([
            'path' => $path, 'content' => $result['content'] ?? null, 'encoding' => 'utf-8', 'binary' => $binary, 'size' => $size, 'mtime' => $result['mtime'] ?? null,
            'downloadUrl' => $download, 'ephemeral' => $ephemeral, 'warningKey' => $warning,
        ]);
    }

    #[Op('PUT', '/environments/{environmentId}/files/content', 'putEnvironmentFileContent', 'files.write')]
    public function put(string $environmentId, Request $request): JsonResponse
    {
        $environment = $this->access->load(Environment::class, $environmentId);
        $this->gate->require($environment, 'files');
        $b = Body::from($request);
        $target = $this->files->target($environment, $b->optionalString('serviceId', 1, 26));
        $path = $this->files->path($b->string('path', 1, 1024));
        $content = $b->all()['content'] ?? throw ProblemException::invalid('content', 'required');
        is_string($content) || throw ProblemException::invalid('content', 'string');
        strlen($content) > $this->files->limit('editorMaxKB', 1024) * 1024 && throw new ProblemException(413, 'files.too_large');
        $expected = $b->has('expectedMtime') ? $b->optionalString('expectedMtime', 1, 40) : null;

        $backup = $expected === null ? null : $this->files->snapshot($environment, 'pre-save '.$path);

        return $this->json($this->write($environment, $target, $path, $content, $expected, $backup));
    }

    #[Op('POST', '/environments/{environmentId}/files/upload', 'uploadEnvironmentFiles', 'files.write')]
    public function upload(string $environmentId, Request $request): JsonResponse
    {
        $environment = $this->access->load(Environment::class, $environmentId);
        $this->gate->require($environment, 'files');
        $target = $this->files->target($environment, $this->field($request, 'serviceId'));
        $directory = $this->files->path($this->field($request, 'path') ?? throw ProblemException::invalid('path', 'required'));
        $overwrite = filter_var($request->request->get('overwrite', false), FILTER_VALIDATE_BOOLEAN);
        $uploads = $request->files->get('file');
        $uploads = is_array($uploads) ? $uploads : ($uploads === null ? [] : [$uploads]);
        $uploads === [] && throw ProblemException::invalid('file', 'required');

        $saved = null;
        foreach ($uploads as $upload) {
            $upload instanceof UploadedFile && $upload->isValid() || throw ProblemException::invalid('file', 'upload failed');
            $name = $this->fileName($upload->getClientOriginalName());
            $path = rtrim($directory, '/').'/'.$name;
            $size = (int) $upload->getSize();
            $size > $this->files->limit('uploadLimitMB', 100) * 1048576 && throw new ProblemException(413, 'files.too_large');
            $size > FileGateway::MAX_TEXT_BYTES && throw new ProblemException(413, 'files.too_large');
            $content = (string) file_get_contents($upload->getPathname());
            // files.write takes UTF-8 text; binary files need the stream relay (not part of the PHP control plane)
            mb_check_encoding($content, 'UTF-8') || throw new ProblemException(415, 'files.not_text');
            $exists = $this->exists($target, $path);
            $exists && !$overwrite && throw ProblemException::conflict('files.exists');
            $backup = $exists ? $this->files->snapshot($environment, 'pre-upload '.$path) : null;
            $saved = $this->write($environment, $target, $path, $content, null, $backup, $exists);
        }

        return $this->json($saved);
    }

    #[Op('POST', '/environments/{environmentId}/files/upload-link', 'createEnvironmentFileUpload', 'files.write')]
    public function uploadLink(string $environmentId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $environment = $this->access->load(Environment::class, $environmentId);
        $this->gate->require($environment, 'files');
        $this->relay->enabled() || throw ProblemException::conflict('files.stream_unavailable');
        $b = Body::from($request);
        $target = $this->files->target($environment, $b->optionalString('serviceId', 1, 26));
        $directory = $this->files->path($b->string('path', 1, 1024));
        $name = $this->fileName($b->string('name', 1, 255));
        $overwrite = $b->optionalBool('overwrite') ?? false;
        $max = $this->files->limit('uploadLimitMB', 100) * 1048576;
        $size = $b->optionalInt('sizeBytes', 0, PHP_INT_MAX);
        $size !== null && $size > $max && throw new ProblemException(413, 'files.too_large');
        $path = rtrim($directory, '/').'/'.$name;
        $exists = $this->exists($target, $path);
        $exists && !$overwrite && throw ProblemException::conflict('files.exists');
        $exists && $this->files->snapshot($environment, 'pre-upload '.$path);

        $result = $this->files->call($target, 'files.upload.prepare', ['dir' => $directory, 'name' => $name, 'maxBytes' => $max, 'overwrite' => $overwrite]);
        $token = $this->relay->register($environment->getProject()->getNode(), StreamRelay::UPLOAD, (string) ($result['ticket'] ?? ''), $max);
        // the bytes never pass the control plane: this records the authorization, nexusd's own event (`nexusd.files.upload.prepare`) the storing
        $this->audit->record($user->getEmail(), 'files.uploaded', $environment->cellId(), ['environmentId' => $environment->getId(), 'projectId' => $environment->projectId(), 'path' => $path, 'stage' => 'authorized'], $environment->getSubscription());

        return $this->json(['url' => $this->links->url('download', '/stream/upload/'.$token), 'method' => 'POST', 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + SignedLinks::TTL), 'maxBytes' => $max]);
    }

    #[Op('POST', '/environments/{environmentId}/files/download', 'createEnvironmentFileDownload', 'files.read')]
    public function download(string $environmentId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $environment = $this->access->load(Environment::class, $environmentId);
        $this->gate->require($environment, 'files');
        $b = Body::from($request);
        $target = $this->files->target($environment, $b->optionalString('serviceId', 1, 26));
        $path = $this->files->path($b->string('path', 1, 1024));

        return $this->json($this->downloadLink($target, $path, $user));
    }

    #[Op('POST', '/environments/{environmentId}/files/ops', 'runEnvironmentFileOp', 'files.write')]
    public function ops(string $environmentId, Request $request): JsonResponse
    {
        $environment = $this->access->load(Environment::class, $environmentId);
        $this->gate->require($environment, 'files');
        $b = Body::from($request);
        $op = $b->string('op');
        in_array($op, self::OPS, true) || throw ProblemException::invalid('op', 'one of: '.implode(', ', self::OPS));
        $target = $this->files->target($environment, $b->optionalString('serviceId', 1, 26));
        $paths = array_map(fn ($p) => is_string($p) ? $this->files->path($p, 'paths') : throw ProblemException::invalid('paths', 'list of paths'), $b->optionalList('paths', 0, 500) ?? []);
        $to = $b->optionalString('target', 1, 1024);
        $to = $to === null ? null : $this->files->path($to, 'target');
        $recursive = $b->optionalBool('recursive') ?? false;
        $overwrite = $b->optionalBool('overwrite') ?? false;
        $paths !== [] || throw ProblemException::invalid('paths', 'at least one path');
        in_array($op, ['move', 'copy', 'extract', 'compress'], true) && $to === null && throw ProblemException::invalid('target', 'required');

        if ($op === 'delete') {
            return $this->delete($request, $environment, $target, $paths, $recursive, $b);
        }
        $snapshot = null;
        if (($op === 'move' || $op === 'copy') && $overwrite || $op === 'extract') {
            $snapshot = $this->files->snapshot($environment, $op.' '.$paths[0]);
        }
        $affected = match ($op) {
            'mkdir' => $this->each($paths, fn (string $p) => $this->files->call($target, 'files.mkdir', ['path' => $p, 'parents' => true])),
            'move' => (int) ($this->files->call($target, 'files.move', ['from' => $paths, 'to' => $to, 'overwrite' => $overwrite])['moved'] ?? count($paths)),
            'copy' => (int) ($this->files->call($target, 'files.copy', ['from' => $paths, 'to' => $to, 'overwrite' => $overwrite, 'recursive' => $recursive])['copied'] ?? count($paths)),
            'chmod' => $this->chmod($target, $paths, $b->optionalString('mode', 3, 4), $recursive),
            'extract' => (int) ($this->files->call($target, 'files.extract', ['archive' => $paths[0], 'target' => $to, 'format' => $this->format($paths[0], ['zip', 'tar', 'tar.gz']), 'limits' => ['maxBytes' => $this->files->limit('extractLimitMB', 500) * 1048576, 'maxFiles' => 10000]])['files'] ?? 0),
            default => $this->compress($target, $paths, $to),
        };

        return $this->json($this->result($op, $affected, $target, $snapshot));
    }

    /** @param list<string> $paths */
    private function delete(Request $request, Environment $environment, Environment|Service $target, array $paths, bool $recursive, Body $b): JsonResponse
    {
        $bytes = 0;
        $directory = false;
        foreach ($paths as $p) {
            $stat = $this->files->call($target, 'files.stat', ['path' => $p]);
            $directory = $directory || ($stat['type'] ?? 'file') === 'dir';
            $bytes += (int) ($stat['size'] ?? 0);
        }
        if (($directory || count($paths) > 1) && !$b->confirmed()) {
            return $this->json((new Plan('files.delete', [['plan.files_delete', ['count' => count($paths), 'bytes' => $bytes]], 'plan.backup_before'], true))->toArray());
        }
        $snapshot = $this->files->snapshot($environment, 'delete '.$paths[0]);
        $deleted = (int) ($this->files->call($target, 'files.delete', ['paths' => $paths, 'recursive' => $recursive || $directory])['deleted'] ?? count($paths));

        return $this->json($this->result('delete', $deleted, $target, $snapshot));
    }

    /** @param list<string> $paths */
    private function chmod(Environment|Service $target, array $paths, ?string $mode, bool $recursive): int
    {
        ($mode !== null && preg_match('/^0?[0-7]{3}$/', $mode) === 1) || throw new ProblemException(422, 'files.mode_invalid');

        return (int) ($this->files->call($target, 'files.chmod', ['paths' => $paths, 'mode' => str_pad($mode, 4, '0', STR_PAD_LEFT), 'recursive' => $recursive])['changed'] ?? count($paths));
    }

    /** @param list<string> $paths */
    private function compress(Environment|Service $target, array $paths, string $to): int
    {
        $this->files->call($target, 'files.compress', ['paths' => $paths, 'target' => $to, 'format' => $this->format($to, ['zip', 'tar.gz'])]);

        return count($paths);
    }

    /** @param list<string> $allowed @return string archive format of the file name */
    private function format(string $path, array $allowed): string
    {
        $lower = strtolower($path);
        $format = match (true) {
            str_ends_with($lower, '.tar.gz'), str_ends_with($lower, '.tgz') => 'tar.gz',
            str_ends_with($lower, '.tar') => 'tar',
            str_ends_with($lower, '.zip') => 'zip',
            default => throw ProblemException::invalid('target', 'file name ending in '.implode(', ', $allowed)),
        };
        in_array($format, $allowed, true) || throw ProblemException::invalid('target', 'file name ending in '.implode(', ', $allowed));

        return $format;
    }

    /** @param list<string> $paths @param \Closure(string): mixed $each */
    private function each(array $paths, \Closure $each): int
    {
        foreach ($paths as $p) {
            $each($p);
        }

        return count($paths);
    }

    /** @return array<string, mixed> FileSaved */
    private function write(Environment $environment, Environment|Service $target, string $path, string $content, ?string $expectedMtime, ?\App\Entity\Backup $backup, bool $overwrite = false): array
    {
        try {
            $result = $this->files->call($target, 'files.write', ['path' => $path, 'content' => $content, 'expectedMtime' => $expectedMtime, 'overwrite' => $overwrite || $expectedMtime !== null]);
        } catch (ProblemException $e) {
            if ($e->errorCode === 'files.conflict') {
                $stat = $this->files->call($target, 'files.stat', ['path' => $path]);
                throw new ProblemException(409, 'files.conflict', ['currentMtime' => (string) ($stat['mtime'] ?? ''), 'mtime' => (string) ($stat['mtime'] ?? ''), 'expectedMtime' => (string) $expectedMtime]);
            }

            throw $e;
        }
        [$ephemeral, $warning] = $this->files->ephemeral($target);
        $snapshotId = $backup?->getNexusdId();
        $this->events->publish('files.saved', ['path' => $path, 'service' => $target instanceof Service ? $target->getName() : '', 'snapshotId' => (string) $snapshotId], ['customerId' => $environment->customerId(), 'subscriptionId' => (string) $environment->subscriptionId(), 'projectId' => $environment->projectId(), 'environmentId' => $environment->getId()]);

        return ['path' => $path, 'mtime' => $result['mtime'] ?? null, 'size' => (int) ($result['size'] ?? strlen($content)), 'snapshotId' => $snapshotId, 'backupId' => $backup?->getId(), 'ephemeral' => $ephemeral, 'warningKey' => $warning];
    }

    /** @return array<string, mixed> FileOpResult */
    private function result(string $op, int $affected, Environment|Service $target, ?\App\Entity\Backup $backup): array
    {
        [$ephemeral, $warning] = $this->files->ephemeral($target);

        return ['op' => $op, 'affected' => $affected, 'snapshotId' => $backup?->getNexusdId(), 'backupId' => $backup?->getId(), 'ephemeral' => $ephemeral, 'warningKey' => $warning];
    }

    private function exists(Environment|Service $target, string $path): bool
    {
        try {
            $this->files->call($target, 'files.stat', ['path' => $path]);

            return true;
        } catch (ProblemException $e) {
            if ($e->status === 404) {
                return false;
            }

            throw $e;
        }
    }

    /** @return array{url: string, expiresAt: string, sha256: string, sizeBytes: int|null} */
    private function downloadLink(Environment|Service $target, string $path, User $user): array
    {
        $result = $this->files->call($target, 'files.download.prepare', ['path' => $path, 'maxBytes' => $this->files->limit('downloadLimitMB', 500) * 1048576]);
        $environment = $target instanceof Service ? $target->getEnvironment() : $target;
        $this->audit->record($user->getEmail(), 'files.downloaded', $environment->cellId(), ['environmentId' => $environment->getId(), 'projectId' => $environment->projectId(), 'path' => $path], $environment->getSubscription());
        $size = isset($result['size']) ? (int) $result['size'] : null;
        $expires = gmdate('Y-m-d\TH:i:s\Z', time() + SignedLinks::TTL);
        if ($this->relay->enabled()) {
            // the stream relay serves the bytes (binary exact, never through the control plane); the sha256 stays empty (the relay does not hash)
            $token = $this->relay->register($environment->getProject()->getNode(), StreamRelay::DOWNLOAD, (string) ($result['ticket'] ?? ''), $size ?? 0, basename($path) === '' ? 'download' : basename($path));

            return ['url' => $this->links->url('download', '/stream/download/'.$token), 'expiresAt' => $expires, 'sha256' => '', 'sizeBytes' => $size];
        }
        $token = $this->links->make('files', ['uid' => $user->getId(), 'path' => $path, 'node' => $environment->getProject()->getNode()->getId(), 'cell' => $environment->cellId()], (string) ($result['ticket'] ?? ''));

        // nexusd's prepare gives no checksum of the content: `sha256` stays empty (no relay: the address is the signed link, served by the relay of a later stage)
        return ['url' => $this->links->url('download', '/downloads/files/'.$token), 'expiresAt' => $expires, 'sha256' => '', 'sizeBytes' => $size];
    }

    private function fileName(string $name): string
    {
        $name = trim(basename(str_replace('\\', '/', $name)));
        $name = preg_replace('/[\x00-\x1f\x7f\/]/', '', $name) ?? '';
        ($name === '' || $name === '.' || $name === '..' || strlen($name) > 255) && throw new ProblemException(422, 'files.path_invalid', ['field' => 'file']);

        return $name;
    }

    private function query(Request $request, string $name): ?string
    {
        $v = $request->query->get($name);

        return is_string($v) && $v !== '' ? $v : null;
    }

    private function field(Request $request, string $name): ?string
    {
        $v = $request->request->get($name);

        return is_string($v) && $v !== '' ? $v : null;
    }
}
