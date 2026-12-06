<?php

declare(strict_types=1);

namespace App\Risorse;

use App\Core\Database;
use App\Eventi\Righe;

/**
 * Tutto l'SQL delle richieste ai laboratori a campioni: richieste_risorse (la richiesta, il suo stato e la stima) e richieste_risorse_messaggi
 * (la cronologia: messaggi e cambi di stato, con i file allegati). Nessuna regola qui: le decide StatiRichiesta e le applica ServizioRichieste.
 */
final class RichiestaRisorsaRepository
{
    /** La richiesta con il nome della risorsa, la sua area e il colore dell'area (per le email). */
    private const SELEZIONE = 'SELECT q.*, r.nome AS risorsa_nome, r.pagina_id, r.email_notifiche, r.luogo, p.slug AS area_slug, p.titolo AS area_titolo, p.colore_primario
        FROM richieste_risorse q JOIN risorse r ON r.id = q.risorsa_id JOIN pagine_eventi p ON p.id = r.pagina_id';

    public function __construct(private Database $db)
    {
    }

    /** @param array<string, mixed> $d risorsa_id, utente_id, nome, cognome, email, codice, titolo, numero_campioni, descrizione, valori_json */
    public function crea(array $d, string $adesso): int
    {
        return $this->db->inserisci(
            "INSERT INTO richieste_risorse (risorsa_id, utente_id, nome, cognome, email, codice, titolo, numero_campioni, descrizione, valori_json, stato, creata_il, aggiornata_il)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'inviata', ?, ?)",
            [$d['risorsa_id'], $d['utente_id'], $d['nome'], $d['cognome'], $d['email'], $d['codice'], $d['titolo'], $d['numero_campioni'], $d['descrizione'], $d['valori_json'], $adesso, $adesso]
        );
    }

    /** @return array<string, string|null>|null */
    public function perId(int $id): ?array
    {
        return Righe::riga($this->db->riga(self::SELEZIONE . ' WHERE q.id = ?', [$id]));
    }

    /** @return array<string, string|null>|null */
    public function perCodice(string $codice): ?array
    {
        return Righe::riga($this->db->riga(self::SELEZIONE . ' WHERE q.codice = ?', [$codice]));
    }

    public function codiceEsiste(string $codice): bool
    {
        return (int) $this->db->valore('SELECT COUNT(*) FROM richieste_risorse WHERE codice = ?', [$codice]) > 0;
    }

    /**
     * Cambia lo stato (e, se date, la stima e chi l'ha presa in carico o il motivo del rifiuto) solo se la richiesta è ancora nello stato di partenza:
     * chi arriva secondo, con la stessa azione, non scrive due volte. Ritorna true se la riga è cambiata.
     *
     * @param array<string, mixed> $campi colonne in più da impostare: consegna_stimata, preso_da, motivo_rifiuto, chiusa_il
     */
    public function cambiaStato(int $id, string $da, string $nuovo, string $adesso, array $campi = []): bool
    {
        $set = ['stato = ?', 'aggiornata_il = ?'];
        $par = [$nuovo, $adesso];
        foreach (['consegna_stimata', 'preso_da', 'motivo_rifiuto', 'chiusa_il'] as $c) {
            if (array_key_exists($c, $campi)) {
                $set[] = "$c = ?";
                $par[] = $campi[$c];
            }
        }
        array_push($par, $id, $da);

        return $this->db->esegui('UPDATE richieste_risorse SET ' . implode(', ', $set) . ' WHERE id = ? AND stato = ?', $par) > 0;
    }

    /** Cambia la stima senza cambiare lo stato (solo se la richiesta è ancora nello stato dato). */
    public function cambiaStima(int $id, string $stato, string $data, string $adesso): bool
    {
        return $this->db->esegui('UPDATE richieste_risorse SET consegna_stimata = ?, aggiornata_il = ? WHERE id = ? AND stato = ?', [$data, $adesso, $id, $stato]) > 0;
    }

