<?php

declare(strict_types=1);

namespace App\SosAule;

use App\Auth\UtenteRepository;
use App\Core\Database;
use App\Core\Esito;
use App\Core\Orologio;
use Throwable;

/**
 * Le persone di SOS aule: referenti delle aule e responsabili di riserva (tabella sos_referenti, scelti da personale_ateneo) e studenti part-time
 * (tabella sos_studenti, scritti a mano). Qui non c'è HTML.
 *
 * - Referente: il permesso vale per l'ACCOUNT con utenti.persona_id uguale a quello della lista, mai per l'email. L'email per gli avvisi si legge ogni
 *   volta da personale_ateneo. I responsabili di riserva possono fare tutto quello che fa un referente, su tutte le aule.
 * - Studente: il permesso vale per l'account con la matricola da studente uguale (utenti.matricola_studente: arriva dall'Ateneo all'accesso, non chiede
 *   verifiche) oppure con l'email VERIFICATA (UtenteRepository::emailVerificata) uguale a quella scritta dall'amministratore, se lo studente è attivo e oggi è
 *   dentro dal/al. Le matricole si confrontano sempre passate da matricolaPulita(). Nella riga dello studente basta una delle due: quella che manca è NULL.
 */
final class PersoneSos
{
    public const AULA = 'aula';
    public const RISERVA = 'riserva';

    /** Le email degli studenti di Ateneo: un indirizzo diverso si accetta solo dopo conferma (lo chiede la pagina). */
    public const DOMINIO_STUDENTI = '@studenti.unical.it';

    /** L'errore di uno studente senza email e senza matricola (la pagina lo mette accanto ai due campi). */
    public const SERVE_UN_RECAPITO = 'Scrivi l\'email o la matricola.';

    public function __construct(private Database $db, private Orologio $orologio)
    {
    }

    // ─────────────────────────── Le regole, senza database ───────────────────────────

    /**
     * @param array<string, mixed>|null $utente la riga di utenti
     * @param list<string> $idsPersona persone dell'anagrafe di una lista
     */
    public static function collegata(?array $utente, array $idsPersona): bool
    {
        if ($utente === null || empty($utente['id'])) {
            return false;
        }
        $pid = trim((string) ($utente['persona_id'] ?? ''));

        return $pid !== '' && in_array($pid, $idsPersona, true);
    }

    /** La matricola come si confronta e si salva: senza spazi, minuscola e, se arriva come «urn:…:matricola:123456», solo quello dopo l'ultimo «:». Vuota = ''. */
    public static function matricolaPulita(string $matricola): string
    {
        $m = mb_strtolower(trim($matricola));
        $dopo = strrchr($m, ':');

        return $dopo === false ? $m : trim(substr($dopo, 1));
    }

    /**
     * Lo studente che corrisponde a questo account, oggi: per la matricola da studente o per l'email verificata. Un'email scritta nel profilo e mai
     * confermata non dà niente. Se due righe diverse corrispondono allo stesso account, vale quella della matricola.
     *
     * @param array<string, mixed>|null $utente la riga di utenti
     * @param list<array<string, mixed>> $studenti righe di sos_studenti
     * @param string $oggi Y-m-d
     * @return array<string, mixed>|null
     */
    public static function studenteValido(?array $utente, array $studenti, string $oggi): ?array
    {
        if ($utente === null || empty($utente['id'])) {
            return null;
        }
        $attivi = array_filter($studenti, static fn (array $s): bool => self::attivoIl($s, $oggi));
        $matricola = self::matricolaPulita((string) ($utente['matricola_studente'] ?? ''));
        if ($matricola !== '') {
            foreach ($attivi as $s) {
                if (self::matricolaPulita((string) ($s['matricola'] ?? '')) === $matricola) {
                    return $s;
                }
            }
        }
        $email = UtenteRepository::emailVerificata($utente);
        if ($email !== null) {
            foreach ($attivi as $s) {
                if (mb_strtolower(trim((string) ($s['email'] ?? ''))) === $email) {
                    return $s;
                }
            }
        }

        return null;
    }

    /** @param array<string, mixed> $studente */
    public static function attivoIl(array $studente, string $oggi): bool
    {
        $dal = (string) ($studente['dal'] ?? '');
        $al = (string) ($studente['al'] ?? '');

        return (int) ($studente['attivo'] ?? 0) === 1 && ($dal === '' || $oggi >= $dal) && ($al === '' || $oggi <= $al);
    }

