<?php

declare(strict_types=1);

namespace App\Risorse;

use App\Core\Database;
use App\Eventi\Righe;

/**
 * Tutto l'SQL di aule, laboratori e sportelli prenotabili a slot (risorse, risorse_orari, risorse_chiusure, prenotazioni_risorse).
 * Le query che prima passavano da $conn->query() restituiscono stringhe (Righe::testo/riga), quelle preparate valori nativi: come prima.
 */
final class RisorsaRepository
{
    /** @var array<int, array<int, list<array{0: string, 1: string}>>> orari già letti nella richiesta, per risorsa */
    private array $cacheOrari = [];

    public function __construct(private Database $db)
    {
    }

    /** @return array<string, string|null>|null la risorsa con titolo, indirizzo e colore della sua area */
    public function perId(int $id): ?array
    {
        return Righe::riga($this->db->riga('SELECT r.*, p.titolo AS area_titolo, p.slug AS area_slug, p.colore_primario FROM risorse r JOIN pagine_eventi p ON p.id = r.pagina_id WHERE r.id = ?', [$id]));
    }

    /** @return array<int, list<array{0: string, 1: string}>> fasce [dalle, alle] per giorno della settimana (1 = lunedì) */
    public function orari(int $risorsaId): array
    {
        if (!isset($this->cacheOrari[$risorsaId])) {
            $out = [];
            foreach (Righe::testo($this->db->righe('SELECT giorno, dalle, alle FROM risorse_orari WHERE risorsa_id = ? ORDER BY giorno, dalle', [$risorsaId])) as $x) {
                $out[(int) $x['giorno']][] = [(string) $x['dalle'], (string) $x['alle']];
            }
            $this->cacheOrari[$risorsaId] = $out;
        }

        return $this->cacheOrari[$risorsaId];
    }

    /**
     * Gli orari con cui la risorsa si può prenotare davvero. Per un mezzo prenotato a periodo (modalita = 'periodo') senza nessuna fascia scritta vale tutto il
     * giorno, ogni giorno (un'auto si prende e si riporta a qualunque ora); per tutte le altre sono gli orari scritti (orari()).
     *
     * @param array<string, mixed> $risorsa riga della risorsa (id e modalita)
     * @return array<int, list<array{0: string, 1: string}>>
     */
    public function orariEffettivi(array $risorsa): array
    {
        $orari = $this->orari((int) $risorsa['id']);
        if ($orari === [] && (string) ($risorsa['modalita'] ?? 'orario') === 'periodo') {
            return array_fill_keys([1, 2, 3, 4, 5, 6, 7], [['00:00:00', '24:00:00']]);
        }

        return $orari;
    }

    /**
     * Motivo della chiusura A GIORNO INTERO della risorsa (o di tutta l'area) nel giorno, null se il giorno non è chiuso per intero; «Chiuso» se senza motivo.
     * Le indisponibilità a ore non chiudono il giorno: per quelle vedi chiusureDelGiorno() e chiusuraInIntervallo().
     */
    public function chiusura(int $risorsaId, int $paginaId, string $data): ?string
    {
        $x = $this->db->riga('SELECT motivo FROM risorse_chiusure WHERE (risorsa_id = ? OR (risorsa_id IS NULL AND pagina_id = ?)) AND ? BETWEEN dal AND al AND (dalle IS NULL OR alle IS NULL) LIMIT 1', [$risorsaId, $paginaId, $data]);

        return $x ? ($x['motivo'] !== '' ? $x['motivo'] : 'Chiuso') : null;
    }

    /**
     * Le indisponibilità (della risorsa o di tutta l'area) che toccano il giorno, a giorno intero e a ore, una sola query: le prime per prime.
     * Si leggono con App\Risorse\Chiusure.
     *
     * @return list<array{dalle: ?string, alle: ?string, motivo: string}>
     */
    public function chiusureDelGiorno(int $risorsaId, int $paginaId, string $data): array
    {
        $out = [];
        foreach ($this->db->righe(
            'SELECT dalle, alle, motivo FROM risorse_chiusure WHERE (risorsa_id = ? OR (risorsa_id IS NULL AND pagina_id = ?)) AND ? BETWEEN dal AND al ORDER BY (dalle IS NULL OR alle IS NULL) DESC, dalle',
            [$risorsaId, $paginaId, $data]
        ) as $x) {
            $out[] = ['dalle' => $x['dalle'] !== null ? (string) $x['dalle'] : null, 'alle' => $x['alle'] !== null ? (string) $x['alle'] : null, 'motivo' => (string) $x['motivo']];
        }

        return $out;
    }

    /**
     * Motivo dell'indisponibilità che tocca l'intervallo [$inizio, $fine) (Y-m-d H:i:s), giorno intero o ore; null se l'intervallo è libero.
     * Un intervallo su più giorni si controlla un giorno alla volta.
     */
    public function chiusuraInIntervallo(int $risorsaId, int $paginaId, string $inizio, string $fine): ?string
    {
        $t0 = (int) strtotime($inizio);
        $t1 = (int) strtotime($fine);
        if ($t0 <= 0 || $t1 <= $t0) {
            return null;
        }
        for ($g = (int) strtotime(date('Y-m-d', $t0)); $g < $t1; $g = (int) strtotime('+1 day', $g)) {
            $data = date('Y-m-d', $g);
            $motivo = Chiusure::motivoPerIntervallo($this->chiusureDelGiorno($risorsaId, $paginaId, $data), $data, max($t0, $g), min($t1, (int) strtotime('+1 day', $g)));
            if ($motivo !== null) {
                return $motivo;
            }
        }

        return null;
    }

    /** @return array<string, string|null>|null l'indisponibilità per id */
    public function chiusuraPerId(int $id): ?array
    {
        return Righe::riga($this->db->riga('SELECT c.*, r.nome AS risorsa_nome FROM risorse_chiusure c LEFT JOIN risorse r ON r.id = c.risorsa_id WHERE c.id = ?', [$id]));
    }

    /**
     * Intervalli occupati (confermati o da approvare) che toccano il giorno, come timestamp [inizio, fine].
     *
     * @return list<array{0: int|false, 1: int|false}>
     */
    public function occupatiNelGiorno(int $risorsaId, string $data, ?int $escludiPrenotazione = null): array
    {
        $out = [];
        foreach ($this->db->righe(
            "SELECT inizio, fine FROM prenotazioni_risorse WHERE risorsa_id = ? AND stato IN ('confermata', 'da_approvare') AND inizio < ? AND fine > ?" . ($escludiPrenotazione ? ' AND id <> ' . (int) $escludiPrenotazione : ''),
            [$risorsaId, "$data 23:59:59", "$data 00:00:00"]
        ) as $x) {
            $out[] = [strtotime((string) $x['inizio']), strtotime((string) $x['fine'])];
        }

        return $out;
    }

    /** @return array<string, string|null>|null campi che dicono chi gestisce l'area */
    public function gestoriArea(int $paginaId): ?array
    {
        return Righe::riga($this->db->riga('SELECT gestore_utente_id, gestori_utenti_ids, permessi_gestori_json FROM pagine_eventi WHERE id = ?', [$paginaId]));
    }

