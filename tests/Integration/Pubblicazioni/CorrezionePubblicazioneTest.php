<?php

declare(strict_types=1);

namespace Tests\Integration\Pubblicazioni;

use App\Anagrafi\ClientApiAteneo;
use App\Core\Container;
use App\Core\Database;
use App\Core\IndirizzoClient;
use App\Core\Orologio;
use App\Core\Schema\Definizioni;
use App\Core\Sito;
use App\Infrastructure\Mail\Mailer;
use App\Infrastructure\Storage\Upload;
use App\Pubblicazioni\AllegatiPubblicazioni;
use App\Pubblicazioni\CorrezionePubblicazione;
use App\Pubblicazioni\PersonePubblicazioni;
use App\Pubblicazioni\PubblicazioniRepository;
use App\Pubblicazioni\RegistroModifiche;
use App\Pubblicazioni\ServizioPubblicazioni;
use Tests\Doppi\AnagrafiClientApiFinto;
use Tests\Doppi\ClientFinto;
use Tests\Doppi\FileDiProva;
use Tests\Doppi\MailerFinto;
use Tests\Doppi\OrologioFisso;
use Tests\Integration\DatabaseDiProva;

/**
 * Passo 4, con MariaDB: le correzioni ai testi di chi controlla (CorrezionePubblicazione). Chi può, quando, che cosa si scrive (e che cosa mai), il registro con il valore di prima e di dopo,
 * due persone insieme, «Salva e approva» tutto o niente.
 */
final class CorrezionePubblicazioneTest extends DatabaseDiProva
{
    private const DOCENTE = ['id' => 3, 'nome' => 'Maria', 'cognome' => 'Rossi', 'email' => 'maria.rossi@unical.it', 'ruolo_id' => 5, 'ruoli_secondari' => '6', 'persona_id' => 'P-DOC'];
    private const DIRETTORE = ['id' => 10, 'nome' => 'Dario', 'cognome' => 'Direttore', 'ruolo_id' => 5, 'ruoli_secondari' => '6', 'persona_id' => 'P-DIR'];
    private const FLORIANA = ['id' => 11, 'nome' => 'Floriana', 'cognome' => 'Mantovano', 'ruolo_id' => 4, 'ruoli_secondari' => '', 'persona_id' => 'P-FLO'];
    private const PIERO = ['id' => 14, 'nome' => 'Piero', 'cognome' => 'Secondo', 'ruolo_id' => 4, 'ruoli_secondari' => '', 'persona_id' => 'P-PR2'];
    private const PRIMO = ['id' => 13, 'nome' => 'Paola', 'cognome' => 'Primo', 'ruolo_id' => 4, 'ruoli_secondari' => '', 'persona_id' => 'P-PRI'];

    private Container $c;
    private string $cartella;

    protected function tabelle(): array
    {
        return [
            'pubblicazioni' => Definizioni::tabelle()['pubblicazioni'],
            'pubblicazioni_allegati' => Definizioni::tabelle()['pubblicazioni_allegati'],
            'pubblicazioni_persone' => Definizioni::tabelle()['pubblicazioni_persone'],
            'pubblicazioni_campi' => Definizioni::tabelle()['pubblicazioni_campi'],
            'personale_ateneo' => Definizioni::tabelle()['personale_ateneo'],
            'utenti' => 'CREATE TABLE utenti (id INT PRIMARY KEY, nome VARCHAR(100), cognome VARCHAR(100), persona_id VARCHAR(80) DEFAULT NULL, ruolo_id INT DEFAULT 5, ruoli_secondari VARCHAR(255) DEFAULT \'\')',
            'ruoli' => 'CREATE TABLE ruoli (id INT PRIMARY KEY, nome VARCHAR(100))',
            'log_attivita' => 'CREATE TABLE log_attivita (id INT AUTO_INCREMENT PRIMARY KEY, utente_id INT DEFAULT NULL, azione VARCHAR(255) NOT NULL, dettagli_json TEXT DEFAULT NULL, indirizzo_ip VARCHAR(45) DEFAULT NULL, data_ora DATETIME DEFAULT CURRENT_TIMESTAMP)',
            'impostazioni_sistema' => "CREATE TABLE impostazioni_sistema (id INT PRIMARY KEY, pubblicazioni_email_notifica VARCHAR(500) NOT NULL DEFAULT 'comunicazione.dibest@unical.it', pubblicazioni_approvazione_attiva TINYINT(1) NOT NULL DEFAULT 0, pubblicazioni_pagine TEXT NULL)",
        ];
    }

