<?php
// Prova funcional de KosPosicioAction (/kosPosició) amb dobles, sense BD
// ni Telegram.
// S'executa des de l'arrel del projecte: php tests/kosPosicioActionTest.php

include './vendor/autoload.php';

require_once("config/connection.php");
require_once("models/player.php");
require_once("models/team.php");
require_once("models/action.php");
require_once("actions/KosPosicioAction.php");

use TelegramBot\Api\BotApi;

class FakeBot extends BotApi
{
    public array $sent = [];

    public function __construct()
    {
        parent::__construct('test-token');
    }

    public function sendMessage(
        $chatId,
        $text,
        $parseMode = null,
        $disablePreview = false,
        $replyToMessageId = null,
        $replyMarkup = null,
        $disableNotification = false,
        $messageThreadId = null,
        $protectContent = null,
        $allowSendingWithoutReply = null
    ) {
        $keyboard = null;
        if ($replyMarkup !== null) {
            $inline = json_decode($replyMarkup->toJson(), true)['inline_keyboard'] ?? null;

            if ($inline !== null) {
                $keyboard = array_map(function ($row) {
                    return array_map(function ($button) {
                        $data = $button['callback_data'];

                        return str_starts_with($data, 'c:') ? substr($data, 2) : $data;
                    }, $row);
                }, $inline);
            }
        }
        $this->sent[] = ['text' => $text, 'keyboard' => $keyboard];

        return null;
    }
}

class FakePlayer extends Player
{
    public array $players = [];

    /** @var array [player_id => punts acumulats], com a players.points */
    public array $pointsByPlayer = [];

    public function getPlayerByChatId($chatId)
    {
        return isset($this->players[$chatId]) ? [$this->players[$chatId]] : [];
    }

    public function getPlayersPoints(): array
    {
        return $this->pointsByPlayer;
    }
}

class FakeTeam extends Team
{
    public array $teamsByPlayer = [];
    public array $teamsByName   = [];
    public array $teamsById     = [];
    public array $positions     = [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12];
    public array $teamsByRanking = [];
    public array $playersByTeam  = [];

    public function getTeamsByPlayerId($playerId)
    {
        return $this->teamsByPlayer[$playerId] ?? [];
    }

    public function getTeamByName($name)
    {
        return isset($this->teamsByName[$name]) ? [$this->teamsByName[$name]] : [];
    }

    public function getTeamById($teamId)
    {
        return isset($this->teamsById[$teamId]) ? [$this->teamsById[$teamId]] : [];
    }

    public function getPositions(): array
    {
        return $this->positions;
    }

    public function getTeamsByRanking(): array
    {
        return $this->teamsByRanking;
    }

    public function getPlayersByTeamMap(): array
    {
        return $this->playersByTeam;
    }

    public function getAllTeams()
    {
        $teams = [];

        foreach ($this->teamsByRanking as $byCompetition) {
            foreach ($byCompetition as $competition => $team) {
                $teams[] = [
                    'id'          => $team['id'],
                    'name'        => $team['name'],
                    'competition' => $competition,
                ];
            }
        }

        return $teams;
    }
}

class FakeAction extends Action
{
    public array $rows    = [];
    public array $updates = [];
    public array $added   = [];

    public function getActionsByPlayerId(int $playerId, int $matchDay, string $type)
    {
        return $this->rows;
    }

    public function updateAction(int $id, string $data)
    {
        $this->updates[] = ['id' => $id, 'data' => json_decode($data, true)];
    }

    public function addAction(int $playerId, int $matchDay, string $type, string $data)
    {
        $this->added[] = [
            'playerId' => $playerId,
            'matchDay' => $matchDay,
            'type'     => $type,
            'data'     => json_decode($data, true),
        ];

        $this->rows[] = [
            'id'        => 54,
            'player_id' => $playerId,
            'match_day' => $matchDay,
            'type'      => $type,
            'data'      => $data,
        ];

        return 54;
    }
}

class FakeFixtures implements FixturesSource
{
    public array $fixtures = [];

    public function getFixtures(string $competition, int $matchDay): array
    {
        return $this->fixtures[$matchDay][$competition] ?? [];
    }
}

/** Els partits de la jornada: 1 contra 2, 3 contra 4... a cada competició. */
function positionFixtures(): array
{
    $fixtures = [];

    foreach (['CHL', 'EUL', 'COL'] as $competition) {
        for ($position = 1; $position <= 10; $position += 2) {
            $fixtures[$competition][] = [
                'home'         => $competition . $position,
                'away'         => $competition . ($position + 1),
                'home_country' => '',
                'away_country' => '',
            ];
        }
    }

    return $fixtures;
}

