<?php

declare(strict_types=1);

namespace Tests\Integration\Risorse;

use App\Anagrafi\PersonaRepository;
use App\Core\Sito;
use App\Eventi\AreaRepository;
use App\Infrastructure\Storage\Upload;
use App\Risorse\AllegatiRichieste;
use App\Risorse\DiarioBordoRepository;
use App\Risorse\LibreBooking\ImportaLibreBooking;
use App\Risorse\LibreBooking\Rapporto;
use App\Risorse\ResponsabileRisorsaRepository;
use App\Risorse\RichiestaRisorsaRepository;
use App\Risorse\RisorsaRepository;
use Tests\Doppi\OrologioFisso;
use Tests\Integration\DatabaseDiProva;

/**
 * Passo R6: l'importazione da LibreBooking, provata con un database di LibreBooking FINTO (eventi_prova_lb, creato qui, con persone inventate: nessun dato vero).
 * «Adesso» = domenica 06/12/2026, ore 09:00 (ora d'Italia). Il calendario finto ha 4 calendari (laboratori a ore, a campioni, aule, auto) e persone di tutti i tipi:
 * con account di Ateneo, senza account, con un'email scritta a mano e mai verificata, un utente sparito.
 * Le date di LibreBooking sono in UTC: il 14/12 alle 09:00 UTC è alle 10:00 d'Italia.
 */
final class ImportaLibreBookingTest extends DatabaseDiProva
{
    private const LB = 'eventi_prova_lb';

    private string $radice = '';

