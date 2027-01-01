<?php

declare(strict_types=1);

namespace Batteryincluded\BatteryincludedBundle\Client;

use BatteryIncludedSdk\Client\HttpClientInterface;
use BatteryIncludedSdk\Service\Response;
use Psr\Cache\CacheItemPoolInterface;

/**
 * Caches successful GET responses of the configured endpoints (`batteryincluded.cache`), e.g. presets and highlights.
 */
class CachingHttpClient implements HttpClientInterface
{
    private const CREDENTIAL_HEADERS = ['x-bi-api-key', 'authorization'];

    /**
     * @param list<string> $endpoints paths after the collection, e.g. `/documents/presets`
     */
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly CacheItemPoolInterface $cache,
        private readonly int $ttl,
        private readonly array $endpoints,
    ) {
    }

    public function send(string $url, string $method, array $header, string $data): Response
    {
        if ($method !== 'GET' || !$this->isCacheable($url)) {
            return $this->httpClient->send($url, $method, $header, $data);
        }

        $item = $this->cache->getItem('batteryincluded.' . hash('xxh128', $url . "\n" . implode("\n", $this->credentials($header))));
        if ($item->isHit()) {
            [$raw, $statusCode] = $item->get();

            return new CachedResponse($raw, $statusCode);
        }

        $response = $this->httpClient->send($url, $method, $header, $data);
        if ($response->getStatusCode() < 400) {
            $this->cache->save($item->set([$response->getRawResponse(), $response->getStatusCode()])->expiresAfter($this->ttl));
        }

        return $response;
    }

    /**
     * Collections with different api keys never share an entry. The other headers do not change the response, the
     * user agent of the visitor would create one entry per browser.
     *
     * @param array<string> $header
     *
     * @return list<string>
     */
    private function credentials(array $header): array
    {
        $credentials = array_filter($header, static fn (string $line) => in_array(mb_strtolower(mb_trim(explode(':', $line, 2)[0])), self::CREDENTIAL_HEADERS, true));
        sort($credentials);

        return $credentials;
    }

    private function isCacheable(string $url): bool
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        foreach ($this->endpoints as $endpoint) {
            if (str_ends_with($path, '/' . mb_ltrim($endpoint, '/'))) {
                return true;
            }
        }

        return false;
    }
}