// ---------- fixtures ----------

const CHAT_ID   = 555;
const PLAYER_ID = 7;
const MATCH_DAY = 2;

function ownedTeams(): array
{
    return [
        ['id' => 101, 'name' => 'OwnedPot1', 'country' => 'Spain',   'competition' => 'CHL', 'pot' => 1],
        ['id' => 105, 'name' => 'OwnedPot5', 'country' => 'France',  'competition' => 'EUL', 'pot' => 5],
        ['id' => 109, 'name' => 'OwnedPot9', 'country' => 'Germany', 'competition' => 'COL', 'pot' => 9],
    ];
}

function buildWorld(
    ?array $actionData = ['max' => 3, 'posicions' => [], 'shields' => []],
    bool $activated = true,
    string $activeKos = 'kosPosició',
    int $gap = 29
): array {
    $bot    = new FakeBot();
    $player = new FakePlayer();
    $team   = new FakeTeam();
    $action = new FakeAction();

    // 1 vot el líder i 1 més per cada 10 punts de diferència: 29 -> 3 vots.
    $player->pointsByPlayer = [PLAYER_ID => 100 - $gap, 8 => 100];
    $player->players[CHAT_ID] = ['id' => PLAYER_ID, 'chat_id' => CHAT_ID, 'name' => 'Tester'];

    $owned = ownedTeams();
    $team->teamsByPlayer[PLAYER_ID] = $owned;

    foreach (range(1, 10) as $position) {
        $team->teamsByRanking[$position] = [
            'CHL' => ['id' => 100 + $position, 'name' => 'CHL' . $position],
            'EUL' => ['id' => 200 + $position, 'name' => 'EUL' . $position],
            'COL' => ['id' => 300 + $position, 'name' => 'COL' . $position],
        ];
    }

    foreach ($owned as $t) {
        $team->teamsById[$t['id']]     = $t;
        $team->teamsByName[$t['name']] = $t;
    }

    if ($actionData !== null) {
        $action->rows = [[
            'id'        => 53,
            'player_id' => PLAYER_ID,
            'match_day' => MATCH_DAY,
            'type'      => 'kosPosició',
            'data'      => json_encode($actionData),
        ]];
    }

    return [$bot, $player, $team, $action, $activated, $activeKos];
}

// ---------- harness ----------

$failures = 0;

function check(string $label, $actual, $expected): void
{
    global $failures;
    $ok = $actual === $expected;
    if (!$ok) {
        $failures++;
    }
    printf("%s %s\n", $ok ? '  ok  ' : ' FAIL ', $label);
    if (!$ok) {
        printf("         esperat : %s\n", json_encode($expected, JSON_UNESCAPED_UNICODE));
        printf("         obtingut: %s\n", json_encode($actual, JSON_UNESCAPED_UNICODE));
    }
}

function runCommand(array $world, string $text, ?FakeFixtures $fixtures = null): array
{
    [$bot, $player, $team, $action, $activated, $activeKos] = $world;
    $bot->sent = [];

    if ($fixtures === null) {
        $fixtures = new FakeFixtures();
        $fixtures->fixtures = [MATCH_DAY => positionFixtures()];
    }

    $args = explode(' ', $text);

    $handler = new KosPosicioAction(
        $bot,
        $player,
        $team,
        $action,
        CHAT_ID,
        MATCH_DAY,
        $args,
        $activated,
        $activeKos,
        $fixtures
    );
    $handler->run();

    return [$bot->sent, $action];
}

// ---------- escenaris ----------

echo "--- l'acció no està activada ---\n";
[$sent] = runCommand(buildWorld(null, false), '/kosPosició');
check('un sol missatge', count($sent), 1);
check('text', $sent[0]['text'], 'No disponible');

echo "\n--- el boicot actiu és un altre ---\n";
[$sent, $action] = runCommand(buildWorld(null, true, 'kosPot'), '/kosPosició');
check('contesta que no', $sent[0]['text'], 'No disponible');
check('i no crea cap fila', $action->added, []);

echo "\n--- activada i sense fila: el bot la crea ---\n";
[$sent, $action] = runCommand(buildWorld(null), '/kosPosició');
check('ha creat la fila amb el màxim i les llistes buides', $action->added, [[
    'playerId' => PLAYER_ID,
    'matchDay' => MATCH_DAY,
    'type'     => 'kosPosició',
    'data'     => ['max' => 3, 'posicions' => [], 'shields' => []],
]]);
check('i mostra el menú', $sent[0]['text'], 'Posicions disponibles:');

