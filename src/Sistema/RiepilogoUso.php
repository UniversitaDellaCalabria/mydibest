<?php

declare(strict_types=1);

namespace App\Sistema;

use DateTimeImmutable;

/**
 * I conti della pagina «Uso del portale» (App\Portale\Pagine\PaginaUso) sulle righe di UsoRepository::somme(): periodo, confronto con lo stesso numero
 * di giorni subito prima, pagine, pulsanti, dispositivi, gruppi di persone e moduli. Niente database e niente HTML.
 */
final class RiepilogoUso
{
    /** Valore nell'indirizzo => come si chiama. */
    public const PERIODI = ['7' => '7 giorni', '30' => '30 giorni', '12m' => '12 mesi'];
    public const PREDEFINITO = '30';

    /** Nella divisione per gruppo di persone i numeri da 1 a SOGLIA-1 non si mostrano. */
    public const SOGLIA = 5;

    public const NIENTE_PRIMA = 'nessun dato prima';
    public const NON_CALCOLABILE = 'non calcolabile';

    public const DISPOSITIVI = ['telefono' => 'Telefono', 'computer' => 'Computer e tablet', 'app' => 'App MyDiBEST'];

    public const GRUPPI = [
        'ospite' => 'Senza accesso', 'studente' => 'Studenti', 'personale' => 'Docenti e personale', 'scuola' => 'Scuole', 'azienda' => 'Aziende ed enti',
        'esterno' => 'Esterni (scuole o aziende)', 'altro' => 'Altri con accesso', 'gestione' => 'Pagine di gestione (pannello)',
    ];

    /**
     * I giorni del periodo (oggi compreso) e lo stesso numero di giorni subito prima.
     *
     * @return array{dal: string, al: string, primaDal: string, primaAl: string}
     */
    public static function periodo(string $periodo, DateTimeImmutable $oggi): array
    {
        $oggi = $oggi->setTime(0, 0);
        $dal = match ($periodo) {
            '7' => $oggi->modify('-6 days'),
            '12m' => $oggi->modify('-12 months')->modify('+1 day'),
            default => $oggi->modify('-29 days'),
        };
        $giorni = (int) $dal->diff($oggi)->days + 1;
        $primaAl = $dal->modify('-1 day');

        return [
            'dal' => $dal->format('Y-m-d'), 'al' => $oggi->format('Y-m-d'),
            'primaDal' => $primaAl->modify('-' . ($giorni - 1) . ' days')->format('Y-m-d'), 'primaAl' => $primaAl->format('Y-m-d'),
        ];
    }

    /**
     * La variazione rispetto a prima. $confrontabile = i dati coprono tutto il periodo di prima: se no (o se prima era zero) una percentuale non
     * direbbe niente.
     */
    public static function variazione(int $ora, int $prima, bool $confrontabile): string
    {
        if (!$confrontabile || $prima <= 0) {
            return self::NIENTE_PRIMA;
        }
        if ($ora === $prima) {
            return 'uguale';
        }

        return ($ora > $prima ? '+' : '−') . (int) round(abs($ora - $prima) * 100 / $prima) . '%';
    }

    /** Da 1 a 4 il numero non si mostra: poche persone si potrebbero riconoscere. */
    public static function eNascosto(int $n): bool
    {
        return $n > 0 && $n < self::SOGLIA;
    }

    public static function numeroDiGruppo(int $n): string
    {
        return self::eNascosto($n) ? 'meno di ' . self::SOGLIA : self::numero($n);
    }

    public static function numero(int $n): string
    {
        return number_format($n, 0, ',', '.');
    }

    /** Quanti moduli iniziati su 100 arrivano in fondo (mai oltre 100: con più inviati che iniziati il conto non ha senso). */
    public static function suCento(int $iniziati, int $inviati): string
    {
        if ($inviati > $iniziati) {
            return self::NON_CALCOLABILE;
        }

        return $iniziati === 0 ? '—' : (string) intdiv($inviati * 100, $iniziati);
    }

