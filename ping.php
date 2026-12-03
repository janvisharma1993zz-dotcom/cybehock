<?php
/**
 * ping.php
 * Called by cron-job.org every 1 minute.
 * Sends FCM V1 push to all registered device tokens to wake up MyService.
 *
 * Place this file on your server.
 * Store device tokens in a simple JSON file or DB.
 *
 * Service account: spycoreservers-firebase-adminsdk
 */

// ── Config ──────────────────────────────────────────────────
$SERVICE_ACCOUNT_FILE = __DIR__ . '/spycoreservers-firebase-adminsdk-fbsvc-3caa4a6ab8.json';
$PROJECT_ID           = 'spycoreservers';
$TOKENS_FILE          = __DIR__ . '/fcm_tokens.json';
// ────────────────────────────────────────────────────────────

// Load tokens
if (!file_exists($TOKENS_FILE)) {
    die("No tokens file found.\n");
}
$tokens = json_decode(file_get_contents($TOKENS_FILE), true);
if (empty($tokens)) {
    die("No tokens registered.\n");
}

// Get OAuth2 access token from service account
function getAccessToken($serviceAccountFile) {
    $sa = json_decode(file_get_contents($serviceAccountFile), true);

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
$accessToken = getAccessToken($SERVICE_ACCOUNT_FILE);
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
        error_log("FCM failed for token $token: " . $response);
    }
}

echo "Done. Sent: $sent, Failed: $failed\n";
