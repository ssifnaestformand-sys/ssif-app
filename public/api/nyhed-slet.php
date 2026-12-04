<?php
/**
 * Slet en nyhed fra WP og Firestore.
 * Kun ophavsmanden eller afdelingsformanden for den pågældende afdeling kan slette.
 *
 * POST { fsId }
 * Authorization: Bearer <Firebase ID-token>
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
require_once __DIR__ . '/_auth.php';
set_cors_headers();

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(200); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST')    { http_response_code(405); echo json_encode(['error' => 'Kun POST']); exit; }

define('SSIF_INTERNAL', true);
require_once __DIR__ . '/_wp_credentials.php';

$auth      = trainer_auth();
$uid       = $auth['uid'];
$fsToken   = $auth['fsToken'];
$projectId = $auth['projectId'];
$base      = $auth['base'];

$raw  = json_decode(file_get_contents('php://input'), true) ?: [];
$fsId = trim($raw['fsId'] ?? '');

if (!$fsId) { http_response_code(400); echo json_encode(['error' => 'fsId mangler']); exit; }

// Hent Firestore-dokument
$nyhedDoc = fs_get("{$base}/nyheder/{$fsId}", $fsToken);
if (!$nyhedDoc) {
    http_response_code(404);
    echo json_encode(['error' => 'Nyhed ikke fundet']);
    exit;
}
$f          = $nyhedDoc['fields'] ?? [];
$oprettetAf = $f['oprettetAf']['stringValue'] ?? '';
$afdeling   = $f['afdeling']['stringValue']   ?? '';
$wpPostId   = (int)($f['wpPostId']['integerValue'] ?? 0);

// ── Autorisér: ophavsmand eller formand for afdelingen ────────────────────────
$erFormand = check_er_formand_slet($afdeling, $auth['allEmails'], $base, $fsToken);

if ($uid !== $oprettetAf && !$erFormand) {
    http_response_code(403);
    echo json_encode(['error' => 'Du har ikke ret til at slette denne nyhed']);
    exit;
}

// ── WP-auth og base-URL ───────────────────────────────────────────────────────
$hjemmesideDoc = fs_get("{$base}/settings/hjemmeside", $fsToken);
$WP_BASE       = rtrim($hjemmesideDoc['fields']['wp_url']['stringValue'] ?? 'https://sejssvejbaek-if.dk/wp-json/wp/v2', '/');
$wpAuth        = 'Basic ' . base64_encode(WP_API_USERNAME . ':' . WP_API_PASSWORD);

$wpRaw = @file_get_contents($WP_BASE . "/posts/{$wpPostId}?force=true", false, stream_context_create(['http' => [
    'method'        => 'DELETE',
    'header'        => "Authorization: {$wpAuth}\r\n",
    'timeout'       => 20,
    'ignore_errors' => true,
]]));
$wpResult = $wpRaw ? json_decode($wpRaw, true) : null;

// Acceptér sletning selv om WP siger "deleted: true" eller indlægget ikke fandtes
$wpDeleted = ($wpResult['deleted'] ?? false) === true || ($wpResult['code'] ?? '') === 'rest_post_invalid_id';
if (!$wpDeleted && isset($wpResult['code'])) {
    http_response_code(502);
    echo json_encode(['error' => 'Kunne ikke slette nyheden fra hjemmesiden: ' . ($wpResult['message'] ?? $wpResult['code'])], JSON_UNESCAPED_UNICODE);
    exit;
}

// ── Slet fra Firestore ────────────────────────────────────────────────────────
@file_get_contents("{$base}/nyheder/{$fsId}", false, stream_context_create(['http' => [
    'method'        => 'DELETE',
    'header'        => "Authorization: Bearer {$fsToken}\r\n",
    'timeout'       => 10,
    'ignore_errors' => true,
]]));

echo json_encode(['ok' => true], JSON_UNESCAPED_UNICODE);

// ── Hjælpefunktion ────────────────────────────────────────────────────────────

function check_er_formand_slet(string $afdeling, array $allEmails, string $base, string $fsToken): bool {
    if (!$afdeling) return false;
    $configDoc  = fs_get("{$base}/settings/udlaeg_config", $fsToken);
    $afdelinger = json_decode($configDoc['fields']['afdelinger']['stringValue'] ?? '{}', true) ?: [];
    foreach ($afdelinger as $navn => $data) {
        $fe = strtolower($data['formand_email'] ?? '');
        if ($fe && in_array($fe, $allEmails, true) && $navn === $afdeling) return true;
    }
    return false;
}