echo "\n--- /kosPosició: les posicions ---\n";
[$sent] = runCommand(buildWorld(), '/kosPosició');
check('text', $sent[0]['text'], 'Posicions disponibles:');
check('cinc files de botons', count($sent[0]['keyboard']), 5);
check('les posicions de tres en tres', $sent[0]['keyboard'][0], [
    '/kosPosició vot 1',
    '/kosPosició vot 2',
    '/kosPosició vot 3',
]);
check('la segona fila', $sent[0]['keyboard'][1], [
    '/kosPosició vot 4',
    '/kosPosició vot 5',
    '/kosPosició vot 6',
]);
check('i la fila de les posicions només arriba a la 10', $sent[0]['keyboard'][3], [
    '/kosPosició vot 10',
]);
check('i el botó INFO', $sent[0]['keyboard'][4], ['/kosPosició info']);
check('els escuts no es mesclen amb els vots', in_array('/kosPosició escut CHL', array_merge(...$sent[0]['keyboard']), true), false);

echo "\n--- /kosPosició escut: menú d'escuts, separat dels vots ---\n";
[$sent] = runCommand(buildWorld(), '/kosPosició escut');
check('text', $sent[0]['text'], 'Competicions per a posar escuts:');
check('teclat', $sent[0]['keyboard'], [['/kosPosició escut CHL', '/kosPosició escut EUL', '/kosPosició escut COL', '/kosPosició']]);

echo "\n--- /kosPosició info: els equips de cada posició ---\n";
$world = buildWorld();
$world[2]->playersByTeam = [
    101 => ['Ivan', 'Marta'],
    201 => ['Ivan'],
    102 => ['Marta'],
];
[$sent] = runCommand($world, '/kosPosició info');
check('un sol missatge', count($sent), 1);
$rival = static fn(string $competition, int $position): string =>
    $competition . ($position % 2 === 1 ? $position + 1 : $position - 1);

$expectedInfo = "Equips de cada posició:";
foreach (range(1, 10) as $position) {
    $expectedInfo .= "\n\n" . positionMenuLabel($position) . ":";

    foreach (['CHL', 'EUL', 'COL'] as $competition) {
        $expectedInfo .= "\n- $competition: {$competition}{$position}";

        $players = $competition === 'CHL' && $position === 1
            ? 'Ivan, Marta'
            : ($competition === 'CHL' && $position === 2
                ? 'Marta'
                : ($competition === 'EUL' && $position === 1 ? 'Ivan' : ''));

        if ($players !== '') {
            $expectedInfo .= "\n       ($players)";
        }

        $expectedInfo .= "\n       vs " . $rival($competition, $position);
    }
}
check('la llista sencera amb jugadors i rivals de cada equip', $sent[0]['text'], $expectedInfo);

echo "\n--- /kosPosició info sense partits programats ---\n";
$emptyFixtures = new FakeFixtures();
[$sent] = runCommand(buildWorld(), '/kosPosició info', $emptyFixtures);
check('mostra la llista però no inventa rivals', str_contains($sent[0]['text'], ' vs '), false);

echo "\n--- /kosPosició info sense classificació ---\n";
$world = buildWorld();
$world[2]->teamsByRanking = [];
[$sent] = runCommand($world, '/kosPosició info');
check('avisa que encara no hi ha res', $sent[0]['text'], 'Encara no hi ha cap classificació per mostrar.');

echo "\n--- /kosPosició vot 2 ---\n";
[$sent, $action] = runCommand(buildWorld(), '/kosPosició vot 2');
check('dos missatges', count($sent), 2);
check('primer: vot guardat', $sent[0]['text'], 'Vot guardat');
check('segon: la llista amb la posició', $sent[1]['text'], "Vots màxims: 3\nPosicions votades:\n- Posició 2\n\nEscuts:\n\nEt queden 2 vots de KO pendents d'usar.\nEt queden 3 escuts pendents de posar.");
check('s\'ha desat la posició', $action->updates, [[
    'id'   => 53,
    'data' => ['max' => 3, 'posicions' => [2], 'shields' => []],
]]);

echo "\n--- es pot votar la mateixa posició dos cops ---\n";
[$sent, $action] = runCommand(buildWorld(['max' => 3, 'posicions' => [2], 'shields' => []]), '/kosPosició vot 2');
check('el segon vot també es desa', $action->updates, [[
    'id'   => 53,
    'data' => ['max' => 3, 'posicions' => [2, 2], 'shields' => []],
]]);

echo "\n--- /kosPosició vot d'una posició que no existeix ---\n";
foreach (['0', '11', '13', 'abc', ''] as $invalid) {
    $command = trim('/kosPosició vot ' . $invalid);
    [$sent, $action] = runCommand(buildWorld(), $command);
    check("text per '$invalid'", $sent[0]['text'], 'ERROR, posició invàlida');
    check("no s'ha desat res per '$invalid'", $action->updates, []);
}

