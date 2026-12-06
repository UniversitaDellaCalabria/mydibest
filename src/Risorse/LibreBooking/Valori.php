<?php

declare(strict_types=1);

namespace App\Risorse\LibreBooking;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Le piccole funzioni pure dell'importazione da LibreBooking (PrenotaDiBEST): niente database, niente stato, ognuna si prova da sola.
 *
 * - Le DATE di LibreBooking sono in UTC (verificato il 06/12/2026: nel cruscotto 15/12 10:00–12:00, nel database 09:00–11:00): daUtc() le porta
 *   all'ora d'Italia con DateTime, ora legale compresa (dicembre +1 ora, luglio +2).
 * - I TESTI di LibreBooking arrivano con le entità HTML («sott&#039;acqua»): testo() e testoLungo() li riportano a testo semplice.
 * - Il diario di bordo delle auto era un insieme di caselle di testo libero («12/12/2025», «9.30», «12.345», «34,5 litri»): data(), ora(), intero() e decimale()
 *   capiscono quello che si può capire e dicono «no» (null) al resto, che l'importazione tiene nelle note della tratta.
 */
final class Valori
{
    public const FUSO = 'Europe/Rome';

    /**
     * Quello che un attributo di LibreBooking diventa. «tratta_*» = una casella del diario delle auto (ora è una tratta); «testata» = «Segnalazioni e
     * osservazioni» del diario; «nota_gestore» = «Eventuali note da parte degli amministratori»; «ignora» = intestazioni e allegati che non sono campi.
     * Si riconosce dall'etichetta (non dall'id, che cambia da installazione a installazione). Vale solo per le risorse prenotate «dal… al…»: per le altre
     * un campo che si chiama «Data» è un campo come gli altri. L'ordine conta: la prima regola che corrisponde vince.
     */
    private const RUOLI_ATTRIBUTI = [
        // modello => [ruolo, vale solo per i mezzi]
        '/diar[io]+ di bordo/' => ['ignora', true],
        '/sui seguenti campioni/' => ['ignora', false],
        '/note da parte degli amministratori/' => ['nota_gestore', false],
        '/^data$/' => ['tratta_data', true],
        '/conducente/' => ['tratta_conducente', true],
        '/luogo di partenza/' => ['tratta_partenza', true],
        '/luogo di arrivo/' => ['tratta_arrivo', true],
        '/ora partenza/' => ['tratta_ora_partenza', true],
        '/ora arrivo/' => ['tratta_ora_arrivo', true],
        '/km iniziali/' => ['tratta_km_iniziali', true],
        '/km finali/' => ['tratta_km_finali', true],
        '/rifornimento|litri/' => ['tratta_litri', true],
        '/segnalazioni/' => ['testata', true],
    ];

    /** Un istante di LibreBooking (UTC, «Y-m-d H:i:s») come ora d'Italia («Y-m-d H:i:s»). */
    public static function daUtc(string $utc): string
    {
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(self::FUSO))->format('Y-m-d H:i:s');
    }

    /** Come daUtc(), ma null resta null (check-in e check-out mancanti). */
    public static function daUtcONull(?string $utc): ?string
    {
        return $utc === null || trim($utc) === '' || str_starts_with($utc, '0000') ? null : self::daUtc($utc);
    }

    /** Un'ora d'Italia («Y-m-d H:i:s») come UTC, per confrontarla con le date di LibreBooking. */
    public static function aUtc(string $locale): string
    {
        return (new DateTimeImmutable($locale, new DateTimeZone(self::FUSO)))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** Testo su una riga: entità HTML riportate a caratteri, niente tag, spazi e tabulazioni ridotti a uno. */
    public static function testo(?string $s): string
    {
        $s = html_entity_decode(strip_tags((string) $s), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', $s));
    }

    /** Testo con gli a capo conservati (descrizioni, messaggi): stessa pulizia di testo(), ma le righe restano. */
    public static function testoLungo(?string $s): string
    {
        $s = html_entity_decode(strip_tags((string) preg_replace('#<br\s*/?>#i', "\n", (string) $s)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $s = (string) preg_replace('/[ \t]+/u', ' ', str_replace("\r", '', $s));

        return trim((string) preg_replace("/\n{3,}/", "\n\n", $s));
    }

    /** Il nome in minuscolo, senza accenti né segni: per riconoscere un'etichetta scritta in modi diversi. */
    public static function normalizza(string $s): string
    {
        $s = mb_strtolower(self::testo($s));
        $s = strtr($s, ['à' => 'a', 'è' => 'e', 'é' => 'e', 'ì' => 'i', 'ò' => 'o', 'ù' => 'u']);

        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', $s));
    }

    /**
     * Cosa diventa un attributo dall'etichetta (vedi RUOLI_ATTRIBUTI); null = un campo normale.
     * Con $mezzo falso (non è una risorsa «dal… al…») i ruoli del diario non valgono: un campo «Data» è un campo come gli altri.
     */
    public static function ruoloAttributo(string $etichetta, bool $mezzo): ?string
    {
        $n = self::normalizza($etichetta);
        foreach (self::RUOLI_ATTRIBUTI as $modello => [$ruolo, $soloMezzi]) {
            if (preg_match($modello, $n) === 1 && ($mezzo || !$soloMezzi)) {
                return $ruolo;
            }
        }

        return null;
    }

    /** Il tipo di campo di LibreBooking (display_type) come tipo di campo del modulo di MyDiBEST. */
    public static function tipoCampo(int $tipoLibreBooking): string
    {
        return [1 => 'text', 2 => 'textarea', 3 => 'select', 4 => 'checkbox', 5 => 'date'][$tipoLibreBooking] ?? 'text';
    }

    /**
     * Una data scritta a mano come «12/12/2025», «12-12-25», «12.12.2025»: giorno prima del mese (come si scrive in Italia). Se ce n'è più di una
     * («12/12/2025 - 14/12/2025») vale la prima. null se non si capisce.
     */
    public static function data(string $s): ?string
    {
        if (preg_match('#(?<![\d])(\d{1,2})\s*[/\-.]\s*(\d{1,2})\s*[/\-.]\s*(\d{4}|\d{2})(?![\d])#', trim($s), $m) !== 1) {
            return null;
        }
        [$g, $me, $a] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        if ($a < 100) {
            $a += 2000;
        }

        return checkdate($me, $g, $a) ? sprintf('%04d-%02d-%02d', $a, $me, $g) : null;
    }

    /** Un'ora scritta come «9.30», «9:30», «9 .30», «09:30», «9:30 am», «15»: «HH:MM:SS»; null se non si capisce. */
    public static function ora(string $s): ?string
    {
        $s = strtolower(trim($s));
        if (preg_match('/^(\d{1,2})\s*(?:[:.]\s*(\d{2}))?\s*(am|pm)?$/', $s, $m) !== 1) {
            return null;
        }
        $h = (int) $m[1];
        $min = (int) ($m[2] ?? 0);
        if (($m[3] ?? '') === 'pm' && $h < 12) {
            $h += 12;
        }
        if (($m[3] ?? '') === 'am' && $h === 12) {
            $h = 0;
        }

        return $h > 23 || $min > 59 ? null : sprintf('%02d:%02d:00', $h, $min);
    }

    /** Un numero intero come i chilometri («123456», «123.456», «123456 km»); null se è altro. */
    public static function intero(string $s): ?int
    {
        $s = trim((string) preg_replace('/\s*km\.?$/i', '', trim($s)));
        if (preg_match('/^\d{1,3}(\.\d{3})+$/', $s) === 1) {
            $s = str_replace('.', '', $s);
        }

        return preg_match('/^\d{1,9}$/', $s) === 1 ? (int) $s : null;
    }

    /** Un numero con la virgola o il punto come i litri («34,5», «34.5», «34,5 l»); null se è altro. */
    public static function decimale(string $s): ?float
    {
        $s = trim((string) preg_replace('/\s*(litri|lt|l)\.?$/i', '', trim($s)));

        return preg_match('/^\d{1,6}([.,]\d{1,2})?$/', $s) === 1 ? (float) str_replace(',', '.', $s) : null;
    }

    /**
     * Le email valide di un testo («a@x.it, b@x.it; c@x.it»), in minuscolo e senza doppioni.
     *
     * @return list<string>
     */
    public static function emails(?string $s): array
    {
        $out = [];
        foreach (preg_split('/[,;\s]+/', strtolower(self::testo($s))) ?: [] as $e) {
            if (filter_var($e, FILTER_VALIDATE_EMAIL) !== false) {
                $out[$e] = $e;
            }
        }

        return array_values($out);
    }

    /** Chi può prenotare in MyDiBEST dai gruppi che in LibreBooking vedevano la risorsa: anche «Studenti» = tutti; solo «Dipendenti» = docenti e personale. */
    public static function accessoDaGruppi(array $nomiGruppi): string
    {
        $n = array_map(static fn (string $g): string => self::normalizza($g), $nomiGruppi);
        if (in_array('studenti', $n, true)) {
            return 'tutti';
        }

        return in_array('dipendenti', $n, true) ? 'personale' : 'tutti';
    }

    /**
     * Gli orari della settimana dalle fasce di un calendario di LibreBooking (time_blocks): per ogni giorno (1 = lunedì … 7 = domenica) le fasce prenotabili
     * (availability_code 1), con le fasce che si toccano unite in una. Un blocco senza giorno vale per tutti i giorni (come in LibreBooking); se ci sono blocchi
     * con il giorno (0 = domenica … 6 = sabato) valgono solo quelli. Il portale ha al massimo due fasce al giorno: le altre si contano in $troppe.
     * Una fascia che arriva a mezzanotte finisce alle 23:59.
     *
     * @param list<array{day_of_week: int|string|null, availability_code: int|string, start_time: string, end_time: string}> $blocchi
     * @param int $troppe fasce oltre la seconda, scartate (somma su tutti i giorni)
     * @return array<int, list<array{0: string, 1: string}>> giorno => [[dalle, alle], …] con orari «HH:MM:SS»
     */
    public static function fasce(array $blocchi, int &$troppe = 0): array
    {
        $troppe = 0;
        $conGiorno = array_filter($blocchi, static fn (array $b): bool => $b['day_of_week'] !== null && $b['day_of_week'] !== '');
        $perGiorno = [];
        foreach ($blocchi as $b) {
            if ((int) $b['availability_code'] !== 1) {
                continue;
            }
            $giorni = $conGiorno === [] ? [1, 2, 3, 4, 5, 6, 7] : (($b['day_of_week'] ?? '') === '' ? [] : [(int) $b['day_of_week'] === 0 ? 7 : (int) $b['day_of_week']]);
            foreach ($giorni as $g) {
                $perGiorno[$g][] = [substr((string) $b['start_time'], 0, 8), substr((string) $b['end_time'], 0, 8)];
            }
        }
        $fasce = [];
        foreach ($perGiorno as $g => $lista) {
            usort($lista, static fn (array $a, array $b): int => strcmp($a[0], $b[0]));
            $uniti = [];
            foreach ($lista as [$da, $a]) {
                $fine = $a === '00:00:00' ? '24:00:00' : $a;
                $ultimo = count($uniti) - 1;
                if ($ultimo >= 0 && $da <= $uniti[$ultimo][1]) {
                    $uniti[$ultimo][1] = max($uniti[$ultimo][1], $fine);
                } else {
                    $uniti[] = [$da, $fine];
                }
            }
            $troppe += max(0, count($uniti) - 2);
            $fasce[$g] = array_map(static fn (array $f): array => [$f[0], $f[1] === '24:00:00' ? '23:59:00' : $f[1]], array_slice($uniti, 0, 2));
        }
        ksort($fasce);

        return $fasce;
    }

    /**
     * Un'indisponibilità di LibreBooking (dall'inizio alla fine, ora d'Italia) come righe di risorse_chiusure: giorni interi (dalle e alle null) e, se
     * comincia o finisce a metà giornata, le ore del primo e dell'ultimo giorno a parte («dalle … fino a fine giornata», «da inizio giornata alle …»).
     * Un'indisponibilità nello stesso giorno con le ore resta una riga sola.
     *
     * @return list<array{dal: string, al: string, dalle: ?string, alle: ?string}>
     */
    public static function chiusure(string $inizio, string $fine): array
    {
        $i = new DateTimeImmutable($inizio);
        $f = new DateTimeImmutable($fine);
        if ($f <= $i) {
            return [];
        }
        $giornoI = $i->format('Y-m-d');
        // la fine a mezzanotte è la fine del giorno prima; l'ultimo secondo del giorno conta come fine giornata
        $fineGiornata = $f->format('H:i:s') === '00:00:00' || $f->format('H:i:s') >= '23:59:00';
        $giornoF = $f->format('H:i:s') === '00:00:00' ? $f->modify('-1 day')->format('Y-m-d') : $f->format('Y-m-d');
        $inizioGiornata = $i->format('H:i:s') === '00:00:00';
        $oraI = $i->format('H:i:s');
        $oraF = $fineGiornata ? '23:59:59' : $f->format('H:i:s');

        if ($giornoI === $giornoF) {
            return [['dal' => $giornoI, 'al' => $giornoI, 'dalle' => $inizioGiornata && $fineGiornata ? null : $oraI, 'alle' => $inizioGiornata && $fineGiornata ? null : $oraF]];
        }
        $righe = [];
        if (!$inizioGiornata) {
            $righe[] = ['dal' => $giornoI, 'al' => $giornoI, 'dalle' => $oraI, 'alle' => '23:59:59'];
        }
        $primoPieno = $inizioGiornata ? $giornoI : (new DateTimeImmutable($giornoI))->modify('+1 day')->format('Y-m-d');
        $ultimoPieno = $fineGiornata ? $giornoF : (new DateTimeImmutable($giornoF))->modify('-1 day')->format('Y-m-d');
        if ($primoPieno <= $ultimoPieno) {
            $righe[] = ['dal' => $primoPieno, 'al' => $ultimoPieno, 'dalle' => null, 'alle' => null];
        }
        if (!$fineGiornata) {
            $righe[] = ['dal' => $giornoF, 'al' => $giornoF, 'dalle' => '00:00:00', 'alle' => $oraF];
        }

        return $righe;
    }
}
