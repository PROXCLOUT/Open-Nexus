<?php

declare(strict_types=1);

namespace App\Domain;

/** Looks up DNS records; tests replace it with a fake. */
interface DnsResolver
{
    /** @return list<string> all TXT strings of the name, empty when none or the lookup fails */
    public function txt(string $name): array;
}