echo "\n--- /kosPosició vot amb tots els vots fets ---\n";
[$sent] = runCommand(buildWorld(['max' => 1, 'posicions' => [1], 'shields' => []], true, 'kosPosició', 9), '/kosPosició vot 2');
check('avisa que només queden escuts', $sent[0]['text'], 'Ja has fet el màxim de vots de posicions, ara pots posar escuts si vols:');
check('i ofereix els escuts', $sent[0]['keyboard'][0], ['/kosPosició escut CHL', '/kosPosició escut EUL', '/kosPosició escut COL', '/kosPosició']);

echo "\n--- /kosPosició escut CHL ---\n";
[$sent] = runCommand(buildWorld(), '/kosPosició escut CHL');
check('text', $sent[0]['text'], 'Els teus equips per a posar escut:');
check('teclat', $sent[0]['keyboard'], [['/kosPosició escut OwnedPot1']]);

echo "\n--- /kosPosició escut OwnedPot1 ---\n";
[$sent, $action] = runCommand(buildWorld(), '/kosPosició escut OwnedPot1');
check('dos missatges', count($sent), 2);
check('primer: escut guardat', $sent[0]['text'], 'Escut guardat');
check('segon: la llista amb l\'escut', $sent[1]['text'], "Vots màxims: 3\nPosicions votades:\n\nEscuts:\n- OwnedPot1\n\nEt queden 3 vots de KO pendents d'usar.\nEt queden 2 escuts pendents de posar.");
check('s\'ha desat l\'escut', $action->updates, [['id' => 53, 'data' => ['max' => 3, 'posicions' => [], 'shields' => [101]]]]);

echo "\n--- /kosPosició escut amb tots els escuts posats ---\n";
[$sent] = runCommand(buildWorld(['max' => 2, 'posicions' => [], 'shields' => [101, 105]], true, 'kosPosició', 19), '/kosPosició escut CHL');
check('avisa que només queden vots', $sent[0]['text'], "Ja has posat el màxim d'escuts, ara pots votar les posicions si vols:");
check('i ofereix les posicions', $sent[0]['keyboard'][0], [
    '/kosPosició vot 1',
    '/kosPosició vot 2',
    '/kosPosició vot 3',
]);

echo "\n--- /kosPosició borrar ---\n";
[$sent, $action] = runCommand(buildWorld(['max' => 3, 'posicions' => [1], 'shields' => [101]]), '/kosPosició borrar');
check('text', $sent[0]['text'], 'Vots i escuts esborrats');
check('teclat', $sent[0]['keyboard'], [['/kosPosició', '/inici']]);
check('esborra vots i escuts i conserva el max', $action->updates, [
    ['id' => 53, 'data' => ['max' => 3, 'posicions' => [], 'shields' => []]],
]);

echo "\n--- /kosPosició amb tots els vots i escuts fets ---\n";
[$sent] = runCommand(buildWorld(['max' => 2, 'posicions' => [1, 5], 'shields' => [101, 105]], true, 'kosPosició', 19), '/kosPosició');
check('dos missatges', count($sent), 2);
check('llista les posicions', $sent[0]['text'], "Vots màxims: 2\nPosicions votades:\n- Posició 1\n- Posició 5\n\nEscuts:\n- OwnedPot1\n- OwnedPot5\n");
check('avisa que ja està', $sent[1]['text'], 'Ja tens tots els vots fets');
check('botó per esborrar', $sent[1]['keyboard'], [['/kosPosició borrar', '/inici']]);

echo "\n--- jugador sense fitxa ---\n";
$world = buildWorld();
[$bot, $player] = $world;
$player->players = [];
[$sent] = runCommand($world, '/kosPosició');
check('text', $sent[0]['text'], 'Encara no has triat cap equip. Toca "Equips" per començar.');

echo "\n--- el router discrimina bé ---\n";
check('agafa /kosPosició', KosPosicioAction::handlesCommand('/kosPosició'), true);
check('no agafa /kos', KosPosicioAction::handlesCommand('/kos'), false);
check('no agafa /kosPot', KosPosicioAction::handlesCommand('/kosPot'), false);
check('no agafa /kosPaís', KosPosicioAction::handlesCommand('/kosPaís'), false);

echo "\n";
if ($failures === 0) {
    echo "TOTES LES COMPROVACIONS PASSEN\n";
    exit(0);
}
echo "$failures COMPROVACIONS FALLIDES\n";
exit(1);