    public static function emailDiAteneo(string $email): bool
    {
        return str_ends_with(mb_strtolower(trim($email)), self::DOMINIO_STUDENTI);
    }

    // ─────────────────────────── Referenti e riserva ───────────────────────────

    /** @return list<array{persona_id: string, nominativo: string, nome: string, email: string, in_anagrafe: bool, account: bool, utenti: list<int>, avvisi: list<string>}> */
    public function referentiDellAula(int $aulaId): array
    {
        return $this->lista(self::AULA, $aulaId);
    }

    /** @return list<array{persona_id: string, nominativo: string, nome: string, email: string, in_anagrafe: bool, account: bool, utenti: list<int>, avvisi: list<string>}> */
    public function riserva(): array
    {
        return $this->lista(self::RISERVA, null);
    }

    /**
     * Chi riceve le segnalazioni di un'aula: i referenti con un'email; se non ce ne sono, i responsabili di riserva con un'email.
     * Vuoto = nessuno la riceverebbe (e allora non si invia).
     *
     * @return list<array{persona_id: string, nominativo: string, nome: string, email: string, in_anagrafe: bool, account: bool, utenti: list<int>, avvisi: list<string>}>
     */
    public function destinatari(int $aulaId): array
    {
        $conEmail = static fn (array $p): bool => $p['in_anagrafe'] && $p['email'] !== '';

        return array_values(array_filter($this->referentiDellAula($aulaId), $conEmail)) ?: array_values(array_filter($this->riserva(), $conEmail));
    }

    /** Se almeno un'aula attiva ha un referente che riceve, o c'è un responsabile di riserva che riceve. */
    public function qualcunoRiceve(): bool
    {
        $riceve = "EXISTS (SELECT 1 FROM sos_referenti r JOIN personale_ateneo p ON p.id = r.persona_id AND p.attivo = 1 AND p.email LIKE '%_@_%' WHERE ";
        try {
            return (int) $this->db->valore('SELECT ' . $riceve . "r.ambito = 'riserva') OR " . $riceve . "r.ambito = 'aula' AND r.aula_id IN (SELECT id FROM sos_aule WHERE attiva = 1))") === 1;
        } catch (Throwable $e) {
            error_log('[SOS aule] destinatari non letti: ' . $e->getMessage());

            return false;
        }
    }

    /** Le aule attive per cui nessuno riceverebbe una segnalazione. @return list<array<string, mixed>> */
    public function auleSenzaNessuno(): array
    {
        return array_values(array_filter(
            $this->db->righe('SELECT * FROM sos_aule WHERE attiva = 1 ORDER BY ordine, nome, id'),
            fn (array $a): bool => $this->destinatari((int) $a['id']) === []
        ));
    }

    /**
     * Referente di quell'aula o responsabile di riserva; senza aula: referente di almeno un'aula o responsabile di riserva.
     *
     * @param array<string, mixed>|null $utente la riga di utenti
     */
    public function eReferente(?array $utente, ?int $aulaId = null): bool
    {
        $aule = $this->auleDelReferente($utente);

        return $aule === null || ($aulaId === null ? $aule !== [] : in_array($aulaId, $aule, true));
    }

    /**
     * Le aule di cui l'utente è referente. null = tutte (è responsabile di riserva); [] = nessuna.
     *
     * @param array<string, mixed>|null $utente la riga di utenti
     * @return list<int>|null
     */
    public function auleDelReferente(?array $utente): ?array
    {
        $pid = trim((string) ($utente['persona_id'] ?? ''));
        if ($utente === null || empty($utente['id']) || $pid === '') {
            return [];
        }
        try {
            $righe = $this->db->righe('SELECT ambito, aula_id, persona_id FROM sos_referenti WHERE persona_id = ?', [$pid]);
        } catch (Throwable $e) {
            error_log('[SOS aule] referenti non letti: ' . $e->getMessage());

            return [];
        }
        $aule = [];
        foreach ($righe as $r) {
            if (!self::collegata($utente, [(string) $r['persona_id']])) {
                continue;
            }
            if ($r['ambito'] === self::RISERVA) {
                return null;
            }
            $aule[] = (int) $r['aula_id'];
        }

        return $aule;
    }

