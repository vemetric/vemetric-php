<?php

declare(strict_types=1);

namespace Vemetric\Http;

final class CurlHttpClient implements HttpClientInterface
{
    /**
     * @param array<string, string> $headers
     */
    public function post(string $url, array $headers, string $body, float $timeout): HttpResponse
    {
        if (!is_finite($timeout) || $timeout <= 0.0) {
            throw new \InvalidArgumentException('Vemetric: "timeout" must be a positive number.');
        }

        $formattedHeaders = [];
        $hasExpectHeader = false;
        foreach ($headers as $name => $value) {
            if (str_contains($name, "\r") || str_contains($name, "\n") || str_contains($value, "\r") || str_contains($value, "\n")) {
                throw new \InvalidArgumentException("Vemetric: invalid HTTP header \"{$name}\".");
            }
            if (strtolower($name) === 'expect') {
                $hasExpectHeader = true;
            }
            $formattedHeaders[] = "{$name}: {$value}";
        }

        // Disable cURL's automatic "Expect: 100-continue" header for payloads > 1KB.
        if (!$hasExpectHeader) {
            $formattedHeaders[] = 'Expect:';
        }

        $timeoutMs = max(1, (int) round($timeout * 1000));

        $ch = curl_init();
        if ($ch === false) {
            throw new \RuntimeException('Vemetric HTTP request failed: unable to initialize cURL handle.');
        }

        try {
            $configured = curl_setopt_array($ch, [
                CURLOPT_URL => $url,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_HTTPHEADER => $formattedHeaders,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FAILONERROR => false,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_CONNECTTIMEOUT_MS => $timeoutMs,
                CURLOPT_TIMEOUT_MS => $timeoutMs,
                CURLOPT_NOSIGNAL => true,
            ]);

            if ($configured === false) {
                $errno = curl_errno($ch);
                $error = curl_error($ch);
                throw new \RuntimeException("Vemetric HTTP request failed: unable to configure cURL ({$errno}): {$error}", $errno);
            }

            $responseBody = curl_exec($ch);
            if ($responseBody === false) {
                $errno = curl_errno($ch);
                $error = curl_error($ch);
                throw new \RuntimeException("Vemetric HTTP request failed (cURL error {$errno}): {$error}", $errno);
            }

            $statusCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

            return new HttpResponse($statusCode, is_string($responseBody) ? $responseBody : '');
        } finally {
            if (\PHP_VERSION_ID < 80500) {
                curl_close($ch);
            }
            unset($ch);
        }
    }
}
