<?php

/**
 * Prova del comptador d'accions de temporada (/comptador).
 *
 * Les tres accions de competició només es poden fer servir 3 vegades, i el
 * comptador ha de dir les mateixes que el límit de CompetitionToggleAction:
 * cada competició activada en una fila compta com un ús. També ha de sumar
 * totes les jornades i ignorar les files trencades.
 *
 * Sense base de dades ni Telegram: el bot i els repositoris són dobles.
 *
 *   php tests/actionCounterTest.php
 */

include './vendor/autoload.php';

require_once("config/connection.php");
require_once("models/player.php");
require_once("models/action.php");
require_once("actions/ActionCounterAction.php");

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
                // Per a les proves, "keyboard" és el comandament que executaria
                // cada botó.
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

    public function getPlayerByChatId($chatId)
    {
        return isset($this->players[$chatId]) ? [$this->players[$chatId]] : [];
    }
}

class FakeAction extends Action
{
    public array $rows         = [];
    public array $queriedTypes = [];

    public function getActionsByPlayerAndType(int $playerId, string $type)
    {
        $this->queriedTypes[] = $type;

        return array_values(array_filter(
            $this->rows,
            fn($row) => $row['player_id'] === $playerId && $row['type'] === $type
        ));
    }
}

const CHAT_ID   = 555;
const PLAYER_ID = 7;
const MATCH_DAY = 2;

function buildWorld(bool $registered = true): array
{
    $bot    = new FakeBot();
    $player = new FakePlayer();
    $action = new FakeAction();

    if ($registered) {
        $player->players[CHAT_ID] = ['id' => PLAYER_ID, 'chat_id' => CHAT_ID, 'name' => 'Tester'];
    }

    return [$bot, $player, $action];
}

function actionRow(FakeAction $action, int $matchDay, string $type, string $data, int $playerId = PLAYER_ID): void
{
    $action->rows[] = [
        'id'        => 100 + count($action->rows),
        'player_id' => $playerId,
        'match_day' => $matchDay,
        'type'      => $type,
        'data'      => $data,
    ];
}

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

/** @return array [missatges enviats, repo d'accions] */
function runCounter(array $world, string $command = '/comptador'): array
{
    [$bot, $player, $action] = $world;

    $handler = new ActionCounterAction(
        $bot,
        $player,
        $action,
        CHAT_ID,
        MATCH_DAY,
        explode(' ', $command)
    );
    $handler->run();

    return [$bot->sent, $action];
}

// ---------- escenaris ----------

echo "--- el comandament ---\n";
check('el botó ve a /comptador', ActionCounterAction::handlesCommand('/comptador'), true);
check('no respon a /accions', ActionCounterAction::handlesCommand('/accions'), false);
check('ni a /comptadorAccions', ActionCounterAction::handlesCommand('/comptadorAccions'), false);

echo "\n--- un jugador sense cap ús ---\n";
[$sent, $action] = runCounter(buildWorld());
check('consulta els tres tipus de temporada i només eixos', $action->queriedTypes, ['badDay', 'iAmTheBest', 'winOrDie']);
check(
    'ho diu tot a zero',
    $sent[0]['text'],
    "Comptador d'accions de la temporada\n\n"
        . "Màxim: 3 per acció.\n\n"
        . "#malDia: 0 de 3 (te queden 3)\n"
        . "#socElMillor: 0 de 3 (te queden 3)\n"
        . "#guanyarOMorir: 0 de 3 (te queden 3)\n\n"
);
check('amb el camí de tornada', $sent[0]['keyboard'], [['/accions', '/inici']]);

echo "\n--- els usos de cada acció, sumant totes les jornades ---\n";
$world = buildWorld();

// #malDia: 2 competicions a la jornada 1 i 1 a la jornada 2 = 3, esgotada.
actionRow($world[2], 1, 'badDay', json_encode(['CHL', 'EUL']));
actionRow($world[2], MATCH_DAY, 'badDay', json_encode(['COL']));

// #socElMillor: una competició i una fila trencada que no compta.
actionRow($world[2], 1, 'iAmTheBest', json_encode(['CHL']));
actionRow($world[2], MATCH_DAY, 'iAmTheBest', 'això no és JSON');

// Una altra acció de la taula no ha d'entrar al comptador.
actionRow($world[2], 1, 'kosPots', json_encode(['CHL', 'EUL']));

// Una fila d'un altre jugador no ha de comptar.
actionRow($world[2], 1, 'badDay', json_encode(['CHL']), 8);

[$sent, $action] = runCounter($world);
check('consulta cada tipus una vegada', $action->queriedTypes, ['badDay', 'iAmTheBest', 'winOrDie']);
check(
    'compta competicions, no files, i marca la que està esgotada',
    $sent[0]['text'],
    "Comptador d'accions de la temporada\n\n"
        . "Màxim: 3 per acció.\n\n"
        . "#malDia: 3 de 3 (esgotada)\n"
        . "#socElMillor: 1 de 3 (te queden 2)\n"
        . "#guanyarOMorir: 0 de 3 (te queden 3)\n\n"
);

echo "\n--- dos usos: encara en queden ---\n";
$world = buildWorld();
actionRow($world[2], 1, 'winOrDie', json_encode(['CHL', 'COL']));

[$sent, ] = runCounter($world);
check(
    'diu quants en queden',
    str_contains($sent[0]['text'], '#guanyarOMorir: 2 de 3 (te queda 1)'),
    true
);

echo "\n--- un jugador que encara no ha triat equip ---\n";
[$sent, $action] = runCounter(buildWorld(false));
check(
    'el mateix avís de sempre',
    $sent[0]['text'],
    'Encara no has triat cap equip. Toca "Equips" per començar.'
);
check('amb els botons per començar', $sent[0]['keyboard'], [['/equips', '/inici']]);
check('i no consulta cap acció', $action->queriedTypes, []);

echo "\n";
if ($failures === 0) {
    echo "TOTES LES COMPROVACIONS PASSEN\n";
    exit(0);
}

echo "$failures COMPROVACIONS FALLIDES\n";
exit(1);
