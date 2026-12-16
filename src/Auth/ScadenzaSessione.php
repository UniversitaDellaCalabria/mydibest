<?php

declare(strict_types=1);

namespace App\Auth;

/**
 * La sessione scade dopo 2 ore senza attività: su un computer di laboratorio la persona dopo non deve restare collegata come quella prima.
 * Qui c'è solo la regola (nessun accesso a sessione, cookie o intestazioni): la applica inc/scadenza_sessione.php, caricata da config.php.
 */
final class ScadenzaSessione
{
    public const DURATA_SECONDI = 7200;
    public const CHIAVE = 'ultima_attivita';
    public const AVVISO = 'Per sicurezza sei uscito dopo 2 ore senza attività. Accedi di nuovo.';
    /** In sessione dopo la scadenza, finché non si è passati da esci.php (che chiude anche la sessione SAML). */
    public const DA_CHIUDERE = 'scadenza_da_chiudere';

    /** Passate più di 2 ore: la persona esce. */
    public const SCADUTA = 'scaduta';
    /** Richiesta fatta dalla persona: si segna l'ora. */
    public const ATTIVITA = 'attivita';
    /** Non è entrato nessuno, oppure è un controllo che la pagina fa da sola: l'ora resta com'è. */
    public const NIENTE = 'niente';

    /**
     * Richieste che le pagine fanno da sole a intervalli: non contano come attività, altrimenti una scheda dimenticata aperta terrebbe la sessione per sempre.
     * script (basename) => quando è un controllo automatico: '' sempre · 'lettura' se non è un POST · nome di un parametro («nome» o «nome=valore») in una lettura.
     * Per le chat e le notifiche tutte le GET sono sole letture; le azioni (invia, prendi, chiudi, iscrivi…) sono POST e contano.
     */
    private const CONTROLLI_AUTOMATICI = [
        'api_unread.php'          => '',               // numero dei messaggi nel pannello, ogni 30 secondi
        'chi-sono'                => 'lettura',        // API dell'app Android (numero sulla barra): passa da nucleo.php, conta l'indirizzo
        'azioni'                  => 'lettura',        // API dell'app Android (pulsanti della Home): come sopra
        'segnalazione'            => 'auto=1',         // app: lo stato di un SOS che si aggiorna da solo (api/app/v1/sos/segnalazione)
        'interventi'              => 'auto=1',         // app: la coda degli interventi SOS che si aggiorna da sola
        'notifiche'               => 'auto=1',         // app: l'elenco degli avvisi riletto perché è arrivata una notifica
        'csp_report.php'          => '',               // segnalazioni che il browser manda da solo
        'conta_uso.php'           => '',               // il conteggio d'uso che assets/js/uso.js manda da solo
        'push_ajax.php'           => 'lettura',
        'push_persona_ajax.php'   => 'lettura',
        'assistenza_ajax.php'     => 'lettura',        // vale per admin/assistenza_ajax.php e per assistenza_ajax.php
        'scanner.php'             => 'ajax=stato',     // contatore dei check-in, ogni 5 secondi
        'sos.php'                 => 'frammento',      // stato della segnalazione, ogni 20 secondi
        'sos_interventi.php'      => 'frammento',      // coda degli interventi, ogni 30 secondi
    ];

    /**
     * Le richieste di soli dati PUBBLICI, che a sessione scaduta vanno avanti invece di ricevere 401: l'identità è già stata tolta, quindi
     * rispondono come a chi non è entrato (il segno «da chiudere» resta: la prima pagina aperta passa comunque dall'uscita).
     */
    public static function pubblicaAncheScaduta(string $percorso, string $metodo): bool
    {
        return strtoupper($metodo) === 'GET' && str_ends_with($percorso, '/api/app/v1/azioni');
    }

    /**
     * @param array<string, mixed> $sessione $_SESSION
     * @param array<array-key, mixed> $query $_GET
     * @return self::SCADUTA|self::ATTIVITA|self::NIENTE
     */
    public static function valuta(array $sessione, int $ora, string $script, string $metodo = 'GET', array $query = []): string
    {
        if (empty($sessione['utente_id'])) {
            return empty($sessione[self::DA_CHIUDERE]) ? self::NIENTE : self::SCADUTA; // l'uscita completa non è ancora stata fatta
        }
        $ultima = $sessione[self::CHIAVE] ?? null;
        if ($ultima === null) {
            return self::ATTIVITA; // appena entrato: il conto parte adesso
        }
        if ($ora - (int) $ultima > self::DURATA_SECONDI) {
            return self::SCADUTA;
        }

        return self::automatica($script, $metodo, $query) ? self::NIENTE : self::ATTIVITA;
    }

    /**
     * true se la richiesta vuole dei dati e non una pagina: un rimando a esci.php non verrebbe mostrato a nessuno (e il Single Log-Out non
     * partirebbe). Le intestazioni sono quelle della guardia della simulazione; in più Sec-Fetch-Mode, perché molte fetch() del portale non
     * ne mandano altre: il browser scrive «navigate» solo quando si apre una pagina.
     *
     * @param array<array-key, mixed> $server $_SERVER
     */
    public static function chiedeDati(array $server): bool
    {
        $chi = (string) ($server['HTTP_X_REQUESTED_WITH'] ?? '');
        if ($chi === 'XMLHttpRequest' || stripos((string) ($server['HTTP_ACCEPT'] ?? ''), 'json') !== false) {
            return true;
        }
        // Con Sec-Fetch comanda il browser: un'apertura di pagina lo resta anche se la WebView dell'app Android aggiunge
        // X-Requested-With (col nome dell'app) a ogni richiesta
        $modo = (string) ($server['HTTP_SEC_FETCH_MODE'] ?? '');

        return $modo !== '' ? $modo !== 'navigate' : $chi !== '';
    }

    /** L'uscita completa, dalla radice del portale (le pagine del pannello stanno in /admin): stesso calcolo di config.php per csp_report.php. */
    public static function indirizzoUscita(string $script): string
    {
        return preg_replace('#/admin$#', '', rtrim(str_replace('\\', '/', dirname($script)), '/')) . '/esci.php?scaduta=1';
    }

    /** @return list<string> le chiavi di sessione che alla scadenza si tolgono */
    public static function chiaviDaTogliere(): array
    {
        return [...SimulazioneAccesso::CHIAVI_IDENTITA, SimulazioneAccesso::CHIAVE, 'accesso_sso_loggato', self::CHIAVE];
    }

    /** @param array<array-key, mixed> $query */
    private static function automatica(string $script, string $metodo, array $query): bool
    {
        $quando = self::CONTROLLI_AUTOMATICI[basename($script)] ?? null;
        if ($quando === null) {
            return false;
        }
        if ($quando === '') {
            return true;
        }
        if (strtoupper($metodo) === 'POST') {
            return false;
        }
        if ($quando === 'lettura') {
            return true;
        }
        [$nome, $valore] = array_pad(explode('=', $quando, 2), 2, null);

        return isset($query[$nome]) && ($valore === null || $query[$nome] === $valore);
    }
}
