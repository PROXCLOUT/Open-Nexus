<?php

declare(strict_types=1);

namespace App\Tests\Monitoring;

use App\Monitoring\Probe;
use App\Monitoring\ProbeResult;

/** The network seam of monitoring for tests: answers what the test says, per target host (default: everything is fine), and remembers every call. */
final class FakeProbe implements Probe
{
    /** @var array<string, ProbeResult> host => answer */
    private array $answers = [];
    private ?ProbeResult $default = null;
    /** @var list<array{type: string, spec: array<string, mixed>, allowPrivate: bool}> */
    public array $calls = [];

    public function answer(string $host, ProbeResult $result): void
    {
        $this->answers[$host] = $result;
    }

    public function everything(ProbeResult $result): void
    {
        $this->default = $result;
        $this->answers = [];
    }

    public function run(string $type, array $spec, bool $allowPrivate): ProbeResult
    {
        $this->calls[] = ['type' => $type, 'spec' => $spec, 'allowPrivate' => $allowPrivate];
        $host = isset($spec['url']) ? (string) parse_url((string) $spec['url'], PHP_URL_HOST) : (string) ($spec['host'] ?? '');

        return $this->answers[$host] ?? $this->default ?? new ProbeResult(true, 42, 200);
    }
}
