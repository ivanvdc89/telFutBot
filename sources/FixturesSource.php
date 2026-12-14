<?php

/**
 * Una font de partits programats.
 *
 * És com ResultsSource, però no demana el resultat: només els dos equips que
 * s'enfronten en una competició i una jornada, tinguen o no resultat. És el que
 * fa servir el botó INFO de #kosPosició per dir quin rival té cada equip.
 *
 * Un partit és un array amb:
 *
 *   home          nom de l'equip local, tal com el dona la font
 *   away          nom de l'equip visitant
 *   home_country  país del local
 *   away_country  país del visitant
 */
interface FixturesSource
{
    /**
     * Partits programats d'una competició i una jornada.
     *
     * @param string $competition Codi del joc: 'CHL', 'EUL' o 'COL'.
     * @param int    $matchDay    Jornada del joc (1-8 fase de lliga, 10-18 eliminatòries).
     *
     * @return array<int, array{home:string, away:string, home_country:string, away_country:string}>
     */
    public function getFixtures(string $competition, int $matchDay): array;
}
