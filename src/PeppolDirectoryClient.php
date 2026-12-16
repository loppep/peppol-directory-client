<?php

declare(strict_types=1);

namespace Loppep\PeppolDirectoryClient;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Http\Discovery\Psr17FactoryDiscovery;
use Http\Discovery\Psr18Client;
use Loppep\PeppolDirectoryClient\Data\IdType;
use Loppep\PeppolDirectoryClient\Data\MatchType;
use Loppep\PeppolDirectoryClient\Data\SearchResult;
use Loppep\PeppolDirectoryClient\Data\SmpInformation;
use Loppep\PeppolDirectoryClient\Dns\NaptrResolver;
use Loppep\PeppolDirectoryClient\Dns\NativeNaptrResolver;
use Loppep\PeppolDirectoryClient\Enum\Environment;
use Loppep\PeppolDirectoryClient\Exception\HttpRequestFailed;
use Loppep\PeppolDirectoryClient\Exception\ParticipantLookupFailed;
use Loppep\PeppolDirectoryClient\Util\Xml;
use ParagonIE\ConstantTime\Encoding;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use InvalidArgumentException;
use SimpleXMLElement;
use Throwable;

use function array_filter;
use function array_keys;
use function array_map;
use function array_sum;
use function asort;
use function count;
use function explode;
use function hash;
use function in_array;
use function is_string;
use function max;
use function mb_strtolower;
use function parse_url;
use function preg_match;
use function preg_quote;
use function preg_split;
use function rawurldecode;
use function rawurlencode;
use function rtrim;
use function sprintf;
use function str_replace;
use function strlen;
use function strrpos;
use function strtolower;
use function strtoupper;
use function strtr;
use function substr;
use function time;
use function usleep;

class PeppolDirectoryClient
{
    private const DIRECTORY_MAX_ATTEMPTS = 5;

    private const SMP_MAX_ATTEMPTS = 3;

    private const BACK_OFF_MICROSECONDS = 500000;

    private const MAX_PAUSE_SECONDS = 5;

    private const MICROSECONDS_PER_SECOND = 1000000;

    /**
     * @var ClientInterface|Psr18Client
     */
    private ClientInterface $http;

    /**
     * @var RequestFactoryInterface
     */
    private RequestFactoryInterface $requestFactory;

    /**
     * @var Environment
     */
    private Environment $environment;

    /**
     * @var NaptrResolver
     */
    private NaptrResolver $naptrResolver;

    /**
     * Pauses between attempts. Tests replace it to record the pauses instead of waiting.
     *
     * @var Closure(int): void
     */
    private Closure $sleep;

    /**
     * @param ClientInterface|null $http
     * @param Environment|null $environment
     * @param RequestFactoryInterface|null $requestFactory defaults to $http when it is a request factory, otherwise to a discovered one
     * @param NaptrResolver|null $naptrResolver defaults to PHP's own DNS resolver
     */
    public function __construct(
        ?ClientInterface $http = null,
        ?Environment $environment = null,
        ?RequestFactoryInterface $requestFactory = null,
        ?NaptrResolver $naptrResolver = null
    ) {
        $this->http = $http ?? new Psr18Client();
        $this->environment = $environment ?? Environment::production();
        $this->requestFactory = $requestFactory ?? $this->defaultRequestFactory();
        $this->naptrResolver = $naptrResolver ?? new NativeNaptrResolver();
        $this->sleep = static function (int $microseconds): void {
            usleep($microseconds);
        };
    }

    /**
     * Searches the Directory and verifies every match on the first page (at most 20) with its SMP.
     *
     * @return array<int, MatchType>|MatchType[]
     * @throws Throwable when the Directory cannot be searched
     */
    public function search(string $query): array
    {
        $encodedQuery = rawurlencode($query);

        return $this->searchDirectory("q={$encodedQuery}")->matches;
    }

    /**
     * Like search(), for any page of results. The Directory serves results up to index 1000 (SearchResult::MAX_RESULT_INDEX).
     *
     * @param string $query
     * @param int $pageIndex the page to fetch, starting at 0
     * @param int $pageSize the number of matches per page; each one costs a DNS lookup and an SMP request
     * @return SearchResult
     * @throws InvalidArgumentException when the page index or size is out of range
     * @throws Throwable when the Directory cannot be searched
     */
    public function searchPage(string $query, int $pageIndex = 0, int $pageSize = 20): SearchResult
    {
        if ($pageIndex < 0) {
            throw new InvalidArgumentException("The page index must be 0 or more, {$pageIndex} given");
        }

        if ($pageSize < 1) {
            throw new InvalidArgumentException("The page size must be 1 or more, {$pageSize} given");
        }

        $encodedQuery = rawurlencode($query);

        return $this->searchDirectory("q={$encodedQuery}&rpi={$pageIndex}&rpc={$pageSize}");
    }

