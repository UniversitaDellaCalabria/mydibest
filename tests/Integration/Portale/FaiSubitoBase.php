<?php

declare(strict_types=1);

namespace Tests\Integration\Portale;

use App\Email\DopoEmail;
use App\Infrastructure\Pdf\VerificaFirme;
use Tests\Integration\Risorse\GestisciRisorsaBase;

require_once RADICE_SITO . '/inc/base.php';   // ids_gestori_da_campi(), che i permessi del pannello chiedono

/**
 * Base delle prove di «Fai subito», sopra GestisciRisorsaBase («oggi» = sabato 05/12/2026, ore 09:00; 1 Ada amministratrice, 2 Gino, 3 Rita referente del
 * Microscopio senza il permesso di approvare, 4 Ugo estraneo, 5 Gea). In più: l'area 3 (eventi, di Gino) con le attività 10, 11 e una archiviata, l'area 4
 * (di Gea), Dario (6) che gestisce solo l'attività 11, le iscrizioni e le chat di due uffici: Assistenza (Gino e Dario) e Tirocini (Gea).
 */
abstract class FaiSubitoBase extends GestisciRisorsaBase
{
    protected function tabelle(): array
    {
        return parent::tabelle() + [
            'eventi' => "CREATE TABLE eventi (id INT AUTO_INCREMENT PRIMARY KEY, pagina_id INT, titolo VARCHAR(150) DEFAULT '', luogo VARCHAR(150) DEFAULT '', tipo VARCHAR(20) DEFAULT 'evento', archiviato TINYINT DEFAULT 0, ordine INT DEFAULT 0,
                abilita_presenze TINYINT DEFAULT 1, gestori_utenti_ids VARCHAR(200) DEFAULT '', permessi_gestori_json TEXT NULL, blocca_auto_archivio TINYINT DEFAULT 0)",
            'turni' => "CREATE TABLE turni (id INT AUTO_INCREMENT PRIMARY KEY, evento_id INT, nome_turno VARCHAR(150) NULL, data_turno DATE NULL, orario_inizio TIME NULL, orario_fine TIME NULL, max_posti INT DEFAULT 30,
                abilita_lista_attesa TINYINT DEFAULT 0, min_partecipanti INT NULL, max_partecipanti INT NULL)",
            'prenotazioni' => "CREATE TABLE prenotazioni (id INT AUTO_INCREMENT PRIMARY KEY, turno_id INT, utente_id INT NULL, codice_prenotazione VARCHAR(40) DEFAULT '', stato VARCHAR(30) NULL, presente INT DEFAULT 0, num_posti INT DEFAULT 1,
                nome VARCHAR(80) DEFAULT '', cognome VARCHAR(80) DEFAULT '', email VARCHAR(150) DEFAULT '', matricola VARCHAR(50) NULL, dati_custom_json TEXT NULL, data_prenotazione DATETIME DEFAULT CURRENT_TIMESTAMP,
                data_presenza DATETIME NULL, scuola_codice VARCHAR(20) NULL, convenzione VARCHAR(10) NULL, conv_promemoria INT DEFAULT 0, conv_promemoria_il DATETIME NULL, reminder_inviato TINYINT DEFAULT 0,
                email_post_evento_inviata TINYINT DEFAULT 0, promemoria_elenco_inviato TINYINT DEFAULT 0, conv_avviso_gestori TINYINT DEFAULT 0, attestato_inviato TINYINT DEFAULT 0)",
            'progetti_dettagli' => 'CREATE TABLE progetti_dettagli (evento_id INT PRIMARY KEY, per_scuole TINYINT DEFAULT 1, attestati TINYINT DEFAULT 0, convenzione TINYINT DEFAULT 0, data_inizio DATE NULL, data_fine DATE NULL,
                min_studenti INT NULL, max_studenti INT NULL, referenti_json TEXT NULL, info_extra_json TEXT NULL, moduli_json TEXT NULL)',
            'configurazione_portale' => 'CREATE TABLE configurazione_portale (id INT PRIMARY KEY, logo_path VARCHAR(255) NULL)',
            'uffici' => self::tabellaVera('uffici'),
            'assistenza_conversazioni' => self::tabellaVera('assistenza_conversazioni'),
            'assistenza_messaggi' => self::tabellaVera('assistenza_messaggi'),
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->allineaColonne();
        // i moduli si registrano sul contenitore del padre; poi si rimettono i doppi, che la registrazione avrebbe sostituito
        $finti = [];
        foreach ([\App\Auth\Sessione::class, \App\Auth\Saml\CollegamentoAnagrafe::class, \App\Core\Orologio::class, \App\Core\Sito::class, \App\Core\IndirizzoClient::class] as $classe) {
            $finti[$classe] = $this->c->get($classe);
        }
        foreach (glob(RADICE_SITO . '/src/*/Registrazione.php') ?: [] as $f) {
            ('App\\' . basename(dirname($f)) . '\\Registrazione')::registra($this->c);
        }
        foreach ($finti as $classe => $oggetto) {
            $this->c->istanza($classe, $oggetto);
        }
        $this->c->istanza(\App\Infrastructure\Mail\Mailer::class, $this->mailer);
        $this->c->istanza(DopoEmail::class, new class () implements DopoEmail {
            public function dopo(string $a, string $chiave, string $oggetto, string $link): void
            {
            }
        });
        $this->c->istanza(VerificaFirme::class, new class () implements VerificaFirme {
            public function firmePades(string $pdf): array
            {
                return [];
            }
        });

        $this->db->esegui("INSERT INTO pagine_eventi (id, slug, titolo, tipo_area, gestore_utente_id) VALUES (3, 'openlab', 'OpenLab', '', 2), (4, 'fsl', 'FSL', '', 5)");
        $this->db->esegui("INSERT INTO eventi (id, pagina_id, titolo, archiviato, gestori_utenti_ids) VALUES (10, 3, 'Genetica', 0, ''), (11, 3, 'Stem Day', 0, '6'), (12, 3, 'Vecchia', 1, ''), (40, 4, 'Geologia', 0, '')");
        $this->db->esegui("INSERT INTO turni (id, evento_id, nome_turno, data_turno, orario_inizio, orario_fine, max_posti) VALUES
            (100, 10, 'Turno A', '2027-01-15', '09:00:00', '12:00:00', 30), (110, 11, 'Mattina', '2027-01-20', NULL, NULL, 2), (120, 12, 'Passato', '2026-01-10', NULL, NULL, 30), (400, 40, 'Campo', '2027-02-01', NULL, NULL, 30)");
        $this->db->esegui("INSERT INTO uffici (id, nome, chiave, didacticus, attivo, ambito) VALUES (1, 'Assistenza', 'assistenza', 0, 1, 'dipartimento'), (2, 'Tirocini', NULL, 1, 1, 'dipartimento')");
        $this->db->esegui("INSERT INTO uffici_persone (ufficio_id, email, nominativo) VALUES (1, 'gestore@x.it', 'Gino Gestore'), (1, 'dario@x.it', 'Dario Docente'), (2, 'gea@x.it', 'Gea Aule')");
    }

    protected function iscrizione(int $id, int $turno, string $stato = 'da_approvare', int $posti = 1, ?string $convenzione = null, string $quando = '2026-12-01 10:00:00', string $nome = 'Maria'): void
    {
        $this->db->esegui('INSERT INTO prenotazioni (id, turno_id, codice_prenotazione, stato, num_posti, nome, cognome, email, convenzione, data_prenotazione) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$id, $turno, 'OP-TEST' . $id, $stato, $posti, $nome, 'Verdi', "iscritto$id@x.it", $convenzione, $quando]);
    }

    protected function risorsaDaApprovare(string $codice, string $risorsa = 'Microscopio', string $quando = '2026-12-04 15:30:00', ?string $serie = null, string $inizio = '2026-12-09 10:00:00'): int
    {
        return $this->db->inserisci('INSERT INTO prenotazioni_risorse (risorsa_id, utente_id, nome, cognome, email, inizio, fine, motivo, stato, codice, serie, creata_il) VALUES (?, 4, \'Ugo\', \'Estraneo\', \'ugo@x.it\', ?, ?, \'Analisi dei campioni\', \'da_approvare\', ?, ?, ?)',
            [$this->ris[$risorsa], $inizio, date('Y-m-d H:i:s', strtotime($inizio) + 3600), $codice, $serie, $quando]);
    }

    protected function chat(int $id, string $stato = 'nuova', ?int $ufficio = null, int $operatore = 0, string $testo = 'Non riesco a prenotare il laboratorio', string $da = '2026-12-05 08:00:00'): void
    {
        $this->db->esegui('INSERT INTO assistenza_conversazioni (id, token, canale, nome, email, stato, ufficio_id, operatore_id, operatore_nome, creato_il, ultimo_il, ultimo_da) VALUES (?, ?, \'utente\', \'Luca Neri\', \'luca@x.it\', ?, ?, ?, ?, ?, ?, \'utente\')',
            [$id, str_pad((string) $id, 32, '0', STR_PAD_LEFT), $stato, $ufficio, $operatore ?: null, $operatore ? 'Collega' : '', $da, $da]);
        $this->db->esegui('INSERT INTO assistenza_messaggi (conversazione_id, da, tipo, testo, autore, creato_il) VALUES (?, \'utente\', \'messaggio\', ?, \'Luca Neri\', ?)', [$id, $testo, $da]);
    }
}
