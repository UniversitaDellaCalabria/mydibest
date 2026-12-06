<?php

declare(strict_types=1);

namespace App\Risorse;

use App\Core\Orologio;

/**
 * Le richieste ai laboratori a campioni (risorse con modalita = 'richiesta'): tutta la logica sta qui, le pagine (richiesta_risorsa.php,
 * richiesta_allegato.php) leggono il modulo, chiamano il servizio e disegnano.
 *
 *  - crea(): controlla la risorsa (attiva, a richiesta, aperta a chi chiede), titolo, numero di campioni, i campi personalizzati e i file (fino a 5), poi
 *    scrive la richiesta (stato «inviata») e la prima riga della cronologia, e avvisa i referenti;
 *  - azione(): l'unico modo di cambiare stato. La regola è di StatiRichiesta; qui si decide che ruolo ha chi agisce (referente = chi gestisce la risorsa,
 *    PermessiRisorsa::puoGestire; richiedente = chi l'ha inviata), si controllano data stimata e motivo, si cambia lo stato solo se la richiesta è ancora
 *    nello stato che chi agisce vedeva, si scrive la cronologia (una riga automatica col cambio di stato e, se c'è, la nota scritta da chi agisce) e si manda l'email;
 *  - messaggio(): una riga di chi ha chiesto o del referente, con un file facoltativo, finché la richiesta non è finita;
 *  - chi vede una richiesta: chi l'ha inviata e chi gestisce la risorsa, nessun altro (puoVedere); i file idem (allegato).
 * Ogni controllo di permesso è qui, lato server: nascondere un pulsante non basta.
 */
final class ServizioRichieste
{
    /** Quanto avanti può essere la data di consegna stimata. */
    private const MAX_GIORNI_STIMA = 730;

    public function __construct(
        private RichiestaRisorsaRepository $richieste,
        private ServizioRisorse $servizio,
        private ServizioCampiRisorsa $campi,
        private PermessiRisorsa $permessi,
        private AllegatiRichieste $allegati,
        private NotificheRichieste $notifiche,
        private Orologio $orologio,
        private ServizioServiziRisorsa $servizi,
        private RisorsaRepository $risorse,
    ) {
    }

    // ───────────────────────────── Chi è chi ─────────────────────────────

    /**
     * I ruoli di chi guarda rispetto a una richiesta: «referente» se gestisce la risorsa, «richiedente» se l'ha inviata (può essere tutti e due; nessuno =
     * non la vede).
     *
     * @param array<string, mixed>|null $utente
     * @param array<string, mixed> $richiesta riga di RichiestaRisorsaRepository (con risorsa_id e pagina_id)
     * @return list<string>
     */
    public function ruoli(?array $utente, array $richiesta): array
    {
        $uid = (int) ($utente['id'] ?? 0);
        if ($utente === null || $uid <= 0) {
            return [];
        }
        $ruoli = [];
        if ($this->permessi->puoGestire($utente, ['id' => (int) $richiesta['risorsa_id'], 'pagina_id' => (int) ($richiesta['pagina_id'] ?? 0)])) {
            $ruoli[] = StatiRichiesta::REFERENTE;
        }
        if ($uid === (int) ($richiesta['utente_id'] ?? 0)) {
            $ruoli[] = StatiRichiesta::RICHIEDENTE;
        }

        return $ruoli;
    }

    /** @param array<string, mixed>|null $utente @param array<string, mixed> $richiesta */
    public function puoVedere(?array $utente, array $richiesta): bool
    {
        return $this->ruoli($utente, $richiesta) !== [];
    }

    /**
     * Chi può inviare una richiesta a una risorsa: la stessa regola di chi può prenotarla (accesso della risorsa; chi gestisce l'area può sempre).
     *
     * @param array<string, mixed> $risorsa
     * @param array<string, mixed>|null $utente
     */
    public function puoInviare(array $risorsa, ?array $utente): bool
    {
        return $this->servizio->puoPrenotare($risorsa, $utente);
    }

