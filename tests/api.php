<?php

// The stand-in for the API: keeps what it was sent, answers with the canned answer.
$key = $_SERVER['HTTP_KEY'] ?? '';
file_put_contents((string) getenv('SEEN'), json_encode([
    'call' => $_SERVER['REQUEST_METHOD'] . ' ' . $_SERVER['REQUEST_URI'],
    'key' => $key,
    'agent' => $_SERVER['HTTP_USER_AGENT'] ?? '',
    'body' => json_decode((string) file_get_contents('php://input'), true),
]));
header('Content-Type: application/json');
if ($key === 'wrong-key') {
    http_response_code(401);
    echo '{"error": "Invalid API key"}';

    return;
}
if ($key === 'wrong-argument') {
    http_response_code(400);
    echo '{"errors": {"threshold": ["The threshold may not be greater than 0.95."]}}';

    return;
}
if ($key === 'no-json') {
    echo '<html>Sign in</html>';

    return;
}
readfile(__DIR__ . '/screen-answer.json');
