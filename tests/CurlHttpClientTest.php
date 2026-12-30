<?php

declare(strict_types=1);

namespace Vemetric\Tests;

use Composer\InstalledVersions;
use PHPUnit\Framework\TestCase;
use Vemetric\Http\CurlHttpClient;
use Vemetric\Vemetric;

final class CurlHttpClientTest extends TestCase
{
    /** @var resource|null */
    private static $serverProcess = null;
    private static string $baseUrl = '';
    private static string $captureFile = '';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $port = self::findAvailablePort();
        self::$baseUrl = "http://127.0.0.1:{$port}";
        self::$captureFile = sys_get_temp_dir() . '/vemetric-curl-test-' . uniqid('', true) . '.json';

        $router = __DIR__ . '/Fixtures/loopback-server.php';
        $cmd = [PHP_BINARY, '-S', "127.0.0.1:{$port}", $router];
        $env = array_merge(getenv(), [
            'VEMETRIC_TEST_CAPTURE_FILE' => self::$captureFile,
        ]);

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open($cmd, $descriptors, $pipes, null, $env);
        if (!is_resource($process)) {
            self::fail('Failed to start local PHP test server.');
        }

        fclose($pipes[0]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::$serverProcess = $process;

        $deadline = microtime(true) + 3.0;
        while (microtime(true) < $deadline) {
            $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
            if ($socket !== false) {
                fclose($socket);
                return;
            }
            usleep(25_000);
        }

        self::stopServer();
        self::fail('Timed out waiting for local PHP test server to accept connections.');
    }

    public static function tearDownAfterClass(): void
    {
        self::stopServer();
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (is_file(self::$captureFile)) {
            unlink(self::$captureFile);
        }
    }

