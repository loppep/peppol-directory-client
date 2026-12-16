<?php

declare(strict_types=1);

namespace Loppep\PeppolDirectoryClient\Tests\Unit\Data;

use Loppep\PeppolDirectoryClient\Data\IdType;
use Loppep\PeppolDirectoryClient\Tests\TestCase;

class IdTypeTest extends TestCase
{
    public function test_it_reads_scheme_and_value_from_xml(): void
    {
        $idType = IdType::fromXml($this->fixtureXml('directory-search-single.xml')->match->participantID);

        $this->assertSame('iso6523-actorid-upis', $idType->scheme);
        $this->assertSame('9930:de343985244', $idType->value);
    }

    public function test_it_serializes_and_restores_from_an_array(): void
    {
        $idType = new IdType('iso6523-actorid-upis', '0208:0123456789');

        $this->assertSame(['scheme' => 'iso6523-actorid-upis', 'value' => '0208:0123456789'], $idType->jsonSerialize());
        $this->assertEquals($idType, IdType::fromArray($idType->jsonSerialize()));
    }

    public function test_it_is_the_same_as_an_id_with_equal_scheme_and_value(): void
    {
        $idType = new IdType('scheme', 'value');

        $this->assertTrue($idType->isSameAs(new IdType('scheme', 'value')));
        $this->assertFalse($idType->isSameAs(new IdType('scheme', 'other')));
        $this->assertFalse($idType->isSameAs(new IdType('other', 'value')));
    }

    public function test_comparison_is_case_sensitive(): void
    {
        $this->assertFalse((new IdType('scheme', 'value'))->isSameAs(new IdType('scheme', 'VALUE')));
    }
}
