<?php

declare(strict_types=1);

namespace Vemetric;

use Composer\InstalledVersions;
use Vemetric\Http\CurlHttpClient;
use Vemetric\Http\HttpClientInterface;

final class Vemetric
{
    private string $token;
    private string $host;
    private float $timeout;
    /** @var array<string, string> */
    private array $headers;
    private HttpClientInterface $http;

    public function __construct(array $options, ?HttpClientInterface $httpClient = null)
    {
        if (empty($options['token'])) {
            throw new \InvalidArgumentException('Vemetric: "token" is required.');
        }

        $timeout = $options['timeout'] ?? 2.0;
        if (!is_numeric($timeout) || !is_finite((float) $timeout) || (float) $timeout <= 0.0) {
            throw new \InvalidArgumentException('Vemetric: "timeout" must be a positive number.');
        }

        $this->token = (string) $options['token'];
        $this->host = rtrim((string) ($options['host'] ?? 'https://hub.vemetric.com'), '/');
        $this->timeout = (float) $timeout;
        $this->headers = [
            'Content-Type' => 'application/json',
            'Token' => $this->token,
            'V-SDK' => 'php',
            'V-SDK-Version' => self::resolveSdkVersion(),
        ];
        $this->http = $httpClient ?? new CurlHttpClient();
    }

    public function trackEvent(
        string $eventName,
        array  $args
    ): void {
        if (empty($eventName)) {
            throw new \InvalidArgumentException('Vemetric: trackEvent(): "eventName" is required.');
        }
        if (empty($args['userIdentifier'])) {
            throw new \InvalidArgumentException('Vemetric: trackEvent(): "userIdentifier" is required.');
        }

        $payload = [
            'name' => $eventName,
            'userIdentifier' => $args['userIdentifier'],
        ];
        if (!empty($args['eventData'])) {
            $payload['customData'] = $args['eventData'];
        }
        if (!empty($args['userDisplayName'])) {
            $payload['displayName'] = $args['userDisplayName'];
        }
        if (!empty($args['userData'])) {
            $payload['userData'] = $args['userData'];
        }

        try {
            $this->post('/e', $payload);
        } catch (\Throwable $e) {
            echo "Vemetric: Error tracking event: " . $e->getMessage() . " \n";
        }
    }

    /**
     * Update fields on an existing user profile.
     */
    public function updateUser(array $args): void
    {
        if (empty($args['userIdentifier'])) {
            throw new \InvalidArgumentException('Vemetric: updateUser(): "userIdentifier" is required.');
        }

        $payload = [
            'userIdentifier' => $args['userIdentifier'],
        ];
        if (!empty($args['userDisplayName'])) {
            $payload['displayName'] = $args['userDisplayName'];
        }
        if (!empty($args['userAvatarUrl'])) {
            $payload['avatarUrl'] = $args['userAvatarUrl'];
        }
        if (!empty($args['userData'])) {
            $payload['data'] = $args['userData'];
        }

        try {
            $this->post('/u', $payload);
        } catch (\Throwable $e) {
            echo "Vemetric: Error updating user: " . $e->getMessage() . " \n";
        }
    }

    private function post(string $path, array $payload): void
    {
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $res = $this->http->post($this->host . $path, $this->headers, $body, $this->timeout);

        if ($res->statusCode < 200 || $res->statusCode >= 300) {
            throw new \RuntimeException(
                "Vemetric API error {$res->statusCode}: {$res->body}"
            );
        }
    }

    private static function resolveSdkVersion(): string
    {
        if (class_exists(InstalledVersions::class) && InstalledVersions::isInstalled('vemetric/vemetric-php')) {
            $version = InstalledVersions::getPrettyVersion('vemetric/vemetric-php');
            if ($version !== null && $version !== '') {
                return $version;
            }
        }

        return 'unknown';
    }
}
