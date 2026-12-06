<?php

declare(strict_types=1);

namespace App\Risorse;

use App\Core\Orologio;

/**
 * I messaggi e la cronologia di una prenotazione a orario (R10): è la tabella prenotazioni_risorse_messaggi, e la scheda (prenotazione_risorsa.php, prenotazione_mezzo.php) legge
 * solo da lì, insieme a quando è stata inviata la prenotazione e al ritiro e alla riconsegna di un mezzo.
 *
 *  - Righe automatiche (ruolo «sistema»): le scrivono approva, rifiuta, annulla e modifica (sistema()). Il registro delle operazioni resta per il controllo, ma la cronologia non lo legge.
 *  - Messaggi (ruoli «prenotante» e «gestore»): li scrivono chi ha prenotato e chi gestisce la risorsa (amministratore, gestore dell'area, referente), con un file facoltativo
 *    (stessa cartella chiusa al web e stesse regole dei file delle richieste: AllegatiRichieste), finché la prenotazione è attiva (da approvare o confermata) e non è finita.
 *    L'altra parte riceve un'email. Chi ha solo il diritto di vedere la scheda (un altro conducente indicato) legge ma non scrive.
 *  - I file mandati con il modulo di prenotazione di un laboratorio (R12, fino a 5) sono righe «prenotante» senza testo, scritte da allegaAllaCreazione() dopo la prenotazione: stessa cartella,
 *    stesse regole, stesso scarico dei file dei messaggi. erroriAllegatiCreazione() li controlla prima di prenotare.
 *  - Il file di un messaggio lo scarica chi vede la scheda (prenotazione_risorsa_allegato.php); a tutti gli altri «File non trovato.».
 * Ogni controllo è qui, lato server: nascondere la casella non basta.
 */
final class ServizioMessaggiPrenotazione
{
    public const PRENOTANTE = 'prenotante';
    public const GESTORE = 'gestore';
    public const SISTEMA = 'sistema';

    public function __construct(
        private MessaggiPrenotazioneRepository $messaggi,
        private RisorsaRepository $risorse,
        private ServizioMezzo $mezzo,
        private PermessiRisorsa $permessi,
        private AllegatiRichieste $allegati,
        private NotificheRisorse $notifiche,
        private Orologio $orologio,
    ) {
    }

    /** La prenotazione è ancora viva (da approvare o confermata) e non è finita: si può scriverci. @param array<string, mixed> $p */
    public function aperta(array $p): bool
    {
        return in_array((string) $p['stato'], ['confermata', 'da_approvare'], true) && (int) strtotime((string) $p['fine']) >= $this->orologio->adesso()->getTimestamp();
    }

    /**
     * Con che ruolo scrive chi guarda: «gestore» se gestisce la risorsa, «prenotante» se ha fatto la prenotazione, null se può solo leggere (o niente).
     *
     * @param array<string, mixed>|null $utente
     * @param array<string, mixed> $p prenotazione con risorsa_id e pagina_id
     */
    public function ruolo(?array $utente, array $p): ?string
    {
        if ($utente === null || empty($utente['id'])) {
            return null;
        }
        if ($this->permessi->puoGestire($utente, ['id' => (int) $p['risorsa_id'], 'pagina_id' => (int) $p['pagina_id']])) {
            return self::GESTORE;
        }

        return (int) ($p['utente_id'] ?? 0) === (int) $utente['id'] ? self::PRENOTANTE : null;
    }

    /** Chi guarda può scrivere un messaggio ORA? @param array<string, mixed>|null $utente @param array<string, mixed> $p */
    public function puoScrivere(?array $utente, array $p): bool
    {
        return $this->ruolo($utente, $p) !== null && $this->aperta($p);
    }

    /**
     * Un messaggio sulla prenotazione, con al massimo un file. Ritorna il motivo per cui non si è scritto, o null.
     *
     * @param array<string, mixed>|null $utente
     * @param list<array<string, mixed>> $allegati
     */
    public function scrivi(?array $utente, string $codice, string $testo, array $allegati = []): ?string
    {
        $p = $codice !== '' ? $this->risorse->prenotazione($codice) : null;
        if ($p === null || $utente === null || !$this->mezzo->puoOperare($utente, $p)) {
            return 'Questa prenotazione non è tua.';
        }
        $ruolo = $this->ruolo($utente, $p);
        if ($ruolo === null) {
            return 'Puoi leggere questa scheda ma non scrivere: i messaggi sono tra chi ha prenotato e chi gestisce la risorsa.';
        }
        if (!$this->aperta($p)) {
            return 'La prenotazione è finita o non è più attiva: non si possono aggiungere messaggi.';
        }
        $testo = mb_substr(trim(strip_tags($testo)), 0, 3000);
        if ($testo === '' && $allegati === []) {
            return 'Scrivi un messaggio o allega un file.';
        }
        if (count($allegati) > AllegatiRichieste::MAX_PER_MESSAGGIO) {
            return 'In un messaggio puoi allegare un solo file.';
        }
        $file = $allegati[0] ?? null;
        if ($file !== null && ($e = AllegatiRichieste::errore($file)) !== null) {
            return $e;
        }
        $percorso = '';
        $nomeFile = '';
        if ($file !== null) {
            $percorso = (string) $this->allegati->salva($file);
            if ($percorso === '') {
                return 'Non sono riuscito a salvare il file: riprova.';
            }
            $nomeFile = mb_substr((string) ($file['name'] ?? 'file'), 0, 255);
        }
        $this->messaggi->aggiungi((int) $p['id'], (int) $utente['id'], self::nome($utente), $ruolo, $testo, $nomeFile, $percorso, $this->adesso());
        $this->notifiche->emailMessaggio($p, $utente, $ruolo, $testo, $nomeFile);

        return null;
    }

