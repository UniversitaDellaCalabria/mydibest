<?php

declare(strict_types=1);

namespace App\Sistema;

use App\Core\Sito;

/**
 * Le segnalazioni della Content-Security-Policy ricevute da csp_report.php: un file in cache/ (chiusa al web), una riga JSON per segnalazione,
 * al massimo MAX_RIGHE (le più vecchie si tolgono). La pagina Sistema ne mostra il conteggio delle ultime 24 ore (SaluteSito).
 */
final class SegnalazioniCsp
{
    public const FILE = 'cache/csp_segnalazioni.log';
    public const MAX_RIGHE = 1000;

    public function __construct(private Sito $sito)
    {
    }

    /** @param array{regola: string, bloccato: string, pagina: string, file: string, riga: int} $voce già ripulita da chi la riceve */
    public function aggiungi(array $voce, ?int $adesso = null): void
    {
        $f = @fopen($this->sito->radice() . '/' . self::FILE, 'c+'); // se non si può scrivere resta la riga nel registro degli errori
        if ($f === false) {
            return;
        }
        // Il blocco vale per lettura e scrittura insieme: due segnalazioni nello stesso istante non si cancellano a vicenda
        if (flock($f, LOCK_EX)) {
            $righe = preg_split('/\n/', (string) stream_get_contents($f), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $righe[] = (string) json_encode(['t' => $adesso ?? time()] + $voce, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            rewind($f);
            ftruncate($f, 0);
            fwrite($f, implode("\n", array_slice($righe, -self::MAX_RIGHE)) . "\n");
            fflush($f);
            flock($f, LOCK_UN);
        }
        fclose($f);
    }

    /** @return array{totale: int, regole: list<array{regola: string, quante: int, pagina: string}>} delle ultime 24 ore */
    public function riepilogo(?int $adesso = null): array
    {
        $file = $this->sito->radice() . '/' . self::FILE;

        return self::conta(is_file($file) ? (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [], $adesso ?? time());
    }

    /**
     * Conta le segnalazioni delle 24 ore prima di $adesso e le cinque regole violate più spesso, ognuna con la pagina che l'ha causata più volte.
     * Le righe illeggibili si saltano.
     *
     * @param list<string> $righe
     * @return array{totale: int, regole: list<array{regola: string, quante: int, pagina: string}>}
     */
    public static function conta(array $righe, int $adesso): array
    {
        $totale = 0;
        $regole = [];
        foreach ($righe as $riga) {
            $v = json_decode($riga, true);
            if (!is_array($v) || (int) ($v['t'] ?? 0) <= $adesso - 86400) {
                continue;
            }
            ++$totale;
            $regola = (string) ($v['regola'] ?? '') ?: '(regola non indicata)';
            $pagina = (string) ($v['pagina'] ?? '') ?: '(pagina non indicata)';
            $regole[$regola][$pagina] = ($regole[$regola][$pagina] ?? 0) + 1;
        }
        $elenco = [];
        foreach ($regole as $regola => $pagine) {
            arsort($pagine);
            $elenco[] = ['regola' => (string) $regola, 'quante' => array_sum($pagine), 'pagina' => (string) array_key_first($pagine)];
        }
        usort($elenco, static fn (array $a, array $b): int => $b['quante'] <=> $a['quante']);

        return ['totale' => $totale, 'regole' => array_slice($elenco, 0, 5)];
    }
}
