<?php

declare(strict_types=1);

namespace App\Risorse;

/**
 * Gli stati di una richiesta a un laboratorio a campioni (tabella richieste_risorse) e chi può fare cosa in ciascuno. Classe pura: nessun database,
 * nessuna email; la regola sta qui e ServizioRichieste la applica, così pagina, servizio e prove parlano della stessa tabella.
 *
 * Il percorso: inviata → (referente) «prendi in carico», con la data di consegna stimata → presa_in_carico → (referente) «inizia» → in_lavorazione →
 * (referente) «pronta» → pronta → (referente o richiedente) «chiudi» → chiusa. In presa_in_carico e in_lavorazione il referente può «aggiornare la stima»
 * (lo stato non cambia). «Respingi» (referente, con il motivo) da inviata e presa_in_carico; «annulla» (richiedente) da inviata e presa_in_carico.
 * Da chiusa, respinta e annullata non si esce.
 *
 * «Referente» qui è chi gestisce la risorsa (PermessiRisorsa::puoGestire): referente, gestore dell'area, amministratore.
 */
final class StatiRichiesta
{
    public const RICHIEDENTE = 'richiedente';
    public const REFERENTE = 'referente';

    /** stato => [etichetta, classe del badge (Bootstrap), colore del bordo/tinta] */
    public const STATI = [
        'inviata' => ['Inviata', 'bg-warning text-dark', '#b45309'],
        'presa_in_carico' => ['Presa in carico', 'bg-info text-dark', '#0369a1'],
        'in_lavorazione' => ['In lavorazione', 'bg-primary', '#1d4ed8'],
        'pronta' => ['Pronta', 'bg-success', '#15803d'],
        'chiusa' => ['Chiusa', 'bg-secondary', '#475569'],
        'respinta' => ['Respinta', 'bg-danger', '#b91c1c'],
        'annullata' => ['Annullata', 'bg-secondary', '#64748b'],
    ];

    /** azione => [stati di partenza, stato di arrivo (null = lo stato non cambia), ruoli ammessi, testo del pulsante] */
    public const AZIONI = [
        'prendi_in_carico' => [['inviata'], 'presa_in_carico', [self::REFERENTE], 'Prendi in carico'],
        'inizia' => [['presa_in_carico'], 'in_lavorazione', [self::REFERENTE], 'Inizia la lavorazione'],
        'pronta' => [['in_lavorazione'], 'pronta', [self::REFERENTE], 'Segna come pronta'],
        'chiudi' => [['pronta'], 'chiusa', [self::REFERENTE, self::RICHIEDENTE], 'Chiudi la richiesta'],
        'aggiorna_stima' => [['presa_in_carico', 'in_lavorazione'], null, [self::REFERENTE], 'Aggiorna la stima'],
        'respingi' => [['inviata', 'presa_in_carico'], 'respinta', [self::REFERENTE], 'Respingi'],
        'annulla' => [['inviata', 'presa_in_carico'], 'annullata', [self::RICHIEDENTE], 'Annulla la richiesta'],
    ];

    /** Gli stati da cui non si esce. */
    public const FINALI = ['chiusa', 'respinta', 'annullata'];

    /** Gli stati in cui la richiesta ha una data di consegna stimata ancora da onorare o da ritirare: sono quelli che il calendario mostra sulla data. */
    public const CON_CONSEGNA = ['presa_in_carico', 'in_lavorazione', 'pronta'];

    /**
     * I filtri degli elenchi di richieste (conteggi cliccabili in «Gestisci la risorsa»): chiave => [etichetta, stati]. «aperte» è quello di partenza;
     * «tutte» non filtra.
     */
    public const GRUPPI = [
        'aperte' => ['Aperte', ['inviata', 'presa_in_carico', 'in_lavorazione', 'pronta']],
        'inviate' => ['Inviate', ['inviata']],
        'in_carico' => ['In carico', ['presa_in_carico']],
        'in_lavorazione' => ['In lavorazione', ['in_lavorazione']],
        'pronte' => ['Pronte', ['pronta']],
        'chiuse' => ['Chiuse, respinte, annullate', ['chiusa', 'respinta', 'annullata']],
        'tutte' => ['Tutte', ['inviata', 'presa_in_carico', 'in_lavorazione', 'pronta', 'chiusa', 'respinta', 'annullata']],
    ];

    /** La chiave di un filtro valida (quella di partenza se non lo è). */
    public static function gruppo(string $chiave): string
    {
        return isset(self::GRUPPI[$chiave]) ? $chiave : 'aperte';
    }

    public static function etichetta(string $stato): string
    {
        return self::STATI[$stato][0] ?? $stato;
    }

    public static function classeBadge(string $stato): string
    {
        return self::STATI[$stato][1] ?? 'bg-secondary';
    }

    public static function colore(string $stato): string
    {
        return self::STATI[$stato][2] ?? '#475569';
    }

    public static function eFinale(string $stato): bool
    {
        return in_array($stato, self::FINALI, true);
    }

    /** Si può scrivere un messaggio finché la richiesta non è finita. */
    public static function siPuoScrivere(string $stato): bool
    {
        return isset(self::STATI[$stato]) && !self::eFinale($stato);
    }

    /** Chi ha il ruolo $ruolo può fare l'azione $azione quando la richiesta è nello stato $da? */
    public static function puo(string $da, string $azione, string $ruolo): bool
    {
        $a = self::AZIONI[$azione] ?? null;

        return $a !== null && in_array($da, $a[0], true) && in_array($ruolo, $a[2], true);
    }

    /** Lo stato in cui porta l'azione; null se lo stato resta quello di prima (aggiorna_stima) o se l'azione non esiste. */
    public static function verso(string $azione): ?string
    {
        return self::AZIONI[$azione][1] ?? null;
    }

    public static function testoPulsante(string $azione): string
    {
        return self::AZIONI[$azione][3] ?? $azione;
    }

    /**
     * Le azioni permesse nello stato $stato a chi ha UNO dei ruoli dati, nell'ordine in cui si mostrano i pulsanti (annulla e respingi in fondo).
     *
     * @param list<string> $ruoli
     * @return list<string>
     */
    public static function azioniPer(string $stato, array $ruoli): array
    {
        $out = [];
        foreach (array_keys(self::AZIONI) as $azione) {
            foreach ($ruoli as $ruolo) {
                if (self::puo($stato, $azione, $ruolo)) {
                    $out[] = $azione;
                    break;
                }
            }
        }

        return $out;
    }

    /** Azioni che chiedono la data stimata. */
    public static function chiedeLaData(string $azione): bool
    {
        return in_array($azione, ['prendi_in_carico', 'aggiorna_stima'], true);
    }

    /** Azioni che chiedono un motivo obbligatorio. */
    public static function chiedeIlMotivo(string $azione): bool
    {
        return $azione === 'respingi';
    }
}
