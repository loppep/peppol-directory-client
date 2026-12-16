<?php

declare(strict_types=1);

namespace Loppep\PeppolDirectoryClient\Tests\Unit\Data;

use Loppep\PeppolDirectoryClient\Data\EntityType;
use Loppep\PeppolDirectoryClient\Data\IdType;
use Loppep\PeppolDirectoryClient\Data\MatchType;
use Loppep\PeppolDirectoryClient\Data\NameType;
use Loppep\PeppolDirectoryClient\Tests\TestCase;

use function json_decode;
use function json_encode;

class MatchTypeTest extends TestCase
{
    public function test_it_reads_every_document_type_and_entity_from_xml(): void
    {
        $match = MatchType::fromXml($this->fixtureXml('directory-search-multiple.xml')->match);

        $this->assertEquals(new IdType('iso6523-actorid-upis', '0208:0123456789'), $match->participantId);
        $this->assertEquals(
            [
                new IdType('busdox-docid-qns', 'urn:example:invoice::2.1'),
                new IdType('busdox-docid-qns', 'urn:example:creditnote::2.1'),
            ],
            $match->docTypeId
        );
        $this->assertCount(2, $match->entity);
        $this->assertEquals(EntityType::fromXml($this->fixtureXml('directory-search-multiple.xml')->match->entity[1]), $match->entity[1]);
        $this->assertTrue($match->registered);
        $this->assertNull($match->smpUrl);
    }

    public function test_a_match_without_document_types_or_entities_has_empty_lists(): void
    {
        $match = MatchType::fromXml($this->fixtureXml('directory-search-multiple.xml')->match[1]);

        $this->assertSame([], $match->docTypeId);
        $this->assertCount(1, $match->entity);
    }

    public function test_unregistered_keeps_only_the_participant_id(): void
    {
        $participantId = new IdType('iso6523-actorid-upis', '0208:0123456789');

        $this->assertEquals(new MatchType($participantId, [], [], false, null), MatchType::unregistered($participantId));
    }

    public function test_with_doc_type_id_returns_a_copy_with_only_the_document_types_replaced(): void
    {
        $match = $this->match();
        $docTypeIds = [new IdType('busdox-docid-qns', 'urn:example:order::2.1')];

        $copy = $match->withDocTypeId($docTypeIds);

        $this->assertNotSame($match, $copy);
        $this->assertEquals(new MatchType($match->participantId, $docTypeIds, $match->entity, false, 'https://smp.example'), $copy);
        $this->assertEquals($this->match(), $match);
    }

    public function test_with_smp_url_returns_a_copy_with_only_the_smp_url_replaced(): void
    {
        $match = $this->match();

        $copy = $match->withSmpUrl('https://other-smp.example');

        $this->assertNotSame($match, $copy);
        $this->assertEquals(
            new MatchType($match->participantId, $match->docTypeId, $match->entity, false, 'https://other-smp.example'),
            $copy
        );
        $this->assertEquals($this->match(), $match);
    }

    public function test_it_supports_a_document_type_only_when_scheme_and_value_match(): void
    {
        $match = $this->match();

        $this->assertTrue($match->supportsDocTypeId(new IdType('busdox-docid-qns', 'urn:example:creditnote::2.1')));
        $this->assertFalse($match->supportsDocTypeId(new IdType('busdox-docid-qns', 'urn:example:order::2.1')));
        $this->assertFalse($match->supportsDocTypeId(new IdType('other-scheme', 'urn:example:invoice::2.1')));
        $this->assertFalse(MatchType::unregistered($match->participantId)->supportsDocTypeId($match->docTypeId[0]));
    }

    public function test_it_serializes_to_the_documented_keys(): void
    {
        $this->assertSame(
            [
                'participantId' => ['scheme' => 'iso6523-actorid-upis', 'value' => '0208:0123456789'],
                'docTypeId' => [
                    ['scheme' => 'busdox-docid-qns', 'value' => 'urn:example:invoice::2.1'],
                    ['scheme' => 'busdox-docid-qns', 'value' => 'urn:example:creditnote::2.1'],
                ],
                'entity' => [
                    [
                        'name' => [['name' => 'Example Company', 'language' => null]],
                        'countryCode' => 'BE',
                        'geoInfo' => null,
                        'identifier' => [],
                        'website' => null,
                        'contact' => [],
                        'regDate' => '2025-04-01',
                        'additionalInfo' => null,
                        'deleted' => false,
                    ],
                ],
                'registered' => false,
                'smpUrl' => 'https://smp.example',
            ],
            $this->match()->toArray()
        );
    }

    public function test_to_array_matches_the_json_representation(): void
    {
        $match = $this->match();

        $this->assertSame(json_decode(json_encode($match), true), $match->toArray());
    }

    public function test_it_restores_from_to_array(): void
    {
        $match = $this->match();

        $this->assertEquals($match, MatchType::fromArray($match->toArray()));
    }

    public function test_it_restores_arrays_cached_before_smp_url_existed(): void
    {
        $cached = $this->match()->toArray();
        unset($cached['smpUrl']);

        $this->assertNull(MatchType::fromArray($cached)->smpUrl);
    }

    private function match(): MatchType
    {
        return new MatchType(
            new IdType('iso6523-actorid-upis', '0208:0123456789'),
            [
                new IdType('busdox-docid-qns', 'urn:example:invoice::2.1'),
                new IdType('busdox-docid-qns', 'urn:example:creditnote::2.1'),
            ],
            [new EntityType([new NameType('Example Company', null)], 'BE', null, [], null, [], null, '2025-04-01')],
            false,
            'https://smp.example'
        );
    }

    public function test_from_array_treats_a_match_without_registered_as_unverified(): void
    {
        $match = MatchType::fromArray([
            'participantId' => ['scheme' => 'iso6523-actorid-upis', 'value' => '0208:0123456789'],
            'docTypeId' => [],
            'entity' => [],
        ]);

        $this->assertFalse($match->registered);
        $this->assertNull($match->smpUrl);
    }
}
