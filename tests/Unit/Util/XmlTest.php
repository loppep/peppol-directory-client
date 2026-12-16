<?php

declare(strict_types=1);

namespace Loppep\PeppolDirectoryClient\Tests\Unit\Util;

use Loppep\PeppolDirectoryClient\Tests\TestCase;
use Loppep\PeppolDirectoryClient\Util\Xml;
use Nyholm\Psr7\Response;
use RuntimeException;
use SimpleXMLElement;

use function array_map;
use function libxml_clear_errors;
use function libxml_get_errors;
use function libxml_use_internal_errors;
use function restore_error_handler;
use function set_error_handler;
use function simplexml_load_string;

class XmlTest extends TestCase
{
    public function test_it_strips_prefixed_and_default_namespaces(): void
    {
        $xml = $this->parse(
            '<ns2:ServiceGroup xmlns="http://www.w3.org/2005/08/addressing" xmlns:ns2="urn:smp">'
            . '<ns2:ServiceMetadataReference href="https://smp.example/a"/></ns2:ServiceGroup>'
        );

        $this->assertSame('ServiceGroup', $xml->getName());
        $this->assertCount(1, $xml->xpath('//ServiceMetadataReference'));
    }

    public function test_it_strips_single_quoted_namespace_declarations(): void
    {
        $xml = $this->parse("<ServiceGroup xmlns='urn:smp'><ServiceMetadataReference href='x'/></ServiceGroup>");

        $this->assertCount(1, $xml->xpath('//ServiceMetadataReference'));
    }

    public function test_it_strips_namespace_declarations_with_whitespace_around_the_equals_sign(): void
    {
        $xml = $this->parse('<ServiceGroup xmlns = "urn:smp"><ServiceMetadataReference href="x"/></ServiceGroup>');

        $this->assertCount(1, $xml->xpath('//ServiceMetadataReference'));
    }

    public function test_it_strips_prefixes_containing_dots_and_hyphens(): void
    {
        $xml = $this->parse(
            '<smp-v1.0:ServiceGroup xmlns:smp-v1.0="urn:smp"><smp-v1.0:ServiceMetadataReference href="x"/></smp-v1.0:ServiceGroup>'
        );

        $this->assertSame('ServiceGroup', $xml->getName());
        $this->assertCount(1, $xml->xpath('//ServiceMetadataReference'));
    }

    public function test_it_keeps_attribute_values_that_contain_colons(): void
    {
        $xml = $this->parse('<r xmlns="urn:r"><id scheme="iso6523-actorid-upis">0208:0123456789</id></r>');

        $this->assertSame('iso6523-actorid-upis', (string)$xml->id->attributes()['scheme']);
        $this->assertSame('0208:0123456789', (string)$xml->id);
    }

    public function test_it_throws_on_invalid_xml(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The response body is not valid XML');

        $this->parse('not xml');
    }

    public function test_it_throws_on_an_empty_body(): void
    {
        $this->expectException(RuntimeException::class);

        $this->parse('');
    }

    public function test_it_reads_a_body_that_was_already_read(): void
    {
        $response = new Response(200, [], '<resultlist/>');
        $response->getBody()->getContents();

        $this->assertSame('resultlist', Xml::fromResponse($response)->getName());
    }

    public function test_invalid_xml_does_not_raise_a_php_warning(): void
    {
        $previousUseInternalErrors = libxml_use_internal_errors(false);
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });

        try {
            $this->parse('not xml');
        } catch (RuntimeException $exception) {
        } finally {
            restore_error_handler();
            libxml_use_internal_errors($previousUseInternalErrors);
        }

        $this->assertSame([], $warnings);
    }

    public function test_parsing_keeps_the_applications_own_libxml_errors(): void
    {
        $previousUseInternalErrors = libxml_use_internal_errors(true);
        libxml_clear_errors();
        simplexml_load_string('<unclosed');
        $applicationError = libxml_get_errors()[0]->message;

        try {
            $this->parse('<valid/>');
            $this->parse('not xml');
        } catch (RuntimeException $exception) {
        }

        $this->assertSame($applicationError, libxml_get_errors()[0]->message);

        libxml_clear_errors();
        libxml_use_internal_errors($previousUseInternalErrors);
    }

    public function test_elements_returns_every_sibling_of_a_repeated_element(): void
    {
        $xml = $this->parse('<r><match>1</match><other/><match>2</match><match>3</match></r>');

        $this->assertSame(['1', '2', '3'], array_map('strval', Xml::elements($xml->match)));
    }

    public function test_elements_returns_an_empty_list_for_a_missing_element(): void
    {
        $this->assertSame([], Xml::elements($this->parse('<r/>')->match));
    }

    private function parse(string $body): SimpleXMLElement
    {
        return Xml::fromResponse(new Response(200, [], $body));
    }
}
