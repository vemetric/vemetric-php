<?php

declare(strict_types=1);

$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

if ($uri === '/health') {
    http_response_code(200);
    echo 'ok';
    return;
}

$captureFile = getenv('VEMETRIC_TEST_CAPTURE_FILE');
if (is_string($captureFile) && $captureFile !== '') {
    $headers = [];
    foreach ($_SERVER as $key => $value) {
        if (str_starts_with($key, 'HTTP_')) {
            $name = strtolower(str_replace('_', '-', substr($key, 5)));
            $headers[$name] = (string) $value;
        } elseif ($key === 'CONTENT_TYPE') {
            $headers['content-type'] = (string) $value;
        }
    }

    $record = [
        'method' => $_SERVER['REQUEST_METHOD'] ?? '',
        'uri' => $uri,
        'headers' => $headers,
        'body' => file_get_contents('php://input') ?: '',
    ];
    file_put_contents($captureFile, json_encode($record, JSON_THROW_ON_ERROR));
}

if ($uri === '/error/e') {
    http_response_code(422);
    header('Content-Type: application/json');
    echo '{"error":"invalid payload"}';
    return;
}

if ($uri === '/redirect/e') {
    http_response_code(302);
    header('Location: /e');
    echo 'Redirecting';
    return;
}

if ($uri === '/slow/e') {
    usleep(350_000);
    http_response_code(200);
    echo '{"ok":true}';
    return;
}

if ($uri === '/u') {
    http_response_code(204);
    return;
}

http_response_code(200);
header('Content-Type: application/json');
echo '{"ok":true}';