    /**
     * Cambia il numero di campioni e, se data, la consegna stimata, solo se la richiesta è ancora nello stato dato (R10: chi gestisce modifica la richiesta senza cambiarne lo stato).
     * Ritorna true se la riga è cambiata (si chiama solo quando qualcosa cambia davvero).
     */
    public function aggiornaContenuto(int $id, string $stato, int $campioni, ?string $consegna, string $adesso): bool
    {
        $set = ['numero_campioni = ?', 'aggiornata_il = ?'];
        $par = [$campioni, $adesso];
        if ($consegna !== null) {
            $set[] = 'consegna_stimata = ?';
            $par[] = $consegna;
        }
        array_push($par, $id, $stato);

        return $this->db->esegui('UPDATE richieste_risorse SET ' . implode(', ', $set) . ' WHERE id = ? AND stato = ?', $par) > 0;
    }

    public function tocca(int $id, string $adesso): void
    {
        $this->db->esegui('UPDATE richieste_risorse SET aggiornata_il = ? WHERE id = ?', [$adesso, $id]);
    }

    /**
     * Aggiunge una riga alla cronologia. Ruolo: richiedente | referente | sistema.
     *
     * @return int id del messaggio
     */
    public function aggiungiMessaggio(int $richiestaId, ?int $utenteId, string $autore, string $ruolo, string $testo, ?string $statoNuovo, string $allegatoNome, string $allegatoFile, string $adesso): int
    {
        return $this->db->inserisci(
            'INSERT INTO richieste_risorse_messaggi (richiesta_id, utente_id, autore, ruolo, testo, stato_nuovo, allegato_nome, allegato_file, creato_il) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$richiestaId, $utenteId, $autore, $ruolo, $testo, $statoNuovo, $allegatoNome, $allegatoFile, $adesso]
        );
    }

    /** @return list<array<string, string|null>> la cronologia in ordine di arrivo */
    public function messaggi(int $richiestaId): array
    {
        return Righe::testo($this->db->righe('SELECT * FROM richieste_risorse_messaggi WHERE richiesta_id = ? ORDER BY id', [$richiestaId]));
    }

