# Architecture

This document describes how `loppep/peppol-directory-client` is built, how a lookup flows through it, and where its sharp edges are. Read it before changing behaviour in `src/`.

## Purpose

The library answers two questions about a Peppol participant:

1. Who is this company (name, country, identifiers, contacts)? This comes from the public **Peppol Directory**.
2. Can it actually receive documents over Peppol, and which document types? This comes from the **SML** (DNS) and the participant's **SMP**.

The second check exists because publishing to the Directory is optional for SMP providers. A participant can be fully routable on Peppol without a Directory entry, and a Directory entry alone does not prove the participant is still registered. The SMP is treated as the source of truth for registration and supported document types. The Directory is only used for discovery by free text and for business card data.

## Layout

```
src/
  PeppolDirectoryClient.php   Public entry point. All network I/O lives here.
  Enum/Environment.php        Production or testing endpoints (Directory URL, SML DNS zone).
  Dns/NaptrResolver.php       Interface for the SML lookup, so it can be replaced (tests, caching, DNS over HTTPS).
  Dns/NativeNaptrResolver.php Default implementation on top of dns_get_record().
  Exception/                  HttpRequestFailed (non 200 response), ParticipantLookupFailed (verify() could not
                              ask the SML or SMP), DnsLookupFailed (thrown by NativeNaptrResolver).
  Data/                       Value objects returned to callers.
    SearchResult.php          One page of search results: the matches plus the Directory's paging numbers.
    MatchType.php             One participant: id, document types, entities, registered flag, SMP URL.
    EntityType.php            Business card entity: names, country, identifiers, contacts, dates.
    IdType.php                A (scheme, value) pair. Used for participant and document type ids.
    NameType.php              A name with an optional language.
    ContactType.php           A contact (type, name, phone, email).
    SmpInformation.php        Internal. SMP base URL plus the parsed service group XML.
  Util/Xml.php                Turns a PSR-7 response into a namespace free SimpleXMLElement.
```

The class names (`MatchType`, `EntityType`, `IdType`, ...) mirror the element types of the Peppol Directory XML search API, so the mapping from XML to objects is one to one.

## External systems

| System | Protocol | Used for | Configured by |
| --- | --- | --- | --- |
| Peppol Directory | HTTPS, `GET /search/1.0/xml?q=...` | Free text search, business card data | `Environment::peppolDirectoryUrl()` |
| SML | DNS `NAPTR` lookup through a `NaptrResolver` | Resolving a participant id to its SMP URL | `Environment::peppolSmlDnsZoneName()` |
| SMP | HTTP(S), `GET {smpUrl}/{scheme}::{value}` | Confirming registration, listing document types | Discovered through the SML |

Endpoints per environment:

| Environment | Directory | SML zone |
| --- | --- | --- |
| `Environment::production()` | `https://directory.peppol.eu` | `participant.sml.prod.tech.peppol.org.` |
| `Environment::testing()` | `https://test-directory.peppol.eu` | `participant.sml.test.tech.peppol.org.` |

These are OpenPeppol's own SML zones. The European Commission zones (`edelivery.tech.ec.europa.eu.` and `acc.edelivery.tech.ec.europa.eu.`) stopped answering for participants after the SML insourcing deadline of 31 August 2026. If every participant suddenly reports as unregistered, check these zones first.

