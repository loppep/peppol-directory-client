<?php

declare(strict_types=1);

namespace Loppep\PeppolDirectoryClient\Tests\Unit;

use Http\Discovery\Psr18Client;
use Loppep\PeppolDirectoryClient\Data\IdType;
use Loppep\PeppolDirectoryClient\Data\MatchType;
use Loppep\PeppolDirectoryClient\Enum\Environment;
use Loppep\PeppolDirectoryClient\Exception\HttpRequestFailed;
use Loppep\PeppolDirectoryClient\Exception\ParticipantLookupFailed;
use Loppep\PeppolDirectoryClient\PeppolDirectoryClient;
use Loppep\PeppolDirectoryClient\Tests\Fakes\FakeHttpClient;
use Loppep\PeppolDirectoryClient\Tests\Fakes\FakeNaptrResolver;
use Loppep\PeppolDirectoryClient\Tests\Fakes\FakeNetworkException;
use Loppep\PeppolDirectoryClient\Tests\Fakes\FakeRequestException;
use Loppep\PeppolDirectoryClient\Tests\Fakes\PlainHttpClient;
use Loppep\PeppolDirectoryClient\Tests\TestCase;
use Closure;
use InvalidArgumentException;
use Nyholm\Psr7\Response;
use ParagonIE\ConstantTime\Encoding;
use RuntimeException;
use Throwable;

use function array_filter;
use function array_map;
use function array_unique;
use function array_values;
use function gmdate;
use function hash;
use function htmlspecialchars;
use function microtime;
use function rtrim;
use function strpos;
use function strtolower;
use function time;

class PeppolDirectoryClientTest extends TestCase
{
    private const DIRECTORY = 'https://directory.peppol.eu/search/1.0/xml';

    private const SMP = 'https://smp.example';

    /**
     * base32(sha256("9930:de343985244")) without padding, in the production SML zone.
     */
    private const HOSTNAME = 'ztbors3hh4fmr47zrz3vx4753d5n2trbhtebsr36xidv2tkpbslq.iso6523-actorid-upis.participant.sml.prod.tech.peppol.org.';

    private const SMP_DOC_TYPES = [
        'urn:oasis:names:specification:ubl:schema:xsd:Invoice-2::Invoice##urn:cen.eu:en16931:2017#compliant#urn:fdc:peppol.eu:2017:poacc:billing:3.0::2.1',
        'urn:oasis:names:specification:ubl:schema:xsd:CreditNote-2::CreditNote##urn:cen.eu:en16931:2017#compliant#urn:fdc:peppol.eu:2017:poacc:billing:3.0::2.1',
        'urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100::CrossIndustryInvoice##urn:cen.eu:en16931:2017#compliant#urn:fdc:peppol.eu:2017:poacc:billing:3.0::D16B',
        'urn:oasis:names:specification:ubl:schema:xsd:ApplicationResponse-2::ApplicationResponse##urn:fdc:peppol.eu:poacc:trns:mlr:3::2.1',
        'urn:oasis:names:specification:ubl:schema:xsd:Invoice-2::Invoice##urn:cen.eu:en16931:2017#compliant#urn:xeinkauf.de:kosit:xrechnung_3.0::2.1',
        'urn:oasis:names:specification:ubl:schema:xsd:CreditNote-2::CreditNote##urn:cen.eu:en16931:2017#compliant#urn:xeinkauf.de:kosit:xrechnung_3.0::2.1',
    ];

    private FakeHttpClient $http;

    private FakeNaptrResolver $dns;

    /**
     * @var array<int, int>
     */
    private array $pauses = [];

    protected function setUp(): void
    {
        $this->http = new FakeHttpClient();
        $this->dns = new FakeNaptrResolver();
    }

    // search()

    public function test_search_url_encodes_the_query(): void
    {
        $this->http->on(self::DIRECTORY, $this->xml('<resultlist/>'));

        $this->client()->search('tool shed & co+1#x');

        $this->assertSame([self::DIRECTORY . '?q=tool%20shed%20%26%20co%2B1%23x'], $this->http->requestedUrls);
    }

    public function test_search_returns_an_empty_list_when_nothing_matches(): void
    {
        $this->http->on(self::DIRECTORY, $this->xml('<resultlist total-result-count="0"/>'));

        $this->assertSame([], $this->client()->search('nothing'));
    }

    public function test_search_replaces_directory_document_types_with_the_smp_ones_and_adds_the_smp_url(): void
    {
        $this->http
            ->on(self::DIRECTORY, $this->xml($this->fixture('directory-search-single.xml')))
            ->on(self::SMP, $this->xml($this->fixture('smp-service-group.xml')));
        $this->dns->on(self::HOSTNAME, [FakeNaptrResolver::smpRecord('!.*!' . self::SMP . '!')]);

        $matches = $this->client()->search('DE343985244');

        $this->assertCount(1, $matches);
        $this->assertTrue($matches[0]->registered);
        $this->assertSame(self::SMP, $matches[0]->smpUrl);
        $this->assertSame(self::SMP_DOC_TYPES, $this->docTypeValues($matches[0]));
        $this->assertSame('Github Germany GmBH', $matches[0]->entity[0]->name[0]->name);
    }

    public function test_search_verifies_every_match(): void
    {
        $this->http
            ->on(self::DIRECTORY, $this->xml($this->fixture('directory-search-multiple.xml')))
            ->on(self::SMP, $this->xml($this->fixture('smp-service-group.xml')));
        $this->dns->on($this->hostnameFor('0208:0123456789'), [FakeNaptrResolver::smpRecord('!.*!' . self::SMP . '!')]);

        $matches = $this->client()->search('example');

        $this->assertCount(2, $matches);
        $this->assertSame([$this->hostnameFor('0208:0123456789'), $this->hostnameFor('9925:be0987654321')], $this->dns->resolvedHostnames);

        $this->assertTrue($matches[0]->registered);
        $this->assertCount(2, $matches[0]->entity);
        $this->assertSame(self::SMP_DOC_TYPES, $this->docTypeValues($matches[0]));

        $this->assertFalse($matches[1]->registered);
        $this->assertSame([], $matches[1]->docTypeId);
        $this->assertNull($matches[1]->smpUrl);
        $this->assertSame('Prefixed Company', $matches[1]->entity[0]->name[0]->name);
    }

