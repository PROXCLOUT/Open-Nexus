<?php

declare(strict_types=1);

namespace App\Tests\Nexusd;

use App\Nexusd\NexusdException;
use PHPUnit\Framework\TestCase;

/** An operation the backend of the node does not have (yet) is a clear, final answer: no endless retries (Q19). */
final class NotImplementedTest extends TestCase
{
    public function testTheMarkerOfTheIncusBackendIsNotRetryable(): void
    {
        $e = new NexusdException('backend.error', 500, 'platform.cell.ensure role x not implemented in incus backend');
        self::assertTrue($e->isNotImplemented());
        self::assertFalse($e->isRetryable());
        self::assertSame('op.not_implemented', $e->publicCode());
        self::assertSame('op.not_implemented', (new NexusdException('op.not_implemented', 501))->publicCode());
        self::assertFalse((new NexusdException('op.not_implemented', 501))->isRetryable());
    }

    public function testOtherBackendErrorsStayRetryable(): void
    {
        $e = new NexusdException('backend.error', 500, 'incus operation failed: timeout');
        self::assertFalse($e->isNotImplemented());
        self::assertTrue($e->isRetryable());
        self::assertSame('backend.error', $e->publicCode());
        self::assertTrue((new NexusdException('nexusd.unavailable'))->isRetryable());
    }
}