    /**
     * Le somme di un tipo, per il campo chiesto.
     *
     * @param list<array{tipo: string, chiave: string, dispositivo: string, profilo: string, n: int}> $righe
     * @param 'chiave'|'dispositivo'|'profilo' $campo
     * @return array<string, int>
     */
    public static function totali(array $righe, string $tipo, string $campo = 'chiave'): array
    {
        $t = [];
        foreach ($righe as $r) {
            if ($r['tipo'] === $tipo) {
                $t[$r[$campo]] = ($t[$r[$campo]] ?? 0) + $r['n'];
            }
        }

        return $t;
    }

    /**
     * Le pagine aperte nel periodo, dalla più aperta: quelle pubbliche e quelle del pannello separate.
     *
     * @param list<array<string, mixed>> $ora
     * @param list<array<string, mixed>> $prima
     * @return array{pubbliche: list<array{chiave: string, n: int, prima: int, variazione: string}>, pannello: list<array{chiave: string, n: int, prima: int, variazione: string}>}
     */
    public static function pagine(array $ora, array $prima, bool $confrontabile): array
    {
        $adesso = self::totali($ora, 'pagina');
        $allora = self::totali($prima, 'pagina');
        ksort($adesso);
        arsort($adesso);
        $out = ['pubbliche' => [], 'pannello' => []];
        foreach ($adesso as $chiave => $n) {
            $chiave = (string) $chiave;
            $p = $allora[$chiave] ?? 0;
            $out[str_starts_with($chiave, 'admin/') ? 'pannello' : 'pubbliche'][] = ['chiave' => $chiave, 'n' => $n, 'prima' => $p, 'variazione' => self::variazione($n, $p, $confrontabile)];
        }

        return $out;
    }

    /**
     * I pulsanti «Cosa vuoi fare?»: quelli accesi (anche mai premuti) e quelli spenti che nel periodo sono stati premuti.
     *
     * @param list<array<string, mixed>> $ora
     * @param list<array<string, mixed>> $prima
     * @param list<array{chiave: string, acceso: bool}> $elenco PulsantiTelefono::elenco()
     * @return list<array{chiave: string, acceso: bool, n: int, prima: int, variazione: string}> dal più premuto
     */
    public static function pulsanti(array $ora, array $prima, bool $confrontabile, array $elenco): array
    {
        $adesso = self::totali($ora, 'pulsante');
        $allora = self::totali($prima, 'pulsante');
        $out = [];
        foreach ($elenco as $voce) {
            $n = $adesso[$voce['chiave']] ?? 0;
            $p = $allora[$voce['chiave']] ?? 0;
            if ($voce['acceso'] || $n > 0) {
                $out[] = ['chiave' => $voce['chiave'], 'acceso' => (bool) $voce['acceso'], 'n' => $n, 'prima' => $p, 'variazione' => self::variazione($n, $p, $confrontabile)];
            }
        }
        usort($out, static fn (array $a, array $b): int => $b['n'] <=> $a['n']);

        return $out;
    }

    /**
     * I pulsanti di «Fai subito» (ContaUso::AZIONI_RAPIDE), anche mai premuti. Stanno per conto loro: non sono pulsanti che qualcuno può spegnere.
     *
     * @param list<array<string, mixed>> $ora
     * @param list<array<string, mixed>> $prima
     * @return list<array{nome: string, n: int, prima: int, variazione: string}>
     */
    public static function azioniRapide(array $ora, array $prima, bool $confrontabile): array
    {
        $adesso = self::totali($ora, 'pulsante');
        $allora = self::totali($prima, 'pulsante');
        $out = [];
        foreach (ContaUso::AZIONI_RAPIDE as $chiave => $nome) {
            $n = $adesso[$chiave] ?? 0;
            $p = $allora[$chiave] ?? 0;
            $out[] = ['nome' => $nome, 'n' => $n, 'prima' => $p, 'variazione' => self::variazione($n, $p, $confrontabile)];
        }

        return $out;
    }

