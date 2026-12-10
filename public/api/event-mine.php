<?php
/**
 * Hent brugerens egne hjemmeside-begivenheder fra Firestore.
 *
 * GET — Authorization: Bearer <Firebase ID-token>
 * Returnerer: { ok: true, events: [{fsId, wpPostId, wpUrl, title, afdeling, dato, slut, createdAt}] }
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
require_once __DIR__ . '/_auth.php';
set_cors_headers();

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(200); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'GET')     { http_response_code(405); echo json_encode(['error' => 'Kun GET']); exit; }

$auth      = trainer_auth();
$uid       = $auth['uid'];
$fsToken   = $auth['fsToken'];
$projectId = $auth['projectId'];

$rows = fs_run_query($projectId, $fsToken, ['structuredQuery' => [
    'from'  => [['collectionId' => 'website_events']],
    'where' => ['fieldFilter' => [
        'field' => ['fieldPath' => 'oprettetAf'],
        'op'    => 'EQUAL',
        'value' => ['stringValue' => $uid],
    ]],
]]);

$events = [];
foreach ($rows as $row) {
    if (!isset($row['document']['fields'])) continue;
    $f    = $row['document']['fields'];
    $fsId = basename($row['document']['name'] ?? '');
    if (!$fsId) continue;
    $events[] = [
        'fsId'      => $fsId,
        'wpPostId'  => (int)($f['wpPostId']['integerValue'] ?? 0),
        'wpUrl'     => $f['wpUrl']['stringValue']     ?? '',
        'title'     => $f['title']['stringValue']     ?? '',
        'afdeling'  => $f['afdeling']['stringValue']  ?? '',
        'dato'      => $f['dato']['stringValue']      ?? '',
        'slut'      => $f['slut']['stringValue']      ?? '',
        'createdAt' => $f['createdAt']['timestampValue'] ?? '',
    ];
}

usort($events, fn($a, $b) => strcmp($b['dato'] ?: $b['createdAt'], $a['dato'] ?: $a['createdAt']));

echo json_encode(['ok' => true, 'events' => $events], JSON_UNESCAPED_UNICODE);