    /**
     * L'area della risorsa è aperta a chi guarda: visibile a tutti, oppure nascosta ma gestita da chi guarda (amministratore o gestore dell'area),
     * che così prova le richieste prima di renderla visibile.
     *
     * @param array<string, mixed> $risorsa
     * @param array<string, mixed>|null $area riga di pagine_eventi
     * @param array<string, mixed>|null $utente
     */
    public function areaAperta(array $risorsa, ?array $area, ?array $utente): bool
    {
        return $area !== null && ((int) ($area['visibile'] ?? 1) === 1 || $this->permessi->gestisceLArea($utente, $risorsa));
    }

    // ───────────────────────────── Creare ─────────────────────────────

    /**
     * Invia una richiesta. $post è il modulo (titolo, numero_campioni, descrizione, campo_cN), $allegati i file già separati (AllegatiRichieste::elenco).
     * Se qualcosa non va non si scrive niente (né richiesta né file) e tornano tutti gli errori insieme.
     *
     * @param array<string, string|null> $risorsa riga di RisorsaRepository::perId
     * @param array<string, mixed> $utente
     * @param array<string, mixed> $post
     * @param list<array<string, mixed>> $allegati
     * @return array{errori: list<string>, codice: ?string}
     */
    public function crea(array $risorsa, array $utente, array $post, array $allegati = []): array
    {
        $errori = [];
        if (!(int) ($risorsa['attiva'] ?? 0) || (string) ($risorsa['modalita'] ?? 'orario') !== 'richiesta') {
            return ['errori' => ['Questa risorsa non riceve richieste.'], 'codice' => null];
        }
        if (!$this->puoInviare($risorsa, $utente)) {
            return ['errori' => ['Non sei abilitato a inviare richieste a questa risorsa.'], 'codice' => null];
        }
        $titolo = mb_substr(trim(strip_tags(self::testo($post, 'titolo'))), 0, 200);
        if ($titolo === '') {
            $errori[] = 'Scrivi in breve cosa chiedi.';
        }
        // Numero di campioni (una richiesta lo chiede sempre) e servizi o analisi scelti (R8): li legge e li controlla ServizioServiziRisorsa, contro l'elenco della risorsa
        $letto = $this->servizi->leggi($risorsa, $post);
        $errori = array_merge($errori, $letto['errori']);
        $descrizione = mb_substr(trim(strip_tags(self::testo($post, 'descrizione'))), 0, 5000);
        [$valori, $erroriCampi] = $this->campi->leggi($this->campi->campi($risorsa), $post);
        $errori = array_merge($errori, $erroriCampi);
        $errori = array_merge($errori, AllegatiRichieste::erroriElenco($allegati, 'alla richiesta'));
        if ($errori !== []) {
            return ['errori' => $errori, 'codice' => null];
        }

        // Prima i file (se uno non si salva si toglie quello che c'era e non si scrive niente), poi la richiesta
        [$salvati, $erroreSalvataggio] = $this->allegati->salvaTutti($allegati);
        if ($erroreSalvataggio !== null) {
            return ['errori' => [$erroreSalvataggio], 'codice' => null];
        }
        $adesso = $this->adesso();
        $codice = $this->nuovoCodice();
        $id = $this->richieste->crea([
            'risorsa_id' => (int) $risorsa['id'], 'utente_id' => (int) $utente['id'], 'nome' => (string) ($utente['nome'] ?? ''), 'cognome' => (string) ($utente['cognome'] ?? ''),
            'email' => strtolower((string) ($utente['email'] ?? '')), 'codice' => $codice, 'titolo' => $titolo, 'numero_campioni' => (int) $letto['campioni'], 'descrizione' => $descrizione, 'valori_json' => $valori,
        ], $adesso);
        if ($id <= 0) {
            foreach ($salvati as [$p]) {
                $this->allegati->elimina($p);
            }

            return ['errori' => ['Non sono riuscito a registrare la richiesta: riprova tra poco.'], 'codice' => null];
        }
        $this->servizi->salvaPerRichiesta($id, $letto['scelte']);
        $chi = self::nome($utente);
        $this->richieste->aggiungiMessaggio($id, (int) $utente['id'], $chi, 'sistema', 'Richiesta inviata.', 'inviata', '', '', $adesso);
        foreach ($salvati as [$percorso, $nome]) {
            $this->richieste->aggiungiMessaggio($id, (int) $utente['id'], $chi, StatiRichiesta::RICHIEDENTE, '', null, $nome, $percorso, $adesso);
        }
        $q = $this->richieste->perId($id);
        if ($q !== null) {
            $this->notifiche->nuova($q, $utente);
        }

        return ['errori' => [], 'codice' => $codice];
    }

