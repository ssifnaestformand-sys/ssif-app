<?php
/**
 * Data-retention cleanup — slettes af cron, ikke direkte fra browser.
 *
 * Sletter data ældre end 3 måneder i henhold til SSIF's privatlivspolitik:
 *   - kommunikation_logs (sentAt)
 *   - begivenheder + begivenheder/{id}/deltagere (dato)
 *   - tilkendegivelser + tilkendegivelser/{id}/deltagere (datoer[0].dato eller oprettetAt)
 *   - svarlinks der tilhører slettede begivenheder/tilkendegivelser
 *
 * Sikkerhed: scriptet verificerer en hemmelig nøgle fra X-Cron-Secret-headeren
 * (sat via SetEnv CRON_SECRET i .htaccess) og afviser alle andre kald.
 *
 * Køres ugentligt via servercron:
 *   curl -s -H "X-Cron-Secret: $CRON_SECRET" https://app.sejssvejbaek-if.dk/api/cleanup-old-data.php
 */

header('Content-Type: application/json; charset=utf-8');

// ── Autentificering via sync-secret (samme nøgle som de øvrige cron-jobs) ────
$syncSecret  = getenv('SYNC_SECRET') ?: '';
$givetSecret = $_SERVER['HTTP_X_SYNC_SECRET'] ?? '';
if (!$syncSecret || !hash_equals($syncSecret, $givetSecret)) {
    http_response_code(403);
    echo json_encode(['error' => 'Uautoriseret']);
    exit;
}

// ── Service account ───────────────────────────────────────────────────────────
$saPath = __DIR__ . '/firebase-service-account.json';
if (!file_exists($saPath)) {
    http_response_code(500); echo json_encode(['error' => 'firebase-service-account.json mangler']); exit;
}
$sa        = json_decode(file_get_contents($saPath), true);
$projectId = $sa['project_id'];
$base      = "https://firestore.googleapis.com/v1/projects/{$projectId}/databases/(default)/documents";

$fsToken = make_sa_token($sa);
if (!$fsToken) {
    http_response_code(500); echo json_encode(['error' => 'OAuth fejlede']); exit;
}

// ── Skæringsgrænse: 3 måneder siden ──────────────────────────────────────────
$cutoff    = new DateTimeImmutable('-3 months', new DateTimeZone('UTC'));
$cutoffStr = $cutoff->format('Y-m-d\TH:i:s\Z');
$cutoffTs  = $cutoff->getTimestamp();

$deleted = ['kommunikation_logs' => 0, 'begivenheder' => 0, 'tilkendegivelser' => 0, 'svarlinks' => 0];
$errors  = [];

// ── 1. kommunikation_logs ─────────────────────────────────────────────────────
// Bruger Firestore structured query for at finde logs ældre end cutoff.
$docs = fs_query($base, $fsToken, 'kommunikation_logs', 'sentAt', $cutoffStr, 500);
foreach ($docs as $doc) {
    $name = $doc['document']['name'] ?? null;
    if ($name && fs_delete($name, $fsToken)) {
        $deleted['kommunikation_logs']++;
    }
}

// ── 2. begivenheder (og deltagere-subsamling) ─────────────────────────────────
// Begivenheder har 'dato' som YYYY-MM-DD streng, ikke timestamp.
// Vi henter alle og filtrerer i PHP.
$bevDocs = fs_list_all("{$base}/begivenheder", $fsToken);
foreach ($bevDocs as $doc) {
    $fields = $doc['fields'] ?? [];
    $dato   = $fields['dato']['stringValue'] ?? '';
    if (!$dato) continue;
    if (strtotime($dato . ' 23:59:59') > $cutoffTs) continue;

    $docName = $doc['name'] ?? '';
    // Slet deltagere-subsamling først
    $deltDocs = fs_list_all("{$docName}/deltagere", $fsToken);
    foreach ($deltDocs as $d) {
        if (!empty($d['name'])) fs_delete($d['name'], $fsToken);
    }
    // Slet selve begivenheden
    if ($docName && fs_delete($docName, $fsToken)) {
        $deleted['begivenheder']++;
    }
}

// ── 3. tilkendegivelser (og deltagere-subsamling) ─────────────────────────────
// Tilkendegivelser har 'datoer' som array. Vi bruger første dato som skæringsdato.
$tilkDocs = fs_list_all("{$base}/tilkendegivelser", $fsToken);
foreach ($tilkDocs as $doc) {
    $fields = $doc['fields'] ?? [];
    // Tidligste dato i datoer-arrayet
    $ældsteDato = '';
    foreach ($fields['datoer']['arrayValue']['values'] ?? [] as $d) {
        $dato = $d['mapValue']['fields']['dato']['stringValue'] ?? '';
        if ($dato && ($ældsteDato === '' || $dato < $ældsteDato)) {
            $ældsteDato = $dato;
        }
    }
    if (!$ældsteDato) continue;
    if (strtotime($ældsteDato . ' 23:59:59') > $cutoffTs) continue;

    $docName = $doc['name'] ?? '';
    // Slet deltagere-subsamling
    $deltDocs = fs_list_all("{$docName}/deltagere", $fsToken);
    foreach ($deltDocs as $d) {
        if (!empty($d['name'])) fs_delete($d['name'], $fsToken);
    }
    if ($docName && fs_delete($docName, $fsToken)) {
        $deleted['tilkendegivelser']++;
    }
}

