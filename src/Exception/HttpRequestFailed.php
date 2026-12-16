<?php

declare(strict_types=1);

namespace Loppep\PeppolDirectoryClient\Exception;

use RuntimeException;

class HttpRequestFailed extends RuntimeException
{
    /**
     * @var string
     */
    private string $url;

    /**
     * @var int
     */
    private int $statusCode;

    /**
     * @param string $url
     * @param int $statusCode
     */
    public function __construct(string $url, int $statusCode)
    {
        parent::__construct("Failed to fetch URL: {$url}, status code: {$statusCode}");

        $this->url = $url;
        $this->statusCode = $statusCode;
    }

    /**
     * @return string
     */
    public function getUrl(): string
    {
        return $this->url;
    }

    /**
     * @return int
     */
    public function getStatusCode(): int
    {
        return $this->statusCode;
    }
}