    public function testEndToEndTrackEventOverCurl(): void
    {
        $vemetric = new Vemetric([
            'token' => 'e2e-token',
            'host' => self::$baseUrl,
        ]);

        // Use >1KB payload to also verify Expect: 100-continue is suppressed.
        $largeValue = str_repeat('a', 1500);

        $this->expectOutputString('');

        $vemetric->trackEvent('SignupCompleted', [
            'userIdentifier' => 'user-123',
            'userDisplayName' => 'Ada Lovelace',
            'eventData' => ['blob' => $largeValue],
            'userData' => ['set' => ['plan' => 'Pro']],
        ]);

        $captured = $this->readCapturedRequest();
        $this->assertSame('POST', $captured['method']);
        $this->assertSame('/e', $captured['uri']);
        $this->assertSame('application/json', $captured['headers']['content-type'] ?? null);
        $this->assertSame('e2e-token', $captured['headers']['token'] ?? null);
        $this->assertSame('php', $captured['headers']['v-sdk'] ?? null);
        $this->assertSame(
            InstalledVersions::getPrettyVersion('vemetric/vemetric-php'),
            $captured['headers']['v-sdk-version'] ?? null
        );
        $this->assertArrayNotHasKey('expect', $captured['headers']);

        $decodedBody = json_decode($captured['body'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame([
            'name' => 'SignupCompleted',
            'userIdentifier' => 'user-123',
            'customData' => ['blob' => $largeValue],
            'displayName' => 'Ada Lovelace',
            'userData' => ['set' => ['plan' => 'Pro']],
        ], $decodedBody);
    }

    public function testEndToEndUpdateUserOverCurl(): void
    {
        $vemetric = new Vemetric([
            'token' => 'e2e-token',
            'host' => self::$baseUrl,
        ]);

        $this->expectOutputString('');

        $vemetric->updateUser([
            'userIdentifier' => 'user-123',
            'userDisplayName' => 'Ada Lovelace',
            'userAvatarUrl' => 'https://example.com/ada.png',
            'userData' => ['set' => ['role' => 'admin']],
        ]);

        $captured = $this->readCapturedRequest();
        $this->assertSame('POST', $captured['method']);
        $this->assertSame('/u', $captured['uri']);
        $this->assertSame('e2e-token', $captured['headers']['token'] ?? null);

        $decodedBody = json_decode($captured['body'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame([
            'userIdentifier' => 'user-123',
            'displayName' => 'Ada Lovelace',
            'avatarUrl' => 'https://example.com/ada.png',
            'data' => ['set' => ['role' => 'admin']],
        ], $decodedBody);
    }

    public function testEndToEndNon2xxResponseIncludesStatusAndBody(): void
    {
        $vemetric = new Vemetric([
            'token' => 'e2e-token',
            'host' => self::$baseUrl . '/error',
        ]);

        $this->expectOutputString(
            "Vemetric: Error tracking event: Vemetric API error 422: {\"error\":\"invalid payload\"} \n"
        );

        $vemetric->trackEvent('InvalidEvent', ['userIdentifier' => 'user-123']);
    }

    public function testEndToEndDoesNotFollowRedirects(): void
    {
        $client = new CurlHttpClient();
        $response = $client->post(
            self::$baseUrl . '/redirect/e',
            ['Content-Type' => 'application/json'],
            '{}',
            2.0
        );

        $this->assertSame(302, $response->statusCode);
        $this->assertSame('Redirecting', $response->body);
    }

    public function testEndToEndConnectionRefusedThrowsTransportError(): void
    {
        $unusedPort = self::findAvailablePort();
        $vemetric = new Vemetric([
            'token' => 'e2e-token',
            'host' => "http://127.0.0.1:{$unusedPort}",
            'timeout' => 1.0,
        ]);

        $this->expectOutputRegex('/^Vemetric: Error tracking event: Vemetric HTTP request failed \(cURL error \d+\): /');

        $vemetric->trackEvent('Signup', ['userIdentifier' => 'user-123']);
    }

    public function testCurlClientRejectsHeaderInjectionAndNonHttpProtocols(): void
    {
        $client = new CurlHttpClient();

        try {
            $client->post(self::$baseUrl . '/e', ['Token' => "good\r\nX-Injected: bad"], '{}', 1.0);
            $this->fail('Expected InvalidArgumentException for CRLF header value.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('invalid HTTP header', $e->getMessage());
        }

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('cURL error 1');
        $client->post('file:///etc/hosts', ['Content-Type' => 'application/json'], '{}', 1.0);
    }

    public function testEndToEndFractionalTimeoutTriggersCurlTimeoutError(): void
    {
        $vemetric = new Vemetric([
            'token' => 'e2e-token',
            'host' => self::$baseUrl . '/slow',
            'timeout' => 0.1,
        ]);

        $this->expectOutputRegex('/^Vemetric: Error tracking event: Vemetric HTTP request failed \(cURL error 28\): /');

        $vemetric->trackEvent('SlowEvent', ['userIdentifier' => 'user-123']);
    }

    /**
     * @return array{method: string, uri: string, headers: array<string, string>, body: string}
     */
    private function readCapturedRequest(): array
    {
        $this->assertFileExists(self::$captureFile, 'Expected loopback server to capture the HTTP request.');
        $contents = file_get_contents(self::$captureFile);
        $this->assertIsString($contents);

        /** @var array{method: string, uri: string, headers: array<string, string>, body: string} $decoded */
        $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    }

    private static function findAvailablePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($socket === false) {
            self::fail("Could not bind ephemeral port: {$errstr} ({$errno})");
        }

        $name = stream_socket_get_name($socket, false);
        fclose($socket);

        if ($name === false || !str_contains($name, ':')) {
            self::fail('Could not determine bound ephemeral port.');
        }

        return (int) substr($name, strrpos($name, ':') + 1);
    }

    private static function stopServer(): void
    {
        if (is_resource(self::$serverProcess)) {
            proc_terminate(self::$serverProcess);
            proc_close(self::$serverProcess);
            self::$serverProcess = null;
        }

        if (self::$captureFile !== '' && is_file(self::$captureFile)) {
            unlink(self::$captureFile);
        }
    }
}
