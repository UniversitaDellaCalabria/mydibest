<?php

declare(strict_types=1);

namespace App\Iscrizioni;

/**
 * I file caricati nei campi «file» dei moduli di prenotazione. Nel database resta il percorso di sempre (uploads/allegati_prenotazioni/<nome>,
 * più file separati da virgole); chi lo mostra scrive il collegamento ad allegato_prenotazione.php, che chiede l'accesso e controlla chi è.
 */
final class Allegati
{
    public const CARTELLA = 'uploads/allegati_prenotazioni/';

    public const PAGINA = 'allegato_prenotazione.php';

    /**
     * Il .htaccess della cartella: l'indirizzo diretto di un file (le email già spedite) rimanda alla pagina, tutto il resto è negato.
     * Niente «Require all denied»: in una cartella Apache controlla l'accesso PRIMA della riscrittura, e fermerebbe anche il rimando.
     */
    public const HTACCESS = <<<'HTACCESS'
        # Allegati delle prenotazioni: l'indirizzo diretto rimanda alla pagina che chiede l'accesso (allegato_prenotazione.php)
        RewriteEngine On
        RewriteCond %{REQUEST_URI} ^(.*)/uploads/allegati_prenotazioni/([A-Za-z0-9_.-]+)$
        RewriteRule ^ %1/allegato_prenotazione.php?f=%2 [R=302,L]
        RewriteRule ^ - [F]

        HTACCESS;

    public static function nomeValido(string $nome): bool
    {
        return preg_match('/^[A-Za-z0-9_.-]+$/D', $nome) === 1 && !str_contains($nome, '..');
    }

    /** @return list<string> le voci di un valore con più file («a, b») */
    public static function percorsi(string $valore): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $valore))));
    }

    /**
     * L'indirizzo da scrivere per un percorso salvato. $base: '' dalle pagine in radice, '../' dal pannello, l'indirizzo del sito con «/» finale
     * per email ed esportazioni. Quello che non è un allegato resta il percorso di prima.
     */
    public static function indirizzo(string $percorso, string $base = ''): string
    {
        if (!str_starts_with($percorso, self::CARTELLA)) {
            return $base . ltrim($percorso, '/');
        }

        return $base . self::PAGINA . '?f=' . rawurlencode(substr($percorso, strlen(self::CARTELLA)));
    }

    /** Un testo (cella di un'esportazione) con i percorsi degli allegati sostituiti dagli indirizzi; il resto non cambia. */
    public static function inTesto(string $valore, string $base): string
    {
        return (string) preg_replace_callback(
            '#' . preg_quote(self::CARTELLA, '#') . '[A-Za-z0-9_.-]+#',
            static fn (array $m): string => self::indirizzo($m[0], $base),
            $valore
        );
    }

    /**
     * Un valore arrivato dal modulo che nomina la cartella degli allegati. Non si accetta: i percorsi li scrive solo il caricamento del file,
     * altrimenti chiunque potrebbe scrivere nella propria prenotazione il file di un altro e risultarne titolare.
     */
    public static function scrittoAMano(string $valore): bool
    {
        return str_contains($valore, self::CARTELLA);
    }
}
