<?php

declare(strict_types=1);

namespace App\Pubblicazioni;

use App\Amministrazione\PermessiAmministrazione;
use App\Core\Database;
use App\Core\Esito;
use Throwable;

/**
 * Le cinque liste di persone dell'approvazione delle richieste di pubblicazione (tabella pubblicazioni_persone, ruoli di Costanti::RUOLI_PERSONE), nell'ordine del flusso:
 * - revisore: chi controlla la richiesta appena arriva, può correggere testi e dati (non i file) e poi approva;
 * - approvatore: gli INFORMATI ALL'INVIO (fino alla v178 davano il primo ok: la chiave è rimasta quella). Ognuno è collegato a una o più voci di «A chi è rivolto» (colonna destinatari,
 *   chiavi di Costanti::DESTINATARI separate da virgola) e riceve per conoscenza, all'invio, le richieste che hanno almeno una di quelle voci: le legge, non decide niente.
 *   Ha SEMPRE almeno una voce (aggiungi e collega lo impongono);
 * - direttore: l'approvazione finale. Senza almeno un direttore con un account collegato l'approvazione non vale;
 * - ufficio: chi riceve la richiesta approvata, con il link alla scheda (i permessi nel pannello restano quelli della sua abilitazione);
 * - conoscenza: chi riceve la richiesta approvata in sola lettura, senza link.
 * Le persone si scelgono dall'anagrafe di Ateneo (personale_ateneo): niente indirizzi scritti a mano. Qui non c'è HTML.
 *
 * - L'email non si copia: si legge ogni volta da personale_ateneo (la tiene aggiornata la sincronizzazione). Una persona uscita dall'anagrafe o senza
 *   email non riceve niente: elenco() la segna con un avviso, che la pagina delle impostazioni mostra in rosso.
 * - I permessi (eDirettore, eRevisore, eInformatoDi, eInFlusso) valgono per l'ACCOUNT il cui utenti.persona_id è quello della lista (lo imposta il login con l'email dell'SSO o con
 *   quella verificata: CollegamentoUtente). Mai per un indirizzo scritto a mano o non verificato. Chi non è ancora entrato nel portale riceve l'email, ma non può decidere: elenco() lo segnala.
 * - togli e collega non lasciano mai una richiesta in attesa senza nessuno con un account che possa deciderla (ostacolo()).
 * - Una lista non dà permessi nel pannello: chi lavora le richieste ha bisogno della sua abilitazione «Richieste di pubblicazione» (elenco() avvisa se manca).
 */
final class PersonePubblicazioni
{
    public function __construct(private Database $db, private PermessiAmministrazione $permessi)
    {
    }

    /**
     * La regola del permesso, senza database: l'utente (la riga di utenti) ha un account collegato a una delle persone indicate.
     * Si guarda solo persona_id, mai l'email.
     *
     * @param array<string, mixed>|null $utente
     * @param list<string> $idsPersona le persone dell'anagrafe della lista
     */
    public static function collegata(?array $utente, array $idsPersona): bool
    {
        if ($utente === null || empty($utente['id'])) {
            return false;
        }
        $pid = trim((string) ($utente['persona_id'] ?? ''));

        return $pid !== '' && in_array($pid, $idsPersona, true);
    }

    /** @param array<string, mixed>|null $utente la riga di utenti */
    public function eDirettore(?array $utente): bool
    {
        return self::collegata($utente, $this->ids('direttore'));
    }

    /** @param array<string, mixed>|null $utente la riga di utenti */
    public function eRevisore(?array $utente): bool
    {
        return self::collegata($utente, $this->ids('revisore'));
    }