    /**
     * Looks the participant up through the SML and its SMP. It is reported as unregistered when it cannot be found,
     * and also when the SML or SMP cannot be reached. Use verify() to tell those apart.
     *
     * @param IdType $participantId
     * @return MatchType
     */
    public function get(IdType $participantId): MatchType
    {
        $smpInformation = $this->getSmpInformationForParticipantId($participantId);

        if ($smpInformation === null) {
            return MatchType::unregistered($participantId);
        }

        return $this->registeredMatch($participantId, $smpInformation);
    }

    /**
     * Like get(), but only reports the participant as unregistered when that is certain: the SML has no SMP record
     * for it, or its SMP answers 404 or 410. When the SML or SMP cannot be asked, it throws instead.
     *
     * @param IdType $participantId
     * @return MatchType
     * @throws ParticipantLookupFailed when the SML or the SMP could not be asked
     */
    public function verify(IdType $participantId): MatchType
    {
        $smpInformation = $this->lookUpSmpInformation($participantId);

        if ($smpInformation === null) {
            return MatchType::unregistered($participantId);
        }

        return $this->registeredMatch($participantId, $smpInformation);
    }

    /**
     * @param IdType $participantId
     * @return bool
     */
    public function isRegistered(IdType $participantId): bool
    {
        $smpInformation = $this->getSmpInformationForParticipantId($participantId);

        return $smpInformation !== null;
    }

    /**
     * @param string $queryString
     * @return SearchResult
     * @throws Throwable
     */
    private function searchDirectory(string $queryString): SearchResult
    {
        $searchResult = SearchResult::fromXml(
            Xml::fromResponse(
                $this->request(
                    "{$this->environment->peppolDirectoryUrl()}/search/1.0/xml?{$queryString}",
                    self::DIRECTORY_MAX_ATTEMPTS
                )
            )
        );

        $unreachableSmpUrls = [];

        return $searchResult->withMatches(
            array_map(
                function (MatchType $match) use (&$unreachableSmpUrls): MatchType {
                    return $this->verifyMatch($match, $unreachableSmpUrls);
                },
                $searchResult->matches
            )
        );
    }

    /**
     * Replaces the Directory's document types with the SMP's. A match that cannot be verified keeps its
     * Directory entities, but has no document types and no SMP URL.
     *
     * @param MatchType $match
     * @param array<int, string> $unreachableSmpUrls SMPs that failed with a network error earlier in this search
     * @return MatchType
     */
    private function verifyMatch(MatchType $match, array &$unreachableSmpUrls): MatchType
    {
        $smpInformation = $this->getSmpInformationDuringSearch($match->participantId, $unreachableSmpUrls);

        if ($smpInformation === null) {
            return new MatchType($match->participantId, [], $match->entity, false, null);
        }

        return $match
            ->withDocTypeId($this->getSupportedDocTypeIds($smpInformation))
            ->withSmpUrl($smpInformation->smpUrl);
    }

    /**
     * @param IdType $participantId
     * @param SmpInformation $smpInformation
     * @return MatchType
     */
    private function registeredMatch(IdType $participantId, SmpInformation $smpInformation): MatchType
    {
        return new MatchType(
            $participantId,
            $this->getSupportedDocTypeIds($smpInformation),
            [],
            true,
            $smpInformation->smpUrl,
        );
    }

    /**
     * @return RequestFactoryInterface
     */
    private function defaultRequestFactory(): RequestFactoryInterface
    {
        if ($this->http instanceof RequestFactoryInterface) {
            return $this->http;
        }

        return Psr17FactoryDiscovery::findRequestFactory();
    }

    /**
     * Any failure on the way to the SMP means the participant cannot be reached, so it is reported as null.
     *
     * @param IdType $participantId
     * @return SmpInformation|null
     */
    private function getSmpInformationForParticipantId(IdType $participantId): ?SmpInformation
    {
        try {
            return $this->lookUpSmpInformation($participantId);
        } catch (Throwable $exception) {
            return null;
        }
    }

