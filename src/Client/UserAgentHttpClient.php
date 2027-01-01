<?php

declare(strict_types=1);

namespace Batteryincluded\BatteryincludedBundle\Client;

use BatteryIncludedSdk\Client\ApiClient;
use BatteryIncludedSdk\Client\HttpClientInterface;
use BatteryIncludedSdk\Service\Response;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Sets the `User-Agent` of the api calls: the one of the visitor of the main request, BatteryIncluded evaluates it in
 * its analytics, otherwise the SDK and PHP version (commands, workers, `batteryincluded.forward_user_agent: false`).
 *
 * The SDK reads `$_SERVER['HTTP_USER_AGENT']`, which is missing or stale in long running processes (Swoole,
 * RoadRunner), the request stack is always the current request.
 */
class UserAgentHttpClient implements HttpClientInterface
{
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly ?RequestStack $requestStack = null,
        private readonly bool $forward = true,
    ) {
    }

    public function send(string $url, string $method, array $header, string $data): Response
    {
        $header = array_values(array_filter($header, static fn (string $line) => mb_stripos($line, 'user-agent:') !== 0));
        $header[] = 'User-Agent: ' . $this->userAgent();

        return $this->httpClient->send($url, $method, $header, $data);
    }

    private function userAgent(): string
    {
        $userAgent = $this->forward ? $this->requestStack?->getMainRequest()?->headers->get('User-Agent') : null;
        // the value comes from the visitor: control characters would break out of the header line
        $userAgent = (string) preg_replace('/[\x00-\x1F\x7F]+/', '', (string) $userAgent);

        return mb_trim($userAgent) !== '' ? $userAgent : ApiClient::getSdkIdentifier();
    }
}