    /** Aggiunge una persona dell'anagrafe ai referenti di un'aula (ambito «aula») o alla riserva (ambito «riserva», senza aula). */
    public function aggiungiReferente(string $ambito, ?int $aulaId, string $personaId, int $da): Esito
    {
        if ($ambito !== self::AULA && $ambito !== self::RISERVA) {
            return Esito::errore('Lista non valida.');
        }
        $aulaId = $ambito === self::AULA ? (int) $aulaId : null;
        if ($ambito === self::AULA && $this->db->riga('SELECT id FROM sos_aule WHERE id = ?', [$aulaId]) === null) {
            return Esito::errore('L\'aula non c\'è più.');
        }
        $persona = $this->db->riga('SELECT id, nome, cognome FROM personale_ateneo WHERE id = ? LIMIT 1', [trim($personaId)]);
        if ($persona === null) {
            return Esito::errore('La persona non è nell\'anagrafe di Ateneo: cercala e sceglila dall\'elenco.');
        }
        $nome = trim(trim((string) $persona['nome']) . ' ' . trim((string) $persona['cognome']));
        // per la riserva aula_id è NULL e l'UNIQUE del database non ferma i doppioni: si controlla qui
        if ($this->db->valore('SELECT COUNT(*) FROM sos_referenti WHERE ambito = ? AND aula_id <=> ? AND persona_id = ?', [$ambito, $aulaId, (string) $persona['id']]) > 0) {
            return Esito::errore($nome . ' è già in questa lista.');
        }
        $n = $this->db->esegui(
            'INSERT INTO sos_referenti (ambito, aula_id, persona_id, nominativo, aggiunto_il, aggiunto_da) VALUES (?, ?, ?, ?, ?, ?)',
            [$ambito, $aulaId, (string) $persona['id'], mb_substr($nome, 0, 200), $this->adesso(), $da > 0 ? $da : null]
        );

        return $n === 1 ? Esito::ok($nome . ' è stato aggiunto.') : Esito::errore('Non è stato possibile salvare la persona: riprova tra qualche minuto.');
    }

    public function togliReferente(string $ambito, ?int $aulaId, string $personaId): Esito
    {
        $aulaId = $ambito === self::AULA ? (int) $aulaId : null;
        $n = $this->db->esegui('DELETE FROM sos_referenti WHERE ambito = ? AND aula_id <=> ? AND persona_id = ?', [$ambito, $aulaId, trim($personaId)]);

        return $n > 0 ? Esito::ok('Persona tolta dalla lista.') : Esito::errore('La persona non è più in questa lista.');
    }

    // ─────────────────────────── Studenti ───────────────────────────

    /** @return list<array<string, mixed>> le righe di sos_studenti con «entrato» (c'è un account per email verificata o per matricola) e «avvisi» */
    public function studenti(): array
    {
        $righe = $this->db->righe('SELECT * FROM sos_studenti ORDER BY cognome, nome, id');
        $oggi = $this->oggi();
        foreach ($righe as &$r) {
            $r['entrato'] = $this->accountDelloStudente($r) !== [];
            $r['avvisi'] = $r['entrato'] ? [] : ['Non è ancora entrato nel portale.'];
            // uno studente spento si vede già come spento: l'avviso del periodo serve a quello acceso che oggi non può intervenire
            if ((int) $r['attivo'] === 1 && !self::attivoIl($r, $oggi)) {
                $r['avvisi'][] = 'Fuori periodo: oggi non gli si può affidare niente.';
            }
        }
        unset($r);

        return $righe;
    }

    /** Gli studenti a cui oggi si può affidare un intervento. @return list<array<string, mixed>> */
    public function studentiAttiviOggi(): array
    {
        $oggi = $this->oggi();

        return array_values(array_filter(
            $this->db->righe('SELECT * FROM sos_studenti WHERE attivo = 1 ORDER BY cognome, nome, id'),
            static fn (array $s): bool => self::attivoIl($s, $oggi)
        ));
    }

    /** @return array<string, mixed>|null */
    public function studentePerId(int $id): ?array
    {
        return $this->db->riga('SELECT * FROM sos_studenti WHERE id = ?', [$id]);
    }

    /** Lo studente di questo account, se oggi può intervenire. @param array<string, mixed>|null $utente @return array<string, mixed>|null */
    public function studenteDi(?array $utente): ?array
    {
        if ($utente === null || empty($utente['id'])) {
            return null;
        }

        return self::studenteValido($utente, $this->db->righe('SELECT * FROM sos_studenti WHERE attivo = 1 ORDER BY id'), $this->oggi());
    }