    /** @return array<string, mixed>|null la riga completa dell'area (pagine_eventi): chi la gestisce e il suo tipo, per i permessi */
    public function area(int $paginaId): ?array
    {
        return $this->db->riga('SELECT * FROM pagine_eventi WHERE id = ?', [$paginaId]);
    }

    /** @return list<array<string, mixed>> le aree (righe complete) che hanno almeno una risorsa */
    public function areeConRisorse(): array
    {
        return $this->db->righe('SELECT p.* FROM pagine_eventi p WHERE EXISTS (SELECT 1 FROM risorse r WHERE r.pagina_id = p.id) ORDER BY p.titolo');
    }

    /**
     * Le aree «Calendari e risorse» visibili al pubblico che hanno almeno una risorsa prenotabile: sono quelle del menu delle aree del calendario
     * (si passa da laboratori ad aule ad auto senza tornare indietro). In ordine di titolo.
     *
     * @return list<array<string, mixed>> id, slug, titolo
     */
    public function areeCalendarioVisibili(): array
    {
        return $this->db->righe("SELECT p.id, p.slug, p.titolo FROM pagine_eventi p WHERE p.tipo_area = 'calendario' AND p.visibile = 1 AND EXISTS (SELECT 1 FROM risorse r WHERE r.pagina_id = p.id AND r.attiva = 1) ORDER BY p.titolo");
    }

