<?php

/**
 * El teclat del menú /accions, a partir dels interruptors de la temporada.
 *
 * És aquí i no dins de basic.php perquè aixina es pot provar: el menú és el que
 * veuen els jugadors, i una llista mal mesclada es nota de seguida.
 *
 * La idea és que NO hi haja cap llista escrita a mà: tancar una fase la treu
 * del menú tota sola, i obrir-la la hi torna a posar.
 *
 * La votació que es juga (VOTACIO_ACTIVA) ix al menú: #dobleORes o el boicot
 * de KO que toque, mai els dos alhora. /segurQuePasse i /millorFinal només
 * tenen efecte en fases concretes i es continuen escrivint a mà.
 *
 * El boicot de KO ix amb DOS botons: el de votar i el de posar escuts. Com que
 * només hi ha un boicot actiu cada jornada, els dos botons no poden entrar en
 * conflicte: els dos apunten al mateix boicot, el de VOTACIO_ACTIVA.
 *
 * El comptador d'usos és una opció més del menú, però només quan les accions
 * estan obertes: abans de la fase no hi ha res a comptar.
 *
 * @param string $votacioActiva Quina votació es juga (VOTACIO_ACTIVA): el
 *                              boicot de KO o #dobleORes, o '' si no n'hi ha cap.
 *
 * @return array Files de botons, buit si no hi ha res disponible.
 */
function actionsMenuRows(bool $substitutionsOpen, bool $actionsOpen, string $votacioActiva): array
{
    $rows = [];

    if ($substitutionsOpen) {
        $rows[] = ['/substitució'];
    }

    if ($actionsOpen) {
        $rows[] = ['/malDia', '/socElMillor', '/guanyarOMorir'];

        if ($votacioActiva === 'doubleOrNothing') {
            $rows[] = ['/dobleORes'];
        }

        $kosCommand       = kosCommand($votacioActiva);
        $kosShieldCommand = kosShieldCommand($votacioActiva);

        if ($kosCommand !== '' && $kosShieldCommand !== '') {
            $rows[] = [$kosCommand, $kosShieldCommand];
        }

        $rows[] = ['/comptador'];
    }

    return $rows;
}

/**
 * Les accions que només es poden fer servir unes quantes vegades a la temporada.
 *
 * La clau és el valor de la columna `type` de la taula actions i el valor és
 * l'etiqueta que veu el jugador. És la mateixa llista que fa servir
 * CompetitionToggleAction, on les tres comparteixen el commutador.
 */
const SEASON_ACTIONS = [
    'badDay'     => '#malDia',
    'iAmTheBest' => '#socElMillor',
    'winOrDie'   => '#guanyarOMorir',
];

/**
 * Vegades que es pot fer servir cada acció de SEASON_ACTIONS en tota la
 * temporada.
 */
const ACTION_SEASON_LIMIT = 3;

/**
 * Quantes vegades s'ha fet servir una acció, a partir de les seues files.
 *
 * Cada competició activada en una fila compta com un ús, no cada fila: és la
 * mateixa regla que aplica CompetitionToggleAction. Desactivar una competició
 * la lleva del JSON i torna a deixar marge.
 *
 * @param array<int, array<string, mixed>> $rows Files de la taula actions.
 */
function seasonActionUses(array $rows): int
{
    $total = 0;

    foreach ($rows as $row) {
        $competitions = json_decode((string) ($row['data'] ?? ''), true);

        if (is_array($competitions)) {
            $total += count($competitions);
        }
    }

    return $total;
}

/**
 * El missatge del comptador d'accions de la temporada.
 *
 * @param array<string, int> $uses Usos per tipus d'acció (SEASON_ACTIONS).
 */
function seasonActionUsageText(array $uses): string
{
    $text = "Comptador d'accions de la temporada\n\n";
    $text .= 'Màxim: '
        . ACTION_SEASON_LIMIT . " per acció.\n\n";

    foreach (SEASON_ACTIONS as $type => $label) {
        $used = $uses[$type] ?? 0;

        $text .= $label . ': ' . $used . ' de ' . ACTION_SEASON_LIMIT;

        if ($used >= ACTION_SEASON_LIMIT) {
            $text .= " (esgotada)\n";

            continue;
        }

        $left  = ACTION_SEASON_LIMIT - $used;
        $text .= $left === 1 ? " (te queda 1)\n" : " (te queden $left)\n";
    }

    return $text . "\n";
}

/**
 * El comandament del boicot de KO que toca, a partir del seu tipus.
 *
 * El tipus és el de la taula actions (VOTACIO_ACTIVA); el comandament és el que el
 * jugador escriu o el botó que polsa. Els quatre boicots són accions distintes i
 * tenen el seu propi botó: no hi ha un /kos amb maneres.
 *
 * @return string El comandament, o cadena buida si el tipus no és cap boicot.
 */
function kosCommand(string $kosActive): string
{
    return match ($kosActive) {
        'kosAndShields' => '/kos',
        'kosPaís'       => '/kosPaís',
        'kosPot'        => '/kosPot',
        'kosPosició'    => '/kosPosició',
        default         => '',
    };
}

/**
 * El comandament dels escuts del boicot de KO que toca.
 *
 * Els escuts es guarden a la fila del boicot actiu, no en una de pròpia, aixina
 * que el botó no pot ser un comandament fix: ha d'anar al boicot de
 * VOTACIO_ACTIVA. Com que només n'hi ha un cada jornada, no cal cap conflicte.
 *
 * @return string El comandament, o cadena buida si el tipus no és cap boicot.
 */
function kosShieldCommand(string $kosActive): string
{
    return match ($kosActive) {
        'kosAndShields' => '/kos escut',
        'kosPaís'       => '/kosPaís escut',
        'kosPot'        => '/kosPot escut',
        'kosPosició'    => '/kosPosició escut',
        default         => '',
    };
}

/**
 * El menú de /inici.
 *
 * És el mateix que estava escrit dins de basic.php. Viure ací el fa provable i,
 * sobretot, permet que el botó "Inici" que acompanyen les pantalles de resultat
 * òbriga exactament el mateix menú.
 *
 * @return array Files de botons.
 */
function startMenuRows(): array
{
    return [
        ['/accions', '/data', '/equips'],
        ['/normes', '/configuració'],
    ];
}