    // ───────────────────────────── Cambiare stato ─────────────────────────────

    /**
     * Un'azione sulla richiesta (StatiRichiesta::AZIONI). $dati: consegna (Y-m-d, per prendi_in_carico e aggiorna_stima), motivo (per respingi), nota (facoltativa).
     * Ritorna il motivo per cui non si è fatto niente, o null se è fatta.
     *
     * @param array<string, mixed> $utente
     * @param array<string, mixed> $dati
     */
    public function azione(array $utente, int $id, string $azione, array $dati = []): ?string
    {
        $q = $id > 0 ? $this->richieste->perId($id) : null;
        if ($q === null) {
            return 'Richiesta non trovata.';
        }
        $ruoli = $this->ruoli($utente, $q);
        if ($ruoli === []) {
            return 'Non puoi agire su questa richiesta.';
        }
        $ruolo = null;
        foreach ($ruoli as $r) {
            if (StatiRichiesta::puo((string) $q['stato'], $azione, $r)) {
                $ruolo = $r;
                break;
            }
        }
        if ($ruolo === null) {
            return StatiRichiesta::eFinale((string) $q['stato']) ? 'La richiesta è ' . mb_strtolower(StatiRichiesta::etichetta((string) $q['stato'])) . ': non si può più cambiare.' : 'Questa azione non è permessa nello stato attuale della richiesta.';
        }
        $nota = mb_substr(trim(strip_tags(self::testo($dati, 'nota'))), 0, 1000);
        $data = null;
        if (StatiRichiesta::chiedeLaData($azione)) {
            $data = $this->dataValida(self::testo($dati, 'consegna'));
            if ($data === null) {
                return 'Indica la data di consegna stimata (da oggi in poi, entro due anni).';
            }
            if ($azione === 'aggiorna_stima' && $data === (string) $q['consegna_stimata']) {
                return 'La data stimata è già questa.';
            }
        }
        $motivo = '';
        if (StatiRichiesta::chiedeIlMotivo($azione)) {
            $motivo = mb_substr(trim(strip_tags(self::testo($dati, 'motivo'))), 0, 500);
            if ($motivo === '') {
                return 'Scrivi il motivo: chi ha chiesto lo leggerà.';
            }
        }

        $adesso = $this->adesso();
        $da = (string) $q['stato'];
        $nuovo = StatiRichiesta::verso($azione);
        $dataPrima = (string) $q['consegna_stimata'];
        $chi = self::nome($utente);
        if ($nuovo === null) {
            $riuscita = $this->richieste->cambiaStima($id, $da, (string) $data, $adesso);
        } else {
            $campi = [];
            if ($azione === 'prendi_in_carico') {
                $campi = ['consegna_stimata' => $data, 'preso_da' => mb_substr($chi, 0, 200)];
            } elseif ($azione === 'respingi') {
                $campi = ['motivo_rifiuto' => $motivo];
            }
            if (StatiRichiesta::eFinale($nuovo)) {
                $campi['chiusa_il'] = $adesso;
            }
            $riuscita = $this->richieste->cambiaStato($id, $da, $nuovo, $adesso, $campi);
        }
        if (!$riuscita) {
            return 'La richiesta è stata cambiata da qualcun altro nel frattempo: ricarica la pagina.';
        }

        $frase = match ($azione) {
            'prendi_in_carico' => "Presa in carico da $chi. Consegna stimata: " . self::data((string) $data) . '.',
            'inizia' => "Lavorazione iniziata da $chi.",
            'pronta' => "Segnata come pronta da $chi.",
            'chiudi' => "Richiesta chiusa da $chi.",
            'aggiorna_stima' => 'Stima cambiata dal ' . self::data($dataPrima) . ' al ' . self::data((string) $data) . " ($chi).",
            'respingi' => "Richiesta respinta da $chi. Motivo: $motivo",
            default => "Richiesta annullata da $chi.",
        };
        $this->richieste->aggiungiMessaggio($id, (int) $utente['id'], $chi, 'sistema', $frase, $nuovo, '', '', $adesso);
        if ($nota !== '') {
            $this->richieste->aggiungiMessaggio($id, (int) $utente['id'], $chi, $ruolo, $nota, null, '', '', $adesso);
        }
        $dopo = $this->richieste->perId($id);
        if ($dopo !== null) {
            if ($azione === 'annulla') {
                $this->notifiche->annullata($dopo, $nota, $utente);
            } else {
                $this->notifiche->cambioStato($dopo, $azione, $nota, $azione === 'aggiorna_stima' ? $dataPrima : null, $utente);
            }
        }

        return null;
    }

