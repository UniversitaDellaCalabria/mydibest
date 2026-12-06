<?php

declare(strict_types=1);

namespace App\Risorse;

/**
 * Le indisponibilità di una risorsa (righe di risorse_chiusure) lette come intervalli: chiusura a giorno intero (dalle/alle vuoti) oppure a ore
 * (per ogni giorno da «dal» a «al» la risorsa è chiusa dalle … alle …). Solo logica, niente database: la usano slot(), il salvataggio delle
 * prenotazioni, il calendario e la pagina «Gestisci la risorsa», così la regola «cosa tocca una chiusura» sta in un punto solo.
 *
 * Una chiusura qui è un array con almeno 'dalle' e 'alle' (null o 'HH:MM[:SS]') e 'motivo'.
 */
final class Chiusure
{
    /** La chiusura copre tutto il giorno (senza ore). */
    public static function giornoIntero(array $c): bool
    {
        return empty($c['dalle']) || empty($c['alle']);
    }

    /**
     * La chiusura tocca l'intervallo [$t, $f) (timestamp) del giorno $data (Y-m-d)? Un giorno intero tocca sempre; con le ore tocca solo se
     * l'intervallo si sovrappone alle ore chiuse (finire proprio quando la chiusura comincia, o cominciare quando finisce, non è toccarla).
     *
     * @param array<string, mixed> $c
     */
    public static function tocca(array $c, string $data, int $t, int $f): bool
    {
        if (self::giornoIntero($c)) {
            return true;
        }
        $da = (int) strtotime($data . ' ' . self::ora((string) $c['dalle']));
        $a = (int) strtotime($data . ' ' . self::ora((string) $c['alle']));

        return $t < $a && $f > $da;
    }

    /**
     * Il motivo della prima chiusura (tra quelle del giorno) che tocca l'intervallo, null se nessuna; «Chiuso» se la chiusura non ha motivo.
     *
     * @param list<array<string, mixed>> $delGiorno
     */
    public static function motivoPerIntervallo(array $delGiorno, string $data, int $t, int $f): ?string
    {
        foreach ($delGiorno as $c) {
            if (self::tocca($c, $data, $t, $f)) {
                return self::motivo($c);
            }
        }

        return null;
    }

    /** @param array<string, mixed> $c */
    public static function motivo(array $c): string
    {
        $m = trim((string) ($c['motivo'] ?? ''));

        return $m !== '' ? $m : 'Chiuso';
    }

    /** «tutto il giorno» oppure «dalle 14:00 alle 16:00». @param array<string, mixed> $c */
    public static function testoOre(array $c): string
    {
        return self::giornoIntero($c) ? 'tutto il giorno' : 'dalle ' . substr(self::ora((string) $c['dalle']), 0, 5) . ' alle ' . substr(self::ora((string) $c['alle']), 0, 5);
    }

    /**
     * Controlla e normalizza le ore di una chiusura: tutte e due vuote = giorno intero; tutte e due «HH:MM», la seconda dopo la prima.
     *
     * @return array{0: ?string, 1: ?string, 2: ?string} [dalle (HH:MM:SS) o null, alle o null, errore o null]
     */
    public static function controllaOre(string $dalle, string $alle): array
    {
        $dalle = trim($dalle);
        $alle = trim($alle);
        if ($dalle === '' && $alle === '') {
            return [null, null, null];
        }
        $ok = static fn (string $o): bool => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $o) === 1;
        if ($dalle === '' || $alle === '' || !$ok($dalle) || !$ok($alle)) {
            return [null, null, "Per chiudere solo alcune ore indica l'ora di inizio e quella di fine (o lasciale tutte e due vuote per chiudere il giorno intero)."];
        }
        if ($alle <= $dalle) {
            return [null, null, "L'ora di fine deve essere dopo quella di inizio."];
        }

        return [$dalle . ':00', $alle . ':00', null];
    }

    private static function ora(string $o): string
    {
        return strlen($o) === 5 ? $o . ':00' : $o;
    }
}
