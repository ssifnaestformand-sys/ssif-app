<?php
/**
 * Send besked til alle i en afdeling eller kun trænerne.
 *
 * POST {
 *   afdeling:     string,              // afdelingsnavn
 *   modtagertype: "alle"|"traenere",
 *   kanal:        "mail"|"sms"|"begge",
 *   emne:         string,              // e-mailens emne (valgfrit ved kun SMS)
 *   besked:       string
 * }
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
require_once __DIR__ . '/_auth.php';
require_once __DIR__ . '/_send_helpers.php';
set_cors_headers();

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(200); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST')    { http_response_code(405); echo json_encode(['error' => 'Kun POST']); exit; }

$auth        = trainer_auth();
$allEmails   = $auth['allEmails'];
$displayName = $auth['displayName'] ?: $auth['email'];
$uid         = $auth['uid'];
$fsToken     = $auth['fsToken'];
$projectId   = $auth['projectId'];
$base        = $auth['base'];

$raw          = json_decode(file_get_contents('php://input'), true) ?: [];
$afdeling     = trim($raw['afdeling']     ?? '');
$modtagertype = trim($raw['modtagertype'] ?? '');
$kanal        = trim($raw['kanal']        ?? '');
$emne         = trim($raw['emne']         ?? '');
$besked       = trim($raw['besked']       ?? '');

if (!$afdeling)                                           { http_response_code(400); echo json_encode(['error' => 'afdeling mangler']);     exit; }
if (!in_array($modtagertype, ['alle', 'traenere'], true)) { http_response_code(400); echo json_encode(['error' => 'ugyldig modtagertype']); exit; }
if (!in_array($kanal, ['mail', 'sms', 'begge'], true))   { http_response_code(400); echo json_encode(['error' => 'ugyldig kanal']);        exit; }
if (!$besked)                                             { http_response_code(400); echo json_encode(['error' => 'besked mangler']);                   exit; }
if (mb_strlen($besked, 'UTF-8') > 1000)                  { http_response_code(400); echo json_encode(['error' => 'Besked må max være 1000 tegn']);      exit; }
if (mb_strlen($emne, 'UTF-8') > 200)                     { http_response_code(400); echo json_encode(['error' => 'Emne må max være 200 tegn']);          exit; }
if (($kanal === 'mail' || $kanal === 'begge') && !$emne) { http_response_code(400); echo json_encode(['error' => 'emne mangler']);                       exit; }

// ── Autorisationstjek ────────────────────────────────────────────────────────
$configDoc  = fs_get("{$base}/settings/udlaeg_config", $fsToken);
$config     = $configDoc['fields'] ?? [];
$afdelinger = json_decode($config['afdelinger']['stringValue'] ?? '{}', true) ?: [];
$hbEmail    = strtolower($config['hb_formand_email']['stringValue'] ?? '');

$erHB       = $hbEmail && in_array($hbEmail, $allEmails, true);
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
if (!$erHB && $formandFor !== $afdeling) {
    http_response_code(403);
    echo json_encode(['error' => 'Du er ikke formand for denne afdeling']);
    exit;
}

// ── Hent modtagere ────────────────────────────────────────────────────────────
$modtagere = hent_afdeling_modtagere($afdeling, $modtagertype, $projectId, $fsToken, $base);
if (!$modtagere) {
    echo json_encode(['ok' => true, 'sendt_mail' => 0, 'sendt_sms' => 0, 'fejlet' => 0, 'info' => 'Ingen modtagere fundet'], JSON_UNESCAPED_UNICODE);
    exit;
}

// ── Send ──────────────────────────────────────────────────────────────────────
$sendMail = in_array($kanal, ['mail', 'begge'], true);
$sendSms  = in_array($kanal, ['sms', 'begge'], true);
$smsKey   = getenv('SMS_API_KEY') ?: '';

$sentMail = 0;
$sentSms  = 0;
$fejlet   = 0;

$mailHtml  = byg_afdeling_mail_html($displayName, $afdeling, $besked);
$smsSender = afdeling_sms_sender($afdeling);

foreach ($modtagere as $m) {
    $email = $m['email'] ?? '';
    $mobil = $m['mobil'] ?? '';
    $navn  = $m['name']  ?? '';

    // ── E-mail ────────────────────────────────────────────────────────────────
    if ($sendMail && $email) {
        $ok = smtp_send_html($email, $emne, $mailHtml, $displayName);
        if ($ok) $sentMail++;
        else     $fejlet++;
    }

    // ── SMS ───────────────────────────────────────────────────────────────────
    if ($sendSms && $mobil && $smsKey) {
        $msisdn = msisdn_fra_e164($mobil);
        if ($msisdn) {
            $gwResp = @file_get_contents('https://gatewayapi.com/rest/mtsms', false, stream_context_create(['http' => [
                'method'        => 'POST',
                'header'        => "Authorization: Token {$smsKey}\r\nContent-Type: application/json\r\n",
                'content'       => json_encode([
                    'sender'     => $smsSender,
                    'message'    => $besked,
                    'recipients' => [['msisdn' => $msisdn]],
                ]),
                'timeout'       => 10,
                'ignore_errors' => true,
            ]]));
            $gwData = json_decode($gwResp ?: '{}', true) ?: [];
            if (isset($gwData['ids']) && !isset($gwData['code'])) $sentSms++;
            else $fejlet++;
        }
    }
}

// ── Log i kommunikation_logs ──────────────────────────────────────────────────
$now = date('Y-m-d\TH:i:s\Z');
@file_get_contents("{$base}/kommunikation_logs", false, stream_context_create(['http' => [
    'method'        => 'POST',
    'header'        => "Authorization: Bearer {$fsToken}\r\nContent-Type: application/json\r\n",
    'content'       => json_encode(['fields' => [
        'sentAt'          => ['timestampValue' => $now],
        'type'            => ['stringValue'    => 'afdeling_udsendelse'],
        'afdeling'        => ['stringValue'    => $afdeling],
        'modtagertype'    => ['stringValue'    => $modtagertype],
        'kanal'           => ['stringValue'    => $kanal],
        'antal_modtagere' => ['integerValue'   => (string)count($modtagere)],
        'sendt_mail'      => ['integerValue'   => (string)$sentMail],
        'sendt_sms'       => ['integerValue'   => (string)$sentSms],
        'fejlet'          => ['integerValue'   => (string)$fejlet],
        'afsender'        => ['stringValue'    => $displayName],
        'afsenderUid'     => ['stringValue'    => $uid],
    ]]),
    'timeout'       => 10,
    'ignore_errors' => true,
]]));

echo json_encode([
    'ok'         => true,
    'sendt_mail' => $sentMail,
    'sendt_sms'  => $sentSms,
    'fejlet'     => $fejlet,
], JSON_UNESCAPED_UNICODE);

// ── Hjælpefunktioner ──────────────────────────────────────────────────────────

function afdeling_sms_sender(string $afdeling): string {
    // SMS afsender-ID: max 11 tegn, kun A-Z 0-9 og mellemrum
    $navn = mb_strtoupper($afdeling, 'UTF-8');
    $navn = strtr($navn, ['Æ' => 'E', 'Ø' => 'O', 'Å' => 'A', 'æ' => 'E', 'ø' => 'O', 'å' => 'A']);
    $navn = preg_replace('/[^A-Z0-9 ]/', ' ', $navn);
    $navn = trim((string)preg_replace('/\s+/', ' ', $navn));
    // "SSIF " = 5 tegn → 6 tegn til afdelingsnavnet
    $suffix = rtrim(substr($navn, 0, 6));
    return $suffix ? 'SSIF ' . $suffix : 'SSIF';
}

function msisdn_fra_e164(string $e164): ?int {
    $digits = preg_replace('/\D/', '', $e164);
    if (!$digits) return null;
    $v = (int)$digits;
    $len = strlen((string)$v);
    return ($len >= 7 && $len <= 15) ? $v : null;
}

function byg_afdeling_mail_html(string $afsender, string $afdeling, string $besked): string {
    $afsEnc = htmlspecialchars($afsender);
    $afdEnc = htmlspecialchars($afdeling);
    $bskEnc = nl2br(htmlspecialchars($besked));
    return <<<HTML
<!DOCTYPE html>
<html lang="da">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>
<body style="margin:0;padding:0;background:#f4f6f4;font-family:system-ui,-apple-system,sans-serif">
<table width="100%" cellpadding="0" cellspacing="0">
<tr><td align="center" style="padding:24px 16px">
<table width="100%" style="max-width:480px;background:#fff;border-radius:12px;overflow:hidden;box-shadow:0 1px 6px rgba(0,0,0,.08)">
  <tr><td style="background:#1a5c2a;padding:18px 24px">
    <p style="margin:0;color:#fff;font-size:18px;font-weight:800">&#127942; SSIF &mdash; {$afsEnc}</p>
    <p style="margin:4px 0 0;color:rgba(255,255,255,.85);font-size:13px;font-weight:600">{$afdEnc}</p>
  </td></tr>
  <tr><td style="padding:24px">
    <p style="margin:0 0 16px;font-size:15px;color:#1a1a1a;line-height:1.65">{$bskEnc}</p>
    <p style="margin:20px 0 0;font-size:12px;color:#aaa;text-align:center">Venlig hilsen &middot; Sejs-Svejb&aelig;k IF</p>
  </td></tr>
</table>
</td></tr>
</table>
</body></html>
HTML;
}

function hent_afdeling_modtagere(string $afdeling, string $modtagertype, string $projectId, string $fsToken, string $base): array {
    $afdelingDoc = find_afdeling_doc($afdeling, $projectId, $fsToken);
    if (!$afdelingDoc) return [];
    $conventusAfdId = $afdelingDoc['id'] ?? '';
    if (!$conventusAfdId) return [];

    $holdIds = find_hold_ids_for_afdeling($conventusAfdId, $projectId, $fsToken);
    if (!$holdIds) return [];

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
