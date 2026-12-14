<?php

declare(strict_types=1);

namespace App\Auth;

use App\Core\Database;

/** Utenti del portale (tabella utenti). */
final class UtenteRepository
{
    /** Il nome dei ruoli di base (ruolo_id e ruoli_secondari), per il profilo. */
    public const NOMI_RUOLI = [1 => 'Amministratore', 2 => 'Gestore', 3 => 'Studente', 4 => 'Dipendente', 5 => 'Esterno'];

    public function __construct(private Database $db)
    {
    }

    /** @return array<string, mixed>|null riga completa (come $user_info del middleware) */
    public function perId(int $id): ?array
    {
        return $id > 0 ? $this->db->riga('SELECT * FROM utenti WHERE id = ?', [$id]) : null;
    }

    /** La scheda di Ateneo c'è e non è più attiva (chi ha lasciato l'Ateneo). false anche se la scheda non esiste: gli esterni non ne hanno. */
    public function schedaNonAttiva(string $personaId): bool
    {
        $attivo = $this->db->valore('SELECT attivo FROM personale_ateneo WHERE id = ?', [$personaId]);

        return $attivo !== null && (int) $attivo === 0;
    }

    /** @return array<string, array<string, mixed>> ruolo, struttura, gruppo e stato in Ateneo delle persone dell'anagrafe, per id (letto a parte: le due tabelle possono avere collation diverse) */
    public function personaleAteneoPerId(): array
    {
        $out = [];
        foreach ($this->db->righe('SELECT id, ruolo, struttura, gruppo, attivo FROM personale_ateneo') as $x) {
            $out[(string) $x['id']] = $x;
        }

        return $out;
    }

    /** @return array<string, mixed>|null riga completa con il nome del ruolo principale (ruolo_nome) */
    public function perCodiceFiscaleConRuolo(string $cf): ?array
    {
        return $this->db->riga('SELECT u.*, r.nome as ruolo_nome FROM utenti u LEFT JOIN ruoli r ON u.ruolo_id = r.id WHERE u.codice_fiscale = ? LIMIT 1', [$cf]);
    }

    /** @return array<string, mixed>|null riga completa con il nome del ruolo principale (ruolo_nome) */
    public function perIdConRuolo(int $id): ?array
    {
        return $this->db->riga('SELECT u.*, r.nome as ruolo_nome FROM utenti u LEFT JOIN ruoli r ON u.ruolo_id = r.id WHERE u.id = ? LIMIT 1', [$id]);
    }

    /** @return list<array<string, mixed>> tutti gli utenti, in ordine di cognome e nome */
    public function tutti(): array
    {
        return $this->db->righe('SELECT * FROM utenti ORDER BY cognome ASC, nome ASC');
    }

    /** Email recuperata dall'IdP per chi non l'aveva nel database. */
    public function impostaEmail(int $id, string $email): void
    {
        $this->db->esegui('UPDATE utenti SET email = ? WHERE id = ?', [$email, $id]);
    }

    /**
     * Accesso SSO di un utente già registrato: data dell'accesso, email dell'IdP (se non personalizzata dall'utente)
     * e nome/cognome se erano rimasti vuoti. La matricola da studente, se l'Ateneo la dà, segue quella dell'IdP (account nati prima della colonna,
     * passaggio alla magistrale); se non la dà, quella salvata resta.
     */
    public function aggiornaAccessoSso(int $id, string $email, string $nome, string $cognome, string $matricolaStudente = ''): void
    {
        // Oltre i 50 caratteri della colonna non si scrive; e un errore qui non deve mai fermare l'accesso
        if ($matricolaStudente !== '' && mb_strlen($matricolaStudente) <= 50) {
            try {
                $this->db->esegui('UPDATE utenti SET matricola_studente = ? WHERE id = ? AND NOT (matricola_studente <=> ?)', [$matricolaStudente, $id, $matricolaStudente]);
            } catch (\Throwable $e) {
                error_log('Accesso SSO, matricola da studente non aggiornata (utente ' . $id . '): ' . $e->getMessage());
            }
        }
        // Se l'identità (Ateneo, SPID, CIE) dà la STESSA email che l'utente aveva scelto a mano e mai confermato, la conferma l'identità: è la prova che è sua.
        // Un'email diversa non si tocca, e un'identità senza email non verifica mai niente. (Va prima di «email = …»: gli assegnamenti si leggono da sinistra.)
        $identita = strtolower(trim($email));
        $this->db->esegui(
            "UPDATE utenti SET ultimo_accesso = NOW(),
                email_verificata_il = IF(? != '' AND email_personalizzata = 1 AND email_verificata_il IS NULL AND LOWER(TRIM(IFNULL(email, ''))) = ?, NOW(), email_verificata_il),
                email = IF(? != '' AND email_personalizzata = 0, ?, email), nome = IF(nome = 'Utente' AND ? != 'Utente', ?, nome), cognome = IF(cognome = '' AND ? != '', ?, cognome) WHERE id = ?",
            [$identita, $identita, $email, $email, $nome, $nome, $cognome, $cognome, $id]
        );
    }