    // ───────────────────────────── Modificare (R10) ─────────────────────────────

    /**
     * Chi gestisce la risorsa (il referente: PermessiRisorsa::puoGestire) può cambiare servizi, quantità, numero di campioni e consegna stimata in ogni stato non finito.
     * Chi ha chiesto non modifica: scrive un messaggio o annulla.
     *
     * @param array<string, mixed>|null $utente
     * @param array<string, mixed> $richiesta
     */
    public function puoModificare(?array $utente, array $richiesta): bool
    {
        return in_array(StatiRichiesta::REFERENTE, $this->ruoli($utente, $richiesta), true) && !StatiRichiesta::eFinale((string) $richiesta['stato']);
    }

    /**
     * Modifica la richiesta senza cambiarne lo stato. $post: sv_scelto[ID], sv_qta[ID], numero_campioni, consegna (Y-m-d, facoltativa: vuota = non si tocca), nota (facoltativa).
     * Servizi e campioni passano dallo stesso controllo del modulo di richiesta (ServizioServiziRisorsa::leggi); la consegna, se cambia, dalla stessa regola della presa in carico.
     * Prima si controlla tutto, poi si scrive: con un errore non resta scritto niente. Una riga automatica nella cronologia («Modificata da…» con il prima e il dopo), la nota come
     * messaggio del referente e l'email a chi ha chiesto (non a chi modifica, se ha chiesto lui). Ritorna gli errori (vuoto = fatta).
     *
     * @param array<string, mixed> $utente
     * @param array<string, mixed> $post
     * @return list<string>
     */
    public function modifica(array $utente, int $id, array $post): array
    {
        $q = $id > 0 ? $this->richieste->perId($id) : null;
        if ($q === null) {
            return ['Richiesta non trovata.'];
        }
        if (!in_array(StatiRichiesta::REFERENTE, $this->ruoli($utente, $q), true)) {
            return ['La richiesta la modifica solo chi gestisce la risorsa. Se l\'hai fatta tu puoi scrivere un messaggio o annullarla.'];
        }
        if (StatiRichiesta::eFinale((string) $q['stato'])) {
            return ['La richiesta è ' . mb_strtolower(StatiRichiesta::etichetta((string) $q['stato'])) . ': non si può più modificare.'];
        }
        $risorsa = $this->risorse->perId((int) $q['risorsa_id']);
        if ($risorsa === null) {
            return ['La risorsa non esiste più.'];
        }
        $errori = [];
        $letto = $this->servizi->leggi($risorsa, $post);
        $errori = array_merge($errori, $letto['errori']);

        // Consegna stimata: vuota = non si tocca; se cambia vale la regola della presa in carico (da oggi in poi, entro due anni)
        $consegnaPrima = (string) ($q['consegna_stimata'] ?? '');
        $consegna = trim(self::testo($post, 'consegna'));
        $consegnaNuova = null;
        if ($consegna !== '' && $consegna !== $consegnaPrima) {
            $consegnaNuova = $this->dataValida($consegna);
            if ($consegnaNuova === null) {
                $errori[] = 'La consegna stimata dev\'essere una data da oggi in poi, entro due anni.';
            }
        }
        if ($errori !== []) {
            return $errori;
        }

        // Cosa cambia (il prima e il dopo)
        $cambi = [];
        $prima = $this->servizi->dellaRichiesta($id);
        if (ServizioServiziRisorsa::testo($prima) !== ServizioServiziRisorsa::testo($letto['scelte'])) {
            $cambi[] = ['Servizi e analisi', ServizioServiziRisorsa::testo($prima), ServizioServiziRisorsa::testo($letto['scelte'])];
        }
        $campioni = (int) $letto['campioni'];
        if ($campioni !== (int) $q['numero_campioni']) {
            $cambi[] = ['Campioni', (string) (int) $q['numero_campioni'], (string) $campioni];
        }
        if ($consegnaNuova !== null) {
            $cambi[] = ['Consegna stimata', self::data($consegnaPrima), self::data($consegnaNuova)];
        }
        if ($cambi === []) {
            return ['Non hai cambiato niente. Per scrivere a chi ha chiesto usa i messaggi.'];
        }
        $nota = mb_substr(trim(strip_tags(self::testo($post, 'nota'))), 0, 1000);

        // Si scrive: prima il numero di campioni e la consegna (solo se la richiesta è ancora nello stato che si vedeva), poi i servizi
        $adesso = $this->adesso();
        if (!$this->richieste->aggiornaContenuto($id, (string) $q['stato'], $campioni, $consegnaNuova, $adesso)) {
            return ['La richiesta è stata cambiata da qualcun altro nel frattempo: ricarica la pagina.'];
        }
        $this->servizi->salvaPerRichiesta($id, $letto['scelte']);
        $chi = self::nome($utente);
        $this->richieste->aggiungiMessaggio($id, (int) $utente['id'], $chi, 'sistema', 'Modificata da ' . $chi . '. ' . Cambiamenti::testo($cambi), null, '', '', $adesso);
        if ($nota !== '') {
            $this->richieste->aggiungiMessaggio($id, (int) $utente['id'], $chi, StatiRichiesta::REFERENTE, $nota, null, '', '', $adesso);
        }
        $dopo = $this->richieste->perId($id);
        if ($dopo !== null) {
            $this->notifiche->modificata($dopo, Cambiamenti::html($cambi), $nota, $utente);
        }

        return [];
    }