HTTP goes through any PSR-18 client the caller injects. DNS goes through a `NaptrResolver`, the optional fourth constructor argument, which defaults to `NativeNaptrResolver` (PHP's own resolver). The native resolver silences the warning `dns_get_record()` raises on a failed lookup and returns no records instead, so frameworks that turn warnings into exceptions do not see one.

## Public API

`PeppolDirectoryClient` has five public methods. `search()`, `get()` and `isRegistered()` are the original API and behave as they always did: any failure to reach the SML or an SMP means "not registered". `searchPage()` and `verify()` were added later, as new methods, because changing what the original methods return or throw would break callers, and adding parameters to them would break subclasses that override them.

### `search(string $query): MatchType[]`

1. Request the Directory search endpoint with the URL encoded query and no paging parameters, so the Directory returns its first page of 20.
2. Parse the `resultlist` into a `SearchResult`, every `match` with `MatchType::fromXml()`.
3. For each match, resolve the SMP through the SML and fetch the service group.
4. If that fails, the match is marked unregistered: no document types and no SMP URL, but the Directory's entities are kept.
5. If it succeeds, replace the Directory's document type list with the one from the SMP and attach the SMP URL.

Lookups per match run sequentially. A search with N results costs 1 Directory request plus N DNS lookups plus at most N SMP requests (no SMP request is made when DNS finds nothing), not counting retries. Callers that need a fast answer should use `searchPage()` with a small page, and give their PSR-18 client a short timeout.

To bound the worst case, a search treats SMP network errors differently from single lookups (`getSmpInformationDuringSearch()`):

* A network error from an SMP is not retried. With PHP's default socket timeout of 60 seconds, retries would make one hanging SMP cost 3 minutes per match.
* An SMP that failed with a network error is remembered for the rest of that search, and the following matches on the same SMP are reported unverified without a request. Many participants share an SMP, so this keeps a search to at most one timeout per distinct SMP. Error statuses (5xx, 429) are still retried and do not mark the SMP, because they arrive quickly.
* Nothing is remembered between searches: the client keeps no state.

### `searchPage(string $query, int $pageIndex = 0, int $pageSize = 20): SearchResult`

Same as `search()`, but sends `rpi` (page index) and `rpc` (page size) and returns the whole `SearchResult`: the verified matches plus `totalResultCount`, `pageIndex` and `pageSize` from the `resultlist` attributes. A negative index or a size below 1 throws an `InvalidArgumentException` without a request. The Directory answers 400 when the last requested index is above 1000 (`SearchResult::MAX_RESULT_INDEX`), and `hasMorePages()` takes that limit into account.

### `get(IdType $participantId): MatchType`

Skips the Directory. Resolves the SMP through the SML, fetches the service group and returns a `MatchType` with document types and SMP URL but no entities. Returns `MatchType::unregistered()` when the participant cannot be resolved, for whatever reason.

### `verify(IdType $participantId): MatchType`

Same as `get()`, but only returns `MatchType::unregistered()` when the participant is certainly not registered: the SML has no NAPTR record with service `Meta:SMP` for it, or the SMP answers 404 or 410. Every other failure throws a `ParticipantLookupFailed`, whose message names the step and whose previous exception is the cause:

* the resolver threw (the SML could not be queried),
* the SML has an SMP record, but no regex gives a usable URL,
* the SMP request failed (another status, or a client exception after the retries),
* the SMP answered with something that is not XML, or not a `ServiceGroup`.

### `isRegistered(IdType $participantId): bool`

Same resolution as `get()`, returning only whether it succeeded. It still downloads the full service group.

## SMP resolution

This is the core of the library, in the private methods of `PeppolDirectoryClient` starting at `lookUpSmpInformation()`. It follows the Peppol SML specification for NAPTR based lookups.

1. **Build the hostname.** Lowercase the participant id value (multibyte aware), take its SHA256 hash, Base32 encode it (via `paragonie/constant_time_encoding`), strip the `=` padding, then append the scheme and the SML zone:
   `{base32(sha256(lower(value)))}.{scheme}.{zone}`
2. **Query NAPTR records** for that hostname through the `NaptrResolver`. A resolver returns an empty array when the hostname has no records (NXDOMAIN or no data) and throws when the lookup itself fails. `NativeNaptrResolver` relies on `dns_get_record()`, which returns `false` only for real failures (on both macOS and Linux). Keep the ones with flag `U` and service `Meta:SMP`, compared case insensitively. Sort them by order, then preference (RFC 3403). A missing order or preference counts as 0, and records that tie keep their DNS order.
3. **Apply each record's regex** until one gives a usable URL. The `regex` field has the form `!pattern!replacement!` with an optional `i` flag (RFC 3402). The first character is the delimiter, and an escaped delimiter (`\!`) is allowed inside. The pattern must match the hostname. The result is the replacement, with `\1` to `\9` replaced by the captured groups, so it replaces the whole hostname. It must be an `http` or `https` URL with a host. A trailing slash is trimmed. Current SML records all have the form `!.*!https://smp.example!`.
4. **Fetch the service group** at `{smpUrl}/{scheme}::{value}`. The id is percent encoded as the SMP specification asks, except for colons, which stay literal. Real participant ids consist of letters, digits and colons (all 1000 results of a live search did), so for them the URL is exactly the one this library has always sent. Only unusual ids (with spaces, `#`, `/` or `%`) change, and those produced broken URLs before. The response must be XML with a `ServiceGroup` root element.
5. **Extract document types** from every `ServiceMetadataReference/@href`. The part after the last `/services/` (or after the last `/` when there is none) is percent decoded with `rawurldecode()` and split on the first `::` into a document type `IdType`. Decoding after taking that part keeps encoded slashes inside the id, and `+` stays a plus sign. References without both a scheme and a value are skipped.

`lookUpSmpInformation()` returns `null` when the participant is certainly not registered and throws `ParticipantLookupFailed` otherwise (see `verify()`). `getSmpInformationForParticipantId()`, used by the original methods, turns every exception into `null` as well.

## HTTP and error handling

All HTTP goes through the private `request()` method:

* Only `GET` is sent.
* A 200 response is a success. Anything else is a failure.
* Network errors (`NetworkExceptionInterface`), 429 and 500 to 599 responses are retried, up to 5 attempts in total for the Directory and 3 for an SMP. An SMP is asked once per match, so fewer attempts keep a search with one slow SMP from taking much longer. During a search, network errors from an SMP are not retried at all (see `search()`).
* The pause is 500 ms, unless a 429 or 5xx response has a `Retry-After` header, in seconds or as an HTTP date. An unreadable value falls back to 500 ms. Network errors always pause 500 ms.
* All pauses of one request together last at most 5 seconds (`MAX_PAUSE_SECONDS`). A retry whose pause would go over that is not made, and the last failure is thrown at once, rather than block the caller. Without `Retry-After`, the pauses stay below that (at most 4 times 500 ms).
* Other statuses (such as 404) and other client exceptions (such as `RequestExceptionInterface`) fail immediately without retrying.
* After the last attempt the exception is thrown. A non 200 response becomes an `HttpRequestFailed` (a `RuntimeException` with the message the library has always used), which carries the status code and the URL.

Error behaviour differs per call site:

* A failing **Directory** request propagates out of `search()` and `searchPage()`.
* A failing **SMP** request or **DNS** lookup is swallowed by `search()`, `searchPage()`, `get()` and `isRegistered()` and reported as an unregistered participant. `verify()` tells the two apart.

Requests are built by a `RequestFactoryInterface`, the optional third constructor argument. When it is omitted, the HTTP client is used if it is also a request factory (as `Http\Discovery\Psr18Client`, the default client, is), otherwise one is found through `Psr17FactoryDiscovery`.

## XML handling

`Util\Xml::fromResponse()` strips namespace declarations (single or double quoted) and element prefixes with regular expressions before calling `simplexml_load_string()`. This lets the rest of the code use plain property access (`$element->participantID`) and unprefixed XPath (`//ServiceMetadataReference`) for both Directory and SMP documents, at the cost of not being a real XML namespace aware parser. The whole body is read, even when the stream was read before.

A response that is not valid XML throws a `RuntimeException`. The parser runs with `LIBXML_NOERROR | LIBXML_NOWARNING`, so it raises no PHP warning and leaves the application's libxml error mode alone. When the application has turned on `libxml_use_internal_errors()`, the parse error is still added to its buffer, as with any parse.

Repeated elements (`match`, `docTypeID`, `entity`, `name`, `identifier`, `contact`) are read with `Xml::elements($element->child)`, which returns every sibling as an array. Reading `$element->child` directly only gives the first one.

## Data objects

Every class in `Data/` except `SmpInformation` follows the same shape:

* Public typed properties.
* A constructor taking every property.
* `fromXml(SimpleXMLElement)` for parsing API responses.
* `fromArray(array)` for rebuilding from serialized data.
* `jsonSerialize()` returning the same keys that `fromArray()` reads.

`fromArray(json_decode(json_encode($object), true))` is meant to round trip. `MatchType::fromArray()` treats a missing `registered` key as `false`. Every release has serialized that key (1.0.x as a public property, later ones through `jsonSerialize()`), so this only matters for arrays built by hand. The other keys it reads are still required, except `smpUrl`. `MatchType::toArray()` does exactly that encode and decode to give a plain nested array. Pass `toArray()` output to `fromArray()`, not `jsonSerialize()` output, which still contains nested objects. This lets applications cache results (for example in a database or cache store) and restore them without hitting the network again.

`SearchResult` follows the same shape (without `fromXml()` taking a single match: it reads the whole `resultlist`) and has its own `toArray()`. Its keys are `matches`, `totalResultCount`, `pageIndex` and `pageSize`.

`MatchType` and `SearchResult` are treated as immutable by the client: `withDocTypeId()`, `withSmpUrl()` and `withMatches()` return new instances. The properties are still public and writable, because the library targets PHP 7.4 and cannot use `readonly`.

`SmpInformation` is internal plumbing. It holds a `SimpleXMLElement` and is not serializable.

## Design constraints

* **PHP 7.4 and 8.x.** No constructor promotion, enums, `match`, `readonly`, named arguments, nullsafe operator, union types in signatures, or trailing commas in parameter lists. `Environment` is a class with private constructor and static factories instead of a native enum for this reason.
* **No hard HTTP dependency.** Only PSR interfaces and `php-http/discovery` are required. The Symfony client and Nyholm PSR-7 are dev dependencies.
* **No framework.** Plain PHP, PSR-4 autoloading under `Loppep\PeppolDirectoryClient\`.
* **Stateless.** No caching, no logging. Both are left to the caller.
* **No breaking changes.** The library is published on Packagist and callers cache serialized results. New constructor arguments go at the end and are optional, and serialized keys stay the same.

## Tests

* `composer test` runs the unit tests in `tests/Unit`. They need no network: HTTP goes through `tests/Fakes/FakeHttpClient` and DNS through `tests/Fakes/FakeNaptrResolver`. Fixtures in `tests/Fixtures` include a real Directory response and a real SMP service group.
* `composer test:live` runs `tests/Live` against the real Directory, SML and SMPs.
* `composer test:mutation` runs Infection and requires a mutation score of 100%. It needs a coverage driver (PCOV or Xdebug).

`infection.json.dist` ignores a few equivalent mutants, which no test can tell apart from the original:

* integer changes to the JSON depth in `MatchType::toArray()` and `SearchResult::toArray()`,
* the `throw` in the `default` branches of `Environment`, which cannot be reached because the constructor is private.

`.github/workflows/tests.yml` runs the unit tests and Infection on every PHP version from 7.4 to 8.6, on pushes to `main` and on pull requests. Composer picks a different Infection version depending on PHP (0.26 up to 8.0, 0.29 on 8.1, 0.31 from 8.2), and the configuration works with all three. A separate job runs the live tests on pushes to `main`, weekly, and on demand, so changes on the Peppol network show up without a commit. Some bugs only show up on 7.4. For example, `substr()` returns `false` there instead of an empty string.

## Known issues

These are present in the code as of this document. Fix them deliberately and update this section.

1. **The original methods still report an outage as "not registered".** `search()`, `searchPage()`, `get()` and `isRegistered()` cannot tell a participant that is not on Peppol from an SML or SMP that is down, because changing that would break callers. `verify()` can. Search results have no strict variant yet.
2. **Lookups per match run one after another.** PSR-18 has no way to send requests concurrently, so a page of N matches takes N DNS lookups and up to N SMP requests in sequence. Small pages through `searchPage()` and a short client timeout are the remedies.
