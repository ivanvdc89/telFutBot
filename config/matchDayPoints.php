<?php

/**
 * El repartiment de punts d'una jornada, sense base de dades ni Telegram.
 *
 * calculateMatchDayPoints.php tenia tota esta faena dins del bucle de jugadors,
 * i per això hi havia dos trossos que no es podien provar i que s'havien quedat
 * escrits a mà: els equips que queden a zero o a doble per les votacions, i el
 * llindar del #socElMillor. Ací viu el que és càlcul pur, perquè ho puguen
 * provar tests/matchDayPointsTest.php sense tocar la base de dades.
 *
 * LES REGLES (les de /normes accions)
 *   - #malDia: si els punts de la competició (després de les accions d'equip)
 *     passen de 5 (6 a COL), l'acció deixa 2 punts; si no, 9 (12 a COL).
 *   - #guanyarOMorir: compta els partits guanyats sobre el resultat (3/4 punts
 *     base), no sobre el total que deixen les accions d'equip. Una victòria
 *     anul·lada per #dobleORes o #kosAmbEscuts continua comptant.
 *   - #dobleORes: l'equip més votat de cada competició no suma cap punt i el
 *     segon suma doble. Els empats els decidix la classificació d'equips
 *     (team_standings), i el segon pot ser un equip sense vots si només n'hi ha
 *     un que n'haja rebut. Si hi ha almenys un vot a l'acció, una competició
 *     sense vots també mana per classificació: el líder queda a 0 i el segon
 *     dobla. Els recomptes són els mateixos que els del publicador
 *     (config/publishActions.php), perquè l'anunci i els punts no es puguen
 *     separar mai.
 *   - #kosAmbEscuts: els KOS_BOICOT_TEAMS equips més votats no sumen punts,
 *     tret que el jugador els hi haja posat un escut. El tall dels quatre també
 *     desempata per classificació d'equips. Si ningú no vota però l'acció
 *     estava oberta, queden bloquejats els quatre equips amb més punts a la
 *     classificació (per això cal passar-li $teamPoints).
 *   - #kosPosició: les KOS_BOICOT_GROUPS posicions més votades, i tots els
 *     equips que ocupen eixa posició a la classificació de la seua competició
 *     queden a 0 punts. L'empat el decidix la posició més alta (el número més
 *     baix). Si ningú no vota, queden les primeres posicions (1 i 2), que són
 *     6 equips: 2 per competició. Els equips ixen de $kosGroups, amb la posició
 *     com a clau; per això cal passar-li $teamRankings.
 *   - #segurQuePasse: si l'equip apuntat es classifica, se suma l'aposta i el
 *     marge de gols de l'anada ($classifiedTeams).
 *   - #socElMillor: entre els qui l'activen, el màxim de cada competició rep
 *     l'extra i la resta la penalització (matchDayBestPoints()).
 *   - #millorFinal: a la jornada de les finals, la final més votada dona +6 al
 *     seu guanyador (o +3 a cada finalista si va haver empat), la segona +2 (o
 *     +1) i la menys votada -2 al perdedor (o -1 a cada finalista). Els vots
 *     són els que va vore cada jugador.
 *
 * L'ORDRE DE LES ACCIONS SOBRE UN MATEIX EQUIP ÉS EL DE SEMPRE —primer
 * #dobleORes, després #segurQuePasse i al final #kosAmbEscuts—: si més d'una hi
 * encaixa, mana la darrera. No s'ha tocat res d'això.
 */

require_once(__DIR__ . '/publishActions.php');

/**
 * Tot el que les votacions d'una jornada fan als punts dels equips.
 *
 * @param array<int, int>    $doubleOrNothingVoted ids d'equip votats a #dobleORes, un element per vot
 * @param array<int, int>    $kosVoted             ids d'equip votats a #kosAmbEscuts, un per vot
 * @param array<int, string> $teamCompetitions     [team_id => 'CHL'|'EUL'|'COL']
 * @param array<int, int>    $teamRankings         [team_id => posició] de team_standings, per desempatar
 * @param array<int, int>    $teamPoints           [team_id => punts] de team_standings; si #kosAmbEscuts no té vots, el boicot són els millors. Amb un boicot per grup (#kosPaís/#kosPot/#kosPosició) s'ignora: els equips ixen de $kosGroups
 * @param array<string, array{votes?: array<int, string|int>, teams?: array<string, array<int, int>>, points?: array<string, int>}> $kosGroups
 *   Boicots per grup (#kosPaís, #kosPot i #kosPosició): per a 'paisos',
 *   'pots' i 'posicions', els vots i els equips de cada grup (i, per als dos
 *   primers, la suma de punts de cada grup). Un boicot de 2 països, 2 pots o 2
 *   posicions es convertix en la llista d'equips que queden a 0 punts.
 *
 * @return array{nothingTeams: array<int, int>, doubleTeams: array<int, int>, koTeams: array<int, int>}
 */
