<?php

declare(strict_types=1);

namespace Loppep\PeppolDirectoryClient\Exception;

use RuntimeException;

class DnsLookupFailed extends RuntimeException
{
    /**
     * @param string $hostname
     * @return DnsLookupFailed
     */
    public static function forHostname(string $hostname): DnsLookupFailed
    {
        return new DnsLookupFailed("The DNS lookup for {$hostname} failed");
    }
}
