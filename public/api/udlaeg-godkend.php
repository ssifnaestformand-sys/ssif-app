<?php
/**
 * Godkend et udlæg.
 *
 * POST {
 *   udlaegId:     string,
 *   kontering:    string,  // kontonummer eller '__bogholder__'
 *   konteringNavn:string,
 * }
 *
 * Validerer at godkenderen er formand for den pågældende afdeling (eller HB-formand
 * ved afventer_hb). Sender bogholder-mail med bankoplysninger, sletter udlaeg_bank.
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
require_once __DIR__ . '/_auth.php';
require_once __DIR__ . '/_send_helpers.php';
set_cors_headers();

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(200); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'Kun POST']); exit; }

function generate_approval_pdf(array $lines): string {
    $stream = "BT\n/F1 11 Tf\n18 TL\n50 790 Td\n";
    foreach ($lines as $line) {
        $safe    = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $line);
        $stream .= "({$safe}) Tj\nT*\n";
    }
    $stream .= "ET";
    $slen = strlen($stream);
    $objects = [
        1 => "<</Type /Catalog /Pages 2 0 R>>",
        2 => "<</Type /Pages /Kids [3 0 R] /Count 1>>",
        3 => "<</Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources <</Font <</F1 4 0 R>>>> /Contents 5 0 R>>",
        4 => "<</Type /Font /Subtype /Type1 /BaseFont /Helvetica>>",
        5 => "<</Length {$slen}>>\nstream\n{$stream}\nendstream",
    ];
    $pdf = "%PDF-1.4\n";
    $offsets = [];
    foreach ($objects as $n => $obj) {
        $offsets[$n] = strlen($pdf);
        $pdf .= "{$n} 0 obj\n{$obj}\nendobj\n";
    }
    $xref  = strlen($pdf);
    $count = count($objects) + 1;
    $pdf  .= "xref\n0 {$count}\n";
    $pdf  .= "0000000000 65535 f \n";
    for ($i = 1; $i <= count($objects); $i++) {
        $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
    }
    $pdf .= "trailer\n<</Size {$count} /Root 1 0 R>>\n";
    $pdf .= "startxref\n{$xref}\n%%EOF";
    return $pdf;
}

$auth       = trainer_auth();
$uid        = $auth['uid'];
$email      = $auth['email'];
$allEmails  = $auth['allEmails'];
$displayName = $auth['displayName'] ?: $email;
$fsToken    = $auth['fsToken'];
$projectId  = $auth['projectId'];
$base       = $auth['base'];

$raw          = json_decode(file_get_contents('php://input'), true) ?: [];
$udlaegId     = trim($raw['udlaegId']      ?? '');
$kontering    = trim($raw['kontering']     ?? '');
$konteringNavn= trim($raw['konteringNavn'] ?? '');

if (!$udlaegId)  { http_response_code(400); echo json_encode(['error' => 'udlaegId mangler']); exit; }
if (!$kontering) { http_response_code(400); echo json_encode(['error' => 'Kontering mangler']); exit; }

// ── Hent udlæg og config ──────────────────────────────────────────────────────
$udlaegDoc = fs_get("{$base}/udlaeg/{$udlaegId}", $fsToken);
if (!$udlaegDoc) { http_response_code(404); echo json_encode(['error' => 'Udlæg ikke fundet']); exit; }
$uf = $udlaegDoc['fields'];

$configDoc  = fs_get("{$base}/settings/udlaeg_config", $fsToken);
$config     = $configDoc['fields'] ?? [];
$afdelinger = json_decode($config['afdelinger']['stringValue'] ?? '{}', true) ?: [];
$hbEmail    = $config['hb_formand_email']['stringValue'] ?? '';
$bogholderEmail = $config['bogholder_email']['stringValue'] ?? '';
$godkGraense = (int)($config['godkendelse_graense']['integerValue'] ?? 100000);

$afdeling            = $uf['afdeling']['stringValue']      ?? '';
$status              = $uf['status']['stringValue']        ?? '';
$formandEmail        = strtolower($afdelinger[$afdeling]['formand_email'] ?? '');
$hbEmail             = strtolower($hbEmail);
$godkenderEmailOverride = strtolower(trim($uf['godkenderEmail']['stringValue'] ?? ''));

// ── Autorisationstjek ─────────────────────────────────────────────────────────
// godkenderEmail-feltet (sat af admin via videresend) har forrang frem for
// afdelingens konfigurerede formand_email.
$erTildelteGodkender = $godkenderEmailOverride && in_array($godkenderEmailOverride, $allEmails, true);
$erFormand = in_array($formandEmail, $allEmails, true) || $erTildelteGodkender;
$erHB      = in_array($hbEmail,      $allEmails, true) || $erTildelteGodkender;

$maaGodkende = ($status === 'afventer_formand' && $erFormand)
            || ($status === 'afventer_hb'      && $erHB);

if (!$maaGodkende) {
    http_response_code(403);
    echo json_encode(['error' => 'Du har ikke ret til at godkende dette udlæg']);
    exit;
}

$belob = (float)($uf['belob']['doubleValue'] ?? $uf['belob']['integerValue'] ?? 0);
$now   = date('Y-m-d\TH:i:s\Z');

// ── Afgør nyt status ──────────────────────────────────────────────────────────
if ($status === 'afventer_formand' && $belob > $godkGraense && $hbEmail) {
    // Over grænsen → videre til HB-formand
    $nytStatus = 'afventer_hb';
    $doSendBogholder = false;
} else {
    $nytStatus = 'godkendt';
    $doSendBogholder = true;
}

// ── Opdatér udlæg i Firestore ────────────────────────────────────────────────
$updateFields = [
    'status'        => ['stringValue'    => $nytStatus],
    'kontering'     => ['stringValue'    => $kontering],
    'konteringNavn' => ['stringValue'    => $konteringNavn],
    'godkendtAf'    => ['stringValue'    => $displayName],
    'godkendtAt'    => ['timestampValue' => $now],
];
$updateMask = implode('&', array_map(fn($k) => 'updateMask.fieldPaths=' . urlencode($k), array_keys($updateFields)));
@file_get_contents("{$base}/udlaeg/{$udlaegId}?{$updateMask}", false, stream_context_create(['http' => [
    'method'        => 'PATCH',
    'header'        => "Authorization: Bearer {$fsToken}\r\nContent-Type: application/json\r\n",
    'content'       => json_encode(['fields' => $updateFields]),
    'timeout'       => 10,
    'ignore_errors' => true,
]]));

if ($nytStatus === 'afventer_hb' && $hbEmail) {
    // Send notifikation til HB-formand
    $mailData = [
        'afsenderNavn' => $uf['afsenderNavn']['stringValue'] ?? '',
        'afdeling'     => $afdeling,
        'belob'        => $belob,
        'beskrivelse'  => $uf['beskrivelse']['stringValue']  ?? '',
        'kvitteringUrl'=> $uf['kvitteringUrl']['stringValue']?? '',
    ];
    smtp_send_html($hbEmail, 'Udlæg over beløbsgrænse afventer HB-godkendelse — ' . $afdeling, byg_udlaeg_notif_html($mailData));
    echo json_encode(['ok' => true, 'status' => 'afventer_hb'], JSON_UNESCAPED_UNICODE);
    exit;
}

// ── Endelig godkendelse: hent bankoplysninger og send til bogholder ───────────
$bankDoc = fs_get("https://firestore.googleapis.com/v1/projects/{$projectId}/databases/(default)/documents/udlaeg_bank/{$udlaegId}", $fsToken);
$bankF   = $bankDoc['fields'] ?? [];
$regNr   = $bankF['regNr']['stringValue']   ?? '';
$kontoNr = $bankF['kontoNr']['stringValue']  ?? '';

if ($bogholderEmail && $doSendBogholder) {
    $bData = [
        'afsenderNavn'  => $uf['afsenderNavn']['stringValue']  ?? '',
        'afsenderEmail' => $uf['afsenderEmail']['stringValue'] ?? '',
        'afdeling'      => $afdeling,
        'belob'         => $belob,
        'beskrivelse'   => $uf['beskrivelse']['stringValue']   ?? '',
        'kontering'     => $kontering === '__bogholder__' ? '' : $kontering,
        'konteringNavn' => $kontering === '__bogholder__' ? '' : $konteringNavn,
        'kvitteringUrl' => $uf['kvitteringUrl']['stringValue'] ?? '',
        'regNr'         => $regNr,
        'kontoNr'       => $kontoNr,
        'indsendt'      => substr($uf['indsendt']['timestampValue'] ?? '', 0, 10),
    ];
    smtp_send_html($bogholderEmail, 'Udlæg klar til bogføring — ' . $afdeling, byg_udlaeg_bogholder_html($bData));
}

// ── Send bekræftelsesmail til afsender ────────────────────────────────────────
$afsenderEmail = $uf['afsenderEmail']['stringValue'] ?? '';
if ($afsenderEmail) {
    $gData = [
        'afdeling'    => $afdeling,
        'belob'       => $belob,
        'beskrivelse' => $uf['beskrivelse']['stringValue'] ?? '',
    ];
    smtp_send_html($afsenderEmail, 'Dit udlæg er godkendt', byg_udlaeg_godkendt_html($gData));
}

// ── Slet bankoplysninger (bankdokument slettes nu permanent) ──────────────────
@file_get_contents("https://firestore.googleapis.com/v1/projects/{$projectId}/databases/(default)/documents/udlaeg_bank/{$udlaegId}", false,
    stream_context_create(['http' => [
        'method'        => 'DELETE',
        'header'        => "Authorization: Bearer {$fsToken}\r\n",
        'timeout'       => 5,
        'ignore_errors' => true,
    ]]));

// ── e-conomic (feature-gated) ─────────────────────────────────────────────────
$econAppToken = getenv('ECONOMIC_APP_SECRET_TOKEN') ?: '';
$econAgrToken = getenv('ECONOMIC_AGREEMENT_GRANT_TOKEN') ?: '';
$econMode     = $config['economic_mode']['stringValue'] ?? 'kladde';
$econResult   = null;
$econRaw      = '';

if ($econAppToken && $econAgrToken && $kontering) {
    $journalNr = (int)($config['economic_journal_nr']['integerValue'] ?? 1);
    $today     = substr($now, 0, 10);

    if ($econMode === 'leverandorfaktura') {
        // ── Trin 2: Bilagsnummer-tæller ───────────────────────────────────────
        // Feltet SKAL eksistere og være > 0 — intet stille fallback, da det kan
        // give duplikerede bilagsnumre i e-conomic.
        $lastNr = isset($config['economic_last_voucher_nr']['integerValue'])
            ? (int)$config['economic_last_voucher_nr']['integerValue']
            : 0;
        if ($lastNr < 800000) {
            http_response_code(500);
            echo json_encode(['error' => 'e-conomic bilagsnummer-tæller er ikke initialiseret korrekt i konfigurationen (skal være ≥ 800000). Ret det i backoffice.']);
            exit;
        }
        $nextNr = $lastNr + 1;
        @file_get_contents("{$base}/settings/udlaeg_config?updateMask.fieldPaths=economic_last_voucher_nr", false,
            stream_context_create(['http' => [
                'method'        => 'PATCH',
                'header'        => "Authorization: Bearer {$fsToken}\r\nContent-Type: application/json\r\n",
                'content'       => json_encode(['fields' => ['economic_last_voucher_nr' => ['integerValue' => (string)$nextNr]]]),
                'timeout'       => 5,
                'ignore_errors' => true,
            ]]));

        // ── Trin 3: Download kvittering (rå bytes til multipart upload bagefter) ─
        $kvitUrl   = $uf['kvitteringUrl']['stringValue'] ?? '';
        $fileBytes = null;
        $fileMime  = null;
        if ($kvitUrl) {
            $fb = @file_get_contents($kvitUrl, false, stream_context_create(['http' => ['timeout' => 15, 'ignore_errors' => true]]));
            if ($fb) {
                $ext      = strtolower(pathinfo(parse_url($kvitUrl, PHP_URL_PATH), PATHINFO_EXTENSION));
                $fileMime = match($ext) { 'pdf' => 'application/pdf', 'png' => 'image/png', 'gif' => 'image/gif', default => 'image/jpeg' };
                $fileBytes = $fb;
            }
        }

        // ── Trin 4: REST API-kald (leverandørfaktura via entries.supplierInvoices) ──
        $afdData    = $afdelinger[$afdeling] ?? [];
        $econAfdNr  = $afdData['econAfdelingNr'] ?? '';
        $creditorNr = (int)($config['economic_creditor_nr']['integerValue'] ?? 0);
        $dueDate    = date('Y-m-d', strtotime($today . ' +14 days'));
        $tekst      = substr($uf['kommentar']['stringValue'] ?? $uf['beskrivelse']['stringValue'] ?? '', 0, 250);

        $entry = [
            'date'                  => $today,
            'dueDate'               => $dueDate,
            'amount'                => -abs($belob),
            'currency'              => ['code' => 'DKK'],
            'text'                  => $tekst,
            'supplierInvoiceNumber' => substr($uf['afsenderNavn']['stringValue'] ?? '', 0, 30),
        ];
        if ($kontering !== '__bogholder__') {
            $entry['contraAccount'] = ['accountNumber' => (int)$kontering];
        }
        if ($creditorNr) $entry['supplier']                 = ['supplierNumber' => $creditorNr];
        if ($econAfdNr)  $entry['departmentalDistribution'] = ['departmentalDistributionNumber' => (int)$econAfdNr];
        if ($regNr && $kontoNr) {
            $entry['paymentDetails'] = [
                'accountNo'   => str_pad(preg_replace('/\D/', '', $regNr), 4, '0', STR_PAD_LEFT) . str_pad(preg_replace('/\D/', '', $kontoNr), 10, '0', STR_PAD_LEFT),
                'message'     => 'SSIF Udlaeg',
                'paymentType' => ['paymentTypeNumber' => 7],
            ];
        }

        $payload = [
            'accountingYear' => ['year' => date('Y')],
            'journal'        => ['journalNumber' => $journalNr],
            'voucherNumber'  => $nextNr,
            'entries'        => ['supplierInvoices' => [$entry]],
        ];

        $econHttpHeaders = [];
        $econPhpErr      = null;
        $maxForsøg       = 5;
        for ($forsøg = 0; $forsøg < $maxForsøg; $forsøg++) {
            $payload['voucherNumber'] = $nextNr;
            $econRaw = @file_get_contents("https://restapi.e-conomic.com/journals/{$journalNr}/vouchers", false,
                stream_context_create(['http' => [
                    'method'        => 'POST',
                    'header'        => "X-AppSecretToken: {$econAppToken}\r\nX-AgreementGrantToken: {$econAgrToken}\r\nContent-Type: application/json\r\n",
                    'content'       => json_encode($payload),
                    'timeout'       => 20,
                    'ignore_errors' => true,
                ]]));
            $econHttpHeaders = $http_response_header ?? [];
            $econPhpErr      = error_get_last()['message'] ?? null;
            $econResult      = $econRaw ? json_decode($econRaw, true) : null;
            // E06010 = bilagsnummer allerede i brug i e-conomic → prøv næste nummer
            if (($econResult['errorCode'] ?? '') === 'E06010') {
                $nextNr++;
                @file_get_contents("{$base}/settings/udlaeg_config?updateMask.fieldPaths=economic_last_voucher_nr", false,
                    stream_context_create(['http' => [
                        'method'        => 'PATCH',
                        'header'        => "Authorization: Bearer {$fsToken}\r\nContent-Type: application/json\r\n",
                        'content'       => json_encode(['fields' => ['economic_last_voucher_nr' => ['integerValue' => (string)$nextNr]]]),
                        'timeout'       => 5,
                        'ignore_errors' => true,
                    ]]));
                continue;
            }
            break;
        }
    } else {
        // ── Kladde (finansbilag via legacy REST API) ──────────────────────────
        $econRaw = @file_get_contents("https://restapi.e-conomic.com/journals/{$journalNr}/vouchers", false,
            stream_context_create(['http' => [
                'method'        => 'POST',
                'header'        => "X-AppSecretToken: {$econAppToken}\r\nX-AgreementGrantToken: {$econAgrToken}\r\nContent-Type: application/json\r\n",
                'content'       => json_encode([
                    'accountingYear'  => ['year' => date('Y', strtotime($today))],
                    'date'            => $today,
                    'entries'         => ['financeVouchers' => [[
                        'date'          => $today,
                        'text'          => substr($uf['beskrivelse']['stringValue'] ?? '', 0, 250),
                        'amount'        => $belob,
                        'account'       => ['accountNumber' => (int)$kontering],
                        'contraAccount' => ['accountNumber' => (int)($config['economic_contra_account']['integerValue'] ?? 6610)],
                    ]]],
                ]),
                'timeout'       => 15,
                'ignore_errors' => true,
            ]]));
    }

    // Kladde-gren: $econResult ikke sat endnu — dekod her. Leverandorfaktura-gren: sat i retry-loop ovenfor.
    if ($econRaw && $econResult === null) $econResult = json_decode($econRaw, true);
}

// ── Gem e-conomic-svar i Firestore ────────────────────────────────────────────
$econStatus    = 'skipped';
$econSvarStr   = '';
$econVoucherId = null;
if ($econAppToken && $econAgrToken && $kontering) {
    $econIsError = isset($econResult['message']) || isset($econResult['httpStatusCode']) || isset($econResult['errorCode']);
    if ($econResult && !$econIsError) {
        $econStatus    = 'posted';
        $econVoucherId = $econResult['voucherNumber'] ?? null;
        $econSvarStr   = substr(json_encode($econResult, JSON_UNESCAPED_UNICODE), 0, 800);

        // ── Vedhæft kvittering som multipart upload til bilaget ───────────────
        if ($econMode === 'leverandorfaktura' && $fileBytes && $fileMime) {
            $econYear = $econResult['accountingYear']['year'] ?? date('Y');
            $econVnr  = $econResult['entries']['supplierInvoices'][0]['voucher']['voucherNumber']
                        ?? ($econVoucherId ?? $nextNr);
            $boundary = '----EconBoundary' . uniqid();
            $fileExt  = match($fileMime) { 'application/pdf' => 'pdf', 'image/png' => 'png', 'image/gif' => 'gif', default => 'jpg' };
            $mpBody   = "--{$boundary}\r\n"
                      . "Content-Disposition: form-data; name=\"\"; filename=\"kvittering.{$fileExt}\"\r\n"
                      . "Content-Type: {$fileMime}\r\n\r\n"
                      . $fileBytes . "\r\n"
                      . "--{$boundary}--\r\n";
            @file_get_contents(
                "https://restapi.e-conomic.com/journals/{$journalNr}/vouchers/{$econYear}-{$econVnr}/attachment/file",
                false,
                stream_context_create(['http' => [
                    'method'        => 'POST',
                    'header'        => "X-AppSecretToken: {$econAppToken}\r\n"
                                     . "X-AgreementGrantToken: {$econAgrToken}\r\n"
                                     . "Content-Type: multipart/form-data; boundary={$boundary}\r\n",
                    'content'       => $mpBody,
                    'timeout'       => 20,
                    'ignore_errors' => true,
                ]])
            );

            // ── Godkendelsesdokument (PATCH — tilføjer side til eksisterende attachment) ─
            $pdfLines    = [
                'Godkendelse af udlaeg',
                '',
                'Beskrivelse:  ' . substr($uf['beskrivelse']['stringValue'] ?? '', 0, 80),
                'Belob:        ' . number_format($belob, 2, ',', '.') . ' DKK',
                '',
                'Indsender:    ' . ($uf['afsenderNavn']['stringValue'] ?? ''),
                'Reg+konto:    ' . ($regNr ? "{$regNr}-{$kontoNr}" : 'ikke opgivet'),
                'Godkendt af:  ' . $displayName,
                'Email:        ' . $email,
                'Tidspunkt:    ' . substr($now, 0, 19) . ' UTC',
                '',
                'Automatisk genereret af SSIF-traenervaerktoejet.',
            ];
            $approvalPdf = generate_approval_pdf($pdfLines);
            $boundary2   = '----EconBoundary' . uniqid();
            $mpBody2     = "--{$boundary2}\r\n"
                         . "Content-Disposition: form-data; name=\"\"; filename=\"godkendelse.pdf\"\r\n"
                         . "Content-Type: application/pdf\r\n\r\n"
                         . $approvalPdf . "\r\n"
                         . "--{$boundary2}--\r\n";
            @file_get_contents(
                "https://restapi.e-conomic.com/journals/{$journalNr}/vouchers/{$econYear}-{$econVnr}/attachment/file",
                false,
                stream_context_create(['http' => [
                    'method'        => 'PATCH',
                    'header'        => "X-AppSecretToken: {$econAppToken}\r\n"
                                     . "X-AgreementGrantToken: {$econAgrToken}\r\n"
                                     . "Content-Type: multipart/form-data; boundary={$boundary2}\r\n",
                    'content'       => $mpBody2,
                    'timeout'       => 20,
                    'ignore_errors' => true,
                ]])
            );
        }
    } else {
        $econStatus = 'error';
        if ($econResult) {
            $errData = $econResult;
        } elseif ($econRaw) {
            $errData = ['raw' => substr($econRaw, 0, 400)];
        } else {
            $errData = [
                'connection_failed' => true,
                'php_error'   => $econPhpErr ?? null,
                'http_status' => ($econHttpHeaders[0] ?? null),
                'journalNr'   => $journalNr ?? null,
            ];
        }
        $econSvarStr = substr(json_encode($errData, JSON_UNESCAPED_UNICODE), 0, 1200);
    }
}
$econFields = ['econStatus' => ['stringValue' => $econStatus]];
if ($econSvarStr)   $econFields['econSvar']     = ['stringValue'  => $econSvarStr];
if ($econVoucherId) $econFields['econVoucherId'] = ['integerValue' => (string)$econVoucherId];
$econMask = implode('&', array_map(fn($k) => 'updateMask.fieldPaths=' . urlencode($k), array_keys($econFields)));
@file_get_contents("{$base}/udlaeg/{$udlaegId}?{$econMask}", false, stream_context_create(['http' => [
    'method'        => 'PATCH',
    'header'        => "Authorization: Bearer {$fsToken}\r\nContent-Type: application/json\r\n",
    'content'       => json_encode(['fields' => $econFields]),
    'timeout'       => 5,
    'ignore_errors' => true,
]]));

echo json_encode([
    'ok'          => true,
    'status'      => 'godkendt',
    'economic'    => $econStatus,
    'econForsøg'  => $forsøg ?? null,
], JSON_UNESCAPED_UNICODE);
