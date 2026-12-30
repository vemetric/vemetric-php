<?php

declare(strict_types=1);

namespace Vemetric\Tests;

use Composer\InstalledVersions;
use PHPUnit\Framework\TestCase;
use Vemetric\Http\HttpClientInterface;
use Vemetric\Http\HttpResponse;
use Vemetric\Vemetric;

final class VemetricTest extends TestCase
{
    private RecordingHttpClient $httpClient;
    private Vemetric $vemetric;

    protected function setUp(): void
    {
        parent::setUp();

        $this->httpClient = new RecordingHttpClient();
        $this->vemetric = new Vemetric([
            'token' => 'test-token',
            'host' => 'https://test.vemetric.com',
        ], $this->httpClient);
    }

    public function testConstructorThrowsExceptionWhenTokenIsMissing(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Vemetric: "token" is required.');

        new Vemetric([]);
    }

    /**
     * @dataProvider invalidTimeoutProvider
     */
    public function testConstructorThrowsExceptionWhenTimeoutIsInvalid(mixed $timeout): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Vemetric: "timeout" must be a positive number.');

        new Vemetric([
            'token' => 'test-token',
            'timeout' => $timeout,
        ], $this->httpClient);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public function invalidTimeoutProvider(): array
    {
        return [
            'zero int' => [0],
            'zero float' => [0.0],
            'negative' => [-1.5],
            'non-numeric string' => ['fast'],
            'infinity' => [INF],
            'nan' => [NAN],
        ];
    }

    public function testTrackEventThrowsExceptionWhenEventNameIsMissing(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Vemetric: trackEvent(): "eventName" is required.');

        $this->vemetric->trackEvent('', ['userIdentifier' => 'test-user']);
    }

    public function testTrackEventThrowsExceptionWhenUserIdentifierIsMissing(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Vemetric: trackEvent(): "userIdentifier" is required.');

        $this->vemetric->trackEvent('test-event', []);
    }

    public function testTrackEventSendsCorrectUrlHeadersPayloadAndDefaultTimeout(): void
    {
        $eventName = 'test-event';
        $userIdentifier = 'test-user';
        $userDisplayName = 'John Doe';
        $eventData = ['key' => 'value'];
        $userData = ['name' => 'Test User'];

        $this->vemetric->trackEvent($eventName, [
            'userIdentifier' => $userIdentifier,
            'userDisplayName' => $userDisplayName,
            'eventData' => $eventData,
            'userData' => $userData,
        ]);

        $this->assertCount(1, $this->httpClient->requests);
        $request = $this->httpClient->requests[0];

        $this->assertSame('https://test.vemetric.com/e', $request['url']);
        $this->assertSame(2.0, $request['timeout']);
        $this->assertSame([
            'Content-Type' => 'application/json',
            'Token' => 'test-token',
            'V-SDK' => 'php',
            'V-SDK-Version' => InstalledVersions::getPrettyVersion('vemetric/vemetric-php'),
        ], $request['headers']);
        $this->assertSame([
            'name' => $eventName,
            'userIdentifier' => $userIdentifier,
            'customData' => $eventData,
            'displayName' => $userDisplayName,
            'userData' => $userData,
        ], json_decode($request['body'], true, 512, JSON_THROW_ON_ERROR));
    }

    public function testDefaultHostTrailingSlashNormalizationAndFractionalTimeout(): void
    {
        $defaultClient = new RecordingHttpClient();
        $defaultVemetric = new Vemetric(['token' => 'tok-1'], $defaultClient);
        $defaultVemetric->trackEvent('Signup', ['userIdentifier' => 'u-1']);

        $this->assertSame('https://hub.vemetric.com/e', $defaultClient->requests[0]['url']);
        $this->assertSame(2.0, $defaultClient->requests[0]['timeout']);

        $customClient = new RecordingHttpClient();
        $customVemetric = new Vemetric([
            'token' => 'tok-2',
            'host' => 'https://proxy.example.com/analytics///',
            'timeout' => 0.75,
        ], $customClient);
        $customVemetric->trackEvent('Signup', ['userIdentifier' => 'u-2']);

        $this->assertSame('https://proxy.example.com/analytics/e', $customClient->requests[0]['url']);
        $this->assertSame(0.75, $customClient->requests[0]['timeout']);
    }

