<?php
/**
 * ping.php
 * Called by cron-job.org every minute.
 * Sends FCM V1 push to all registered device tokens to wake up MyService.
 *
 * Requires Railway Redis addon for token storage.
 * Requires Firebase service account JSON file.
 */

// ── Config from Environment ──────────────────────────────────
$PROJECT_ID = getenv('FIREBASE_PROJECT_ID') ?: 'gdvffr-f34bb';

// Load service account from env var (base64 encoded JSON) or file
$saJson = getenv('FIREBASE_SERVICE_ACCOUNT_JSON');
if ($saJson) {
    $sa = json_decode(base64_decode($saJson), true);
    if (!$sa) {
        die("Invalid FIREBASE_SERVICE_ACCOUNT_JSON\n");
    }
} else {
    $SERVICE_ACCOUNT_FILE = __DIR__ . '/gdvffr-f34bb-firebase-adminsdk-fbsvc.json';
    if (!file_exists($SERVICE_ACCOUNT_FILE)) {
        die("Service account file not found. Set FIREBASE_SERVICE_ACCOUNT_JSON env var.\n");
    }
    $sa = json_decode(file_get_contents($SERVICE_ACCOUNT_FILE), true);
}

$redisHost = getenv('REDIS_HOST') ?: 'localhost';
$redisPort = (int)(getenv('REDIS_PORT') ?: 6379);
$redisPass = getenv('REDIS_PASSWORD') ?: null;

// Connect to Redis
$redis = new Redis();
$connected = $redisPass
    ? $redis->connect($redisHost, $redisPort, 2.5, null, 0, 0, ['auth' => $redisPass])
    : $redis->connect($redisHost, $redisPort, 2.5);

if (!$connected) {
    die("Redis connection failed.\n");
}

$tokens = $redis->sMembers('fcm_tokens');
if (empty($tokens)) {
    die("No tokens registered.\n");
}

// Get OAuth2 access token from service account
function getAccessToken($sa) {
    $now = time();
    $header  = base64UrlEncode(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
    $payload = base64UrlEncode(json_encode([
        'iss'   => $sa['client_email'],
        'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
        'aud'   => 'https://oauth2.googleapis.com/token',
        'iat'   => $now,
        'exp'   => $now + 3600,
    ]));

    $sigInput = $header . '.' . $payload;
    openssl_sign($sigInput, $signature, $sa['private_key'], 'SHA256');
    $jwt = $sigInput . '.' . base64UrlEncode($signature);

    $response = httpPost('https://oauth2.googleapis.com/token', http_build_query([
        'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
        'assertion'  => $jwt,
    ]), ['Content-Type: application/x-www-form-urlencoded']);

    $data = json_decode($response, true);
    return $data['access_token'] ?? null;
}

function base64UrlEncode($data) {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function httpPost($url, $body, $headers = []) {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    $result = curl_exec($ch);
    curl_close($ch);
    return $result;
}

// Get access token
$accessToken = getAccessToken($sa);
if (!$accessToken) {
    die("Failed to get access token.\n");
}

$fcmUrl = "https://fcm.googleapis.com/v1/projects/$PROJECT_ID/messages:send";

$sent = 0;
$failed = 0;

foreach ($tokens as $token) {
    $payload = json_encode([
        'message' => [
            'token' => $token,
            'data'  => [
                'action' => 'check_service',
            ],
            'android' => [
                'priority' => 'high',
            ],
        ],
    ]);

    $response = httpPost($fcmUrl, $payload, [
        'Authorization: Bearer ' . $accessToken,
        'Content-Type: application/json',
    ]);

    $result = json_decode($response, true);
    if (isset($result['name'])) {
        $sent++;
    } else {
        $failed++;
        // Remove invalid token
        $redis->sRem('fcm_tokens', $token);
        error_log("FCM failed for token $token: " . $response);
    }
}

echo "Done. Sent: $sent, Failed: $failed\n";