function matchDayVoteResults(array $doubleOrNothingVoted, array $kosVoted, array $teamCompetitions, array $teamRankings = [], array $teamPoints = [], array $kosGroups = []): array
{
    $nothingTeams = [];
    $doubleTeams  = [];

    // L'equip més votat i el segon de cada competició. Els vots buits no hi
    // compten: si ningú no ha votat #dobleORes, els dos arrays queden buits.
    // Els empats els resol la classificació d'equips, igual que a l'anunci.
    foreach (actionsDoubleOrNothingResult(actionsVoteTotals($doubleOrNothingVoted), $teamCompetitions, $teamRankings) as $teams) {
        foreach ($teams['top'] as $teamId) {
            $nothingTeams[] = (int) $teamId;
        }

        foreach ($teams['second'] as $teamId) {
            $doubleTeams[] = (int) $teamId;
        }
    }

    // El recurs de "sense vots, els millors de la classificació" és només de
    // #kosAmbEscuts. Si hi ha un boicot per país o per pot, els equips que queden
    // a 0 ixen dels seus grups i els punts de la classificació només desempaten
    // dins del grup (matchDayKosGroup()). Passar-los també ací afegiria al
    // boicot quatre equips que no toquen.
    $koTeams = array_map(
        'intval',
        actionsMostVotedTeams(
            actionsVoteTotals($kosVoted),
            KOS_BOICOT_TEAMS,
            $teamRankings,
            count($kosGroups) > 0 ? [] : $teamPoints
        )
    );

    // Els boicots per país, pot o posició: el grup més votat (o el de més punts
    // si no hi ha vots) arrossega tots els seus equips. Les posicions no es
    // desempaten pels punts: mana la posició més alta.
    foreach ($kosGroups as $groupKey => $group) {
        $groups = $groupKey === 'posicions'
            ? actionsMostVotedPositions($group['votes'] ?? [], KOS_BOICOT_GROUPS)
            : actionsMostVotedGroups(
                $group['votes'] ?? [],
                KOS_BOICOT_GROUPS,
                $group['points'] ?? []
            );

        foreach (actionsGroupTeams($groups, $group['teams'] ?? []) as $teamId) {
            if (!in_array($teamId, $koTeams, true)) {
                $koTeams[] = $teamId;
            }
        }
    }

    return [
        'nothingTeams' => $nothingTeams,
        'doubleTeams'  => $doubleTeams,
        'koTeams'      => $koTeams,
    ];
}

/**
 * Els grups d'un boicot de #kosPaís, #kosPot o #kosPosició, a punt per a
 * matchDayVoteResults().
 *
 * Cada vot és un país, un pot o una posició, i cada grup arrossega tots els seus
 * equips. Per a països i pots, la suma de punts dels equips del grup és el que
 * desempata els vots empatats i el que decidix quins dos grups queden si no ha
 * votat ningú. Per a les posicions, el grup és el número de posició a
 * team_standings i l'empat el decidix la posició més alta; si no ha votat ningú
 * queden les posicions 1 i 2. Es calcula ací i no al script perquè és càlcul pur
 * i aixina es pot provar sense base de dades.
 *
 * @param string                 $kosType      'kosPaís', 'kosPot' o 'kosPosició'
 * @param array<int, string|int> $votes        Un element per vot
 * @param array<int, array>      $teams        Files de getAllTeams(): id, country, pot...
 * @param array<int, int>        $teamPoints   [team_id => punts] de team_standings
 * @param array<int, int>        $teamRankings [team_id => posició] de team_standings
 *
 * @return array<string, array{votes: array<int, string|int>, teams: array<string, array<int, int>>, points: array<string, int>}>
 *   La clau és 'paisos', 'pots' o 'posicions', com la del JSON de l'acció.
 */
