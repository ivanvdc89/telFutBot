<?php

require_once(__DIR__ . '/KosAction.php');
require_once(__DIR__ . '/../config/kosPosicio.php');

/**
 * Acció #kosPosició (tipus kosPosició).
 *
 * És la votació de boicot per posició: els 3 equips de les 2 posicions més
 * votades no sumen punts, i cada escut protegeix un dels equips propis del
 * boicot. La posició és la de la classificació dins de cada competició, aixina
 * que votar la posició 1 bloqueja el primer equip de CHL, el d'EUL i el de COL.
 * Només es poden votar les KOS_POSICIONS_VOTABLES (10) primeres posicions.
 *
 *     /kosPosició             menú de posicions
 *     /kosPosició info        els 3 equips de cada posició i els seus jugadors
 *     /kosPosició vot 2       registra un vot de KO a la posició 2
 *     /kosPosició escut       el menú de competicions per a posar escuts
 *     /kosPosició escut CHL   els teus equips d'aquella competició per escudar
 *     /kosPosició escut EQUIP posa un escut a l'equip
 *     /kosPosició borrar      esborra tots els vots i escuts
 *
 * Els vots es desen a la fila d'accions del jugador com un JSON
 * {max, posicions:[1, 1, 5], shields:[teamId, ...]}: cada element és el número
 * de posició que ha rebut un vot. El càlcul de punts tradueix la posició als
 * equips que l'ocupen a team_standings.
 */
class KosPosicioAction extends KosAction
{
    /**
     * Valor de la columna `type` a la taula actions.
     */
    private const ACTION_TYPE = 'kosPosició';

    /**
     * Posicions per fila al teclat: el botó diu "1 primers", "2 segons"...
     * i tres ja n'omplin tota l'amplària.
     */
    private const POSICIONS_PER_ROW = 3;

    protected static function commands(): array
    {
        return ['/kosPosició'];
    }

    protected function actionType(): string
    {
        return self::ACTION_TYPE;
    }

    protected function voteKey(): string
    {
        return 'posicions';
    }

    protected function votesTitle(): string
    {
        return 'Posicions votades:';
    }

    protected function voteNoun(): string
    {
        return 'posicions';
    }

    protected function voteNounWithArticle(): string
    {
        return 'les posicions';
    }

    protected function menuTitle(): string
    {
        return 'Posicions disponibles:';
    }

    protected function voteCommand(): string
    {
        return 'vot';
    }

    protected function menuRows(array $data, int $maxVotes): array
    {
        $rows = [];
        $row  = [];

        $positions = array_slice($this->teamsRepo->getPositions(), 0, KOS_POSICIONS_VOTABLES);

        foreach ($positions as $position) {
            $row[] = $this->command() . ' vot ' . $position;

            if (count($row) === self::POSICIONS_PER_ROW) {
                $rows[] = $row;
                $row    = [];
            }
        }

        if (count($row) !== 0) {
            $rows[] = $row;
        }

        $rows[] = [$this->command() . ' info'];

        return $rows;
    }

    protected function handleModeSubCommand(string $subCommand, int $actionId, array $data, int $maxVotes): bool
    {
        if ($subCommand !== 'info') {
            return false;
        }

        $this->sendPositionsInfo();

        return true;
    }

    /**
     * Els equips que ocupen cada una de les posicions que es poden votar.
     */
    private function sendPositionsInfo(): void
    {
        $rankings = $this->teamsRepo->getTeamsByRanking();

        if (count($rankings) === 0) {
            $this->telegram->sendMessage($this->chatId, 'Encara no hi ha cap classificació per mostrar.');

            return;
        }

        $playersByTeam = $this->teamsRepo->getPlayersByTeamMap();
        $lines         = ['Equips de cada posició:'];

        foreach (array_slice($this->teamsRepo->getPositions(), 0, KOS_POSICIONS_VOTABLES) as $position) {
            $lines[] = '';
            $lines[] = positionMenuLabel($position) . ':';

            foreach (self::COMPETITIONS as $competition) {
                $team = $rankings[$position][$competition] ?? null;

                if ($team === null) {
                    continue;
                }

                $line    = '- ' . $competition . ': ' . $team['name'];
                $players = $playersByTeam[$team['id']] ?? [];

                if (count($players) > 0) {
                    $line .= ' (' . implode(', ', $players) . ')';
                }

                $lines[] = $line;
            }
        }

        $this->telegram->sendMessage($this->chatId, implode("\n", $lines));
    }

    protected function registerVote(int $actionId, array $data, int $maxVotes): void
    {
        if ($this->hasMaxVotes($data, $maxVotes)) {
            $this->sendKosComplete();

            return;
        }

        $target    = $this->argument(2);
        $position  = ctype_digit($target) ? (int) $target : 0;
        $positions = array_slice($this->teamsRepo->getPositions(), 0, KOS_POSICIONS_VOTABLES);

        if (!in_array($position, $positions, true)) {
            $this->sendVoteError("ERROR, posició invàlida");

            return;
        }

        $data['posicions'][] = $position;

        if (!$this->saveActionRow($actionId, $data)) {
            $this->sendSaveError();

            return;
        }

        $this->sendVoteSaved($data, $maxVotes);
    }

    protected function voteText($vote): string
    {
        return 'Posició ' . (int) $vote;
    }
}
