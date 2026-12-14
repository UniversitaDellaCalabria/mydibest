<?php

declare(strict_types=1);

namespace App\Portale\MieiDati;

use App\Core\Database;

/**
 * Le letture della pagina «I miei dati» (diritto di accesso, art. 15 GDPR).
 *
 * Regola: ogni query elenca le colonne una per una, MAI «SELECT *». Quello che non è scritto qui (token, impronte, note interne, colonne degli
 * operatori, dati di altre persone) non può finire per sbaglio nella pagina o nel file scaricato; una colonna nuova resta fuori finché non la si
 * aggiunge apposta. Le righe si cercano per id utente; per email solo con quella VERIFICATA, che il chiamante passa ('' = non cercare per email).
 */
final class MieiDatiRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /** @return list<array<string, mixed>> */
    public function prenotazioni(int $utenteId, string $email): array
    {
        return $this->db->righe(
            "SELECT pr.id, pr.codice_prenotazione, pr.stato, pr.presente, pr.data_presenza, pr.num_posti, pr.nome, pr.cognome, pr.email, pr.matricola,
                    pr.dati_custom_json, pr.data_prenotazione, pr.attestato_inviato, pr.autorizzazione_nome, pr.autorizzazione_il,
                    t.nome_turno, t.data_turno, t.orario_inizio, e.titolo AS evento, e.luogo,
                    (SELECT COUNT(*) FROM partecipanti_prenotazione pp WHERE pp.prenotazione_id = pr.id) AS n_studenti
               FROM prenotazioni pr
               LEFT JOIN turni t ON t.id = pr.turno_id
               LEFT JOIN eventi e ON e.id = t.evento_id
              WHERE pr.utente_id = ? OR (? <> '' AND LOWER(pr.email) = ?)
              ORDER BY pr.id DESC",
            [$utenteId, $email, $email]
        );
    }

    /** @param list<int> $prenotazioni @return list<array<string, mixed>> */
    public function messaggiPrenotazioni(array $prenotazioni): array
    {
        return $this->perElenco('SELECT prenotazione_id, mittente_tipo, messaggio, data_invio FROM messaggi_prenotazioni WHERE prenotazione_id IN (%s) ORDER BY id', $prenotazioni);
    }

    /** @return list<array<string, mixed>> */
    public function pratiche(int $utenteId): array
    {
        return $this->db->righe(
            'SELECT p.id, p.codice, p.stato, p.nome, p.cognome, p.email, p.matricola, p.risposte_json, p.creata_il, p.aggiornata_il, m.titolo AS modulo
               FROM pratiche p LEFT JOIN didattica_moduli m ON m.id = p.modulo_id WHERE p.utente_id = ? ORDER BY p.id DESC',
            [$utenteId]
        );
    }

    /** I messaggi e i cambi di stato visibili allo studente: niente note interne, niente attività dell'ufficio, niente nomi. @param list<int> $pratiche @return list<array<string, mixed>> */
    public function messaggiPratiche(array $pratiche): array
    {
        return $this->perElenco(
            "SELECT pratica_id, autore, testo, nome_allegato, creato_il FROM pratiche_eventi WHERE pratica_id IN (%s) AND interno = 0 AND tipo IN ('messaggio', 'stato') ORDER BY creato_il, id",
            $pratiche
        );
    }

    /** Solo i moduli NON anonimi: di quelli anonimi il portale non collega la risposta alla persona. @return list<array<string, mixed>> */
    public function risposteMyForms(int $utenteId): array
    {
        return $this->db->righe(
            'SELECT f.titolo, f.conserva_mesi, r.email, r.risposte_json, r.codice_ricevuta, r.inviata_il, r.modificata_il
               FROM forms_risposte r JOIN forms f ON f.id = r.form_id WHERE r.utente_id = ? AND f.anonima = 0 ORDER BY r.inviata_il DESC, r.id DESC',
            [$utenteId]
        );
    }

    /** Senza le colonne di lavoro degli operatori, tranne l'indirizzo della pagina pubblicata. @return list<array<string, mixed>> */
    public function pubblicazioni(int $utenteId): array
    {
        return $this->db->righe(
            'SELECT id, titolo, sottotitolo, contenuto, descrizione, richiedente, stato, inviata_il, modificata_il, data_evento, data_inizio_pubblicazione, modalita,
                    per_cittadinanza, per_studenti, per_docenti, per_pta, url_docente, altri_link_docente, note, tag, campi_extra_json, respinta_motivo, d_url_pubblicazione, social, social_testo
               FROM pubblicazioni WHERE utente_id = ? ORDER BY inviata_il DESC, id DESC',
            [$utenteId]
        );
    }

    /** @param list<int> $pubblicazioni @return list<array<string, mixed>> */
    public function allegatiPubblicazioni(array $pubblicazioni): array
    {
        return $this->perElenco('SELECT pubblicazione_id, nome_originale FROM pubblicazioni_allegati WHERE pubblicazione_id IN (%s) ORDER BY id', $pubblicazioni);
    }

    /** @return array<string, string> chiave del campo aggiunto => etichetta */
    public function etichetteCampiPubblicazioni(): array
    {
        $out = [];
        foreach ($this->db->righe('SELECT chiave, etichetta FROM pubblicazioni_campi') as $r) {
            $out[(string) $r['chiave']] = (string) ($r['etichetta'] ?? '');
        }

        return $out;
    }

    /** Solo le conversazioni aperte da collegati: l'email scritta in una chat senza accesso non è verificata e non basta. @return list<array<string, mixed>> */
    public function conversazioni(int $utenteId): array
    {
        return $this->db->righe(
            'SELECT id, argomento, stato, nome, email, ip, contesto_testo, creato_il, chiusa_il, valutazione FROM assistenza_conversazioni WHERE utente_id = ? ORDER BY id DESC',
            [$utenteId]
        );
    }

    /**
     * Solo i messaggi: niente note interne, niente avvisi di sistema (portano il nome dell'operatore), niente colonna «autore».
     *
     * @param list<int> $conversazioni
     * @return list<array<string, mixed>>
     */
    public function messaggiAssistenza(array $conversazioni): array
    {
        return $this->perElenco(
            "SELECT conversazione_id, da, testo, creato_il FROM assistenza_messaggi WHERE conversazione_id IN (%s) AND tipo = 'messaggio' AND da <> 'sistema' ORDER BY id",
            $conversazioni
        );
    }

    /** @return list<array<string, mixed>> */
    public function segnalazioniSos(int $utenteId): array
    {
        return $this->db->righe(
            'SELECT s.id, s.codice, s.urgenza, s.descrizione, s.telefono, s.nome, s.cognome, s.email, s.stato, s.inviata_il, s.chiusa_il, s.campi_extra_json, s.foto,
                    a.nome AS aula, t.nome AS tipo
               FROM sos_segnalazioni s LEFT JOIN sos_aule a ON a.id = s.aula_id LEFT JOIN sos_tipi t ON t.id = s.tipo_id
              WHERE s.utente_id = ? ORDER BY s.inviata_il DESC, s.id DESC',
            [$utenteId]
        );
    }

    /** Solo le note scritte dalla persona stessa. @param list<int> $segnalazioni @return list<array<string, mixed>> */
    public function noteSos(int $utenteId, array $segnalazioni): array
    {
        if ($segnalazioni === []) {
            return [];
        }
        $segni = implode(',', array_fill(0, count($segnalazioni), '?'));

        return $this->db->righe(
            "SELECT segnalazione_id, quando, nota FROM sos_cronologia WHERE utente_id = ? AND nota <> '' AND segnalazione_id IN ($segni) ORDER BY id",
            [$utenteId, ...$segnalazioni]
        );
    }

    /** Gli incarichi della persona (codice fiscale del login o email verificata), senza i dati del docente e del direttore. @return list<array<string, mixed>> */
    public function incarichi(string $codiceFiscale, string $email): array
    {
        return $this->db->righe(
            "SELECT i.id, i.codice, i.stato, i.nome, i.cognome, i.luogo_nascita, i.data_nascita, i.comune_residenza, i.indirizzo, i.civico, i.codice_fiscale, i.email, i.telefono,
                    i.attivita, i.ore, i.periodo, i.compenso, i.protocollo, i.protocollo_data, i.creata_il, b.titolo AS bando, b.anno_accademico
               FROM tutorato_incarichi i LEFT JOIN tutorato_bandi b ON b.id = i.bando_id
              WHERE (? <> '' AND UPPER(i.codice_fiscale) = ?) OR (? <> '' AND LOWER(i.email) = ?)
              ORDER BY i.id DESC",
            [$codiceFiscale, $codiceFiscale, $email, $email]
        );
    }

    /** @param list<int> $incarichi @return list<array<string, mixed>> */
    public function registroTutorato(array $incarichi): array
    {
        return $this->perElenco('SELECT incarico_id, data, ore, attivita, stato FROM tutorato_registro WHERE incarico_id IN (%s) ORDER BY data, id', $incarichi);
    }

    /** Se c'è la dichiarazione per il pagamento (i dati restano cifrati: qui non si leggono). @param list<int> $incarichi @return list<array<string, mixed>> */
    public function dichiarazioniTutorato(array $incarichi): array
    {
        return $this->perElenco('SELECT incarico_id, compilata_il FROM tutorato_dichiarazioni WHERE incarico_id IN (%s)', $incarichi);
    }

    /** @return list<array<string, mixed>> */
    public function avvisi(int $utenteId): array
    {
        return $this->db->righe('SELECT titolo, testo, creato_il, letto_il FROM avvisi_ricevuti WHERE utente_id = ? ORDER BY creato_il DESC, id DESC', [$utenteId]);
    }

    /** @return list<array<string, mixed>> */
    public function accessi(int $utenteId, string $dal): array
    {
        return $this->db->righe('SELECT created_at, tipo, ip, user_agent FROM log_accessi WHERE utente_id = ? AND created_at >= ? ORDER BY created_at DESC, id DESC', [$utenteId, $dal]);
    }

    /**
     * @param string $sql con un %s al posto dei segnaposto dell'elenco
     * @param list<int> $ids
     * @return list<array<string, mixed>>
     */
    private function perElenco(string $sql, array $ids): array
    {
        return $ids === [] ? [] : $this->db->righe(sprintf($sql, implode(',', array_fill(0, count($ids), '?'))), $ids);
    }
}