    /**
     * Se l'utente è tra gli informati all'invio di QUESTA richiesta: collegato a una persona che ha almeno una delle voci della richiesta (collegati). Chi è informato
     * di altre voci non la legge.
     *
     * @param array<string, mixed>|null $utente la riga di utenti
     * @param array<string, mixed> $richiesta la riga di pubblicazioni (campi per_*)
     */
    public function eInformatoDi(?array $utente, array $richiesta): bool
    {
        if ($utente === null || empty($utente['id'])) {
            return false;
        }
        $miei = array_map(static fn (array $p): string => (string) $p['persona_id'], self::collegati($this->informati(), $richiesta));

        return self::collegata($utente, $miei);
    }

    /** Se l'utente ha un ruolo in uno dei due passaggi (chi controlla, Direttore): chi può decidere. @param array<string, mixed>|null $utente */
    public function eInFlusso(?array $utente): bool
    {
        return self::collegata($utente, array_merge($this->ids('revisore'), $this->ids('direttore')));
    }

    /**
     * I ruoli dell'utente (nei due passaggi e tra gli informati all'invio), letti UNA volta sola (tre query): chi deve guardare molte richieste (l'elenco di chi approva, il numero sulla tessera dell'area
     * personale) non rilegge le liste di persone per ogni riga ma passa questo risultato alle regole statiche (puoDecidereCon, leggibileCon). Niente memoria che duri oltre la chiamata:
     * chi la chiama la tiene finché serve e poi la butta.
     *
     * @param array<string, mixed>|null $utente la riga di utenti
     * @return array{informato: bool, revisore: bool, direttore: bool, voci: list<string>} voci = le voci di «A chi è rivolto» di cui è informato (chiavi di Costanti::DESTINATARI)
     */
    public function ruoliDi(?array $utente): array
    {
        $nessuno = ['informato' => false, 'revisore' => false, 'direttore' => false, 'voci' => []];
        if ($utente === null || empty($utente['id'])) {
            return $nessuno;
        }
        $voci = [];
        $informato = false;
        foreach ($this->informati() as $p) {
            if (self::collegata($utente, [$p['persona_id']])) {
                $informato = true;
                $voci = array_merge($voci, $p['destinatari']);
            }
        }

        return ['informato' => $informato, 'revisore' => $this->eRevisore($utente), 'direttore' => $this->eDirettore($utente), 'voci' => array_values(array_unique($voci))];
    }

    /** Se i ruoli (ruoliDi) hanno una parte in uno dei due passaggi, cioè possono decidere. @param array{informato: bool, revisore: bool, direttore: bool, voci: list<string>} $ruoli */
    public static function inFlussoCon(array $ruoli): bool
    {
        return $ruoli['revisore'] || $ruoli['direttore'];
    }

