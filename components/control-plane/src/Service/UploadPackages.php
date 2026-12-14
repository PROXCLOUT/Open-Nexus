<?php

declare(strict_types=1);

namespace App\Service;

use App\Api\ProblemException;
use App\Audit\Audit;
use App\Entity\Service;
use App\Entity\User;
use App\Hosting\Files\FileGateway;
use App\Hosting\Files\SignedLinks;
use App\Hosting\HostingErrors;
use App\Hosting\Stream\StreamRelay;
use App\Nexusd\Cells;

/**
 * Archives of uploaded Node.js apps (ZIP, tar.gz): the browser sends the bytes through the stream relay straight into the staging directory of the
 * service in its cell (never through the control plane); `workload.upload.inspect` looks into it without unpacking; the deployment names it as
 * `upload:<id>` in its `ref` and `workload.deploy` unpacks it (nexusd-ops.md, "Hochgeladene Node-Apps").
 */
final readonly class UploadPackages
{
    public const ID_PATTERN = '/^[a-f0-9]{24}\.(zip|tar\.gz|tgz)$/';
    /** The deployment `ref` of an upload: `upload:<id>` or `upload:<id>@sha256:<hex>` */
    private const REF = '/^upload:([a-f0-9]{24}\.(?:zip|tar\.gz|tgz))(?:@sha256:([a-f0-9]{64}))?$/';
    public const DEFAULT_ARCHIVE_MB = 200;
    public const UNPACKED_BYTES = 1073741824;
    public const MAX_ENTRIES = 20000;

    public function __construct(private Cells $cells, private StreamRelay $relay, private SignedLinks $links, private FileGateway $files, private Audit $audit)
    {
    }

    /** @return array{id: string, sha256: ?string}|null */
    public static function parseRef(?string $ref): ?array
    {
        return $ref !== null && preg_match(self::REF, $ref, $m) === 1 ? ['id' => $m[1], 'sha256' => $m[2] ?? null] : null;
    }

    public static function ref(string $id, ?string $sha256): string
    {
        return 'upload:'.$id.($sha256 === null ? '' : '@sha256:'.$sha256);
    }

    /** The limits of an archive for this service: the system setting for the file, and the plan (disk of the cell) for what it unpacks to. @return array{maxArchiveBytes: int, maxUnpackedBytes: int, maxEntries: int} */
    public function limits(Service $service): array
    {
        $diskBytes = (int) ($service->getEnvironment()->cellLimits()['diskGB'] ?? 1) * 1073741824;

        return [
            'maxArchiveBytes' => $this->files->limit('deployUploadLimitMB', self::DEFAULT_ARCHIVE_MB) * 1048576,
            'maxUnpackedBytes' => max(67108864, min(self::UNPACKED_BYTES, intdiv($diskBytes, 2))),
            'maxEntries' => self::MAX_ENTRIES,
        ];
    }

    /**
     * Prepares the upload of ONE archive.
     *
     * @return array{uploadId: string, url: string, method: string, expiresAt: string, maxBytes: int}
     *
     * @throws ProblemException 409 files.stream_unavailable, 413 files.too_large, 422 validation.failed
     */
    public function link(Service $service, string $fileName, ?int $sizeBytes, User $user): array
    {
        $format = match (true) {
            (bool) preg_match('/\.zip$/i', $fileName) => 'zip',
            (bool) preg_match('/\.(tar\.gz|tgz)$/i', $fileName) => 'tar.gz',
            default => throw ProblemException::invalid('fileName', '.zip, .tar.gz or .tgz'),
        };
        $this->relay->enabled() || throw ProblemException::conflict('files.stream_unavailable');
        $limits = $this->limits($service);
        $sizeBytes !== null && $sizeBytes > $limits['maxArchiveBytes'] && throw new ProblemException(413, 'files.too_large', ['maxBytes' => $limits['maxArchiveBytes']]);
        $id = bin2hex(random_bytes(12)).($format === 'zip' ? '.zip' : '.tar.gz');

        $result = HostingErrors::guard(fn () => $this->cells->call($service, 'workload.upload.prepare', ['name' => $id, 'maxBytes' => $limits['maxArchiveBytes']]));
        $token = $this->relay->register($service->getEnvironment()->getProject()->getNode(), StreamRelay::UPLOAD, (string) ($result['ticket'] ?? ''), $limits['maxArchiveBytes']);
        $this->audit->record($user->getEmail(), 'service.package_upload_authorized', $service->getEnvironment()->cellId(), ['serviceId' => $service->getId(), 'environmentId' => $service->getEnvironment()->getId(), 'uploadId' => $id, 'maxBytes' => $limits['maxArchiveBytes']], $service->getEnvironment()->getSubscription());

        return ['uploadId' => $id, 'url' => $this->links->url('download', '/stream/upload/'.$token), 'method' => 'POST', 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + SignedLinks::TTL), 'maxBytes' => $limits['maxArchiveBytes']];
    }

    /**
     * Looks into an uploaded archive without unpacking it: checks and the detected start command.
     *
     * @return array<string, mixed> `format`, `entries`, `unpackedBytes`, `archiveBytes`, `stripPrefix`, `start` (words or null), `startCommand` (line or null), `startSource`, `candidates`, `nodeHint`, `hasPackageJson`, `hasDependencies`
     *
     * @throws ProblemException 404 upload.not_found, 422 files.archive_unsafe, 422 validation.failed
     */
    public function inspect(Service $service, string $uploadId): array
    {
        preg_match(self::ID_PATTERN, $uploadId) === 1 || throw ProblemException::invalid('uploadId', 'an id from createServiceUpload');
        $r = HostingErrors::guard(fn () => $this->cells->call($service, 'workload.upload.inspect', ['name' => $uploadId, 'limits' => $this->limits($service)]));
        $start = is_array($r['start'] ?? null) && $r['start'] !== [] ? array_values($r['start']) : null;

        return [
            'format' => (string) ($r['format'] ?? ''), 'entries' => (int) ($r['entries'] ?? 0), 'unpackedBytes' => (int) ($r['unpackedBytes'] ?? 0), 'archiveBytes' => (int) ($r['archiveBytes'] ?? 0),
            'stripPrefix' => (string) ($r['stripPrefix'] ?? ''), 'start' => $start, 'startCommand' => $start === null ? null : implode(' ', $start), 'startSource' => (string) ($r['startSource'] ?? 'none'),
            'candidates' => array_values($r['candidates'] ?? []), 'nodeHint' => ($r['nodeHint'] ?? '') === '' ? null : (string) $r['nodeHint'],
            'hasPackageJson' => (bool) ($r['hasPackageJson'] ?? false), 'hasDependencies' => (bool) ($r['hasDependencies'] ?? false),
        ];
    }
}