    // ───────────────────────────── Messaggi ─────────────────────────────

    /**
     * Un messaggio sulla richiesta, con al massimo un file. Ritorna il motivo per cui non si è scritto, o null.
     *
     * @param array<string, mixed> $utente
     * @param list<array<string, mixed>> $allegati
     */
    public function messaggio(array $utente, int $id, string $testo, array $allegati = []): ?string
    {
        $q = $id > 0 ? $this->richieste->perId($id) : null;
        if ($q === null) {
            return 'Richiesta non trovata.';
        }
        $ruoli = $this->ruoli($utente, $q);
        if ($ruoli === []) {
            return 'Non puoi scrivere su questa richiesta.';
        }
        if (!StatiRichiesta::siPuoScrivere((string) $q['stato'])) {
            return 'La richiesta è ' . mb_strtolower(StatiRichiesta::etichetta((string) $q['stato'])) . ': non si possono aggiungere messaggi.';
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
        $ruolo = in_array(StatiRichiesta::REFERENTE, $ruoli, true) ? StatiRichiesta::REFERENTE : StatiRichiesta::RICHIEDENTE;
        $adesso = $this->adesso();
        $this->richieste->aggiungiMessaggio($id, (int) $utente['id'], self::nome($utente), $ruolo, $testo, null, $nomeFile, $percorso, $adesso);
        $this->richieste->tocca($id, $adesso);
        $this->notifiche->messaggio($q, $utente, $ruolo, $testo, $nomeFile);

        return null;
    }

    // ───────────────────────────── Leggere ─────────────────────────────

    /** @return array<string, string|null>|null */
    public function perCodice(string $codice): ?array
    {
        return $codice !== '' ? $this->richieste->perCodice($codice) : null;
    }

    /** @return array<string, string|null>|null */
    public function perId(int $id): ?array
    {
        return $id > 0 ? $this->richieste->perId($id) : null;
    }

    /**
     * I servizi e le analisi della risorsa come righe del modulo di richiesta, con quello che era già scelto (sv_scelto e sv_qta di un POST rifiutato).
     *
     * @param array<string, mixed> $risorsa
     * @param array<string, mixed> $post
     * @return list<array{id: int, nome: string, descrizione: string, max: string, giorni: string, scelto: int, qta: string}>
     */
    public function serviziDelModulo(array $risorsa, array $post = []): array
    {
        return $this->servizi->righeModulo($risorsa, $post);
    }

    /**
     * I servizi e le analisi scelti con la richiesta (R8), con la quantità.
     *
     * @return list<array{servizio_id: ?int, nome: string, quantita: int, giorni: ?int}>
     */
    public function servizi(int $id): array
    {
        return $this->servizi->dellaRichiesta($id);
    }

    /**
     * La data di consegna che si propone a chi prende in carico: oggi più il massimo dei giorni lavorativi dei servizi scelti (vuota se non lo dicono).
     * La cambia il referente: serve solo a non partire da un campo vuoto.
     */
    public function consegnaProposta(int $id): string
    {
        return ServizioServiziRisorsa::consegnaProposta($this->orologio->adesso(), $this->servizi->dellaRichiesta($id));
    }

    /** @return list<array<string, string|null>> la cronologia in ordine di arrivo */
    public function cronologia(int $id): array
    {
        return $this->richieste->messaggi($id);
    }

    /** @return list<array<string, string|null>> */
    public function dellUtente(int $utenteId): array
    {
        return $this->richieste->dellUtente($utenteId);
    }

    /** @return list<array<string, string|null>> */
    public function dellaRisorsa(int $risorsaId, ?string $stato = null): array
    {
        return $this->richieste->dellaRisorsa($risorsaId, $stato);
    }

    /** @return array<string, int> stato => quante */
    public function conteggi(int $risorsaId): array
    {
        return $this->richieste->conteggiPerStato($risorsaId);
    }

    /**
     * I filtri dell'elenco di una risorsa (StatiRichiesta::GRUPPI) con quante richieste ci sono in ciascuno, nell'ordine in cui si mostrano.
     *
     * @return list<array{chiave: string, nome: string, n: int}>
     */
    public function gruppiConConteggi(int $risorsaId): array
    {
        $conteggi = $this->conteggi($risorsaId);
        $out = [];
        foreach (StatiRichiesta::GRUPPI as $chiave => [$nome, $stati]) {
            $out[] = ['chiave' => $chiave, 'nome' => $nome, 'n' => (int) array_sum(array_map(static fn (string $s): int => $conteggi[$s] ?? 0, $stati))];
        }

        return $out;
    }

    /**
     * Le richieste di una risorsa in uno dei filtri di StatiRichiesta::GRUPPI (uno sconosciuto vale «aperte»), le più recenti prima.
     * Chi chiama ha già controllato che la persona gestisca la risorsa (PermessiRisorsa::puoGestire).
     *
     * @return list<array<string, string|null>>
     */
    public function dellaRisorsaNelGruppo(int $risorsaId, string $gruppo): array
    {
        return $this->richieste->elenco(['risorsa_id' => $risorsaId, 'stati' => StatiRichiesta::GRUPPI[StatiRichiesta::gruppo($gruppo)][1]]);
    }

    /**
     * «Le mie richieste»: quelle di una persona, prima le aperte e poi le concluse (dentro ogni gruppo le più recenti prima).
     *
     * @return list<array<string, string|null>>
     */
    public function leMie(int $utenteId): array
    {
        $aperte = [];
        $chiuse = [];
        foreach ($this->richieste->dellUtente($utenteId) as $q) {
            if (StatiRichiesta::eFinale((string) $q['stato'])) {
                $chiuse[] = $q;
            } else {
                $aperte[] = $q;
            }
        }

        return array_merge($aperte, $chiuse);
    }

    /**
     * Per ogni risorsa indicata: come si prenota e quante richieste aspettano di essere prese in carico (il badge di «Le mie risorse»).
     *
     * @param list<int> $risorseIds
     * @return array<int, array{modalita: string, da_prendere: int}>
     */
    public function riepilogoRisorse(array $risorseIds): array
    {
        return $this->richieste->riepilogoRisorse($risorseIds);
    }

    /**
     * Il file di un messaggio, solo se chi lo chiede vede la richiesta: [percorso assoluto, nome con cui scaricarlo]. Null se il file non c'è o non si vede
     * (chi non c'entra non scopre nemmeno se esiste).
     *
     * @param array<string, mixed>|null $utente
     * @return array{0: string, 1: string}|null
     */
    public function allegato(?array $utente, int $messaggioId): ?array
    {
        $m = $messaggioId > 0 ? $this->richieste->messaggioConAllegato($messaggioId) : null;
        $q = $m !== null ? $this->richieste->perId((int) $m['richiesta_id']) : null;
        if ($m === null || $q === null || !$this->puoVedere($utente, $q)) {
            return null;
        }
        $percorso = $this->allegati->percorsoAssoluto((string) $m['allegato_file']);

        return $percorso !== null ? [$percorso, (string) $m['allegato_nome']] : null;
    }

    // ───────────────────────────── Piccole cose ─────────────────────────────

    private function nuovoCodice(): string
    {
        for ($i = 0; $i < 5; ++$i) {
            $codice = 'RQ-' . strtoupper(bin2hex(random_bytes(4)));
            if (!$this->richieste->codiceEsiste($codice)) {
                return $codice;
            }
        }

        return 'RQ-' . strtoupper(bin2hex(random_bytes(6)));
    }

    /** Una data Y-m-d vera, da oggi in poi e non oltre due anni; null altrimenti. */
    private function dataValida(string $d): ?string
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }
        $oggi = $this->orologio->adesso()->setTime(0, 0);
        $quando = $this->orologio->adesso()->setDate((int) $m[1], (int) $m[2], (int) $m[3])->setTime(0, 0);

        return $quando >= $oggi && $quando <= $oggi->modify('+' . self::MAX_GIORNI_STIMA . ' days') ? $d : null;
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

    private static function data(string $d): string
    {
        $t = $d !== '' ? strtotime($d) : false;

        return $t !== false ? date('d/m/Y', $t) : '';
    }

    /** @param array<string, mixed> $dati */
    private static function testo(array $dati, string $campo): string
    {
        $v = $dati[$campo] ?? '';

        return is_scalar($v) ? (string) $v : '';
    }
}
