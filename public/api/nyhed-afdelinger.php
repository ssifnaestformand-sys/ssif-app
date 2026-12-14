<?php
/**
 * Returnerer de afdelinger brugeren er leder for — bruges til afdeling-vælger i nyheds-formularen.
 *
 * holds-collection har kun afdeling_id (integer), ikke afdeling-navn (string).
 * Endpointet slår afdeling-navne op via afdelinger-collection.
 *
 * GET — Authorization: Bearer <Firebase ID-token>
 * Returnerer: { ok: true, afdelinger: ["Fodbold", "Håndbold", ...] }
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
require_once __DIR__ . '/_auth.php';
set_cors_headers();

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(200); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'GET')     { http_response_code(405); echo json_encode(['error' => 'Kun GET']); exit; }

$auth        = trainer_auth();
$uid         = $auth['uid'];
$email       = $auth['email'];
$conventusId = $auth['conventus_id'];
$fsToken     = $auth['fsToken'];
$projectId   = $auth['projectId'];
$base        = $auth['base'];

// Hent evt. ekstra afdelinger sat af admin — gemt på members/{conventusId} (additivt, standard-adgang bevares)
$memberDoc = fs_get("{$base}/members/{$conventusId}", $fsToken);
$ekstraAfdelinger = [];
if (isset($memberDoc['fields']['nyhedAfdelinger'])) {
    $values = $memberDoc['fields']['nyhedAfdelinger']['arrayValue']['values'] ?? [];
    $ekstraAfdelinger = array_values(array_filter(array_map(fn($v) => $v['stringValue'] ?? '', $values)));
}

$lederHolds = get_leder_holds($email, $conventusId, $projectId, $fsToken);
$afdNavne   = [];
$seenAfdIds = [];

foreach (array_keys($lederHolds) as $holdId) {
    $holdDoc = fs_get("{$base}/holds/{$holdId}", $fsToken);
    if (!$holdDoc) continue;
    $f = $holdDoc['fields'];

    // Primær: slå afdeling_id op i afdelinger-collection (samme navn som i overblikket)
    $afdId = $f['afdeling_id']['integerValue'] ?? $f['afdeling_id']['stringValue'] ?? null;
    if ($afdId && !in_array($afdId, $seenAfdIds, true)) {
        $seenAfdIds[] = $afdId;
        $afdDoc  = fs_get("{$base}/afdelinger/{$afdId}", $fsToken);
        $afdNavn = $afdDoc['fields']['navn']['stringValue'] ?? null;
        if ($afdNavn && !in_array($afdNavn, $afdNavne, true)) {
            $afdNavne[] = $afdNavn;
            continue;
        }
    }

    // Fallback: brug holds.afdeling-streng hvis afdeling_id-opslag ikke lykkedes
    $navn = $f['afdeling']['stringValue'] ?? null;
    if ($navn && !in_array($navn, $afdNavne, true)) {
        $afdNavne[] = $navn;
    }
}

// Flet med ekstra afdelinger sat af admin
foreach ($ekstraAfdelinger as $navn) {
    if (!in_array($navn, $afdNavne, true)) $afdNavne[] = $navn;
}

sort($afdNavne);
echo json_encode(['ok' => true, 'afdelinger' => $afdNavne], JSON_UNESCAPED_UNICODE);
