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

function get_wp_base(string $base, string $fsToken): string {
    $doc = fs_get("{$base}/settings/hjemmeside", $fsToken);
    $url = $doc['fields']['wp_url']['stringValue'] ?? '';
    return rtrim($url ?: 'https://sejssvejbaek-if.dk/wp-json/wp/v2', '/');
}

// Afdelingsnavn → WP idraet-slug
// Nye afdelinger: slå slug op via /wp-json/wp/v2/idraet
const WP_IDRAET_SLUGS = [
    'aktiv om dagen'   => 'aktiv-om-dagen',
    'badminton'        => 'badminton',
    'byfest'           => 'byfest',
    'cykling'          => 'cykling',
    'floorball'        => 'floorball',
    'fodbold'          => 'fodbold',
    'gymnastik'        => 'gymnastik',
    'hovedforening'    => 'hovedforening',
    'håndbold'         => 'haandbold',
    'kajak'            => 'kajak',
    'motion & fitness' => 'motion-fitness',
    'tennis'           => 'tennis',
    'vinterbadning'    => 'vinterbadning',
    'volleyball'       => 'basketvolley',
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
$title    = strip_tags(trim($_POST['title']    ?? ''));
$tekst    = strip_tags(trim($_POST['tekst']    ?? ''));
$afdeling = strip_tags(trim($_POST['afdeling'] ?? ''));

if (!$title)    { http_response_code(400); echo json_encode(['error' => 'Titel mangler']);    exit; }
if (!$tekst)    { http_response_code(400); echo json_encode(['error' => 'Tekst mangler']);    exit; }
if (!$afdeling) { http_response_code(400); echo json_encode(['error' => 'Afdeling mangler']); exit; }
if (mb_strlen($title) > 100)  { http_response_code(400); echo json_encode(['error' => 'Titel må max være 100 tegn']);  exit; }
if (mb_strlen($tekst) > 5000) { http_response_code(400); echo json_encode(['error' => 'Tekst må max være 5000 tegn']); exit; }

// ── Autorisér ─────────────────────────────────────────────────────────────────
$userDoc = fs_get("{$base}/users/{$uid}", $fsToken);

if (isset($userDoc['fields']['nyhedAfdelinger'])) {
    // Admin har sat en eksplicit hvidliste
    $values    = $userDoc['fields']['nyhedAfdelinger']['arrayValue']['values'] ?? [];
    $whitelist = array_values(array_filter(array_map(fn($v) => $v['stringValue'] ?? '', $values)));
    if (empty($whitelist) || !in_array($afdeling, $whitelist, true)) {
        http_response_code(403);
        echo json_encode(['error' => 'Du har ikke tilladelse til at poste nyheder for denne afdeling']);
        exit;
    }
} else {
    // Standard: tjek nyhedBlokeret (legacy) + lederHolds
    if (($userDoc['fields']['nyhedBlokeret']['booleanValue'] ?? false) === true) {
        http_response_code(403);
        echo json_encode(['error' => 'Du har ikke tilladelse til at oprette nyheder']);
        exit;
    }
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

// ── WP-auth og base-URL ───────────────────────────────────────────────────────
$WP_BASE = get_wp_base($base, $fsToken);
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

// ── Idraet term-ID via slug-opslag ────────────────────────────────────────────
// Conventus-navne har præfiks som "07.1 – Floorball" — strip det før opslag
$afdNorm = mb_strtolower($afdeling, 'UTF-8');
if (preg_match('/[–\-]\s*(.+)$/u', $afdNorm, $m)) {
    $afdNorm = trim($m[1]);
}
$termId = 0;
$wpSlug = WP_IDRAET_SLUGS[$afdNorm] ?? null;
if ($wpSlug) {
    $termRaw = @file_get_contents($WP_BASE . '/idraet?slug=' . rawurlencode($wpSlug), false,
        stream_context_create(['http' => [
            'header'        => "Authorization: {$wpAuth}\r\n",
            'timeout'       => 10,
            'ignore_errors' => true,
        ]]));
    $terms  = $termRaw ? json_decode($termRaw, true) : null;
    $termId = (int)(($terms[0]['id'] ?? 0));
}

// ── Byg WP post-indhold ───────────────────────────────────────────────────────
// Vis afdeling uden Conventus-præfiks i footeren
$afdDisplay = preg_match('/[–\-]\s*(.+)$/u', $afdeling, $dm) ? trim($dm[1]) : $afdeling;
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
    $wpMsg    = $wpResult['message'] ?? $wpResult['code'] ?? null;
    $credInfo = 'bruger=' . mb_substr(WP_API_USERNAME, 0, 4) . '… pass=' . mb_strlen(WP_API_PASSWORD) . 'tegn';
    $debug    = "HTTP {$wpStatus} mod {$WP_BASE}/posts [{$credInfo}] — " . ($wpMsg ? $wpMsg : mb_substr($wpRaw ?: '(tomt svar)', 0, 200));
    http_response_code(502);
    echo json_encode(['error' => 'Kunne ikke oprette nyhed: ' . $debug], JSON_UNESCAPED_UNICODE);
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

echo json_encode([
    'ok'       => true,
    'wpPostId' => $wpPostId,
    'wpUrl'    => $wpUrl,
    'fsId'     => $fsId,
], JSON_UNESCAPED_UNICODE);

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