    /**
     * A search asks one SMP per match, so a network error (usually a timeout, which already took long) is not
     * retried, and an SMP that failed that way is not asked again for the other matches of the same search.
     *
     * @param IdType $participantId
     * @param array<int, string> $unreachableSmpUrls
     * @return SmpInformation|null
     */
    private function getSmpInformationDuringSearch(IdType $participantId, array &$unreachableSmpUrls): ?SmpInformation
    {
        try {
            $smpUrl = $this->smpUrlForParticipantId($participantId);
        } catch (ParticipantLookupFailed $exception) {
            return null;
        }

        if ($smpUrl === null) {
            return null;
        }

        if (in_array($smpUrl, $unreachableSmpUrls, true)) {
            return null;
        }

        try {
            return $this->fetchSmpInformation($participantId, $smpUrl, false);
        } catch (ParticipantLookupFailed $exception) {
            if ($exception->getPrevious() instanceof NetworkExceptionInterface) {
                $unreachableSmpUrls[] = $smpUrl;
            }

            return null;
        }
    }

    /**
     * @param IdType $participantId
     * @return SmpInformation|null null when the participant is certainly not registered
     * @throws ParticipantLookupFailed when the SML or the SMP could not be asked
     */
    private function lookUpSmpInformation(IdType $participantId): ?SmpInformation
    {
        $smpUrl = $this->smpUrlForParticipantId($participantId);

        if ($smpUrl === null) {
            return null;
        }

        return $this->fetchSmpInformation($participantId, $smpUrl, true);
    }

    /**
     * @param IdType $participantId
     * @return string|null null when the SML has no SMP for the participant
     * @throws ParticipantLookupFailed when the SML could not be queried or its record cannot be used
     */
    private function smpUrlForParticipantId(IdType $participantId): ?string
    {
        $hostname = $this->smlHostname($participantId);

        try {
            $records = $this->naptrResolver->resolve($hostname);
        } catch (Throwable $exception) {
            throw ParticipantLookupFailed::because($participantId, 'the SML could not be queried', $exception);
        }

        $smpRecords = $this->smpNaptrRecords($records);

        if ($smpRecords === []) {
            return null;
        }

        $smpUrl = $this->firstUsableSmpUrl($smpRecords, $hostname);

        if ($smpUrl === null) {
            throw ParticipantLookupFailed::because($participantId, 'the SML record has no usable SMP URL');
        }

        return $smpUrl;
    }

    /**
     * @param IdType $participantId
     * @param string $smpUrl
     * @param bool $retryNetworkErrors
     * @return SmpInformation|null null when the SMP answers that it does not know the participant
     * @throws ParticipantLookupFailed when the SMP could not be asked
     */
    private function fetchSmpInformation(IdType $participantId, string $smpUrl, bool $retryNetworkErrors): ?SmpInformation
    {
        try {
            $response = $this->request(
                "{$smpUrl}/{$this->smpParticipantPath($participantId)}",
                self::SMP_MAX_ATTEMPTS,
                $retryNetworkErrors,
            );
        } catch (HttpRequestFailed $exception) {
            if (in_array($exception->getStatusCode(), [404, 410], true)) {
                return null;
            }

            throw ParticipantLookupFailed::because($participantId, "the SMP answered with status {$exception->getStatusCode()}", $exception);
        } catch (Throwable $exception) {
            throw ParticipantLookupFailed::because($participantId, 'the SMP could not be reached', $exception);
        }

        try {
            $serviceGroup = Xml::fromResponse($response);
        } catch (Throwable $exception) {
            throw ParticipantLookupFailed::because($participantId, 'the SMP did not answer with XML', $exception);
        }

        if ($serviceGroup->getName() !== 'ServiceGroup') {
            throw ParticipantLookupFailed::because($participantId, 'the SMP did not answer with a service group');
        }

        return new SmpInformation($smpUrl, $serviceGroup);
    }

    /**
     * Percent encodes the participant id as the SMP specification asks, but keeps the colons, so the URL of a
     * normal participant id ("iso6523-actorid-upis::0208:0123456789") is exactly what it always was.
     *
     * @param IdType $participantId
     * @return string
     */
    private function smpParticipantPath(IdType $participantId): string
    {
        return str_replace('%3A', ':', rawurlencode("{$participantId->scheme}::{$participantId->value}"));
    }

    /**
     * @param array<int, array<string, mixed>> $smpRecords
     * @param string $hostname
     * @return string|null
     */
    private function firstUsableSmpUrl(array $smpRecords, string $hostname): ?string
    {
        foreach ($smpRecords as $record) {
            $smpUrl = $this->applyNaptrRegex($record['regex'] ?? '', $hostname);

            if ($smpUrl !== null) {
                return $smpUrl;
            }
        }

        return null;
    }