    public function testUpdateUserThrowsExceptionWhenUserIdentifierIsMissing(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Vemetric: updateUser(): "userIdentifier" is required.');

        $this->vemetric->updateUser([]);
    }

    public function testUpdateUserSendsCorrectPayload(): void
    {
        $userIdentifier = 'test-user';
        $userDisplayName = 'Jane Doe';
        $userAvatarUrl = 'https://example.com/avatar.png';
        $userData = ['set' => ['plan' => 'Pro']];

        $this->vemetric->updateUser([
            'userIdentifier' => $userIdentifier,
            'userDisplayName' => $userDisplayName,
            'userAvatarUrl' => $userAvatarUrl,
            'userData' => $userData,
        ]);

        $this->assertCount(1, $this->httpClient->requests);
        $request = $this->httpClient->requests[0];

        $this->assertSame('https://test.vemetric.com/u', $request['url']);
        $this->assertSame([
            'userIdentifier' => $userIdentifier,
            'displayName' => $userDisplayName,
            'avatarUrl' => $userAvatarUrl,
            'data' => $userData,
        ], json_decode($request['body'], true, 512, JSON_THROW_ON_ERROR));
    }

    public function testTrackEventOutputsErrorOnNon2xxResponse(): void
    {
        $this->httpClient->nextResponse = new HttpResponse(400, 'Invalid token');

        $this->expectOutputString("Vemetric: Error tracking event: Vemetric API error 400: Invalid token \n");

        $this->vemetric->trackEvent('Signup', ['userIdentifier' => 'u-1']);
    }

    public function testUpdateUserOutputsErrorOnNon2xxResponse(): void
    {
        $this->httpClient->nextResponse = new HttpResponse(503, 'Service unavailable');

        $this->expectOutputString("Vemetric: Error updating user: Vemetric API error 503: Service unavailable \n");

        $this->vemetric->updateUser(['userIdentifier' => 'u-1']);
    }

    public function testTrackEventOutputsErrorOnTransportFailure(): void
    {
        $this->httpClient->nextException = new \RuntimeException('Vemetric HTTP request failed (cURL error 28): Operation timed out');

        $this->expectOutputString("Vemetric: Error tracking event: Vemetric HTTP request failed (cURL error 28): Operation timed out \n");

        $this->vemetric->trackEvent('Signup', ['userIdentifier' => 'u-1']);
    }

    public function testUpdateUserOutputsErrorOnTransportFailure(): void
    {
        $this->httpClient->nextException = new \RuntimeException('Vemetric HTTP request failed (cURL error 7): Failed to connect');

        $this->expectOutputString("Vemetric: Error updating user: Vemetric HTTP request failed (cURL error 7): Failed to connect \n");

        $this->vemetric->updateUser(['userIdentifier' => 'u-1']);
    }

    public function testTrackEventOutputsErrorOnJsonEncodingFailure(): void
    {
        $this->expectOutputRegex('/^Vemetric: Error tracking event: Malformed UTF-8/');

        $this->vemetric->trackEvent('Signup', [
            'userIdentifier' => 'u-1',
            'eventData' => ['bad' => "\xB1\x31"],
        ]);

        $this->assertCount(0, $this->httpClient->requests);
    }
}

final class RecordingHttpClient implements HttpClientInterface
{
    /** @var list<array{url: string, headers: array<string, string>, body: string, timeout: float}> */
    public array $requests = [];
    public HttpResponse $nextResponse;
    public ?\Throwable $nextException = null;

    public function __construct()
    {
        $this->nextResponse = new HttpResponse(200, '{"ok":true}');
    }

    public function post(string $url, array $headers, string $body, float $timeout): HttpResponse
    {
        $this->requests[] = [
            'url' => $url,
            'headers' => $headers,
            'body' => $body,
            'timeout' => $timeout,
        ];

        if ($this->nextException !== null) {
            throw $this->nextException;
        }

        return $this->nextResponse;
    }
}
