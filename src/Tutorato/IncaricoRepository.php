<?php

declare(strict_types=1);

namespace App\Tutorato;

use App\Core\Database;
use App\Eventi\Righe;

/** Lettere di incarico (tabella tutorato_incarichi) e il loro storico (tutorato_eventi). */
final class IncaricoRepository
{
    /** Colonne del bando che accompagnano ogni lettera (decreti, direttore, operatore, ufficio che paga). */
    private const DATI_BANDO = 'b.titolo AS bando_titolo, b.anno_accademico, b.decreto_bando, b.decreto_bando_data, b.decreto_commissione, b.decreto_commissione_data,
                    b.decreto_atti, b.decreto_atti_data, b.decreto_bando_file, b.decreto_commissione_file, b.decreto_atti_file, b.ufficio_ateneo_id,
                    b.direttore_persona_id, b.direttore_nome, b.direttore_email, b.direttore_cf, b.operatore_id, b.luogo';

    public function __construct(private Database $db, private PartiIncaricoRepository $parti)
    {
    }

    /**
     * Lettera con i dati del bando (decreti, direttore, operatore); valori come testo, come li dava $conn->query(). In più 'docenti' e 'insegnamenti':
     * le liste di PartiIncaricoRepository (nell'ordine di firma e della tabella della lettera).
     *
     * @return array<string, mixed>|null
     */
    public function perId(int $id): ?array
    {
        $i = Righe::riga($this->db->riga(
            'SELECT i.*, ' . self::DATI_BANDO . '
             FROM tutorato_incarichi i JOIN tutorato_bandi b ON b.id = i.bando_id WHERE i.id = ?',
            [$id]
        ));
        if ($i === null) {
            return null;
        }
        $i['docenti'] = $this->parti->docenti($id);
        $i['insegnamenti'] = $this->parti->insegnamenti($id);

        return $i;
    }

    /**
     * Id della lettera con quel link personale ($ruolo: studente | docente | direttore | fine), 0 se non c'è. I link del docente (firma della lettera e
     * fine attività) si cercano prima tra i docenti della lettera (tutorato_docenti), poi nelle colonne di prima.
     */
    public function idPerToken(string $ruolo, string $token): int
    {
        if (!in_array($ruolo, Costanti::RUOLI_TOKEN, true)) {
            return 0;
        }
        if ($ruolo === 'docente' || $ruolo === 'fine') {
            $d = $this->parti->docentePerToken($ruolo === 'docente' ? 'firma' : 'fine', $token);
            if ($d !== null) {
                return (int) $d['incarico_id'];
            }
        }

        return (int) $this->db->valore("SELECT id FROM tutorato_incarichi WHERE token_$ruolo = ? LIMIT 1", [$token]);
    }

    /**
     * Le lettere di un bando (annullate in fondo).
     *
     * @return list<array<string, mixed>>
     */
    public function delBando(int $bandoId): array
    {
        return $this->db->righe("SELECT * FROM tutorato_incarichi WHERE bando_id = ? ORDER BY stato = 'annullata', cognome, nome", [$bandoId]);
    }