    /** La data dell'ultimo accesso, per chi rientra con la passkey (l'accesso SSO la scrive in aggiornaAccessoSso). */
    public function segnaAccesso(int $id): void
    {
        $this->db->esegui('UPDATE utenti SET ultimo_accesso = NOW() WHERE id = ?', [$id]);
    }

    /** Nuovo utente dal primo accesso SSO; ritorna l'id creato (0 se non riesce). */
    public function creaDaSso(string $cf, string $nome, string $cognome, string $email, string $matricola, string $matricolaStudente, string $matricolaDipendente, int $ruoloId): int
    {
        return $this->db->inserisci(
            'INSERT INTO utenti (codice_fiscale, nome, cognome, email, matricola, matricola_studente, matricola_dipendente, ruolo_id, ultimo_accesso) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())',
            [$cf, $nome, $cognome, $email, $matricola, $matricolaStudente, $matricolaDipendente, $ruoloId]
        );
    }

    /** Un altro utente (diverso da $escludiId) usa già questa email (confronto senza maiuscole sul database). */
    public function emailUsataDaAltri(string $email, int $escludiId): bool
    {
        return $this->db->riga('SELECT id FROM utenti WHERE LOWER(email) = ? AND id != ? LIMIT 1', [$email, $escludiId]) !== null;
    }

    /**
     * Email scelta dall'utente e confermata con il codice (VerificaEmail): marcata come personalizzata (l'accesso SSO non la sovrascrive più)
     * e verificata. Ritorna false se la query non riesce.
     */
    public function impostaEmailVerificata(int $id, string $email, string $quando): bool
    {
        return $this->db->esegui('UPDATE utenti SET email = ?, email_personalizzata = 1, email_verificata_il = ? WHERE id = ?', [$email, $quando, $id]) >= 0;
    }

    /** @return list<array<string, mixed>> gli account con quell'indirizzo (righe di utenti; di solito zero o uno) */
    public function conEmail(string $email): array
    {
        $email = trim($email);

        return $email === '' ? [] : $this->db->righe('SELECT * FROM utenti WHERE email = ? LIMIT 2', [$email]);
    }

    /**
     * L'email dell'account di cui ci si può fidare, in minuscolo: quella arrivata dal login di Ateneo/SPID/CIE (non personalizzata) oppure scelta
     * dall'utente e confermata con il codice (email_verificata_il). Un'email scelta a mano e mai confermata, o inserita dal pannello, NON è verificata:
     * è lo stesso criterio di ControlloEmailPersonalizzate e della verifica del profilo. Null se non c'è, non è valida o non è verificata.
     *
     * @param array<string, mixed>|null $utente riga di utenti
     */
    public static function emailVerificata(?array $utente): ?string
    {
        if ($utente === null) {
            return null;
        }
        $email = strtolower(trim((string) ($utente['email'] ?? '')));
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }
        $personalizzata = (int) ($utente['email_personalizzata'] ?? 0) === 1;

