<?php

declare(strict_types=1);

namespace Loppep\PeppolDirectoryClient\Tests\Fakes;

use Loppep\PeppolDirectoryClient\Dns\NaptrResolver;
use Throwable;

class FakeNaptrResolver implements NaptrResolver
{
    /** @var array<int, string> */
    public array $resolvedHostnames = [];

    /** @var array<string, array<int, array<string, mixed>>> */
    private array $records = [];

    private ?Throwable $exception = null;

    /**
     * @param string $hostname
     * @param array<int, array<string, mixed>> $records
     * @return $this
     */
    public function on(string $hostname, array $records): self
    {
        $this->records[$hostname] = $records;

        return $this;
    }

    public function failWith(Throwable $exception): self
    {
        $this->exception = $exception;

        return $this;
    }

    public function resolve(string $hostname): array
    {
        $this->resolvedHostnames[] = $hostname;

        if ($this->exception !== null) {
            throw $this->exception;
        }

        return $this->records[$hostname] ?? [];
    }

    /**
     * @param string $regex
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    public static function smpRecord(string $regex, array $overrides = []): array
    {
        return $overrides + [
            'host' => 'example',
            'class' => 'IN',
            'ttl' => 60,
            'type' => 'NAPTR',
            'order' => 100,
            'pref' => 10,
            'flags' => 'U',
            'services' => 'Meta:SMP',
            'regex' => $regex,
            'replacement' => '.',
        ];
    }
}