    /**
     * Le aree «Calendari e risorse», visibili o nascoste, con quante risorse prenotabili hanno per ogni TIPO (una riga per area e tipo): la pagina «Prenotazioni» le divide in
     * Laboratori, Aule, Parco auto e Altro. Una nascosta c'è con `visibile` = 0: a chi la mostra decide la pagina. Un'area senza risorse prenotabili non compare. In ordine di titolo.
     *
     * @return list<array{id: int, slug: string, titolo: string, sottotitolo: string, visibile: int, tipo: string, n: int}>
     */
    public function areeCalendarioPerTipo(): array
    {
        $out = [];
        foreach ($this->db->righe("SELECT p.id, p.slug, p.titolo, p.sottotitolo, p.visibile, r.tipo, COUNT(*) AS n
            FROM pagine_eventi p JOIN risorse r ON r.pagina_id = p.id AND r.attiva = 1
            WHERE p.tipo_area = 'calendario'
            GROUP BY p.id, p.slug, p.titolo, p.sottotitolo, p.visibile, r.tipo
            ORDER BY p.titolo, p.id, r.tipo") as $a) {
            $out[] = ['id' => (int) $a['id'], 'slug' => (string) $a['slug'], 'titolo' => (string) $a['titolo'], 'sottotitolo' => (string) ($a['sottotitolo'] ?? ''),
                'visibile' => (int) $a['visibile'], 'tipo' => (string) $a['tipo'], 'n' => (int) $a['n']];
        }

        return $out;
    }

    /**
     * Risorse con il titolo dell'area e i conteggi delle prenotazioni in programma (da approvare e confermate), per «Le mie risorse».
     * $ids null = tutte; altrimenti solo quelle indicate. In ordine di area e di risorsa.
     *
     * @param list<int>|null $ids
     * @return list<array<string, string|null>>
     */
    public function conConteggi(?array $ids = null): array
    {
        if ($ids !== null && !$ids) {
            return [];
        }

        return Righe::testo($this->db->righe(
            "SELECT r.id, r.nome, r.tipo, r.luogo, r.pagina_id, r.attiva, r.diario_attivo, p.titolo AS area_titolo,
                    (SELECT COUNT(*) FROM prenotazioni_risorse x WHERE x.risorsa_id = r.id AND x.stato = 'da_approvare' AND x.fine >= NOW()) AS da_approvare,
                    (SELECT COUNT(*) FROM prenotazioni_risorse x WHERE x.risorsa_id = r.id AND x.stato = 'confermata' AND x.fine >= NOW()) AS future
             FROM risorse r JOIN pagine_eventi p ON p.id = r.pagina_id"
            . ($ids !== null ? ' WHERE r.id IN (' . implode(',', array_map('intval', $ids)) . ')' : '') . ' ORDER BY p.titolo, r.ordine, r.nome'
        ));
    }

    /**
     * @param list<int> $ids
     * @return list<string> indirizzi email (minuscoli, senza doppioni) degli utenti
     */
    public function emailUtenti(array $ids): array
    {
        $out = [];
        foreach (Righe::testo($this->db->righe('SELECT DISTINCT LOWER(email) e FROM utenti WHERE id IN (' . implode(',', array_map('intval', $ids)) . ") AND email <> ''")) as $x) {
            $out[] = (string) $x['e'];
        }

        return $out;
    }

    /** Blocco per risorsa: due prenotazioni contemporanee sullo stesso calendario si accodano (10 secondi di attesa). */
    public function bloccaCalendario(int $risorsaId): bool
    {
        return (int) ($this->db->valore('SELECT GET_LOCK(?, 10)', [$this->nomeBlocco($risorsaId)]) ?? 0) === 1;
    }

    public function rilasciaCalendario(int $risorsaId): void
    {
        $this->db->valore('SELECT RELEASE_LOCK(?)', [$this->nomeBlocco($risorsaId)]);
    }

    private function nomeBlocco(int $risorsaId): string
    {
        return 'dibest_risorsa_' . $risorsaId;
    }

    /** Campi personalizzati del modulo di prenotazione della risorsa (JSON nel formato dei moduli della didattica). */
    public function impostaCampi(int $id, ?string $json): void
    {
        $this->db->esegui('UPDATE risorse SET campi_json = ? WHERE id = ?', [$json, $id]);
    }

    /**
     * Diario di bordo della risorsa: acceso (= obbligatorio: chi non l'ha compilato non prenota di nuovo) e campi e ruoli (JSON). La vecchia colonna diario_blocca
     * non si scrive né si legge più (v170).
     */
    public function impostaDiario(int $id, bool $attivo, ?string $json): void
    {
        $this->db->esegui('UPDATE risorse SET diario_attivo = ?, diario_json = ? WHERE id = ?', [$attivo ? 1 : 0, $json, $id]);
    }

    /** I due interruttori del mezzo (v170): «Diario di bordo obbligatorio» e «Ritiro e riconsegna», indipendenti. I campi del diario non si toccano. */
    public function impostaInterruttoriMezzo(int $id, bool $diario, bool $ritiro): void
    {
        $this->db->esegui('UPDATE risorse SET diario_attivo = ?, ritiro_riconsegna = ? WHERE id = ?', [$diario ? 1 : 0, $ritiro ? 1 : 0, $id]);
    }

    /** Risposte ai campi personalizzati della prenotazione (JSON). */
    public function impostaRisposte(int $prenotazioneId, ?string $json): void
    {
        $this->db->esegui('UPDATE prenotazioni_risorse SET risposte_json = ? WHERE id = ?', [$json, $prenotazioneId]);
    }

    /** Numero di campioni della prenotazione (solo se la risorsa lo chiede; null = non indicato). */
    public function impostaNumeroCampioni(int $prenotazioneId, ?int $campioni): void
    {
        $this->db->esegui('UPDATE prenotazioni_risorse SET numero_campioni = ? WHERE id = ?', [$campioni, $prenotazioneId]);
    }

    /** Descrizione che chi prenota un laboratorio scrive nel modulo (v169; vuota = niente). */
    public function impostaDescrizione(int $prenotazioneId, string $descrizione): void
    {
        $this->db->esegui('UPDATE prenotazioni_risorse SET descrizione = ? WHERE id = ?', [$descrizione, $prenotazioneId]);
    }

    /** Registra la prenotazione; false se l'INSERT non riesce (es. codice già usato). */
    public function inserisciPrenotazione(int $risorsaId, int $utenteId, string $nome, string $cognome, string $email, string $inizio, string $fine, string $motivo, string $stato, ?string $serie, string $codice): bool
    {
        return $this->db->esegui(
            'INSERT INTO prenotazioni_risorse (risorsa_id, utente_id, nome, cognome, email, inizio, fine, motivo, stato, serie, codice) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$risorsaId, $utenteId, $nome, $cognome, $email, $inizio, $fine, $motivo, $stato, $serie, $codice]
        ) >= 0;
    }

    /** @return array<string, mixed>|null prenotazione con risorsa e area, per id (int) o per codice (string) */
    public function prenotazione(int|string $chiave): ?array
    {
        $campo = is_int($chiave) ? 'pr.id' : 'pr.codice';

        return $this->db->riga(
            "SELECT pr.*, r.nome AS risorsa_nome, r.tipo AS risorsa_tipo, r.luogo, r.pagina_id, r.email_notifiche, r.approvazione, p.titolo AS area_titolo, p.slug AS area_slug, p.colore_primario
             FROM prenotazioni_risorse pr JOIN risorse r ON r.id = pr.risorsa_id JOIN pagine_eventi p ON p.id = r.pagina_id WHERE $campo = ? LIMIT 1",
            [$chiave]
        );
    }

    /** Passa la prenotazione da $da a $nuovo; true solo se è cambiata esattamente una riga (nessun altro l'ha gestita nel frattempo). */
    public function cambiaStato(int $id, string $nuovo, string $da): bool
    {
        return $this->db->esegui('UPDATE prenotazioni_risorse SET stato = ? WHERE id = ? AND stato = ?', [$nuovo, $id, $da]) === 1;
    }

    /**
     * Prenotazioni attive (confermate e da approvare) delle risorse nel periodo, per risorsa.
     *
     * @param list<int> $risorseIds
     * @return array<int, list<array<string, mixed>>>
     */
    public function nelPeriodo(array $risorseIds, string $dal, string $al): array
    {
        $ids = array_values(array_filter(array_map('intval', $risorseIds)));
        if (!$ids) {
            return [];
        }
        $out = [];
        foreach ($this->db->righe(
            "SELECT id, risorsa_id, utente_id, nome, cognome, inizio, fine, motivo, stato, codice FROM prenotazioni_risorse
             WHERE risorsa_id IN (" . implode(',', $ids) . ") AND stato IN ('confermata', 'da_approvare') AND inizio <= ? AND fine >= ? ORDER BY inizio",
            ["$al 23:59:59", "$dal 00:00:00"]
        ) as $x) {
            $out[(int) $x['risorsa_id']][] = $x;
        }

        return $out;
    }

    // ---- gestione (admin/risorse.php, ricevimento.php) ----

    /** @return list<array<string, string|null>> risorse dell'area con le prenotazioni future ancora attive (future) */
    public function elencoConFuture(int $paginaId): array
    {
        return Righe::testo($this->db->righe(
            "SELECT r.*, (SELECT COUNT(*) FROM prenotazioni_risorse pr WHERE pr.risorsa_id = r.id AND pr.stato IN ('confermata', 'da_approvare') AND pr.fine >= NOW()) AS future
             FROM risorse r WHERE r.pagina_id = ? ORDER BY r.ordine, r.nome",
            [$paginaId]
        ));
    }

    /** @return list<array<string, string|null>> tutte le risorse dell'area (anche non attive) */
    public function dellArea(int $paginaId): array
    {
        return Righe::testo($this->db->righe('SELECT * FROM risorse WHERE pagina_id = ? ORDER BY ordine, nome', [$paginaId]));
    }

    /** @return list<array<string, string|null>> risorse attive dell'area, per la pagina pubblica */
    public function attiveDellArea(int $paginaId): array
    {
        return Righe::testo($this->db->righe('SELECT * FROM risorse WHERE pagina_id = ? AND attiva = 1 ORDER BY ordine, nome', [$paginaId]));
    }

    /** @return list<array<string, string|null>> id, nome e stato delle risorse dell'area */
    public function sintesiDellArea(int $paginaId): array
    {
        return Righe::testo($this->db->righe('SELECT id, nome, attiva FROM risorse WHERE pagina_id = ? ORDER BY ordine, nome', [$paginaId]));
    }

    /** @return list<array<string, string|null>> docenti attivi dell'anagrafe, per scegliere chi tiene lo sportello */
    public function docentiAttivi(): array
    {
        return Righe::testo($this->db->righe("SELECT id, cognome, nome FROM personale_ateneo WHERE gruppo = 'docenti' AND attivo = 1 ORDER BY cognome, nome"));
    }

    /** @return list<array<string, string|null>> chiusure dell'area degli ultimi 30 giorni e future, con il nome della risorsa */
    public function chiusureRecenti(int $paginaId): array
    {
        return Righe::testo($this->db->righe(
            'SELECT c.*, r.nome AS risorsa_nome FROM risorse_chiusure c LEFT JOIN risorse r ON r.id = c.risorsa_id WHERE c.pagina_id = ? AND c.al >= CURDATE() - INTERVAL 30 DAY ORDER BY c.dal',
            [$paginaId]
        ));
    }

    /**
     * Dati di una risorsa dal modulo: nome, tipo, descr, luogo, capienza (?int), referente, emails, durata, max_slot, anticipo, max_giorni,
     * accesso, appr, rip, motivo, attiva (tutti già validati).
     *
     * @param array<string, mixed> $v
     */
    public function aggiorna(int $id, int $paginaId, array $v): void
    {
        $this->db->esegui(
            'UPDATE risorse SET nome=?, tipo=?, descrizione=?, luogo=?, capienza=?, referente=?, email_notifiche=?, durata_slot=?, max_slot=?, anticipo_ore=?, max_giorni=?, accesso=?, approvazione=?, ripetizione=?, chiede_motivo=?, attiva=? WHERE id=? AND pagina_id=?',
            [$v['nome'], $v['tipo'], $v['descr'], $v['luogo'], $v['capienza'], $v['referente'], $v['emails'], $v['durata'], $v['max_slot'], $v['anticipo'], $v['max_giorni'], $v['accesso'], $v['appr'], $v['rip'], $v['motivo'], $v['attiva'], $id, $paginaId]
        );
    }

    /**
     * Una risorsa nuova, in fondo all'elenco dell'area. Un mezzo (tipo «Auto o mezzo») nasce con il diario di bordo e il ritiro e riconsegna accesi (v170): chi lo
     * gestisce li spegne se non servono.
     *
     * @param array<string, mixed> $v come in aggiorna()
     * @return int id della nuova risorsa
     */
    public function crea(int $paginaId, array $v): int
    {
        $ordine = (int) $this->db->valore('SELECT IFNULL(MAX(ordine), 0) + 1 n FROM risorse WHERE pagina_id = ?', [$paginaId]);
        $mezzo = (string) $v['tipo'] === 'veicolo' ? 1 : 0;

        return $this->db->inserisci(
            'INSERT INTO risorse (pagina_id, nome, tipo, descrizione, luogo, capienza, referente, email_notifiche, durata_slot, max_slot, anticipo_ore, max_giorni, accesso, approvazione, ripetizione, chiede_motivo, attiva, ordine, diario_attivo, ritiro_riconsegna)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$paginaId, $v['nome'], $v['tipo'], $v['descr'], $v['luogo'], $v['capienza'], $v['referente'], $v['emails'], $v['durata'], $v['max_slot'], $v['anticipo'], $v['max_giorni'], $v['accesso'], $v['appr'], $v['rip'], $v['motivo'], $v['attiva'], $ordine, $mezzo, $mezzo]
        );
    }

    public function impostaColore(int $id, ?string $colore): void
    {
        $this->db->esegui('UPDATE risorse SET colore = ? WHERE id = ?', [$colore, $id]);
    }

    /** Come si prenota la risorsa: 'orario' (a slot), 'richiesta' (laboratorio a campioni) o 'periodo' (un mezzo «dal… al…» su più giorni). Solo dal pannello. Un valore sconosciuto torna 'orario'. */
    public function impostaModalita(int $id, string $modalita): void
    {
        $this->db->esegui('UPDATE risorse SET modalita = ? WHERE id = ?', [in_array($modalita, Costanti::MODALITA, true) ? $modalita : 'orario', $id]);
    }

    public function impostaPersona(int $id, ?string $personaId): void
    {
        $this->db->esegui('UPDATE risorse SET persona_id = ? WHERE id = ?', [$personaId, $id]);
    }

    public function impostaEmailNotifiche(int $id, string $email): void
    {
        $this->db->esegui('UPDATE risorse SET email_notifiche = ? WHERE id = ?', [$email, $id]);
    }

    public function impostaReferente(int $id, string $referente): void
    {
        $this->db->esegui('UPDATE risorse SET referente = ? WHERE id = ?', [$referente, $id]);
    }

    /**
     * Sostituisce gli orari settimanali della risorsa (le vecchie fasce si cancellano).
     *
     * @param list<array{0: int, 1: string, 2: string}> $fasce [giorno, dalle, alle]
     */
    public function sostituisciOrari(int $id, array $fasce): void
    {
        $this->db->esegui('DELETE FROM risorse_orari WHERE risorsa_id = ?', [$id]);
        foreach ($fasce as [$giorno, $dalle, $alle]) {
            $this->db->esegui('INSERT INTO risorse_orari (risorsa_id, giorno, dalle, alle) VALUES (?, ?, ?, ?)', [$id, $giorno, $dalle, $alle]);
        }
        unset($this->cacheOrari[$id]);
    }

    /** Impostazioni che il docente cambia dal suo ricevimento (max_slot resta 1: un appuntamento alla volta). */
    public function aggiornaSportello(int $id, int $durata, int $maxGiorni, int $anticipo, int $approvazione, int $attiva, string $luogo, string $descrizione): void
    {
        $this->db->esegui(
            'UPDATE risorse SET durata_slot = ?, max_giorni = ?, anticipo_ore = ?, approvazione = ?, attiva = ?, luogo = ?, descrizione = ?, max_slot = 1 WHERE id = ?',
            [$durata, $maxGiorni, $anticipo, $approvazione, $attiva, $luogo, $descrizione, $id]
        );
    }

    /** Prenotazioni attive che non sono ancora finite. */
    public function prenotazioniFuture(int $id): int
    {
        return (int) $this->db->valore("SELECT COUNT(*) n FROM prenotazioni_risorse WHERE risorsa_id = ? AND stato IN ('confermata', 'da_approvare') AND fine >= NOW()", [$id]);
    }

    public function disattiva(int $id): void
    {
        $this->db->esegui('UPDATE risorse SET attiva = 0 WHERE id = ?', [$id]);
    }

    /** Elimina la risorsa con orari, chiusure e prenotazioni. */
    public function elimina(int $id): void
    {
        $this->db->esegui('DELETE FROM risorse_orari WHERE risorsa_id = ?', [$id]);
        $this->db->esegui('DELETE FROM risorse_chiusure WHERE risorsa_id = ?', [$id]);
        $this->db->esegui('DELETE FROM risorse_responsabili WHERE risorsa_id = ?', [$id]);
        $this->db->esegui('DELETE FROM risorse_scadenze WHERE risorsa_id = ?', [$id]);
        $this->db->esegui('DELETE FROM risorse_diario WHERE risorsa_id = ?', [$id]);
        $this->db->esegui('DELETE FROM risorse_contatori_usi WHERE contatore_id IN (SELECT id FROM risorse_contatori WHERE risorsa_id = ?)', [$id]);
        $this->db->esegui('DELETE FROM risorse_contatori_movimenti WHERE contatore_id IN (SELECT id FROM risorse_contatori WHERE risorsa_id = ?)', [$id]);
        $this->db->esegui('DELETE FROM risorse_contatori WHERE risorsa_id = ?', [$id]);
        $this->db->esegui('DELETE FROM risorse_servizi_scelti WHERE prenotazione_id IN (SELECT id FROM prenotazioni_risorse WHERE risorsa_id = ?)', [$id]);
        $this->db->esegui('DELETE FROM risorse_servizi_scelti WHERE servizio_id IN (SELECT id FROM risorse_servizi WHERE risorsa_id = ?)', [$id]);
        $this->db->esegui('DELETE FROM risorse_servizi WHERE risorsa_id = ?', [$id]);
        $this->db->esegui('DELETE FROM prenotazioni_risorse WHERE risorsa_id = ?', [$id]);
        $this->db->esegui('DELETE FROM risorse WHERE id = ?', [$id]);
    }

    /**
     * Chiusura di una risorsa o, con $risorsaId null, di tutta l'area. Senza $dalle/$alle chiude i giorni interi; con le ore (HH:MM:SS), per ogni giorno
     * da $dal a $al chiude solo da $dalle a $alle. $creataDa: nome di chi la inserisce (per l'elenco).
     *
     * @return int id della chiusura
     */
    public function aggiungiChiusura(int $paginaId, ?int $risorsaId, string $dal, string $al, string $motivo, ?string $dalle = null, ?string $alle = null, string $creataDa = ''): int
    {
        return $this->db->inserisci(
            'INSERT INTO risorse_chiusure (pagina_id, risorsa_id, dal, al, motivo, dalle, alle, creata_da) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$paginaId, $risorsaId, $dal, $al, $motivo, $dalle, $alle, mb_substr($creataDa, 0, 200)]
        );
    }

    public function eliminaChiusura(int $chiusuraId, int $paginaId): void
    {
        $this->db->esegui('DELETE FROM risorse_chiusure WHERE id = ? AND pagina_id = ?', [$chiusuraId, $paginaId]);
    }

    public function eliminaChiusuraDellaRisorsa(int $chiusuraId, int $risorsaId): void
    {
        $this->db->esegui('DELETE FROM risorse_chiusure WHERE id = ? AND risorsa_id = ?', [$chiusuraId, $risorsaId]);
    }

    /**
     * Quante prenotazioni attive dell'area (o di una sola risorsa) sono coperte da un'indisponibilità dal giorno «dal» al giorno «al»; con le ore ($dalle/$alle)
     * solo quelle che si sovrappongono alle ore chiuse di almeno uno dei giorni. Vedi prenotazioniCoperte().
     */
    public function prenotazioniNeiGiorni(int $paginaId, ?int $risorsaId, string $dal, string $al, ?string $dalle = null, ?string $alle = null): int
    {
        return count($this->prenotazioniCoperte($paginaId, $risorsaId, $dal, $al, $dalle, $alle));
    }

    /**
     * Le prenotazioni attive (confermate o da approvare) coperte da un'indisponibilità, nell'ordine di data, con la risorsa e chi ha prenotato.
     * Una prenotazione è coperta se si SOVRAPPONE al periodo chiuso (`inizio < fine della chiusura AND fine > inizio della chiusura`), non solo se comincia
     * dentro: una prenotazione di più giorni (un'auto presa il lunedì e riportata il venerdì) è coperta da una chiusura del mercoledì. Con le ore, per ogni
     * giorno chiuso si controlla che la prenotazione tocchi quelle ore (Chiusure::tocca).
     *
     * @return list<array<string, mixed>>
     */
    public function prenotazioniCoperte(int $paginaId, ?int $risorsaId, string $dal, string $al, ?string $dalle = null, ?string $alle = null): array
    {
        $righe = $this->db->righe(
            "SELECT pr.id, pr.risorsa_id, pr.codice, pr.stato, pr.inizio, pr.fine, pr.nome, pr.cognome, pr.email, pr.motivo, r.nome AS risorsa_nome
             FROM prenotazioni_risorse pr JOIN risorse r ON r.id = pr.risorsa_id WHERE r.pagina_id = ?" . ($risorsaId ? ' AND r.id = ' . (int) $risorsaId : '')
            . " AND pr.stato IN ('confermata', 'da_approvare') AND pr.inizio < DATE_ADD(?, INTERVAL 1 DAY) AND pr.fine > ?" . ' ORDER BY pr.inizio, r.nome',
            [$paginaId, $al, $dal]
        );

        return self::soloOreChiuse($righe, $dal, $al, $dalle, $alle);
    }

    /** Come prenotazioniNeiGiorni() per una sola risorsa, senza passare dall'area. */
    public function prenotazioniDellaRisorsaNeiGiorni(int $risorsaId, string $dal, string $al, ?string $dalle = null, ?string $alle = null): int
    {
        $righe = $this->db->righe(
            "SELECT pr.id, pr.inizio, pr.fine FROM prenotazioni_risorse pr WHERE pr.risorsa_id = ? AND pr.stato IN ('confermata', 'da_approvare') AND pr.inizio < DATE_ADD(?, INTERVAL 1 DAY) AND pr.fine > ?",
            [$risorsaId, $al, $dal]
        );

        return count(self::soloOreChiuse($righe, $dal, $al, $dalle, $alle));
    }

    /**
     * Tiene delle prenotazioni (che già si sovrappongono ai giorni «dal»–«al») solo quelle che toccano le ore chiuse $dalle–$alle di almeno uno di quei giorni;
     * senza ore (chiusura a giorno intero) le tiene tutte.
     *
     * @param list<array<string, mixed>> $righe con inizio e fine
     * @return list<array<string, mixed>>
     */
    private static function soloOreChiuse(array $righe, string $dal, string $al, ?string $dalle, ?string $alle): array
    {
        if ($dalle === null || $alle === null) {
            return $righe;
        }
        $chiusura = ['dalle' => $dalle, 'alle' => $alle];
        $out = [];
        foreach ($righe as $x) {
            $t0 = (int) strtotime((string) $x['inizio']);
            $t1 = (int) strtotime((string) $x['fine']);
            for ($g = (int) strtotime($dal); $g <= (int) strtotime($al); $g = (int) strtotime('+1 day', $g)) {
                if ($g >= $t1) {
                    break;
                }
                if (Chiusure::tocca($chiusura, date('Y-m-d', $g), max($t0, $g), min($t1, (int) strtotime('+1 day', $g)))) {
                    $out[] = $x;
                    break;
                }
            }
        }

        return $out;
    }

    /** @return list<array<string, string|null>> assenze della risorsa che non sono ancora finite */
    public function chiusureFuture(int $risorsaId): array
    {
        return Righe::testo($this->db->righe('SELECT * FROM risorse_chiusure WHERE risorsa_id = ? AND al >= CURDATE() ORDER BY dal', [$risorsaId]));
    }

    /**
     * Le indisponibilità che riguardano la risorsa e non sono ancora finite: le sue e quelle di tutta l'area (risorsa_id vuoto), in ordine di data.
     *
     * @return list<array<string, string|null>>
     */
    public function chiusureFutureConArea(int $risorsaId, int $paginaId): array
    {
        return Righe::testo($this->db->righe(
            'SELECT * FROM risorse_chiusure WHERE (risorsa_id = ? OR (risorsa_id IS NULL AND pagina_id = ?)) AND al >= CURDATE() ORDER BY dal, dalle',
            [$risorsaId, $paginaId]
        ));
    }

    /** @return list<array<string, string|null>> prossimi appuntamenti attivi della risorsa (al massimo 200) */
    public function appuntamentiFuturi(int $risorsaId): array
    {
        return Righe::testo($this->db->righe("SELECT * FROM prenotazioni_risorse WHERE risorsa_id = ? AND stato IN ('confermata', 'da_approvare') AND fine >= NOW() ORDER BY inizio LIMIT 200", [$risorsaId]));
    }

    public function impostaNota(int $prenotazioneId, string $nota): void
    {
        $this->db->esegui('UPDATE prenotazioni_risorse SET nota_gestore = ? WHERE id = ?', [$nota, $prenotazioneId]);
    }

    /** Il motivo della prenotazione (lo cambia chi gestisce la risorsa dalla scheda, R10). */
    public function impostaMotivo(int $prenotazioneId, string $motivo): void
    {
        $this->db->esegui('UPDATE prenotazioni_risorse SET motivo = ? WHERE id = ?', [$motivo, $prenotazioneId]);
    }

    // ---- pannello prenotazioni (admin/prenotazioni_risorse.php) ----

    /** @return list<int> id delle prenotazioni non ancora finite della stessa serie settimanale */
    public function idPrenotazioniDellaSerie(string $serie, int $risorsaId): array
    {
        return array_map(static fn (array $x): int => (int) $x['id'], $this->db->righe('SELECT id FROM prenotazioni_risorse WHERE serie = ? AND risorsa_id = ? AND fine >= NOW()', [$serie, $risorsaId]));
    }

    /**
     * Prenotazioni dell'area per l'elenco del pannello (al massimo 1000). $filtri: risorsa (id o 0), stato (confermata|da_approvare|annullata|rifiutata|attive),
     * periodo (future|passate|tutte), q (testo da cercare).
     *
     * @param array{risorsa: int, stato: string, periodo: string, q: string} $filtri già validati dal chiamante
     * @return list<array<string, mixed>>
     */
    public function elenco(int $paginaId, array $filtri): array
    {
        $where = ['r.pagina_id = ' . $paginaId];
        $par = [];
        if ($filtri['risorsa']) {
            $where[] = 'r.id = ' . (int) $filtri['risorsa'];
        }
        $where[] = match ($filtri['stato']) {
            'attive' => "pr.stato IN ('confermata', 'da_approvare')",
            default => "pr.stato = '" . $filtri['stato'] . "'",
        };
        if ($filtri['periodo'] === 'future') {
            $where[] = 'pr.fine >= NOW()';
        } elseif ($filtri['periodo'] === 'passate') {
            $where[] = 'pr.fine < NOW()';
        }
        if ($filtri['q'] !== '') {
            $where[] = '(pr.nome LIKE ? OR pr.cognome LIKE ? OR pr.email LIKE ? OR pr.codice LIKE ? OR pr.motivo LIKE ?)';
            $like = '%' . addcslashes($filtri['q'], '%_\\') . '%';
            array_push($par, $like, $like, $like, $like, $like);
        }

        return $this->db->righe(
            'SELECT pr.*, r.nome AS risorsa_nome, r.luogo FROM prenotazioni_risorse pr JOIN risorse r ON r.id = pr.risorsa_id WHERE ' . implode(' AND ', $where)
            . ' ORDER BY pr.inizio ' . ($filtri['periodo'] === 'passate' ? 'DESC' : 'ASC') . ' LIMIT 1000',
            $par
        );
    }

    /** @return array<string, string|null> prenotazioni di oggi, dei prossimi 7 giorni e da approvare dell'area */
    public function kpi(int $paginaId): array
    {
        return Righe::riga($this->db->riga(
            "SELECT
                SUM(pr.stato = 'confermata' AND pr.inizio < CURDATE() + INTERVAL 1 DAY AND pr.fine > CURDATE()) AS oggi,
                SUM(pr.stato = 'confermata' AND pr.inizio >= NOW() AND pr.inizio < NOW() + INTERVAL 7 DAY) AS settimana,
                SUM(pr.stato = 'da_approvare' AND pr.fine >= NOW()) AS da_approvare
             FROM prenotazioni_risorse pr JOIN risorse r ON r.id = pr.risorsa_id WHERE r.pagina_id = ?",
            [$paginaId]
        )) ?? [];
    }

    /** @return list<array<string, string|null>> agenda di oggi dell'area */
    public function oggi(int $paginaId): array
    {
        return Righe::testo($this->db->righe(
            "SELECT pr.*, r.nome AS risorsa_nome FROM prenotazioni_risorse pr JOIN risorse r ON r.id = pr.risorsa_id
             WHERE r.pagina_id = ? AND pr.stato IN ('confermata', 'da_approvare') AND pr.inizio < CURDATE() + INTERVAL 1 DAY AND pr.fine > CURDATE() ORDER BY pr.inizio, r.nome",
            [$paginaId]
        ));
    }

    // ---- pagina pubblica (calendario_area.php) ----

    /**
     * @return list<array<string, string|null>> prossime prenotazioni attive dell'utente nell'area (al massimo 20), più, per i mezzi con il ritiro e la riconsegna
     *         accesi, quelle finite da meno di 30 giorni di cui non ha ancora segnato la riconsegna (con risorsa_modalita e risorsa_ritiro)
     */
    public function prenotazioniDellUtente(int $paginaId, int $utenteId): array
    {
        return Righe::testo($this->db->righe(
            "SELECT pr.*, r.nome AS risorsa_nome, r.luogo, r.modalita AS risorsa_modalita, r.ritiro_riconsegna AS risorsa_ritiro FROM prenotazioni_risorse pr JOIN risorse r ON r.id = pr.risorsa_id
             WHERE r.pagina_id = ? AND pr.utente_id = ? AND pr.stato IN ('confermata', 'da_approvare')
               AND (pr.fine >= NOW() OR (r.ritiro_riconsegna = 1 AND pr.stato = 'confermata' AND pr.riconsegnata_il IS NULL AND pr.fine > NOW() - INTERVAL 30 DAY)) ORDER BY pr.inizio LIMIT 20",
            [$paginaId, $utenteId]
        ));
    }

    /**
     * Le risposte ai campi del modulo (risposte_json) delle ultime prenotazioni dell'utente nell'area, dalla più recente (in qualunque stato: le
     * risposte restano sue anche se la prenotazione è stata annullata). Servono a precompilare il modulo della prossima (U1).
     *
     * @return list<string>
     */
    public function risposteRecentiDellUtente(int $paginaId, int $utenteId, int $quante = 20): array
    {
        return array_map(static fn (array $r): string => (string) $r['risposte_json'], $this->db->righe(
            "SELECT pr.risposte_json FROM prenotazioni_risorse pr JOIN risorse r ON r.id = pr.risorsa_id
             WHERE r.pagina_id = ? AND pr.utente_id = ? AND pr.risposte_json IS NOT NULL AND pr.risposte_json <> '' ORDER BY pr.id DESC LIMIT " . max(1, $quante),
            [$paginaId, $utenteId]
        ));
    }

    /** @return array<string, mixed>|null la riga dell'utente (tipi nativi, come get_result()) */
    public function utente(int $id): ?array
    {
        return $this->db->riga('SELECT * FROM utenti WHERE id = ?', [$id]);
    }

    // ---- promemoria ----

    /** @return list<int> prenotazioni confermate che iniziano tra 1 e 24 ore e non hanno ancora il promemoria */
    public function idDaPromemoria(): array
    {
        return array_map(
            static fn (array $r): int => (int) $r['id'],
            $this->db->righe("SELECT id FROM prenotazioni_risorse WHERE stato = 'confermata' AND promemoria_inviato = 0 AND inizio BETWEEN NOW() + INTERVAL 1 HOUR AND NOW() + INTERVAL 24 HOUR")
        );
    }

    public function segnaPromemoria(int $id): void
    {
        $this->db->esegui('UPDATE prenotazioni_risorse SET promemoria_inviato = 1 WHERE id = ?', [$id]);
    }

    // ---- mezzi prenotati su più giorni (modalita = 'periodo') ----

    /**
     * La prima prenotazione attiva (confermata o da approvare) che si sovrappone all'intervallo [$inizio, $fine) della risorsa, null se è libero. Con $perAggiornare
     * (dentro una transazione) la lettura blocca le righe trovate: un secondo inserimento che arriva insieme aspetta e poi vede il primo.
     *
     * @return array<string, mixed>|null inizio, fine, nome, cognome
     */
    public function sovrapposta(int $risorsaId, string $inizio, string $fine, ?int $escludiPrenotazione = null, bool $perAggiornare = false): ?array
    {
        return $this->db->riga(
            "SELECT inizio, fine, nome, cognome, stato FROM prenotazioni_risorse WHERE risorsa_id = ? AND stato IN ('confermata', 'da_approvare') AND inizio < ? AND fine > ?"
            . ($escludiPrenotazione ? ' AND id <> ' . (int) $escludiPrenotazione : '') . ' ORDER BY inizio LIMIT 1' . ($perAggiornare ? ' FOR UPDATE' : ''),
            [$risorsaId, $fine, $inizio]
        );
    }

    /**
     * Prenota il periodo dentro una transazione: blocca la riga della risorsa, ricontrolla che nessun'altra prenotazione si sovrapponga e solo allora inserisce.
     * Due persone che prenotano insieme: una sola riesce. Ritorna null se è riuscita, altrimenti la prenotazione che si sovrappone (o un array vuoto se
     * l'inserimento è fallito per altro).
     *
     * @param callable(): void|null $dopoInserimento eseguita nella stessa transazione, dopo l'inserimento (risposte ai campi, co-conducenti)
     * @return array<string, mixed>|null
     */
    public function inserisciSeLibero(int $risorsaId, int $utenteId, string $nome, string $cognome, string $email, string $inizio, string $fine, string $motivo, string $stato, string $codice, ?callable $dopoInserimento = null): ?array
    {
        return $this->db->transazione(function (Database $db) use ($risorsaId, $utenteId, $nome, $cognome, $email, $inizio, $fine, $motivo, $stato, $codice, $dopoInserimento): ?array {
            $db->valore('SELECT id FROM risorse WHERE id = ? FOR UPDATE', [$risorsaId]);
            $conflitto = $this->sovrapposta($risorsaId, $inizio, $fine, null, true);
            if ($conflitto !== null) {
                return $conflitto;
            }
            if (!$this->inserisciPrenotazione($risorsaId, $utenteId, $nome, $cognome, $email, $inizio, $fine, $motivo, $stato, null, $codice)) {
                return [];
            }
            if ($dopoInserimento !== null) {
                $dopoInserimento();
            }

            return null;
        });
    }

    /**
     * Sposta una prenotazione (nuovo inizio e nuova fine) dentro una transazione, come inserisciSeLibero: blocca la riga della risorsa, ricontrolla che nessun'altra
     * prenotazione attiva si sovrapponga (la prenotazione stessa non conta) e solo allora scrive. Ritorna null se è riuscita, altrimenti la prenotazione che si sovrappone
     * (e in quel caso non è stato scritto niente).
     *
     * @return array<string, mixed>|null
     */
    public function spostaSeLibero(int $prenotazioneId, int $risorsaId, string $inizio, string $fine): ?array
    {
        return $this->db->transazione(function (Database $db) use ($prenotazioneId, $risorsaId, $inizio, $fine): ?array {
            $db->valore('SELECT id FROM risorse WHERE id = ? FOR UPDATE', [$risorsaId]);
            $conflitto = $this->sovrapposta($risorsaId, $inizio, $fine, $prenotazioneId, true);
            if ($conflitto !== null) {
                return $conflitto;
            }
            // promemoria_inviato torna a 0: se il promemoria era già partito per la data di prima, deve ripartire per quella nuova
            $db->esegui('UPDATE prenotazioni_risorse SET inizio = ?, fine = ?, promemoria_inviato = 0 WHERE id = ?', [$inizio, $fine, $prenotazioneId]);

            return null;
        });
    }

    /** Segna il ritiro del mezzo (solo se non è già stato segnato); true se è cambiata una riga. */
    public function segnaRitiro(int $prenotazioneId, string $quando): bool
    {
        return $this->db->esegui('UPDATE prenotazioni_risorse SET ritirata_il = ? WHERE id = ? AND ritirata_il IS NULL AND riconsegnata_il IS NULL', [$quando, $prenotazioneId]) === 1;
    }

    /**
     * Segna la riconsegna con i km letti al contachilometri (se il ritiro non era stato segnato lo si considera avvenuto all'inizio della prenotazione, o alla riconsegna se prima). Con $nuovaFine (riconsegna prima della fine prenotata) la fine diventa quella e la vecchia resta in
     * fine_originale (se non c'era già): il mezzo torna libero da quel momento. true se è cambiata una riga (una sola riconsegna per prenotazione).
     */
    public function segnaRiconsegna(int $prenotazioneId, string $quando, int $km, ?string $nuovaFine = null): bool
    {
        if ($nuovaFine !== null) {
            return $this->db->esegui(
                'UPDATE prenotazioni_risorse SET riconsegnata_il = ?, km_riconsegna = ?, ritirata_il = IFNULL(ritirata_il, LEAST(inizio, ?)), fine_originale = IFNULL(fine_originale, fine), fine = ? WHERE id = ? AND riconsegnata_il IS NULL',
                [$quando, $km, $quando, $nuovaFine, $prenotazioneId]
            ) === 1;
        }

        return $this->db->esegui('UPDATE prenotazioni_risorse SET riconsegnata_il = ?, km_riconsegna = ?, ritirata_il = IFNULL(ritirata_il, LEAST(inizio, ?)) WHERE id = ? AND riconsegnata_il IS NULL', [$quando, $km, $quando, $prenotazioneId]) === 1;
    }

    /**
     * I mezzi con il ritiro e la riconsegna accesi (risorse.ritiro_riconsegna, v170) con una prenotazione confermata finita da più di 2 ore e da meno di 30 giorni senza riconsegna: la prenotazione è «da
     * riconsegnare». Filtro: chi ha prenotato ($utenteId), le risorse di cui si è referenti per email ($emailReferente) o una risorsa ($risorsaId);
     * senza filtri tutte. Con $nonAvvisatiOggi solo quelle per cui oggi non è ancora partita l'email (per il cron).
     *
     * @return list<array<string, string|null>> prenotazione con risorsa_nome, luogo, pagina_id, email_notifiche, colore_primario
     */
    public function daRiconsegnare(?int $utenteId = null, ?string $emailReferente = null, ?int $risorsaId = null, bool $nonAvvisatiOggi = false): array
    {
        $dove = ['r.ritiro_riconsegna = 1', "p.stato = 'confermata'", 'p.riconsegnata_il IS NULL', 'p.fine < NOW() - INTERVAL 2 HOUR', 'p.fine > NOW() - INTERVAL 30 DAY'];
        $par = [];
        $chi = [];
        if ($nonAvvisatiOggi) {
            $dove[] = '(p.riconsegna_avviso_il IS NULL OR p.riconsegna_avviso_il < CURDATE())';
        }
        if ($utenteId !== null) {
            $chi[] = 'p.utente_id = ?';
            $par[] = $utenteId;
        }
        if ($emailReferente !== null) {
            $chi[] = 'p.risorsa_id IN (SELECT risorsa_id FROM risorse_responsabili WHERE email = ? UNION SELECT x.risorsa_id FROM risorse_uffici x JOIN uffici_persone up ON up.ufficio_id = x.ufficio_id WHERE up.email = ?)';
            array_push($par, $emailReferente, $emailReferente);
        }
        if ($chi) {
            $dove[] = '(' . implode(' OR ', $chi) . ')';
        }
        if ($risorsaId !== null) {
            $dove[] = 'p.risorsa_id = ?';
            $par[] = $risorsaId;
        }

        return Righe::testo($this->db->righe(
            'SELECT p.*, r.nome AS risorsa_nome, r.luogo, r.pagina_id, r.email_notifiche, pe.colore_primario FROM prenotazioni_risorse p JOIN risorse r ON r.id = p.risorsa_id JOIN pagine_eventi pe ON pe.id = r.pagina_id
             WHERE ' . implode(' AND ', $dove) . ' ORDER BY p.fine, p.id',
            $par
        ));
    }

    /** Segna che oggi è già partita l'email «da riconsegnare» di questa prenotazione (una al giorno). */
    public function segnaAvvisoRiconsegna(int $prenotazioneId): void
    {
        $this->db->esegui('UPDATE prenotazioni_risorse SET riconsegna_avviso_il = CURDATE() WHERE id = ?', [$prenotazioneId]);
    }

    // ---- aule dei turni degli eventi ----

    /** @return list<array<string, string|null>> risorse attive delle aree, per le scelte dell'aula nei turni, in ordine di area e di risorsa */
    public function aulePerTurni(): array
    {
        return Righe::testo($this->db->righe(
            "SELECT r.id, r.nome, r.luogo, r.capienza, p.titolo FROM risorse r JOIN pagine_eventi p ON p.id = r.pagina_id
             WHERE r.attiva = 1 AND r.tipo IN ('aula', 'laboratorio', 'altro') ORDER BY p.titolo, r.ordine, r.nome"
        ));
    }

    /** @return array<string, string|null>|null il turno con il titolo del suo evento */
    public function turnoConEvento(int $turnoId): ?array
    {
        return Righe::riga($this->db->riga('SELECT t.*, e.titolo FROM turni t JOIN eventi e ON e.id = t.evento_id WHERE t.id = ?', [$turnoId]));
    }

    /** @return array<string, string|null>|null la prenotazione attiva che occupa l'aula per il turno */
    public function prenotazioneDelTurno(int $turnoId): ?array
    {
        return Righe::riga($this->db->riga("SELECT * FROM prenotazioni_risorse WHERE turno_id = ? AND stato IN ('confermata', 'da_approvare') LIMIT 1", [$turnoId]));
    }

    /** L'aula torna libera: le prenotazioni attive del turno si annullano. */
    public function liberaTurno(int $turnoId): void
    {
        $this->db->esegui("UPDATE prenotazioni_risorse SET stato = 'annullata' WHERE turno_id = ? AND stato IN ('confermata', 'da_approvare')", [$turnoId]);
    }

    /** @return array<string, mixed>|null un'altra prenotazione che si sovrappone all'intervallo (non quella del turno stesso) */
    public function conflitto(int $risorsaId, string $inizio, string $fine, int $turnoId): ?array
    {
        return $this->db->riga(
            "SELECT inizio, fine, nome, cognome FROM prenotazioni_risorse WHERE risorsa_id = ? AND stato IN ('confermata', 'da_approvare')
             AND inizio < ? AND fine > ? AND (turno_id IS NULL OR turno_id <> ?) LIMIT 1",
            [$risorsaId, $fine, $inizio, $turnoId]
        );
    }

    public function aggiornaPrenotazioneAula(int $id, int $risorsaId, string $inizio, string $fine, string $motivo, string $nome): void
    {
        $this->db->esegui("UPDATE prenotazioni_risorse SET risorsa_id = ?, inizio = ?, fine = ?, motivo = ?, nome = ?, stato = 'confermata' WHERE id = ?", [$risorsaId, $inizio, $fine, $motivo, $nome, $id]);
    }

    public function inserisciPrenotazioneAula(int $risorsaId, ?int $utenteId, string $nome, string $inizio, string $fine, string $motivo, string $codice, int $turnoId): void
    {
        $this->db->esegui(
            "INSERT INTO prenotazioni_risorse (risorsa_id, utente_id, nome, cognome, email, inizio, fine, motivo, stato, codice, turno_id) VALUES (?, ?, ?, '', '', ?, ?, ?, 'confermata', ?, ?)",
            [$risorsaId, $utenteId, $nome, $inizio, $fine, $motivo, $codice, $turnoId]
        );
    }

    /**
     * Le prenotazioni della risorsa che iniziano nel periodo (dal giorno «dal» al giorno «al» compresi), per il cruscotto.
     *
     * @return list<array<string, mixed>>
     */
    public function prenotazioniDellaRisorsa(int $risorsaId, string $dal, string $al): array
    {
        return $this->db->righe(
            'SELECT id, codice, stato, inizio, fine, nome, cognome, email, motivo FROM prenotazioni_risorse WHERE risorsa_id = ? AND inizio >= ? AND inizio < DATE_ADD(?, INTERVAL 1 DAY) ORDER BY inizio',
            [$risorsaId, $dal . ' 00:00:00', $al]
        );
    }

    // ---- statistiche ----

    /** @return list<array<string, string|null>> risorse dell'area (id, nome, tipo) in ordine di pagina */
    public function risorseDellArea(int $paginaId): array
    {
        return Righe::testo($this->db->righe('SELECT id, nome, tipo FROM risorse WHERE pagina_id = ? ORDER BY ordine, nome', [$paginaId]));
    }

    /**
     * @param list<int> $risorseIds
     * @return array<int, array<int, float>> ore di apertura per risorsa e giorno della settimana
     */
    public function oreDiAperturaPerGiorno(array $risorseIds): array
    {
        $out = [];
        foreach (Righe::testo($this->db->righe('SELECT risorsa_id, giorno, TIME_TO_SEC(TIMEDIFF(alle, dalle)) / 3600 AS ore FROM risorse_orari WHERE risorsa_id IN (' . implode(',', array_map('intval', $risorseIds)) . ')')) as $x) {
            $out[(int) $x['risorsa_id']][(int) $x['giorno']] = ($out[(int) $x['risorsa_id']][(int) $x['giorno']] ?? 0) + (float) $x['ore'];
        }

        return $out;
    }

    /** @return list<array<string, mixed>> prenotazioni dell'area che iniziano nel periodo, con il solo necessario alle statistiche */
    public function prenotazioniDelPeriodo(int $paginaId, string $dal, string $al): array
    {
        return $this->db->righe(
            'SELECT pr.risorsa_id, pr.stato, pr.inizio, pr.fine FROM prenotazioni_risorse pr JOIN risorse r ON r.id = pr.risorsa_id WHERE r.pagina_id = ? AND pr.inizio BETWEEN ? AND ?',
            [$paginaId, "$dal 00:00:00", "$al 23:59:59"]
        );
    }
}
