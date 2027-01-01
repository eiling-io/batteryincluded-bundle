<?php

declare(strict_types=1);

namespace Batteryincluded\BatteryincludedBundleTests\Unit\Client;

use Batteryincluded\BatteryincludedBundle\Client\UserAgentHttpClient;
use Batteryincluded\BatteryincludedBundleTests\Fixtures\FakeHttpClient;
use BatteryIncludedSdk\Client\ApiClient;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

class UserAgentHttpClientTest extends TestCase
{
    private const HEADERS = ['X-BI-API-KEY: a', 'User-Agent: stale', 'X-BI-SDK: sdk'];

    private FakeHttpClient $inner;

    protected function setUp(): void
    {
        $this->inner = new FakeHttpClient();
    }

    public function testSendsTheUserAgentOfTheMainRequest(): void
    {
        $stack = $this->stack("Mozilla/5.0\r\nX-Injected: 1");
        $stack->push(Request::create('/fragment', server: ['HTTP_USER_AGENT' => 'sub request']));

        (new UserAgentHttpClient($this->inner, $stack))->send('https://api.test/', 'GET', self::HEADERS, '');

        self::assertSame(['X-BI-API-KEY: a', 'X-BI-SDK: sdk', 'User-Agent: Mozilla/5.0X-Injected: 1'], $this->inner->requests[0]['headers']);
    }

    public function testSendsTheSdkVersionWithoutARequest(): void
    {
        (new UserAgentHttpClient($this->inner, new RequestStack()))->send('https://api.test/', 'GET', self::HEADERS, '');
        (new UserAgentHttpClient($this->inner, $this->stack(' ')))->send('https://api.test/', 'GET', self::HEADERS, '');
        (new UserAgentHttpClient($this->inner))->send('https://api.test/', 'GET', [], '');

        foreach ($this->inner->requests as $request) {
            self::assertContains('User-Agent: ' . ApiClient::getSdkIdentifier(), $request['headers']);
            self::assertNotContains('User-Agent: stale', $request['headers']);
        }
    }

    public function testDoesNotForwardTheUserAgentIfDisabled(): void
    {
        (new UserAgentHttpClient($this->inner, $this->stack('Mozilla/5.0'), false))->send('https://api.test/', 'GET', self::HEADERS, '');

        self::assertSame(['X-BI-API-KEY: a', 'X-BI-SDK: sdk', 'User-Agent: ' . ApiClient::getSdkIdentifier()], $this->inner->requests[0]['headers']);
    }

    private function stack(string $userAgent): RequestStack
    {
        $stack = new RequestStack();
        $stack->push(Request::create('/', server: ['HTTP_USER_AGENT' => $userAgent]));

        return $stack;
    }
}