function matchDayKosGroup(string $kosType, array $votes, array $teams, array $teamPoints, array $teamRankings = []): array
{
    if ($kosType === 'kosPosició') {
        $groupTeams = [];

        foreach ($teams as $team) {
            $teamId = (int) $team['id'];
            $ranking = (int) ($teamRankings[$teamId] ?? 0);

            if ($ranking <= 0) {
                continue;
            }

            $groupTeams[(string) $ranking][] = $teamId;
        }

        return [
            'posicions' => [
                'votes'  => $votes,
                'teams'  => $groupTeams,
                'points' => [],
            ],
        ];
    }

    $groupKey    = $kosType === 'kosPaís' ? 'paisos' : 'pots';
    $groupTeams  = [];
    $groupPoints = [];

    foreach ($teams as $team) {
        $teamId = (int) $team['id'];
        $group  = $kosType === 'kosPaís'
            ? (string) $team['country']
            : (string) (int) $team['pot'];

        $groupTeams[$group][] = $teamId;
        $groupPoints[$group]  = ($groupPoints[$group] ?? 0) + ($teamPoints[$teamId] ?? 0);
    }

    return [
        $groupKey => [
            'votes'  => $votes,
            'teams'  => $groupTeams,
            'points' => $groupPoints,
        ],
    ];
}

/**
 * El llindar del #socElMillor: el màxim de cada competició entre els jugadors
 * que l'han activat eixa jornada.
 *
 * La norma diu que, entre tots els qui l'activen a una competició, els qui sumen
 * més punts reben l'extra i la resta la penalització. Per tant el llindar no és
 * cap constant: és el màxim d'eixa competició, i es compara amb els punts de
 * cada jugador DESPRÉS de les accions d'equip (#dobleORes, #segurQuePasse i
 * #kosAmbEscuts) i ABANS d'aplicar #malDia, #guanyarOMorir ni el mateix
 * #socElMillor.
 *
 * @param array<int, array<int, string>> $activatedCompetitions [player_id => ['CHL', 'EUL', ...]]
 * @param array<int, array<string, int>> $playerPoints          [player_id => ['CHL' => punts, ...]]
 *
 * @return array<string, int|null> [competició => màxim, o null si no l'activa ningú]
 */
function matchDayBestPoints(array $activatedCompetitions, array $playerPoints): array
{
    $best = array_fill_keys(ACTION_COMPETITIONS, null);

    foreach ($activatedCompetitions as $playerId => $competitions) {
        foreach ($competitions as $competition) {
            if (!array_key_exists($competition, $best)) {
                continue;
            }

            $points = $playerPoints[$playerId][$competition] ?? null;

            if ($points === null) {
                continue;
            }

            if ($best[$competition] === null || $points > $best[$competition]) {
                $best[$competition] = (int) $points;
            }
        }
    }

    return $best;
}

/**
 * El que fa #socElMillor a un jugador en una competició.
 *
 * La comparació es fa amb els punts de la jornada DESPRÉS de les accions
 * d'equip (#dobleORes, #segurQuePasse, #kosAmbEscuts) i ABANS de #malDia,
 * #guanyarOMorir i el mateix #socElMillor. El llindar és el màxim d'eixa
 * competició entre els qui han activat l'acció (matchDayBestPoints()).
 *
 * @param int    $points      Punts del jugador després de les accions d'equip
 * @param int    $bestPoints  Màxim d'eixa competició entre els qui l'activen
 * @param string $competition 'CHL', 'EUL' o 'COL'
 *
 * @return array{points: int, result: string} Punts que deixa l'acció i 'OK' o 'KO'
 */
function matchDayBestActionPoints(int $points, int $bestPoints, string $competition): array
{
    $bonus = $competition === 'COL' ? 4 : 3;

    if ($points >= $bestPoints) {
        return ['points' => $bonus, 'result' => 'OK'];
    }

    return ['points' => -$bonus, 'result' => 'KO'];
}

/**
 * El que fa #malDia amb els punts d'una competició.
 *
 * Els punts que arriben són els de la jornada DESPRÉS de les accions d'equip
 * (#dobleORes, #segurQuePasse i #kosAmbEscuts): si #dobleORes ha doblat o
 * anul·lat un equip, el llindar de #malDia es mira sobre eixe total. La norma
 * diu 5 punts a CHL i EUL, i 6 a COL.
 *
 * @param int    $points      Punts de la competició després de les accions d'equip
 * @param string $competition 'CHL', 'EUL' o 'COL'
 *
 * @return array{points: int, result: string} Punts que deixa l'acció i 'OK' o 'KO'
 */
