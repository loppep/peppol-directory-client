# AGENTS.md

Instructions for coding agents working in this repository. Read `ARCHITECTURE.md` first: it explains the Directory, SML and SMP lookup flow and lists known bugs.

## What this is

A small, framework free PHP library (`loppep/peppol-directory-client`) that searches the Peppol Directory and verifies participants against the SML and their SMP. It is published on Packagist, so every public class, method and property in `src/` is public API.

## Setup

```bash
composer install
```

`composer.lock`, `vendor/` and `build/` are gitignored.

## Verifying a change

Run all of these before you call a change done:

```bash
composer test            # unit tests, no network
composer test:mutation   # Infection, must stay at 100% MSI; needs PCOV or Xdebug
composer test:live       # a handful of read only calls to the real Peppol services
```

CI (`.github/workflows/tests.yml`) runs the unit tests and Infection on PHP 7.4 to 8.6. Before pushing, run them locally on at least **PHP 7.4 and the newest PHP 8**. Some bugs only show up on 7.4 (`substr()` returns `false` there, notices are hidden without an `error_reporting` setting).

Without local installs, use Docker images with PCOV. Resolve dependencies for an older PHP with `composer config platform.php 7.4.33` (for example) in a scratch copy, not in the repository. Known quirks of the official images:

* `php:7.4-cli` and `php:8.0-cli` are on Debian bullseye, whose mirrors moved to `archive.debian.org`.
* `php:8.6-cli` has no `pecl` (build PCOV from source with `phpize`) and no `mbstring` (`docker-php-ext-install mbstring`, which needs `libonig-dev`).

When a mutant survives, add a test that kills it. Only add an ignore to `infection.json.dist` for a mutant that is truly equivalent, and list it in the Tests section of `ARCHITECTURE.md`. Infection 0.31 matches `ignoreSourceCodeByRegex` against the whole removed line, so wrap patterns in `.*`. Infection 0.26 (the version Composer picks on PHP 7.4) does not read `infection.json5`.

### Writing tests

* Unit tests go in `tests/Unit` and must not touch the network. Use `tests/Fakes/FakeHttpClient` (responses per URL prefix, records requested URLs) and `tests/Fakes/FakeNaptrResolver` (records per hostname). Pass them to the client's constructor.
* Live tests go in `tests/Live` with `@group live`. Keep them few and read only.
* Tests must run on PHPUnit 9.6 (the last version that supports PHP 7.4): data providers through `@dataProvider` annotations, no attributes.
* Retry pauses do not really wait in unit tests: the test's `client()` helper replaces the client's private `$sleep` closure with one that records the pauses in `$this->pauses`. Assert those instead of measuring time, and keep tests that really sleep to a minimum, because Infection skips mutants whose tests take too long.

## Checking compatibility

Before releasing, compare the change against the last release:

* **Public API.** Dump every public class, method, parameter, default, return type, property and constant with reflection for both versions, and diff. Only additions are allowed.
* **Behaviour.** Run the same inputs through every public method of both versions and diff the output. Explain every difference in the release notes.
* **Live data.** When parsing changes, compare old and new results on real responses from many SMPs, not only on fixtures.

## Code rules

### Compatibility

The library supports `php: ^7.4 || ^8.0`. Do not use:

* constructor property promotion
* native enums (use the `Environment` style: private constructor plus static factories)
* `match`, the nullsafe operator `?->`, named arguments
* `readonly`, union types or `mixed` in signatures
* trailing commas in parameter declarations (trailing commas in call arguments are fine)
* `str_contains`, `str_starts_with` and other PHP 8 only functions

Do not raise the minimum PHP version or add runtime dependencies without asking.

Do not break existing callers. New constructor arguments go at the end and must be optional. Do not remove, rename or narrow anything public, and do not change serialized keys.

### Style

Follow the existing code:

* `declare(strict_types=1);` at the top of every file.
* Import global functions with `use function ...;` below the class imports.
* Typed properties plus a docblock on every property and method, including `@param`, `@return` and `@throws`.
* Static closures (`static fn (...)`) in `array_map` and `array_filter`.
* Multi line calls with one argument per line and a trailing comma.

### Data objects

Every class in `src/Data/` (except the internal `SmpInformation`) must keep these in sync:

* constructor parameters
* `fromXml()`
* `fromArray()`
* `jsonSerialize()`

When you add, rename or remove a property, update all four, and make sure `fromArray(json_decode(json_encode($obj), true))` still round trips. Applications cache serialized results, so renaming or removing a key is a breaking change. New keys must be optional in `fromArray()` (`?? null` or a default) so previously cached data still loads.

`with*()` methods return a new instance and must copy every property. Do not mutate an existing instance inside the client.

### XML

* Always go through `Util\Xml::fromResponse()`, which strips namespaces. Do not add namespace aware XPath elsewhere.
* Read repeated elements with `Xml::elements($element->child)`. Do not use `is_array($element->child)`: it is always false for SimpleXML, so only the first element would be read.

### Network behaviour

* All HTTP must go through `PeppolDirectoryClient::request()` so retries apply consistently.
* All DNS must go through the injected `NaptrResolver`.
* SMP and DNS failures mean "unregistered". Directory failures throw. Keep that distinction unless the change is explicitly about error handling.
* Do not change the requests the library sends (URLs, encoding, headers) without testing the new form against several live SMPs first. Existing integrations depend on them.
* The Peppol services are public infrastructure. Do not write loops or scripts that hammer them.

## Documentation

* Update `README.md` when the public API changes.
* Update `ARCHITECTURE.md` when the lookup flow, error handling or data shapes change, and remove entries from its Known issues list when you fix them.
* In Markdown files, do not use dashes (em dash or hyphen) as punctuation. Use periods, commas or parentheses.

## Git

* Conventional commit prefixes, as in the history: `feat:`, `fix:`, `chore:`. Lowercase, short, imperative.
* No `Co-Authored-By` trailers, tool attribution or generated by footers in commit messages.
* Do not commit `composer.lock` or `vendor/`.
