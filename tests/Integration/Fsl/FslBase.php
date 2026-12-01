<?php

declare(strict_types=1);

namespace Tests\Integration\Fsl;

use App\Anagrafi\ClientApiAteneo;
use App\Core\Container;
use App\Core\Database;
use App\Core\Orologio;
use App\Core\Sito;
use App\Infrastructure\Mail\Mailer;
use App\Infrastructure\Pdf\VerificaFirme;
use App\Iscrizioni\RegistroOperazioni;
use Tests\Doppi\AnagrafiClientApiFinto;
use Tests\Doppi\IscrizioniRegistroFinto;
use Tests\Doppi\MailerFinto;
use Tests\Doppi\OrologioFisso;
use Tests\Integration\ConDirezione;
use Tests\Integration\DatabaseDiProva;

/**
 * Base dei test di integrazione del modulo FSL: le tabelle (solo le colonne usate), qualche scuola, convenzione e attività, e il
 * contenitore con i doppi (email, orologio fisso al 5 ottobre 2026, registro delle operazioni, verifica delle firme).
 */
abstract class FslBase extends DatabaseDiProva
{
    use ConDirezione;

    protected MailerFinto $mailer;
    protected Container $c;
    protected string $radice;

    protected function tabelle(): array
    {
        return [
            ...$this->tabelleUffici(),
            'pagine_eventi' => "CREATE TABLE pagine_eventi (id INT PRIMARY KEY, slug VARCHAR(80) DEFAULT '', titolo VARCHAR(150) DEFAULT '', colore_primario VARCHAR(20) DEFAULT '#0056B3', visibile TINYINT DEFAULT 1,
                limite_iscrizioni VARCHAR(20) DEFAULT 'nessuno', conv_url_modello VARCHAR(255) NULL, conv_url_allegato VARCHAR(255) NULL, conv_pec VARCHAR(150) NULL)",
            'eventi' => "CREATE TABLE eventi (id INT AUTO_INCREMENT PRIMARY KEY, pagina_id INT, titolo VARCHAR(150) DEFAULT '', tipo VARCHAR(20) DEFAULT 'evento', archiviato TINYINT DEFAULT 0,
                descrizione TEXT NULL, descrizione_breve TEXT NULL)",
            'turni' => 'CREATE TABLE turni (id INT AUTO_INCREMENT PRIMARY KEY, evento_id INT, nome_turno VARCHAR(150) NULL, data_turno DATE NULL, orario_inizio TIME NULL, orario_fine TIME NULL, richiede_approvazione TINYINT DEFAULT 0)',
            'prenotazioni' => "CREATE TABLE prenotazioni (id INT AUTO_INCREMENT PRIMARY KEY, turno_id INT, utente_id INT NULL, codice_prenotazione VARCHAR(40) DEFAULT '', stato VARCHAR(30) NULL DEFAULT 'confermata',
                presente INT DEFAULT 0, num_posti INT DEFAULT 1, nome VARCHAR(100) NULL, cognome VARCHAR(100) NULL, email VARCHAR(150) NULL, matricola VARCHAR(50) NULL, dati_custom_json TEXT NULL,
                data_prenotazione DATETIME DEFAULT CURRENT_TIMESTAMP, scuola_codice VARCHAR(10) NULL, convenzione VARCHAR(10) NULL, conv_promemoria INT DEFAULT 0, valutazione_token VARCHAR(40) NULL,
                valutazione_inviata DATETIME NULL, valutazione_promemoria TINYINT DEFAULT 0)",
            'progetti_dettagli' => 'CREATE TABLE progetti_dettagli (evento_id INT PRIMARY KEY, data_inizio DATE NULL, data_fine DATE NULL, ore_totali INT NULL, referenti_json TEXT NULL, info_extra_json TEXT NULL,
                moduli_json TEXT NULL, obiettivi TEXT NULL, per_scuole TINYINT DEFAULT 1, attestati TINYINT DEFAULT 0, convenzione TINYINT DEFAULT 0, dedicata_scuole TINYINT DEFAULT 0)',
            'scuole' => "CREATE TABLE scuole (codice VARCHAR(10) PRIMARY KEY, denominazione VARCHAR(255) NOT NULL DEFAULT '', istituto_codice VARCHAR(10) NULL, istituto_denominazione VARCHAR(255) NULL, tipo VARCHAR(150) DEFAULT '',
                comune VARCHAR(120) DEFAULT '', provincia VARCHAR(80) DEFAULT '', regione VARCHAR(80) DEFAULT '', indirizzo VARCHAR(255) DEFAULT '', cap VARCHAR(10) DEFAULT '', email VARCHAR(150) DEFAULT '', pec VARCHAR(150) DEFAULT '')",
            'convenzioni_scuole' => 'CREATE TABLE convenzioni_scuole (id INT AUTO_INCREMENT PRIMARY KEY, scuola_codice VARCHAR(10) NOT NULL, data_stipula DATE NULL, scadenza DATE NULL, protocollo VARCHAR(100) DEFAULT \'\',
                note VARCHAR(500) DEFAULT \'\', avviso_scadenza_inviato TINYINT DEFAULT 0, registrata_da VARCHAR(255) DEFAULT \'\', file_convenzione VARCHAR(255) NULL, file_allegato VARCHAR(255) NULL, docenti_json TEXT NULL)',
            'convenzioni_compilate' => 'CREATE TABLE convenzioni_compilate (id INT AUTO_INCREMENT PRIMARY KEY, token VARCHAR(40) NOT NULL, scuola_codice VARCHAR(10) NULL, prenotazione_id INT NULL, email VARCHAR(255) NULL,
                dati_json MEDIUMTEXT NULL, logo VARCHAR(255) NULL, aggiornata_il DATETIME NULL, scaricata_il DATETIME NULL, protocollo VARCHAR(100) NULL, protocollo_data DATE NULL,
                file_firmato VARCHAR(255) NULL, firmatario VARCHAR(255) NOT NULL DEFAULT \'\', firmata_il DATETIME NULL, stato_iter VARCHAR(20) NOT NULL DEFAULT \'\',
                in_carico_il DATETIME NULL, in_carico_da VARCHAR(255) NOT NULL DEFAULT \'\', nota_ufficio VARCHAR(500) NOT NULL DEFAULT \'\', convenzione_id INT NULL, protocollata_il DATETIME NULL,
                token_direttore VARCHAR(40) NULL, da_firmare_il DATETIME NULL, file_definitivo VARCHAR(255) NULL, firmata_direttore_il DATETIME NULL, firmatario_direttore VARCHAR(255) NOT NULL DEFAULT \'\',
                file_allegato_scuola VARCHAR(255) NULL, protocollo_ingresso VARCHAR(80) NOT NULL DEFAULT \'\', protocollo_ingresso_data DATE NULL)',
            'convenzioni_allegati' => "CREATE TABLE convenzioni_allegati (id INT AUTO_INCREMENT PRIMARY KEY, convenzione_id INT NOT NULL, file VARCHAR(255) NOT NULL DEFAULT '', attivita_json MEDIUMTEXT NULL,
                caricato_il DATETIME DEFAULT CURRENT_TIMESTAMP, caricato_da VARCHAR(255) NOT NULL DEFAULT '', stato VARCHAR(10) NOT NULL DEFAULT 'da_vedere', nota VARCHAR(500) NOT NULL DEFAULT '',
                protocollo VARCHAR(100) NOT NULL DEFAULT '', esaminato_il DATETIME NULL, esaminato_da VARCHAR(255) NOT NULL DEFAULT '')",
            'impostazioni_sistema' => 'CREATE TABLE impostazioni_sistema (id INT PRIMARY KEY, direttore_assente TINYINT(1) NOT NULL DEFAULT 0, direttore_assente_fino DATE NULL, direttore_assente_da VARCHAR(150) NOT NULL DEFAULT \'\', direttore_assente_il DATETIME NULL)',
            'utenti' => 'CREATE TABLE utenti (id INT PRIMARY KEY, email VARCHAR(150) NULL, codice_fiscale VARCHAR(16) NULL, ruolo_id INT DEFAULT 5, scuola_codice VARCHAR(10) NULL)',
            'abilitazioni_ambito' => 'CREATE TABLE abilitazioni_ambito (id INT AUTO_INCREMENT PRIMARY KEY, utente_id INT NOT NULL, tipo VARCHAR(20) NOT NULL, pagina_id INT NOT NULL DEFAULT 0)',
            'valutazioni_fsl' => 'CREATE TABLE valutazioni_fsl (id INT AUTO_INCREMENT PRIMARY KEY, prenotazione_id INT NOT NULL, evento_id INT NOT NULL, scuola_codice VARCHAR(10) NULL, compilata_da VARCHAR(150) NULL,
                risposte_json TEXT NULL, media DECIMAL(3,2) NULL, ripeterebbe VARCHAR(10) NULL, created_at DATETIME DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uq (prenotazione_id))',
            'partecipanti_prenotazione' => 'CREATE TABLE partecipanti_prenotazione (id INT AUTO_INCREMENT PRIMARY KEY, prenotazione_id INT NOT NULL)',
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->allineaColonne();
        $this->radice = dirname(__DIR__, 3);
        $this->mailer = new MailerFinto();
        $c = new Container();
        \App\Iscrizioni\Registrazione::registra($c);
        \App\Fsl\Registrazione::registra($c);
        $c->istanza(Container::class, $c);
        $c->istanza(Database::class, $this->db);
        $c->istanza(Mailer::class, $this->mailer);
        // I corsi di studio (scheda dell'Allegato A) si leggono con le API di Ateneo: nei test nessuna rete
        $c->istanza(ClientApiAteneo::class, new AnagrafiClientApiFinto());
        $c->istanza(Orologio::class, new OrologioFisso('2026-10-05 12:00:00'));
        // Anche CURDATE() e NOW() del database all'ora dell'orologio fisso (come TutoratoBase): le query del pannello e delle prenotazioni
        // confrontano le date dell'attività con CURDATE(), e senza questo i test cambiano esito a seconda del giorno in cui si eseguono
        // (le date del progetto sono scritte rispetto al 5 ottobre 2026, e dopo il 2 dicembre 2026 le attività risulterebbero concluse)
        $this->db->comando("SET timestamp = UNIX_TIMESTAMP('2026-10-05 12:00:00')");
        $c->istanza(Sito::class, new Sito($this->radice, 'https://portale.test/eventi'));
        $c->istanza(RegistroOperazioni::class, new IscrizioniRegistroFinto());
        // Il .env delle prove è vuoto (nel portale lo registra il modulo Tutorato): lo legge la PEC alla scuola, e quello vero non si tocca
        $c->istanza(\App\Sistema\FileEnv::class, new \App\Sistema\FileEnv(sys_get_temp_dir() . '/nessun_file_env_di_prova'));
        $c->istanza(VerificaFirme::class, new class () implements VerificaFirme {
            public function firmePades(string $pdf): array
            {
                return str_contains($pdf, 'FIRMATO') ? [['subfilter' => 'ETSI.CAdES.detached']] : [];
            }
        });
        $this->c = $c;
        $this->db->esegui("INSERT INTO pagine_eventi (id, slug, titolo, colore_primario) VALUES (2, 'fsl', 'FORMAZIONE SCUOLA LAVORO', '#112233')");
        $this->db->esegui("INSERT INTO scuole (codice, denominazione, istituto_codice, istituto_denominazione, comune, provincia, indirizzo, cap) VALUES
            ('CSPS00001A', 'LICEO SCIENTIFICO GALILEI', 'CSIS00001A', 'ISTITUTO GALILEI', 'COSENZA', 'CS', 'VIA ROMA 1', '87100'),
            ('CSPS00002B', 'LICEO SCIENTIFICO FERMI', 'CSIS00002B', 'ISTITUTO FERMI', 'RENDE', 'CS', 'VIA DANTE 2', '87036'),
            ('CSTF00003C', 'ISTITUTO TECNICO VOLTA', NULL, NULL, 'CASTROVILLARI', 'CS', '', '')");
        // Progetto FSL 20 (dal 13/10 al 02/12/2026, 2 edizioni) ed evento FSL 10 con un turno il 23/10/2026
        $this->db->esegui("INSERT INTO eventi (id, pagina_id, titolo, tipo, descrizione_breve) VALUES (20, 2, 'Geologia sul campo', 'progetto', '<p>Uscite <b>sul campo</b> e laboratorio.</p>'), (10, 2, 'Modulo di Genetica', 'evento', '')");
        $this->db->esegui("INSERT INTO progetti_dettagli (evento_id, data_inizio, data_fine, ore_totali, referenti_json, obiettivi, convenzione, per_scuole, attestati) VALUES
            (20, '2026-10-13', '2026-12-02', 40, '[{\"nome\":\"Prof. Rossi\"}]', 'Conoscere le rocce', 1, 1, 1), (10, NULL, NULL, NULL, NULL, '', 1, 0, 1)");
        $this->db->esegui("INSERT INTO turni (id, evento_id, nome_turno, data_turno, orario_inizio, orario_fine, richiede_approvazione) VALUES
            (200, 20, 'Edizione 1', NULL, NULL, NULL, 0), (201, 20, 'Edizione 2', NULL, NULL, NULL, 1), (100, 10, 'Turno A', '2026-10-23', '09:00:00', '12:30:00', 0)");
    }

    /**
     * @template T of object
     * @param class-string<T> $classe
     * @return T
     */
    protected function servizio(string $classe): object
    {
        return $this->c->get($classe);
    }

    /** Aggiunge una prenotazione e ritorna il suo id. @param array<string, mixed> $campi */
    protected function pren(int $turnoId, array $campi = []): int
    {
        $n = (int) $this->db->valore('SELECT COUNT(*) FROM prenotazioni') + 1;
        $campi += ['turno_id' => $turnoId, 'stato' => 'confermata', 'codice_prenotazione' => "FS-$n", 'nome' => "Nome$n", 'cognome' => "Cognome$n", 'email' => "p$n@prova.it",
            'dati_custom_json' => '{"numero_partecipanti":"12"}', 'scuola_codice' => 'CSPS00001A', 'convenzione' => 'no'];

        return $this->db->inserisci('INSERT INTO prenotazioni (' . implode(',', array_keys($campi)) . ') VALUES (' . implode(',', array_fill(0, count($campi), '?')) . ')', array_values($campi));
    }

    protected function convenzione(string $codice, ?string $dal, ?string $al, array $extra = []): int
    {
        return $this->db->inserisci('INSERT INTO convenzioni_scuole (scuola_codice, data_stipula, scadenza, protocollo, docenti_json) VALUES (?, ?, ?, ?, ?)', [$codice, $dal, $al, $extra['protocollo'] ?? '', $extra['docenti_json'] ?? null]);
    }

    /**
     * Le prenotazioni nella forma che vuole ServizioConvenzioneOnline::dellePrenotazioni() (id, utente_id, email).
     *
     * @param list<int> $ids
     * @return list<array<string, mixed>>
     */
    protected function righePrenotazioni(array $ids): array
    {
        return $ids ? $this->db->righe('SELECT id, utente_id, email FROM prenotazioni WHERE id IN (' . implode(',', array_map('intval', $ids)) . ')') : [];
    }

    /** L'Area personale: le convenzioni che vede chi è l'utente $utenteId (0 = nessuno) con l'email verificata indicata. @param list<int> $ids */
    protected function areaPersonale(array $ids, ?string $emailVerificata = null, int $utenteId = 0): array
    {
        return $this->servizio(\App\Fsl\ServizioConvenzioneOnline::class)->dellePrenotazioni($this->righePrenotazioni($ids), $utenteId, $emailVerificata);
    }

    /** @return array<string, mixed>|null */
    protected function riga(string $tabella, int $id): ?array
    {
        return $this->db->riga("SELECT * FROM `$tabella` WHERE id = ?", [$id]);
    }
}
