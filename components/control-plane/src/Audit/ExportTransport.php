<?php

declare(strict_types=1);

namespace App\Audit;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/** A place the audit copy outside the server can be written to (`s3` with Object Lock, `sftp`, `https` receiver). The credentials only ever allow writing. */
#[AutoconfigureTag('app.audit_export')]
interface ExportTransport
{
    /** `s3`, `sftp` or `https` */
    public function type(): string;

    /**
     * Reachable? Writable? Is deleting refused (delete protection)? Are the credentials write-only? A test object is written and a deletion is attempted.
     *
     * @param array{target: array<string, mixed>, credentials: array<string, string>} $config
     *
     * @return list<array{id: string, ok: bool, detail?: string}> checks `reachable`, `write`, `delete_protected`, `credentials_write_only`
     */
    public function check(array $config): array;

    /**
     * @param array{target: array<string, mixed>, credentials: array<string, string>} $config
     *
     * @throws \RuntimeException when the object could not be written
     */
    public function write(array $config, string $name, string $content): void;
}
