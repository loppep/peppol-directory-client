<?php

declare(strict_types=1);

namespace Loppep\PeppolDirectoryClient\Tests\Fakes;

use Nyholm\Psr7\Request;
use Psr\Http\Client\RequestExceptionInterface;
use Psr\Http\Message\RequestInterface;
use RuntimeException;

class FakeRequestException extends RuntimeException implements RequestExceptionInterface
{
    public function getRequest(): RequestInterface
    {
        return new Request('GET', 'https://example.org');
    }
}
