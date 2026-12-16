# Peppol Directory Client
[![Tests](https://github.com/loppep/peppol-directory-client/actions/workflows/tests.yml/badge.svg)](https://github.com/loppep/peppol-directory-client/actions/workflows/tests.yml)
[![Latest version](https://img.shields.io/packagist/v/loppep/peppol-directory-client)](https://packagist.org/packages/loppep/peppol-directory-client)
[![PHP version](https://img.shields.io/packagist/dependency-v/loppep/peppol-directory-client/php)](https://packagist.org/packages/loppep/peppol-directory-client)
[![Total downloads](https://img.shields.io/packagist/dt/loppep/peppol-directory-client)](https://packagist.org/packages/loppep/peppol-directory-client)
[![License](https://img.shields.io/packagist/l/loppep/peppol-directory-client)](LICENSE)

An API client for searching Peppol participants in the Peppol Directory.  
The additional SMP check ensures that the participant is actually reachable via Peppol.  
This was mainly implemented because of the following reason found in the documentation of the Peppol Directory:
> A crucial governance note: updating the Directory is performed by SMP providers and is not mandatory. Therefore, a company can be fully routable on Peppol and still not appear in the public Directory. This does not invalidate their Peppol status; it only means their SMP has not published a “business card” to the Directory.


## Getting started

Requires PHP 7.4 or 8.x.

Install our library
```bash
composer require loppep/peppol-directory-client
```

Install a PSR-18 library, e.g. Symfony HttpClient
```bash
composer require symfony/http-client
```

Install a PSR-7 library, e.g. Nyholm PSR-7
```bash
composer require nyholm/psr7
```

## Search for a Peppol participant
This performs a search in the Peppol Directory and additionally checks the SMP of every match. It returns the first page of results (at most 20 matches), and each match costs a DNS lookup and an SMP request, so give your HTTP client a sensible timeout.
```php
use Http\Discovery\Psr18Client;
use Loppep\PeppolDirectoryClient\Enum\Environment;
use Loppep\PeppolDirectoryClient\PeppolDirectoryClient;

$directory = new PeppolDirectoryClient(
    new Psr18Client(),
    Environment::production()
);
$directory->search('DE343985244');
```

### Fetch more results
`searchPage()` fetches any page, with a page size of your choice, and tells you how many results there are. Smaller pages are faster, since every match is checked with its SMP. The Directory serves results up to index 1000.
```php
$page = $directory->searchPage('bakkerij', $pageIndex = 0, $pageSize = 10);

$page->matches;          // MatchType objects, verified like those of search()
$page->totalResultCount; // all results the Directory found
$page->hasMorePages();   // whether the next page exists and can be fetched
```

## Get a Peppol participant by their ID
This bypasses the Peppol Directory and checks directly with the SMP.
```php
use Http\Discovery\Psr18Client;
use Loppep\PeppolDirectoryClient\Data\IdType;
use Loppep\PeppolDirectoryClient\Enum\Environment;
use Loppep\PeppolDirectoryClient\PeppolDirectoryClient;

$directory = new PeppolDirectoryClient(
    new Psr18Client(),
    Environment::production()
);
$directory->get(
    new IdType(
        $scheme = 'iso6523-actorid-upis',
        $value = '9930:de343985244'
    )
);
```

## Quickly check if a Peppol participant is registered
This bypasses the Peppol Directory and checks directly with the SMP.
```php
use Http\Discovery\Psr18Client;
use Loppep\PeppolDirectoryClient\Data\IdType;
use Loppep\PeppolDirectoryClient\Enum\Environment;
use Loppep\PeppolDirectoryClient\PeppolDirectoryClient;

$directory = new PeppolDirectoryClient(
    new Psr18Client(),
    Environment::production()
);
$directory->isRegistered(
    new IdType(
        $scheme = 'iso6523-actorid-upis',
        $value = '9930:de343985244'
    )
);
```

## Tell an outage apart from an unregistered participant
`get()` and `isRegistered()` also report a participant as unregistered when the SML or its SMP cannot be reached. `verify()` only does so when that is certain: the SML has no SMP for the participant, or the SMP answers that it does not know them. Otherwise it throws, so you can try again later instead of, for example, sending the invoice by email.
```php
use Loppep\PeppolDirectoryClient\Data\IdType;
use Loppep\PeppolDirectoryClient\Exception\ParticipantLookupFailed;

try {
    $match = $directory->verify(new IdType('iso6523-actorid-upis', '9930:de343985244'));
} catch (ParticipantLookupFailed $exception) {
    // Unknown for now: the SML or the SMP could not be asked. $exception->getPrevious() says why.
}
```

## What you get back
`search()` returns a list of `MatchType` objects, `searchPage()` returns a `SearchResult` holding them, and `get()` and `verify()` return one.

| Property | Contents |
| --- | --- |
| `participantId` | The participant's `IdType` (`scheme` and `value`) |
| `registered` | Whether the participant was found through the SML and its SMP |
| `docTypeId` | The document types the SMP says the participant accepts, as `IdType` objects |
| `smpUrl` | The participant's SMP, or `null` when it is not registered |
| `entity` | Business card data from the Directory (names, country, identifiers, contacts). Only filled by `search()`. |

A participant that cannot be verified through its SMP comes back as unregistered, without document types or SMP. Search results keep the Directory's business card data in `entity`. Except in `verify()`, this also happens when the SMP or DNS is temporarily unreachable.

`search()` and `searchPage()` throw when the Directory itself cannot be reached. When it answers with an error, the exception is an `HttpRequestFailed`, whose `getStatusCode()` and `getUrl()` tell you more. `get()` and `isRegistered()` do not throw.

Failed requests are retried when the error is likely temporary (a network error, 429 or 5xx): up to 5 attempts for the Directory and 3 for an SMP, 500 ms apart. A `Retry-After` header is honoured, but all pauses of one request together last at most 5 seconds. A retry that would wait longer is not made.

During a search, an SMP that fails with a network error (usually a timeout) is not retried, and it is not asked again for the other matches of that search: they come back unverified. So a hanging SMP costs one timeout per search, not one per match. Still, set a timeout on your HTTP client, since PHP's default is 60 seconds.

## Check whether a participant accepts a document type
```php
use Loppep\PeppolDirectoryClient\Data\IdType;

$match = $directory->get(new IdType('iso6523-actorid-upis', '9930:de343985244'));

$match->supportsDocTypeId(
    new IdType(
        'busdox-docid-qns',
        'urn:oasis:names:specification:ubl:schema:xsd:Invoice-2::Invoice##urn:cen.eu:en16931:2017#compliant#urn:fdc:peppol.eu:2017:poacc:billing:3.0::2.1'
    )
);
```

## Cache results
`toArray()` gives a plain array you can store, and `fromArray()` restores it.
```php
use Loppep\PeppolDirectoryClient\Data\MatchType;

$cached = $match->toArray();

$match = MatchType::fromArray($cached);
```
A `SearchResult` from `searchPage()` works the same way, with `SearchResult::fromArray()`.

## Use the Peppol test network
```php
$directory = new PeppolDirectoryClient(
    new Psr18Client(),
    Environment::testing()
);
```

## Use your own request factory or DNS resolver
Both constructor arguments are optional. By default, requests are built by the HTTP client itself when it is also a PSR-17 request factory (as `Psr18Client` is), otherwise by a discovered one. SML lookups use PHP's own DNS resolver.
```php
use Loppep\PeppolDirectoryClient\Dns\NaptrResolver;
use Loppep\PeppolDirectoryClient\Dns\NativeNaptrResolver;
use Loppep\PeppolDirectoryClient\Enum\Environment;
use Loppep\PeppolDirectoryClient\PeppolDirectoryClient;
use Nyholm\Psr7\Factory\Psr17Factory;
use Symfony\Component\HttpClient\Psr18Client;

// Returns NAPTR records in the format of dns_get_record(), an empty array when there are none, and throws
// when the lookup itself fails. This one keeps them in memory.
class CachingNaptrResolver implements NaptrResolver
{
    private NaptrResolver $resolver;

    private array $records = [];

    public function __construct()
    {
        $this->resolver = new NativeNaptrResolver();
    }

    public function resolve(string $hostname): array
    {
        return $this->records[$hostname] ??= $this->resolver->resolve($hostname);
    }
}

$directory = new PeppolDirectoryClient(
    new Psr18Client(),
    Environment::production(),
    new Psr17Factory(),
    new CachingNaptrResolver()
);
```

## Running the tests
```bash
composer test            # unit tests, no network needed
composer test:live       # calls the real Peppol Directory, SML and SMPs
composer test:mutation   # mutation testing with Infection, needs PCOV or Xdebug
```

## License
MIT. See [LICENSE](LICENSE).