    /**
     * Perché i file mandati con il modulo di prenotazione non vanno (elenco vuoto = vanno bene o non ce ne sono): la risorsa non li accetta (solo i laboratori a orario), troppi file,
     * un file troppo grande o di un tipo non ammesso. La pagina lo chiede PRIMA di prenotare, così con un file sbagliato non si prenota niente.
     *
     * @param array<string, mixed> $risorsa
     * @param list<array<string, mixed>> $file
     * @return list<string>
     */
    public function erroriAllegatiCreazione(array $risorsa, array $file): array
    {
        if ($file === []) {
            return [];
        }
        if (!ServizioRisorse::chiedeDescrizioneEAllegati($risorsa)) {
            return ['Questa risorsa non accetta file allegati alla prenotazione.'];
        }

        return AllegatiRichieste::erroriElenco($file, 'alla prenotazione');
    }

    /**
     * I file del modulo di prenotazione (R12), DOPO che la prenotazione è riuscita: si salvano una volta sola (cartella chiusa, come i file dei messaggi) e ogni prenotazione creata (anche
     * una serie) ne ha una riga di chi ha prenotato, senza testo, che li porta nella cronologia della scheda: li vede e li scarica solo chi vede la scheda (allegato()). Ritorna il motivo per cui
     * i file non sono stati salvati (la prenotazione c'è lo stesso: si possono mandare dai messaggi), o null.
     *
     * @param array<string, mixed> $risorsa
     * @param array<string, mixed> $utente chi ha prenotato
     * @param list<string> $codici le prenotazioni appena create
     * @param list<array<string, mixed>> $file
     */
    public function allegaAllaCreazione(array $risorsa, array $utente, array $codici, array $file): ?string
    {
        if ($file === [] || $codici === []) {
            return null;
        }
        if (($errori = $this->erroriAllegatiCreazione($risorsa, $file)) !== []) {
            return $errori[0];
        }
        [$salvati, $errore] = $this->allegati->salvaTutti($file);
        if ($errore !== null) {
            return $errore;
        }
        $adesso = $this->adesso();
        foreach ($codici as $codice) {
            $p = $this->risorse->prenotazione($codice);
            if ($p === null || (int) ($p['utente_id'] ?? 0) !== (int) ($utente['id'] ?? 0)) {
                continue;
            }
            foreach ($salvati as [$percorso, $nome]) {
                $this->messaggi->aggiungi((int) $p['id'], (int) $utente['id'], self::nome($utente), self::PRENOTANTE, '', $nome, $percorso, $adesso);
            }
        }

        return null;
    }

    /**
     * Una riga automatica della cronologia («Approvata da Gino.», «Modificata da Gino: …»).
     *
     * @param array<string, mixed>|null $utente chi ha agito
     */
    public function sistema(int $prenotazioneId, ?array $utente, string $testo): void
    {
        $this->messaggi->aggiungi($prenotazioneId, $utente !== null ? (int) ($utente['id'] ?? 0) ?: null : null, $utente !== null ? self::nome($utente) : '', self::SISTEMA, $testo, '', '', $this->adesso());
    }

    /**
     * La nota che chi gestisce scrive insieme a una modifica: un messaggio di chi gestisce nella cronologia. L'email non parte da qui (la nota viaggia nell'email della modifica).
     *
     * @param array<string, mixed> $utente chi ha modificato
     */
    public function nota(int $prenotazioneId, array $utente, string $testo): void
    {
        $this->messaggi->aggiungi($prenotazioneId, (int) ($utente['id'] ?? 0) ?: null, self::nome($utente), self::GESTORE, $testo, '', '', $this->adesso());
    }

    /** @return list<array<string, string|null>> le righe e i messaggi di una prenotazione, in ordine di arrivo */
    public function righe(int $prenotazioneId): array
    {
        return $this->messaggi->elenco($prenotazioneId);
    }

    /**
     * Il file di un messaggio, solo se chi lo chiede vede la scheda della prenotazione: [percorso assoluto, nome con cui scaricarlo]. Null se il file non c'è o non si vede
     * (chi non c'entra non scopre nemmeno se esiste).
     *
     * @param array<string, mixed>|null $utente
     * @return array{0: string, 1: string}|null
     */
    public function allegato(?array $utente, int $messaggioId): ?array
    {
        $m = $messaggioId > 0 ? $this->messaggi->conAllegato($messaggioId) : null;
        $p = $m !== null ? $this->risorse->prenotazione((int) $m['prenotazione_id']) : null;
        if ($m === null || $p === null || $utente === null || !$this->mezzo->puoOperare($utente, $p)) {
            return null;
        }
        $percorso = $this->allegati->percorsoAssoluto((string) $m['allegato_file']);

        return $percorso !== null ? [$percorso, (string) $m['allegato_nome']] : null;
    }

    private function adesso(): string
    {
        return $this->orologio->adesso()->format('Y-m-d H:i:s');
    }

    /** @param array<string, mixed> $utente */
    private static function nome(array $utente): string
    {
        return trim((string) ($utente['nome'] ?? '') . ' ' . (string) ($utente['cognome'] ?? ''));
    }
}
