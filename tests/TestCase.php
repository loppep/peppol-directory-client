<?php

declare(strict_types=1);

namespace Loppep\PeppolDirectoryClient\Tests;

use Loppep\PeppolDirectoryClient\Util\Xml;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\TestCase as BaseTestCase;
use SimpleXMLElement;

use function file_get_contents;

abstract class TestCase extends BaseTestCase
{
    protected function fixture(string $name): string
    {
        return (string)file_get_contents(__DIR__ . "/Fixtures/{$name}");
    }

    protected function fixtureXml(string $name): SimpleXMLElement
    {
        return Xml::fromResponse(new Response(200, [], $this->fixture($name)));
    }
}
