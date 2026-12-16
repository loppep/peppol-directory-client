<?php

declare(strict_types=1);

namespace Loppep\PeppolDirectoryClient\Tests\Unit\Data;

use Loppep\PeppolDirectoryClient\Data\IdType;
use Loppep\PeppolDirectoryClient\Data\MatchType;
use Loppep\PeppolDirectoryClient\Data\SearchResult;
use Loppep\PeppolDirectoryClient\Tests\TestCase;

use function simplexml_load_string;

class SearchResultTest extends TestCase
{
    public function test_it_reads_the_matches_and_paging_from_xml(): void
    {
        $xml = $this->fixtureXml('directory-search-multiple.xml');

        $searchResult = SearchResult::fromXml($xml);

        $this->assertEquals([MatchType::fromXml($xml->match[0]), MatchType::fromXml($xml->match[1])], $searchResult->matches);
        $this->assertSame(1179, $searchResult->totalResultCount);
        $this->assertSame(3, $searchResult->pageIndex);
        $this->assertSame(2, $searchResult->pageSize);
    }

    public function test_an_empty_result_list_has_no_matches(): void
    {
        $searchResult = SearchResult::fromXml(simplexml_load_string('<resultlist total-result-count="0" result-page-index="0" result-page-count="20"/>'));

        $this->assertEquals(new SearchResult([], 0, 0, 20), $searchResult);
    }

    public function test_it_serializes_to_the_documented_keys(): void
    {
        $match = MatchType::unregistered(new IdType('iso6523-actorid-upis', '0208:0123456789'));

        $this->assertSame(
            [
                'matches' => [$match->toArray()],
                'totalResultCount' => 41,
                'pageIndex' => 1,
                'pageSize' => 20,
            ],
            (new SearchResult([$match], 41, 1, 20))->toArray()
        );
    }

    public function test_it_restores_from_to_array(): void
    {
        $searchResult = SearchResult::fromXml($this->fixtureXml('directory-search-multiple.xml'));

        $this->assertEquals($searchResult, SearchResult::fromArray($searchResult->toArray()));
    }

    public function test_with_matches_returns_a_copy_with_only_the_matches_replaced(): void
    {
        $searchResult = new SearchResult([], 41, 1, 20);
        $matches = [MatchType::unregistered(new IdType('iso6523-actorid-upis', '0208:0123456789'))];

        $copy = $searchResult->withMatches($matches);

        $this->assertNotSame($searchResult, $copy);
        $this->assertEquals(new SearchResult($matches, 41, 1, 20), $copy);
        $this->assertSame([], $searchResult->matches);
    }

    /**
     * @dataProvider pages
     */
    public function test_it_knows_whether_a_next_page_can_be_fetched(int $totalResultCount, int $pageIndex, int $pageSize, bool $hasMorePages): void
    {
        $this->assertSame($hasMorePages, (new SearchResult([], $totalResultCount, $pageIndex, $pageSize))->hasMorePages());
    }

    /**
     * @return array<string, array{int, int, int, bool}>
     */
    public function pages(): array
    {
        return [
            'no results' => [0, 0, 20, false],
            'everything on the first page' => [20, 0, 20, false],
            'one more result' => [21, 0, 20, true],
            'last page' => [41, 2, 20, false],
            'second to last page' => [41, 1, 20, true],
            'next page ends exactly on the last served index' => [5000, 89, 11, true],
            'next page would end past the last served index' => [5000, 90, 11, false],
            'one result per page up to the last served index' => [5000, 999, 1, true],
            'one result per page past the last served index' => [5000, 1000, 1, false],
        ];
    }
}
