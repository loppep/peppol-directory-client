<?php

declare(strict_types=1);

namespace Loppep\PeppolDirectoryClient\Tests\Unit\Data;

use Loppep\PeppolDirectoryClient\Data\ContactType;
use Loppep\PeppolDirectoryClient\Data\EntityType;
use Loppep\PeppolDirectoryClient\Data\IdType;
use Loppep\PeppolDirectoryClient\Data\NameType;
use Loppep\PeppolDirectoryClient\Tests\TestCase;

use function json_decode;
use function json_encode;

class EntityTypeTest extends TestCase
{
    public function test_it_reads_every_field_and_every_repeated_element_from_xml(): void
    {
        $entity = EntityType::fromXml($this->fixtureXml('directory-search-multiple.xml')->match->entity);

        $this->assertEquals($this->fullEntity(), $entity);
    }

    public function test_optional_fields_become_null_or_empty(): void
    {
        $entity = EntityType::fromXml($this->fixtureXml('directory-search-multiple.xml')->match->entity[1]);

        $this->assertEquals(
            new EntityType([new NameType('Second Entity', null)], 'NL', null, [], null, [], null, '2024-01-01', false),
            $entity
        );
    }

    public function test_it_reads_namespace_prefixed_elements(): void
    {
        $entity = EntityType::fromXml($this->fixtureXml('directory-search-multiple.xml')->match[1]->entity);

        $this->assertEquals([new NameType('Prefixed Company', null)], $entity->name);
        $this->assertSame('FR', $entity->countryCode);
    }

    public function test_it_is_not_deleted_unless_the_attribute_is_true(): void
    {
        $xml = $this->fixtureXml('directory-search-single.xml');

        $this->assertFalse(EntityType::fromXml($xml->match->entity)->deleted);
    }

    public function test_it_serializes_to_the_documented_keys(): void
    {
        $this->assertSame(
            [
                'name' => [
                    ['name' => 'Example Company', 'language' => null],
                    ['name' => 'Voorbeeldbedrijf', 'language' => 'nl'],
                ],
                'countryCode' => 'BE',
                'geoInfo' => 'Gent',
                'identifier' => [
                    ['scheme' => 'VAT', 'value' => 'BE0123456789'],
                    ['scheme' => 'KBO', 'value' => '0123456789'],
                ],
                'website' => 'https://example.org',
                'contact' => [
                    ['type' => 'sales', 'name' => 'Sales desk', 'phone' => '+32 9 000 00 00', 'email' => 'sales@example.org'],
                    ['type' => null, 'name' => 'Support', 'phone' => null, 'email' => null],
                ],
                'regDate' => '2025-04-01',
                'additionalInfo' => 'Additional information',
                'deleted' => true,
            ],
            json_decode(json_encode($this->fullEntity()), true)
        );
    }

    public function test_it_restores_from_its_serialized_form(): void
    {
        $entity = $this->fullEntity();

        $this->assertEquals($entity, EntityType::fromArray(json_decode(json_encode($entity), true)));
    }

    public function test_optional_keys_may_be_missing_from_an_array(): void
    {
        $entity = EntityType::fromArray([
            'name' => [['name' => 'Example Company']],
            'countryCode' => 'BE',
            'identifier' => [],
            'contact' => [],
            'regDate' => '2025-04-01',
        ]);

        $this->assertEquals(
            new EntityType([new NameType('Example Company', null)], 'BE', null, [], null, [], null, '2025-04-01', false),
            $entity
        );
    }

    private function fullEntity(): EntityType
    {
        return new EntityType(
            [new NameType('Example Company', null), new NameType('Voorbeeldbedrijf', 'nl')],
            'BE',
            'Gent',
            [new IdType('VAT', 'BE0123456789'), new IdType('KBO', '0123456789')],
            'https://example.org',
            [
                new ContactType('sales', 'Sales desk', '+32 9 000 00 00', 'sales@example.org'),
                new ContactType(null, 'Support', null, null),
            ],
            'Additional information',
            '2025-04-01',
            true
        );
    }
}
