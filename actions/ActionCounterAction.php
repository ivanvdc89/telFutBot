<?php

require_once(__DIR__ . '/PlayerAction.php');
require_once(__DIR__ . '/InlineMenu.php');
require_once(__DIR__ . '/../config/actions.php');

use TelegramBot\Api\BotApi;

/**
 * El comptador d'usos de les accions de temporada: /comptador.
 *
 * #malDia, #socElMillor i #guanyarOMorir només es poden fer servir 3 vegades
 * en tota la temporada. El menú /accions ofereix este comptador perquè el
 * jugador puga vore quantes n'ha gastades abans d'activar-ne una altra.
 *
 * El comptatge és el mateix que aplica CompetitionToggleAction: una competició
 * activada en una fila és un ús, no una fila. Ho fa seasonActionUses(), a
 * config/actions.php, perquè les dos bandes no puguen divergir.
 */
class ActionCounterAction extends PlayerAction
{
    private Action $actionsRepo;

    public function __construct(
        BotApi $telegram,
        Player $playersRepo,
        Action $actionsRepo,
        int $chatId,
        int $matchDay,
        array $args
    ) {
        parent::__construct($telegram, $playersRepo, $chatId, $matchDay, $args);

        $this->actionsRepo = $actionsRepo;
    }

    protected static function commands(): array
    {
        return ['/comptador'];
    }

    protected function handle(int $playerId): void
    {
        $uses = [];

        foreach (array_keys(SEASON_ACTIONS) as $type) {
            $uses[$type] = seasonActionUses(
                $this->actionsRepo->getActionsByPlayerAndType($playerId, $type)
            );
        }

        $this->telegram->sendMessage(
            $this->chatId,
            seasonActionUsageText($uses),
            false,
            null,
            null,
            InlineMenu::fromCommands([['/accions', '/inici']])
        );
    }
}
