<?php
/**
 * Delte FCM-hjælpefunktioner brugt af nyhed-opret.php og andre endpoints.
 *
 * Kræver at firebase-service-account.json er tilgængeligt.
 */

/** base64url-encoding (RFC 4648 §5) */
function push_base64url(string $data): string {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

/** Henter et kortlivet OAuth 2.0 access token til Firebase Messaging. */
function get_fcm_access_token(): string {
    $saPath = __DIR__ . '/firebase-service-account.json';
    if (!file_exists($saPath)) return '';
    $sa = json_decode(file_get_contents($saPath), true);
    if (empty($sa['private_key']) || empty($sa['client_email'])) return '';

    $now     = time();
    $header  = push_base64url(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
    $payload = push_base64url(json_encode([
        'iss'   => $sa['client_email'],
        'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
        'aud'   => 'https://oauth2.googleapis.com/token',
        'iat'   => $now,
        'exp'   => $now + 3600,
    ]));
    $unsigned = "$header.$payload";
    if (!openssl_sign($unsigned, $sig, $sa['private_key'], OPENSSL_ALGO_SHA256)) return '';
    $jwt = "$unsigned." . push_base64url($sig);

    $res = @file_get_contents('https://oauth2.googleapis.com/token', false, stream_context_create(['http' => [
        'method'  => 'POST',
        'header'  => 'Content-Type: application/x-www-form-urlencoded',
        'content' => http_build_query([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion'  => $jwt,
        ]),
        'timeout' => 10,
    ]]));
    return $res ? (json_decode($res, true)['access_token'] ?? '') : '';
}

/**
 * Henter alle FCM-tokens gemt på members-collection.
 * fcmToken sættes kun på trainer-docs via save-push-token.php.
 */
function get_trainer_fcm_tokens(string $projectId, string $fsToken): array {
    $tokens    = [];
    $pageToken = null;
    $ctx       = stream_context_create(['http' => [
        'method'  => 'GET',
        'header'  => "Authorization: Bearer $fsToken",
        'timeout' => 15,
    ]]);
    do {
        $url = "https://firestore.googleapis.com/v1/projects/{$projectId}/databases/(default)/documents/members?pageSize=300";
        if ($pageToken) $url .= '&pageToken=' . urlencode($pageToken);
        $res = @file_get_contents($url, false, $ctx);
        if (!$res) break;
        $data = json_decode($res, true);
        foreach ($data['documents'] ?? [] as $doc) {
            $t = $doc['fields']['fcmToken']['stringValue'] ?? '';
            if ($t) $tokens[] = $t;
        }
        $pageToken = $data['nextPageToken'] ?? null;
    } while ($pageToken);
    return array_unique($tokens);
}

/**
 * Sender FCM-notifikation til hvert token i $tokens.
 * Returnerer ['sent' => n, 'failed' => n].
 */
function send_fcm_push(array $tokens, string $title, string $body, string $url = ''): array {
    if (empty($tokens)) return ['sent' => 0, 'failed' => 0];

    $saPath = __DIR__ . '/firebase-service-account.json';
    $sa = json_decode(file_exists($saPath) ? file_get_contents($saPath) : '', true);
    $projectId = $sa['project_id'] ?? '';
    if (!$projectId) return ['sent' => 0, 'failed' => count($tokens)];

    $accessToken = get_fcm_access_token();
    if (!$accessToken) return ['sent' => 0, 'failed' => count($tokens)];

    $sent = 0; $failed = 0;
    foreach ($tokens as $token) {
        $payload = json_encode([
            'message' => [
                'token'        => $token,
                'notification' => ['title' => $title, 'body' => $body],
                'android'      => ['priority' => 'high'],
                'apns'         => ['payload' => ['aps' => ['sound' => 'default', 'badge' => 1]]],
                'webpush'      => [
                    'notification' => ['icon' => '/ssif-logo.png', 'badge' => '/ssif-logo.png'],
                    'fcm_options'  => ['link' => $url ?: '/'],
                ],
            ],
        ]);
        $res = @file_get_contents(
            "https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send",
            false,
            stream_context_create(['http' => [
                'method'        => 'POST',
                'header'        => "Content-Type: application/json\r\nAuthorization: Bearer $accessToken",
                'content'       => $payload,
                'timeout'       => 10,
                'ignore_errors' => true,
            ]])
        );
        $decoded = $res ? json_decode($res, true) : null;
        if ($decoded && isset($decoded['name'])) {
            $sent++;
        } else {
            $failed++;
        }
    }
    return ['sent' => $sent, 'failed' => $failed];
}