    protected function tabelle(): array
    {
        return [
            'pagine_eventi' => "CREATE TABLE pagine_eventi (id INT AUTO_INCREMENT PRIMARY KEY, titolo VARCHAR(150) DEFAULT '', slug VARCHAR(80) DEFAULT '', sottotitolo VARCHAR(255) DEFAULT '', colore_primario VARCHAR(20) DEFAULT '',
                colore_secondario VARCHAR(20) DEFAULT '', larghezza_contenitore VARCHAR(20) DEFAULT '', layout_template VARCHAR(20) DEFAULT '', num_colonne INT DEFAULT 2, spazio_card INT DEFAULT 30, mostra_sidebar TINYINT DEFAULT 1,
                chiedi_matricola TINYINT DEFAULT 0, visibile TINYINT DEFAULT 0, mostra_in_home TINYINT DEFAULT 0, limite_iscrizioni VARCHAR(20) DEFAULT 'nessuno', sidebar_titolo VARCHAR(150) DEFAULT '', hero_descrizione TEXT NULL,
                tipo_area VARCHAR(30) DEFAULT 'eventi', gestore_utente_id INT DEFAULT 0, gestori_utenti_ids VARCHAR(200) DEFAULT '', permessi_gestori_json TEXT NULL)",
            'menu_voci' => "CREATE TABLE menu_voci (id INT AUTO_INCREMENT PRIMARY KEY, genitore_id INT DEFAULT 0, etichetta VARCHAR(150) DEFAULT '', url VARCHAR(255) DEFAULT '', ordine INT DEFAULT 0, apri_nuova_scheda TINYINT DEFAULT 0,
                ruolo_visibilita_id INT DEFAULT 0, visibile TINYINT DEFAULT 1)",
            'utenti' => "CREATE TABLE utenti (id INT PRIMARY KEY, nome VARCHAR(80) DEFAULT '', cognome VARCHAR(80) DEFAULT '', email VARCHAR(150) DEFAULT '', ruolo_id INT DEFAULT 5, ruoli_secondari VARCHAR(100) DEFAULT '',
                matricola_studente VARCHAR(20) NULL, email_personalizzata TINYINT DEFAULT 0, email_verificata_il DATETIME NULL)",
            'personale_ateneo' => self::tabellaVera('personale_ateneo'),
            'risorse' => self::tabellaVera('risorse'),
            'risorse_orari' => self::tabellaVera('risorse_orari'),
            'risorse_responsabili' => self::tabellaVera('risorse_responsabili'),
            'risorse_chiusure' => self::tabellaVera('risorse_chiusure'),
            'risorse_diario' => self::tabellaVera('risorse_diario'),
            'risorse_diario_tratte' => self::tabellaVera('risorse_diario_tratte'),
            'prenotazioni_risorse' => self::tabellaVera('prenotazioni_risorse'),
            'richieste_risorse' => self::tabellaVera('richieste_risorse'),
            'richieste_risorse_messaggi' => self::tabellaVera('richieste_risorse_messaggi'),
            'librebooking_corrispondenze' => self::tabellaVera('librebooking_corrispondenze'),
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->allineaColonne();
        $this->radice = sys_get_temp_dir() . '/prova_lb_' . bin2hex(random_bytes(4));
        mkdir($this->radice);
        // le persone del portale: Ugo (email di Ateneo), Dario (email scritta a mano, mai verificata); in anagrafe c'è Rita (referente dei laboratori)
        $this->db->esegui("INSERT INTO utenti (id, nome, cognome, email, email_personalizzata, email_verificata_il) VALUES (4, 'Ugo', 'Estraneo', 'ugo@x.it', 0, NULL), (6, 'Dario', 'Docente', 'dario@x.it', 1, NULL)");
        $this->db->esegui("INSERT INTO personale_ateneo (id, nome, cognome, email, attivo, gruppo) VALUES ('rita', 'Rita', 'Referente', 'rita@x.it', 1, 'docenti')");
        $this->costruisciLibreBookingFinto();
    }

    protected function tearDown(): void
    {
        self::$conn?->query('DROP DATABASE IF EXISTS `' . self::LB . '`');
        @rmdir($this->radice);
    }

    /** @param array<string, mixed> $opzioni */
    private function importa(array $opzioni = []): Rapporto
    {
        $db = $this->db;
        $sito = new Sito($this->radice, 'https://portale.test/eventi');
        $importa = new ImportaLibreBooking(
            $db,
            new OrologioFisso('2026-12-06 09:00:00+01:00'),
            new AreaRepository($db),
            new RisorsaRepository($db),
            new ResponsabileRisorsaRepository($db),
            new PersonaRepository($db),
            new DiarioBordoRepository($db),
            new RichiestaRisorsaRepository($db),
            new AllegatiRichieste(new Upload(), $sito, false),
            $this->radice
        );

        return $importa->importa($opzioni + ['db' => self::LB, 'esegui' => false, 'anonimo' => true]);
    }

    private function conta(string $tabella): int
    {
        return (int) $this->db->valore("SELECT COUNT(*) FROM `$tabella`");
    }

    public function testLaProvaASeccoFaTuttoENonScriveNiente(): void
    {
        $r = $this->importa();

        foreach (['pagine_eventi', 'menu_voci', 'risorse', 'risorse_orari', 'risorse_responsabili', 'risorse_chiusure', 'risorse_diario', 'risorse_diario_tratte', 'prenotazioni_risorse', 'richieste_risorse', 'richieste_risorse_messaggi', 'librebooking_corrispondenze'] as $t) {
            self::assertSame(0, $this->conta($t), "prova a secco: la tabella $t deve restare vuota");
        }
        // ma i numeri sono quelli veri
        self::assertSame(4, $r->numero('aree create'));
        self::assertSame(6, $r->numero('risorse create'));
        self::assertSame(5, $r->numero('prenotazioni importate'));
        self::assertSame(5, $r->numero('prenotazioni dei mezzi importate'));
        self::assertSame(2, $r->numero('richieste importate'));
        self::assertSame(1, $r->numero('indisponibilità importate'));
        self::assertStringContainsString('PROVA A SECCO', $r->testo());
    }

    public function testEsecuzioneCreaAreeRisorseReferentiCampiPrenotazioniRichiesteETratte(): void
    {
        $r = $this->importa(['esegui' => true]);

        // aree: create nascoste, di tipo «calendario», con la voce di menu nascosta
        self::assertSame(4, $this->conta('pagine_eventi'));
        $aree = $this->db->grezza("SELECT titolo, slug, visibile, tipo_area FROM pagine_eventi ORDER BY id")->fetch_all(MYSQLI_ASSOC);
        self::assertSame(['Laboratori a ore', 'Laboratori a campioni', 'Aule', 'Parco auto'], array_column($aree, 'titolo'));
        self::assertSame(['laboratori_a_ore', 'laboratori_a_campioni', 'aule', 'parco_auto'], array_column($aree, 'slug'));
        self::assertSame([0, 0, 0, 0], array_map('intval', array_column($aree, 'visibile')));
        self::assertSame(['calendario', 'calendario', 'calendario', 'calendario'], array_column($aree, 'tipo_area'));
        self::assertSame(4, (int) $this->db->valore('SELECT COUNT(*) FROM menu_voci WHERE visibile = 0'));

        // risorse
        self::assertSame(6, $this->conta('risorse'));
        $micro = $this->db->riga("SELECT * FROM risorse WHERE nome = 'Microscopio'");
        self::assertNotNull($micro);
        self::assertSame('orario', $micro['modalita']);
        self::assertSame('personale', $micro['accesso'], 'il gruppo «Dipendenti» di LibreBooking: prenotano docenti e personale');
        self::assertSame('1', (string) $micro['approvazione']);
        self::assertSame('#AABBCC', $micro['colore']);
        self::assertSame('lab@x.it', $micro['email_notifiche']);
        self::assertSame('Cubo 4B', $micro['luogo']);
        self::assertSame(7, (int) $this->db->valore('SELECT COUNT(DISTINCT giorno) FROM risorse_orari WHERE risorsa_id = ?', [$micro['id']]), 'gli orari dal layout, tutti i giorni');
        self::assertSame('08:00:00', $this->db->valore('SELECT MIN(dalle) FROM risorse_orari WHERE risorsa_id = ?', [$micro['id']]));
        self::assertSame('19:00:00', $this->db->valore('SELECT MAX(alle) FROM risorse_orari WHERE risorsa_id = ?', [$micro['id']]));
        self::assertSame('0', (string) $this->db->valore("SELECT attiva FROM risorse WHERE nome = 'Laser'"), 'non prenotabile in LibreBooking = non attiva');

        // referenti: Rita è in anagrafe; l'altro membro no (va nel rapporto, senza nome)
        self::assertSame(1, $this->conta('risorse_responsabili'));
        self::assertSame('rita', $this->db->valore('SELECT persona_id FROM risorse_responsabili WHERE risorsa_id = ?', [$micro['id']]));
        self::assertSame('Rita Referente', trim((string) $micro['referente']), 'il primo referente è anche il nome mostrato');
        self::assertSame(1, $r->nPersone('referenti non in anagrafe'));
        self::assertSame(5, $r->numero('risorse senza referenti'));

        // campi del modulo: «Numero di Cellulare» sì; quelli del diario no; la nota degli amministratori nemmeno
        $campi = json_decode((string) $this->db->valore("SELECT campi_json FROM risorse WHERE nome = 'Microscopio'"), true);
        self::assertSame(['Numero di Cellulare'], array_column($campi, 'etichetta'));
        $campiAuto = json_decode((string) $this->db->valore("SELECT campi_json FROM risorse WHERE nome = 'Doblò'"), true);
        self::assertSame(['Numero di Cellulare'], array_column($campiAuto, 'etichetta'));
        self::assertSame(1, (int) $this->db->valore("SELECT diario_attivo FROM risorse WHERE nome = 'Doblò'"));
        self::assertSame('periodo', $this->db->valore("SELECT modalita FROM risorse WHERE nome = 'Doblò'"));

        // prenotazioni: le non finite, non le cancellate, non le passate dei laboratori
        self::assertSame(10, $this->conta('prenotazioni_risorse'));
        $p1 = $this->db->riga("SELECT * FROM prenotazioni_risorse WHERE codice LIKE 'RS-%' AND motivo LIKE 'Prova%' ORDER BY inizio LIMIT 1");
        self::assertNotNull($p1);
        self::assertSame("Prova 'uno'", $p1['motivo'], 'le entità HTML diventano testo');
        self::assertSame('2026-12-14 10:00:00', $p1['inizio'], 'UTC → ora d\'Italia');
        self::assertSame('2026-12-14 12:00:00', $p1['fine']);
        self::assertSame('confermata', $p1['stato']);
        self::assertSame('4', (string) $p1['utente_id'], 'abbinato per email all\'account di Ateneo');
        self::assertStringContainsString('"valore":"333"', (string) $p1['risposte_json']);
        $attesa = $this->db->riga("SELECT * FROM prenotazioni_risorse WHERE stato = 'da_approvare'");
        self::assertNotNull($attesa);
        self::assertNull($attesa['utente_id'], 'senza account: resta nome, cognome ed email');
        self::assertSame('esterno@x.it', $attesa['email']);
        self::assertSame('Eva', $attesa['nome']);
        self::assertSame(0, (int) $this->db->valore("SELECT COUNT(*) FROM prenotazioni_risorse WHERE motivo LIKE '%cancellata%' OR motivo LIKE '%vecchia%'"));
        self::assertSame(1, $r->nPersone('email con account non verificato (nessun abbinamento)'), 'l\'email scritta a mano e mai verificata non basta per abbinare l\'account');
        self::assertSame(1, (int) $this->db->valore("SELECT COUNT(*) FROM prenotazioni_risorse WHERE email = 'dario@x.it' AND utente_id IS NULL"));
        self::assertNotEmpty($r->problemi()['Prenotazioni senza chi le ha fatte'] ?? [], 'l\'utente sparito di LibreBooking va nel rapporto');
        self::assertSame(1, $r->numero('partecipanti e invitati di LibreBooking non importati'));
        self::assertSame(2, $r->numero('prenotazioni che si accavallano con altre'), 'le due del microscopio alla stessa ora si importano tutte e due');
        self::assertSame(1, $r->numero('prenotazioni fuori dagli orari della risorsa'));

        // indisponibilità: tre giorni interi
        $c = $this->db->riga('SELECT dal, al, dalle, alle, creata_da FROM risorse_chiusure');
        self::assertSame(['2026-12-20', '2026-12-22', null, null, 'PrenotaDiBEST'], array_values((array) $c));

        // richieste dei laboratori a campioni
        self::assertSame(2, $this->conta('richieste_risorse'));
        $inCarico = $this->db->riga("SELECT * FROM richieste_risorse WHERE stato = 'presa_in_carico'");
        self::assertNotNull($inCarico);
        self::assertSame('2026-12-18', substr((string) $inCarico['consegna_stimata'], 0, 10), 'consegna alla data di fine');
        self::assertSame(1, (int) $this->db->valore("SELECT COUNT(*) FROM richieste_risorse WHERE stato = 'inviata'"));
        self::assertSame(2, $this->conta('richieste_risorse_messaggi'));
        self::assertSame(1, $r->numero('allegati non copiati (manca --file-lb)'));

        // auto: check-in/out, diario con una tratta, testata con le segnalazioni
        $viaggio = $this->db->riga("SELECT * FROM prenotazioni_risorse WHERE ritirata_il IS NOT NULL");
        self::assertNotNull($viaggio);
        self::assertSame('2026-11-20 09:00:00', $viaggio['inizio']);
        self::assertSame('2026-11-20 09:30:00', $viaggio['ritirata_il']);
        self::assertNotNull($viaggio['riconsegnata_il']);
        self::assertSame(1, (int) $viaggio['promemoria_inviato'], 'finito prima di adesso: nessun promemoria dal cron');
        $tratta = $this->db->riga('SELECT * FROM risorse_diario_tratte WHERE prenotazione_id = ?', [$viaggio['id']]);
        self::assertNotNull($tratta);
        self::assertSame('2026-11-20', $tratta['data']);
        self::assertSame('Mario Rossi', $tratta['conducente']);
        self::assertSame('Rende', $tratta['partenza_luogo']);
        self::assertSame('Roma', $tratta['arrivo_luogo']);
        self::assertSame('08:30:00', $tratta['partenza_ora']);
        self::assertSame(100000, (int) $tratta['km_iniziali']);
        self::assertSame(100250, (int) $tratta['km_finali']);
        self::assertSame('40.50', (string) $tratta['litri']);
        self::assertSame('PrenotaDiBEST', $tratta['inserita_da']);
        self::assertStringContainsString('Tutto bene', (string) $this->db->valore('SELECT valori_json FROM risorse_diario WHERE prenotazione_id = ?', [$viaggio['id']]));
        // km finali minori degli iniziali: i km restano nelle note, non si inventa niente
        $strana = $this->db->riga("SELECT t.* FROM risorse_diario_tratte t JOIN prenotazioni_risorse p ON p.id = t.prenotazione_id WHERE p.inizio >= '2026-12-20'");
        self::assertNotNull($strana);
        self::assertNull($strana['km_iniziali']);
        self::assertStringContainsString('minori degli iniziali', (string) $strana['note']);
        self::assertSame(2, $this->conta('risorse_diario_tratte'));
        self::assertSame(1, $r->numero('tratte con km finali minori degli iniziali (km nelle note)'));
        // mezzo finito da poco e mai riconsegnato: nessuna email «da riconsegnare» (avviso già dato)
        self::assertSame('2099-12-31', substr((string) $this->db->valore("SELECT riconsegna_avviso_il FROM prenotazioni_risorse WHERE inizio = '2026-12-04 09:00:00'"), 0, 10));
        // risorsa aggiuntiva della stessa prenotazione: una prenotazione per ogni risorsa
        self::assertSame(2, (int) $this->db->valore("SELECT COUNT(*) FROM prenotazioni_risorse WHERE inizio = '2026-12-28 09:00:00'"));
        self::assertSame(1, $r->numero('prenotazioni su una risorsa aggiuntiva (una per risorsa)'));

        // corrispondenze: 4 calendari + 6 risorse + 10 prenotazioni + 2 richieste
        self::assertSame(22, $this->conta('librebooking_corrispondenze'));
    }

    public function testLaSecondaEsecuzioneNonDuplicaNiente(): void
    {
        $this->importa(['esegui' => true]);
        $prima = [];
        foreach (['pagine_eventi', 'menu_voci', 'risorse', 'risorse_orari', 'risorse_responsabili', 'risorse_chiusure', 'risorse_diario_tratte', 'prenotazioni_risorse', 'richieste_risorse', 'richieste_risorse_messaggi', 'librebooking_corrispondenze'] as $t) {
            $prima[$t] = $this->conta($t);
        }

        $r = $this->importa(['esegui' => true]);
        foreach ($prima as $t => $n) {
            self::assertSame($n, $this->conta($t), "seconda esecuzione: la tabella $t non deve crescere");
        }
        self::assertSame(4, $r->numero('aree riusate'));
        self::assertSame(0, $r->numero('aree create'));
        self::assertSame(6, $r->numero('risorse già importate'));
        self::assertSame(10, $r->numero('prenotazioni già importate'));
        self::assertSame(2, $r->numero('richieste già importate'));
        self::assertSame(0, $r->numero('prenotazioni importate') + $r->numero('prenotazioni dei mezzi importate') + $r->numero('richieste importate'));

        // una prenotazione nuova arrivata nel frattempo: si importa solo quella
        $this->lb("INSERT INTO {lb}.reservation_series (series_id, title, description, status_id, date_created, owner_id, repeat_type) VALUES (90, 'Nuova', '', 1, '2026-12-06 08:00:00', 3, 'none')");
        $this->lb("INSERT INTO {lb}.reservation_instances (reservation_instance_id, series_id, start_date, end_date) VALUES (900, 90, '2026-12-16 09:00:00', '2026-12-16 10:00:00')");
        $this->lb('INSERT INTO {lb}.reservation_resources (series_id, resource_id, resource_level_id) VALUES (90, 71, 1)');
        $r = $this->importa(['esegui' => true]);
        self::assertSame(1, $r->numero('prenotazioni importate'));
        self::assertSame($prima['prenotazioni_risorse'] + 1, $this->conta('prenotazioni_risorse'));
    }

    public function testUnCalendarioMancanteVaNelRapportoEGliAltriSiImportano(): void
    {
        $this->lb('DELETE FROM {lb}.schedules WHERE schedule_id = 7');

        $r = $this->importa(['esegui' => true]);

        self::assertSame(3, $this->conta('pagine_eventi'));
        self::assertSame(0, (int) $this->db->valore("SELECT COUNT(*) FROM pagine_eventi WHERE titolo = 'Aule'"));
        self::assertNotEmpty($r->problemi()['Calendario mancante'] ?? []);
    }

    public function testIlRapportoAnonimoNonContieneNomiNeEmail(): void
    {
        $testo = $this->importa()->testo();

        foreach (['rita@x.it', 'ugo@x.it', 'esterno@x.it', 'dario@x.it', 'sconosciuto@x.it', 'Rita', 'Ugo', 'Eva', 'Mario Rossi'] as $dato) {
            self::assertStringNotContainsString($dato, $testo, "il rapporto anonimo non deve contenere: $dato");
        }
        self::assertStringContainsString('== Numeri ==', $testo);
    }

    public function testIlNomeDelDatabaseDiLibreBookingSiControlla(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->importa(['db' => 'prenotazioni; DROP TABLE utenti']);
    }

    public function testSeLibreBookingNonSiLeggeSiFermaConUnMessaggioChiaro(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('GRANT SELECT');
        $this->importa(['db' => 'database_che_non_esiste']);
    }

    // ───────────────────────────── Il database di LibreBooking finto ─────────────────────────────

    private function lb(string $sql): void
    {
        $sql = str_replace('{lb}', '`' . self::LB . '`', $sql);
        self::assertTrue(self::$conn->query($sql) !== false, 'LibreBooking finto: ' . self::$conn->error . ' — ' . $sql);
    }

    private function costruisciLibreBookingFinto(): void
    {
        $n = self::LB;
        self::$conn->query("DROP DATABASE IF EXISTS `$n`");
        self::$conn->query("CREATE DATABASE `$n` CHARACTER SET utf8mb4");
        $t = [
            'schedules' => 'schedule_id INT PRIMARY KEY, layout_id INT, admin_group_id INT NULL',
            'time_blocks' => 'id INT AUTO_INCREMENT PRIMARY KEY, layout_id INT, day_of_week INT NULL, availability_code INT, start_time TIME, end_time TIME',
            'resources' => 'resource_id INT PRIMARY KEY, name VARCHAR(255), schedule_id INT, description TEXT NULL, location VARCHAR(255) NULL, color VARCHAR(10) NULL, contact_info VARCHAR(255) NULL,
                status_id INT DEFAULT 1, requires_approval INT DEFAULT 0, min_notice_time_add INT NULL, max_notice_time INT NULL, max_participants INT NULL, sort_order INT NULL, admin_group_id INT NULL, resource_type_id INT NULL',
            '`groups`' => 'group_id INT PRIMARY KEY, name VARCHAR(100)',
            'group_resource_permissions' => 'group_id INT, resource_id INT',
            'user_resource_permissions' => 'user_id INT, resource_id INT',
            'users' => 'user_id INT PRIMARY KEY, fname VARCHAR(100), lname VARCHAR(100), email VARCHAR(150), status_id INT DEFAULT 1',
            'user_groups' => 'user_id INT, group_id INT',
            'custom_attributes' => 'custom_attribute_id INT PRIMARY KEY, display_label VARCHAR(255), display_type INT, attribute_category INT DEFAULT 1, secondary_category INT NULL, secondary_entity_ids VARCHAR(255) NULL,
                possible_values TEXT NULL, is_required INT DEFAULT 0, admin_only INT DEFAULT 0, sort_order INT NULL',
            'custom_attribute_values' => 'custom_attribute_id INT, attribute_category INT, entity_id INT, attribute_value TEXT',
            'blackout_series' => 'blackout_series_id INT PRIMARY KEY, title VARCHAR(255) NULL',
            'blackout_instances' => 'blackout_instance_id INT PRIMARY KEY, blackout_series_id INT, start_date DATETIME, end_date DATETIME',
            'blackout_series_resources' => 'blackout_series_id INT, resource_id INT',
            'reservation_series' => 'series_id INT PRIMARY KEY, title VARCHAR(255) NULL, description TEXT NULL, status_id INT DEFAULT 1, date_created DATETIME NULL, owner_id INT, repeat_type VARCHAR(20) NULL',
            'reservation_instances' => 'reservation_instance_id INT PRIMARY KEY, series_id INT, start_date DATETIME, end_date DATETIME, checkin_date DATETIME NULL, checkout_date DATETIME NULL, previous_end_date DATETIME NULL',
            'reservation_resources' => 'series_id INT, resource_id INT, resource_level_id INT DEFAULT 1',
            'reservation_users' => 'reservation_instance_id INT, user_id INT, reservation_user_level INT',
            'reservation_files' => 'file_id INT PRIMARY KEY, series_id INT, file_name VARCHAR(255), file_extension VARCHAR(10)',
        ];
        foreach ($t as $nome => $colonne) {
            $this->lb("CREATE TABLE `$n`.$nome ($colonne)");
        }
        $righe = [
            // calendari: 5 laboratori a ore, 4 laboratori a campioni, 7 aule, 3 auto (il 6 e l'8 non si importano)
            "INSERT INTO {lb}.schedules VALUES (5, 50, 10), (4, 40, NULL), (7, 70, NULL), (3, 30, NULL), (6, 60, NULL)",
            // layout dei laboratori a ore: tutti i giorni 08–19, il resto non prenotabile
            "INSERT INTO {lb}.time_blocks (layout_id, day_of_week, availability_code, start_time, end_time) VALUES (50, NULL, 2, '00:00:00', '08:00:00'), (50, NULL, 1, '08:00:00', '19:00:00'), (50, NULL, 2, '19:00:00', '00:00:00'), (70, NULL, 1, '08:00:00', '20:00:00')",
            "INSERT INTO {lb}.resources (resource_id, name, schedule_id, description, location, color, contact_info, status_id, requires_approval, max_participants, admin_group_id, resource_type_id) VALUES
                (51, 'Microscopio', 5, 'Un microscopio&#039;', 'Cubo 4B', '#aabbcc', 'lab@x.it', 1, 1, 4, 10, 2),
                (52, 'Laser', 5, '', 'Cubo 4B', NULL, '', 2, 0, NULL, NULL, 2),
                (41, 'Analisi campioni', 4, 'Analisi', '', NULL, '', 1, 1, NULL, NULL, 3),
                (71, 'Aula 1', 7, '', 'Cubo 5', NULL, '', 1, 0, 80, NULL, 4),
                (31, 'Doblò', 3, '', '', NULL, '', 1, 0, NULL, NULL, 9),
                (32, 'Panda', 3, '', '', NULL, '', 1, 0, NULL, NULL, 9)",
            "INSERT INTO {lb}.`groups` VALUES (10, 'Amministratori laboratori'), (20, 'Dipendenti'), (30, 'Administrators')",
            "INSERT INTO {lb}.group_resource_permissions VALUES (20, 51)",
            "INSERT INTO {lb}.users VALUES (1, 'Rita', 'Referente', 'rita@x.it', 1), (2, 'Sandro', 'Sconosciuto', 'sconosciuto@x.it', 1), (3, 'Ugo', 'Estraneo', 'ugo@x.it', 1),
                (4, 'Eva', 'Esterna', 'esterno@x.it', 1), (5, 'Dario', 'Docente', 'dario@x.it', 1)",
            "INSERT INTO {lb}.user_groups VALUES (1, 10), (2, 10), (1, 30)",
            // attributi: il cellulare vale per tutti; quelli del diario solo per il tipo di risorsa 9 (le auto); la nota degli amministratori per tutte
            "INSERT INTO {lb}.custom_attributes (custom_attribute_id, display_label, display_type, secondary_category, secondary_entity_ids, is_required, sort_order) VALUES
                (4, 'Numero di Cellulare', 1, NULL, NULL, 1, 1),
                (30, 'DIARO DI BORDO - DA COMPILARE DURANTE LA MISSIONE', 4, 5, '9', 0, 2),
                (17, 'Data', 2, 5, '9', 0, 3), (18, 'Nome e Cognome Conducente', 2, 5, '9', 0, 4), (26, 'Luogo di partenza', 2, 5, '9', 0, 5), (28, 'Luogo di arrivo', 2, 5, '9', 0, 6),
                (21, 'Ora Partenza', 2, 5, '9', 0, 7), (22, 'Ora Arrivo', 2, 5, '9', 0, 8), (23, 'KM iniziali - Da contachilometri', 2, 5, '9', 0, 9), (29, 'Km Finali - Da contachilometri', 2, 5, '9', 0, 10),
                (25, 'Rifornimento Carburante - in litri', 2, 5, '9', 0, 11), (32, 'Segnalazioni e/o osservazioni', 2, 5, '9', 0, 12),
                (33, 'Eventuali note da parte degli amministratori', 2, NULL, NULL, 0, 13)",
            // indisponibilità: dalle 00:00 del 20/12 alle 00:00 del 23/12 (ora d'Italia) = tre giorni interi
            "INSERT INTO {lb}.blackout_series VALUES (1, 'Manutenzione')",
            "INSERT INTO {lb}.blackout_instances VALUES (1, 1, '2026-12-19 23:00:00', '2026-12-22 23:00:00'), (2, 1, '2026-11-01 08:00:00', '2026-11-02 08:00:00')",
            "INSERT INTO {lb}.blackout_series_resources VALUES (1, 51)",
        ];
        foreach ($righe as $sql) {
            $this->lb($sql);
        }
        // prenotazioni: (serie, titolo, stato, proprietario, risorsa, inizio UTC, fine UTC)
        $prenotazioni = [
            [1, 'Prova &#039;uno&#039;', 1, 3, 51, '2026-12-14 09:00:00', '2026-12-14 11:00:00'],       // lab a ore: 10–12 d'Italia
            [2, 'Seconda che si accavalla', 3, 4, 51, '2026-12-14 10:00:00', '2026-12-14 12:00:00'],   // in attesa, senza account, si accavalla
            [3, 'Passata vecchia', 1, 3, 51, '2026-12-01 09:00:00', '2026-12-01 11:00:00'],            // già finita: non si importa
            [4, 'Cancellata', 2, 3, 51, '2026-12-17 09:00:00', '2026-12-17 11:00:00'],                  // cancellata: non si importa
            [5, 'Fuori orario', 1, 3, 52, '2026-12-15 20:00:00', '2026-12-15 21:00:00'],               // 21–22 d'Italia: fuori dagli orari
            [6, 'Richiesta approvata', 1, 3, 41, '2026-12-14 09:00:00', '2026-12-18 09:00:00'],        // laboratori a campioni
            [7, 'Richiesta in attesa', 3, 4, 41, '2026-12-14 09:00:00', '2026-12-19 09:00:00'],
            [8, 'Aula con account non verificato', 1, 5, 71, '2026-12-16 09:00:00', '2026-12-16 10:00:00'],
            [9, 'Aula di un utente sparito', 1, 99, 71, '2026-12-17 09:00:00', '2026-12-17 10:00:00'],
            [10, 'Auto con diario', 1, 4, 31, '2026-11-20 08:00:00', '2026-11-21 17:00:00'],             // finita, con check-in e check-out
            [11, 'Auto finita senza check-out', 1, 4, 31, '2026-12-04 08:00:00', '2026-12-05 17:00:00'],
            [12, 'Auto futura con km strani', 1, 4, 31, '2026-12-20 08:00:00', '2026-12-21 17:00:00'],
            [13, 'Auto di due anni fa', 1, 4, 31, '2024-06-01 08:00:00', '2024-06-02 17:00:00'],         // prima dello storico: non si importa
            [14, 'Auto con risorsa aggiuntiva', 1, 4, 31, '2026-12-28 08:00:00', '2026-12-29 17:00:00'],
        ];
        foreach ($prenotazioni as [$serie, $titolo, $stato, $utente, $risorsa, $inizio, $fine]) {
            $this->lb("INSERT INTO `$n`.reservation_series VALUES ($serie, '" . self::$conn->real_escape_string($titolo) . "', '', $stato, '2026-11-01 10:00:00', $utente, 'none')");
            $this->lb("INSERT INTO `$n`.reservation_instances (reservation_instance_id, series_id, start_date, end_date) VALUES (" . ($serie * 10) . ", $serie, '$inizio', '$fine')");
            $this->lb("INSERT INTO `$n`.reservation_resources VALUES ($serie, $risorsa, 1)");
        }
        $this->lb("INSERT INTO `$n`.reservation_resources VALUES (14, 32, 2)");
        $this->lb("UPDATE `$n`.reservation_instances SET checkin_date = '2026-11-20 08:30:00', checkout_date = '2026-11-21 17:10:00' WHERE series_id = 10");
        $this->lb("INSERT INTO `$n`.reservation_users VALUES (10, 3, 1), (10, 4, 2), (20, 3, 1)");
        $this->lb("INSERT INTO `$n`.reservation_files VALUES (1, 7, 'elenco campioni', 'pdf')");
        $val = [
            [1, 4, '333'],
            [10, 17, '20/11/2026'], [10, 18, 'Mario Rossi'], [10, 26, 'Rende'], [10, 28, 'Roma'], [10, 21, '8.30'], [10, 22, '17:00'], [10, 23, '100000'], [10, 29, '100250'], [10, 25, '40,5'], [10, 32, 'Tutto bene'],
            [12, 23, '200'], [12, 29, '100'],
        ];
        foreach ($val as [$serie, $attr, $valore]) {
            $this->lb("INSERT INTO `$n`.custom_attribute_values VALUES ($attr, 1, $serie, '" . self::$conn->real_escape_string($valore) . "')");
        }
    }
}