    /**
     * @param IdType $participantId
     * @return string
     */
    private function smlHostname(IdType $participantId): string
    {
        return sprintf(
            '%s.%s.%s',
            rtrim(
                Encoding::base32Encode(
                    hash(
                        'sha256',
                        mb_strtolower(
                            $participantId->value
                        ),
                        true,
                    )
                ),
                '=',
            ),
            $participantId->scheme,
            $this->environment->peppolSmlDnsZoneName(),
        );
    }

    /**
     * Returns the records that point to an SMP, in the order a client must try them: by order, then preference
     * (RFC 3403). Records that tie keep their DNS order, which a plain sort does not guarantee on PHP 7.
     *
     * @param array<int, array<string, mixed>> $records
     * @return array<int, array<string, mixed>>
     */
    private function smpNaptrRecords(array $records): array
    {
        $records = array_filter(
            $records,
            static function (array $record): bool {
                return strtoupper($record['flags'] ?? '') === 'U'
                    && strtolower($record['services'] ?? '') === 'meta:smp';
            }
        );

        $sortKeys = [];

        foreach ($records as $index => $record) {
            $sortKeys[$index] = [$record['order'] ?? 0, $record['pref'] ?? 0, $index];
        }

        asort($sortKeys);

        return array_map(
            static fn(int $index): array => $records[$index],
            array_keys($sortKeys)
        );
    }

