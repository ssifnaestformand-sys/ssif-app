<?php
/**
 * Midlertidig: hent rå JSON for ét bilag fra e-conomic (kun admin).
 * Bruges til at inspicere den korrekte feltstruktur fra et manuelt oprettet bilag.
 * SLET dette endpoint når feltmapping er verificeret.
 *
 * POST { journalNr: int, voucherNr: int, year: int }
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
require_once __DIR__ . '/_auth.php';
set_cors_headers();

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(200); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST')    { http_response_code(405); echo json_encode(['error' => 'Kun POST']); exit; }

$auth    = trainer_auth();
$userDoc = fs_get("{$auth['base']}/users/{$auth['uid']}", $auth['fsToken']);
$isAdmin = ($userDoc['fields']['isAdmin']['booleanValue'] ?? false)
        || ($userDoc['fields']['role']['stringValue'] ?? '') === 'admin';
if (!$isAdmin) { http_response_code(403); echo json_encode(['error' => 'Kun admin']); exit; }

$econAppToken = getenv('ECONOMIC_APP_SECRET_TOKEN') ?: '';
$econAgrToken = getenv('ECONOMIC_AGREEMENT_GRANT_TOKEN') ?: '';

if (!$econAppToken || !$econAgrToken) {
    http_response_code(503);
    echo json_encode(['error' => 'e-conomic API-nøgler mangler']);
    exit;
}

$raw       = json_decode(file_get_contents('php://input'), true) ?: [];
$journalNr = (int)($raw['journalNr'] ?? 1);
$voucherNr = (int)($raw['voucherNr'] ?? 0);
$year      = (int)($raw['year']      ?? date('Y'));

if (!$voucherNr) {
    http_response_code(400);
    echo json_encode(['error' => 'voucherNr mangler']);
    exit;
}

$resp = @file_get_contents(
    "https://restapi.e-conomic.com/journals/{$journalNr}/vouchers/{$year}-{$voucherNr}",
    false,
    stream_context_create(['http' => [
        'method'        => 'GET',
        'header'        => "X-AppSecretToken: {$econAppToken}\r\nX-AgreementGrantToken: {$econAgrToken}\r\n",
        'timeout'       => 10,
        'ignore_errors' => true,
    ]])
);

echo $resp ?: json_encode(['error' => 'Ingen svar fra e-conomic']);
