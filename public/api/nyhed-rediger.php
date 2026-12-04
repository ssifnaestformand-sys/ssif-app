<?php
/**
 * Rediger titel og tekst på en eksisterende nyhed.
 * Kun ophavsmanden eller afdelingsformanden for den pågældende afdeling kan redigere.
 *
 * POST { fsId, title, tekst }
 * Authorization: Bearer <Firebase ID-token>
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
require_once __DIR__ . '/_auth.php';
set_cors_headers();

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(200); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST')    { http_response_code(405); echo json_encode(['error' => 'Kun POST']); exit; }

$WP_BASE = rtrim(getenv('WP_BASE_URL') ?: 'https://sejssvejbaek-if.dk/wp-json/wp/v2', '/');

$auth      = trainer_auth();
$uid       = $auth['uid'];
$fsToken   = $auth['fsToken'];
$projectId = $auth['projectId'];
$base      = $auth['base'];
$displayName = $auth['displayName'] ?: $auth['email'];

$raw   = json_decode(file_get_contents('php://input'), true) ?: [];
$fsId  = trim($raw['fsId']  ?? '');
$title = strip_tags(trim($raw['title'] ?? ''));
$tekst = strip_tags(trim($raw['tekst'] ?? ''));

if (!$fsId)  { http_response_code(400); echo json_encode(['error' => 'fsId mangler']);   exit; }
if (!$title) { http_response_code(400); echo json_encode(['error' => 'Titel mangler']);  exit; }
if (!$tekst) { http_response_code(400); echo json_encode(['error' => 'Tekst mangler']);  exit; }
if (mb_strlen($title) > 100)  { http_response_code(400); echo json_encode(['error' => 'Titel må max være 100 tegn']);  exit; }
if (mb_strlen($tekst) > 5000) { http_response_code(400); echo json_encode(['error' => 'Tekst må max være 5000 tegn']); exit; }

// Hent Firestore-dokument
$nyhedDoc = fs_get("{$base}/nyheder/{$fsId}", $fsToken);
if (!$nyhedDoc) {
    http_response_code(404);
    echo json_encode(['error' => 'Nyhed ikke fundet']);
    exit;
}
$f         = $nyhedDoc['fields'] ?? [];
$oprettetAf = $f['oprettetAf']['stringValue'] ?? '';
$afdeling   = $f['afdeling']['stringValue']   ?? '';
$wpPostId   = (int)($f['wpPostId']['integerValue'] ?? 0);

// ── Autorisér: ophavsmand eller formand for afdelingen ────────────────────────
$erFormand = check_er_formand($afdeling, $auth['allEmails'], $base, $fsToken);

if ($uid !== $oprettetAf && !$erFormand) {
    http_response_code(403);
    echo json_encode(['error' => 'Du har ikke ret til at redigere denne nyhed']);
    exit;
}

// ── WP-auth ───────────────────────────────────────────────────────────────────
$wpUser = getenv('WP_USERNAME') ?: '';
$wpPass = getenv('WP_APPLICATION_PASSWORD') ?: '';
if (!$wpUser || !$wpPass) {
    http_response_code(500); echo json_encode(['error' => 'WordPress-konfiguration mangler']); exit;
}
$wpAuth = 'Basic ' . base64_encode("{$wpUser}:{$wpPass}");

// Genbyg indholdet med opdateret tekst — behold footeren
$footerHtml = '<hr><p><em>Skrevet af ' . htmlspecialchars($displayName, ENT_QUOTES, 'UTF-8')
            . ', ' . htmlspecialchars($afdeling, ENT_QUOTES, 'UTF-8') . '</em></p>';
$content    = nl2br(htmlspecialchars($tekst, ENT_QUOTES, 'UTF-8')) . $footerHtml;

$wpRaw = @file_get_contents($WP_BASE . "/posts/{$wpPostId}", false, stream_context_create(['http' => [
    'method'        => 'POST',
    'header'        => "Authorization: {$wpAuth}\r\nContent-Type: application/json\r\n",
    'content'       => json_encode(['title' => $title, 'content' => $content], JSON_UNESCAPED_UNICODE),
    'timeout'       => 20,
    'ignore_errors' => true,
]]));
$wpResult = $wpRaw ? json_decode($wpRaw, true) : null;
if (!isset($wpResult['id'])) {
    $wpError = $wpResult['message'] ?? 'Ukendt WP-fejl';
    http_response_code(502);
    echo json_encode(['error' => 'Kunne ikke opdatere nyheden: ' . $wpError], JSON_UNESCAPED_UNICODE);
    exit;
}

// Opdatér titel i Firestore
@file_get_contents("{$base}/nyheder/{$fsId}?updateMask.fieldPaths=title", false, stream_context_create(['http' => [
    'method'        => 'PATCH',
    'header'        => "Authorization: Bearer {$fsToken}\r\nContent-Type: application/json\r\n",
    'content'       => json_encode(['fields' => ['title' => ['stringValue' => $title]]]),
    'timeout'       => 10,
    'ignore_errors' => true,
]]));

echo json_encode(['ok' => true], JSON_UNESCAPED_UNICODE);

// ── Hjælpefunktion ────────────────────────────────────────────────────────────

function check_er_formand(string $afdeling, array $allEmails, string $base, string $fsToken): bool {
    if (!$afdeling) return false;
    $configDoc  = fs_get("{$base}/settings/udlaeg_config", $fsToken);
    $afdelinger = json_decode($configDoc['fields']['afdelinger']['stringValue'] ?? '{}', true) ?: [];
    foreach ($afdelinger as $navn => $data) {
        $fe = strtolower($data['formand_email'] ?? '');
        if ($fe && in_array($fe, $allEmails, true) && $navn === $afdeling) return true;
    }
    return false;
}