    /**
     * Le lettere firmate o protocollate che riguardano una persona (come tutor: codice fiscale; come docente responsabile: email, codice fiscale o scheda
     * dell'anagrafe: uno qualunque dei docenti della lettera), con i dati del bando, dalla più recente. Una sola lettura delle lettere, qualunque sia il numero
     * di lettere dell'archivio; a ognuna delle lettere trovate si aggiungono 'docenti' e 'insegnamenti' (come perId()).
     *
     * @return list<array<string, mixed>>
     */
    public function firmateDi(string $codiceFiscale, string $email, string $personaId): array
    {
        $cf = strtoupper(trim($codiceFiscale));
        $email = strtolower(trim($email));
        $condizioni = [];
        $par = [];
        $docenteDellaLettera = static fn (string $c): string => "EXISTS (SELECT 1 FROM tutorato_docenti d WHERE d.incarico_id = i.id AND $c)";
        if ($cf !== '') {
            $condizioni[] = 'UPPER(i.codice_fiscale) = ?';
            $condizioni[] = 'UPPER(i.docente_cf) = ?';
            $condizioni[] = $docenteDellaLettera('UPPER(d.cf) = ?');
            array_push($par, $cf, $cf, $cf);
        }
        if ($email !== '') {
            $condizioni[] = 'LOWER(i.docente_email) = ?';
            $condizioni[] = $docenteDellaLettera('LOWER(d.email) = ?');
            array_push($par, $email, $email);
        }
        if ($personaId !== '') {
            $condizioni[] = 'i.docente_persona_id = ?';
            $condizioni[] = $docenteDellaLettera('d.persona_id = ?');
            array_push($par, $personaId, $personaId);
        }
        if (!$condizioni) {
            return [];
        }

        $righe = $this->db->righe(
            "SELECT i.*, " . self::DATI_BANDO . "
             FROM tutorato_incarichi i JOIN tutorato_bandi b ON b.id = i.bando_id
             WHERE i.stato IN ('firmata', 'protocollata') AND (" . implode(' OR ', $condizioni) . ')
             ORDER BY i.creata_il DESC',
            $par
        );

        return array_map(function (array $r): array {
            $r = (array) Righe::riga($r);
            $r['docenti'] = $this->parti->docenti((int) $r['id']);
            $r['insegnamenti'] = $this->parti->insegnamenti((int) $r['id']);

            return $r;
        }, $righe);
    }

    /**
     * Le lettere che aspettano una firma (docente, Direttore o fine attività), con i giorni di attesa: chi può firmare lo decide ServizioIncarichi.
     *
     * @return list<array<string, mixed>>
     */
    public function inFirma(): array
    {
        $righe = $this->db->righe(
            "SELECT i.*, " . self::DATI_BANDO . ", DATEDIFF(NOW(), COALESCE(i.aggiornata_il, i.creata_il)) AS gg
             FROM tutorato_incarichi i JOIN tutorato_bandi b ON b.id = i.bando_id
             WHERE i.anonimizzata = 0 AND (i.stato IN ('confermata', 'firmata_docente') OR i.fine_stato = 'da_firmare') ORDER BY COALESCE(i.aggiornata_il, i.creata_il)"
        );
        // Chi firma la lettera adesso lo dice l'ordine dei docenti, e le dichiarazioni di fine attività sono una per docente: queste lettere li portano con sé
        foreach ($righe as &$r) {
            if ((string) $r['stato'] === 'confermata' || (string) $r['fine_stato'] === 'da_firmare') {
                $r['docenti'] = $this->parti->docenti((int) $r['id']);
            }
        }
        unset($r);

        return $righe;
    }

    /**
     * Id delle lettere da seguire con i promemoria e i solleciti (non ancora anonimizzate).
     *
     * @return list<int>
     */
    public function idDaSeguire(): array
    {
        return array_map(static fn (array $r): int => (int) $r['id'], $this->db->righe("SELECT id FROM tutorato_incarichi WHERE stato IN ('confermata', 'firmata_docente', 'firmata', 'protocollata') AND anonimizzata = 0"));
    }

    /**
     * Id delle lettere da anonimizzare: annullate o protocollate (con la fine attività firmata, se c'è, e il pagamento fatto o mai iniziato) ferme da più di $mesi mesi.
     *
     * @return list<int>
     */
    public function idDaConservare(int $mesi): array
    {
        return array_map(static fn (array $r): int => (int) $r['id'], $this->db->righe(
            "SELECT id FROM tutorato_incarichi WHERE anonimizzata = 0 AND COALESCE(aggiornata_il, creata_il) < NOW() - INTERVAL ? MONTH
             AND (stato = 'annullata' OR (stato = 'protocollata' AND fine_stato IN ('', 'firmata', 'protocollata') AND pagamento_stato IN ('', 'pagata'))) LIMIT 500",
            [$mesi]
        ));
    }

    /**
     * Storico della lettera, dal più vecchio.
     *
     * @return list<array<string, mixed>>
     */
    public function eventi(int $id): array
    {
        return $this->db->righe('SELECT * FROM tutorato_eventi WHERE incarico_id = ? ORDER BY creato_il, id', [$id]);
    }

    /** Storico della lettera (chi, cosa, quando, da quale indirizzo) e data dell'ultimo aggiornamento. */
    public function aggiungiEvento(int $id, string $tipo, string $testo, string $autore, string $ip): void
    {
        $this->db->esegui('INSERT INTO tutorato_eventi (incarico_id, tipo, testo, autore, ip) VALUES (?, ?, ?, ?, ?)', [$id, $tipo, $testo, $autore, $ip]);
        $this->db->esegui('UPDATE tutorato_incarichi SET aggiornata_il = NOW() WHERE id = ?', [$id]);
    }

    /** Cancella gli indirizzi IP dallo storico (conservazione dei dati). */
    public function cancellaIpEventi(int $id): void
    {
        $this->db->esegui("UPDATE tutorato_eventi SET ip = '' WHERE incarico_id = ?", [$id]);
    }

    /**
     * Lettera nuova in bozza, con le sue righe (PartiIncaricoRepository::sostituisci(); null = una riga fatta dalle colonne).
     *
     * @param list<mixed> $v bando, codice, genere, cognome, nome, luogo e data di nascita, residenza (comune, indirizzo, civico), codice fiscale, email, telefono, attività, ore, periodo, compenso, docente (persona, nome, cognome, email, cf), data lettera
     * @param list<array<string, mixed>>|null $righe
     */
    public function inserisci(array $v, ?array $righe = null): int
    {
        $id = $this->db->inserisci(
            'INSERT INTO tutorato_incarichi (bando_id, codice, genere, cognome, nome, luogo_nascita, data_nascita, comune_residenza, indirizzo, civico, codice_fiscale, email, telefono, attivita, ore, periodo, compenso,
                                  docente_persona_id, docente_nome, docente_cognome, docente_email, docente_cf, data_lettera, aggiornata_il) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())',
            $v
        );
        if ($id) {
            $this->db->esegui('UPDATE tutorato_incarichi i JOIN tutorato_bandi b ON b.id = i.bando_id SET i.iter = b.iter WHERE i.id = ?', [$id]);
            $this->salvaRighe($id, $righe);
        }