    /**
     * Applies a NAPTR substitution expression such as "!^.*$!https://smp.example.com!" to the hostname (RFC 3402).
     * The result replaces the whole hostname, so text outside the match is not kept.
     *
     * @param string $regex
     * @param string $hostname
     * @return string|null the SMP base URL without a trailing slash, or null when the expression is unusable
     */
    private function applyNaptrRegex(string $regex, string $hostname): ?string
    {
        if ($regex === '') {
            return null;
        }

        $delimiter = $regex[0];
        $unescapedDelimiter = '/(?<!\\\\)' . preg_quote($delimiter, '/') . '/';
        $parts = preg_split($unescapedDelimiter, substr($regex, 1)) ?: [];

        if (count($parts) !== 3) {
            return null;
        }

        [$pattern, $replacement, $flags] = str_replace("\\{$delimiter}", $delimiter, $parts);

        if (! in_array($flags, ['', 'i'], true)) {
            return null;
        }

        $pcrePattern = '~' . str_replace('~', '\~', $pattern) . "~{$flags}";

        if (@preg_match($pcrePattern, $hostname, $matches) !== 1) {
            return null;
        }

        $backReferences = [];

        for ($group = 1; $group <= 9; $group++) {
            $backReferences["\\{$group}"] = $matches[$group] ?? '';
        }

        $smpUrl = strtr($replacement, $backReferences);

        $scheme = parse_url($smpUrl, PHP_URL_SCHEME);
        $host = parse_url($smpUrl, PHP_URL_HOST);

        if (! in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        if (! is_string($host) || $host === '') {
            return null;
        }

        return rtrim($smpUrl, '/');
    }

    /**
     * @param SmpInformation $smpInformation
     * @return array<int, IdType>
     */
    private function getSupportedDocTypeIds(SmpInformation $smpInformation): array
    {
        $serviceMetadataReferences = $smpInformation->configuration->xpath('//ServiceMetadataReference') ?: [];

        $docTypeIds = [];

        foreach ($serviceMetadataReferences as $serviceMetadataReference) {
            $href = (string)($serviceMetadataReference->attributes()['href'] ?? '');

            $docTypeId = $this->docTypeIdFromServiceMetadataReference($href);

            if ($docTypeId !== null) {
                $docTypeIds[] = $docTypeId;
            }
        }

        return $docTypeIds;
    }

    /**
     * The href ends in "/services/{scheme}::{value}", normally percent encoded. Taking the text after "/services/"
     * before decoding keeps encoded slashes inside the document type id, and also works when the SMP did not encode it.
     *
     * @param string $href
     * @return IdType|null
     */
    private function docTypeIdFromServiceMetadataReference(string $href): ?IdType
    {
        $docTypeIdParts = explode('::', rawurldecode($this->encodedDocTypeId($href)), 2);

        if (count($docTypeIdParts) !== 2) {
            return null;
        }

        [$scheme, $value] = $docTypeIdParts;

        if ($scheme === '' || $value === '') {
            return null;
        }

        return new IdType($scheme, $value);
    }

    /**
     * @param string $href
     * @return string
     */
    private function encodedDocTypeId(string $href): string
    {
        $servicesPosition = strrpos($href, '/services/');

        if ($servicesPosition !== false) {
            return substr($href, $servicesPosition + strlen('/services/'));
        }

        $lastSlashPosition = strrpos($href, '/');

        if ($lastSlashPosition === false) {
            return $href;
        }

        return substr($href, $lastSlashPosition + 1);
    }

    /**
     * Retries network errors, 429 and 5xx responses. Other failures are final, so a 404 fails at once.
     * All pauses of one request together last at most MAX_PAUSE_SECONDS; a retry that would wait longer is not made.
     *
     * @param string $url
     * @param int $maxAttempts
     * @param bool $retryNetworkErrors
     * @return ResponseInterface
     * @throws ClientExceptionInterface
     * @throws HttpRequestFailed
     */
    private function request(string $url, int $maxAttempts, bool $retryNetworkErrors = true): ResponseInterface
    {
        $pauses = [];

        for ($attempt = 1; ; $attempt++) {
            $isLastAttempt = $attempt >= $maxAttempts;

            try {
                $response = $this->http->sendRequest(
                    $this->requestFactory->createRequest('GET', $url)
                );
            } catch (NetworkExceptionInterface $exception) {
                if ($isLastAttempt || ! $retryNetworkErrors) {
                    throw $exception;
                }

                if (! $this->fitsInPauseBudget($pauses, self::BACK_OFF_MICROSECONDS)) {
                    throw $exception;
                }

                ($this->sleep)(self::BACK_OFF_MICROSECONDS);
                $pauses[] = self::BACK_OFF_MICROSECONDS;

                continue;
            }

            $statusCode = $response->getStatusCode();

            if ($statusCode === 200) {
                return $response;
            }

            $isRetryable = $statusCode === 429 || ($statusCode >= 500 && $statusCode <= 599);

            if ($isLastAttempt || ! $isRetryable) {
                throw new HttpRequestFailed($url, $statusCode);
            }

            $retryDelay = $this->retryDelayInMicroseconds($response);

            if ($retryDelay === null) {
                throw new HttpRequestFailed($url, $statusCode);
            }

            if (! $this->fitsInPauseBudget($pauses, $retryDelay)) {
                throw new HttpRequestFailed($url, $statusCode);
            }

            ($this->sleep)($retryDelay);
            $pauses[] = $retryDelay;
        }
    }

    /**
     * @param array<int, int> $pauses the pauses of this request so far, in microseconds
     * @param int $pause the next pause, in microseconds
     * @return bool
     */
    private function fitsInPauseBudget(array $pauses, int $pause): bool
    {
        return array_sum($pauses) + $pause <= self::MAX_PAUSE_SECONDS * self::MICROSECONDS_PER_SECOND;
    }

    /**
     * Honours a Retry-After header in seconds or as an HTTP date. A wait longer than all pauses of a request
     * may last together gives null, so the request fails at once instead.
     *
     * @param ResponseInterface $response
     * @return int|null
     */
    private function retryDelayInMicroseconds(ResponseInterface $response): ?int
    {
        $seconds = $this->retryAfterSeconds($response->getHeaderLine('Retry-After'));

        if ($seconds === null) {
            return self::BACK_OFF_MICROSECONDS;
        }

        if ($seconds > self::MAX_PAUSE_SECONDS) {
            return null;
        }

        return $seconds * self::MICROSECONDS_PER_SECOND;
    }

    /**
     * @param string $retryAfter a number of seconds or an HTTP date
     * @return int|null null when the value cannot be read
     */
    private function retryAfterSeconds(string $retryAfter): ?int
    {
        if (preg_match('/^\d+$/', $retryAfter) === 1) {
            return (int)$retryAfter;
        }

        return $this->secondsUntilHttpDate($retryAfter);
    }

    /**
     * @param string $httpDate for example "Wed, 21 Oct 2015 07:28:00 GMT"
     * @return int|null
     */
    private function secondsUntilHttpDate(string $httpDate): ?int
    {
        $date = DateTimeImmutable::createFromFormat('D, d M Y H:i:s \G\M\T', $httpDate, new DateTimeZone('UTC'));

        if ($date === false) {
            return null;
        }

        return max(0, $date->getTimestamp() - time());
    }
}
