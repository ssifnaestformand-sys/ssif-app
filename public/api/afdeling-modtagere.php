<?php
/**
 * Forhåndsvis modtagere for en afdelingsudsendelse (uden at sende).
 *
 * POST {
 *   afdeling:     string,   // afdelingsnavn (nøgle i udlaeg_config.afdelinger)
 *   modtagertype: "alle"|"traenere"
 * }
 *
 * Response {
 *   antal_mail: int,
 *   antal_sms:  int,
 *   preview:    string[]   // første 5 "Navn <email>"
 * }
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
require_once __DIR__ . '/_auth.php';
set_cors_headers();

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(200); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST')    { http_response_code(405); echo json_encode(['error' => 'Kun POST']); exit; }

$auth      = trainer_auth();
$allEmails = $auth['allEmails'];
$fsToken   = $auth['fsToken'];
$projectId = $auth['projectId'];
$base      = $auth['base'];

$raw          = json_decode(file_get_contents('php://input'), true) ?: [];
$afdeling     = trim($raw['afdeling']     ?? '');
$modtagertype = trim($raw['modtagertype'] ?? '');

if (!$afdeling)                                           { http_response_code(400); echo json_encode(['error' => 'afdeling mangler']);     exit; }
if (!in_array($modtagertype, ['alle', 'traenere'], true)) { http_response_code(400); echo json_encode(['error' => 'ugyldig modtagertype']); exit; }

// ── Autorisationstjek ────────────────────────────────────────────────────────
$configDoc  = fs_get("{$base}/settings/udlaeg_config", $fsToken);
$config     = $configDoc['fields'] ?? [];
$afdelinger = json_decode($config['afdelinger']['stringValue'] ?? '{}', true) ?: [];
$hbEmail    = strtolower($config['hb_formand_email']['stringValue'] ?? '');

$erHB      = $hbEmail && in_array($hbEmail, $allEmails, true);
$formandFor = '';
foreach ($afdelinger as $navn => $data) {
    $fe = strtolower($data['formand_email'] ?? '');
    if ($fe && in_array($fe, $allEmails, true)) { $formandFor = $navn; break; }
}

if (!$erHB && !$formandFor) {
    http_response_code(403);
    echo json_encode(['error' => 'Du er ikke afdelingsformand for nogen afdeling']);
    exit;
}

// HB-formanden kan sende til alle afdelinger
if (!$erHB && $formandFor !== $afdeling) {
    http_response_code(403);
    echo json_encode(['error' => 'Du er ikke formand for denne afdeling']);
    exit;
}

// ── Hent modtagere ────────────────────────────────────────────────────────────
$modtagere = hent_afdeling_modtagere($afdeling, $modtagertype, $projectId, $fsToken, $base);

$antalMail = 0;
$antalSms  = 0;
$preview   = [];

foreach ($modtagere as $m) {
    $email = $m['email'] ?? '';
    $mobil = $m['mobil'] ?? '';
    if ($email) $antalMail++;
    if ($mobil) $antalSms++;
    if (count($preview) < 5 && $email) {
        $preview[] = ($m['name'] ?? '') . ' <' . $email . '>';
    }
}

echo json_encode([
    'ok'        => true,
    'antal_mail' => $antalMail,
    'antal_sms'  => $antalSms,
    'preview'    => $preview,
], JSON_UNESCAPED_UNICODE);

// ── Hjælpefunktioner ──────────────────────────────────────────────────────────

function hent_afdeling_modtagere(string $afdeling, string $modtagertype, string $projectId, string $fsToken, string $base): array {
    // 1. Find Conventus numerisk afd-ID fra afdelinger-samlingen
    $afdelingDoc = find_afdeling_doc($afdeling, $projectId, $fsToken);
    if (!$afdelingDoc) return [];
    $conventusAfdId = $afdelingDoc['id'] ?? '';
    if (!$conventusAfdId) return [];

    // 2. Find alle holds i afdelingen
    $holdIds = find_hold_ids_for_afdeling($conventusAfdId, $projectId, $fsToken);
    if (!$holdIds) return [];

    // 3. Hent members via Firestore-query (batch hvis >10 holds)
    $members = [];
    $seen    = [];
    $field   = $modtagertype === 'traenere' ? 'lederHolds' : 'holdIds';
    // lederHolds gemmer int (conventus_id som integerValue), holdIds gemmer strings
    $toFsVal = $field === 'lederHolds'
        ? fn($id) => ['integerValue' => (string)(int)$id]
        : fn($id) => ['stringValue'  => (string)$id];

    foreach (array_chunk($holdIds, 10) as $batch) {
        $rows = fs_run_query($projectId, $fsToken, ['structuredQuery' => [
            'from'  => [['collectionId' => 'members']],
            'where' => ['fieldFilter' => [
                'field' => ['fieldPath' => $field],
                'op'    => 'ARRAY_CONTAINS_ANY',
                'value' => ['arrayValue' => ['values' => array_map($toFsVal, $batch)]],
            ]],
        ]]);
        foreach ($rows as $row) {
            if (!isset($row['document']['fields'])) continue;
            $docId = basename($row['document']['name'] ?? '');
            if (!$docId || isset($seen[$docId])) continue;
            $seen[$docId] = true;
            $f = $row['document']['fields'];
            $email = $f['allEmails']['arrayValue']['values'][0]['stringValue'] ?? '';
            $mobil = $f['mobil']['stringValue'] ?? '';
            if (!$email && !$mobil) continue;
            $members[] = [
                'name'  => $f['name']['stringValue'] ?? '',
                'email' => $email,
                'mobil' => $mobil,
            ];
        }
    }
    return $members;
}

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
        // id gemmes som integerValue fordi PHP konverterer numeriske array-nøgler til int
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
            // afdeling_id gemmes som integerValue (PHP numeric key → int via to_fs)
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
