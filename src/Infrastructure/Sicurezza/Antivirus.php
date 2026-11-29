<?php

declare(strict_types=1);

namespace App\Infrastructure\Sicurezza;

/**
 * Controllo antivirus dei file caricati con clamdscan (ANTIVIRUS del .env). Se l'antivirus non c'è o non risponde il file si accetta (e, quando è
 * impostato, resta una riga nel registro degli errori); si rifiuta solo un file trovato infetto. Nel registro vanno il campo e l'indirizzo, mai il contenuto.
 * I file arrivati con una richiesta si controllano tutti all'avvio (functions.php) e di nuovo, senza una seconda scansione, in Upload::salva.
 */
final class Antivirus
{
    public const PULITO = 'pulito';
    public const INFETTO = 'infetto';
    public const NON_DISPONIBILE = 'non_disponibile';

    public const MESSAGGIO = 'Il file non è stato accettato: il controllo antivirus ha trovato un problema.';
    public const SECONDI = 30;

    /** @var array<string, true> file già risultati puliti in questa richiesta */
    private array $puliti = [];
    /** @var callable(list<string>, int): ?int */
    private $esegui;
    /** @var (callable(): ?string)|null */
    private $ip;

    /**
     * @param string $comando percorso di clamdscan; vuoto = nessun controllo
     * @param (callable(list<string>, int): ?int)|null $esegui dato il comando e i secondi, il codice di uscita (null = non partito o fermato); le prove ne danno uno finto
     * @param (callable(): ?string)|null $ip l'indirizzo di chi carica, per il registro
     */
    public function __construct(private string $comando = '', ?callable $esegui = null, ?callable $ip = null)
    {
        $this->esegui = $esegui ?? self::lancia(...);
        $this->ip = $ip;
    }

    public function configurato(): bool
    {
        return $this->comando !== '';
    }

    /** @return self::PULITO|self::INFETTO|self::NON_DISPONIBILE */
    public function controlla(string $percorso): string
    {
        if (!$this->configurato()) {
            return self::NON_DISPONIBILE;
        }
        if (isset($this->puliti[$percorso])) {
            return self::PULITO;
        }
        // argomenti in un array: niente shell. --fdpass: clamd riceve il file già aperto, anche se da solo non potrebbe leggerlo
        $codice = ($this->esegui)([$this->comando, '--no-summary', '--fdpass', $percorso], self::SECONDI);
        if ($codice === 0) {
            $this->puliti[$percorso] = true;

            return self::PULITO;
        }

        return $codice === 1 ? self::INFETTO : self::NON_DISPONIBILE;
    }

    /** Falso solo per un file infetto. */
    public function accetta(string $percorso, string $campo): bool
    {
        $esito = $this->controlla($percorso);
        if ($esito === self::INFETTO) {
            $this->scrivi('file infetto rifiutato', $campo);

            return false;
        }
        if ($esito === self::NON_DISPONIBILE && $this->configurato()) {
            $this->scrivi('non disponibile, file accettato senza controllo', $campo);
        }

        return true;
    }

    /**
     * Controlla tutti i file arrivati con la richiesta, anche quelli dei campi multipli.
     *
     * @param array<string, mixed> $files come $_FILES
     * @return string|null il nome del primo campo con un file infetto
     */
    public function campoInfetto(array $files): ?string
    {
        if (!$this->configurato()) {
            return null;
        }
        foreach ($files as $campo => $file) {
            $temporanei = [is_array($file) ? ($file['tmp_name'] ?? '') : ''];
            array_walk_recursive($temporanei, function (mixed $percorso) use (&$infetto, $campo): void {
                if (!$infetto && is_string($percorso) && $percorso !== '' && is_file($percorso) && !$this->accetta($percorso, (string) $campo)) {
                    $infetto = true;
                }
            });
            if ($infetto) {
                return (string) $campo;
            }
        }

        return null;
    }

    private function scrivi(string $cosa, string $campo): void
    {
        // il nome del campo lo sceglie chi invia: niente a capo o altri caratteri nel registro
        $campo = substr((string) preg_replace('/[^A-Za-z0-9_\-]/', '?', $campo), 0, 60);
        $ip = $this->ip !== null ? (($this->ip)() ?? 'Sconosciuto') : 'Sconosciuto';
        error_log("[Antivirus] $cosa: campo $campo, indirizzo $ip");
    }

    /** @param list<string> $comando @return int|null il codice di uscita, null se il programma non c'è, non parte o supera il tempo */
    private static function lancia(array $comando, int $secondi): ?int
    {
        if (!function_exists('proc_open') || !is_file($comando[0])) {
            return null;
        }
        $nulla = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        // un programma che non si può avviare è un caso previsto: l'avviso di PHP non serve, l'esito è «non disponibile»
        set_error_handler(static fn (): bool => true);
        try {
            $processo = proc_open($comando, [['file', $nulla, 'r'], ['file', $nulla, 'w'], ['file', $nulla, 'w']], $tubi);
        } finally {
            restore_error_handler();
        }
        if (!is_resource($processo)) {
            return null;
        }
        $fine = microtime(true) + $secondi;
        do {
            // il codice di uscita si legge qui: dopo la prima volta che risulta finito PHP 8.2 non lo ridà
            $stato = proc_get_status($processo);
            if (!$stato['running']) {
                proc_close($processo);

                return $stato['exitcode'];
            }
            usleep(20000);
        } while (microtime(true) < $fine);
        proc_terminate($processo, 9);
        proc_close($processo);

        return null;
    }
}
