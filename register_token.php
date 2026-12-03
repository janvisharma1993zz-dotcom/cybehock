<?php
/**
 * register_token.php
 * Called by the app to register its FCM token.
 * Saves unique tokens to fcm_tokens.json
 */

$TOKENS_FILE = __DIR__ . '/fcm_tokens.json';

$input = json_decode(file_get_contents('php://input'), true);
$token = isset($input['token']) ? trim($input['token']) : '';

if (empty($token)) {
    http_response_code(400);
    die(json_encode(['error' => 'No token provided']));
}

$tokens = [];
if (file_exists($TOKENS_FILE)) {
    $tokens = json_decode(file_get_contents($TOKENS_FILE), true) ?? [];
}

if (!in_array($token, $tokens)) {
    $tokens[] = $token;
    file_put_contents($TOKENS_FILE, json_encode(array_values($tokens)));
}

echo json_encode(['success' => true]);
