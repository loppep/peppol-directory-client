<?php

declare(strict_types=1);

namespace Loppep\PeppolDirectoryClient\Data;

use JsonException;
use JsonSerializable;
use Loppep\PeppolDirectoryClient\Util\Xml;
use SimpleXMLElement;

use function array_map;
use function json_decode;
use function json_encode;

class SearchResult implements JsonSerializable
{
    /**
     * The Directory only serves results up to this index, whatever the total.
     */
    public const MAX_RESULT_INDEX = 1000;

    /**
     * @var array<int, MatchType>
     */
    public array $matches;

    /**
     * @var int
     */
    public int $totalResultCount;

    /**
     * @var int
     */
    public int $pageIndex;

    /**
     * @var int
     */
    public int $pageSize;

    /**
     * @param array<int, MatchType> $matches
     * @param int $totalResultCount
     * @param int $pageIndex
     * @param int $pageSize
     */
    public function __construct(
        array $matches,
        int $totalResultCount,
        int $pageIndex,
        int $pageSize
    ) {
        $this->matches = $matches;
        $this->totalResultCount = $totalResultCount;
        $this->pageIndex = $pageIndex;
        $this->pageSize = $pageSize;
    }

    /**
     * @param SimpleXMLElement $element the resultlist element of a Directory search response
     * @return SearchResult
     */
    public static function fromXml(SimpleXMLElement $element): SearchResult
    {
        $attributes = $element->attributes();

        return new SearchResult(
            array_map(
                static fn(SimpleXMLElement $match): MatchType => MatchType::fromXml($match),
                Xml::elements($element->match),
            ),
            (int)$attributes['total-result-count'],
            (int)$attributes['result-page-index'],
            (int)$attributes['result-page-count'],
        );
    }

    /**
     * @param array $array
     * @return SearchResult
     */
    public static function fromArray(array $array): SearchResult
    {
        return new SearchResult(
            array_map(
                static fn(array $match): MatchType => MatchType::fromArray($match),
                $array['matches'],
            ),
            $array['totalResultCount'],
            $array['pageIndex'],
            $array['pageSize'],
        );
    }

    /**
     * Whether the next page, with the same page size, exists and can be fetched from the Directory.
     *
     * @return bool
     */
    public function hasMorePages(): bool
    {
        $nextFirstIndex = ($this->pageIndex + 1) * $this->pageSize;

        if ($nextFirstIndex >= $this->totalResultCount) {
            return false;
        }

        return $nextFirstIndex + $this->pageSize - 1 <= self::MAX_RESULT_INDEX;
    }

    /**
     * @param array<int, MatchType> $matches
     * @return SearchResult
     */
    public function withMatches(array $matches): SearchResult
    {
        return new SearchResult(
            $matches,
            $this->totalResultCount,
            $this->pageIndex,
            $this->pageSize,
        );
    }

    /**
     * @return array
     * @throws JsonException
     */
    public function toArray(): array
    {
        return json_decode(
            json_encode(
                $this,
                JSON_THROW_ON_ERROR
            ),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
    }

    /**
     * @return array
     */
    public function jsonSerialize(): array
    {
        return [
            'matches' => $this->matches,
            'totalResultCount' => $this->totalResultCount,
            'pageIndex' => $this->pageIndex,
            'pageSize' => $this->pageSize,
        ];
    }
}