        return !$personalizzata || !empty($utente['email_verificata_il']) ? $email : null;
    }

    /** @return list<string> email (grezze) degli amministratori globali: ruolo principale o secondario 1 */
    public function emailAmministratori(): array
    {
        $righe = $this->db->righe("SELECT DISTINCT email FROM utenti WHERE (ruolo_id = 1 OR FIND_IN_SET('1', ruoli_secondari) > 0) AND email IS NOT NULL AND email <> ''");

        return array_map(static fn (array $r): string => (string) $r['email'], $righe);
    }

    /**
     * @param list<int> $ids
     * @return list<string> email distinte e non vuote degli utenti indicati
     */
    public function emailDi(array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $righe = $this->db->righe(
            'SELECT DISTINCT email FROM utenti WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ") AND email IS NOT NULL AND email != ''",
            array_map('intval', $ids)
        );

        return array_map(static fn (array $r): string => (string) $r['email'], $righe);
    }

    /**
     * Modifica dal pannello Utenti: ruolo principale e gruppi secondari sempre; nome e cognome se $nome non è null;
     * email (marcata come personalizzata) se $email non è null.
     */
    public function aggiornaDaAdmin(int $id, int $ruoloId, string $ruoliSecondari, ?string $nome, string $cognome, ?string $email): void
    {
        $set = ['ruolo_id = ?', 'ruoli_secondari = ?'];
        $par = [$ruoloId, $ruoliSecondari];
        if ($nome !== null) {
            $set[] = 'nome = ?';
            $set[] = 'cognome = ?';
            $par[] = $nome;
            $par[] = $cognome;
        }
        if ($email !== null) {
            // la verifica vale per quell'indirizzo: se il pannello ne mette uno diverso torna NULL (va prima di «email = ?»: gli assegnamenti si leggono da sinistra)
            $set[] = 'email_verificata_il = IF(LOWER(TRIM(IFNULL(email, \'\'))) = LOWER(TRIM(?)), email_verificata_il, NULL)';
            $set[] = 'email = ?';
            $set[] = 'email_personalizzata = 1';
            $par[] = $email;
            $par[] = $email;
        }
        $par[] = $id;
        $this->db->esegui('UPDATE utenti SET ' . implode(', ', $set) . ' WHERE id = ?', $par);
    }

    /** Elimina l'utente e le sue prenotazioni (prima le prenotazioni, come prima). */
    public function eliminaConPrenotazioni(int $id): void
    {
        $this->db->esegui('DELETE FROM prenotazioni WHERE utente_id = ?', [$id]);
        $this->db->esegui('DELETE FROM utenti WHERE id = ?', [$id]);
    }

    /** @return array<string, mixed>|null l'utente con questa email (minuscola) o collegato a questa persona dell'anagrafe, il più recente */
    public function perEmailOPersona(string $email, string $personaId): ?array
    {
        return $this->db->riga("SELECT id FROM utenti WHERE LOWER(email) = ? OR (? <> '' AND persona_id = ?) ORDER BY ultimo_accesso DESC LIMIT 1", [$email, $personaId, $personaId]);
    }

    /**
     * L'account di una persona dell'anagrafe, per dare permessi: quello collegato a lei (persona_id) oppure quello con la sua email VERIFICATA.
     * A differenza di perEmailOPersona() un'email scritta a mano e mai confermata non basta: chi si scrive l'email di un collega non è il collega.
     *
     * @return array<string, mixed>|null riga completa
     */
    public function perPersonaOEmailVerificata(string $personaId, string $email): ?array
    {
        if ($personaId !== '') {
            $u = $this->db->riga('SELECT * FROM utenti WHERE persona_id = ? ORDER BY ultimo_accesso DESC, id DESC LIMIT 1', [$personaId]);
            if ($u !== null) {
                return $u;
            }
        }
        $email = strtolower(trim($email));
        if ($email === '') {
            return null;
        }
        foreach ($this->db->righe('SELECT * FROM utenti WHERE LOWER(TRIM(email)) = ? ORDER BY ultimo_accesso DESC, id DESC', [$email]) as $u) {
            if (self::emailVerificata($u) === $email) {
                return $u;
            }
        }

        return null;
    }

    /**
     * Account del portale in cui ogni parola cercata compare nel nome, nel cognome o nell'email.
     *
     * @return list<array<string, mixed>> righe complete, in ordine di cognome e nome
     */
    public function cercaPerNomeOEmail(string $testo, int $limite = 25): array
    {
        $parole = array_slice(array_values(array_filter(preg_split('/\s+/u', trim($testo)) ?: [], static fn (string $p): bool => mb_strlen($p) >= 2)), 0, 5);
        if ($parole === []) {
            return [];
        }
        $dove = [];
        $par = [];
        foreach ($parole as $p) {
            $dove[] = '(nome LIKE ? OR cognome LIKE ? OR email LIKE ?)';
            $like = '%' . addcslashes($p, '%_\\') . '%';
            array_push($par, $like, $like, $like);
        }

        return $this->db->righe('SELECT * FROM utenti WHERE ' . implode(' AND ', $dove) . ' ORDER BY cognome, nome LIMIT ' . max(1, $limite), $par);
    }

    /**
     * Gli account che hanno una di queste persone dell'anagrafe o una di queste email (anche non verificata: chi usa il risultato lo controlla).
     *
     * @param list<string> $personaIds
     * @param list<string> $email
     * @return list<array<string, mixed>> righe complete
     */
    public function conPersonaOEmail(array $personaIds, array $email): array
    {
        $personaIds = array_values(array_unique(array_filter($personaIds, static fn (string $x): bool => $x !== '')));
        $email = array_values(array_unique(array_filter(array_map(static fn (string $x): string => strtolower(trim($x)), $email), static fn (string $x): bool => $x !== '')));
        $dove = [];
        if ($personaIds !== []) {
            $dove[] = 'persona_id IN (' . implode(',', array_fill(0, count($personaIds), '?')) . ')';
        }
        if ($email !== []) {
            $dove[] = 'LOWER(TRIM(email)) IN (' . implode(',', array_fill(0, count($email), '?')) . ')';
        }

        return $dove === [] ? [] : $this->db->righe('SELECT * FROM utenti WHERE ' . implode(' OR ', $dove), array_merge($personaIds, $email));
    }

    /** @param list<int> $ids @return array<int, array<string, mixed>> righe complete per id */
    public function perIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0)));
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach ($this->db->righe('SELECT * FROM utenti WHERE id IN (' . implode(',', $ids) . ')') as $u) {
            $out[(int) $u['id']] = $u;
        }

        return $out;
    }

    /** @return list<array<string, mixed>> gli amministratori del portale (ruolo principale o secondario 1), in ordine di cognome e nome */
    public function amministratori(): array
    {
        return $this->db->righe("SELECT * FROM utenti WHERE ruolo_id = 1 OR FIND_IN_SET('1', ruoli_secondari) > 0 ORDER BY cognome, nome");
    }

    /** @return string|null email dell'utente (null se non esiste) */
    public function emailDiUtente(int $id): ?string
    {
        $r = $this->db->riga('SELECT email FROM utenti WHERE id = ? LIMIT 1', [$id]);

        return $r ? ($r['email'] === null ? null : (string) $r['email']) : null;
    }
}