        return $id;
    }

    /**
     * @param list<mixed> $v come inserisci() senza bando e codice
     * @param list<array<string, mixed>>|null $righe come inserisci()
     */
    public function aggiornaBozza(int $id, array $v, ?array $righe = null): void
    {
        $this->db->esegui(
            'UPDATE tutorato_incarichi SET genere=?, cognome=?, nome=?, luogo_nascita=?, data_nascita=?, comune_residenza=?, indirizzo=?, civico=?, codice_fiscale=?, email=?, telefono=?, attivita=?, ore=?, periodo=?, compenso=?,
                                  docente_persona_id=?, docente_nome=?, docente_cognome=?, docente_email=?, docente_cf=?, data_lettera=?, aggiornata_il=NOW() WHERE id=?',
            [...$v, $id]
        );
        $this->salvaRighe($id, $righe);
    }

    /**
     * Docenti e righe della lettera in bozza e il riassunto nelle colonne. Senza righe (finché il pannello non le scrive) una riga fatta dalle colonne.
     *
     * @param list<array<string, mixed>>|null $righe
     */
    private function salvaRighe(int $id, ?array $righe): void
    {
        $righe ??= array_filter([$this->parti->rigaDallaLettera($id)]);
        if ($righe && !$this->parti->sostituisci($id, array_values($righe))) {
            error_log("[tutorato] lettera $id: docenti e insegnamenti non salvati");
        }
    }

    /**
     * Import della graduatoria: nuovi insegnamenti in una lettera in bozza ($righe = TUTTE, quelle di prima e le nuove, come per inserisci()). Codice fiscale
     * ed email del vincitore scritti nell'anteprima completano solo quelli che mancano. false se la lettera non è in bozza o le righe non si salvano.
     *
     * @param list<array<string, mixed>> $righe
     */
    public function riscriviRighe(int $id, array $righe, string $codiceFiscale, string $email): bool
    {
        if (!$this->parti->sostituisci($id, $righe)) {
            return false;
        }
        $this->db->esegui("UPDATE tutorato_incarichi SET codice_fiscale = IF(codice_fiscale = '', ?, codice_fiscale), email = IF(email = '', ?, email), aggiornata_il = NOW() WHERE id = ?",
            [$codiceFiscale, $email, $id]);

        return true;
    }

    /** Cognome e nome come si confrontano (maiuscole, spazi e apostrofi del Word non contano); '' se ne manca uno. */
    public static function chiaveVincitore(string $cognome, string $nome): string
    {
        $cognome = self::normalizza($cognome);
        $nome = self::normalizza($nome);

        return $cognome === '' || $nome === '' ? '' : $cognome . '|' . $nome;
    }

    /** Stesso insegnamento: stesso nome e, se tutti e due lo dicono, stesso corso di laurea. */
    public static function stessoInsegnamento(string $insegnamento, string $corso, string $altro, string $altroCorso): bool
    {
        [$a, $b] = [self::normalizza($corso), self::normalizza($altroCorso)];

        return self::normalizza($insegnamento) === self::normalizza($altro) && ($a === '' || $b === '' || $a === $b);
    }

    private static function normalizza(string $s): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', str_replace(['’', '‘', '`', '´'], "'", $s))));
    }

    /**
     * Le lettere (non annullate) del bando intestate a quella persona, dalla più vecchia: stesso cognome e nome e, se il codice fiscale c'è da tutte e due
     * le parti, lo stesso (due omonimi con codici diversi non sono la stessa persona).
     *
     * @return list<array<string, mixed>>
     */
    public function lettereDelVincitore(int $bandoId, string $cognome, string $nome, string $codiceFiscale = ''): array
    {
        $chiave = self::chiaveVincitore($cognome, $nome);
        if ($chiave === '') {
            return [];
        }
        $cf = strtoupper($codiceFiscale);
        $lettere = $this->db->righe("SELECT id, codice, stato, cognome, nome, codice_fiscale, insegnamento_docente, corso_laurea FROM tutorato_incarichi WHERE bando_id = ? AND stato <> 'annullata' ORDER BY id", [$bandoId]);

        return array_values(array_filter($lettere, static function (array $i) use ($chiave, $cf): bool {
            $suo = strtoupper((string) $i['codice_fiscale']);

            return self::chiaveVincitore((string) $i['cognome'], (string) $i['nome']) === $chiave && ($cf === '' || $suo === '' || $suo === $cf);
        }));
    }

    /** L'insegnamento è già in una lettera (non annullata) del bando intestata a quella persona, in una riga qualunque (per non importare due volte). */
    public function esisteNelBando(int $bandoId, string $cognome, string $nome, string $insegnamento, string $corso = ''): bool
    {
        foreach ($this->lettereDelVincitore($bandoId, $cognome, $nome) as $i) {
            $righe = $this->parti->insegnamenti((int) $i['id']) ?: [['insegnamento' => $i['insegnamento_docente'], 'corso_laurea' => $i['corso_laurea']]];
            foreach ($righe as $r) {
                if (self::stessoInsegnamento($insegnamento, $corso, (string) $r['insegnamento'], (string) $r['corso_laurea'])) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Nel bando c'è già una lettera (non annullata) con questo codice fiscale intestata a un'altra persona (cognome e nome diversi)? */
    public function codiceFiscaleDiAltraPersona(int $bandoId, string $codiceFiscale, string $cognome, string $nome): bool
    {
        return (int) $this->db->valore("SELECT COUNT(*) FROM tutorato_incarichi WHERE bando_id = ? AND stato <> 'annullata' AND UPPER(codice_fiscale) = ? AND NOT (LOWER(cognome) = ? AND LOWER(nome) = ?)",
            [$bandoId, strtoupper($codiceFiscale), mb_strtolower($cognome), mb_strtolower($nome)]) > 0;
    }

    /** UNILAV del tutor: file e ore a cui si riferisce. */
    public function impostaUnilav(int $id, string $percorso, float $ore): void
    {
        $this->db->esegui('UPDATE tutorato_incarichi SET unilav_file = ?, unilav_il = NOW(), unilav_ore = ?, aggiornata_il = NOW() WHERE id = ?', [$percorso, $ore, $id]);
    }

    /** Il referente ha validato la fine attività e passa la pratica all'ufficio pagamenti, con il compenso finale. */
    public function passaAiPagamenti(int $id, string $da, float $compensoFinale): void
    {
        $this->db->esegui("UPDATE tutorato_incarichi SET fine_validata_il = NOW(), fine_validata_da = ?, compenso_finale = ?, pagamento_stato = 'in_ufficio', pagamento_passato_il = NOW(),
            pagamento_passato_da = ?, pagamento_nota = '', aggiornata_il = NOW() WHERE id = ?", [mb_substr($da, 0, 255), $compensoFinale, mb_substr($da, 0, 255), $id]);
    }

    /** L'ufficio pagamenti rimanda la pratica al referente con una nota. */
    public function rimandaAlReferente(int $id, string $nota): void
    {
        $this->db->esegui("UPDATE tutorato_incarichi SET pagamento_stato = 'rimandata', pagamento_nota = ?, fine_validata_il = NULL, aggiornata_il = NOW() WHERE id = ?", [mb_substr($nota, 0, 500), $id]);
    }

    /** Pagamento disposto. */
    public function segnaPagata(int $id, string $data, string $riferimento, string $da): void
    {
        $this->db->esegui("UPDATE tutorato_incarichi SET pagamento_stato = 'pagata', pagamento_data = ?, pagamento_riferimento = ?, pagato_il = NOW(), pagato_da = ?, aggiornata_il = NOW() WHERE id = ?",
            [$data, mb_substr($riferimento, 0, 100), mb_substr($da, 0, 255), $id]);
    }

    /**
     * Il referente rimanda la fine attività al docente: deve rivederla e firmarla di nuovo.
     *
     * @param array<string, mixed> $docente come impostaTokenFirma()
     */
    public function riapriFine(int $id, array $docente): void
    {
        if ((int) $docente['id'] === 0) {
            $this->db->esegui("UPDATE tutorato_incarichi SET fine_stato = 'richiesta', fine_firmata_il = NULL, token_fine = NULL, aggiornata_il = NOW() WHERE id = ?", [$id]);

            return;
        }
        $this->parti->riapriFine((int) $docente['id']);
        $this->riassumiFine($id);
    }

    /**
     * Lettere protocollate con la fine attività firmata dal docente, non ancora all'ufficio pagamenti (o rimandate dall'ufficio): da validare.
     *
     * @return list<array<string, string|null>>
     */
    public function daValidare(): array
    {
        return Righe::testo($this->db->righe(
            "SELECT i.*, " . self::DATI_BANDO . " FROM tutorato_incarichi i JOIN tutorato_bandi b ON b.id = i.bando_id
             WHERE i.stato = 'protocollata' AND i.fine_stato IN ('firmata', 'protocollata') AND i.pagamento_stato IN ('', 'rimandata') ORDER BY i.pagamento_stato = 'rimandata' DESC, i.fine_firmata_il, i.cognome"
        ));
    }

    /**
     * Pratiche passate a un ufficio di Ateneo (di cui si pagano i tutor dei suoi bandi), per stato del pagamento.
     *
     * @param list<string> $stati in_ufficio | pagata
     * @return list<array<string, string|null>>
     */
    public function perUfficio(int $ufficioId, array $stati): array
    {
        $stati = array_values(array_intersect($stati, ['in_ufficio', 'pagata']));
        if (!$stati) {
            return [];
        }

        return Righe::testo($this->db->righe(
            "SELECT i.*, " . self::DATI_BANDO . " FROM tutorato_incarichi i JOIN tutorato_bandi b ON b.id = i.bando_id
             WHERE b.ufficio_ateneo_id = ? AND i.pagamento_stato IN ('" . implode("','", $stati) . "') ORDER BY i.pagamento_stato = 'pagata', i.pagamento_passato_il, i.cognome",
            [$ufficioId]
        ));
    }

    /**
     * Le lettere di un tutor (dal codice fiscale o dall'email), non annullate, dalla più recente.
     *
     * @return list<array<string, string|null>>
     */
    public function delTutor(string $codiceFiscale, string $email): array
    {
        return Righe::testo($this->db->righe(
            "SELECT i.*, " . self::DATI_BANDO . " FROM tutorato_incarichi i JOIN tutorato_bandi b ON b.id = i.bando_id
             WHERE i.stato <> 'annullata' AND i.stato <> 'bozza' AND ((? <> '' AND i.codice_fiscale = ?) OR (? <> '' AND LOWER(i.email) = ?)) ORDER BY i.creata_il DESC",
            [strtoupper($codiceFiscale), strtoupper($codiceFiscale), strtolower($email), strtolower($email)]
        ));
    }

    /** Cancella la dichiarazione individuale (dati bancari cifrati) e il registro di chi l'ha aperta: conservazione dei dati personali. */
    public function eliminaDichiarazione(int $id): void
    {
        $this->db->esegui('DELETE FROM tutorato_dichiarazioni WHERE incarico_id = ?', [$id]);
        $this->db->esegui('DELETE FROM tutorato_accessi_dati WHERE incarico_id = ?', [$id]);
    }

    /** Iter della lettera (portale | uniticket). */
    public function impostaIter(int $id, string $iter): void
    {
        $this->db->esegui('UPDATE tutorato_incarichi SET iter = ? WHERE id = ?', [Costanti::iterValido($iter), $id]);
    }

    /** L'ufficio ha verificato su Uniticket che il vincitore ha preso servizio. */
    public function segnaPresaServizio(int $id, string $da): void
    {
        $this->db->esegui('UPDATE tutorato_incarichi SET presa_servizio_il = NOW(), presa_servizio_da = ?, aggiornata_il = NOW() WHERE id = ?', [mb_substr($da, 0, 150), $id]);
    }

    /** PDF della dichiarazione individuale (SCAFIS) firmata con i dati SPID/CIE. */
    public function impostaScafis(int $id, string $percorso): void
    {
        $this->db->esegui('UPDATE tutorato_incarichi SET scafis_pdf = ? WHERE id = ?', [$percorso, $id]);
    }

    /** La copia della lettera firmata con la segnatura di protocollo. */
    public function impostaFileSegnato(int $id, string $percorso): void
    {
        $this->db->esegui('UPDATE tutorato_incarichi SET file_segnato = ? WHERE id = ?', [$percorso, $id]);
    }

    public function impostaFilePdf(int $id, string $percorso): void
    {
        $this->db->esegui('UPDATE tutorato_incarichi SET file_pdf = ?, aggiornata_il = NOW() WHERE id = ?', [$percorso, $id]);
    }

    public function segnaInviata(int $id, string $tokenStudente, string $dataLettera): void
    {
        $this->db->esegui("UPDATE tutorato_incarichi SET stato = 'inviata', token_studente = ?, inviata_il = NOW(), data_lettera = ? WHERE id = ?", [$tokenStudente, $dataLettera, $id]);
    }

    /** Lo studente ha confermato: la lettera è «in firma dai docenti». Il link va al docente di turno con impostaTokenFirma(). */
    public function segnaConfermata(int $id, string $firmaJson): void
    {
        $this->db->esegui("UPDATE tutorato_incarichi SET stato = 'confermata', studente_firma_json = ?, confermata_il = NOW() WHERE id = ?", [$firmaJson, $id]);
    }

    /**
     * Il link con cui un docente firma la lettera. Il riassunto nella lettera (token_docente) segue il docente con ordine 1, come le altre colonne docente_*:
     * le pagine e i rapporti che leggono ancora la colonna non cambiano. $docente = una riga di tutorato_docenti (id 0 = docente fatto dalle colonne: solo la colonna).
     *
     * @param array<string, mixed> $docente
     */
    public function impostaTokenFirma(int $id, array $docente, string $token): void
    {
        if ((int) $docente['id'] > 0) {
            $this->parti->impostaTokenFirma((int) $docente['id'], $token);
        }
        if ((int) $docente['ordine'] === 1) {
            $this->db->esegui('UPDATE tutorato_incarichi SET token_docente = ? WHERE id = ?', [$token, $id]);
        }
    }

    /**
     * Un docente ha firmato la lettera: segnato nella sua riga; il conteggio dei solleciti riparte per chi firma dopo di lui.
     *
     * @param array<string, mixed> $docente come impostaTokenFirma()
     */
    public function segnaDocenteFirmato(int $id, array $docente): void
    {
        if ((int) $docente['id'] > 0) {
            $this->parti->segnaFirmato((int) $docente['id']);
        }
        $this->db->esegui('UPDATE tutorato_incarichi SET solleciti = 0, sollecito_il = NULL, aggiornata_il = NOW() WHERE id = ?', [$id]);
    }

    public function impostaNotaStudente(int $id, string $testo): void
    {
        $this->db->esegui('UPDATE tutorato_incarichi SET nota_studente = ? WHERE id = ?', [$testo, $id]);
    }

    /** Senza token: con l'iter «approva e firma» il Direttore non firma nel portale. */
    public function segnaFirmataDocente(int $id, ?string $tokenDirettore): void
    {
        $this->db->esegui("UPDATE tutorato_incarichi SET stato = 'firmata_docente', firmata_docente_il = NOW(), token_direttore = ?, solleciti = 0, sollecito_il = NULL WHERE id = ?", [$tokenDirettore, $id]);
    }

    // ---- iter «approva e firma»: ogni passaggio vale solo dallo stato giusto (true se la riga è cambiata) --------------------------------------------------

    /** Da «firmata dal docente» al Direttore nel portale (anche di ritorno da Titulus, con la riserva: $riserva = il messaggio di Titulus). */
    public function segnaAlDirettore(int $id, string $tokenDirettore, string $riserva = ''): bool
    {
        return $this->db->esegui(
            "UPDATE tutorato_incarichi SET stato = 'firmata_docente', token_direttore = ?, iter_riserva = ?, iter_motivo = '', solleciti = 0, sollecito_il = NULL, aggiornata_il = NOW()
             WHERE id = ? AND (stato = 'in_titulus' OR (stato = 'firmata_docente' AND (token_direttore IS NULL OR token_direttore = '')))",
            [$tokenDirettore, mb_substr($riserva, 0, 500), $id]
        ) > 0;
    }

    public function prendiPerTitulus(int $id): bool
    {
        return $this->db->esegui(
            "UPDATE tutorato_incarichi SET stato = 'in_titulus', iter_il = NOW(), iter_riserva = '', iter_respinto = '', iter_motivo = '', aggiornata_il = NOW()
             WHERE id = ? AND stato = 'firmata_docente' AND (token_direttore IS NULL OR token_direttore = '')",
            [$id]
        ) > 0;
    }

    /** In Titulus non c'è (niente è partito, esito incerto verificato o respinta): torna da inviare. */
    public function tornaDaInviare(int $id, string $respinto = ''): bool
    {
        return $this->db->esegui(
            "UPDATE tutorato_incarichi SET stato = 'firmata_docente', token_direttore = NULL, iter_il = NULL, iter_respinto = ?, aggiornata_il = NOW() WHERE id = ? AND stato = 'in_titulus'",
            [mb_substr($respinto, 0, 500), $id]
        ) > 0;
    }

    public function segnaIterMotivo(int $id, string $motivo): void
    {
        $this->db->esegui('UPDATE tutorato_incarichi SET iter_motivo = ? WHERE id = ?', [mb_substr($motivo, 0, 500), $id]);
    }

    public function segnaFirmataInTitulus(int $id, string $repertorio): bool
    {
        return $this->db->esegui(
            "UPDATE tutorato_incarichi SET stato = 'firmata', firmata_direttore_il = NOW(), repertorio = ?, solleciti = 0, sollecito_il = NULL, aggiornata_il = NOW() WHERE id = ? AND stato = 'in_titulus'",
            [mb_substr($repertorio, 0, 60), $id]
        ) > 0;
    }

    public function segnaFirmataDirettore(int $id): void
    {
        $this->db->esegui("UPDATE tutorato_incarichi SET stato = 'firmata', firmata_direttore_il = NOW(), solleciti = 0, sollecito_il = NULL WHERE id = ?", [$id]);
    }

    public function segnaProtocollata(int $id, string $protocollo, string $data): void
    {
        $this->db->esegui("UPDATE tutorato_incarichi SET stato = 'protocollata', protocollo = ?, protocollo_data = ?, protocollata_il = NOW() WHERE id = ?", [$protocollo, $data, $id]);
    }

    /** Annulla la lettera e i link inviati. */
    public function annulla(int $id): void
    {
        $this->db->esegui("UPDATE tutorato_incarichi SET stato = 'annullata', token_studente = NULL, token_docente = NULL, token_direttore = NULL, token_fine = NULL WHERE id = ?", [$id]);
        $this->parti->togliToken($id);
    }

    /** Insegnamento, corso, titolo e periodo del docente (servono alla fine attività e ai promemoria). */
    public function salvaDatiFine(int $id, string $insegnamento, string $corso, string $titolo, ?string $inizio, ?string $fine): void
    {
        $this->db->esegui('UPDATE tutorato_incarichi SET insegnamento_docente = ?, corso_laurea = ?, docente_titolo = ?, data_inizio = ?, data_fine = ?, aggiornata_il = NOW() WHERE id = ?', [$insegnamento, $corso, $titolo, $inizio, $fine, $id]);
        $this->parti->riprendiDallaLettera($id);
    }

    /** Il tutor dichiara concluse le attività: la lettera e i docenti che non avevano ancora niente di avviato. */
    public function segnaFineRichiesta(int $id): void
    {
        $this->db->esegui("UPDATE tutorato_incarichi SET fine_stato = IF(fine_stato = '', 'richiesta', fine_stato), fine_richiesta_il = NOW(), aggiornata_il = NOW() WHERE id = ?", [$id]);
        $this->parti->segnaFineRichiesta($id);
    }

    /**
     * La dichiarazione di un docente è pronta da firmare. Nella lettera le colonne sono il riassunto (riassumiFine()).
     *
     * @param array<string, mixed> $docente come impostaTokenFirma() (id 0 = docente fatto dalle colonne: solo le colonne)
     */
    public function segnaFineDaFirmare(int $id, array $docente, string $percorsoPdf, string $tokenFine, float $oreApprovate): void
    {
        if ((int) $docente['id'] === 0) {
            $this->db->esegui(
                "UPDATE tutorato_incarichi SET fine_stato = 'da_firmare', fine_pdf = ?, token_fine = ?, ore_approvate = ?, fine_richiesta_il = COALESCE(fine_richiesta_il, NOW()), solleciti = 0, sollecito_il = NULL, aggiornata_il = NOW() WHERE id = ?",
                [$percorsoPdf, $tokenFine, $oreApprovate, $id]
            );

            return;
        }
        $this->parti->segnaFineDaFirmare((int) $docente['id'], $percorsoPdf, $tokenFine, $oreApprovate);
        $this->db->esegui('UPDATE tutorato_incarichi SET fine_richiesta_il = COALESCE(fine_richiesta_il, NOW()) WHERE id = ?', [$id]);
        $this->riassumiFine($id);
    }

    /**
     * Un docente ha firmato la sua dichiarazione. true se con questa firma le hanno firmate tutti i docenti (succede una volta sola, anche con due firme
     * nello stesso momento: la riga della lettera si blocca per il tempo della scrittura).
     *
     * @param array<string, mixed> $docente come impostaTokenFirma()
     */
    public function segnaFineFirmata(int $id, array $docente, string $percorsoPdf): bool
    {
        if ((int) $docente['id'] === 0) {
            $this->db->esegui("UPDATE tutorato_incarichi SET fine_stato = 'firmata', fine_pdf = ?, fine_firmata_il = NOW(), solleciti = 0, sollecito_il = NULL, aggiornata_il = NOW() WHERE id = ?", [$percorsoPdf, $id]);

            return true;
        }

        return (bool) $this->db->transazione(function () use ($id, $docente, $percorsoPdf): bool {
            $this->db->valore('SELECT id FROM tutorato_incarichi WHERE id = ? FOR UPDATE', [$id]);
            $this->parti->segnaFineFirmata((int) $docente['id'], $percorsoPdf);

            return $this->riassumiFine($id);
        });
    }

    /**
     * La fine attività nelle colonne della lettera, dal riassunto dei docenti: «firmata» quando hanno firmato tutti; «da_firmare» se almeno una dichiarazione è
     * pronta o firmata; «richiesta» se almeno un docente è avvisato. ore_approvate = somma delle dichiarazioni preparate; file e link = quelli del docente 1.
     * true se la lettera diventa «firmata» adesso.
     */
    private function riassumiFine(int $id): bool
    {
        $docenti = $this->parti->docenti($id);
        if (!$docenti) {
            return false;
        }
        $stati = array_map(static fn (array $d): string => (string) $d['fine_stato'], $docenti);
        $firmati = array_filter($stati, static fn (string $s): bool => in_array($s, ['firmata', 'protocollata'], true));
        $tutti = count($firmati) === count($stati);
        $stato = $tutti ? 'firmata' : ($firmati || in_array('da_firmare', $stati, true) ? 'da_firmare' : (in_array('richiesta', $stati, true) ? 'richiesta' : ''));
        $ore = array_filter(array_column($docenti, 'ore_approvate'), static fn ($x): bool => $x !== null);
        $adesso = $tutti && (string) $this->db->valore('SELECT fine_stato FROM tutorato_incarichi WHERE id = ?', [$id]) !== 'firmata';
        $this->db->esegui(
            'UPDATE tutorato_incarichi SET fine_stato = ?, ore_approvate = ?, fine_pdf = ?, token_fine = ?, fine_firmata_il = ?, solleciti = 0, sollecito_il = NULL, aggiornata_il = NOW() WHERE id = ?',
            [$stato, $ore ? array_sum(array_map('floatval', $ore)) : null, $docenti[0]['fine_pdf'], $docenti[0]['token_fine'], $tutti ? max(array_column($docenti, 'fine_firmata_il')) : null, $id]
        );

        return $adesso;
    }

    /**
     * Sollecito della firma della dichiarazione di fine attività: si conta sul docente (senza riga in tutorato_docenti, sulla lettera).
     *
     * @param array<string, mixed> $docente come impostaTokenFirma()
     */
    public function segnaSollecitoFine(int $id, array $docente, bool $automatico): void
    {
        if ((int) $docente['id'] > 0) {
            $this->parti->segnaSollecito((int) $docente['id'], $automatico);
        } elseif ($automatico) {
            $this->segnaSollecito($id);
        } else {
            $this->segnaSollecitoManuale($id);
        }
    }

    public function segnaFineProtocollata(int $id, string $protocollo): void
    {
        $this->db->esegui("UPDATE tutorato_incarichi SET fine_stato = 'protocollata', fine_protocollo = ?, aggiornata_il = NOW() WHERE id = ?", [$protocollo, $id]);
    }

    public function segnaPromemoriaTutor(int $id): void
    {
        $this->db->esegui('UPDATE tutorato_incarichi SET promemoria_tutor_il = NOW() WHERE id = ?', [$id]);
    }

    public function segnaPromemoriaDocente(int $id): void
    {
        $this->db->esegui('UPDATE tutorato_incarichi SET promemoria_docente_il = NOW() WHERE id = ?', [$id]);
    }

    /** Sollecito su richiesta dell'operatore: riparte il conteggio dei giorni, ma non conta tra i tre automatici. */
    public function segnaSollecitoManuale(int $id): void
    {
        $this->db->esegui('UPDATE tutorato_incarichi SET sollecito_il = NOW() WHERE id = ?', [$id]);
    }

    public function segnaSollecito(int $id): void
    {
        $this->db->esegui('UPDATE tutorato_incarichi SET sollecito_il = NOW(), solleciti = solleciti + 1 WHERE id = ?', [$id]);
    }

    /** Toglie i dati personali della lettera (conservazione): restano codice, nome e cognome, bando, ore, compenso, protocolli e storico. */
    public function anonimizza(int $id): void
    {
        $this->db->esegui(
            "UPDATE tutorato_incarichi SET luogo_nascita = '', data_nascita = NULL, comune_residenza = '', indirizzo = '', civico = '', codice_fiscale = '', email = '', telefono = '',
                              studente_firma_json = NULL, nota_studente = NULL, file_pdf = NULL, file_segnato = NULL, fine_pdf = NULL, token_studente = NULL, token_docente = NULL, token_direttore = NULL, token_fine = NULL, iter_motivo = '', iter_respinto = '', iter_riserva = '', anonimizzata = 1 WHERE id = ?",
            [$id]
        );
        $this->parti->togliToken($id);
    }
}