    /**
     * Quanti messaggi (non le righe automatiche dei cambi di stato) ha ogni richiesta di un elenco, con UNA query: per il pulsante «Messaggi» sulle righe (R13).
     *
     * @param list<int> $richiesteId
     * @return array<int, int> richiesta_id => quanti (manca chi non ne ha)
     */
    public function quantiMessaggi(array $richiesteId): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $richiesteId), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }
        $out = [];
        $segni = implode(',', array_fill(0, count($ids), '?'));
        foreach ($this->db->righe("SELECT richiesta_id, COUNT(*) AS n FROM richieste_risorse_messaggi WHERE richiesta_id IN ($segni) AND ruolo <> 'sistema' GROUP BY richiesta_id", $ids) as $r) {
            $out[(int) $r['richiesta_id']] = (int) $r['n'];
        }

        return $out;
    }

    /** @return array<string, string|null>|null il messaggio con l'allegato e la richiesta a cui appartiene (richiesta_id, utente della richiesta) */
    public function messaggioConAllegato(int $messaggioId): ?array
    {
        return Righe::riga($this->db->riga(
            "SELECT m.*, q.utente_id AS richiedente_id, q.risorsa_id FROM richieste_risorse_messaggi m JOIN richieste_risorse q ON q.id = m.richiesta_id WHERE m.id = ? AND m.allegato_file <> ''",
            [$messaggioId]
        ));
    }

    /** @return list<array<string, string|null>> le richieste di una persona, le più recenti prima */
    public function dellUtente(int $utenteId): array
    {
        return Righe::testo($this->db->righe(self::SELEZIONE . ' WHERE q.utente_id = ? ORDER BY q.creata_il DESC, q.id DESC', [$utenteId]));
    }

    /**
     * Le richieste di una risorsa, le più recenti prima; con $stato solo quelle in quello stato.
     *
     * @return list<array<string, string|null>>
     */
    public function dellaRisorsa(int $risorsaId, ?string $stato = null): array
    {
        return Righe::testo($this->db->righe(
            self::SELEZIONE . ' WHERE q.risorsa_id = ?' . ($stato !== null ? ' AND q.stato = ?' : '') . ' ORDER BY q.creata_il DESC, q.id DESC',
            $stato !== null ? [$risorsaId, $stato] : [$risorsaId]
        ));
    }

    /**
     * Le richieste filtrate, le più recenti prima. Filtri (tutti facoltativi): pagina_id (l'area della risorsa), risorsa_id, stati (list di stati),
     * dal e al (Y-m-d: il giorno in cui la richiesta è stata inviata), q (testo cercato in titolo, richiedente, email e codice).
     *
     * @param array<string, mixed> $f
     * @return list<array<string, string|null>>
     */
    public function elenco(array $f): array
    {
        $dove = [];
        $par = [];
        if (!empty($f['pagina_id'])) {
            $dove[] = 'r.pagina_id = ?';
            $par[] = (int) $f['pagina_id'];
        }
        if (!empty($f['risorsa_id'])) {
            $dove[] = 'q.risorsa_id = ?';
            $par[] = (int) $f['risorsa_id'];
        }
        $stati = array_values(array_filter((array) ($f['stati'] ?? []), static fn ($s): bool => is_string($s) && isset(StatiRichiesta::STATI[$s])));
        if ($stati !== []) {
            $dove[] = 'q.stato IN (' . implode(',', array_fill(0, count($stati), '?')) . ')';
            array_push($par, ...$stati);
        }
        if (!empty($f['dal'])) {
            $dove[] = 'q.creata_il >= ?';
            $par[] = $f['dal'] . ' 00:00:00';
        }
        if (!empty($f['al'])) {
            $dove[] = 'q.creata_il <= ?';
            $par[] = $f['al'] . ' 23:59:59';
        }
        $testo = trim((string) ($f['q'] ?? ''));
        if ($testo !== '') {
            $come = '%' . addcslashes($testo, '%_\\') . '%';
            $dove[] = "(q.titolo LIKE ? OR q.nome LIKE ? OR q.cognome LIKE ? OR CONCAT(q.nome, ' ', q.cognome) LIKE ? OR CONCAT(q.cognome, ' ', q.nome) LIKE ? OR q.email LIKE ? OR q.codice LIKE ?)";
            array_push($par, $come, $come, $come, $come, $come, $come, $come);
        }

        return Righe::testo($this->db->righe(
            self::SELEZIONE . ($dove !== [] ? ' WHERE ' . implode(' AND ', $dove) : '') . ' ORDER BY q.creata_il DESC, q.id DESC',
            $par
        ));
    }

    /**
     * Le richieste aperte con una data di consegna stimata dentro il periodo, per risorsa, in ordine di data (per il calendario).
     *
     * @param list<int> $risorseIds
     * @return array<int, list<array<string, string|null>>> id risorsa => richieste
     */
    public function consegneNelPeriodo(array $risorseIds, string $dal, string $al): array
    {
        $ids = array_values(array_filter(array_map('intval', $risorseIds)));
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (Righe::testo($this->db->righe(
            'SELECT id, risorsa_id, utente_id, nome, cognome, codice, titolo, numero_campioni, stato, consegna_stimata FROM richieste_risorse
             WHERE risorsa_id IN (' . implode(',', $ids) . ') AND stato IN (' . self::elencoStati(StatiRichiesta::CON_CONSEGNA) . ') AND consegna_stimata BETWEEN ? AND ?
             ORDER BY consegna_stimata, id',
            [$dal, $al]
        )) as $x) {
            $out[(int) $x['risorsa_id']][] = $x;
        }

        return $out;
    }

    /**
     * Per ogni risorsa indicata: come si prenota («orario» o «richiesta») e quante richieste aspettano di essere prese in carico.
     *
     * @param list<int> $risorseIds
     * @return array<int, array{modalita: string, da_prendere: int}>
     */
    public function riepilogoRisorse(array $risorseIds): array
    {
        $ids = array_values(array_filter(array_map('intval', $risorseIds)));
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach ($this->db->righe(
            "SELECT r.id, r.modalita, IF(r.modalita = 'richiesta', (SELECT COUNT(*) FROM richieste_risorse q WHERE q.risorsa_id = r.id AND q.stato = 'inviata'), 0) AS da_prendere FROM risorse r WHERE r.id IN (" . implode(',', $ids) . ')'
        ) as $r) {
            $out[(int) $r['id']] = ['modalita' => (string) $r['modalita'], 'da_prendere' => (int) $r['da_prendere']];
        }

        return $out;
    }

    /** @return list<array{id: int, nome: string}> le risorse dell'area che lavorano su richiesta (anche non attive: le richieste già fatte restano) */
    public function risorseARichiesta(int $paginaId): array
    {
        $out = [];
        foreach ($this->db->righe("SELECT id, nome FROM risorse WHERE pagina_id = ? AND modalita = 'richiesta' ORDER BY ordine, nome", [$paginaId]) as $r) {
            $out[] = ['id' => (int) $r['id'], 'nome' => (string) $r['nome']];
        }

        return $out;
    }

    /**
     * «Cose da fare» di chi gestisce: le richieste inviate (da prendere in carico) e quelle con la consegna stimata già passata e non ancora pronte,
     * per le risorse di cui l'email è referente (persona o ufficio). Ritorna [totale, prime $limite righe, le più ferme prima].
     *
     * @return array{0: int, 1: list<array<string, string|null>>}
     */
    public function daGestirePerEmail(string $email, string $oggi, int $limite): array
    {
        $dove = "q.risorsa_id IN (SELECT risorsa_id FROM risorse_responsabili WHERE email = ?
                    UNION SELECT x.risorsa_id FROM risorse_uffici x JOIN uffici_persone up ON up.ufficio_id = x.ufficio_id WHERE up.email = ?)
                 AND (q.stato = 'inviata' OR (q.stato IN ('presa_in_carico', 'in_lavorazione') AND q.consegna_stimata < ?))";
        $par = [$email, $email, $oggi];
        $n = (int) $this->db->valore("SELECT COUNT(*) FROM richieste_risorse q WHERE $dove", $par);
        $righe = Righe::testo($this->db->righe(
            "SELECT q.id, q.codice, q.titolo, q.stato, q.nome, q.cognome, q.consegna_stimata, r.nome AS risorsa_nome, DATEDIFF(NOW(), q.aggiornata_il) AS gg
             FROM richieste_risorse q JOIN risorse r ON r.id = q.risorsa_id WHERE $dove ORDER BY q.aggiornata_il, q.id LIMIT " . max(1, $limite),
            $par
        ));

        return [$n, $righe];
    }

    /**
     * «Cose da fare» di chi ha chiesto: le richieste pronte, da ritirare e chiudere. Ritorna [totale, prime $limite righe].
     *
     * @return array{0: int, 1: list<array<string, string|null>>}
     */
    public function prontePerUtente(int $utenteId, int $limite): array
    {
        $n = (int) $this->db->valore("SELECT COUNT(*) FROM richieste_risorse WHERE utente_id = ? AND stato = 'pronta'", [$utenteId]);
        $righe = Righe::testo($this->db->righe(
            "SELECT q.id, q.codice, q.titolo, q.consegna_stimata, r.nome AS risorsa_nome, DATEDIFF(NOW(), q.aggiornata_il) AS gg
             FROM richieste_risorse q JOIN risorse r ON r.id = q.risorsa_id WHERE q.utente_id = ? AND q.stato = 'pronta' ORDER BY q.aggiornata_il, q.id LIMIT " . max(1, $limite),
            [$utenteId]
        ));

        return [$n, $righe];
    }

    /** @param list<string> $stati @return string elenco di stati già tra apici, da mettere in un IN (...) (vengono solo da costanti) */
    private static function elencoStati(array $stati): string
    {
        return implode(',', array_map(static fn (string $s): string => "'" . $s . "'", $stati));
    }

    /** @return array<string, int> stato => quante richieste della risorsa sono in quello stato (solo gli stati che ne hanno) */
    public function conteggiPerStato(int $risorsaId): array
    {
        $out = [];
        foreach ($this->db->righe('SELECT stato, COUNT(*) n FROM richieste_risorse WHERE risorsa_id = ? GROUP BY stato', [$risorsaId]) as $r) {
            $out[(string) $r['stato']] = (int) $r['n'];
        }

        return $out;
    }
}
