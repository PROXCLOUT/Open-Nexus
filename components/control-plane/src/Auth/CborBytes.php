<?php

declare(strict_types=1);

namespace App\Auth;

/** Marks a PHP string as a CBOR byte string for `Cbor::encode()` */
final readonly class CborBytes
{
    public function __construct(public string $bytes)
    {
    }
}
