<?php

declare(strict_types=1);

namespace Batteryincluded\BatteryincludedBundle\Client;

use Batteryincluded\BatteryincludedBundle\Exception\ApiException;
use BatteryIncludedSdk\Client\HttpClientInterface;
use BatteryIncludedSdk\Portal\PortalClient;
use BatteryIncludedSdk\Service\Response;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Authenticates the calls of the portal api with the configured portal user (`batteryincluded.portal`): logs in
 * before the first call, keeps the token in the cache pool and logs in again once the api answers with status 401.
 * The token is valid for 8 hours and cannot be refreshed.
 *
 * Calls which already carry an `Authorization` header (PortalClient::login() or setToken() of the application) are
 * sent unchanged.
 */
class PortalAuthHttpClient implements HttpClientInterface, ResetInterface
{
    /**
     * Shorter than the 8 hours of the token, so a cached token is not used shortly before it expires.
     */
    public const TOKEN_TTL = 7 * 3600;

    private ?string $token = null;

    /**
     * @param CacheItemPoolInterface|null $cache null keeps the token for the lifetime of the process only
     */
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly string $baseUrl,
        #[\SensitiveParameter] private readonly string $email,
        #[\SensitiveParameter] private readonly string $password,
        private readonly ?CacheItemPoolInterface $cache = null,
    ) {
    }

    public function send(string $url, string $method, array $header, string $data): Response
    {
        if ($this->isLogin($url) || $this->hasAuthorization($header)) {
            return $this->httpClient->send($url, $method, $header, $data);
        }

        $response = $this->httpClient->send($url, $method, $this->authorize($header, $this->token()), $data);
        if ($response->getStatusCode() !== 401) {
            return $response;
        }

        // the token expired or was revoked, the call was not executed
        $this->forget();

        return $this->httpClient->send($url, $method, $this->authorize($header, $this->token()), $data);
    }

    /**
     * Forgets the token of the process, the next call reads it from the cache pool again.
     */
    public function reset(): void
    {
        $this->token = null;
    }

    private function token(): string
    {
        if ($this->token !== null) {
            return $this->token;
        }

        $item = $this->cache?->getItem($this->cacheKey());
        $cached = $item?->isHit() ? $item->get() : null;
        if (is_string($cached) && $cached !== '') {
            return $this->token = $cached;
        }

        // the client of the sdk masks the password in the error message of a rejected login
        $client = new PortalClient($this->httpClient, '', $this->baseUrl);
        $response = $client->login($this->email, $this->password);
        $token = $client->getToken();
        if ($token === null) {
            throw new ApiException(sprintf('Login to the portal api failed with status %d: %s', $response->getStatusCode(), mb_substr((string) $response->getErrorMessage(), 0, 1000)), $response);
        }

        if ($item !== null) {
            $this->cache->save($item->set($token)->expiresAfter(self::TOKEN_TTL));
        }

        return $this->token = $token;
    }

    private function forget(): void
    {
        $this->token = null;
        $this->cache?->deleteItem($this->cacheKey());
    }

    private function cacheKey(): string
    {
        return 'batteryincluded.portal_token.' . hash('xxh128', $this->baseUrl . "\n" . $this->email);
    }

    private function isLogin(string $url): bool
    {
        return str_ends_with((string) parse_url($url, PHP_URL_PATH), '/auth/login');
    }

    /**
     * @param array<string> $header
     */
    private function hasAuthorization(array $header): bool
    {
        foreach ($header as $line) {
            if (mb_stripos($line, 'authorization:') === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string> $header
     *
     * @return list<string>
     */
    private function authorize(array $header, string $token): array
    {
        return [...array_values($header), 'Authorization: Bearer ' . preg_replace('/[\x00-\x20\x7F]+/', '', $token)];
    }
}
