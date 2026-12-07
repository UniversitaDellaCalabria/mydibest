<?php

declare(strict_types=1);

namespace Tests\Integration\Risorse;

use App\Anagrafi\ClientApiAteneo;
use App\Auth\Abilitazioni\ModuliAree;
use App\Auth\Csrf;
use App\Auth\Saml\CollegamentoAnagrafe;
use App\Auth\Sessione;
use App\Core\Container;
use App\Core\Database;
use App\Core\IndirizzoClient;
use App\Core\Orologio;
use App\Core\Sito;
use App\Infrastructure\Mail\Mailer;
use App\Portale\ModuliAreePortale;
use Tests\Doppi\AnagrafiClientApiFinto;
use Tests\Doppi\AuthSessioneInMemoria;
use Tests\Doppi\ClientFinto;
use Tests\Doppi\MailerFinto;
use Tests\Doppi\OrologioFisso;
use Tests\Integration\DatabaseDiProva;

/**
 * Base delle prove del passo R1 (PermessiRisorsa, chiusure a ore, pagina «Gestisci la risorsa»): database di prova con due aree e tre risorse,
 * sei persone (amministratore, gestore dell'area 1, referente di una risorsa, estraneo, gestore dell'area 2, referente verificato di un'altra) e un
 * Container vero (autowiring) con sessione, posta e orologio finti. «Oggi» = 05/12/2026, ore 09:00 (le date delle indisponibilità sono nel 2999:
 * l'elenco «non ancora finite» legge l'orologio vero del database).
 */
abstract class GestisciRisorsaBase extends DatabaseDiProva
{
    protected const AREA1 = 1;
    protected const AREA2 = 2;

    protected Container $c;
    protected AuthSessioneInMemoria $sessione;
    protected MailerFinto $mailer;
    /** @var array<string, int> nome => id risorsa */
    protected array $ris = [];