    protected function setUp(): void
    {
        if (self::$conn !== null) {
            self::$conn->query('DROP TABLE IF EXISTS `pubblicazioni_allegati`'); // punta a pubblicazioni (chiave esterna): va tolta per prima
        }
        parent::setUp();
        $this->db->esegui("INSERT INTO ruoli (id, nome) VALUES (6, 'Docenti')");
        $this->db->esegui('INSERT INTO impostazioni_sistema (id, pubblicazioni_approvazione_attiva) VALUES (1, 1)');
        foreach ([self::DOCENTE, self::DIRETTORE, self::FLORIANA, self::PIERO, self::PRIMO] as $u) {
            $this->db->esegui('INSERT INTO utenti (id, nome, cognome, persona_id, ruolo_id, ruoli_secondari) VALUES (?, ?, ?, ?, ?, ?)', [$u['id'], $u['nome'], $u['cognome'], $u['persona_id'], $u['ruolo_id'], $u['ruoli_secondari']]);
        }
        foreach ([['P-DIR', 'Dario', 'Direttore'], ['P-FLO', 'Floriana', 'Mantovano'], ['P-PR2', 'Piero', 'Secondo'], ['P-PRI', 'Paola', 'Primo']] as [$id, $n, $co]) {
            $this->db->esegui('INSERT INTO personale_ateneo (id, nome, cognome, email, attivo) VALUES (?, ?, ?, ?, 1)', [$id, $n, $co, strtolower($n . '.' . $co) . '@unical.it']);
        }
        $this->cartella = 'cache/prove_correzione_' . bin2hex(random_bytes(4)) . '/';
        $this->costruisci();
        // Floriana e Piero controllano, Dario decide: senza primi approvatori una richiesta nuova nasce già «da controllare»
        $persone = $this->c->get(PersonePubblicazioni::class);
        $persone->aggiungi('revisore', 'P-FLO', 1);
        $persone->aggiungi('revisore', 'P-PR2', 1);
        $persone->aggiungi('direttore', 'P-DIR', 1);
    }

