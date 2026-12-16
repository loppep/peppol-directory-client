<?php

declare(strict_types=1);

namespace Loppep\PeppolDirectoryClient\Tests\Unit\Data;

use Loppep\PeppolDirectoryClient\Data\ContactType;
use Loppep\PeppolDirectoryClient\Tests\TestCase;

class ContactTypeTest extends TestCase
{
    public function test_it_reads_all_attributes_from_xml(): void
    {
        $contact = ContactType::fromXml($this->fixtureXml('directory-search-multiple.xml')->match->entity->contact[0]);

        $this->assertEquals(
            new ContactType('sales', 'Sales desk', '+32 9 000 00 00', 'sales@example.org'),
            $contact
        );
    }

    public function test_missing_attributes_become_null(): void
    {
        $contact = ContactType::fromXml($this->fixtureXml('directory-search-multiple.xml')->match->entity->contact[1]);

        $this->assertEquals(new ContactType(null, 'Support', null, null), $contact);
    }

    public function test_it_serializes_and_restores_from_an_array(): void
    {
        $contact = new ContactType('sales', 'Sales desk', '+32 9 000 00 00', 'sales@example.org');

        $this->assertSame(
            ['type' => 'sales', 'name' => 'Sales desk', 'phone' => '+32 9 000 00 00', 'email' => 'sales@example.org'],
            $contact->jsonSerialize()
        );
        $this->assertEquals($contact, ContactType::fromArray($contact->jsonSerialize()));
    }

    public function test_every_key_is_optional_in_an_array(): void
    {
        $this->assertEquals(new ContactType(null, null, null, null), ContactType::fromArray([]));
    }
}
