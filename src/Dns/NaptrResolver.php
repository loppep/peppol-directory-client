<?php

declare(strict_types=1);

namespace Loppep\PeppolDirectoryClient\Dns;

interface NaptrResolver
{
    /**
     * Returns the NAPTR records for a hostname in the format of dns_get_record(), or an empty array when there are none.
     * Throw when the lookup itself fails, so that a failure is not mistaken for a participant without records.
     *
     * @param string $hostname
     * @return array<int, array{
     *     order?: int,
     *     pref?: int,
     *     flags?: string,
     *     services?: string,
     *     regex?: string,
     *     replacement?: string
     * }>
     */
    public function resolve(string $hostname): array;
}
