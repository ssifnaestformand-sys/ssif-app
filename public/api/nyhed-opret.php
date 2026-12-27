<?php
/**
 * Opret nyhed på sejssvejbaek-if.dk via WP REST API.
 *
 * POST multipart/form-data:
 *   title    — overskrift (1-100 tegn)
 *   tekst    — brødtekst (1-5000 tegn)
 *   afdeling — afdelingsnavn
 *   billede  — (valgfrit) billede-fil, max 10 MB, jpeg/png/gif/webp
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

function get_hjemmeside_doc(string $base, string $fsToken): array {
    return fs_get("{$base}/settings/hjemmeside", $fsToken) ?: [];
}

// Hardkodet fallback: afdelingsnavn (lowercase) → WP idraet term-ID
// Kan tilsidesættes fra Firestore settings/hjemmeside.idraet_mapping
const WP_IDRAET_DEFAULT = [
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
$title        = strip_tags(trim($_POST['title']        ?? ''));
$tekst        = strip_tags(trim($_POST['tekst']        ?? ''));
$afdeling     = strip_tags(trim($_POST['afdeling']     ?? ''));
$delFacebook  = ($_POST['del_facebook'] ?? '') === '1';

if (!$title)    { http_response_code(400); echo json_encode(['error' => 'Titel mangler']);    exit; }
if (!$tekst)    { http_response_code(400); echo json_encode(['error' => 'Tekst mangler']);    exit; }
if (!$afdeling) { http_response_code(400); echo json_encode(['error' => 'Afdeling mangler']); exit; }
if (mb_strlen($title) > 100)  { http_response_code(400); echo json_encode(['error' => 'Titel må max være 100 tegn']);  exit; }
if (mb_strlen($tekst) > 5000) { http_response_code(400); echo json_encode(['error' => 'Tekst må max være 5000 tegn']); exit; }

// ── Autorisér ─────────────────────────────────────────────────────────────────
$userDoc = fs_get("{$base}/users/{$uid}", $fsToken);

// Blokeret (legacy spærring)
if (($userDoc['fields']['nyhedBlokeret']['booleanValue'] ?? false) === true) {
    http_response_code(403);
    echo json_encode(['error' => 'Du har ikke tilladelse til at oprette nyheder']);
    exit;
}

$autoriseret = false;

// Ekstra hvidliste fra admin — gemt på members/{conventusId} (additivt, standard-adgang bevares)
$memberDoc = fs_get("{$base}/members/{$conventusId}", $fsToken);
if (isset($memberDoc['fields']['nyhedAfdelinger'])) {
    $values    = $memberDoc['fields']['nyhedAfdelinger']['arrayValue']['values'] ?? [];
    $whitelist = array_values(array_filter(array_map(fn($v) => $v['stringValue'] ?? '', $values)));
    if (in_array($afdeling, $whitelist, true)) {
        $autoriseret = true;
    }
}

// Standard: tjek lederHolds (kører altid — whitelist tilføjer, erstatter ikke)
if (!$autoriseret) {
    $lederHolds = get_leder_holds($email, $conventusId, $projectId, $fsToken);
    if (empty($lederHolds)) {
        http_response_code(403);
        echo json_encode(['error' => 'Du er ikke registreret som leder på nogen hold']);
        exit;
    }
    $afdelingDoc    = find_afdeling_doc($afdeling, $projectId, $fsToken);
    $conventusAfdId = $afdelingDoc['id'] ?? '';
    $holdIdsForAfd  = $conventusAfdId ? find_hold_ids_for_afdeling($conventusAfdId, $projectId, $fsToken) : [];
    $erLeder        = count(array_intersect(array_keys($lederHolds), $holdIdsForAfd)) > 0;
    if (!$erLeder) {
        http_response_code(403);
        echo json_encode(['error' => 'Du er ikke leder for denne afdeling']);
        exit;
    }
}

// ── WP-auth og base-URL (ét Firestore-opslag for URL + idraet-mapping) ────────
$hjDoc   = get_hjemmeside_doc($base, $fsToken);
$hjUrl   = $hjDoc['fields']['wp_url']['stringValue'] ?? '';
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

    // Sanitér filnavn — aldrig lade klientens navn gå direkte i Content-Disposition
    $origName   = basename($file['name'] ?? 'billede.jpg');
    $safeNavn   = preg_replace('/[^a-zA-Z0-9._-]/', '_', $origName);
    $bildehData = file_get_contents($file['tmp_name']);

    $mediaRaw = @file_get_contents($WP_BASE . '/media', false, stream_context_create(['http' => [
        'method'        => 'POST',
        'header'        => "Authorization: {$wpAuth}\r\n"
                         . "Content-Disposition: attachment; filename=\"{$safeNavn}\"\r\n"
                         . "Content-Type: {$mime}\r\n",
        'content'       => $bildehData,
        'timeout'       => 30,
        'ignore_errors' => true,
    ]]));
    $mediaResult = $mediaRaw ? json_decode($mediaRaw, true) : null;
    $mediaId     = (int)($mediaResult['id'] ?? 0);
}

// ── Idraet term-ID ────────────────────────────────────────────────────────────
// Normalisér til brug i både term-opslag og footer-visningsnavn
$afdNorm = mb_strtolower(trim((string)preg_replace('/^\d+\.[\d.]*\s*(?:[–\-]\s*)?/u', '', $afdeling)), 'UTF-8');
$fsMap   = $hjDoc['fields']['idraet_mapping']['mapValue']['fields'] ?? [];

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

// 2. Fallback: strip Conventus-præfiks ("07.1 – Floorball", "07. GYMNASTIK") og slå op
if (!$termId) {
    $idraetMapping = WP_IDRAET_DEFAULT;
    foreach ($fsMap as $key => $val) {
        $idraetMapping[mb_strtolower($key, 'UTF-8')] = (int)($val['integerValue'] ?? 0);
    }
    $termId = $idraetMapping[$afdNorm] ?? 0;
}

// ── Byg WP post-indhold ───────────────────────────────────────────────────────
// Visningsnavn: brug nøglen fra idraet_mapping (fx "Badminton" i stedet for "03.BADMINTON")
$afdDisplay = trim((string)preg_replace('/^\d+\.[\d.]*\s*(?:[–\-]\s*)?/u', '', $afdeling)) ?: $afdeling;
$afdDisplayFundet = false;
foreach ($fsMap as $mapKey => $_) {
    $mapNorm = mb_strtolower(trim((string)preg_replace('/^\d+\.[\d.]*\s*(?:[–\-]\s*)?/u', '', $mapKey)), 'UTF-8');
    if ($mapNorm === $afdNorm) { $afdDisplay = $mapKey; $afdDisplayFundet = true; break; }
}
// Fallback: baglæns opslag via term-ID (fx "02.BESTYRELSER-UDVALG" → 44 → "Hovedforening")
if (!$afdDisplayFundet && $termId > 0) {
    foreach ($fsMap as $mapKey => $mapVal) {
        if ((int)($mapVal['integerValue'] ?? 0) === $termId) { $afdDisplay = $mapKey; break; }
    }
}
$footerHtml = '<hr><p><em>Skrevet af ' . htmlspecialchars($displayName, ENT_QUOTES, 'UTF-8')
            . ', ' . htmlspecialchars($afdDisplay, ENT_QUOTES, 'UTF-8') . '</em></p>';
$content    = nl2br(htmlspecialchars($tekst, ENT_QUOTES, 'UTF-8')) . $footerHtml;

$wpPayload = [
    'title'   => $title,
    'content' => $content,
    'status'  => 'publish',
];
if ($mediaId)  $wpPayload['featured_media'] = $mediaId;
if ($termId)   $wpPayload['idraet']          = [$termId];

// ── Opret WP post ─────────────────────────────────────────────────────────────
$wpCtx   = stream_context_create(['http' => [
    'method'        => 'POST',
    'header'        => "Authorization: {$wpAuth}\r\nContent-Type: application/json\r\n",
    'content'       => json_encode($wpPayload, JSON_UNESCAPED_UNICODE),
    'timeout'       => 30,
    'ignore_errors' => true,
]]);
$wpRaw    = @file_get_contents($WP_BASE . '/posts', false, $wpCtx);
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
    echo json_encode(['error' => 'Kunne ikke oprette nyhed på hjemmesiden (HTTP ' . $wpStatus . ($wpMsg ? ': ' . $wpMsg : '') . ')'], JSON_UNESCAPED_UNICODE);
    exit;
}

// ── Gem i Firestore ───────────────────────────────────────────────────────────
$now    = date('Y-m-d\TH:i:s\Z');
$fsId   = fs_create($projectId, $fsToken, 'nyheder', [
    'wpPostId'     => ['integerValue' => (string)$wpPostId],
    'wpUrl'        => ['stringValue'  => $wpUrl],
    'title'        => ['stringValue'  => $title],
    'tekst'        => ['stringValue'  => $tekst],
    'afdeling'     => ['stringValue'  => $afdeling],
    'oprettetAf'   => ['stringValue'  => $uid],
    'opretterNavn' => ['stringValue'  => $displayName],
    'createdAt'    => ['timestampValue' => $now],
]);

// ── Del på Facebook (valgfrit) ────────────────────────────────────────────────
$fbDelt = false;
$fbFejl = null;
if ($delFacebook && $wpUrl) {
    $fbPageId    = getenv('FB_PAGE_ID')    ?: '';
    $fbPageToken = getenv('FB_PAGE_TOKEN') ?: '';
    if ($fbPageId && $fbPageToken) {
        $kortTekst = mb_strlen($tekst, 'UTF-8') > 200
            ? mb_substr($tekst, 0, 197, 'UTF-8') . '…'
            : $tekst;
        $fbMessage = $title . "\n\n" . $kortTekst;
        $fbPayload = http_build_query([
            'message'      => $fbMessage,
            'link'         => $wpUrl,
            'access_token' => $fbPageToken,
        ]);
        $fbRaw = @file_get_contents(
            'https://graph.facebook.com/v21.0/' . rawurlencode($fbPageId) . '/feed',
            false,
            stream_context_create(['http' => [
                'method'        => 'POST',
                'header'        => "Content-Type: application/x-www-form-urlencoded\r\n",
                'content'       => $fbPayload,
                'timeout'       => 15,
                'ignore_errors' => true,
            ]])
        );
        $fbResult = $fbRaw ? json_decode($fbRaw, true) : null;
        if (isset($fbResult['id'])) {
            $fbDelt = true;
        } else {
            $fbFejl = $fbResult['error']['message'] ?? 'Ukendt Facebook-fejl';
        }
    } else {
        $fbFejl = 'Facebook ikke konfigureret på serveren';
    }
}

// ── Send push-notifikationer til trænere der har tilmeldt sig ─────────────────
require_once __DIR__ . '/_push_helpers.php';
try {
    $pushTokens = get_trainer_fcm_tokens($projectId, $fsToken);
    if (!empty($pushTokens)) {
        send_fcm_push($pushTokens, "Ny nyhed: {$afdDisplay}", $title, $wpUrl);
    }
} catch (Throwable $e) { /* push-fejl stopper aldrig svaret til klienten */ }

$response = ['ok' => true, 'wpPostId' => $wpPostId, 'wpUrl' => $wpUrl, 'fsId' => $fsId];
if ($fbDelt)        $response['fbDelt'] = true;
if ($fbFejl !== null) $response['fbFejl'] = $fbFejl;
echo json_encode($response, JSON_UNESCAPED_UNICODE);

// ── Hjælpefunktioner (mønster fra afdeling-send.php) ─────────────────────────

function find_afdeling_doc(string $navn, string $projectId, string $fsToken): ?array {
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

function find_hold_ids_for_afdeling(string $conventusAfdId, string $projectId, string $fsToken): array {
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
