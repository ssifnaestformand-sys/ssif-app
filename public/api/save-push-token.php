<?php
/**
 * Gemmer FCM-token på members/{conventus_id}.fcmToken.
 *
 * POST: Authorization: Bearer <Firebase ID-token>
 *       Body (form-data): fcmToken=<string>
 *
 * Returnerer: { ok: true } eller HTTP 4xx
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
require_once __DIR__ . '/_auth.php';
set_cors_headers();

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(200); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST')    { http_response_code(405); echo json_encode(['error' => 'Kun POST']); exit; }

$auth        = trainer_auth();
$conventusId = $auth['conventus_id'];
$fsToken     = $auth['fsToken'];
$projectId   = $auth['projectId'];

$fcmToken = trim($_POST['fcmToken'] ?? '');
if (!$fcmToken) {
    http_response_code(400);
    echo json_encode(['error' => 'fcmToken mangler']);
    exit;
}
if (mb_strlen($fcmToken) > 500) {
    http_response_code(400);
    echo json_encode(['error' => 'fcmToken for lang']);
    exit;
}
if (!$conventusId) {
    http_response_code(403);
    echo json_encode(['error' => 'Ingen conventus_id på din konto']);
    exit;
}

// Opdatér members/{conventusId}.fcmToken via service-account (omgår Firestore-regler)
$docPath = "projects/{$projectId}/databases/(default)/documents/members/{$conventusId}";
$ok = fs_commit($projectId, $fsToken, [[
    'update' => [
        'name'   => $docPath,
        'fields' => ['fcmToken' => ['stringValue' => $fcmToken]],
    ],
    'updateMask' => ['fieldPaths' => ['fcmToken']],
]]);

if (!$ok) {
    http_response_code(500);
    echo json_encode(['error' => 'Kunne ikke gemme token']);
    exit;
}

echo json_encode(['ok' => true]);
