<?php

declare(strict_types=1);

namespace Tests\Integration\Portale;

use App\Auth\Csrf;
use App\Auth\LimiteRichieste;
use App\Auth\UtenteRepository;
use App\Core\App;
use App\Core\IndirizzoClient;
use App\Core\Schema\Definizioni;
use App\Http\Richiesta;
use App\Http\Risposta;
use App\Http\Vista;
use App\Infrastructure\Audit\AuditLog;
use App\Portale\ConfigurazioneRepository;
use App\Portale\Instradamento\SincronizzaAccesso;
use App\Portale\MieiDati\Conservazione;
use App\Portale\MieiDati\MieiDatiRepository;
use App\Portale\MieiDati\PdfMieiDati;
use App\Portale\MieiDati\RaccoltaMieiDati;
use App\Portale\Pagine\PaginaIMieiDati;
use App\SosAule\CampiSos;
use App\SosAule\ImpostazioniSos;
use Tests\Doppi\AuthSessioneInMemoria;
use Tests\Doppi\OrologioFisso;
use Tests\Integration\DatabaseDiProva;

/**
 * «I miei dati» (i_miei_dati.php) senza browser. La persona 7 (Rosa) ha l'email scelta a mano e MAI confermata: vede solo ciò che è legato al suo
 * id. La 8 è un'altra persona. I testi che cominciano con «SEGRETO» sono campi interni o dati di altri: non devono uscire da nessuna parte.
 */
final class PaginaIMieiDatiTest extends DatabaseDiProva
{
    private const EMAIL = 'rosa@prova.it';

    private AuthSessioneInMemoria $sessione;
    private string $radice = '';
    private ?string $radicePrima = null;
    /** @var array<string, array{0: string, 1: string}> */
    private array $layoutPrima = [];