function matchDayBadDayPoints(int $points, string $competition): array
{
    $threshold = $competition === 'COL' ? 6 : 5;

    if ($points > $threshold) {
        return ['points' => 2, 'result' => 'KO'];
    }

    return [
        'points' => $competition === 'COL' ? 12 : 9,
        'result' => 'OK',
    ];
}

/**
 * Qui va guanyar cada final, a partir dels punts dels partits dels seus equips.
 *
 * Un equip amb més de 2 punts va guanyar (a les eliminatòries la victòria val
 * 3), un amb 1 va empatar i un amb 0 va perdre. Si la base de dades només en té
 * un (el rival d'un equip exclòs no s'hi desa), els seus punts ja diuen què va
 * passar.
 *
 * @param array<int, int> $teamPoints [team_id => punts del partit]
 *
 * @return array{0: array<int, int>, 1: array<int, int>, 2: bool} guanyadors, perdedors i si va haver empat
 */
function matchDayFinalSides(array $teamPoints): array
{
    if (count($teamPoints) === 1) {
        $teamId = (int) array_key_first($teamPoints);
        $points = $teamPoints[$teamId];

        if ($points === 1) {
            return [[$teamId], [$teamId], true];
        }

        return $points > 1 ? [[$teamId], [], false] : [[], [$teamId], false];
    }

    $most  = max($teamPoints);
    $least = min($teamPoints);

    if ($most === $least) {
        $finalists = array_map('intval', array_keys($teamPoints));

        return [$finalists, $finalists, true];
    }

    return [
        array_map('intval', array_keys(array_filter($teamPoints, static fn(int $points): bool => $points === $most))),
        array_map('intval', array_keys(array_filter($teamPoints, static fn(int $points): bool => $points === $least))),
        false,
    ];
}

/**
 * El que el #millorFinal reparteix, a partir del rànquing de vots i dels
 * resultats de les finals.
 *
 * El rànquing el fa actionsBestFinalRanking() (config/publishActions.php), el
 * mateix que surt a l'anunci del grup, perquè el que es publica i el que es
 * paga no es puguen separar.
 *
 * @param array<string, int> $ranking [competició => vots], de més a menys
 * @param array<int, array>  $results Files de team_results de la jornada de la final
 *
 * @return array<int, array{points: int, result: string}> [team_id => efecte]
 */
function matchDayBestFinalEffects(array $ranking, array $results): array
{
    // El que toca a cada posició del rànquing: el guanyador, el perdedor (només
    // la pitjor final el castiga) i els dos finalistes quan hi ha empat.
    $byRank = [
        ['winner' => 6, 'loser' => 0, 'draw' => 3],
        ['winner' => 2, 'loser' => 0, 'draw' => 1],
        ['winner' => 0, 'loser' => -2, 'draw' => -1],
    ];

    $effects = [];
    $rank    = 0;

    foreach ($ranking as $competition => $votes) {
        if (!isset($byRank[$rank])) {
            break;
        }

        $teamPoints = [];
        foreach ($results as $row) {
            if ((string) $row['competition'] === (string) $competition) {
                $teamPoints[(int) $row['team_id']] = (int) $row['points'];
            }
        }

        // Una final que encara no s'ha jugat no reparteix res, però sí que ocupa
        // el seu lloc al rànquing (els vots ja hi eren).
        if (count($teamPoints) > 0) {
            [$winners, $losers, $isDraw] = matchDayFinalSides($teamPoints);

            if ($isDraw) {
                foreach ($winners as $teamId) {
                    $effects[$teamId] = ['points' => $byRank[$rank]['draw'], 'result' => 'finalista'];
                }
            } else {
                foreach ($winners as $teamId) {
                    $effects[$teamId] = ['points' => $byRank[$rank]['winner'], 'result' => 'guanyador'];
                }

                foreach ($losers as $teamId) {
                    $effects[$teamId] = ['points' => $byRank[$rank]['loser'], 'result' => 'perdedor'];
                }
            }
        }

        $rank++;
    }

    // Un efecte de 0 punts no és cap efecte: fora (el guanyador de la pitjor
    // final no cobra res).
    return array_filter($effects, static fn(array $effect): bool => $effect['points'] !== 0);
}

