<?php

declare(strict_types=1);

namespace Loppep\PeppolDirectoryClient\Tests\Fakes;

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * A PSR-18 client that is not also a request factory.
 */
class PlainHttpClient implements ClientInterface
{
    private FakeHttpClient $inner;

    public function __construct(FakeHttpClient $inner)
    {
        $this->inner = $inner;
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        return $this->inner->sendRequest($request);
    }
}