    protected function tabelle(): array
    {
        $t = Definizioni::tabelle();
        $vere = [];
        foreach (['partecipanti_prenotazione', 'pratiche', 'pratiche_eventi', 'didattica_moduli', 'forms', 'forms_risposte', 'pubblicazioni', 'pubblicazioni_allegati', 'pubblicazioni_campi',
            'assistenza_conversazioni', 'assistenza_messaggi', 'sos_aule', 'sos_tipi', 'sos_segnalazioni', 'sos_cronologia', 'tutorato_bandi', 'tutorato_incarichi', 'tutorato_registro',
            'tutorato_dichiarazioni', 'log_accessi', 'rate_limit_attempts', 'avvisi_ricevuti'] as $nome) {
            // senza chiavi esterne: le tabelle si ricreano in un ordine qualunque
            $vere[$nome] = preg_replace('/,\s*CONSTRAINT [^\n]+/', '', $t[$nome]);
        }

        return $vere + [
            'utenti' => "CREATE TABLE utenti (id INT PRIMARY KEY, nome VARCHAR(100), cognome VARCHAR(100), email VARCHAR(255), codice_fiscale VARCHAR(20) DEFAULT '', matricola VARCHAR(50) DEFAULT NULL,
                ruolo_id INT DEFAULT 5, ruoli_secondari VARCHAR(255) DEFAULT '', email_personalizzata TINYINT DEFAULT 0)",
            'eventi' => "CREATE TABLE eventi (id INT PRIMARY KEY, titolo VARCHAR(200), luogo VARCHAR(200) DEFAULT '')",
            'turni' => 'CREATE TABLE turni (id INT PRIMARY KEY, evento_id INT, nome_turno VARCHAR(80) DEFAULT \'\', data_turno DATE NULL, orario_inizio TIME NULL)',
            'prenotazioni' => "CREATE TABLE prenotazioni (id INT PRIMARY KEY, turno_id INT, utente_id INT NULL, codice_prenotazione VARCHAR(50), stato VARCHAR(50) DEFAULT 'confermata', num_posti INT DEFAULT 1,
                nome VARCHAR(100) DEFAULT '', cognome VARCHAR(100) DEFAULT '', email VARCHAR(150) DEFAULT '', matricola VARCHAR(50) DEFAULT '', dati_custom_json TEXT NULL, data_prenotazione DATETIME DEFAULT CURRENT_TIMESTAMP)",
            'messaggi_prenotazioni' => 'CREATE TABLE messaggi_prenotazioni (id INT AUTO_INCREMENT PRIMARY KEY, prenotazione_id INT, mittente_tipo VARCHAR(20), mittente_id INT NULL, messaggio TEXT, data_invio DATETIME DEFAULT CURRENT_TIMESTAMP)',
            'log_attivita' => 'CREATE TABLE log_attivita (id INT AUTO_INCREMENT PRIMARY KEY, utente_id INT DEFAULT NULL, azione VARCHAR(255) NOT NULL, dettagli_json TEXT DEFAULT NULL, indirizzo_ip VARCHAR(45) DEFAULT NULL, data_ora DATETIME DEFAULT CURRENT_TIMESTAMP)',
            'configurazione_portale' => 'CREATE TABLE configurazione_portale (id INT PRIMARY KEY, footer_contatti TEXT NULL, footer_nome_dipartimento TEXT NULL)',
            'impostazioni_sistema' => 'CREATE TABLE impostazioni_sistema (id INT PRIMARY KEY)',
        ];
    }

    protected function setUp(): void
    {
        if (self::$conn !== null) {
            // lasciate da altre prove con la chiave esterna: vanno tolte prima delle tabelle a cui puntano
            self::$conn->query('DROP TABLE IF EXISTS `pubblicazioni_allegati`, `sos_cronologia`');
        }
        parent::setUp();
        $this->allineaColonne();
        $this->semina();
        $this->sessione = new AuthSessioneInMemoria();
        App::avvia(self::$conn);

        $this->radice = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'miei_dati_' . bin2hex(random_bytes(4));
        mkdir($this->radice . '/viste/pubblico', 0777, true);
        copy(RADICE_SITO . '/viste/pubblico/i_miei_dati.php', $this->radice . '/viste/pubblico/i_miei_dati.php'); // il modello VERO
        file_put_contents($this->radice . '/header.php', '<html><body>');
        file_put_contents($this->radice . '/footer.php', '</body></html>');
        $this->radicePrima = Vista::usaRadice($this->radice);
        $this->layoutPrima = Vista::layout(['sito' => ['header.php', 'footer.php'], 'pannello' => ['header.php', 'footer.php']]);
    }

    protected function tearDown(): void
    {
        if ($this->radice !== '') {
            Vista::usaRadice($this->radicePrima);
            Vista::layout($this->layoutPrima ?: ['sito' => ['header.php', 'footer.php'], 'pannello' => ['header.php', 'footer.php']]);
            foreach (['viste/pubblico/i_miei_dati.php', 'header.php', 'footer.php'] as $f) {
                @unlink($this->radice . '/' . $f);
            }
            @rmdir($this->radice . '/viste/pubblico');
            @rmdir($this->radice . '/viste');
            @rmdir($this->radice);
        }
        if (self::$conn !== null) {
            App::avvia(self::$conn);
        }
        parent::tearDown();
    }

    private function semina(): void
    {
        $q = function (string $sql): void {
            self::assertGreaterThanOrEqual(0, $this->db->esegui($sql), 'semina: ' . self::$conn->error . ' — ' . $sql);
        };
        $q("INSERT INTO impostazioni_sistema (id) VALUES (1)");
        $q("INSERT INTO configurazione_portale (id, footer_contatti, footer_nome_dipartimento) VALUES (1, 'Email: segreteria@prova.it', 'Dipartimento di prova')");
        $q("INSERT INTO utenti (id, nome, cognome, email, codice_fiscale, email_personalizzata) VALUES (7, 'Rosa', 'Mia', '" . self::EMAIL . "', 'MIARSO00A01D086X', 1), (8, 'Ugo', 'Altro', 'ugo@prova.it', 'LTRGUO00A01D086X', 0)");
        $q("INSERT INTO eventi (id, titolo, luogo) VALUES (1, 'Notte dei ricercatori', 'Cubo 4B')");
        $q("INSERT INTO turni (id, evento_id, nome_turno, data_turno, orario_inizio) VALUES (1, 1, 'Mattina', '2026-09-25', '09:00:00')");
        $custom = '{"numero_partecipanti":"3","Nomi_partecipanti":"SEGRETO Gina, SEGRETO Pino","documento":"uploads/allegati/SEGRETO.pdf","classe":"4B"}';
        $q("INSERT INTO prenotazioni (id, turno_id, utente_id, codice_prenotazione, num_posti, nome, cognome, email, dati_custom_json, presente, data_presenza, token_sondaggio, valutazione_token) VALUES
            (1, 1, 7, 'MIA-0001', 3, 'Rosa', 'Mia', '" . self::EMAIL . "', '$custom', 1, '2026-09-25 09:05:00', 'SEGRETO-TOKEN', 'SEGRETO-TOKEN2')");
        // stessa email, ma di un'altra persona o senza account: l'email di Rosa non è verificata, quindi non è sua
        $q("INSERT INTO prenotazioni (id, turno_id, utente_id, codice_prenotazione, nome, email) VALUES (2, 1, NULL, 'EMAIL-0002', 'SEGRETO', '" . self::EMAIL . "'), (3, 1, 8, 'UGO-0003', 'SEGRETO', 'ugo@prova.it')");
        $q("INSERT INTO partecipanti_prenotazione (prenotazione_id, cognome, nome) VALUES (1, 'SEGRETO', 'Studente'), (1, 'SEGRETO', 'Altro')");
        $q("INSERT INTO messaggi_prenotazioni (prenotazione_id, mittente_tipo, mittente_id, messaggio) VALUES (1, 'admin', 99, '<p>Porta il documento</p>'), (3, 'admin', 99, 'SEGRETO di Ugo')");

        $q("INSERT INTO didattica_moduli (id, titolo, categoria) VALUES (1, 'Convalida esami', 'x')");
        $risposte = '[{"etichetta":"Corso","valore":"Biologia"},{"etichetta":"Libretto","valore":"libretto.pdf","file":"uploads/pratiche/SEGRETO.pdf","nome_file":"libretto.pdf"},{"etichetta":"Non visto","valore":"SEGRETO","nascosto":true}]';
        $q("INSERT INTO pratiche (id, modulo_id, utente_id, codice, risposte_json, stato, delibera, ufficio_json) VALUES (1, 1, 7, 'PR-1', '$risposte', 'inviata', 'SEGRETO delibera', '{\"x\":\"SEGRETO\"}')");
        $q("INSERT INTO pratiche_eventi (pratica_id, tipo, autore, testo, interno, autore_nome) VALUES (1, 'messaggio', 'ufficio', 'Manca una firma', 0, 'SEGRETO Operatore'), (1, 'messaggio', 'ufficio', 'SEGRETO nota interna', 1, 'SEGRETO'), (1, 'attivita', 'ufficio', 'Firmato da SEGRETO', 0, '')");

        $q("INSERT INTO forms (id, codice, titolo, anonima, proprietario_id, conserva_mesi) VALUES (1, 'a', 'Questionario mensa', 0, 8, 6), (2, 'b', 'SEGRETO anonimo', 1, 8, NULL)");
        $q("INSERT INTO forms_risposte (form_id, utente_id, risposte_json, codice_ricevuta, ip_impronta, utente_impronta) VALUES
            (1, 7, '[{\"etichetta\":\"Voto\",\"valore\":\"Buono\"}]', 'RIC-1', 'SEGRETOip', 'SEGRETOimpronta'), (2, 7, '[{\"etichetta\":\"Voto\",\"valore\":\"SEGRETO\"}]', 'RIC-2', NULL, NULL)");

        $q("INSERT INTO pubblicazioni (id, utente_id, richiedente, titolo, stato, campi_extra_json, c_altri_referenti, colonne_extra_json) VALUES (1, 7, 'Rosa Mia', 'Seminario sulle api', 'ricevuta', '{\"x_1\":\"Aula magna\"}', 'SEGRETO referente', '{\"y_1\":\"SEGRETO\"}')");
        $q("INSERT INTO pubblicazioni_campi (chiave, etichetta) VALUES ('x_1', 'Dove')");
        $q("INSERT INTO pubblicazioni_allegati (pubblicazione_id, nome_originale, percorso) VALUES (1, 'locandina.pdf', 'uploads/pubblicazioni/SEGRETO.pdf')");

        $q("INSERT INTO assistenza_conversazioni (id, token, utente_id, nome, email, argomento, stato, operatore_nome, ip, creato_il, ultimo_il) VALUES (1, 'SEGRETOTOKEN', 7, 'Rosa Mia', '" . self::EMAIL . "', 'tesi', 'chiusa', 'SEGRETO Operatore', '10.0.0.7', '2026-10-01 10:00:00', '2026-10-01 11:00:00')");
        $q("INSERT INTO assistenza_messaggi (conversazione_id, da, tipo, testo, autore, creato_il) VALUES (1, 'utente', 'messaggio', 'Quando si consegna?', 'Rosa Mia', '2026-10-01 10:00:00'),
            (1, 'operatore', 'messaggio', 'Entro venerdì', 'SEGRETO Operatore', '2026-10-01 10:30:00'), (1, 'operatore', 'nota', 'SEGRETO nota interna', 'SEGRETO', '2026-10-01 10:31:00'),
            (1, 'sistema', 'messaggio', 'Ti risponde SEGRETO Operatore.', '', '2026-10-01 10:29:00')");

        $q("INSERT INTO sos_aule (id, nome, codice) VALUES (1, 'Aula A', 'AAAAAAAA')");
        $q("INSERT INTO sos_tipi (id, nome) VALUES (1, 'Proiettore')");
        $q("INSERT INTO sos_segnalazioni (id, codice, aula_id, tipo_id, utente_id, descrizione, stato, inviata_il, esito_nota, inoltrata_a) VALUES (1, 'SOS-1', 1, 1, 7, 'Non si accende', 'inviata', '2026-10-02 09:00:00', 'SEGRETO esito', 'SEGRETO ufficio')");
        $q("INSERT INTO sos_cronologia (segnalazione_id, quando, utente_id, chi, nota) VALUES (1, '2026-10-02 09:01:00', 7, 'Rosa Mia', 'Ora va'), (1, '2026-10-02 09:02:00', 8, 'SEGRETO', 'SEGRETO nota del referente')");

        $q("INSERT INTO tutorato_bandi (id, titolo, anno_accademico, direttore_nome) VALUES (1, 'Tutorato matematica', '2026/2027', 'SEGRETO Direttore')");
        $q("INSERT INTO tutorato_incarichi (id, bando_id, codice, stato, nome, cognome, codice_fiscale, email, docente_nome, docente_email, token_studente) VALUES
            (1, 1, 'TUT-1', 'inviata', 'Rosa', 'Mia', 'MIARSO00A01D086X', 'x@prova.it', 'SEGRETO', 'SEGRETO@prova.it', 'SEGRETOTOKEN'),
            (2, 1, 'TUT-2', 'inviata', 'SEGRETO', 'SEGRETO', 'ALTRO', '" . self::EMAIL . "', '', '', NULL)");
        $q("INSERT INTO tutorato_registro (incarico_id, data, ore, attivita, nota_docente) VALUES (1, '2026-10-03', 2, 'Esercitazione', 'SEGRETO nota')");

        $q("INSERT INTO avvisi_ricevuti (utente_id, titolo, testo, creato_il) VALUES (7, 'Novità su un tuo evento', 'tocca per aprire', '2026-10-03 09:00:00'), (8, 'SEGRETO', 'SEGRETO', '2026-10-03 09:00:00')");
        $q("INSERT INTO log_accessi (utente_id, ip, user_agent, created_at) VALUES (7, '10.0.0.7', 'Firefox', '2026-10-04 08:00:00'), (7, '10.9.9.9', 'SEGRETO vecchio', '2024-01-01 08:00:00'), (8, '10.0.0.8', 'SEGRETO', '2026-10-04 08:00:00')");
    }

    private function pagina(): PaginaIMieiDati
    {
        $orologio = new OrologioFisso('2026-10-05 12:00:00');
        $ip = new class () implements IndirizzoClient {
            public function ip(): ?string
            {
                return '10.0.0.7';
            }
        };

        return new PaginaIMieiDati(
            new RaccoltaMieiDati(new MieiDatiRepository($this->db), new Conservazione(mesiPrenotazioni: 24), App::get(CampiSos::class), App::get(ImpostazioniSos::class), $orologio),
            new PdfMieiDati(),
            new ConfigurazioneRepository($this->db),
            App::get(UtenteRepository::class),
            App::get(LimiteRichieste::class),
            new AuditLog($this->db),
            $this->sessione,
            new Csrf($this->sessione),
            $ip,
            $orologio,
            App::get(SincronizzaAccesso::class),
        );
    }

    private function apri(?int $utente, ?string $formato = null): Risposta
    {
        $this->sessione->dati = $utente === null ? [] : ['utente_id' => $utente];
        $r = $formato === null
            ? Richiesta::finta('GET', '/i_miei_dati.php')
            : Richiesta::finta('POST', '/i_miei_dati.php', [], ['formato' => $formato]);

        return ($this->pagina())($r);
    }

    public function testSenzaAccessoSiVaAlLogin(): void
    {
        $r = $this->apri(null);
        self::assertSame(302, $r->codice());
        self::assertSame('saml_login.php?redirect=i_miei_dati.php', $r->intestazione('Location'));
        self::assertSame(302, $this->apri(null, 'json')->codice(), 'anche lo scaricamento');
    }

    public function testVedeIProprIDatiEdIlContattoSenzaQuelliDegliAltri(): void
    {
        $r = $this->apri(7);
        $corpo = $r->corpo();

        self::assertSame(200, $r->codice());
        foreach (['MIA-0001', 'Notte dei ricercatori', 'Porta il documento', 'PR-1', 'Manca una firma', 'Questionario mensa', 'Seminario sulle api', 'Dove: Aula magna',
            'Entro venerdì', 'SOS-1', 'Ora va', 'TUT-1', 'Esercitazione', 'Firefox', 'segreteria@prova.it', '24 mesi dopo', '6 mesi dall'] as $atteso) {
            self::assertStringContainsString($atteso, $corpo, $atteso);
        }
        // la prenotazione con la sua email NON verificata, quella di Ugo, l'incarico trovato solo per quell'email
        foreach (['EMAIL-0002', 'UGO-0003', 'TUT-2', 'SEGRETO'] as $mai) {
            self::assertStringNotContainsString($mai, $corpo, $mai);
        }
    }

    public function testConLEmailVerificataSiVedonoAncheLePrenotazioniPerEmail(): void
    {
        $this->db->esegui('UPDATE utenti SET email_personalizzata = 0 WHERE id = 7');

        $corpo = $this->apri(7)->corpo();

        self::assertStringContainsString('EMAIL-0002', $corpo);
        self::assertStringNotContainsString('UGO-0003', $corpo);
    }

    public function testIlJsonNonHaCampiInterniNeDatiDiAltri(): void
    {
        $r = $this->apri(7, 'json');

        self::assertSame(200, $r->codice());
        self::assertStringContainsString('i_miei_dati_2026-10-05.json', (string) $r->intestazione('Content-Disposition'));
        self::assertStringNotContainsString('SEGRETO', $r->corpo());
        self::assertStringNotContainsString('uploads/', $r->corpo());
        $json = json_decode($r->corpo(), true, 32, JSON_THROW_ON_ERROR);
        self::assertSame(['profilo', 'prenotazioni', 'presenze', 'pratiche', 'moduli', 'pubblicazioni', 'assistenza', 'sos', 'tutorato', 'notifiche', 'accessi'], array_keys($json['sezioni']));
        foreach (['prenotazioni', 'presenze', 'pratiche', 'moduli', 'pubblicazioni', 'assistenza', 'sos', 'tutorato', 'notifiche', 'accessi'] as $sezione) {
            self::assertSame(1, $json['sezioni'][$sezione]['quanti'], $sezione);
        }
        $chiavi = [];
        array_walk_recursive($json, static function (mixed $v, mixed $k) use (&$chiavi): void {
            $chiavi[(string) $k] = true;
        });
        foreach (['id', 'utente_id', 'token', 'ip_impronta', 'utente_impronta', 'token_sondaggio', 'valutazione_token', 'operatore_nome', 'autore', 'interno', 'percorso', 'prenotazione_id'] as $interno) {
            self::assertArrayNotHasKey($interno, $chiavi, $interno);
        }
        self::assertSame('3', $json['sezioni']['prenotazioni']['elementi'][0]['Posti']);
        self::assertSame('2', $json['sezioni']['prenotazioni']['elementi'][0]['Studenti nell\'elenco (nomi non riportati)']);
        self::assertContains('Nomi partecipanti: (non riportato: riguarda altre persone)', $json['sezioni']['prenotazioni']['elementi'][0]['Risposte al modulo']);
        self::assertContains('numero partecipanti: 3', $json['sezioni']['prenotazioni']['elementi'][0]['Risposte al modulo']);
    }

    public function testIlPdfSiScaricaECinqueVolteAlGiornoBastano(): void
    {
        $pdf = $this->apri(7, 'pdf');
        self::assertSame(200, $pdf->codice());
        self::assertStringStartsWith('%PDF', $pdf->corpo());

        for ($i = 2; $i <= PaginaIMieiDati::MAX_SCARICAMENTI; $i++) {
            self::assertNotNull($this->apri(7, 'json')->intestazione('Content-Disposition'), "scaricamento $i");
        }
        $sesto = $this->apri(7, 'json');
        self::assertSame(429, $sesto->codice());
        self::assertNull($sesto->intestazione('Content-Disposition'));
        self::assertSame(200, $this->apri(8, 'json')->codice(), 'il limite è della persona, non dell\'indirizzo IP');

        $righe = $this->db->righe("SELECT utente_id, azione, indirizzo_ip FROM log_attivita WHERE utente_id = 7");
        self::assertCount(PaginaIMieiDati::MAX_SCARICAMENTI, $righe, 'una riga per scaricamento, nessuna per quello rifiutato');
        self::assertSame('Scaricati i miei dati', $righe[0]['azione']);
    }
}