/**
 * Els punts que fan els equips d'un jugador en una jornada.
 *
 * @param array<int, array> $playerTeams   Files de getTeamsByPlayerId(): id i pot.
 * @param array<int, array> $resultsByTeam [team_id => fila de team_results]: points i competition.
 * @param array             $actions       Les regles d'esta jornada i d'este jugador:
 *   - 'nothingTeams'    ids que queden a 0 per #dobleORes
 *   - 'doubleTeams'     ids que sumen doble per #dobleORes
 *   - 'koTeams'         ids boicotejats pel boicot de KO actiu
 *   - 'koType'          tipus del boicot ('kosAndShields', 'kosPaís', 'kosPot' o 'kosPosició'), per als resultats
 *   - 'classifiedTeams' [team_id => marge de gols de l'anada] de #segurQuePasse
 *   - 'shields'         ids dels equips protegits per este jugador
 *   - 'sureTeam'        l'equip apuntat a #segurQuePasse, o -1
 *   - 'surePoints'      els punts apostats
 *
 * @return array{rows: array<int, array>, points: array<string, int>, wins: array<string, int>}
 *   rows: una fila per equip amb resultat (pot, team_id, points, action, total);
 *   points: la suma de la jornada per competició, amb les accions d'equip ja
 *   aplicades i sense les de jugador (#malDia, #socElMillor, #guanyarOMorir);
 *   wins: els partits guanyats per competició, mirats sobre el resultat del
 *   partit (3/4 punts base), no sobre el total amb les accions. Una victòria
 *   que #dobleORes deixa a 0 o dobla continua comptant per a #guanyarOMorir.
 */
function matchDayTeamPoints(array $playerTeams, array $resultsByTeam, array $actions): array
{
    $nothingTeams    = $actions['nothingTeams'] ?? [];
    $doubleTeams     = $actions['doubleTeams'] ?? [];
    $koTeams         = $actions['koTeams'] ?? [];
    $koType          = (string) ($actions['koType'] ?? 'kosAmbEscuts');
    $classifiedTeams = $actions['classifiedTeams'] ?? [];
    $shieldTeams     = $actions['shields'] ?? [];
    $sureTeam        = (int) ($actions['sureTeam'] ?? -1);
    $sureTeamPoints  = (int) ($actions['surePoints'] ?? 0);

    $rows   = [];
    $points = array_fill_keys(ACTION_COMPETITIONS, 0);
    $wins   = array_fill_keys(ACTION_COMPETITIONS, 0);

    foreach ($playerTeams as $team) {
        $teamId = (int) $team['id'];
        $result = $resultsByTeam[$teamId] ?? null;

        // Un equip que no ha jugat esta jornada (o que no té resultat carregat)
        // no compta per a res.
        if ($result === null) {
            continue;
        }

        $competition = (string) $result['competition'];
        $basePoints  = (int) $result['points'];
        $totalPoints = $basePoints;
        $action      = null;

        if (in_array($teamId, $nothingTeams, true)) {
            $action      = ['type' => 'dobleORes', 'result' => 'Res'];
            $totalPoints = 0;
        }

        if (in_array($teamId, $doubleTeams, true)) {
            $action      = ['type' => 'dobleORes', 'result' => 'Doble'];
            $totalPoints = 2 * $basePoints;
        }

        if ($teamId === $sureTeam && array_key_exists($teamId, $classifiedTeams)) {
            $action      = ['type' => 'segurQuePasse', 'result' => 'YES'];
            $totalPoints = $basePoints + (int) $classifiedTeams[$teamId] + $sureTeamPoints;
        }

        if (in_array($teamId, $koTeams, true)) {
            if (in_array($teamId, $shieldTeams, true)) {
                $action      = ['type' => $koType, 'result' => 'Escut'];
                $totalPoints = $basePoints;
            } else {
                $action      = ['type' => $koType, 'result' => 'KO'];
                $totalPoints = 0;
            }
        }

        // team_results ha de portar una de les tres competicions del joc. Si en
        // portara una altra, la fila es desa igualment però no s'hi suma res.
        if (array_key_exists($competition, $points)) {
            $points[$competition] += $totalPoints;

            // La victòria es mira sobre el resultat del partit (3/4), no sobre
            // el total amb les accions: #guanyarOMorir ha de comptar el partit
            // guanyat encara que #dobleORes el deixe a 0 o el doble.
            if ($basePoints > 2) {
                $wins[$competition]++;
            }
        }

        $rows[] = [
            'pot'     => (int) $team['pot'],
            'team_id' => $teamId,
            'points'  => $basePoints,
            'action'  => $action,
            'total'   => $totalPoints,
        ];
    }

    return ['rows' => $rows, 'points' => $points, 'wins' => $wins];
}
