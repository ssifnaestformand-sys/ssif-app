<?php
/**
 * Engangs-seeder: opretter FAQ-artikler om udlæg i 'support'-samlingen.
 * Kræver admin-rolle. Kald én gang; kalder du den igen oprettes dubletter.
 *
 * POST {} — Authorization: Bearer <admin Firebase ID-token>
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
require_once __DIR__ . '/_auth.php';
set_cors_headers();

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(200); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST')    { http_response_code(405); echo json_encode(['error' => 'Kun POST']); exit; }

$auth      = trainer_auth();
$fsToken   = $auth['fsToken'];
$projectId = $auth['projectId'];

require_role($auth['uid'], $projectId, $fsToken, ['admin']);

$artikler = [
    [
        'question' => 'Hvordan indsender jeg et udlæg?',
        'answer'   => "Åbn appen og vælg \"Udlæg\" fra menuen. Tryk på \"Nyt udlæg\" og udfyld:\n\n• Beløb\n• Beskrivelse (hvad er købt og til hvad)\n• Kontonummer fra klubbens liste\n• Kvittering (tag billede eller upload)\n• Dine bankoplysninger (reg.nr. og kontonummer)\n\nTryk \"Send\" – din afdelingsformand modtager en notifikation og kan godkende.",
        'category' => 'Udlæg',
        'order'    => 1,
    ],
    [
        'question' => 'Hvornår får jeg mine penge udbetalt?',
        'answer'   => "Når din afdelingsformand har godkendt udlægget, opretter appen automatisk en post i SSIF's regnskabssystem (e-conomic). Bogholderen behandler herefter udbetalingen til det kontonummer du har angivet.\n\nTypisk sker det inden for 1–2 uger efter godkendelse. Udlæg over 1.000 kr. kræver desuden godkendelse fra HB-formanden, inden posten oprettes.",
        'category' => 'Udlæg',
        'order'    => 2,
    ],
    [
        'question' => 'Hvad er grænsen for HB-godkendelse?',
        'answer'   => "Udlæg på over 1.000 kr. kræver to godkendelser:\n\n1. Din afdelingsformand\n2. HB-formanden\n\nBeide godkendelser sker i appen. Du kan følge status på dit udlæg under \"Udlæg\" i menuen.",
        'category' => 'Udlæg',
        'order'    => 3,
    ],
    [
        'question' => 'Jeg har tastet forkert kontonummer – hvad gør jeg?',
        'answer'   => "Kontakt din afdelingsformand og bed dem afvise udlægget med en kommentar om fejlen. Når det er afvist, kan du oprette udlægget igen med de korrekte bankoplysninger.\n\nTip: Dine bankoplysninger gemmes til næste gang – sørg for at rette reg.nr. og kontonummer, inden du sender det nye udlæg.",
        'category' => 'Udlæg',
        'order'    => 4,
    ],
    [
        'question' => 'Hvad sker der med min kvittering?',
        'answer'   => "Kvitteringsbilledet gemmes sikkert i appen og er synligt for din afdelingsformand, når de gennemgår dit udlæg. Det er ikke synligt for andre trænere.\n\nHusk altid at vedhæfte kvittering – uden kvittering kan formanden ikke godkende udlægget.",
        'category' => 'Udlæg',
        'order'    => 5,
    ],
];

$oprettet = [];
$fejlede  = [];
$now      = date('Y-m-d\TH:i:s\Z');

foreach ($artikler as $a) {
    $fields = [
        'question'   => ['stringValue'    => $a['question']],
        'answer'     => ['stringValue'    => $a['answer']],
        'category'   => ['stringValue'    => $a['category']],
        'status'     => ['stringValue'    => 'faq'],
        'source'     => ['stringValue'    => 'seed'],
        'authorName' => ['stringValue'    => 'SSIF'],
        'createdAt'  => ['timestampValue' => $now],
        'faqOrder'   => ['integerValue'   => (string)$a['order']],
    ];
    $id = fs_create($projectId, $fsToken, 'support', $fields);
    if ($id) $oprettet[] = $id;
    else     $fejlede[]  = $a['question'];
}

echo json_encode([
    'ok'       => count($fejlede) === 0,
    'oprettet' => count($oprettet),
    'ids'      => $oprettet,
    'fejlede'  => $fejlede,
], JSON_UNESCAPED_UNICODE);