    /**
     * Le aperture di pagina per dispositivo.
     *
     * @param list<array<string, mixed>> $ora
     * @param list<array<string, mixed>> $prima
     * @return list<array{nome: string, n: int, prima: int, variazione: string}>
     */
    public static function dispositivi(array $ora, array $prima, bool $confrontabile): array
    {
        $adesso = self::totali($ora, 'pagina', 'dispositivo');
        $allora = self::totali($prima, 'pagina', 'dispositivo');
        $out = [];
        foreach (self::DISPOSITIVI as $chiave => $nome) {
            $n = $adesso[$chiave] ?? 0;
            $p = $allora[$chiave] ?? 0;
            $out[] = ['nome' => $nome, 'n' => $n, 'prima' => $p, 'variazione' => self::variazione($n, $p, $confrontabile)];
        }

        return $out;
    }

    /**
     * Le aperture di pagina per gruppo di persone, con i numeri piccoli nascosti: di quelli non si dà neanche la barra né la variazione, da cui si
     * ricaverebbero.
     *
     * @param list<array<string, mixed>> $ora
     * @param list<array<string, mixed>> $prima
     * @return list<array{nome: string, valore: string, prima: string, variazione: string, quanto: int}> quanto = il numero per la barra (0 se nascosto)
     */
    public static function gruppi(array $ora, array $prima, bool $confrontabile): array
    {
        $adesso = self::totali($ora, 'pagina', 'profilo');
        $allora = self::totali($prima, 'pagina', 'profilo');
        $out = [];
        foreach (self::GRUPPI as $chiave => $nome) {
            $n = $adesso[$chiave] ?? 0;
            $p = $allora[$chiave] ?? 0;
            if ($n === 0 && $p === 0) {
                continue;
            }
            $out[] = [
                'nome' => $nome, 'valore' => self::numeroDiGruppo($n), 'prima' => self::numeroDiGruppo($p),
                'variazione' => self::eNascosto($n) || self::eNascosto($p) ? '—' : self::variazione($n, $p, $confrontabile),
                'quanto' => self::eNascosto($n) ? 0 : $n,
            ];
        }
        // dal più numeroso; quelli nascosti in fondo, nell'ordine dell'elenco (l'ordine non deve dire quale è più grande)
        usort($out, static fn (array $a, array $b): int => $b['quanto'] <=> $a['quanto']);

        return $out;
    }

    /**
     * I cinque moduli (ContaUso::MODULI), anche quelli che nessuno ha toccato.
     *
     * @param list<array<string, mixed>> $ora
     * @param list<array<string, mixed>> $prima
     * @return list<array{chiave: string, nome: string, iniziati: int, inviati: int, primaIniziati: int, primaInviati: int, varIniziati: string, varInviati: string, suCento: string}>
     */
    public static function moduli(array $ora, array $prima, bool $confrontabile): array
    {
        $iniziati = self::totali($ora, 'modulo');
        $inviati = self::totali($ora, 'inviato');
        $iniziatiPrima = self::totali($prima, 'modulo');
        $inviatiPrima = self::totali($prima, 'inviato');
        $out = [];
        foreach (ContaUso::MODULI as $chiave => $nome) {
            $a = $iniziati[$chiave] ?? 0;
            $b = $inviati[$chiave] ?? 0;
            $pa = $iniziatiPrima[$chiave] ?? 0;
            $pb = $inviatiPrima[$chiave] ?? 0;
            $out[] = [
                'chiave' => $chiave, 'nome' => $nome, 'iniziati' => $a, 'inviati' => $b, 'primaIniziati' => $pa, 'primaInviati' => $pb,
                'varIniziati' => self::variazione($a, $pa, $confrontabile), 'varInviati' => self::variazione($b, $pb, $confrontabile),
                'suCento' => self::suCento($a, $b),
            ];
        }

        return $out;
    }
}
