<?php

declare(strict_types=1);

namespace Vemetric\Http;

interface HttpClientInterface
{
    /**
     * Send an HTTP POST request and return the response.
     *
     * @param array<string, string> $headers
     *
     * @throws \RuntimeException on transport failure
     */
    public function post(string $url, array $headers, string $body, float $timeout): HttpResponse;
}
