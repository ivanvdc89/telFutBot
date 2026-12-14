<?php

require_once(__DIR__ . '/FixturesSource.php');
require_once(__DIR__ . '/TeamNameResolver.php');

/**
 * El rival de cada equip en una jornada, a partir dels partits programats.
 *
 * Els noms de la font es resolen als equips de la base de dades amb el mateix
 * TeamNameResolver que fan servir els resultats. Si un dels dos equips d'un
 * partit no es resol, no s'inventa el rival de cap dels dos.
 *
 * @param array<int, string> $competitions Codis del joc: 'CHL', 'EUL' i 'COL'.
 *
 * @return array<int, array{id: int, name: string}> [team_id => rival]
 */
function fixtureOpponents(FixturesSource $source, TeamNameResolver $resolver, int $matchDay, array $competitions): array
{
    $opponents = [];

    foreach ($competitions as $competition) {
        foreach ($source->getFixtures($competition, $matchDay) as $match) {
            $home = $resolver->resolve((string) ($match['home'] ?? ''), (string) $competition);
            $away = $resolver->resolve((string) ($match['away'] ?? ''), (string) $competition);

            if ($home === null || $away === null) {
                continue;
            }

            $opponents[$home['id']] = $away;
            $opponents[$away['id']] = $home;
        }
    }

    return $opponents;
}
