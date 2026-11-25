<?php

declare(strict_types=1);

namespace App\Hosting\Dns;

/** Public DNS lookups for zone and deliverability checks (delegation, mail records); tests replace it with a fake. */
interface Lookup
{
    /** @return list<string> nameservers (lower case, no trailing dot) of the domain, empty when none or the lookup fails */
    public function nameservers(string $domain): array;

    /**
     * @param 'A'|'AAAA'|'MX'|'TXT'|'CNAME'|'NS' $type
     *
     * @return list<string> the data of the records: TXT strings joined per record, MX as "<priority> <host>", hosts without trailing dot
     */
    public function records(string $name, string $type): array;

    /** @return list<string> host names (lower case, no trailing dot) of the PTR records of the IP address, empty when none or the lookup fails */
    public function ptr(string $ip): array;
}
