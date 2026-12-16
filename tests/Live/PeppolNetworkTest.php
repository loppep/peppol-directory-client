<?php

declare(strict_types=1);

namespace Loppep\PeppolDirectoryClient\Tests\Live;

use Loppep\PeppolDirectoryClient\Data\IdType;
use Loppep\PeppolDirectoryClient\Dns\NativeNaptrResolver;
use Loppep\PeppolDirectoryClient\PeppolDirectoryClient;
use Loppep\PeppolDirectoryClient\Tests\TestCase;

use function count;

/**
 * Talks to the real Peppol Directory, SML and SMPs. Run with: composer test:live
 *
 * @group live
 */
class PeppolNetworkTest extends TestCase
{
    private const REGISTERED_PARTICIPANT = '9930:de343985244';

    public function test_the_native_resolver_finds_the_smp_record_in_the_production_sml(): void
    {
        $records = (new NativeNaptrResolver())->resolve(
            'ztbors3hh4fmr47zrz3vx4753d5n2trbhtebsr36xidv2tkpbslq.iso6523-actorid-upis.participant.sml.prod.tech.peppol.org.'
        );

        $this->assertNotEmpty($records);
        $this->assertSame('Meta:SMP', $records[0]['services']);
    }

    public function test_the_native_resolver_returns_nothing_for_an_unknown_hostname(): void
    {
        $this->assertSame([], (new NativeNaptrResolver())->resolve('does-not-exist.iso6523-actorid-upis.participant.sml.prod.tech.peppol.org.'));
    }

    public function test_search_finds_and_verifies_a_registered_participant(): void
    {
        $matches = (new PeppolDirectoryClient())->search('DE343985244');

        $this->assertNotEmpty($matches);
        $this->assertSame(self::REGISTERED_PARTICIPANT, $matches[0]->participantId->value);
        $this->assertTrue($matches[0]->registered);
        $this->assertNotNull($matches[0]->smpUrl);
        $this->assertNotEmpty($matches[0]->docTypeId);
        $this->assertNotEmpty($matches[0]->entity);
    }

    public function test_search_returns_more_than_one_match(): void
    {
        $this->assertGreaterThan(1, count((new PeppolDirectoryClient())->search('bakkerij')));
    }

    public function test_get_and_is_registered_for_a_registered_participant(): void
    {
        $client = new PeppolDirectoryClient();
        $participant = new IdType('iso6523-actorid-upis', self::REGISTERED_PARTICIPANT);

        $match = $client->get($participant);

        $this->assertTrue($match->registered);
        $this->assertStringStartsWith('https://', (string)$match->smpUrl);
        $this->assertNotEmpty($match->docTypeId);
        $this->assertTrue($client->isRegistered($participant));
    }

    public function test_an_unknown_participant_is_not_registered(): void
    {
        $client = new PeppolDirectoryClient();
        $participantId = new IdType('iso6523-actorid-upis', '9999:does-not-exist');

        $this->assertFalse($client->isRegistered($participantId));
        $this->assertFalse($client->verify($participantId)->registered);
    }
}