    /**
     * Gli account con questa email VERIFICATA. Servono a chi deve avvisare qualcuno che non è nell'anagrafe (per uno studente: accountDelloStudente).
     *
     * @return list<int>
     */
    public function accountDellEmail(string $email): array
    {
        $email = mb_strtolower(trim($email));
        if ($email === '') {
            return [];
        }
        $account = [];
        foreach ($this->db->righe('SELECT * FROM utenti WHERE LOWER(email) = ?', [$email]) as $u) {
            if (UtenteRepository::emailVerificata($u) === $email) {
                $account[] = (int) $u['id'];
            }
        }

        return $account;
    }

    /**
     * Gli account di uno studente, gli stessi che studenteDi riconosce: quelli con la sua email verificata più quelli con la sua matricola, senza doppioni.
     *
     * @param array<string, mixed> $riga riga di sos_studenti
     * @return list<int>
     */
    public function accountDelloStudente(array $riga): array
    {
        $account = $this->accountDellEmail((string) ($riga['email'] ?? ''));
        $matricola = self::matricolaPulita((string) ($riga['matricola'] ?? ''));
        if ($matricola !== '') {
            // il LIKE prende le forme «urn:…:123456»; a dire se è la stessa è matricolaPulita
            $trovati = $this->db->righe(
                'SELECT id, matricola_studente FROM utenti WHERE LOWER(TRIM(matricola_studente)) = ? OR LOWER(TRIM(matricola_studente)) LIKE ? ORDER BY id',
                [$matricola, '%:' . addcslashes($matricola, '%_\\')]
            );
            foreach ($trovati as $u) {
                if (self::matricolaPulita((string) $u['matricola_studente']) === $matricola) {
                    $account[] = (int) $u['id'];
                }
            }
        }

        return array_values(array_unique($account));
    }

    /**
     * Chi è già entrato nel portale con una matricola da studente e non è ancora tra gli studenti di SOS aule (né per matricola né per email verificata).
     * Il testo si cerca in cognome, nome, matricola ed email dell'account.
     *
     * @return list<array{id: int, nome: string, cognome: string, matricola: string, email: string}> «email» è quella verificata ('' se non c'è)
     */
    public function cercaTraGliEntrati(string $testo, int $quanti = 20): array
    {
        $testo = trim($testo);
        if (mb_strlen($testo) < 2) {
            return [];
        }
        $matricole = [];
        $indirizzi = [];
        foreach ($this->db->righe('SELECT email, matricola FROM sos_studenti') as $s) {
            $matricole[self::matricolaPulita((string) $s['matricola'])] = true;
            $indirizzi[mb_strtolower(trim((string) $s['email']))] = true;
        }
        unset($matricole[''], $indirizzi['']);

        $like = '%' . addcslashes($testo, '%_\\') . '%';
        $trovati = [];
        // il limite si applica qui e non nella query: prima vanno tolti quelli già in elenco
        foreach ($this->db->righe(
            "SELECT * FROM utenti WHERE TRIM(IFNULL(matricola_studente, '')) <> '' AND (cognome LIKE ? OR nome LIKE ? OR matricola_studente LIKE ? OR email LIKE ?)
             ORDER BY cognome, nome, id",
            [$like, $like, $like, $like]
        ) as $u) {
            $matricola = self::matricolaPulita((string) $u['matricola_studente']);
            $email = (string) UtenteRepository::emailVerificata($u);
            if ($matricola === '' || isset($matricole[$matricola]) || ($email !== '' && isset($indirizzi[$email]))) {
                continue;
            }
            $trovati[] = ['id' => (int) $u['id'], 'nome' => (string) $u['nome'], 'cognome' => (string) $u['cognome'], 'matricola' => $matricola, 'email' => $email];
            if (count($trovati) >= $quanti) {
                break;
            }
        }

        return $trovati;
    }

