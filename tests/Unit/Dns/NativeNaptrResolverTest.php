<?php

declare(strict_types=1);

namespace Loppep\PeppolDirectoryClient\Tests\Unit\Dns;

use Loppep\PeppolDirectoryClient\Dns\NativeNaptrResolver;
use Loppep\PeppolDirectoryClient\Exception\DnsLookupFailed;
use Loppep\PeppolDirectoryClient\Tests\TestCase;

use function error_reporting;
use function restore_error_handler;
use function set_error_handler;

class NativeNaptrResolverTest extends TestCase
{
    public function test_a_failed_lookup_throws_and_raises_no_warning(): void
    {
        $warnings = [];

        // Like the Laravel and Symfony handlers, which turn warnings into exceptions unless they are silenced.
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            if ((error_reporting() & $level) !== 0) {
                $warnings[] = $message;
            }

            return true;
        });

        try {
            (new NativeNaptrResolver())->resolve('invalid..hostname');
            $this->fail('Expected a DNS lookup failure');
        } catch (DnsLookupFailed $exception) {
            $this->assertSame('The DNS lookup for invalid..hostname failed', $exception->getMessage());
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $warnings);
    }

    public function test_it_returns_every_record_of_a_successful_lookup(): void
    {
        $records = [
            ['host' => 'example.org', 'type' => 'NAPTR', 'regex' => '!.*!https://smp-one.example!'],
            ['host' => 'example.org', 'type' => 'NAPTR', 'regex' => '!.*!https://smp-two.example!'],
        ];

        $this->assertSame($records, $this->resolverAnswering($records)->resolve('example.org'));
    }

    public function test_a_hostname_without_records_gives_no_records(): void
    {
        $this->assertSame([], $this->resolverAnswering([])->resolve('example.org'));
    }

    /**
     * @param array<int, array<string, mixed>> $records
     */
    private function resolverAnswering(array $records): NativeNaptrResolver
    {
        return new class ($records) extends NativeNaptrResolver {
            /**
             * @var array<int, array<string, mixed>>
             */
            private array $records;

            /**
             * @param array<int, array<string, mixed>> $records
             */
            public function __construct(array $records)
            {
                $this->records = $records;
            }

            protected function query(string $hostname): ?array
            {
                return $this->records;
            }
        };
    }
}
