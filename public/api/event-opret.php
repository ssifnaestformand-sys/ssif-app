<?php
/**
 * Opret begivenhed på sejssvejbaek-if.dk via WP REST API (custom post type ssif_event).
 *
 * POST multipart/form-data:
 *   title      — overskrift (1-100 tegn, påkrævet)
 *   afdeling   — afdelingsnavn (påkrævet)
 *   dato       — startdato ÅÅÅÅ-MM-DD (påkrævet)
 *   slut       — slutdato ÅÅÅÅ-MM-DD (valgfrit)
 *   tidspunkt  — fritekst fx "10.00–15.00" (valgfrit, max 50 tegn)
 *   sted       — sted/adresse (valgfrit, max 100 tegn)
 *   link       — tilmeldingslink https://… (valgfrit)
 *   beskrivelse — brødtekst (valgfrit, max 5000 tegn)
 *   billede    — (valgfrit) billede-fil, max 10 MB, jpeg/png/gif/webp
 *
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

function get_hjemmeside_doc_ev(string $base, string $fsToken): array {
    return fs_get("{$base}/settings/hjemmeside", $fsToken) ?: [];
}

// Hardkodet fallback: afdelingsnavn (lowercase) → WP idraet term-ID
const WP_IDRAET_DEFAULT_EV = [
    'aktiv om dagen'   => 38,
    'badminton'        => 36,
    'byfest'           => 45,
    'cykling'          => 40,
    'floorball'        => 34,
    'fodbold'          => 32,
    'gymnastik'        => 31,
    'hovedforening'    => 44,
    'håndbold'         => 35,
    'kajak'            => 37,
    'motion & fitness' => 41,
    'tennis'           => 39,
    'vinterbadning'    => 42,
    'volleyball'       => 43,
];

// ── Auth ──────────────────────────────────────────────────────────────────────
$auth        = trainer_auth();
$uid         = $auth['uid'];
$email       = $auth['email'];
$conventusId = $auth['conventus_id'];
$displayName = $auth['displayName'] ?: $auth['email'];
$fsToken     = $auth['fsToken'];
$projectId   = $auth['projectId'];
$base        = $auth['base'];

// ── Validér input ─────────────────────────────────────────────────────────────
$title      = strip_tags(trim($_POST['title']       ?? ''));
$afdeling   = strip_tags(trim($_POST['afdeling']    ?? ''));
$dato       = trim($_POST['dato']                   ?? '');
$slut       = trim($_POST['slut']                   ?? '');
$tidspunkt  = strip_tags(trim($_POST['tidspunkt']   ?? ''));
$sted       = strip_tags(trim($_POST['sted']        ?? ''));
$link       = strip_tags(trim($_POST['link']        ?? ''));
$beskrivelse = strip_tags(trim($_POST['beskrivelse'] ?? ''));

if (!$title)    { http_response_code(400); echo json_encode(['error' => 'Titel mangler']);    exit; }
if (!$afdeling) { http_response_code(400); echo json_encode(['error' => 'Afdeling mangler']); exit; }
if (!$dato)     { http_response_code(400); echo json_encode(['error' => 'Dato mangler']);     exit; }

if (mb_strlen($title) > 100)       { http_response_code(400); echo json_encode(['error' => 'Titel må max være 100 tegn']);       exit; }
if (mb_strlen($tidspunkt) > 50)    { http_response_code(400); echo json_encode(['error' => 'Tidspunkt må max være 50 tegn']);    exit; }
if (mb_strlen($sted) > 100)        { http_response_code(400); echo json_encode(['error' => 'Sted må max være 100 tegn']);        exit; }
if (mb_strlen($beskrivelse) > 5000){ http_response_code(400); echo json_encode(['error' => 'Beskrivelse må max være 5000 tegn']); exit; }

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dato)) {
    http_response_code(400); echo json_encode(['error' => 'Dato skal være i formatet ÅÅÅÅ-MM-DD']); exit;
}
if ($slut && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $slut)) {
    http_response_code(400); echo json_encode(['error' => 'Slutdato skal være i formatet ÅÅÅÅ-MM-DD']); exit;
}
if ($link && !preg_match('#^https?://#i', $link)) {
    http_response_code(400); echo json_encode(['error' => 'Link skal starte med https://'], JSON_UNESCAPED_UNICODE); exit;
}

// ── Autorisér ─────────────────────────────────────────────────────────────────
$userDoc = fs_get("{$base}/users/{$uid}", $fsToken);

if (isset($userDoc['fields']['nyhedAfdelinger'])) {
    $values    = $userDoc['fields']['nyhedAfdelinger']['arrayValue']['values'] ?? [];
    $whitelist = array_values(array_filter(array_map(fn($v) => $v['stringValue'] ?? '', $values)));
    if (empty($whitelist) || !in_array($afdeling, $whitelist, true)) {
        http_response_code(403);
        echo json_encode(['error' => 'Du har ikke tilladelse til at poste begivenheder for denne afdeling']);
        exit;
    }
} else {
    if (($userDoc['fields']['nyhedBlokeret']['booleanValue'] ?? false) === true) {
        http_response_code(403);
        echo json_encode(['error' => 'Du har ikke tilladelse til at oprette begivenheder']);
        exit;
    }
    $lederHolds = get_leder_holds($email, $conventusId, $projectId, $fsToken);
    if (empty($lederHolds)) {
        http_response_code(403);
        echo json_encode(['error' => 'Du er ikke registreret som leder på nogen hold']);
        exit;
    }
    $afdelingDoc    = find_afdeling_doc_ev($afdeling, $projectId, $fsToken);
    $conventusAfdId = $afdelingDoc['id'] ?? '';
    $holdIdsForAfd  = $conventusAfdId ? find_hold_ids_for_afdeling_ev($conventusAfdId, $projectId, $fsToken) : [];
    $erLeder        = count(array_intersect(array_keys($lederHolds), $holdIdsForAfd)) > 0;
    if (!$erLeder) {
        http_response_code(403);
        echo json_encode(['error' => 'Du er ikke leder for denne afdeling']);
        exit;
    }
}

// ── WP-auth og base-URL ───────────────────────────────────────────────────────
$hjDoc  = get_hjemmeside_doc_ev($base, $fsToken);
$hjUrl  = $hjDoc['fields']['wp_url']['stringValue'] ?? '';
if ($hjUrl && !preg_match('#^https?://[a-zA-Z0-9.-]#', $hjUrl)) {
    http_response_code(500);
    echo json_encode(['error' => 'Ugyldig WP-URL i konfiguration'], JSON_UNESCAPED_UNICODE);
    exit;
}
$WP_BASE = rtrim($hjUrl ?: 'https://sejssvejbaek-if.dk/wp-json/wp/v2', '/');
$wpAuth  = 'Basic ' . base64_encode(WP_API_USERNAME . ':' . WP_API_PASSWORD);

// ── Billedupload til WP media library ─────────────────────────────────────────
$mediaId = 0;
if (!empty($_FILES['billede']) && $_FILES['billede']['error'] === UPLOAD_ERR_OK) {
    $file     = $_FILES['billede'];
    $maxBytes = 10 * 1024 * 1024;

    if ($file['size'] > $maxBytes) {
        http_response_code(400); echo json_encode(['error' => 'Billede for stor (maks 10 MB)']); exit;
    }

    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime  = finfo_file($finfo, $file['tmp_name']);
    finfo_close($finfo);

    $allowedMimes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
    if (!in_array($mime, $allowedMimes, true)) {
        http_response_code(400); echo json_encode(['error' => 'Kun JPEG, PNG, GIF og WebP er tilladt']); exit;
    }

    $origName  = basename($file['name'] ?? 'billede.jpg');
    $safeNavn  = preg_replace('/[^a-zA-Z0-9._-]/', '_', $origName);
    $billedeData = file_get_contents($file['tmp_name']);

    $mediaRaw = @file_get_contents($WP_BASE . '/media', false, stream_context_create(['http' => [
        'method'        => 'POST',
        'header'        => "Authorization: {$wpAuth}\r\n"
                         . "Content-Disposition: attachment; filename=\"{$safeNavn}\"\r\n"
                         . "Content-Type: {$mime}\r\n",
        'content'       => $billedeData,
        'timeout'       => 30,
        'ignore_errors' => true,
    ]]));
    $mediaResult = $mediaRaw ? json_decode($mediaRaw, true) : null;
    $mediaId     = (int)($mediaResult['id'] ?? 0);
}

// ── Idraet term-ID ────────────────────────────────────────────────────────────
// 1. Eksplicit afdeling-mapping (admin-konfigureret i Backoffice → Hjemmeside)
$afdExplicitMap = $hjDoc['fields']['afdeling_idraet_mapping']['mapValue']['fields'] ?? [];
$afdLower = mb_strtolower($afdeling, 'UTF-8');
$termId = 0;
foreach ($afdExplicitMap as $key => $val) {
    if (mb_strtolower($key, 'UTF-8') === $afdLower) {
        $termId = (int)($val['integerValue'] ?? 0);
        break;
    }
}

// 2. Fallback: strip Conventus-præfiks og slå op i generel mapping
if (!$termId) {
    $afdNorm = mb_strtolower($afdeling, 'UTF-8');
    $afdNorm = trim((string)preg_replace('/^\d+\.[\d.]*\s*(?:[–\-]\s*)?/u', '', $afdNorm));
    $fsMap   = $hjDoc['fields']['idraet_mapping']['mapValue']['fields'] ?? [];
    $idraetMapping = WP_IDRAET_DEFAULT_EV;
    foreach ($fsMap as $key => $val) {
        $idraetMapping[mb_strtolower($key, 'UTF-8')] = (int)($val['integerValue'] ?? 0);
    }
    $termId = $idraetMapping[$afdNorm] ?? 0;
}

// ── Byg WP post-indhold ───────────────────────────────────────────────────────
$afdDisplay = trim((string)preg_replace('/^\d+\.[\d.]*\s*(?:[–\-]\s*)?/u', '', $afdeling)) ?: $afdeling;
$footerHtml = '<hr><p><em>Oprettet af ' . htmlspecialchars($displayName, ENT_QUOTES, 'UTF-8')
            . ', ' . htmlspecialchars($afdDisplay, ENT_QUOTES, 'UTF-8') . '</em></p>';
$content    = ($beskrivelse ? nl2br(htmlspecialchars($beskrivelse, ENT_QUOTES, 'UTF-8')) : '') . $footerHtml;

$wpPayload = [
    'title'   => $title,
    'content' => $content,
    'status'  => 'publish',
    'meta'    => [
        'ssif_dato' => $dato,
        'ssif_slut' => $slut,
        'ssif_tid'  => $tidspunkt,
        'ssif_sted' => $sted,
        'ssif_link' => $link,
    ],
];
if ($mediaId) $wpPayload['featured_media'] = $mediaId;
if ($termId)  $wpPayload['idraet']          = [$termId];

// ── Opret WP post ─────────────────────────────────────────────────────────────
$wpCtx   = stream_context_create(['http' => [
    'method'        => 'POST',
    'header'        => "Authorization: {$wpAuth}\r\nContent-Type: application/json\r\n",
    'content'       => json_encode($wpPayload, JSON_UNESCAPED_UNICODE),
    'timeout'       => 30,
    'ignore_errors' => true,
]]);
$wpRaw    = @file_get_contents($WP_BASE . '/ssif_event', false, $wpCtx);
$wpStatus = 0;
if (!empty($http_response_header)) {
    preg_match('/HTTP\/\S+ (\d+)/', $http_response_header[0] ?? '', $m);
    $wpStatus = (int)($m[1] ?? 0);
}
$wpResult = $wpRaw ? json_decode($wpRaw, true) : null;
$wpPostId = (int)($wpResult['id'] ?? 0);
$wpUrl    = $wpResult['link'] ?? '';

if (!$wpPostId) {
    $wpMsg = $wpResult['message'] ?? $wpResult['code'] ?? null;
    http_response_code(502);
    echo json_encode(['error' => 'Kunne ikke oprette begivenhed på hjemmesiden (HTTP ' . $wpStatus . ($wpMsg ? ': ' . $wpMsg : '') . ')'], JSON_UNESCAPED_UNICODE);
    exit;
}

// ── Gem i Firestore ───────────────────────────────────────────────────────────
$now  = date('Y-m-d\TH:i:s\Z');
$fsId = fs_create($projectId, $fsToken, 'website_events', [
    'wpPostId'     => ['integerValue' => (string)$wpPostId],
    'wpUrl'        => ['stringValue'  => $wpUrl],
    'title'        => ['stringValue'  => $title],
    'afdeling'     => ['stringValue'  => $afdeling],
    'dato'         => ['stringValue'  => $dato],
    'slut'         => ['stringValue'  => $slut],
    'oprettetAf'   => ['stringValue'  => $uid],
    'opretterNavn' => ['stringValue'  => $displayName],
    'createdAt'    => ['timestampValue' => $now],
]);

echo json_encode([
    'ok'       => true,
    'wpPostId' => $wpPostId,
    'wpUrl'    => $wpUrl,
    'fsId'     => $fsId,
], JSON_UNESCAPED_UNICODE);

// ── Hjælpefunktioner ──────────────────────────────────────────────────────────

function find_afdeling_doc_ev(string $navn, string $projectId, string $fsToken): ?array {
    $rows = fs_run_query($projectId, $fsToken, ['structuredQuery' => [
        'from'  => [['collectionId' => 'afdelinger']],
        'where' => ['fieldFilter' => [
            'field' => ['fieldPath' => 'navn'],
            'op'    => 'EQUAL',
            'value' => ['stringValue' => $navn],
        ]],
        'limit' => 1,
    ]]);
    foreach ($rows as $row) {
        if (!isset($row['document']['fields'])) continue;
        $f = $row['document']['fields'];
        return ['id' => $f['id']['integerValue'] ?? $f['id']['stringValue'] ?? ''];
    }
    return null;
}

function find_hold_ids_for_afdeling_ev(string $conventusAfdId, string $projectId, string $fsToken): array {
    $rows = fs_run_query($projectId, $fsToken, ['structuredQuery' => [
        'from'  => [['collectionId' => 'holds']],
        'where' => ['fieldFilter' => [
            'field' => ['fieldPath' => 'afdeling_id'],
            'op'    => 'EQUAL',
            'value' => ['integerValue' => (string)(int)$conventusAfdId],
        ]],
    ]]);
    $ids = [];
    foreach ($rows as $row) {
        if (!isset($row['document']['fields'])) continue;
        $f  = $row['document']['fields'];
        $id = (string)($f['conventus_id']['integerValue'] ?? $f['conventus_id']['stringValue'] ?? '');
        if ($id) $ids[] = $id;
    }
    return $ids;
}