    protected function tearDown(): void
    {
        if (self::$conn !== null) {
            self::$conn->query('DROP TRIGGER IF EXISTS prova_niente_da_decidere');
            self::$conn->query('DROP TRIGGER IF EXISTS prova_niente_registro');
        }
        $dir = dirname(__DIR__, 3) . '/' . $this->cartella;
        if (is_dir($dir)) {
            foreach (glob($dir . '*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
        }
        FileDiProva::pulisci();
        parent::tearDown();
    }

    private function costruisci(): void
    {
        $c = new Container();
        $c->istanza(Container::class, $c);
        $c->istanza(Database::class, $this->db);
        $c->istanza(Orologio::class, new OrologioFisso('2026-11-19 10:00:00'));
        $c->istanza(IndirizzoClient::class, new ClientFinto());
        $c->istanza(Sito::class, new Sito(dirname(__DIR__, 3), 'https://portale.test/eventi'));
        $c->istanza(Mailer::class, new MailerFinto());
        $c->istanza(ClientApiAteneo::class, new AnagrafiClientApiFinto()); // serve a LetturaRisposte, che i campi nuovi usano per i controlli di MyForms
        $c->set(AllegatiPubblicazioni::class, fn (Container $c): AllegatiPubblicazioni => new AllegatiPubblicazioni($c->get(Upload::class), $c->get(Sito::class), $this->cartella, false));
        $this->c = $c;
    }

    private function inviata(): int
    {
        $esito = $this->c->get(ServizioPubblicazioni::class)->invia(self::DOCENTE, [
            'data_evento' => '2026-12-05', 'url_docente' => 'https://www.unical.it/eventi/notte', 'titolo' => 'Notte dei ricercatori', 'sottotitolo' => 'Laboratori aperti',
            'contenuto' => '<p>Il testo completo.</p>', 'modalita' => 'mista', 'per_cittadinanza' => '1', 'note' => 'Una nota', 'tag' => 'notte', 'data_inizio_pubblicazione' => '2026-11-20', 'social_testo' => 'Vieni alla Notte dei ricercatori',
        ], ['locandina' => [FileDiProva::png('locandina.png')]]);
        $this->assertSame([], $esito['errori']);

        return $esito['id'];
    }

    private function servizio(): CorrezionePubblicazione
    {
        return $this->c->get(CorrezionePubblicazione::class);
    }

    /** @return array<string, mixed> */
    private function riga(int $id): array
    {
        return $this->c->get(PubblicazioniRepository::class)->perId($id);
    }

    /** Quello che il modulo della pagina rimanda: i valori com'erano all'apertura, con sopra i cambi, la fase e la versione che la persona ha visto. @param array<string, mixed> $cambi */
    private function post(int $id, array $cambi = []): array
    {
        $p = $this->riga($id);

        return $cambi + $this->servizio()->valoriSalvati($p) + ['fase' => 'da_rivedere', 'versione' => $this->servizio()->versione($p)];
    }

    private function scritture(): int
    {
        return (int) $this->db->valore("SELECT COUNT(*) FROM log_attivita WHERE azione = 'Richieste di pubblicazione: testi corretti'");
    }

    public function testCorreggeTitoloEContenutoEIlRegistroDiceDaDoveAdove(): void
    {
        $id = $this->inviata();
        $this->assertSame('da_rivedere', $this->riga($id)['stato']);

        $e = $this->servizio()->salva($id, self::FLORIANA, $this->post($id, ['titolo' => 'Notte europea dei ricercatori', 'contenuto' => '<p>Testo <strong>nuovo</strong>.</p><script>alert(1)</script>']), false);

        $this->assertTrue($e['riuscito'], $e['messaggio']);
        $this->assertSame(2, $e['cambiati']);
        $p = $this->riga($id);
        $this->assertSame('Notte europea dei ricercatori', $p['titolo']);
        $this->assertStringContainsString('<strong>nuovo</strong>', $p['contenuto']);
        $this->assertStringNotContainsString('script', $p['contenuto'], 'il contenuto è HTML e passa sempre dalla pulizia del modulo');
        $this->assertSame('da_rivedere', $p['stato'], 'salvare non approva');
        $this->assertSame(1, $this->scritture(), 'una riga sola nel registro');
        $corr = $this->c->get(RegistroModifiche::class)->correzioni($id);
        $this->assertCount(1, $corr);
        $this->assertSame('Floriana Mantovano', $corr[0]['chi']);
        $this->assertSame(['da' => 'Notte dei ricercatori', 'a' => 'Notte europea dei ricercatori'], $corr[0]['cambi']['titolo']);
        $this->assertSame('<p>Il testo completo.</p>', $corr[0]['cambi']['contenuto']['da']);
        $this->assertStringContainsString('nuovo', $corr[0]['cambi']['contenuto']['a']);
        // le voci del registro scritte per la scheda non mostrano mai markup
        $voci = $this->c->get(RegistroModifiche::class)->perRichiesta($id);
        $testo = (string) json_encode($voci, JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Testi corretti da chi controlla', $testo);
        $this->assertStringNotContainsString('<strong>', $testo);
    }

    public function testSeNonCambiaNienteNonScriveNienteNeUnaRigaNelRegistro(): void
    {
        $id = $this->inviata();
        $prima = $this->riga($id);

        $e = $this->servizio()->salva($id, self::FLORIANA, $this->post($id), false);

        $this->assertTrue($e['riuscito']);
        $this->assertSame(0, $e['cambiati']);
        $this->assertStringContainsString('Non hai cambiato niente', $e['messaggio']);
        $this->assertSame($prima, $this->riga($id));
        $this->assertSame(0, $this->scritture());
    }

    public function testUnAcapoTraDueParagrafiCheLEditorAggiungeDaSoloNonEUnaCorrezione(): void
    {
        $id = $this->inviata();
        $this->db->esegui('UPDATE pubblicazioni SET contenuto = ? WHERE id = ?', ['<p>Uno.</p><p>Due.</p>', $id]);

        $e = $this->servizio()->salva($id, self::FLORIANA, $this->post($id, ['contenuto' => "<p>Uno.</p>\n<p>Due.</p>"]), false);

        $this->assertTrue($e['riuscito'], $e['messaggio']);
        $this->assertSame(0, $e['cambiati']);
        $this->assertSame('<p>Uno.</p><p>Due.</p>', $this->riga($id)['contenuto']);
        $this->assertSame(0, $this->scritture());
        // una parola cambiata invece sì
        $e = $this->servizio()->salva($id, self::FLORIANA, $this->post($id, ['contenuto' => "<p>Uno.</p>\n<p>Tre.</p>"]), false);
        $this->assertSame(1, $e['cambiati']);
    }

    public function testSoloChiControllaCorreggeESoloQuandoLaRichiestaDaControllare(): void
    {
        $id = $this->inviata();
        foreach ([self::DOCENTE, self::DIRETTORE, self::PRIMO] as $chi) {
            $e = $this->servizio()->salva($id, $chi, $this->post($id, ['titolo' => 'Manomesso']), false);
            $this->assertFalse($e['riuscito'], $chi['nome']);
        }
        $this->assertSame('Notte dei ricercatori', $this->riga($id)['titolo']);

        // un invio con la fase sbagliata o sul passaggio dopo non corregge
        $e = $this->servizio()->salva($id, self::FLORIANA, ['fase' => 'da_approvare'] + $this->post($id, ['titolo' => 'No']), false);
        $this->assertFalse($e['riuscito']);
        $this->assertTrue($this->servizio()->salva($id, self::FLORIANA, $this->post($id), true)['riuscito'], 'Floriana approva il controllo');
        $e = $this->servizio()->salva($id, self::PIERO, $this->post($id, ['titolo' => 'Troppo tardi']), false);
        $this->assertFalse($e['riuscito'], 'adesso tocca al Direttore: nessuno corregge più');
        $this->assertStringContainsString('Floriana Mantovano', $e['messaggio'], 'e dice chi ha fatto il controllo');
        $this->assertSame('Notte dei ricercatori', $this->riga($id)['titolo']);
        $this->assertSame(0, $this->scritture());
    }

    public function testUnCampoNascostoNonSiMostraENonSiTocca(): void
    {
        $id = $this->inviata();
        $this->db->esegui('INSERT INTO pubblicazioni_campi (chiave, visibile) VALUES (?, 0)', ['note']);
        $this->costruisci();
        $this->assertNotContains('note', array_column($this->servizio()->campi(), 'chiave'), 'il modulo non lo mostra');

        $e = $this->servizio()->salva($id, self::FLORIANA, $this->post($id, ['titolo' => 'Nuovo titolo', 'note' => 'scritto a mano nell\'invio']), false);

        $this->assertTrue($e['riuscito'], $e['messaggio']);
        $p = $this->riga($id);
        $this->assertSame('Nuovo titolo', $p['titolo']);
        $this->assertSame('Una nota', $p['note'], 'il valore salvato del campo nascosto non cambia, neanche se arriva nell\'invio');
        $this->assertSame(['titolo'], array_keys($this->c->get(RegistroModifiche::class)->correzioni($id)[0]['cambi']));
    }

    public function testUnCampoCheNonSiECambiatoNonBloccaIlSalvataggioAncheSeOggiNonPasserebbe(): void
    {
        $id = $this->inviata();
        // la data di inizio è nel passato rispetto a oggi (19/11/2026): al momento dell'invio andava bene, oggi no
        $this->db->esegui("UPDATE pubblicazioni SET data_inizio_pubblicazione = '2026-10-01' WHERE id = ?", [$id]);

        $e = $this->servizio()->salva($id, self::FLORIANA, $this->post($id, ['titolo' => 'Titolo corretto']), false);
        $this->assertTrue($e['riuscito'], $e['messaggio'] . ' ' . json_encode($e['errori']));
        $this->assertSame('Titolo corretto', $this->riga($id)['titolo']);

        // cambiarla invece sì: si controlla com'è nel modulo di chi invia
        $e = $this->servizio()->salva($id, self::FLORIANA, $this->post($id, ['data_inizio_pubblicazione' => '2026-10-02']), false);
        $this->assertFalse($e['riuscito']);
        $this->assertArrayHasKey('data_inizio_pubblicazione', $e['errori']);
        $this->assertSame('2026-10-01', substr((string) $this->riga($id)['data_inizio_pubblicazione'], 0, 10));
    }

    public function testConUnErroreNonSiSalvaNienteNeppureQuelloCheVaBene(): void
    {
        $id = $this->inviata();

        $e = $this->servizio()->salva($id, self::FLORIANA, $this->post($id, ['titolo' => '', 'tag' => 'cambiato']), false);

        $this->assertFalse($e['riuscito']);
        $this->assertArrayHasKey('titolo', $e['errori']);
        $this->assertArrayNotHasKey('tag', $e['errori']);
        $p = $this->riga($id);
        $this->assertSame(['Notte dei ricercatori', 'notte'], [$p['titolo'], $p['tag']]);
        $this->assertSame(0, $this->scritture());
    }

    public function testDuePersoneCheCorreggonoInsiemeLaSecondaRiceveUnMessaggioChiaro(): void
    {
        $id = $this->inviata();
        $postPiero = $this->post($id, ['sottotitolo' => 'Scritto da Piero']);   // Piero apre il modulo e comincia a scrivere

        $this->assertTrue($this->servizio()->salva($id, self::FLORIANA, $this->post($id, ['titolo' => 'Titolo di Floriana']), false)['riuscito']);

        $e = $this->servizio()->salva($id, self::PIERO, $postPiero, false);

        $this->assertFalse($e['riuscito']);
        $this->assertTrue($e['conflitto']);
        $this->assertStringContainsString('Floriana Mantovano', $e['messaggio']);
        $this->assertStringContainsString('è ancora qui sotto', $e['messaggio'], 'dice che quello che ha scritto non è perso');
        $p = $this->riga($id);
        $this->assertSame(['Titolo di Floriana', 'Laboratori aperti'], [$p['titolo'], $p['sottotitolo']], 'Piero non ha scritto niente');
        // la pagina ridisegna col testo di Piero e la versione nuova: il secondo invio passa
        $nuovo = $this->post($id, ['sottotitolo' => 'Scritto da Piero']);
        $this->assertTrue($this->servizio()->salva($id, self::PIERO, $nuovo, false)['riuscito']);
        $this->assertSame('Scritto da Piero', $this->riga($id)['sottotitolo']);
        $this->assertCount(2, $this->c->get(RegistroModifiche::class)->correzioni($id));
    }

    public function testSalvaEApprovaOTuttoONiente(): void
    {
        $id = $this->inviata();
        // l'approvazione non riesce (qui: un blocco del database sul passaggio al Direttore): anche la correzione e la riga del registro tornano indietro
        self::$conn->query('DROP TRIGGER IF EXISTS prova_niente_da_decidere');
        $this->assertTrue((bool) self::$conn->query("CREATE TRIGGER prova_niente_da_decidere BEFORE UPDATE ON pubblicazioni FOR EACH ROW BEGIN IF NEW.stato = 'da_decidere' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'prova'; END IF; END"), 'il trigger di prova si crea');
        try {
            $e = $this->servizio()->salva($id, self::FLORIANA, $this->post($id, ['titolo' => 'Titolo corretto']), true);
        } finally {
            self::$conn->query('DROP TRIGGER IF EXISTS prova_niente_da_decidere');
        }
        $this->assertFalse($e['riuscito']);
        $p = $this->riga($id);
        $this->assertSame(['da_rivedere', 'Notte dei ricercatori'], [$p['stato'], $p['titolo']]);
        $this->assertSame(0, $this->scritture());
        $this->assertSame(0, (int) $this->db->valore("SELECT COUNT(*) FROM log_attivita WHERE azione = 'Richieste di pubblicazione: approvata'"));

        // senza il blocco: la correzione e l'approvazione del controllo insieme
        $e = $this->servizio()->salva($id, self::FLORIANA, $this->post($id, ['titolo' => 'Titolo corretto']), true);
        $this->assertTrue($e['riuscito'], $e['messaggio']);
        $p = $this->riga($id);
        $this->assertSame(['da_decidere', 'Titolo corretto', 11], [$p['stato'], $p['titolo'], (int) $p['rivista_da']]);
        $this->assertSame(1, $this->scritture());
        $this->assertSame(1, (int) $this->db->valore("SELECT COUNT(*) FROM log_attivita WHERE azione = 'Richieste di pubblicazione: approvata'"));
    }

    public function testICampiNuoviSiCorreggonoEQuelliNascostiRestanoDovePrima(): void
    {
        $id = $this->inviata();
        $this->db->esegui("INSERT INTO pubblicazioni_campi (chiave, etichetta, tipo, passo, visibile, obbligatorio) VALUES ('x_1', 'Aula', 'text', 3, 1, 0), ('x_2', 'Riservato', 'text', 3, 0, 0)");
        $this->db->esegui("UPDATE pubblicazioni SET campi_extra_json = ? WHERE id = ?", ['{"x_1":"A101","x_2":"non toccare"}', $id]);
        $this->costruisci();
        $this->assertContains('x_1', array_column($this->servizio()->campi(), 'chiave'));
        $this->assertNotContains('x_2', array_column($this->servizio()->campi(), 'chiave'));

        $e = $this->servizio()->salva($id, self::FLORIANA, $this->post($id, ['x_1' => 'B202', 'x_2' => 'manomesso']), false);

        $this->assertTrue($e['riuscito'], $e['messaggio']);
        $json = json_decode((string) $this->db->valore('SELECT campi_extra_json FROM pubblicazioni WHERE id = ?', [$id]), true);
        $this->assertSame(['x_1' => 'B202', 'x_2' => 'non toccare'], $json);
        $this->assertSame(['da' => 'A101', 'a' => 'B202'], $this->c->get(RegistroModifiche::class)->correzioni($id)[0]['cambi']['x_1']);
    }

    public function testIlRiassuntoDelleCorrezioniDiceIlRisultatoNettoECheTornaComeEraNonCompare(): void
    {
        $id = $this->inviata();
        $this->servizio()->salva($id, self::FLORIANA, $this->post($id, ['titolo' => 'Primo cambio', 'tag' => 'uno']), false);
        $this->servizio()->salva($id, self::PIERO, $this->post($id, ['titolo' => 'Secondo cambio', 'tag' => 'notte']), false);   // il tag torna com'era

        $r = RegistroModifiche::riassuntoCorrezioni($this->c->get(RegistroModifiche::class)->correzioni($id));

        $this->assertSame(['Floriana Mantovano', 'Piero Secondo'], $r['chi']);
        $this->assertSame([['chiave' => 'titolo', 'da' => 'Notte dei ricercatori', 'a' => 'Secondo cambio']], $r['campi']);
    }

    // ───── Passo F ─────

    public function testSeLaRigaDelRegistroNonSiScriveLaCorrezioneNonEsiste(): void
    {
        $id = $this->inviata();
        // il registro non riesce a scrivere (AuditLog::registra ritorna false: la query dà -1): la correzione e l'approvazione tornano indietro
        self::$conn->query('DROP TRIGGER IF EXISTS prova_niente_registro');
        $this->assertTrue((bool) self::$conn->query("CREATE TRIGGER prova_niente_registro BEFORE INSERT ON log_attivita FOR EACH ROW BEGIN IF NEW.azione = 'Richieste di pubblicazione: testi corretti' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'prova'; END IF; END"), 'il trigger di prova si crea');
        try {
            $e = $this->servizio()->salva($id, self::FLORIANA, $this->post($id, ['titolo' => 'Titolo senza traccia']), false);
            $this->assertFalse($e['riuscito']);
            $this->assertSame('Notte dei ricercatori', $this->riga($id)['titolo'], 'una correzione senza traccia non deve esistere: il testo di prima è quello che legge il Direttore');

            // con «Salva e approva» vale lo stesso: né correzione né approvazione
            $e = $this->servizio()->salva($id, self::FLORIANA, $this->post($id, ['titolo' => 'Titolo senza traccia']), true);
            $this->assertFalse($e['riuscito']);
            $p = $this->riga($id);
            $this->assertSame(['da_rivedere', 'Notte dei ricercatori'], [$p['stato'], $p['titolo']]);
            $this->assertSame(0, (int) $this->db->valore("SELECT COUNT(*) FROM log_attivita WHERE azione = 'Richieste di pubblicazione: approvata'"));
        } finally {
            self::$conn->query('DROP TRIGGER IF EXISTS prova_niente_registro');
        }
        // tolto il blocco la stessa correzione si salva, con la sua riga nel registro
        $e = $this->servizio()->salva($id, self::FLORIANA, $this->post($id, ['titolo' => 'Titolo senza traccia']), false);
        $this->assertTrue($e['riuscito'], $e['messaggio']);
        $this->assertSame(1, $this->scritture());
    }

    private function campiNuoviDiOgniTipo(int $id): void
    {
        $this->db->esegui("INSERT INTO pubblicazioni_campi (chiave, etichetta, tipo, opzioni, passo, visibile, obbligatorio) VALUES
            ('x_1', 'Livello', 'radio', 'Base, Avanzato', 3, 1, 1), ('x_2', 'Argomenti', 'multicheck', 'Uno, Due, Tre', 3, 1, 0),
            ('x_3', 'Scadenza', 'date', NULL, 3, 1, 0), ('x_4', 'Posti', 'number', NULL, 3, 1, 0)");
        $this->db->esegui('UPDATE pubblicazioni SET campi_extra_json = ? WHERE id = ?', ['{"x_1":"Base","x_2":"Uno, Tre","x_3":"2026-12-24","x_4":"30"}', $id]);
        $this->costruisci();
    }

    public function testApriESalvaSenzaToccareNienteNonCambiaNienteInOgniTipoDiCampoNuovo(): void
    {
        $id = $this->inviata();
        $this->campiNuoviDiOgniTipo($id);
        $prima = $this->db->valore('SELECT campi_extra_json FROM pubblicazioni WHERE id = ?', [$id]);

        // come li rimanda il modulo: la scelta singola è una parola, le caselle multiple sono un elenco
        $e = $this->servizio()->salva($id, self::FLORIANA, $this->post($id, ['x_2' => ['Uno', 'Tre']]), false);

        $this->assertTrue($e['riuscito'], $e['messaggio'] . ' ' . json_encode($e['errori']));
        $this->assertSame(0, $e['cambiati'], 'radio, caselle multiple, data e numero: aperti e salvati uguali non sono una correzione');
        $this->assertSame($prima, $this->db->valore('SELECT campi_extra_json FROM pubblicazioni WHERE id = ?', [$id]));
        $this->assertSame(0, $this->scritture());
        // le stesse caselle spuntate in un altro ordine non sono una correzione
        $e = $this->servizio()->salva($id, self::FLORIANA, $this->post($id, ['x_2' => ['Tre', 'Uno']]), false);
        $this->assertSame(0, $e['cambiati']);
        // e un cambiamento vero in ognuno si vede
        $e = $this->servizio()->salva($id, self::FLORIANA, $this->post($id, ['x_1' => 'Avanzato', 'x_2' => ['Due'], 'x_3' => '2026-12-31', 'x_4' => '45']), false);
        $this->assertTrue($e['riuscito'], $e['messaggio'] . ' ' . json_encode($e['errori']));
        $this->assertSame(4, $e['cambiati']);
        $this->assertSame(['x_1' => 'Avanzato', 'x_2' => 'Due', 'x_3' => '2026-12-31', 'x_4' => '45'], json_decode((string) $this->db->valore('SELECT campi_extra_json FROM pubblicazioni WHERE id = ?', [$id]), true));
    }

    public function testUnaSceltaCheOggiNonEPiuNellElencoResteScelta(): void
    {
        $id = $this->inviata();
        $this->campiNuoviDiOgniTipo($id);
        // chi ha inviato aveva scelto opzioni che l'amministratore ha poi tolto dall'elenco
        $this->db->esegui('UPDATE pubblicazioni SET campi_extra_json = ? WHERE id = ?', ['{"x_1":"Intermedio","x_2":"Uno, Vecchia"}', $id]);
        $json = fn (): array => json_decode((string) $this->db->valore('SELECT campi_extra_json FROM pubblicazioni WHERE id = ?', [$id]), true);

        // il modulo la mostra lo stesso, già scelta: salvando un'altra correzione non si perde e il campo obbligatorio non blocca
        $e = $this->servizio()->salva($id, self::FLORIANA, $this->post($id, ['titolo' => 'Titolo nuovo', 'x_1' => 'Intermedio', 'x_2' => ['Uno', 'Vecchia']]), false);
        $this->assertTrue($e['riuscito'], $e['messaggio'] . ' ' . json_encode($e['errori']));
        $this->assertSame(1, $e['cambiati'], 'solo il titolo: le scelte rimaste spuntate contano come non cambiate');
        $this->assertSame(['x_1' => 'Intermedio', 'x_2' => 'Uno, Vecchia'], array_intersect_key($json(), ['x_1' => 1, 'x_2' => 1]));

        // spuntare un'altra casella tenendo quella vecchia: la nuova entra, la vecchia resta
        $e = $this->servizio()->salva($id, self::FLORIANA, $this->post($id, ['x_1' => 'Intermedio', 'x_2' => ['Uno', 'Due', 'Vecchia']]), false);
        $this->assertTrue($e['riuscito'], $e['messaggio'] . ' ' . json_encode($e['errori']));
        $this->assertSame('Uno, Due, Vecchia', $json()['x_2']);

        // togliere la scelta vecchia è una correzione come un'altra
        $e = $this->servizio()->salva($id, self::FLORIANA, $this->post($id, ['x_1' => 'Intermedio', 'x_2' => ['Uno', 'Due']]), false);
        $this->assertTrue($e['riuscito'], $e['messaggio']);
        $this->assertSame('Uno, Due', $json()['x_2']);

        // scegliere una delle opzioni di oggi al posto di quella vecchia
        $e = $this->servizio()->salva($id, self::FLORIANA, $this->post($id, ['x_1' => 'Base', 'x_2' => ['Uno', 'Due']]), false);
        $this->assertTrue($e['riuscito'], $e['messaggio']);
        $this->assertSame('Base', $json()['x_1']);
    }

    public function testUnaSceltaNuovaChePerNonEdelElencoSiRifiutaEUnCampoObbligatorioSenzaScelteBlocca(): void
    {
        $id = $this->inviata();
        $this->campiNuoviDiOgniTipo($id);
        $this->db->esegui('UPDATE pubblicazioni SET campi_extra_json = ? WHERE id = ?', ['{"x_1":"Intermedio","x_2":"Uno, Vecchia"}', $id]);

        // una scelta inventata, che non è né nell'elenco di oggi né quella vecchia di chi ha inviato
        $e = $this->servizio()->salva($id, self::FLORIANA, $this->post($id, ['x_1' => 'Inventata', 'x_2' => ['Uno', 'Vecchia']]), false);
        $this->assertFalse($e['riuscito']);
        $this->assertArrayHasKey('x_1', $e['errori']);

        // il campo a scelta singola obbligatorio, svuotato, blocca (la scelta vecchia non conta se la persona l'ha tolta)
        $e = $this->servizio()->salva($id, self::FLORIANA, $this->post($id, ['x_1' => '', 'x_2' => ['Uno', 'Vecchia']]), false);
        $this->assertFalse($e['riuscito']);
        $this->assertArrayHasKey('x_1', $e['errori']);
        $this->assertSame(['x_1' => 'Intermedio', 'x_2' => 'Uno, Vecchia'], array_intersect_key(json_decode((string) $this->db->valore('SELECT campi_extra_json FROM pubblicazioni WHERE id = ?', [$id]), true), ['x_1' => 1, 'x_2' => 1]));
        $this->assertSame(0, $this->scritture());
    }

    public function testElencoDellePagineApertoESalvatoUgualeNonCambiaNienteEUnaPaginaNuovaSiAggiunge(): void
    {
        $id = $this->inviata();
        $this->db->esegui("UPDATE impostazioni_sistema SET pubblicazioni_pagine = ? WHERE id = 1", ["Home | https://dibest.unical.it/\nDidattica | https://dibest.unical.it/didattica"]);
        $this->db->esegui('UPDATE pubblicazioni SET url_docente = ? WHERE id = ?', ["https://dibest.unical.it/\nhttps://dibest.unical.it/una-pagina-scritta-a-mano", $id]);
        $this->costruisci();
        // come la pagina le mostra: le pagine dell'elenco spuntate, le altre in «Altra pagina»
        $apertoUguale = ['pagine_scelte' => ['https://dibest.unical.it/'], 'altra_pagina' => 'https://dibest.unical.it/una-pagina-scritta-a-mano'];

        $e = $this->servizio()->salva($id, self::FLORIANA, $this->post($id, $apertoUguale), false);
        $this->assertTrue($e['riuscito'], $e['messaggio'] . ' ' . json_encode($e['errori']));
        $this->assertSame(0, $e['cambiati']);
        $this->assertSame("https://dibest.unical.it/\nhttps://dibest.unical.it/una-pagina-scritta-a-mano", $this->riga($id)['url_docente']);

        // in un altro ordine, o con la stessa pagina scritta due volte, non è una correzione
        $e = $this->servizio()->salva($id, self::FLORIANA, $this->post($id, ['pagine_scelte' => ['https://dibest.unical.it/', 'https://dibest.unical.it/'], 'altra_pagina' => 'https://dibest.unical.it/una-pagina-scritta-a-mano']), false);
        $this->assertSame(0, $e['cambiati']);

        // si spunta anche «Didattica»: la pagina scritta a mano resta
        $e = $this->servizio()->salva($id, self::FLORIANA, $this->post($id, ['pagine_scelte' => ['https://dibest.unical.it/', 'https://dibest.unical.it/didattica']] + $apertoUguale), false);
        $this->assertTrue($e['riuscito'], $e['messaggio'] . ' ' . json_encode($e['errori']));
        $this->assertSame(1, $e['cambiati']);
        $this->assertSame(['https://dibest.unical.it/', 'https://dibest.unical.it/didattica', 'https://dibest.unical.it/una-pagina-scritta-a-mano'], preg_split('/\s+/', trim((string) $this->riga($id)['url_docente'])));

        // una pagina di un altro sito non passa (come nel modulo di chi invia)
        $e = $this->servizio()->salva($id, self::FLORIANA, $this->post($id, ['altra_pagina' => 'https://www.altrosito.example/x']), false);
        $this->assertFalse($e['riuscito']);
        $this->assertArrayHasKey('url_docente', $e['errori']);
    }
}