    /**
     * Se questi ruoli (ruoliDi) sono quelli di un informato all'invio di QUESTA richiesta: ha almeno una delle voci della richiesta (i campi per_* a 1). Stessa regola di eInformatoDi, senza database.
     *
     * @param array{informato: bool, revisore: bool, direttore: bool, voci: list<string>} $ruoli
     * @param array<string, mixed> $richiesta la riga di pubblicazioni
     */
    public static function informatoDiCon(array $ruoli, array $richiesta): bool
    {
        foreach ($ruoli['voci'] as $voce) {
            if ((int) ($richiesta[$voce] ?? 0) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Se questi ruoli (ruoliDi) possono leggere la richiesta: stessa regola di nelFlusso, senza database. Le righe a mano dell'ufficio non passano dall'approvazione.
     *
     * @param array{informato: bool, revisore: bool, direttore: bool, voci: list<string>} $ruoli
     * @param array<string, mixed> $richiesta
     */
    public static function leggibileCon(array $ruoli, array $richiesta): bool
    {
        if (($richiesta['origine'] ?? 'form') !== 'form') {
            return false;
        }

        return $ruoli['direttore'] || $ruoli['revisore'] || self::informatoDiCon($ruoli, $richiesta);
    }

    /**
     * La regola degli informati all'invio, senza database: tra queste persone, chi ha almeno una voce in comune con quelle della richiesta (i campi per_* a 1).
     * La usano i permessi e le email. Le persone sono righe con «destinatari» (le chiavi di Costanti::DESTINATARI, come lista o separate da virgola).
     *
     * @param list<array<string, mixed>> $persone
     * @param array<string, mixed> $richiesta la riga di pubblicazioni
     * @return list<array<string, mixed>>
     */
    public static function collegati(array $persone, array $richiesta): array
    {
        $voci = [];
        foreach (array_keys(Costanti::DESTINATARI) as $k) {
            if ((int) ($richiesta[$k] ?? 0) === 1) {
                $voci[] = $k;
            }
        }

        return array_values(array_filter(
            $persone,
            static fn (array $p): bool => array_intersect(self::voci($p['destinatari'] ?? $p['voci'] ?? []), $voci) !== []
        ));
    }

    /**
     * Se l'utente può leggere la richiesta (e scaricarne i file): una richiesta del form e un ruolo nel flusso. Il Direttore e chi controlla
     * leggono tutte le richieste del form; chi è informato all'invio solo quelle con almeno una delle sue voci. Le righe a mano dell'ufficio non passano dall'approvazione.
     *
     * @param array<string, mixed>|null $utente la riga di utenti
     * @param array<string, mixed> $richiesta la riga di pubblicazioni
     */
    public function nelFlusso(?array $utente, array $richiesta): bool
    {
        if (($richiesta['origine'] ?? 'form') !== 'form') {
            return false;
        }

        return $this->eDirettore($utente) || $this->eRevisore($utente) || $this->eInformatoDi($utente, $richiesta);
    }

    /**
     * Le voci che nessuna di queste persone ha: delle richieste rivolte solo a queste voci non è informato nessuno all'invio.
     *
     * @param list<array<string, mixed>> $persone
     * @return list<string> chiavi di Costanti::DESTINATARI, nel loro ordine
     */
    public static function scoperte(array $persone): array
    {
        $coperte = [];
        foreach ($persone as $p) {
            $coperte = array_merge($coperte, self::voci($p['destinatari'] ?? []));
        }

        return array_values(array_diff(array_keys(Costanti::DESTINATARI), $coperte));
    }

    /**
     * Le voci di una persona come lista di chiavi valide e senza doppioni, nell'ordine di Costanti::DESTINATARI (chiavi sconosciute: ignorate).
     *
     * @param list<string>|string $destinatari la colonna destinatari (separata da virgola) o già una lista
     * @return list<string>
     */
    public static function voci(array|string $destinatari): array
    {
        $lista = is_array($destinatari) ? $destinatari : explode(',', $destinatari);
        $lista = array_map(static fn ($v): string => trim((string) $v), $lista);

        return array_values(array_intersect(array_keys(Costanti::DESTINATARI), $lista));
    }

    /** I nomi delle voci come li legge il docente («Cittadinanza», «Docenti»…). @param list<string> $chiavi @return list<string> */
    public static function nomiVoci(array $chiavi): array
    {
        return array_map(static fn (string $k): string => Costanti::DESTINATARI[$k][0], array_values(array_filter($chiavi, static fn (string $k): bool => isset(Costanti::DESTINATARI[$k]))));
    }

    /** Le voci di «A chi è rivolto» di cui non è informato nessuno all'invio (il pannello le segnala). @return list<string> chiavi di Costanti::DESTINATARI */
    public function vociScoperte(): array
    {
        return self::scoperte($this->informati());
    }

    /**
     * Gli informati all'invio con le loro voci.
     *
     * @return list<array{persona_id: string, destinatari: list<string>}>
     */
    private function informati(): array
    {
        try {
            $righe = $this->db->righe(
                "SELECT persona_id, destinatari FROM pubblicazioni_persone WHERE ruolo = 'approvatore' ORDER BY id"
            );
        } catch (Throwable $e) {
            error_log('[Pubblicazioni] informati all\'invio non letti: ' . $e->getMessage());

            return [];
        }

        return array_map(static fn (array $r): array => ['persona_id' => (string) $r['persona_id'], 'destinatari' => self::voci((string) $r['destinatari'])], $righe);
    }

    /** @return list<string> gli id dell'anagrafe delle persone della lista (vuoto se la tabella non c'è ancora: caricamento a metà) */
    public function ids(string $ruolo): array
    {
        try {
            return array_map(static fn (array $r): string => (string) $r['persona_id'], $this->db->righe('SELECT persona_id FROM pubblicazioni_persone WHERE ruolo = ?', [$ruolo]));
        } catch (Throwable $e) {
            error_log('[Pubblicazioni] liste di persone non lette: ' . $e->getMessage());

            return [];
        }
    }

    /** Quante persone di «Chi controlla e corregge» hanno già un account collegato: senza, il passaggio si salta. */
    public function revisoriConAccount(): int
    {
        return self::contaConAccount($this->db, 'revisore');
    }

    /** Quanti Direttori hanno già un account collegato: senza almeno uno l'approvazione non si accende e non vale. */
    public function direttoriConAccount(): int
    {
        return self::contaConAccount($this->db, 'direttore');
    }

    /** Come direttoriConAccount, per chi ha solo il database (ImpostazioniPubblicazioni, che non dipende da questa classe). */
    public static function contaDirettoriConAccount(Database $db): int
    {
        return self::contaConAccount($db, 'direttore');
    }

    private static function contaConAccount(Database $db, string $ruolo): int
    {
        try {
            return (int) $db->valore(
                'SELECT COUNT(*) FROM pubblicazioni_persone p WHERE p.ruolo = ? AND EXISTS (SELECT 1 FROM utenti u WHERE u.persona_id = p.persona_id)',
                [$ruolo]
            );
        } catch (Throwable $e) {
            error_log('[Pubblicazioni] persone della lista «' . $ruolo . '» non contate: ' . $e->getMessage());

            return 0;
        }
    }

    /**
     * Le persone di una lista, in ordine di nome, con l'email di adesso e gli avvisi (vedi la descrizione della classe).
     *
     * @return list<array{persona_id: string, nominativo: string, email: string, in_anagrafe: bool, account: bool, voci: list<string>, avvisi: list<string>}>
     */
    public function elenco(string $ruolo): array
    {
        $righe = $this->db->righe(
            'SELECT p.persona_id, p.nominativo AS copiato, p.destinatari, a.nome, a.cognome, a.email, a.attivo
             FROM pubblicazioni_persone p LEFT JOIN personale_ateneo a ON a.id = p.persona_id
             WHERE p.ruolo = ? ORDER BY p.nominativo, p.id',
            [$ruolo]
        );
        $account = $this->account(array_map(static fn (array $r): string => (string) $r['persona_id'], $righe));
        $out = [];
        foreach ($righe as $r) {
            $pid = (string) $r['persona_id'];
            $inAnagrafe = $r['attivo'] !== null && (int) $r['attivo'] === 1;
            $email = trim((string) ($r['email'] ?? ''));
            $nome = trim(trim((string) ($r['nome'] ?? '')) . ' ' . trim((string) ($r['cognome'] ?? '')));
            $avvisi = [];
            if (!$inAnagrafe) {
                $avvisi[] = 'Non è più in anagrafe: non riceve niente.';
            } elseif (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                $avvisi[] = 'Senza email in anagrafe: non riceve niente.';
            }
            $mieiAccount = $account[$pid] ?? [];
            if (in_array($ruolo, ['approvatore', 'revisore', 'direttore'], true) && $mieiAccount === []) {
                $avvisi[] = 'Non ha ancora un account collegato: riceve l\'email, ma può ' . (['approvatore' => 'aprire la richiesta', 'revisore' => 'controllare', 'direttore' => 'approvare'][$ruolo]) . ' solo dopo il primo accesso al portale.';
            }
            if ($ruolo === 'ufficio' && !array_filter($mieiAccount, fn (array $u): bool => $this->permessi->puoPubblicazioni($u))) {
                $avvisi[] = 'Non ha l\'abilitazione «Amministrazione · Richieste di pubblicazione»: riceve l\'email, ma il link darebbe «accesso negato».';
            }
            $out[] = [
                'persona_id' => $pid,
                'nominativo' => $nome !== '' ? $nome : (string) $r['copiato'],
                'email' => $email,
                'in_anagrafe' => $inAnagrafe,
                'account' => $mieiAccount !== [],
                'voci' => $ruolo === 'approvatore' ? self::voci((string) $r['destinatari']) : [],
                'avvisi' => $avvisi,
            ];
        }

        return $out;
    }

    /**
     * Chi di una lista può ricevere un'email: in anagrafe (attivo) e con un indirizzo valido, letto ogni volta da personale_ateneo (mai copiato). Una persona uscita
     * o senza email non c'è; la stessa persona non compare due volte.
     *
     * @return list<array{persona_id: string, nominativo: string, nome: string, email: string, voci: list<string>}>
     */
    public function destinatari(string $ruolo): array
    {
        try {
            $righe = $this->db->righe(
                'SELECT p.persona_id, p.nominativo AS copiato, p.destinatari, a.nome, a.cognome, a.email
                 FROM pubblicazioni_persone p JOIN personale_ateneo a ON a.id = p.persona_id
                 WHERE p.ruolo = ? AND a.attivo = 1 ORDER BY p.nominativo, p.id',
                [$ruolo]
            );
        } catch (Throwable $e) {
            error_log('[Pubblicazioni] destinatari non letti: ' . $e->getMessage());

            return [];
        }
        $out = [];
        foreach ($righe as $r) {
            $email = trim((string) ($r['email'] ?? ''));
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                continue;
            }
            $nome = trim((string) ($r['nome'] ?? ''));
            $completo = trim($nome . ' ' . trim((string) ($r['cognome'] ?? '')));
            $out[] = ['persona_id' => (string) $r['persona_id'], 'nominativo' => $completo !== '' ? $completo : (string) $r['copiato'], 'nome' => $nome !== '' ? $nome : (string) $r['copiato'], 'email' => $email, 'voci' => self::voci((string) $r['destinatari'])];
        }

        return $out;
    }

    /** @return array<string, list<array<string, mixed>>> ruolo => persone (elenco()) */
    public function tutte(): array
    {
        $out = [];
        foreach (array_keys(Costanti::RUOLI_PERSONE) as $ruolo) {
            $out[$ruolo] = $this->elenco($ruolo);
        }

        return $out;
    }

    /**
     * Aggiunge una persona dell'anagrafe a una lista. Per gli informati all'invio servono le voci di «A chi è rivolto» (almeno una, tutte valide): senza, non riceverebbe mai
     * niente. Per gli altri ruoli le voci non servono e non si salvano.
     *
     * @param int $da l'utente che la aggiunge
     * @param list<string> $voci chiavi di Costanti::DESTINATARI (solo per «approvatore»)
     */
    public function aggiungi(string $ruolo, string $personaId, int $da, array $voci = []): Esito
    {
        if (!isset(Costanti::RUOLI_PERSONE[$ruolo])) {
            return Esito::errore('Lista non valida.');
        }
        $destinatari = '';
        if ($ruolo === 'approvatore') {
            $errore = self::erroreVoci($voci);
            if ($errore !== null) {
                return Esito::errore($errore);
            }
            $destinatari = implode(',', self::voci($voci));
        }
        $persona = $this->db->riga('SELECT id, nome, cognome FROM personale_ateneo WHERE id = ? LIMIT 1', [trim($personaId)]);
        if ($persona === null) {
            return Esito::errore('La persona non è nell\'anagrafe di Ateneo: cercala e sceglila dall\'elenco.');
        }
        $nome = trim(trim((string) $persona['nome']) . ' ' . trim((string) $persona['cognome']));
        $n = $this->db->esegui(
            'INSERT IGNORE INTO pubblicazioni_persone (ruolo, persona_id, nominativo, destinatari, aggiunta_il, aggiunta_da) VALUES (?, ?, ?, ?, NOW(), ?)',
            [$ruolo, (string) $persona['id'], mb_substr($nome, 0, 200), $destinatari, $da > 0 ? $da : null]
        );
        if ($n < 0) {
            return Esito::errore('Non è stato possibile salvare la persona: riprova tra qualche minuto.');
        }
        if ($n === 0) {
            return Esito::errore($nome . ' è già in questa lista.' . ($ruolo === 'approvatore' ? ' Per cambiare le sue voci usa le caselle accanto al nome e «Salva».' : ''));
        }

        return Esito::ok($nome . ' è stata aggiunta (' . mb_strtolower(Costanti::RUOLI_PERSONE[$ruolo]) . ($destinatari !== '' ? ': ' . implode(', ', self::nomiVoci(self::voci($destinatari))) : '') . ').');
    }

    /**
     * Cambia le voci di un informato all'invio che c'è già. Le voci vecchie non si tengono: valgono solo quelle indicate (almeno una, tutte valide).
     *
     * @param list<string> $voci chiavi di Costanti::DESTINATARI
     */
    public function collega(string $personaId, array $voci): Esito
    {
        $personaId = trim($personaId);
        $errore = self::erroreVoci($voci);
        if ($errore !== null) {
            return Esito::errore($errore);
        }
        $riga = $this->db->riga("SELECT nominativo FROM pubblicazioni_persone WHERE ruolo = 'approvatore' AND persona_id = ?", [$personaId]);
        if ($riga === null) {
            return Esito::errore('La persona non è più tra gli informati all\'invio.');
        }
        $nuove = self::voci($voci);
        $n = $this->db->esegui("UPDATE pubblicazioni_persone SET destinatari = ? WHERE ruolo = 'approvatore' AND persona_id = ?", [implode(',', $nuove), $personaId]);
        if ($n < 0) {
            return Esito::errore('Non è stato possibile salvare le voci: riprova tra qualche minuto.');
        }

        return Esito::ok('Voci di ' . (string) $riga['nominativo'] . ': ' . implode(', ', self::nomiVoci($nuove)) . '.');
    }

    /** Toglie una persona da una lista (non se una richiesta in attesa resterebbe senza nessuno che possa deciderla). */
    public function togli(string $ruolo, string $personaId): Esito
    {
        $personaId = trim($personaId);
        $riga = $this->db->riga('SELECT nominativo FROM pubblicazioni_persone WHERE ruolo = ? AND persona_id = ?', [$ruolo, $personaId]);
        if ($riga === null) {
            return Esito::errore('La persona non è più in questa lista.');
        }
        if (($ostacolo = $this->ostacolo($ruolo, $personaId)) !== null) {
            return Esito::errore($ostacolo);
        }
        $this->db->esegui('DELETE FROM pubblicazioni_persone WHERE ruolo = ? AND persona_id = ?', [$ruolo, $personaId]);

        return Esito::ok((string) $riga['nominativo'] . ' è stata tolta (' . mb_strtolower(Costanti::RUOLI_PERSONE[$ruolo] ?? $ruolo) . ').');
    }

    /**
     * Le voci scelte per un informato all'invio: almeno una e tutte tra quelle di Costanti::DESTINATARI (una voce sconosciuta è un errore, non si scarta in silenzio).
     * Ritorna il messaggio d'errore, null se vanno bene.
     *
     * @param list<mixed> $voci
     */
    public static function erroreVoci(array $voci): ?string
    {
        $voci = array_map(static fn ($v): string => trim((string) $v), $voci);
        if ($voci === []) {
            return 'Scegli almeno una voce di «A chi è rivolto»: senza voci questa persona non riceverebbe mai niente.';
        }
        foreach ($voci as $v) {
            if (!isset(Costanti::DESTINATARI[$v])) {
                return 'Una delle voci scelte non esiste: scegli solo tra Cittadinanza, Studenti universitari, Docenti e Personale tecnico amministrativo.';
            }
        }

        return null;
    }

    /**
     * Se togliere la persona lascerebbe una richiesta in attesa senza nessuno con un account che possa deciderla.
     * Conta solo quello che il cambiamento PEGGIORA: una richiesta che nessuno poteva già decidere non blocca niente. Ritorna il messaggio d'errore, null se si può.
     * - chi controlla: le richieste «da_rivedere», se è l'ultimo con un account;
     * - gli informati e chi lavora non decidono: si tolgono sempre;
     * - Direttore: il Direttore non si salta mai, quindi tutte le richieste in attesa (di qualunque passaggio) devono poter arrivare a lui: non si toglie l'ultimo con un account.
     */
    private function ostacolo(string $ruolo, string $personaId): ?string
    {
        $stati = match ($ruolo) {
            'revisore' => ['da_rivedere'],
            'direttore' => Costanti::STATI_DI_ATTESA,
            default => [],
        };
        if ($stati === []) {
            return null;
        }
        $altri = (int) $this->db->valore(
            'SELECT COUNT(*) FROM pubblicazioni_persone p WHERE p.ruolo = ? AND p.persona_id <> ? AND EXISTS (SELECT 1 FROM utenti u WHERE u.persona_id = p.persona_id)',
            [$ruolo, $personaId]
        );
        $lei = (int) $this->db->valore(
            'SELECT COUNT(*) FROM pubblicazioni_persone p WHERE p.ruolo = ? AND p.persona_id = ? AND EXISTS (SELECT 1 FROM utenti u WHERE u.persona_id = p.persona_id)',
            [$ruolo, $personaId]
        );
        if ($altri > 0 || $lei === 0) {
            return null; // resta qualcuno, oppure questa persona non poteva decidere comunque
        }
        $n = (int) $this->db->valore('SELECT COUNT(*) FROM pubblicazioni WHERE stato IN (' . implode(', ', array_fill(0, count($stati), '?')) . ')', $stati);
        if ($n === 0) {
            return null;
        }
        $quante = $n === 1 ? 'c\'è 1 richiesta' : "ci sono {$n} richieste";

        return $ruolo === 'direttore'
            ? "Non puoi togliere l'ultimo Direttore con un account: {$quante} in attesa e devono arrivare a lui per l'approvazione finale. Aggiungi prima un altro Direttore, oppure fai decidere quelle in attesa."
            : "Non puoi togliere l'ultima persona con un account che controlla le richieste: {$quante} da controllare. Aggiungi prima un'altra persona, oppure fai decidere quelle in attesa.";
    }

    /** Il nome con cui una persona compare nel registro, anche se poi è stata tolta. */
    public function nominativo(string $ruolo, string $personaId): string
    {
        return (string) ($this->db->valore('SELECT nominativo FROM pubblicazioni_persone WHERE ruolo = ? AND persona_id = ?', [$ruolo, trim($personaId)]) ?? '');
    }

    /**
     * Gli account (righe di utenti) collegati alle persone indicate: persona_id => account. Servono a sapere chi ha già fatto il primo accesso e che abilitazioni ha.
     *
     * @param list<string> $ids
     * @return array<string, list<array<string, mixed>>>
     */
    private function account(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach ($this->db->righe(
            'SELECT id, persona_id, ruolo_id, ruoli_secondari FROM utenti WHERE persona_id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')',
            array_values($ids)
        ) as $u) {
            $out[(string) $u['persona_id']][] = $u;
        }

        return $out;
    }
}