    /** Aggiunge tra gli studenti una persona già entrata nel portale: tutto si rilegge dal suo account, il periodo resta vuoto. */
    public function aggiungiDaUtente(int $utenteId, int $da): Esito
    {
        $u = $this->db->riga('SELECT * FROM utenti WHERE id = ?', [$utenteId]);
        $matricola = self::matricolaPulita((string) ($u['matricola_studente'] ?? ''));
        if ($u === null || $matricola === '') {
            return Esito::errore('Questa persona non risulta tra gli studenti entrati nel portale.');
        }
        $x = $this->aggiungiStudente([
            'nome' => (string) $u['nome'], 'cognome' => (string) $u['cognome'], 'email' => (string) UtenteRepository::emailVerificata($u), 'matricola' => $matricola,
        ], $da);

        return $x->riuscito ? Esito::ok('Aggiunto: se serve, imposta il periodo (dal/al) con Modifica.') : $x;
    }

    /** @param array<string, mixed> $dati nome, cognome, email e/o matricola (ne basta una), dal, al (Y-m-d o vuoti), note, attivo (se manca: sì) */
    public function aggiungiStudente(array $dati, int $da): Esito
    {
        $s = $this->leggiStudente($dati, 0);
        if (is_string($s)) {
            return Esito::errore($s);
        }
        $id = $this->db->inserisci(
            'INSERT INTO sos_studenti (nome, cognome, email, matricola, dal, al, note, attivo, aggiunto_il, aggiunto_da) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$s['nome'], $s['cognome'], $s['email'], $s['matricola'], $s['dal'], $s['al'], $s['note'], $s['attivo'], $this->adesso(), $da > 0 ? $da : null]
        );

        return $id > 0 ? Esito::ok($s['nome'] . ' ' . $s['cognome'] . ' è stato aggiunto.') : Esito::errore('Non è stato possibile salvare lo studente: riprova tra qualche minuto.');
    }

    /** @param array<string, mixed> $dati come aggiungiStudente */
    public function modificaStudente(int $id, array $dati): Esito
    {
        if ($this->studentePerId($id) === null) {
            return Esito::errore('Lo studente non è più in elenco.');
        }
        $s = $this->leggiStudente($dati, $id);
        if (is_string($s)) {
            return Esito::errore($s);
        }
        $n = $this->db->esegui(
            'UPDATE sos_studenti SET nome = ?, cognome = ?, email = ?, matricola = ?, dal = ?, al = ?, note = ?, attivo = ? WHERE id = ?',
            [$s['nome'], $s['cognome'], $s['email'], $s['matricola'], $s['dal'], $s['al'], $s['note'], $s['attivo'], $id]
        );

        return $n >= 0 ? Esito::ok($s['nome'] . ' ' . $s['cognome'] . ' è stato salvato.') : Esito::errore('Non è stato possibile salvare lo studente: riprova tra qualche minuto.');
    }

    /**
     * I controlli comuni a chi si aggiunge e a chi si modifica.
     *
     * @param array<string, mixed> $dati
     * @param int $id lo studente che si sta modificando (0 = nuovo), per non vederlo come doppione di se stesso
     * @return array{nome: string, cognome: string, email: ?string, matricola: ?string, dal: ?string, al: ?string, note: string, attivo: int}|string la riga pronta, o il motivo per cui non va
     */
    private function leggiStudente(array $dati, int $id): array|string
    {
        $testo = static fn (string $k): string => trim((string) ($dati[$k] ?? ''));
        $nome = $testo('nome');
        $cognome = $testo('cognome');
        $email = mb_strtolower($testo('email'));
        $matricola = self::matricolaPulita($testo('matricola'));
        if ($nome === '' || $cognome === '' || mb_strlen($nome) > 100 || mb_strlen($cognome) > 100) {
            return 'Scrivi nome e cognome (al massimo 100 caratteri l\'uno).';
        }
        if ($email === '' && $matricola === '') {
            return self::SERVE_UN_RECAPITO;
        }
        if ($email !== '' && (mb_strlen($email) > 150 || filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
            return 'Scrivi un indirizzo email valido.';
        }
        if (mb_strlen($matricola) > 50) {
            return 'La matricola è troppo lunga (al massimo 50 caratteri).';
        }
        foreach (['dal', 'al'] as $k) {
            if ($testo($k) !== '' && !(preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $testo($k), $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]))) {
                return 'Le date del periodo non sono valide.';
            }
        }
        if ($testo('dal') !== '' && $testo('al') !== '' && $testo('al') < $testo('dal')) {
            return 'La fine del periodo viene prima dell\'inizio.';
        }
        if ($email !== '' && $this->db->riga('SELECT id FROM sos_studenti WHERE email = ? AND id <> ?', [$email, $id]) !== null) {
            return 'C\'è già uno studente con questa email.';
        }
        if ($matricola !== '' && $this->db->riga('SELECT id FROM sos_studenti WHERE matricola = ? AND id <> ?', [$matricola, $id]) !== null) {
            return 'C\'è già uno studente con questa matricola.';
        }

