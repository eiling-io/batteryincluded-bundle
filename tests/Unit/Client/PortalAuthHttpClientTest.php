<?php

declare(strict_types=1);

namespace Batteryincluded\BatteryincludedBundleTests\Unit\Client;

use Batteryincluded\BatteryincludedBundle\Client\PortalAuthHttpClient;
use Batteryincluded\BatteryincludedBundle\Exception\ApiException;
use Batteryincluded\BatteryincludedBundleTests\Fixtures\FakeHttpClient;
use BatteryIncludedSdk\Portal\PortalClient;
use BatteryIncludedSdk\Portal\SynonymService;
use BatteryIncludedSdk\Service\Response;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

class PortalAuthHttpClientTest extends TestCase
{
    private const BASE_URL = 'https://portal.test/v1/';

    private FakeHttpClient $inner;

    private ArrayAdapter $cache;

    protected function setUp(): void
    {
        $this->inner = new FakeHttpClient();
        $this->cache = new ArrayAdapter();
    }

    public function testLogsInOnceAndKeepsTheTokenInTheCache(): void
    {
        $this->inner->queue(new Response('{"token":"token-1"}', 200), new Response('[]', 200), new Response('[]', 200), new Response('[]', 200));

        $service = new SynonymService($this->portalClient());
        $service->getSynonyms();
        $service->getSynonyms();
        // another process reads the token from the cache
        (new SynonymService($this->portalClient()))->getSynonyms();

        self::assertCount(4, $this->inner->requests);
        self::assertSame('https://portal.test/v1/auth/login', $this->inner->requests[0]['url']);
        self::assertSame(['email' => 'bot@shop.test', 'password' => 'secret'], json_decode($this->inner->requests[0]['data'], true));
        self::assertNotContains('Authorization: Bearer token-1', $this->inner->requests[0]['headers']);
        foreach ([1, 2, 3] as $index) {
            self::assertStringStartsWith('https://portal.test/v1/collections/customer.test/synonyms', $this->inner->requests[$index]['url']);
            self::assertContains('Authorization: Bearer token-1', $this->inner->requests[$index]['headers']);
        }
    }

    public function testLogsInAgainOnceTheTokenExpired(): void
    {
        $this->inner->queue(
            new Response('{"token":"old"}', 200),
            new Response('[]', 200),
            new Response('{"message":"Unauthenticated"}', 401),
            new Response('{"token":"new"}', 200),
            new Response('[{"id":"tv"}]', 200),
        );
        $service = new SynonymService($this->portalClient());
        $service->getSynonyms();

        $response = $service->getSynonyms();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('https://portal.test/v1/auth/login', $this->inner->requests[3]['url']);
        self::assertContains('Authorization: Bearer new', $this->inner->requests[4]['headers']);
        self::assertNotContains('Authorization: Bearer old', $this->inner->requests[4]['headers']);
    }

    public function testARejectedLoginFailsWithoutThePassword(): void
    {
        $this->inner->queue(new Response('{"message":"Invalid credentials for secret"}', 401));

        try {
            (new SynonymService($this->portalClient()))->getSynonyms();
            self::fail('Expected an ApiException');
        } catch (ApiException $exception) {
            self::assertStringContainsString('Login to the portal api failed with status 401', $exception->getMessage());
            self::assertStringNotContainsString('secret', $exception->getMessage());
            self::assertCount(1, $this->inner->requests);
        }
    }

    public function testCallsWithATokenOfTheApplicationAreSentUnchanged(): void
    {
        $this->inner->queue(new Response('[]', 200));

        (new SynonymService($this->portalClient()->setToken('own')))->getSynonyms();

        self::assertCount(1, $this->inner->requests);
        self::assertContains('Authorization: Bearer own', $this->inner->requests[0]['headers']);
    }

    public function testWithoutACacheTheTokenIsKeptUntilTheReset(): void
    {
        $this->inner->queue(new Response('{"token":"a"}', 200), new Response('[]', 200), new Response('[]', 200), new Response('{"token":"b"}', 200), new Response('[]', 200));
        $auth = new PortalAuthHttpClient($this->inner, self::BASE_URL, 'bot@shop.test', 'secret');
        $service = new SynonymService(new PortalClient($auth, 'customer.test', self::BASE_URL));

        $service->getSynonyms();
        $service->getSynonyms();
        $auth->reset();
        $service->getSynonyms();

        self::assertSame(['auth/login', 'synonyms', 'synonyms', 'auth/login', 'synonyms'], array_map(static fn (array $request) => str_contains($request['url'], 'auth/login') ? 'auth/login' : 'synonyms', $this->inner->requests));
    }

    private function portalClient(): PortalClient
    {
        return new PortalClient(new PortalAuthHttpClient($this->inner, self::BASE_URL, 'bot@shop.test', 'secret', $this->cache), 'customer.test', self::BASE_URL);
    }
}
