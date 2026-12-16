<?php

declare(strict_types=1);

namespace Loppep\PeppolDirectoryClient\Tests\Fakes;

use Nyholm\Psr7\Request;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

use function array_shift;
use function count;
use function strpos;

/**
 * Answers requests from a list of responses per URL prefix. Each request takes the next item for its prefix;
 * the last item keeps answering once the list is used up. An item can be a response or an exception to throw.
 */
class FakeHttpClient implements ClientInterface, RequestFactoryInterface
{
    /** @var array<int, string> */
    public array $requestedUrls = [];

    public int $createdRequests = 0;

    /** @var array<string, array<int, ResponseInterface|Throwable>> */
    private array $responses = [];

    /**
     * @param string $urlPrefix
     * @param ResponseInterface|Throwable ...$responses
     * @return $this
     */
    public function on(string $urlPrefix, ...$responses): self
    {
        $this->responses[$urlPrefix] = $responses;

        return $this;
    }

    public function createRequest(string $method, $uri): RequestInterface
    {
        $this->createdRequests++;

        return new Request($method, $uri);
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $url = (string)$request->getUri();

        $this->requestedUrls[] = $url;

        foreach ($this->responses as $urlPrefix => &$responses) {
            if (strpos($url, $urlPrefix) !== 0) {
                continue;
            }

            $response = count($responses) > 1 ? array_shift($responses) : $responses[0];

            if ($response instanceof Throwable) {
                throw $response;
            }

            return $response;
        }

        throw new RuntimeException("No fake response for {$url}");
    }
}
