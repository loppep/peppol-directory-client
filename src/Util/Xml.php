<?php

declare(strict_types=1);

namespace Loppep\PeppolDirectoryClient\Util;

use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use SimpleXMLElement;

use function iterator_to_array;
use function preg_replace;
use function simplexml_load_string;

class Xml
{
    /**
     * @param ResponseInterface $response
     * @return SimpleXMLElement
     * @throws RuntimeException when the response body is not valid XML
     */
    public static function fromResponse(ResponseInterface $response): SimpleXMLElement
    {
        $body = (string)$response->getBody();

        // The flags keep libxml quiet without touching the application's own libxml error state.
        $xml = simplexml_load_string(
            self::removeNamespaces($body),
            SimpleXMLElement::class,
            LIBXML_NOERROR | LIBXML_NOWARNING
        );

        if ($xml === false) {
            throw new RuntimeException('The response body is not valid XML');
        }

        return $xml;
    }

    /**
     * Returns every sibling of a repeated element, e.g. Xml::elements($xml->match).
     * SimpleXML property access only yields the first element when it is used directly.
     *
     * @param SimpleXMLElement $elements
     * @return array<int, SimpleXMLElement>
     */
    public static function elements(SimpleXMLElement $elements): array
    {
        return iterator_to_array($elements, false);
    }

    /**
     * @param string $xml
     * @return string
     */
    private static function removeNamespaces(string $xml): string
    {
        $withoutNamespaces = preg_replace(
            [
                '/\sxmlns(?::[\w.\-]+)?\s*=\s*(?:"[^"]*"|\'[^\']*\')/i',
                '/(<\/?)[\w.\-]+:/',
            ],
            [
                '',
                '$1',
            ],
            $xml
        );

        return $withoutNamespaces ?? $xml;
    }
}
