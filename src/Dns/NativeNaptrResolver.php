<?php

declare(strict_types=1);

namespace Loppep\PeppolDirectoryClient\Dns;

use Loppep\PeppolDirectoryClient\Exception\DnsLookupFailed;

use function dns_get_record;
use function is_array;

class NativeNaptrResolver implements NaptrResolver
{
    /**
     * @param string $hostname
     * @return array<int, array<string, mixed>>
     * @throws DnsLookupFailed when the resolver fails; a hostname without records returns an empty array
     */
    public function resolve(string $hostname): array
    {
        $records = $this->query($hostname);

        if ($records === null) {
            throw DnsLookupFailed::forHostname($hostname);
        }

        return $records;
    }

    /**
     * @param string $hostname
     * @return array<int, array<string, mixed>>|null null when the lookup failed
     */
    protected function query(string $hostname): ?array
    {
        // A failing lookup also raises a warning, which frameworks turn into an exception. The return value says enough.
        $records = @dns_get_record($hostname, DNS_NAPTR);

        return is_array($records) ? $records : null;
    }
}