    public function test_search_keeps_verifying_after_an_unregistered_match(): void
    {
        $this->http
            ->on(self::DIRECTORY, $this->xml($this->fixture('directory-search-multiple.xml')))
            ->on(self::SMP, $this->xml($this->fixture('smp-service-group.xml')));
        $this->dns->on($this->hostnameFor('9925:be0987654321'), [FakeNaptrResolver::smpRecord('!.*!' . self::SMP . '!')]);

        $matches = $this->client()->search('example');

        $this->assertFalse($matches[0]->registered);
        $this->assertTrue($matches[1]->registered);
        $this->assertSame(self::SMP, $matches[1]->smpUrl);
        $this->assertSame(self::SMP_DOC_TYPES, $this->docTypeValues($matches[1]));
    }

    public function test_search_throws_when_the_directory_fails(): void
    {
        $this->http->on(self::DIRECTORY, new Response(404));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('status code: 404');

        $this->client()->search('x');
    }

    public function test_search_throws_when_the_directory_returns_invalid_xml(): void
    {
        $this->http->on(self::DIRECTORY, $this->xml('not xml'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('not valid XML');

        $this->client()->search('x');
    }

    // get() and isRegistered()

    public function test_get_resolves_the_smp_through_the_sml_and_reads_the_service_group(): void
    {
        $this->registerAtSmp();

        $match = $this->client()->get($this->participant());

        $this->assertSame([self::HOSTNAME], $this->dns->resolvedHostnames);
        $this->assertSame([self::SMP . '/iso6523-actorid-upis::9930:de343985244'], $this->http->requestedUrls);
        $this->assertEquals($this->participant(), $match->participantId);
        $this->assertTrue($match->registered);
        $this->assertSame(self::SMP, $match->smpUrl);
        $this->assertSame([], $match->entity);
        $this->assertSame(self::SMP_DOC_TYPES, $this->docTypeValues($match));
        $this->assertSame(['busdox-docid-qns'], array_values(array_unique(array_map(static fn(IdType $id): string => $id->scheme, $match->docTypeId))));
    }

    public function test_the_sml_hostname_uses_the_lowercased_participant_value(): void
    {
        $this->client()->get(new IdType('iso6523-actorid-upis', '9930:DE343985244'));

        $this->assertSame([self::HOSTNAME], $this->dns->resolvedHostnames);
    }

    public function test_the_sml_hostname_lowercases_non_ascii_characters(): void
    {
        $this->client()->get(new IdType('iso6523-actorid-upis', '9999:ÉCOLE'));
        $this->client()->get(new IdType('iso6523-actorid-upis', '9999:école'));

        $this->assertCount(2, $this->dns->resolvedHostnames);
        $this->assertSame($this->dns->resolvedHostnames[0], $this->dns->resolvedHostnames[1]);
    }

    public function test_the_testing_environment_uses_the_test_sml_zone(): void
    {
        $this->client(Environment::testing())->get($this->participant());

        $this->assertSame(
            ['ztbors3hh4fmr47zrz3vx4753d5n2trbhtebsr36xidv2tkpbslq.iso6523-actorid-upis.participant.sml.test.tech.peppol.org.'],
            $this->dns->resolvedHostnames
        );
    }

    public function test_the_default_environment_is_production(): void
    {
        (new PeppolDirectoryClient($this->http, null, null, $this->dns))->get($this->participant());

        $this->assertSame([self::HOSTNAME], $this->dns->resolvedHostnames);
    }

    public function test_is_registered_is_true_when_the_smp_has_a_service_group(): void
    {
        $this->registerAtSmp();

        $this->assertTrue($this->client()->isRegistered($this->participant()));
    }

    public function test_a_participant_without_naptr_records_is_unregistered_without_any_http_request(): void
    {
        $client = $this->client();

        $this->assertFalse($client->isRegistered($this->participant()));
        $this->assertEquals(MatchType::unregistered($this->participant()), $client->get($this->participant()));
        $this->assertSame([], $this->http->requestedUrls);
    }

    public function test_a_failing_dns_resolver_means_unregistered(): void
    {
        $this->dns->failWith(new RuntimeException('SERVFAIL'));

        $this->assertFalse($this->client()->isRegistered($this->participant()));
    }

    // NAPTR record selection

    public function test_records_that_do_not_point_to_an_smp_are_ignored(): void
    {
        $this->http->on('https://', $this->xml($this->fixture('smp-service-group.xml')));
        $this->dns->on(self::HOSTNAME, [
            FakeNaptrResolver::smpRecord('!.*!https://wrong-flags.example!', ['flags' => 'S']),
            FakeNaptrResolver::smpRecord('!.*!https://wrong-service.example!', ['services' => 'Meta:Other']),
            FakeNaptrResolver::smpRecord('!.*!https://no-flags.example!', ['flags' => null]),
            FakeNaptrResolver::smpRecord('!.*!https://no-services.example!', ['services' => null]),
        ]);

        $this->assertFalse($this->client()->isRegistered($this->participant()));
        $this->assertSame([], $this->http->requestedUrls);
    }

    public function test_flags_and_services_are_case_insensitive(): void
    {
        $this->http->on(self::SMP, $this->xml($this->fixture('smp-service-group.xml')));
        $this->dns->on(self::HOSTNAME, [FakeNaptrResolver::smpRecord('!.*!' . self::SMP . '!', ['flags' => 'u', 'services' => 'meta:smp'])]);

        $this->assertTrue($this->client()->isRegistered($this->participant()));
    }

    public function test_records_are_tried_by_order_and_then_by_preference(): void
    {
        $this->http->on('https://', $this->xml($this->fixture('smp-service-group.xml')));
        $this->dns->on(self::HOSTNAME, [
            FakeNaptrResolver::smpRecord('!.*!https://order-20.example!', ['order' => 20, 'pref' => 1]),
            FakeNaptrResolver::smpRecord('!.*!https://order-10-pref-20.example!', ['order' => 10, 'pref' => 20]),
            FakeNaptrResolver::smpRecord('!.*!https://order-10-pref-10.example!', ['order' => 10, 'pref' => 10]),
        ]);

        $this->assertSame('https://order-10-pref-10.example', $this->client()->get($this->participant())->smpUrl);
    }

    public function test_records_without_order_or_preference_come_first(): void
    {
        $this->http->on('https://', $this->xml($this->fixture('smp-service-group.xml')));
        $this->dns->on(self::HOSTNAME, [
            FakeNaptrResolver::smpRecord('!.*!https://ordered.example!', ['order' => 1, 'pref' => 1]),
            ['flags' => 'U', 'services' => 'Meta:SMP', 'regex' => '!.*!https://unordered.example!'],
        ]);

        $this->assertSame('https://unordered.example', $this->client()->get($this->participant())->smpUrl);
    }

    public function test_records_that_tie_keep_their_dns_order(): void
    {
        $this->http->on('https://', $this->xml($this->fixture('smp-service-group.xml')));
        $this->dns->on(self::HOSTNAME, [
            FakeNaptrResolver::smpRecord('!.*!https://first.example!'),
            FakeNaptrResolver::smpRecord('!.*!https://second.example!'),
            FakeNaptrResolver::smpRecord('!.*!https://third.example!'),
        ]);

        $this->assertSame('https://first.example', $this->client()->get($this->participant())->smpUrl);
    }

    public function test_a_missing_order_counts_as_zero(): void
    {
        $this->http->on('https://', $this->xml($this->fixture('smp-service-group.xml')));
        $this->dns->on(self::HOSTNAME, [
            FakeNaptrResolver::smpRecord('!.*!https://explicit-zero.example!', ['order' => 0, 'pref' => 0]),
            ['flags' => 'U', 'services' => 'Meta:SMP', 'pref' => 0, 'regex' => '!.*!https://missing.example!'],
        ]);

        $this->assertSame('https://explicit-zero.example', $this->client()->get($this->participant())->smpUrl);
    }

    public function test_a_missing_preference_counts_as_zero(): void
    {
        $this->http->on('https://', $this->xml($this->fixture('smp-service-group.xml')));
        $this->dns->on(self::HOSTNAME, [
            FakeNaptrResolver::smpRecord('!.*!https://pref-one.example!', ['order' => 0, 'pref' => 1]),
            ['flags' => 'U', 'services' => 'Meta:SMP', 'order' => 0, 'regex' => '!.*!https://missing.example!'],
        ]);

        $this->assertSame('https://missing.example', $this->client()->get($this->participant())->smpUrl);
    }

    public function test_a_missing_preference_ties_with_preference_zero(): void
    {
        $this->http->on('https://', $this->xml($this->fixture('smp-service-group.xml')));
        $this->dns->on(self::HOSTNAME, [
            FakeNaptrResolver::smpRecord('!.*!https://explicit-zero.example!', ['order' => 0, 'pref' => 0]),
            ['flags' => 'U', 'services' => 'Meta:SMP', 'order' => 0, 'regex' => '!.*!https://missing.example!'],
        ]);

        $this->assertSame('https://explicit-zero.example', $this->client()->get($this->participant())->smpUrl);
    }

    public function test_a_missing_order_sorts_before_order_one(): void
    {
        $this->http->on('https://', $this->xml($this->fixture('smp-service-group.xml')));
        $this->dns->on(self::HOSTNAME, [
            FakeNaptrResolver::smpRecord('!.*!https://order-one.example!', ['order' => 1, 'pref' => 0]),
            ['flags' => 'U', 'services' => 'Meta:SMP', 'pref' => 0, 'regex' => '!.*!https://missing.example!'],
        ]);

        $this->assertSame('https://missing.example', $this->client()->get($this->participant())->smpUrl);
    }

    public function test_an_unusable_record_is_skipped_for_the_next_one(): void
    {
        $this->http->on('https://', $this->xml($this->fixture('smp-service-group.xml')));
        $this->dns->on(self::HOSTNAME, [
            FakeNaptrResolver::smpRecord('', ['pref' => 1]),
            FakeNaptrResolver::smpRecord('!.*!https://usable.example!', ['pref' => 2]),
        ]);

        $this->assertSame('https://usable.example', $this->client()->get($this->participant())->smpUrl);
    }

    /**
     * @dataProvider usableRegexes
     */
    public function test_the_naptr_regex_produces_the_smp_url(string $regex, string $expectedSmpUrl): void
    {
        $this->http->on('http', $this->xml($this->fixture('smp-service-group.xml')));
        $this->dns->on(self::HOSTNAME, [FakeNaptrResolver::smpRecord($regex)]);

        $this->assertSame($expectedSmpUrl, $this->client()->get($this->participant())->smpUrl);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public function usableRegexes(): array
    {
        return [
            'what the SML publishes' => ['!.*!https://smp.example!', 'https://smp.example'],
            'anchored pattern' => ['!^.*$!https://smp.example!', 'https://smp.example'],
            'trailing slash is trimmed' => ['!.*!https://smp.example/peppol/!', 'https://smp.example/peppol'],
            'plain http' => ['!.*!http://smp.example!', 'http://smp.example'],
            'other delimiter' => ['#.*#https://smp.example#', 'https://smp.example'],
            'escaped delimiter in pattern' => ['!^[^\!]*$!https://smp.example!', 'https://smp.example'],
            'escaped delimiter in replacement' => ['/.*/https:\/\/smp.example\/peppol/', 'https://smp.example/peppol'],
            'tilde in pattern' => ['!^[^~]*$!https://smp.example!', 'https://smp.example'],
            'back reference' => ['!^([a-z0-9]{8}).*$!https://smp.example/\1!', 'https://smp.example/ztbors3h'],
            'second back reference' => ['!^(z)(t).*$!https://smp.example/\2\1!', 'https://smp.example/tz'],
            'whole match is replaced, not kept' => ['!^ztbors3h!https://smp.example!', 'https://smp.example'],
            'case insensitive flag' => ['!^ZTBORS.*$!https://smp.example!i', 'https://smp.example'],
            'unknown back reference becomes empty' => ['!.*!https://smp.example/\9!', 'https://smp.example'],
            'only one digit belongs to a back reference' => ['!^(z).*$!https://smp.example/\12!', 'https://smp.example/z2'],
            'zero is not a back reference' => ['!.*!https://smp.example/\0!', 'https://smp.example/\0'],
        ];
    }

    /**
     * @dataProvider unusableRegexes
     */
    public function test_an_unusable_naptr_regex_means_unregistered(string $regex): void
    {
        $this->http->on('', $this->xml($this->fixture('smp-service-group.xml')));
        $this->dns->on(self::HOSTNAME, [FakeNaptrResolver::smpRecord($regex)]);

        $this->assertFalse($this->client()->isRegistered($this->participant()));
        $this->assertSame([], $this->http->requestedUrls);
    }

    /**
     * @return array<string, array{string}>
     */
    public function unusableRegexes(): array
    {
        return [
            'empty' => [''],
            'too short' => ['!!'],
            'only two parts' => ['!.*!https://smp.example'],
            'four parts' => ['!.*!https://smp.example!x!'],
            'pcre flag that naptr does not allow' => ['!.*!https://smp.example!x'],
            'text after the flags' => ['!.*!https://smp.example!!x'],
            'case sensitive by default' => ['!^ZTBORS.*$!https://smp.example!'],
            'pattern does not match' => ['!^never$!https://smp.example!'],
            'invalid pattern' => ['!([!https://smp.example!'],
            'not a url' => ['!.*!smp.example!'],
            'ftp url' => ['!.*!ftp://smp.example!'],
            'url without scheme separator' => ['!.*!https:///peppol!'],
            'url without host' => ['!.*!https:/peppol!'],
        ];
    }

    public function test_a_record_without_a_regex_is_unusable(): void
    {
        $this->dns->on(self::HOSTNAME, [['flags' => 'U', 'services' => 'Meta:SMP']]);

        $this->assertFalse($this->client()->isRegistered($this->participant()));
    }

    // SMP response

    public function test_a_404_from_the_smp_means_unregistered_after_one_request(): void
    {
        $this->registerAtSmp(new Response(404));

        $this->assertFalse($this->client()->isRegistered($this->participant()));
        $this->assertCount(1, $this->http->requestedUrls);
    }

    public function test_invalid_xml_from_the_smp_means_unregistered(): void
    {
        $this->registerAtSmp($this->xml('<html><body>Maintenance'));

        $this->assertFalse($this->client()->isRegistered($this->participant()));
    }

    public function test_xml_that_is_not_a_service_group_means_unregistered(): void
    {
        $this->registerAtSmp($this->xml('<html><body>Maintenance</body></html>'));

        $this->assertFalse($this->client()->isRegistered($this->participant()));
        $this->assertEquals(MatchType::unregistered($this->participant()), $this->client()->get($this->participant()));
    }

    public function test_a_service_group_without_references_is_registered_without_document_types(): void
    {
        $this->registerAtSmp($this->xml('<ServiceGroup><ServiceMetadataReferenceCollection/></ServiceGroup>'));

        $match = $this->client()->get($this->participant());

        $this->assertTrue($match->registered);
        $this->assertSame([], $match->docTypeId);
    }

    /**
     * @dataProvider serviceMetadataReferences
     */
    public function test_document_types_are_read_from_service_metadata_references(string $href, ?string $expectedScheme, ?string $expectedValue): void
    {
        $this->registerAtSmp($this->xml(
            '<ServiceGroup><ServiceMetadataReferenceCollection>'
            . '<ServiceMetadataReference href="' . htmlspecialchars($href) . '"/>'
            . '</ServiceMetadataReferenceCollection></ServiceGroup>'
        ));

        $docTypeIds = $this->client()->get($this->participant())->docTypeId;

        $this->assertEquals($expectedScheme === null ? [] : [new IdType($expectedScheme, (string)$expectedValue)], $docTypeIds);
    }

    /**
     * @return array<string, array{string, ?string, ?string}>
     */
    public function serviceMetadataReferences(): array
    {
        return [
            'percent encoded' => [
                'https://smp.example/iso6523-actorid-upis%3A%3A9930%3Ade343985244/services/busdox-docid-qns%3A%3Aurn%3Ainvoice%3A%3AInvoice%23%23billing%3A%3A2.1',
                'busdox-docid-qns',
                'urn:invoice::Invoice##billing::2.1',
            ],
            'not encoded' => [
                'https://smp.example/iso6523-actorid-upis::9930:de343985244/services/busdox-docid-qns::urn:invoice::Invoice##billing::2.1',
                'busdox-docid-qns',
                'urn:invoice::Invoice##billing::2.1',
            ],
            'encoded slashes stay in the id' => [
                'https://smp.example/x/services/busdox-docid-qns%3A%3Ahttp%3A%2F%2Fwww.ebinterface.at%2Fschema%2F4p1%2F%3A%3AInvoice',
                'busdox-docid-qns',
                'http://www.ebinterface.at/schema/4p1/::Invoice',
            ],
            'unencoded slashes after services stay in the id' => [
                'https://smp.example/x/services/busdox-docid-qns::http://www.ebinterface.at/schema/4p1/::Invoice',
                'busdox-docid-qns',
                'http://www.ebinterface.at/schema/4p1/::Invoice',
            ],
            'a plus sign is not a space' => [
                'https://smp.example/x/services/busdox-docid-qns%3A%3Aurn%3Aa+b',
                'busdox-docid-qns',
                'urn:a+b',
            ],
            'the last services segment is used' => [
                'https://smp.example/services/x/services/busdox-docid-qns%3A%3Aurn%3Ainvoice',
                'busdox-docid-qns',
                'urn:invoice',
            ],
            'without a services segment the last path segment is used' => [
                'https://smp.example/x/busdox-docid-qns%3A%3Aurn%3Ainvoice',
                'busdox-docid-qns',
                'urn:invoice',
            ],
            'no separator is skipped' => ['https://smp.example/x/services/urn%3Ainvoice', null, null],
            'empty scheme is skipped' => ['https://smp.example/x/services/%3A%3Aurn%3Ainvoice', null, null],
            'empty value is skipped' => ['https://smp.example/x/services/busdox-docid-qns%3A%3A', null, null],
            'empty href is skipped' => ['', null, null],
            'a bare id without any slash is used whole' => ['busdox-docid-qns%3A%3Aurn%3Ainvoice', 'busdox-docid-qns', 'urn:invoice'],
        ];
    }

    public function test_a_reference_without_href_is_skipped(): void
    {
        $this->registerAtSmp($this->xml(
            '<ServiceGroup><ServiceMetadataReferenceCollection><ServiceMetadataReference/>'
            . '<ServiceMetadataReference href="https://smp.example/x/services/busdox-docid-qns%3A%3Aurn%3Ainvoice"/>'
            . '</ServiceMetadataReferenceCollection></ServiceGroup>'
        ));

        $this->assertEquals([new IdType('busdox-docid-qns', 'urn:invoice')], $this->client()->get($this->participant())->docTypeId);
    }

    // Retries

    public function test_a_network_error_is_retried(): void
    {
        $this->registerAtSmp(new FakeNetworkException('timeout'), $this->xml($this->fixture('smp-service-group.xml')));

        $this->assertTrue($this->client()->isRegistered($this->participant()));
        $this->assertCount(2, $this->http->requestedUrls);
    }

    public function test_a_network_error_is_thrown_after_five_attempts(): void
    {
        $this->http->on(self::DIRECTORY, new FakeNetworkException('timeout'));

        try {
            $this->client()->search('x');
            $this->fail('Expected a network exception');
        } catch (FakeNetworkException $exception) {
            $this->assertCount(5, $this->http->requestedUrls);
        }

        $this->assertSame([500000, 500000, 500000, 500000], $this->pauses);
    }

    public function test_a_request_error_is_not_retried(): void
    {
        $this->http->on(self::DIRECTORY, new FakeRequestException('invalid request'));

        try {
            $this->client()->search('x');
            $this->fail('Expected a request exception');
        } catch (FakeRequestException $exception) {
            $this->assertCount(1, $this->http->requestedUrls);
        }
    }

    /**
     * @dataProvider retryableStatusCodes
     */
    public function test_retryable_status_codes_are_retried(int $statusCode): void
    {
        $this->http->on(self::DIRECTORY, new Response($statusCode), $this->xml('<resultlist/>'));

        $this->assertSame([], $this->client()->search('x'));
        $this->assertCount(2, $this->http->requestedUrls);
    }

    /**
     * @return array<string, array{int}>
     */
    public function retryableStatusCodes(): array
    {
        return [
            '429' => [429],
            '500' => [500],
            '503' => [503],
            '599' => [599],
        ];
    }

    /**
     * @dataProvider finalStatusCodes
     */
    public function test_other_status_codes_fail_without_retrying(int $statusCode): void
    {
        $this->http->on(self::DIRECTORY, new Response($statusCode), $this->xml('<resultlist/>'));

        try {
            $this->client()->search('x');
            $this->fail('Expected an exception');
        } catch (RuntimeException $exception) {
            $this->assertSame("Failed to fetch URL: " . self::DIRECTORY . "?q=x, status code: {$statusCode}", $exception->getMessage());
            $this->assertCount(1, $this->http->requestedUrls);
        }
    }

    /**
     * @return array<string, array{int}>
     */
    public function finalStatusCodes(): array
    {
        return [
            '201' => [201],
            '204' => [204],
            '301' => [301],
            '400' => [400],
            '404' => [404],
            '428' => [428],
            '430' => [430],
            '499' => [499],
            '600' => [600],
        ];
    }

    public function test_a_retryable_status_is_thrown_after_five_attempts_with_a_pause_between_them(): void
    {
        $this->http->on(self::DIRECTORY, new Response(503));

        try {
            $this->client()->search('x');
            $this->fail('Expected an exception');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('status code: 503', $exception->getMessage());
        }

        $this->assertCount(5, $this->http->requestedUrls);
        $this->assertSame([500000, 500000, 500000, 500000], $this->pauses);
    }

    public function test_the_pause_between_attempts_really_waits(): void
    {
        $this->http->on(self::DIRECTORY, new Response(503), $this->xml('<resultlist/>'));
        $client = new PeppolDirectoryClient($this->http, null, null, $this->dns);
        $start = microtime(true);

        $client->search('x');

        $this->assertCount(2, $this->http->requestedUrls);
        $this->assertGreaterThanOrEqual(0.45, microtime(true) - $start);
    }

    // searchPage()

    public function test_search_page_asks_the_directory_for_the_page_and_returns_its_paging(): void
    {
        $this->http
            ->on(self::DIRECTORY, $this->xml($this->fixture('directory-search-multiple.xml')))
            ->on(self::SMP, $this->xml($this->fixture('smp-service-group.xml')));
        $this->dns->on($this->hostnameFor('0208:0123456789'), [FakeNaptrResolver::smpRecord('!.*!' . self::SMP . '!')]);

        $searchResult = $this->client()->searchPage('tool shed', 3, 2);

        $this->assertSame(self::DIRECTORY . '?q=tool%20shed&rpi=3&rpc=2', $this->http->requestedUrls[0]);
        $this->assertSame(1179, $searchResult->totalResultCount);
        $this->assertSame(3, $searchResult->pageIndex);
        $this->assertSame(2, $searchResult->pageSize);
        $this->assertCount(2, $searchResult->matches);
        $this->assertTrue($searchResult->matches[0]->registered);
        $this->assertSame(self::SMP_DOC_TYPES, $this->docTypeValues($searchResult->matches[0]));
        $this->assertFalse($searchResult->matches[1]->registered);
    }

    public function test_search_page_defaults_to_the_first_page_of_twenty(): void
    {
        $this->http->on(self::DIRECTORY, $this->xml('<resultlist/>'));

        $this->client()->searchPage('x');

        $this->assertSame([self::DIRECTORY . '?q=x&rpi=0&rpc=20'], $this->http->requestedUrls);
    }

    public function test_search_page_accepts_the_smallest_page(): void
    {
        $this->http->on(self::DIRECTORY, $this->xml('<resultlist/>'));

        $this->client()->searchPage('x', 0, 1);

        $this->assertSame([self::DIRECTORY . '?q=x&rpi=0&rpc=1'], $this->http->requestedUrls);
    }

    public function test_search_page_rejects_a_negative_page_index(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The page index must be 0 or more, -1 given');

        $this->client()->searchPage('x', -1);
    }

    public function test_search_page_rejects_an_empty_page(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The page size must be 1 or more, 0 given');

        $this->client()->searchPage('x', 0, 0);
    }

    public function test_search_still_sends_only_the_query(): void
    {
        $this->http->on(self::DIRECTORY, $this->xml('<resultlist/>'));

        $this->client()->search('x');

        $this->assertSame([self::DIRECTORY . '?q=x'], $this->http->requestedUrls);
    }

    public function test_a_failing_directory_throws_an_http_request_failed_with_the_status(): void
    {
        $this->http->on(self::DIRECTORY, new Response(404));

        try {
            $this->client()->search('x');
            $this->fail('Expected an exception');
        } catch (HttpRequestFailed $exception) {
            $this->assertSame(404, $exception->getStatusCode());
            $this->assertSame(self::DIRECTORY . '?q=x', $exception->getUrl());
        }
    }

    // verify()

    public function test_verify_returns_a_registered_participant(): void
    {
        $this->registerAtSmp();

        $match = $this->client()->verify($this->participant());

        $this->assertEquals($this->client()->get($this->participant()), $match);
        $this->assertTrue($match->registered);
        $this->assertSame(self::SMP_DOC_TYPES, $this->docTypeValues($match));
    }

    public function test_verify_reports_a_participant_without_an_sml_record_as_unregistered(): void
    {
        $this->assertEquals(MatchType::unregistered($this->participant()), $this->client()->verify($this->participant()));
    }

    public function test_verify_reports_a_participant_without_an_smp_record_as_unregistered(): void
    {
        $this->dns->on(self::HOSTNAME, [FakeNaptrResolver::smpRecord('!.*!' . self::SMP . '!', ['services' => 'Meta:Other'])]);

        $this->assertFalse($this->client()->verify($this->participant())->registered);
    }

    /**
     * @dataProvider notRegisteredStatusCodes
     */
    public function test_verify_reports_a_participant_the_smp_does_not_know_as_unregistered(int $statusCode): void
    {
        $this->registerAtSmp(new Response($statusCode));

        $this->assertEquals(MatchType::unregistered($this->participant()), $this->client()->verify($this->participant()));
        $this->assertCount(1, $this->http->requestedUrls);
    }

    /**
     * @return array<string, array{int}>
     */
    public function notRegisteredStatusCodes(): array
    {
        return [
            '404' => [404],
            '410' => [410],
        ];
    }

    public function test_verify_throws_when_the_sml_cannot_be_queried(): void
    {
        $dnsFailure = new RuntimeException('SERVFAIL');
        $this->dns->failWith($dnsFailure);

        $exception = $this->verifyFails();

        $this->assertSame(
            'Could not verify Peppol participant iso6523-actorid-upis::9930:de343985244: the SML could not be queried',
            $exception->getMessage()
        );
        $this->assertSame($dnsFailure, $exception->getPrevious());
        $this->assertEquals($this->participant(), $exception->getParticipantId());
    }

    public function test_verify_throws_when_the_sml_record_has_no_usable_smp_url(): void
    {
        $this->dns->on(self::HOSTNAME, [FakeNaptrResolver::smpRecord('!.*!not-a-url!')]);

        $this->assertStringEndsWith(': the SML record has no usable SMP URL', $this->verifyFails()->getMessage());
        $this->assertSame([], $this->http->requestedUrls);
    }

    /**
     * @dataProvider unknownSmpStatusCodes
     */
    public function test_verify_throws_when_the_smp_answers_with_another_error(int $statusCode, int $expectedRequests): void
    {
        $this->registerAtSmp(new Response($statusCode));

        $exception = $this->verifyFails();

        $this->assertStringEndsWith(": the SMP answered with status {$statusCode}", $exception->getMessage());
        $this->assertInstanceOf(HttpRequestFailed::class, $exception->getPrevious());
        $this->assertCount($expectedRequests, $this->http->requestedUrls);
    }

    /**
     * @return array<string, array{int, int}>
     */
    public function unknownSmpStatusCodes(): array
    {
        return [
            '403' => [403, 1],
            '503 after three attempts' => [503, 3],
        ];
    }

    public function test_verify_throws_when_the_smp_cannot_be_reached(): void
    {
        $this->registerAtSmp(new FakeRequestException('invalid request'));

        $exception = $this->verifyFails();

        $this->assertStringEndsWith(': the SMP could not be reached', $exception->getMessage());
        $this->assertInstanceOf(FakeRequestException::class, $exception->getPrevious());
    }

    public function test_verify_throws_when_the_smp_does_not_answer_with_xml(): void
    {
        $this->registerAtSmp($this->xml('<html><body>Maintenance'));

        $exception = $this->verifyFails();

        $this->assertStringEndsWith(': the SMP did not answer with XML', $exception->getMessage());
        $this->assertInstanceOf(RuntimeException::class, $exception->getPrevious());
    }

    public function test_verify_throws_when_the_smp_does_not_answer_with_a_service_group(): void
    {
        $this->registerAtSmp($this->xml('<html><body>Maintenance</body></html>'));

        $this->assertStringEndsWith(': the SMP did not answer with a service group', $this->verifyFails()->getMessage());
    }

    public function test_the_lenient_methods_still_report_every_failure_as_unregistered(): void
    {
        $this->registerAtSmp(new Response(503));

        $this->assertFalse($this->client()->isRegistered($this->participant()));
        $this->assertEquals(MatchType::unregistered($this->participant()), $this->client()->get($this->participant()));
    }

    // SMP requests

    public function test_the_smp_is_tried_three_times(): void
    {
        $this->registerAtSmp(new Response(503));

        $this->assertFalse($this->client()->isRegistered($this->participant()));
        $this->assertCount(3, $this->http->requestedUrls);
        $this->assertSame([500000, 500000], $this->pauses);
    }

    public function test_the_participant_id_in_the_smp_url_is_percent_encoded_except_for_colons(): void
    {
        $this->dns->on($this->hostnameFor('0000:a b#c/d%e'), [FakeNaptrResolver::smpRecord('!.*!' . self::SMP . '!')]);
        $this->http->on(self::SMP, $this->xml($this->fixture('smp-service-group.xml')));

        $this->client()->get(new IdType('iso6523-actorid-upis', '0000:a b#c/d%e'));

        $this->assertSame([self::SMP . '/iso6523-actorid-upis::0000:a%20b%23c%2Fd%25e'], $this->http->requestedUrls);
    }

    // SMP failures during a search

    public function test_a_search_does_not_retry_an_smp_after_a_network_error(): void
    {
        $this->searchWithSmps('https://smp-one.example', 'https://smp-two.example');
        $this->http
            ->on('https://smp-one.example', new FakeNetworkException('timeout'))
            ->on('https://smp-two.example', new Response(404));

        $matches = $this->client()->search('x');

        $this->assertSame(
            [
                'https://smp-one.example/iso6523-actorid-upis::0208:0123456789',
                'https://smp-two.example/iso6523-actorid-upis::9925:be0987654321',
            ],
            $this->smpRequests()
        );
        $this->assertFalse($matches[0]->registered);
        $this->assertSame([], $this->pauses);
    }

    public function test_a_search_does_not_ask_an_unreachable_smp_again_for_the_next_match(): void
    {
        $this->searchWithSmps('https://smp-one.example', 'https://smp-one.example');
        $this->http->on('https://smp-one.example', new FakeNetworkException('timeout'), $this->xml($this->fixture('smp-service-group.xml')));

        $matches = $this->client()->search('x');

        $this->assertSame(['https://smp-one.example/iso6523-actorid-upis::0208:0123456789'], $this->smpRequests());
        $this->assertFalse($matches[0]->registered);
        $this->assertFalse($matches[1]->registered);
        $this->assertSame('Prefixed Company', $matches[1]->entity[0]->name[0]->name);
    }

    public function test_a_search_still_asks_other_smps_after_one_was_unreachable(): void
    {
        $this->searchWithSmps('https://smp-one.example', 'https://smp-two.example');
        $this->http
            ->on('https://smp-one.example', new FakeNetworkException('timeout'))
            ->on('https://smp-two.example', $this->xml($this->fixture('smp-service-group.xml')));

        $matches = $this->client()->search('x');

        $this->assertFalse($matches[0]->registered);
        $this->assertTrue($matches[1]->registered);
        $this->assertSame('https://smp-two.example', $matches[1]->smpUrl);
    }

    public function test_a_search_still_retries_an_smp_error_status_and_asks_that_smp_for_the_next_match(): void
    {
        $this->searchWithSmps('https://smp-one.example', 'https://smp-one.example');
        $this->http->on(
            'https://smp-one.example',
            new Response(503),
            new Response(503),
            new Response(503),
            $this->xml($this->fixture('smp-service-group.xml')),
        );

        $matches = $this->client()->search('x');

        $this->assertCount(4, $this->smpRequests());
        $this->assertFalse($matches[0]->registered);
        $this->assertTrue($matches[1]->registered);
    }

    public function test_a_search_asks_the_smp_again_after_another_client_error(): void
    {
        $this->searchWithSmps('https://smp-one.example', 'https://smp-one.example');
        $this->http->on('https://smp-one.example', new FakeRequestException('invalid request'), $this->xml($this->fixture('smp-service-group.xml')));

        $matches = $this->client()->search('x');

        $this->assertCount(2, $this->smpRequests());
        $this->assertTrue($matches[1]->registered);
    }

    public function test_a_search_reports_a_match_whose_sml_lookup_fails_as_unregistered(): void
    {
        $this->http->on(self::DIRECTORY, $this->xml($this->fixture('directory-search-multiple.xml')));
        $this->dns->failWith(new RuntimeException('SERVFAIL'));

        $matches = $this->client()->search('x');

        $this->assertFalse($matches[0]->registered);
        $this->assertFalse($matches[1]->registered);
        $this->assertSame([], $this->smpRequests());
    }

    public function test_a_single_lookup_still_retries_an_smp_after_a_network_error(): void
    {
        $this->registerAtSmp(new FakeNetworkException('timeout'));

        $this->assertFalse($this->client()->isRegistered($this->participant()));
        $this->assertCount(3, $this->http->requestedUrls);
        $this->assertSame([500000, 500000], $this->pauses);
    }

    public function test_verify_still_retries_an_smp_after_a_network_error_before_it_throws(): void
    {
        $this->registerAtSmp(new FakeNetworkException('timeout'));

        $exception = $this->verifyFails();

        $this->assertStringEndsWith(': the SMP could not be reached', $exception->getMessage());
        $this->assertInstanceOf(FakeNetworkException::class, $exception->getPrevious());
        $this->assertCount(3, $this->http->requestedUrls);
    }

    // Retry-After

    /**
     * @dataProvider honouredRetryAfterValues
     */
    public function test_a_retry_after_of_up_to_five_seconds_is_waited_for(int $statusCode, string $retryAfter, int $expectedPause): void
    {
        $this->http->on(self::DIRECTORY, new Response($statusCode, ['Retry-After' => $retryAfter]), $this->xml('<resultlist/>'));

        $this->client()->search('x');

        $this->assertCount(2, $this->http->requestedUrls);
        $this->assertSame([$expectedPause], $this->pauses);
    }

    /**
     * @return array<string, array{int, string, int}>
     */
    public function honouredRetryAfterValues(): array
    {
        return [
            'one second' => [429, '1', 1000000],
            'zero seconds' => [503, '0', 0],
            'five seconds' => [429, '5', 5000000],
            'a date in the past' => [503, 'Wed, 21 Oct 2015 07:28:00 GMT', 0],
        ];
    }

    public function test_a_retry_after_date_a_few_seconds_ahead_is_waited_for(): void
    {
        $retryAfter = gmdate('D, d M Y H:i:s \G\M\T', time() + 2);
        $this->http->on(self::DIRECTORY, new Response(503, ['Retry-After' => $retryAfter]), $this->xml('<resultlist/>'));

        $this->client()->search('x');

        $this->assertCount(2, $this->http->requestedUrls);
        $this->assertCount(1, $this->pauses);
        $this->assertGreaterThanOrEqual(1000000, $this->pauses[0]);
        $this->assertLessThanOrEqual(2000000, $this->pauses[0]);
    }

    /**
     * @dataProvider tooLongRetryAfterValues
     */
    public function test_a_longer_retry_after_fails_at_once(string $retryAfter): void
    {
        $this->http->on(self::DIRECTORY, new Response(429, ['Retry-After' => $retryAfter]), $this->xml('<resultlist/>'));

        try {
            $this->client()->search('x');
            $this->fail('Expected an exception');
        } catch (HttpRequestFailed $exception) {
            $this->assertSame(429, $exception->getStatusCode());
        }

        $this->assertCount(1, $this->http->requestedUrls);
        $this->assertSame([], $this->pauses);
    }

    /**
     * @return array<string, array{string}>
     */
    public function tooLongRetryAfterValues(): array
    {
        return [
            'six seconds' => ['6'],
            'more seconds than an integer holds' => ['99999999999999999999999'],
            'a date an hour ahead' => [gmdate('D, d M Y H:i:s \G\M\T', time() + 3600)],
        ];
    }

    /**
     * @dataProvider unusableRetryAfterValues
     */
    public function test_an_unusable_retry_after_falls_back_to_the_normal_pause(string $retryAfter): void
    {
        $this->http->on(self::DIRECTORY, new Response(503, ['Retry-After' => $retryAfter]), $this->xml('<resultlist/>'));

        $this->client()->search('x');

        $this->assertCount(2, $this->http->requestedUrls);
        $this->assertSame([500000], $this->pauses);
    }

    /**
     * @return array<string, array{string}>
     */
    public function unusableRetryAfterValues(): array
    {
        return [
            'no header' => [''],
            'words' => ['soon'],
            'negative' => ['-1'],
            'fraction' => ['1.5'],
            'number with text' => ['1 second'],
            'other date format' => ['2015-10-21T07:28:00Z'],
        ];
    }

    public function test_retry_after_pauses_may_add_up_to_five_seconds_per_request(): void
    {
        $this->http->on(
            self::DIRECTORY,
            new Response(503, ['Retry-After' => '3']),
            new Response(503, ['Retry-After' => '2']),
            $this->xml('<resultlist/>'),
        );

        $this->client()->search('x');

        $this->assertCount(3, $this->http->requestedUrls);
        $this->assertSame([3000000, 2000000], $this->pauses);
    }

    public function test_a_retry_after_that_would_bring_the_pauses_over_five_seconds_fails_at_once(): void
    {
        $this->http->on(
            self::DIRECTORY,
            new Response(503, ['Retry-After' => '5']),
            new Response(503, ['Retry-After' => '1']),
            $this->xml('<resultlist/>'),
        );

        try {
            $this->client()->search('x');
            $this->fail('Expected an exception');
        } catch (HttpRequestFailed $exception) {
            $this->assertSame(503, $exception->getStatusCode());
        }

        $this->assertCount(2, $this->http->requestedUrls);
        $this->assertSame([5000000], $this->pauses);
    }

    public function test_the_normal_pause_counts_towards_the_five_seconds_too(): void
    {
        $this->http->on(
            self::DIRECTORY,
            new Response(503, ['Retry-After' => '4']),
            new FakeNetworkException('timeout'),
            new FakeNetworkException('timeout'),
            new FakeNetworkException('timeout'),
            $this->xml('<resultlist/>'),
        );

        try {
            $this->client()->search('x');
            $this->fail('Expected a network exception');
        } catch (FakeNetworkException $exception) {
            $this->assertCount(4, $this->http->requestedUrls);
        }

        $this->assertSame([4000000, 500000, 500000], $this->pauses);
    }

    public function test_a_retry_after_status_after_network_errors_counts_their_pauses(): void
    {
        $this->http->on(
            self::DIRECTORY,
            new FakeNetworkException('timeout'),
            new Response(503, ['Retry-After' => '5']),
            $this->xml('<resultlist/>'),
        );

        $this->expectException(HttpRequestFailed::class);

        try {
            $this->client()->search('x');
        } finally {
            $this->assertSame([500000], $this->pauses);
        }
    }

    public function test_a_network_error_pauses_the_normal_time_even_after_a_retry_after(): void
    {
        $this->http->on(
            self::DIRECTORY,
            new Response(503, ['Retry-After' => '2']),
            new FakeNetworkException('timeout'),
            $this->xml('<resultlist/>'),
        );

        $this->client()->search('x');

        $this->assertSame([2000000, 500000], $this->pauses);
    }

    // Request factory

    public function test_a_client_that_is_a_request_factory_creates_its_own_requests(): void
    {
        $this->http->on(self::DIRECTORY, $this->xml('<resultlist/>'));

        $this->client()->search('x');

        $this->assertSame(1, $this->http->createdRequests);
    }

    public function test_an_explicit_request_factory_is_used(): void
    {
        $factory = new FakeHttpClient();
        $this->http->on(self::DIRECTORY, $this->xml('<resultlist/>'));

        (new PeppolDirectoryClient(new PlainHttpClient($this->http), null, $factory, $this->dns))->search('x');

        $this->assertSame(1, $factory->createdRequests);
        $this->assertSame(0, $this->http->createdRequests);
    }

    public function test_a_client_that_is_not_a_request_factory_gets_a_discovered_one(): void
    {
        $this->http->on(self::DIRECTORY, $this->xml('<resultlist/>'));

        $matches = (new PeppolDirectoryClient(new PlainHttpClient($this->http), null, null, $this->dns))->search('x');

        $this->assertSame([], $matches);
        $this->assertSame([self::DIRECTORY . '?q=x'], $this->http->requestedUrls);
    }

    public function test_it_can_be_constructed_without_arguments(): void
    {
        $this->assertInstanceOf(PeppolDirectoryClient::class, new PeppolDirectoryClient());
        $this->assertInstanceOf(PeppolDirectoryClient::class, new PeppolDirectoryClient(new Psr18Client(), Environment::production()));
    }

    private function verifyFails(): ParticipantLookupFailed
    {
        try {
            $this->client()->verify($this->participant());
        } catch (ParticipantLookupFailed $exception) {
            return $exception;
        }

        $this->fail('Expected verify() to throw');
    }

    private function client(?Environment $environment = null): PeppolDirectoryClient
    {
        return $this->recordPauses(new PeppolDirectoryClient($this->http, $environment ?? Environment::production(), null, $this->dns));
    }

    private function recordPauses(PeppolDirectoryClient $client): PeppolDirectoryClient
    {
        $pauses = &$this->pauses;
        $recorder = static function (int $microseconds) use (&$pauses): void {
            $pauses[] = $microseconds;
        };

        Closure::bind(
            function () use ($recorder): void {
                $this->sleep = $recorder;
            },
            $client,
            PeppolDirectoryClient::class,
        )();

        return $client;
    }

    private function participant(): IdType
    {
        return new IdType('iso6523-actorid-upis', '9930:de343985244');
    }

    /**
     * @param Response|Throwable ...$smpResponses
     */
    private function registerAtSmp(...$smpResponses): void
    {
        $this->dns->on(self::HOSTNAME, [FakeNaptrResolver::smpRecord('!.*!' . self::SMP . '/!')]);
        $this->http->on(self::SMP, ...($smpResponses ?: [$this->xml($this->fixture('smp-service-group.xml'))]));
    }

    private function searchWithSmps(string $firstSmp, string $secondSmp): void
    {
        $this->http->on(self::DIRECTORY, $this->xml($this->fixture('directory-search-multiple.xml')));
        $this->dns
            ->on($this->hostnameFor('0208:0123456789'), [FakeNaptrResolver::smpRecord("!.*!{$firstSmp}!")])
            ->on($this->hostnameFor('9925:be0987654321'), [FakeNaptrResolver::smpRecord("!.*!{$secondSmp}!")]);
    }

    /**
     * @return array<int, string>
     */
    private function smpRequests(): array
    {
        return array_values(
            array_filter(
                $this->http->requestedUrls,
                static fn(string $url): bool => strpos($url, self::DIRECTORY) !== 0,
            )
        );
    }

    private function hostnameFor(string $participantValue): string
    {
        $hash = rtrim(Encoding::base32Encode(hash('sha256', strtolower($participantValue), true)), '=');

        return "{$hash}.iso6523-actorid-upis.participant.sml.prod.tech.peppol.org.";
    }

    private function xml(string $body): Response
    {
        return new Response(200, ['Content-Type' => 'application/xml'], $body);
    }

    /**
     * @return array<int, string>
     */
    private function docTypeValues(MatchType $match): array
    {
        return array_map(static fn(IdType $docTypeId): string => $docTypeId->value, $match->docTypeId);
    }
}
