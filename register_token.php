<?php
/**
 * register_token.php
 * Called by the app to register its FCM token.
 * Uses Redis for token storage (Railway Redis addon).
 */

$redisHost = getenv('REDIS_HOST') ?: 'localhost';
$redisPort = (int)(getenv('REDIS_PORT') ?: 6379);
$redisPass = getenv('REDIS_PASSWORD') ?: null;

$redis = new Redis();
$connected = $redisPass 
    ? $redis->connect($redisHost, $redisPort, 2.5, null, 0, 0, ['auth' => $redisPass])
    : $redis->connect($redisHost, $redisPort, 2.5);

if (!$connected) {
    http_response_code(503);
    die(json_encode(['error' => 'Redis connection failed']));
}

$input = json_decode(file_get_contents('php://input'), true);
$token = isset($input['token']) ? trim($input['token']) : '';

if (empty($token)) {
    http_response_code(400);
    die(json_encode(['error' => 'No token provided']));
}

$redis->sAdd('fcm_tokens', $token);

echo json_encode(['success' => true]);