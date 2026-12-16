<?php

declare(strict_types=1);

namespace Loppep\PeppolDirectoryClient\Tests\Unit\Exception;

use Loppep\PeppolDirectoryClient\Data\IdType;
use Loppep\PeppolDirectoryClient\Exception\DnsLookupFailed;
use Loppep\PeppolDirectoryClient\Exception\HttpRequestFailed;
use Loppep\PeppolDirectoryClient\Exception\ParticipantLookupFailed;
use Loppep\PeppolDirectoryClient\Tests\TestCase;
use RuntimeException;

class ExceptionTest extends TestCase
{
    public function test_http_request_failed_keeps_the_message_the_client_always_threw(): void
    {
        $exception = new HttpRequestFailed('https://directory.peppol.eu/search/1.0/xml?q=x', 503);

        $this->assertInstanceOf(RuntimeException::class, $exception);
        $this->assertSame('Failed to fetch URL: https://directory.peppol.eu/search/1.0/xml?q=x, status code: 503', $exception->getMessage());
        $this->assertSame('https://directory.peppol.eu/search/1.0/xml?q=x', $exception->getUrl());
        $this->assertSame(503, $exception->getStatusCode());
    }

    public function test_participant_lookup_failed_names_the_participant_and_the_reason(): void
    {
        $participantId = new IdType('iso6523-actorid-upis', '0208:0123456789');
        $previous = new RuntimeException('timeout');

        $exception = ParticipantLookupFailed::because($participantId, 'the SMP could not be reached', $previous);

        $this->assertInstanceOf(RuntimeException::class, $exception);
        $this->assertSame(
            'Could not verify Peppol participant iso6523-actorid-upis::0208:0123456789: the SMP could not be reached',
            $exception->getMessage()
        );
        $this->assertSame($participantId, $exception->getParticipantId());
        $this->assertSame($previous, $exception->getPrevious());
        $this->assertSame(0, $exception->getCode());
    }

    public function test_dns_lookup_failed_names_the_hostname(): void
    {
        $exception = DnsLookupFailed::forHostname('example.org.');

        $this->assertInstanceOf(RuntimeException::class, $exception);
        $this->assertSame('The DNS lookup for example.org. failed', $exception->getMessage());
    }
}