    protected function tabelle(): array
    {
        return [
            'pagine_eventi' => "CREATE TABLE pagine_eventi (id INT PRIMARY KEY, slug VARCHAR(80), titolo VARCHAR(150) DEFAULT '', colore_primario VARCHAR(20) DEFAULT '#1D4ED8', tipo_area VARCHAR(30) DEFAULT 'calendario',
                gestore_utente_id INT DEFAULT 0, gestori_utenti_ids VARCHAR(200) DEFAULT '', permessi_gestori_json TEXT NULL)",
            'utenti' => "CREATE TABLE utenti (id INT PRIMARY KEY, nome VARCHAR(80) DEFAULT '', cognome VARCHAR(80) DEFAULT '', email VARCHAR(150) DEFAULT '', ruolo_id INT DEFAULT 5, ruoli_secondari VARCHAR(100) DEFAULT '',
                matricola_studente VARCHAR(20) NULL, email_personalizzata TINYINT DEFAULT 0, email_verificata_il DATETIME NULL)",
            'ruoli' => 'CREATE TABLE ruoli (id INT PRIMARY KEY, nome VARCHAR(100))',
            'risorse' => "CREATE TABLE risorse (id INT AUTO_INCREMENT PRIMARY KEY, pagina_id INT NOT NULL, nome VARCHAR(150) NOT NULL DEFAULT '', tipo VARCHAR(20) NOT NULL DEFAULT 'aula', descrizione TEXT NULL,
                luogo VARCHAR(255) DEFAULT '', capienza INT NULL, referente VARCHAR(150) DEFAULT '', email_notifiche VARCHAR(500) DEFAULT '', durata_slot SMALLINT NOT NULL DEFAULT 60, max_slot TINYINT NOT NULL DEFAULT 2,
                anticipo_ore SMALLINT NOT NULL DEFAULT 2, max_giorni SMALLINT NOT NULL DEFAULT 60, accesso VARCHAR(20) NOT NULL DEFAULT 'tutti', approvazione TINYINT NOT NULL DEFAULT 0, ripetizione TINYINT NOT NULL DEFAULT 0,
                chiede_motivo TINYINT NOT NULL DEFAULT 1, attiva TINYINT NOT NULL DEFAULT 1, ordine INT NOT NULL DEFAULT 0, colore VARCHAR(7) NULL, persona_id VARCHAR(80) NULL, ufficio VARCHAR(20) NOT NULL DEFAULT '', campi_json MEDIUMTEXT NULL, diario_attivo TINYINT NOT NULL DEFAULT 0, diario_blocca TINYINT NOT NULL DEFAULT 0, diario_json MEDIUMTEXT NULL, modalita VARCHAR(10) NOT NULL DEFAULT 'orario', chiede_campioni TINYINT NOT NULL DEFAULT 0, ritiro_riconsegna TINYINT NOT NULL DEFAULT 0)",
            'risorse_orari' => 'CREATE TABLE risorse_orari (id INT AUTO_INCREMENT PRIMARY KEY, risorsa_id INT NOT NULL, giorno TINYINT NOT NULL, dalle TIME NOT NULL, alle TIME NOT NULL)',
            'risorse_responsabili' => "CREATE TABLE risorse_responsabili (id INT AUTO_INCREMENT PRIMARY KEY, risorsa_id INT NOT NULL, persona_id VARCHAR(80) NOT NULL, nominativo VARCHAR(200) NOT NULL DEFAULT '', email VARCHAR(150) NOT NULL DEFAULT '', riceve_notifiche TINYINT(1) NOT NULL DEFAULT 1, puo_approvare TINYINT(1) NOT NULL DEFAULT 1, creato_il DATETIME DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uq_risorsa_persona (risorsa_id, persona_id))",
            'risorse_uffici' => self::tabellaVera('risorse_uffici'),
            'uffici_persone' => self::tabellaVera('uffici_persone'),
            'risorse_contatori' => "CREATE TABLE risorse_contatori (id INT AUTO_INCREMENT PRIMARY KEY, risorsa_id INT NOT NULL, nome VARCHAR(100) NOT NULL DEFAULT '', unita VARCHAR(30) DEFAULT '', modalita VARCHAR(10) NOT NULL DEFAULT 'periodo', capacita INT NOT NULL DEFAULT 0, periodo VARCHAR(10) NOT NULL DEFAULT 'giorno', minimo INT NOT NULL DEFAULT 1, massimo INT NULL, obbligatorio TINYINT NOT NULL DEFAULT 1, attivo TINYINT NOT NULL DEFAULT 1, ordine INT NOT NULL DEFAULT 0)",
            'risorse_contatori_usi' => 'CREATE TABLE risorse_contatori_usi (id INT AUTO_INCREMENT PRIMARY KEY, contatore_id INT NOT NULL, prenotazione_id INT NOT NULL, quantita INT NOT NULL DEFAULT 0, data DATE NOT NULL, UNIQUE KEY uq (contatore_id, prenotazione_id))',
            'risorse_diario' => "CREATE TABLE risorse_diario (id INT AUTO_INCREMENT PRIMARY KEY, risorsa_id INT NOT NULL, prenotazione_id INT NOT NULL, data DATE NULL, conducente VARCHAR(200) DEFAULT '', km_iniziali INT NULL, km_finali INT NULL, km_percorsi INT NULL, litri DECIMAL(8,2) NULL, valori_json MEDIUMTEXT NULL, compilato_da VARCHAR(200) DEFAULT '', compilato_il DATETIME DEFAULT CURRENT_TIMESTAMP, modificato_il DATETIME NULL, verificato_da VARCHAR(200) DEFAULT '', verificato_il DATETIME NULL, UNIQUE KEY uq (prenotazione_id))",
            'risorse_diario_tratte' => self::tabellaVera('risorse_diario_tratte'),   // le tratte del diario di bordo (v165)
            'risorse_chiusure' => self::tabellaVera('risorse_chiusure'),
            'risorse_servizi' => self::tabellaVera('risorse_servizi'),   // servizi e analisi dei laboratori (v167)
            'risorse_servizi_scelti' => self::tabellaVera('risorse_servizi_scelti'),
            'prenotazioni_risorse' => "CREATE TABLE prenotazioni_risorse (id INT AUTO_INCREMENT PRIMARY KEY, risorsa_id INT NOT NULL, utente_id INT NULL, nome VARCHAR(100) DEFAULT '', cognome VARCHAR(100) DEFAULT '',
                email VARCHAR(255) DEFAULT '', inizio DATETIME NOT NULL, fine DATETIME NOT NULL, motivo VARCHAR(500) DEFAULT '', stato VARCHAR(20) NOT NULL DEFAULT 'confermata', serie VARCHAR(12) NULL,
                codice VARCHAR(20) NOT NULL, nota_gestore VARCHAR(500) DEFAULT '', promemoria_inviato TINYINT NOT NULL DEFAULT 0, creata_il DATETIME DEFAULT CURRENT_TIMESTAMP, turno_id INT NULL, risposte_json MEDIUMTEXT NULL, co_conducenti_json TEXT NULL, diario_promemoria_il DATETIME NULL, numero_campioni INT NULL, descrizione TEXT NULL, diario_promemoria_n INT NOT NULL DEFAULT 0, UNIQUE KEY uq (codice))",
            'prenotazioni_risorse_messaggi' => self::tabellaVera('prenotazioni_risorse_messaggi'),   // cronologia e messaggi delle prenotazioni (v168, R10)
            'abilitazioni_ambito' => self::tabellaVera('abilitazioni_ambito'),
            'richieste_risorse' => self::tabellaVera('richieste_risorse'),   // «Gestisci la risorsa» e il calendario leggono le richieste dei laboratori a campioni (R4b)
            'log_attivita' => 'CREATE TABLE log_attivita (id INT AUTO_INCREMENT PRIMARY KEY, utente_id INT DEFAULT NULL, azione VARCHAR(255) NOT NULL, dettagli_json TEXT DEFAULT NULL, indirizzo_ip VARCHAR(45) DEFAULT NULL, data_ora DATETIME DEFAULT CURRENT_TIMESTAMP)',
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->esegui("INSERT INTO pagine_eventi (id, slug, titolo, gestore_utente_id) VALUES (1, 'laboratori', 'Laboratori', 2), (2, 'aule', 'Aule', 5)");
        $this->db->esegui("INSERT INTO ruoli (id, nome) VALUES (1, 'Super Amministratore'), (2, 'Gestore'), (5, 'Ospite')");
        $this->db->esegui("INSERT INTO utenti (id, nome, cognome, email, ruolo_id, ruoli_secondari) VALUES
            (1, 'Ada', 'Admin', 'admin@x.it', 1, ''), (2, 'Gino', 'Gestore', 'gestore@x.it', 2, ''), (3, 'Rita', 'Referente', 'rita@x.it', 5, ''),
            (4, 'Ugo', 'Estraneo', 'ugo@x.it', 5, ''), (5, 'Gea', 'GestoreAule', 'gea@x.it', 2, ''), (6, 'Dario', 'Docente', 'dario@x.it', 5, '')");
        // Microscopio e Laser sono dell'area 1 (gestore: Gino); Aula magna è dell'area 2 (gestore: Gea). Rita è referente del Microscopio.
        $this->ris['Microscopio'] = $this->risorsa(self::AREA1, 'Microscopio', 'laboratorio');
        $this->ris['Laser'] = $this->risorsa(self::AREA1, 'Laser', 'laboratorio');
        $this->ris['Aula magna'] = $this->risorsa(self::AREA2, 'Aula magna', 'aula');
        $this->db->esegui("INSERT INTO risorse_responsabili (risorsa_id, persona_id, nominativo, email, puo_approvare) VALUES (?, 'P-RITA', 'Rita Referente', 'rita@x.it', 0)", [$this->ris['Microscopio']]);

        $this->sessione = new AuthSessioneInMemoria();
        $this->mailer = new MailerFinto();
        $c = new Container();
        $c->istanza(Container::class, $c);
        $c->istanza(Database::class, $this->db);
        $c->istanza(Sessione::class, $this->sessione);
        $c->istanza(CollegamentoAnagrafe::class, new class implements CollegamentoAnagrafe {
            public function collega(int $utenteId, string $emailSso): ?string
            {
                return null;   // chi arriva ha già la sessione: l'accesso con l'SSO non parte mai
            }
        });
        $c->istanza(ClientApiAteneo::class, new AnagrafiClientApiFinto());   // ServizioPersone lo chiede, ma queste prove non leggono l'anagrafe
        $c->istanza(ModuliAree::class, new ModuliAreePortale());
        $c->istanza(Orologio::class, new OrologioFisso('2026-12-05 09:00:00'));
        $c->istanza(IndirizzoClient::class, new ClientFinto());
        $c->istanza(Sito::class, new Sito(dirname(__DIR__, 3), 'https://portale.test/eventi'));
        $c->istanza(Mailer::class, $this->mailer);
        $this->c = $c;
    }

    /** Crea una risorsa con orari lun-ven 09:00-13:00 e 14:00-18:00, slot da 60 minuti. */
    protected function risorsa(int $area, string $nome, string $tipo): int
    {
        $id = $this->db->inserisci('INSERT INTO risorse (pagina_id, nome, tipo, durata_slot, max_slot, anticipo_ore, max_giorni, luogo) VALUES (?, ?, ?, 60, 4, 0, 400, ?)', [$area, $nome, $tipo, 'Cubo 4B']);
        foreach ([1, 2, 3, 4, 5] as $g) {
            $this->db->esegui("INSERT INTO risorse_orari (risorsa_id, giorno, dalle, alle) VALUES (?, ?, '09:00:00', '13:00:00'), (?, ?, '14:00:00', '18:00:00')", [$id, $g, $id, $g]);
        }

        return $id;
    }

    /** @return array<string, mixed> */
    protected function utente(int $id): array
    {
        return $this->db->riga('SELECT * FROM utenti WHERE id = ?', [$id]) ?? [];
    }

    /** @return array<string, string|null> */
    protected function riga(string $nome): array
    {
        return $this->c->get(\App\Risorse\RisorsaRepository::class)->perId($this->ris[$nome]) ?? [];
    }

    protected function csrf(): Csrf
    {
        return $this->c->get(Csrf::class);
    }
}
