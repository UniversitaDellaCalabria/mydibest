<?php

declare(strict_types=1);

namespace App\Risorse;

/**
 * Come si racconta una modifica fatta da chi gestisce una prenotazione o una richiesta: un elenco di «cosa, com'era, com'è» (R10). Lo stesso racconto va nella cronologia (testo
 * semplice) e nell'email a chi aveva prenotato o chiesto (elenco HTML, escapato qui: i valori sono scritti da persone).
 */
final class Cambiamenti
{
    /** Quanti caratteri di un valore lungo si riportano (le descrizioni di un campo possono essere lunghe). */
    private const MAX = 200;

    /**
     * «Quando: era «A», ora «B». Motivo: era «», ora «C».» per la cronologia.
     *
     * @param list<array{0: string, 1: string, 2: string}> $cambi etichetta, prima, dopo
     */
    public static function testo(array $cambi): string
    {
        return implode(' ', array_map(static fn (array $c): string => $c[0] . ': era ' . self::valore($c[1]) . ', ora ' . self::valore($c[2]) . '.', $cambi));
    }

    /**
     * L'elenco per l'email: una riga per cambiamento con il prima e il dopo. Vuoto se non c'è niente.
     *
     * @param list<array{0: string, 1: string, 2: string}> $cambi
     */
    public static function html(array $cambi): string
    {
        if ($cambi === []) {
            return '';
        }
        $h = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');

        return '<ul>' . implode('', array_map(
            static fn (array $c): string => '<li>' . $h($c[0]) . ': <s>' . $h(self::vuoto($c[1])) . '</s> → <strong>' . $h(self::vuoto($c[2])) . '</strong></li>',
            $cambi
        )) . '</ul>';
    }

    private static function valore(string $v): string
    {
        return '«' . self::vuoto($v) . '»';
    }

    private static function vuoto(string $v): string
    {
        $v = trim($v);
        if ($v === '') {
            return '(niente)';
        }

        return mb_strlen($v) > self::MAX ? mb_substr($v, 0, self::MAX) . '…' : $v;
    }
}