        return [
            'nome' => $nome, 'cognome' => $cognome, 'email' => $email === '' ? null : $email, 'matricola' => $matricola === '' ? null : $matricola, 'dal' => $testo('dal') ?: null, 'al' => $testo('al') ?: null,
            'note' => mb_substr($testo('note'), 0, 500), 'attivo' => !array_key_exists('attivo', $dati) || !empty($dati['attivo']) ? 1 : 0,
        ];
    }

    /** Toglie lo studente; se ha segnalazioni affidate resta in elenco, spento (il registro deve continuare a dire chi è intervenuto). */
    public function togliStudente(int $id): Esito
    {
        $s = $this->studentePerId($id);
        if ($s === null) {
            return Esito::errore('Lo studente non è più in elenco.');
        }
        $nome = trim($s['nome'] . ' ' . $s['cognome']);
        if ((int) $this->db->valore('SELECT COUNT(*) FROM sos_segnalazioni WHERE assegnata_a_studente = ?', [$id]) > 0) {
            $this->db->esegui('UPDATE sos_studenti SET attivo = 0 WHERE id = ?', [$id]);

            return Esito::ok($nome . ' ha delle segnalazioni: non è stato cancellato, ma spento.');
        }
        $this->db->esegui('DELETE FROM sos_studenti WHERE id = ?', [$id]);

        return Esito::ok($nome . ' è stato tolto.');
    }

    // ─────────────────────────── Interno ───────────────────────────

    /**
     * Una lista con l'email di adesso, gli account collegati e gli avvisi per la scheda dell'amministratore.
     *
     * @return list<array{persona_id: string, nominativo: string, nome: string, email: string, in_anagrafe: bool, account: bool, utenti: list<int>, avvisi: list<string>}>
     */
    private function lista(string $ambito, ?int $aulaId): array
    {
        $righe = $this->db->righe(
            'SELECT r.persona_id, r.nominativo AS copiato, p.nome, p.cognome, p.email, p.attivo
             FROM sos_referenti r LEFT JOIN personale_ateneo p ON p.id = r.persona_id
             WHERE r.ambito = ? AND r.aula_id <=> ? ORDER BY r.nominativo, r.id',
            [$ambito, $aulaId]
        );
        $account = [];
        if ($righe !== []) {
            $ids = array_map(static fn (array $r): string => (string) $r['persona_id'], $righe);
            foreach ($this->db->righe('SELECT id, persona_id FROM utenti WHERE persona_id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')', $ids) as $u) {
                $account[(string) $u['persona_id']][] = (int) $u['id'];
            }
        }
        $out = [];
        foreach ($righe as $r) {
            $pid = (string) $r['persona_id'];
            $inAnagrafe = $r['attivo'] !== null && (int) $r['attivo'] === 1;
            $email = trim((string) ($r['email'] ?? ''));
            $email = filter_var($email, FILTER_VALIDATE_EMAIL) === false ? '' : $email;
            $nome = trim((string) ($r['nome'] ?? ''));
            $completo = trim($nome . ' ' . trim((string) ($r['cognome'] ?? '')));
            $avvisi = [];
            if (!$inAnagrafe) {
                $avvisi[] = 'Non è più in anagrafe: non riceve niente.';
            } elseif ($email === '') {
                $avvisi[] = 'Senza email in anagrafe: non riceve niente.';
            }
            if (!isset($account[$pid])) {
                $avvisi[] = 'Non è ancora entrato nel portale: non può prendere in carico.';
            }
            $out[] = [
                'persona_id' => $pid,
                'nominativo' => $completo !== '' ? $completo : (string) $r['copiato'],
                'nome' => $nome !== '' ? $nome : (string) $r['copiato'],
                'email' => $email,
                'in_anagrafe' => $inAnagrafe,
                'account' => isset($account[$pid]),
                'utenti' => $account[$pid] ?? [],
                'avvisi' => $avvisi,
            ];
        }

        return $out;
    }

    private function oggi(): string
    {
        return $this->orologio->adesso()->format('Y-m-d');
    }

    private function adesso(): string
    {
        return $this->orologio->adesso()->format('Y-m-d H:i:s');
    }
}
