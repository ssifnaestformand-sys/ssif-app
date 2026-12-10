<?php
/**
 * Rediger en hjemmeside-begivenhed (titel, dato, tidspunkt, sted, link, beskrivelse).
 * Kun ophavsmanden eller afdelingsformanden kan redigere.
 *
 * POST { fsId, title, dato, slut?, tidspunkt?, sted?, link?, beskrivelse? }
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

$auth        = trainer_auth();
$uid         = $auth['uid'];
$fsToken     = $auth['fsToken'];
$projectId   = $auth['projectId'];
$base        = $auth['base'];
$displayName = $auth['displayName'] ?: $auth['email'];

$raw        = json_decode(file_get_contents('php://input'), true) ?: [];
$fsId       = trim($raw['fsId']       ?? '');
$title      = strip_tags(trim($raw['title']      ?? ''));
$dato       = trim($raw['dato']                  ?? '');
$slut       = trim($raw['slut']                  ?? '');
$tidspunkt  = strip_tags(trim($raw['tidspunkt']  ?? ''));
$sted       = strip_tags(trim($raw['sted']       ?? ''));
$link       = strip_tags(trim($raw['link']       ?? ''));
$beskrivelse = strip_tags(trim($raw['beskrivelse'] ?? ''));

if (!$fsId)  { http_response_code(400); echo json_encode(['error' => 'fsId mangler']);   exit; }
if (!$title) { http_response_code(400); echo json_encode(['error' => 'Titel mangler']);  exit; }
if (!$dato)  { http_response_code(400); echo json_encode(['error' => 'Dato mangler']);   exit; }

if (mb_strlen($title) > 100)        { http_response_code(400); echo json_encode(['error' => 'Titel må max være 100 tegn']);       exit; }
if (mb_strlen($tidspunkt) > 50)     { http_response_code(400); echo json_encode(['error' => 'Tidspunkt må max være 50 tegn']);    exit; }
if (mb_strlen($sted) > 100)         { http_response_code(400); echo json_encode(['error' => 'Sted må max være 100 tegn']);        exit; }
if (mb_strlen($beskrivelse) > 5000) { http_response_code(400); echo json_encode(['error' => 'Beskrivelse må max være 5000 tegn']); exit; }

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dato)) {
    http_response_code(400); echo json_encode(['error' => 'Dato skal være i formatet ÅÅÅÅ-MM-DD']); exit;
}
if ($slut && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $slut)) {
    http_response_code(400); echo json_encode(['error' => 'Slutdato skal være i formatet ÅÅÅÅ-MM-DD']); exit;
}
if ($link && !preg_match('#^https?://#i', $link)) {
    http_response_code(400); echo json_encode(['error' => 'Link skal starte med https://'], JSON_UNESCAPED_UNICODE); exit;
}

$eventDoc = fs_get("{$base}/website_events/{$fsId}", $fsToken);
if (!$eventDoc) {
    http_response_code(404); echo json_encode(['error' => 'Begivenhed ikke fundet']); exit;
}
$f          = $eventDoc['fields'] ?? [];
$oprettetAf = $f['oprettetAf']['stringValue'] ?? '';
$afdeling   = $f['afdeling']['stringValue']   ?? '';
$wpPostId   = (int)($f['wpPostId']['integerValue'] ?? 0);

$erFormand = check_er_formand_red($afdeling, $auth['allEmails'], $base, $fsToken);
if ($uid !== $oprettetAf && !$erFormand) {
    http_response_code(403); echo json_encode(['error' => 'Du har ikke ret til at redigere denne begivenhed']); exit;
}

$hjemmesideDoc = fs_get("{$base}/settings/hjemmeside", $fsToken);
$WP_BASE       = rtrim($hjemmesideDoc['fields']['wp_url']['stringValue'] ?? 'https://sejssvejbaek-if.dk/wp-json/wp/v2', '/');
$wpAuth        = 'Basic ' . base64_encode(WP_API_USERNAME . ':' . WP_API_PASSWORD);

$afdDisplay = trim((string)preg_replace('/^\d+\.[\d.]*\s*(?:[–\-]\s*)?/u', '', $afdeling)) ?: $afdeling;
$footerHtml = '<hr><p><em>Oprettet af ' . htmlspecialchars($displayName, ENT_QUOTES, 'UTF-8')
            . ', ' . htmlspecialchars($afdDisplay, ENT_QUOTES, 'UTF-8') . '</em></p>';
$content    = ($beskrivelse ? nl2br(htmlspecialchars($beskrivelse, ENT_QUOTES, 'UTF-8')) : '') . $footerHtml;

$wpPayload = [
    'title'   => $title,
    'content' => $content,
    'meta'    => [
        'ssif_dato' => $dato,
        'ssif_slut' => $slut,
        'ssif_tid'  => $tidspunkt,
        'ssif_sted' => $sted,
        'ssif_link' => $link,
    ],
];

$wpRaw = @file_get_contents($WP_BASE . "/ssif_event/{$wpPostId}", false, stream_context_create(['http' => [
    'method'        => 'POST',
    'header'        => "Authorization: {$wpAuth}\r\nContent-Type: application/json\r\n",
    'content'       => json_encode($wpPayload, JSON_UNESCAPED_UNICODE),
    'timeout'       => 20,
    'ignore_errors' => true,
]]));
$wpResult = $wpRaw ? json_decode($wpRaw, true) : null;
if (!isset($wpResult['id'])) {
    $wpError = $wpResult['message'] ?? 'Ukendt WP-fejl';
    http_response_code(502);
    echo json_encode(['error' => 'Kunne ikke opdatere begivenheden: ' . $wpError], JSON_UNESCAPED_UNICODE);
    exit;
}

@file_get_contents("{$base}/website_events/{$fsId}?updateMask.fieldPaths=title&updateMask.fieldPaths=dato&updateMask.fieldPaths=slut", false, stream_context_create(['http' => [
    'method'        => 'PATCH',
    'header'        => "Authorization: Bearer {$fsToken}\r\nContent-Type: application/json\r\n",
    'content'       => json_encode(['fields' => [
        'title' => ['stringValue' => $title],
        'dato'  => ['stringValue' => $dato],
        'slut'  => ['stringValue' => $slut],
    ]]),
    'timeout'       => 10,
    'ignore_errors' => true,
]]));

echo json_encode(['ok' => true], JSON_UNESCAPED_UNICODE);

function check_er_formand_red(string $afdeling, array $allEmails, string $base, string $fsToken): bool {
    if (!$afdeling) return false;
    $configDoc  = fs_get("{$base}/settings/udlaeg_config", $fsToken);
    $afdelinger = json_decode($configDoc['fields']['afdelinger']['stringValue'] ?? '{}', true) ?: [];
    foreach ($afdelinger as $navn => $data) {
        $fe = strtolower($data['formand_email'] ?? '');
        if ($fe && in_array($fe, $allEmails, true) && $navn === $afdeling) return true;
    }
    return false;
}
