<?php

declare(strict_types=1);

namespace Loppep\PeppolDirectoryClient\Tests\Fakes;

use Nyholm\Psr7\Request;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;
use RuntimeException;

class FakeNetworkException extends RuntimeException implements NetworkExceptionInterface
{
    public function getRequest(): RequestInterface
    {
        return new Request('GET', 'https://example.org');
    }
}
