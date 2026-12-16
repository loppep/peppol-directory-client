<?php

declare(strict_types=1);

namespace Loppep\PeppolDirectoryClient\Tests\Unit\Data;

use Loppep\PeppolDirectoryClient\Data\NameType;
use Loppep\PeppolDirectoryClient\Tests\TestCase;

use function simplexml_load_string;

class NameTypeTest extends TestCase
{
    public function test_it_reads_the_name_and_language_from_xml(): void
    {
        $names = $this->fixtureXml('directory-search-multiple.xml')->match->entity->name;

        $this->assertEquals(new NameType('Example Company', null), NameType::fromXml($names[0]));
        $this->assertEquals(new NameType('Voorbeeldbedrijf', 'nl'), NameType::fromXml($names[1]));
    }

    public function test_it_reads_the_language_from_a_real_directory_response(): void
    {
        $name = NameType::fromXml($this->fixtureXml('directory-search-single.xml')->match->entity->name);

        $this->assertSame('Github Germany GmBH', $name->name);
        $this->assertSame('de', $name->language);
    }

    public function test_it_falls_back_to_a_lang_attribute(): void
    {
        $name = NameType::fromXml(simplexml_load_string('<name lang="fr">Exemple</name>'));

        $this->assertEquals(new NameType('Exemple', 'fr'), $name);
    }

    public function test_language_wins_over_lang(): void
    {
        $name = NameType::fromXml(simplexml_load_string('<name lang="fr" language="nl">Voorbeeld</name>'));

        $this->assertSame('nl', $name->language);
    }

    public function test_it_serializes_and_restores_from_an_array(): void
    {
        $name = new NameType('Voorbeeldbedrijf', 'nl');

        $this->assertSame(['name' => 'Voorbeeldbedrijf', 'language' => 'nl'], $name->jsonSerialize());
        $this->assertEquals($name, NameType::fromArray($name->jsonSerialize()));
    }

    public function test_the_language_is_optional_in_an_array(): void
    {
        $this->assertEquals(new NameType('Example Company', null), NameType::fromArray(['name' => 'Example Company']));
    }
}
