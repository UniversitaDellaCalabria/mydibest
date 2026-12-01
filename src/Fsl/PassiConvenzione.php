<?php

declare(strict_types=1);

namespace App\Fsl;

/**
 * I cinque passi dell'iter di una convenzione compilata online, con le parole di sempre: UNA fonte sola per la pagina della scuola
 * (convenzione_online.php) e per la scheda della scuola nel pannello (viste/pannello/_fsl_scuole_iter.php), così chi guarda da una parte e dall'altra legge
 * lo stesso passo. Per ui_passi() di inc/ui.php.
 */
final class PassiConvenzione
{
    public const TITOLI = [
        'Compilata online, in attesa del PDF firmato dalla scuola',
        'Caricata dalla scuola: da controllare e prendere in carico',
        'Dal Direttore per la firma',
        'Firmata dal Direttore: da protocollare e registrare',
        'Registrata: convenzione attiva, prenotazioni coperte',
    ];

    /**
     * I passi nel formato di ui_passi(). Con l'iter «approva e firma» il Direttore non firma nel portale: il terzo passo cambia nome.
     *
     * @return list<array{titolo: string}>
     */
    public static function passi(string $statoIter = ''): array
    {
        $titoli = self::TITOLI;
        if ($statoIter === Costanti::ITER_IN_TITULUS) {
            $titoli[2] = 'In firma in Titulus';
        }

        return array_map(static fn (string $t): array => ['titolo' => $t], $titoli);
    }

    /**
     * Il passo in corso (0-4). Una compilazione senza il PDF firmato della scuola è al primo passo (anche se è solo avviata o rifiutata).
     */
    public static function corrente(string $statoIter, bool $haFileFirmato): int
    {
        if (!$haFileFirmato) {
            return 0;
        }

        return match ($statoIter) {
            Costanti::ITER_CARICATA, Costanti::ITER_RIFIUTATA => 1,
            Costanti::ITER_IN_CARICO, Costanti::ITER_DA_FIRMARE, Costanti::ITER_IN_TITULUS => 2,
            Costanti::ITER_FIRMATA => 3,
            Costanti::ITER_PROTOCOLLATA => 5,
            default => 1,
        };
    }
}