// ── 4. Forældede svarlinks ────────────────────────────────────────────────────
// svarlinks peger på begivenhedId eller tilkendegivelseId. Nu de er slettet,
// sletter vi links der refererer til ikke-eksisterende dokumenter.
$linkDocs = fs_list_all("{$base}/svarlinks", $fsToken);
foreach ($linkDocs as $doc) {
    $fields = $doc['fields'] ?? [];
    $bevId  = $fields['begivenhedId']['stringValue']      ?? '';
    $tilkId = $fields['tilkendegivelseId']['stringValue'] ?? '';
    $exists = false;
    if ($bevId) {
        $check = fs_exists("{$base}/begivenheder/{$bevId}", $fsToken);
        $exists = $check;
    } elseif ($tilkId) {
        $check = fs_exists("{$base}/tilkendegivelser/{$tilkId}", $fsToken);
        $exists = $check;
    }
    if (!$exists && !empty($doc['name'])) {
        if (fs_delete($doc['name'], $fsToken)) $deleted['svarlinks']++;
    }
}

echo json_encode([
    'ok'      => true,
    'cutoff'  => $cutoffStr,
    'deleted' => $deleted,
    'errors'  => $errors,
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

// ── Hjælpefunktioner ─────────────────────────────────────────────────────────

function make_sa_token(array $sa): string {
    $now = time();
    $h   = rtrim(strtr(base64_encode(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])), '+/', '-_'), '=');
    $p   = rtrim(strtr(base64_encode(json_encode([
        'iss'   => $sa['client_email'],
        'scope' => 'https://www.googleapis.com/auth/datastore',
        'aud'   => 'https://oauth2.googleapis.com/token',
        'iat'   => $now,
        'exp'   => $now + 3600,
    ])), '+/', '-_'), '=');
    openssl_sign("$h.$p", $sig, $sa['private_key'], OPENSSL_ALGO_SHA256);
    $jwt  = "$h.$p." . rtrim(strtr(base64_encode($sig), '+/', '-_'), '=');
    $resp = @file_get_contents('https://oauth2.googleapis.com/token', false, stream_context_create(['http' => [
        'method'        => 'POST',
        'header'        => "Content-Type: application/x-www-form-urlencoded\r\n",
        'content'       => http_build_query([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion'  => $jwt,
        ]),
        'timeout'       => 10,
        'ignore_errors' => true,
    ]]));
    return json_decode($resp ?: '', true)['access_token'] ?? '';
}

function fs_list_all(string $url, string $token): array {
    $docs      = [];
    $pageToken = null;
    do {
        $paged = $url . '?pageSize=500' . ($pageToken ? '&pageToken=' . urlencode($pageToken) : '');
        $resp  = @file_get_contents($paged, false, stream_context_create(['http' => [
            'method'        => 'GET',
            'header'        => "Authorization: Bearer {$token}\r\n",
            'timeout'       => 20,
            'ignore_errors' => true,
        ]]));
        if (!$resp) break;
        $data      = json_decode($resp, true) ?: [];
        $docs      = array_merge($docs, $data['documents'] ?? []);
        $pageToken = $data['nextPageToken'] ?? null;
    } while ($pageToken);
    return $docs;
}

function fs_query(string $base, string $token, string $collection, string $field, string $before, int $limit): array {
    $url  = str_replace('/documents', '/documents:runQuery', $base);
    $body = json_encode([
        'structuredQuery' => [
            'from'   => [['collectionId' => $collection]],
            'where'  => ['fieldFilter' => [
                'field' => ['fieldPath' => $field],
                'op'    => 'LESS_THAN',
                'value' => ['timestampValue' => $before],
            ]],
            'limit'  => $limit,
        ],
    ]);
    $resp = @file_get_contents($url, false, stream_context_create(['http' => [
        'method'        => 'POST',
        'header'        => "Authorization: Bearer {$token}\r\nContent-Type: application/json\r\n",
        'content'       => $body,
        'timeout'       => 20,
        'ignore_errors' => true,
    ]]));
    if (!$resp) return [];
    return array_filter(json_decode($resp, true) ?: [], fn($row) => isset($row['document']));
}

function fs_delete(string $name, string $token): bool {
    $resp = @file_get_contents("https://firestore.googleapis.com/v1/{$name}", false,
        stream_context_create(['http' => [
            'method'        => 'DELETE',
            'header'        => "Authorization: Bearer {$token}\r\n",
            'timeout'       => 10,
            'ignore_errors' => true,
        ]]));
    $status = ($http_response_header ?? ['HTTP/1.1 000'])[0];
    return strpos($status, '200') !== false || strpos($status, '204') !== false;
}

function fs_exists(string $url, string $token): bool {
    $resp = @file_get_contents($url, false, stream_context_create(['http' => [
        'method'        => 'GET',
        'header'        => "Authorization: Bearer {$token}\r\n",
        'timeout'       => 10,
        'ignore_errors' => true,
    ]]));
    $status = ($http_response_header ?? ['HTTP/1.1 000'])[0];
    return strpos($status, '200') !== false;
}
