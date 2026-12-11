<?php

declare(strict_types=1);

namespace Tests\Integration\Pubblicazioni;

use App\Core\Container;
use App\Core\Database;
use App\Core\IndirizzoClient;
use App\Core\Orologio;
use App\Core\Schema\Definizioni;
use App\Core\Sito;
use App\Infrastructure\Mail\Mailer;
use App\Infrastructure\Storage\Upload;
use App\Pubblicazioni\AllegatiPubblicazioni;
use App\Pubblicazioni\ApprovazionePubblicazioni;
use App\Pubblicazioni\NotifichePubblicazioni;
use App\Pubblicazioni\PersonePubblicazioni;
use App\Pubblicazioni\PubblicazioniRepository;
use App\Pubblicazioni\ServizioPubblicazioni;
use RuntimeException;
use Tests\Doppi\ClientFinto;
use Tests\Doppi\FileDiProva;
use Tests\Doppi\MailerFinto;
use Tests\Doppi\OrologioFisso;
use Tests\Integration\DatabaseDiProva;

/**
 * Richieste di pubblicazione, passo R2: le email dell'invio (avviso all'ufficio comunicazione e ricevuta al docente, mai fatali) e lo scaricamento dei
 * file (solo il docente che ha inviato la richiesta e gli amministratori).
 */
final class NotificheEScaricoTest extends DatabaseDiProva
{
    private const ADMIN = ['id' => 1, 'nome' => 'Ada', 'cognome' => 'Admin', 'ruolo_id' => 1, 'ruoli_secondari' => ''];
    private const DOCENTE = ['id' => 3, 'nome' => 'Maria', 'cognome' => 'Rossi', 'email' => 'maria.rossi@unical.it', 'ruolo_id' => 5, 'ruoli_secondari' => '6'];
    private const ALTRO_DOCENTE = ['id' => 8, 'nome' => 'Paolo', 'cognome' => 'Bianchi', 'email' => 'paolo.bianchi@unical.it', 'ruolo_id' => 5, 'ruoli_secondari' => '6'];
    private const STUDENTE = ['id' => 2, 'nome' => 'Luca', 'cognome' => 'Studente', 'ruolo_id' => 3, 'ruoli_secondari' => '', 'matricola_studente' => '123'];
    /** Le persone della lista «Chi lavora» di partenza, nell'ordine in cui ricevono. */
    private const UFFICIO = ['gianni.ufficio@unical.it', 'silvana.ufficio@unical.it'];

    private Container $c;
    private MailerFinto $mailer;
    private string $cartella;
    private string $registroErrori = '';
    private string|false $erroriPrima = '';

    protected function tabelle(): array
    {
        return [
            'pubblicazioni' => Definizioni::tabelle()['pubblicazioni'],
            'pubblicazioni_allegati' => Definizioni::tabelle()['pubblicazioni_allegati'],
            'pubblicazioni_campi' => Definizioni::tabelle()['pubblicazioni_campi'],
            'pubblicazioni_persone' => Definizioni::tabelle()['pubblicazioni_persone'],
            'personale_ateneo' => Definizioni::tabelle()['personale_ateneo'],
            'utenti' => 'CREATE TABLE utenti (id INT PRIMARY KEY, nome VARCHAR(100), cognome VARCHAR(100) DEFAULT NULL, email VARCHAR(190), persona_id VARCHAR(80) DEFAULT NULL)',
            'ruoli' => 'CREATE TABLE ruoli (id INT PRIMARY KEY, nome VARCHAR(100))',
            'log_attivita' => 'CREATE TABLE log_attivita (id INT AUTO_INCREMENT PRIMARY KEY, utente_id INT DEFAULT NULL, azione VARCHAR(255) NOT NULL, dettagli_json TEXT DEFAULT NULL, indirizzo_ip VARCHAR(45) DEFAULT NULL, data_ora DATETIME DEFAULT CURRENT_TIMESTAMP)',
            'impostazioni_sistema' => "CREATE TABLE impostazioni_sistema (id INT PRIMARY KEY, pubblicazioni_email_notifica VARCHAR(500) NOT NULL DEFAULT 'comunicazione.dibest@unical.it', pubblicazioni_approvazione_attiva TINYINT(1) NOT NULL DEFAULT 0)",
        ];
    }

    protected function setUp(): void
    {
        if (self::$conn !== null) {
            self::$conn->query('DROP TABLE IF EXISTS `pubblicazioni_allegati`'); // punta a pubblicazioni (chiave esterna): va tolta per prima
        }
        parent::setUp();
        $this->db->esegui("INSERT INTO ruoli (id, nome) VALUES (6, 'Docenti')");
        $this->db->esegui('INSERT INTO impostazioni_sistema (id) VALUES (1)');
        foreach ([['P-GIA', 'Gianni'], ['P-SIL', 'Silvana']] as [$persona, $nome]) {
            $this->db->esegui('INSERT INTO personale_ateneo (id, nome, cognome, email, attivo) VALUES (?, ?, ?, ?, 1)', [$persona, $nome, 'Ufficio', strtolower($nome) . '.ufficio@unical.it']);
            $this->db->esegui("INSERT INTO pubblicazioni_persone (ruolo, persona_id, nominativo, aggiunta_il) VALUES ('ufficio', ?, ?, NOW())", [$persona, $nome . ' Ufficio']);
        }
        $this->cartella = 'cache/prove_pubblicazioni_' . bin2hex(random_bytes(4)) . '/';
        $this->mailer = new MailerFinto();
        $this->costruisci($this->mailer);
        // gli errori delle email vanno solo nel log: qui il log è un file a parte, così li si può anche leggere
        $this->registroErrori = (string) tempnam(sys_get_temp_dir(), 'log');
        $this->erroriPrima = ini_set('error_log', $this->registroErrori);
    }

    protected function tearDown(): void
    {
        FileDiProva::pulisci();
        $dir = dirname(__DIR__, 3) . '/' . $this->cartella;
        foreach (glob($dir . '{,.}*', GLOB_BRACE) ?: [] as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
        @rmdir($dir);
        if ($this->erroriPrima !== false) {
            ini_set('error_log', (string) $this->erroriPrima);
        }
        @unlink($this->registroErrori);
    }

    private function costruisci(Mailer $mailer): void
    {
        $c = new Container();
        $c->istanza(Container::class, $c);
        $c->istanza(Database::class, $this->db);
        $c->istanza(Orologio::class, new OrologioFisso('2026-11-19 10:00:00'));
        $c->istanza(IndirizzoClient::class, new ClientFinto());
        $c->istanza(Sito::class, new Sito(dirname(__DIR__, 3), 'https://portale.test/eventi'));
        $c->istanza(Mailer::class, $mailer);
        $c->set(AllegatiPubblicazioni::class, fn (Container $c): AllegatiPubblicazioni => new AllegatiPubblicazioni($c->get(Upload::class), $c->get(Sito::class), $this->cartella, false));
        $this->c = $c;
    }

    private function servizio(): ServizioPubblicazioni
    {
        return $this->c->get(ServizioPubblicazioni::class);
    }

    /** @param array<string, mixed> $cambi @return array<string, mixed> */
    private function dati(array $cambi = []): array
    {
        return array_merge([
            'data_evento' => '2026-12-05', 'url_docente' => 'https://www.unical.it/eventi/notte', 'altri_link_docente' => "https://a.unical.it/1\nhttps://b.unical.it/2",
            'titolo' => 'Notte dei ricercatori', 'sottotitolo' => 'Laboratori aperti', 'contenuto' => '<p>Il testo completo.</p>', 'descrizione' => '<p>Una serata di <b>laboratori</b>.</p>',
            'modalita' => 'mista', 'per_cittadinanza' => '1', 'per_studenti' => '1', 'note' => 'Serve la sala grande', 'tag' => 'DIBEST, notizie',
            'data_inizio_pubblicazione' => '2026-11-20', 'social_testo' => 'Vieni alla Notte dei ricercatori',
        ], $cambi);
    }

    /** @param array<string, mixed> $utente */
    private function invia(array $utente = self::DOCENTE, array $cambi = []): int
    {
        $esito = $this->servizio()->invia($utente, $this->dati($cambi), ['locandina' => [FileDiProva::png('Locandina notte.png')], 'immagini' => [FileDiProva::png('anteprima.png')]]);
        $this->assertSame([], $esito['errori']);

        return $esito['id'];
    }

    public function testLeEmailVannoAChiLavoraConTuttiICampiENonAgliIndirizziSalvatiPrima(): void
    {
        $this->db->esegui('UPDATE impostazioni_sistema SET pubblicazioni_email_notifica = ? WHERE id = 1', ['vecchio@unical.it, comunicazione.dibest@unical.it']);
        $id = $this->invia();

        $a = array_column($this->mailer->inviate, null, 'a');
        $this->assertSame([...self::UFFICIO, 'maria.rossi@unical.it'], array_keys($a), 'due avvisi a chi lavora e una ricevuta al docente, nessuno all\'indirizzo salvato');

        // avviso all'ufficio
        $avviso = $a[self::UFFICIO[0]];
        $this->assertSame('Richiesta di pubblicazione: Notte dei ricercatori', $avviso['oggetto']);
        foreach (['Rossi Maria', 'maria.rossi@unical.it', '05/12/2026', 'Mista', 'https://www.unical.it/eventi/notte', 'https://a.unical.it/1', 'https://b.unical.it/2',
            'Notte dei ricercatori', 'Laboratori aperti', 'Cittadinanza, Studenti universitari', 'Locandina notte.png', 'Social_Notte_dei_ricercatori.jpg', 'anteprima.png', 'DIBEST, notizie', '20/11/2026', 'Serve la sala grande'] as $atteso) {
            $this->assertStringContainsString($atteso, $avviso['corpo'], $atteso);
        }
        $this->assertStringContainsString('<p>Il testo completo.</p>', $avviso['corpo'], 'il contenuto con i suoi paragrafi');
        $this->assertStringNotContainsString('Breve descrizione', $avviso['corpo'], 'il campo non c\'è più');
        $this->assertStringContainsString("href='https://portale.test/eventi/admin/pubblicazioni.php?id=$id'", $avviso['corpo'], 'pulsante alla scheda nel pannello');
        $this->assertSame([], $avviso['allegati'], 'i file non si allegano: si scaricano dalla scheda');
        $this->assertSame($avviso['corpo'], $a[self::UFFICIO[1]]['corpo']);

        // ricevuta al docente, con la copia di quanto ha inviato
        $ricevuta = $a['maria.rossi@unical.it'];
        $this->assertStringContainsString('Notte dei ricercatori', $ricevuta['oggetto']);
        foreach (['Maria', 'Laboratori aperti', 'Locandina notte.png', '05/12/2026', 'Serve la sala grande', 'non si può modificare'] as $atteso) {
            $this->assertStringContainsString($atteso, $ricevuta['corpo'], $atteso);
        }
        $this->assertStringContainsString('mailto:comunicazione.dibest@unical.it', $ricevuta['corpo'], 'per correzioni: sempre l\'ufficio comunicazione');
        $this->assertStringNotContainsString('vecchio@unical.it', $ricevuta['corpo']);
        $this->assertSame([], $ricevuta['allegati']);
    }

    public function testConChiLavoraVuotoNessunAvvisoEIlMotivoRestaNelLog(): void
    {
        $this->db->esegui('DELETE FROM pubblicazioni_persone');
        $this->invia();
        $this->assertSame(['maria.rossi@unical.it'], array_column($this->mailer->inviate, 'a'), 'solo la ricevuta: nessun indirizzo di riserva');
        $this->assertStringContainsString('nella lista «Chi lavora» nessuno ha un indirizzo email valido', (string) file_get_contents($this->registroErrori));
    }

    public function testDopoLApprovazioneLAvvisoVaSoloAChiLavora(): void
    {
        $this->db->esegui('INSERT INTO utenti (id, nome, email) VALUES (?, ?, ?)', [self::DOCENTE['id'], 'Maria', self::DOCENTE['email']]);
        $id = $this->invia();
        $this->db->esegui('UPDATE pubblicazioni SET decisa_il = ?, decisa_da = 10 WHERE id = ?', ['2026-11-19 10:30:00', $id]);
        $decisa = function () use ($id): array {
            $this->mailer->inviate = [];
            $this->c->get(NotifichePubblicazioni::class)->richiestaDecisa($id, ['id' => 10, 'nome' => 'Dario', 'cognome' => 'Direttore', 'persona_id' => 'P-DIR'], 'da_decidere');

            return array_column($this->mailer->inviate, null, 'a');
        };

        $a = $decisa();
        $this->assertSame([...self::UFFICIO, 'maria.rossi@unical.it'], array_keys($a), 'nessuna email all\'indirizzo salvato nel database (quello di partenza della colonna)');
        $this->assertStringContainsString('mailto:comunicazione.dibest@unical.it', $a['maria.rossi@unical.it']['corpo']);

        $this->db->esegui('DELETE FROM pubblicazioni_persone');
        $this->assertSame(['maria.rossi@unical.it'], array_keys($decisa()));
        $this->assertStringContainsString('nessun avviso all\'ufficio', (string) file_get_contents($this->registroErrori));
    }

    /**
     * Il giro delle email dei tre passaggi: una richiesta di Maria per la Cittadinanza. Primo approvatore Paola (Cittadinanza) e Piero (Docenti: non la riguarda), chi controlla Rita,
     * Direttori Dario e Vittorio, per conoscenza Anna, ufficio Gianni e Silvana. Con l'approvazione accesa la richiesta nasce dal primo approvatore.
     *
     * @return array{id: int, decide: \Closure} «decide» fa decidere un passaggio (utente, fase, true = approva) e ritorna le email partite, per indirizzo
     */
    private function giroTre(): array
    {
        foreach ([['P-PRI', 'Paola', 13], ['P-PR2', 'Piero', 14], ['P-REV', 'Rita', 15], ['P-DIR', 'Dario', 10], ['P-VIC', 'Vittorio', 16], ['P-ANN', 'Anna', null]] as [$persona, $nome, $account]) {
            $this->db->esegui('INSERT INTO personale_ateneo (id, nome, cognome, email, attivo) VALUES (?, ?, ?, ?, 1)', [$persona, $nome, 'Prova', strtolower($nome) . '@unical.it']);
            if ($account !== null) {
                $this->db->esegui('INSERT INTO utenti (id, nome, cognome, email, persona_id) VALUES (?, ?, ?, ?, ?)', [$account, $nome, 'Prova', strtolower($nome) . '@unical.it', $persona]);
            }
        }
        $this->db->esegui('INSERT INTO utenti (id, nome, email) VALUES (?, ?, ?)', [self::DOCENTE['id'], 'Maria', self::DOCENTE['email']]);
        $this->db->esegui('UPDATE impostazioni_sistema SET pubblicazioni_approvazione_attiva = 1 WHERE id = 1');
        $this->costruisci($this->mailer);
        $persone = $this->c->get(PersonePubblicazioni::class);
        foreach ([['approvatore', 'P-PRI', ['per_cittadinanza']], ['approvatore', 'P-PR2', ['per_docenti']], ['revisore', 'P-REV', []], ['direttore', 'P-DIR', []], ['direttore', 'P-VIC', []], ['conoscenza', 'P-ANN', []]] as [$ruolo, $persona, $voci]) {
            $this->assertTrue($persone->aggiungi($ruolo, $persona, 1, $voci)->riuscito);
        }
        $id = $this->invia();
        $utenti = ['P-PRI' => [13, 'Paola'], 'P-REV' => [15, 'Rita'], 'P-DIR' => [10, 'Dario'], 'P-VIC' => [16, 'Vittorio']];

        return [
            'id' => $id,
            'decide' => function (string $persona, string $fase, bool $approva) use ($id, $utenti): array {
                $utente = ['id' => $utenti[$persona][0], 'nome' => $utenti[$persona][1], 'cognome' => 'Prova', 'persona_id' => $persona, 'ruolo_id' => 4, 'ruoli_secondari' => ''];
                $esito = $approva ? $this->c->get(ApprovazionePubblicazioni::class)->approva($id, $utente, $fase)
                    : $this->c->get(ApprovazionePubblicazioni::class)->respingi($id, $utente, 'Manca la data di fine', $fase);
                $this->assertTrue($esito->riuscito, $esito->messaggio);
                $this->mailer->inviate = [];
                $this->c->get(NotifichePubblicazioni::class)->richiestaDecisa($id, $utente, $fase);

                return array_column($this->mailer->inviate, null, 'a');
            },
        ];
    }

    public function testNascendoInAttesaLaRichiestaVaSoloAlPrimoApprovatoreCollegatoEChiHaInviatoHaLaRicevutaDiAttesa(): void
    {
        $this->giroTre();
        $a = array_column($this->mailer->inviate, null, 'a');

        $this->assertSame(['paola@unical.it', 'maria.rossi@unical.it'], array_keys($a), 'niente a Piero (altra voce), né all\'ufficio, né al Direttore');
        $this->assertStringContainsString('Apri e approva', $a['paola@unical.it']['corpo']);
        $this->assertStringContainsString('approva_pubblicazioni.php?id=', $a['paola@unical.it']['corpo']);
        $this->assertStringContainsString('Notte dei ricercatori', $a['paola@unical.it']['oggetto']);
        $this->assertStringContainsString('in attesa di approvazione', $a['maria.rossi@unical.it']['corpo']);
        $this->assertStringNotContainsString('{{', $a['paola@unical.it']['corpo']);
    }

    public function testIlPrimoOkVaAChiControllaEAgliAltriPrimiApprovatoriDelleStesseVoci(): void
    {
        $g = $this->giroTre();
        // un altro primo approvatore della Cittadinanza: riceve «già fatto da un altro», non la richiesta di nuovo
        $this->db->esegui('INSERT INTO personale_ateneo (id, nome, cognome, email, attivo) VALUES (?, ?, ?, ?, 1)', ['P-PR3', 'Pia', 'Prova', 'pia@unical.it']);
        $this->assertTrue($this->c->get(PersonePubblicazioni::class)->aggiungi('approvatore', 'P-PR3', 1, ['per_cittadinanza', 'per_docenti'])->riuscito);

        $a = $g['decide']('P-PRI', 'da_approvare', true);

        $this->assertSame(['rita@unical.it', 'pia@unical.it'], array_keys($a), 'chi controlla, poi l\'altro primo approvatore; non Piero, non chi ha inviato, non l\'ufficio');
        $this->assertStringContainsString('Apri e controlla', $a['rita@unical.it']['corpo']);
        $this->assertStringContainsString('Il primo ok è di Paola Prova', $a['rita@unical.it']['corpo'], 'chi controlla legge chi ha già fatto il primo passaggio');
        $this->assertStringContainsString('ha già deciso', $a['pia@unical.it']['corpo']);
        $this->assertStringNotContainsString('Apri e controlla', $a['pia@unical.it']['corpo']);
        foreach ($a as $m) {
            $this->assertStringNotContainsString('{{', $m['corpo']);
        }
    }

    public function testIlControlloVaAiDirettoriEAlleAltrePersoneCheControllano(): void
    {
        $g = $this->giroTre();
        $this->db->esegui('INSERT INTO personale_ateneo (id, nome, cognome, email, attivo) VALUES (?, ?, ?, ?, 1)', ['P-RE2', 'Ruggero', 'Prova', 'ruggero@unical.it']);
        $this->assertTrue($this->c->get(PersonePubblicazioni::class)->aggiungi('revisore', 'P-RE2', 1)->riuscito);
        $g['decide']('P-PRI', 'da_approvare', true);

        $a = $g['decide']('P-REV', 'da_rivedere', true);

        $this->assertSame(['dario@unical.it', 'vittorio@unical.it', 'ruggero@unical.it'], array_keys($a));
        $this->assertStringContainsString('Apri e approva', $a['dario@unical.it']['corpo']);
        $this->assertStringContainsString('Il primo ok è di Paola Prova', $a['dario@unical.it']['corpo']);
        $this->assertStringContainsString('ha controllata Rita Prova', $a['dario@unical.it']['corpo'], 'il Direttore legge chi ha controllato');
        $this->assertStringContainsString('ha già deciso', $a['ruggero@unical.it']['corpo']);
    }

    public function testApprovataDalDirettoreChiHaInviatoRiceveSoloAllaFineEPartonoUfficioEConoscenza(): void
    {
        $g = $this->giroTre();
        $g['decide']('P-PRI', 'da_approvare', true);
        $g['decide']('P-REV', 'da_rivedere', true);

        $a = $g['decide']('P-DIR', 'da_decidere', true);

        $this->assertSame([...self::UFFICIO, 'maria.rossi@unical.it', 'vittorio@unical.it', 'anna@unical.it'], array_keys($a), 'ufficio, chi ha inviato, l\'altro Direttore, chi è informato; non Dario che ha deciso');
        $ufficio = $a[self::UFFICIO[0]]['corpo'];
        $this->assertStringContainsString('È stata approvata da Dario Prova il 19/11/2026', $ufficio);
        $this->assertStringContainsString('ed è già nel file Excel', $ufficio);
        $this->assertStringContainsString('Il primo ok è di Paola Prova', $ufficio);
        $this->assertStringContainsString('ha controllata Rita Prova', $ufficio);
        $this->assertStringContainsString('è stata approvata', $a['maria.rossi@unical.it']['corpo']);
        $this->assertStringNotContainsString('admin/pubblicazioni.php', $a['anna@unical.it']['corpo'], 'per conoscenza: nessun collegamento');
        foreach ($a as $m) {
            $this->assertStringNotContainsString('{{', $m['corpo']);
        }
    }

    public function testRespintaInUnPassaggioChiHaInviatoRiceveIlMotivoEGliAltriDelPassaggioUnAvviso(): void
    {
        $g = $this->giroTre();
        $g['decide']('P-PRI', 'da_approvare', true);

        $a = $g['decide']('P-REV', 'da_rivedere', false);

        $this->assertSame(['maria.rossi@unical.it'], array_keys($a), 'chi ha inviato; nessun altro che controlla; né ufficio né Direttore');
        $this->assertStringContainsString('Manca la data di fine', $a['maria.rossi@unical.it']['corpo'], 'il motivo');
        $this->assertStringContainsString('respinta', $a['maria.rossi@unical.it']['oggetto'] . $a['maria.rossi@unical.it']['corpo']);
    }

    public function testSenzaNessunoCheControllaNeIlPrimoApprovatoreLaRichiestaVaSubitoAlDirettore(): void
    {
        $this->db->esegui('INSERT INTO personale_ateneo (id, nome, cognome, email, attivo) VALUES (?, ?, ?, ?, 1)', ['P-DIR', 'Dario', 'Prova', 'dario@unical.it']);
        $this->db->esegui("INSERT INTO utenti (id, nome, cognome, email, persona_id) VALUES (10, 'Dario', 'Prova', 'dario@unical.it', 'P-DIR')");
        $this->db->esegui('INSERT INTO utenti (id, nome, email) VALUES (?, ?, ?)', [self::DOCENTE['id'], 'Maria', self::DOCENTE['email']]);
        $this->db->esegui('UPDATE impostazioni_sistema SET pubblicazioni_approvazione_attiva = 1 WHERE id = 1');
        $this->costruisci($this->mailer);
        $this->assertTrue($this->c->get(PersonePubblicazioni::class)->aggiungi('direttore', 'P-DIR', 1)->riuscito);

        $this->invia();

        $a = array_column($this->mailer->inviate, null, 'a');
        $this->assertSame(['dario@unical.it', 'maria.rossi@unical.it'], array_keys($a), 'il Direttore subito, senza passare dagli altri; più la ricevuta');
        $this->assertStringContainsString('Apri e approva', $a['dario@unical.it']['corpo']);
    }

    public function testIlTestoDellaRichiestaNonPuoIntrodurreHtml(): void
    {
        $this->invia(self::DOCENTE, ['titolo' => 'Titolo <script>alert(1)</script> & ok', 'note' => '<img src=x onerror=alert(1)>']);
        $corpo = $this->mailer->inviate[0]['corpo'];
        $this->assertStringNotContainsString('<script>', $corpo);
        $this->assertStringNotContainsString('<img', $corpo);
        $this->assertStringContainsString('&lt;img', $corpo);
    }

    public function testUnErroreDelMailerNonAnnullaLaRichiesta(): void
    {
        $this->costruisci(new class () implements Mailer {
            public function invia(string $a, string $oggetto, string $corpoHtml, ?string $colore = null, array $allegati = []): bool
            {
                return false;
            }

            public function ultimoErrore(): string
            {
                return 'server di posta non raggiungibile';
            }
        });
        $id = $this->invia();
        $this->assertGreaterThan(0, $id);
        $this->assertSame(1, (int) $this->db->valore('SELECT COUNT(*) FROM pubblicazioni'));
        $this->assertSame(3, (int) $this->db->valore('SELECT COUNT(*) FROM pubblicazioni_allegati'), 'locandina, copertina per i social e immagine');
        $this->assertStringContainsString('server di posta non raggiungibile', (string) file_get_contents($this->registroErrori), 'l\'errore resta nel log');
    }

    public function testUnMailerCheLanciaEccezioniNonAnnullaLaRichiesta(): void
    {
        $this->costruisci(new class () implements Mailer {
            public function invia(string $a, string $oggetto, string $corpoHtml, ?string $colore = null, array $allegati = []): bool
            {
                throw new RuntimeException('connessione SMTP caduta');
            }

            public function ultimoErrore(): string
            {
                return '';
            }
        });
        $id = $this->invia();
        $this->assertSame('ricevuta', $this->c->get(PubblicazioniRepository::class)->perId($id)['stato']);
        $this->assertStringContainsString('connessione SMTP caduta', (string) file_get_contents($this->registroErrori));
    }

    public function testSenzaEmailDelDocenteParteSoloLAvviso(): void
    {
        $this->invia(['id' => 3, 'nome' => 'Maria', 'cognome' => 'Rossi', 'email' => '', 'ruolo_id' => 5, 'ruoli_secondari' => '6']);
        $this->assertSame(self::UFFICIO, array_column($this->mailer->inviate, 'a'));
        $this->assertStringContainsString('chi ha inviato la richiesta non ha un indirizzo email valido', (string) file_get_contents($this->registroErrori), 'il motivo resta nel log');
    }

    public function testConErroriNonPartonoEmail(): void
    {
        $esito = $this->servizio()->invia(self::DOCENTE, $this->dati(['sottotitolo' => str_repeat('x', 76)]), ['locandina' => [FileDiProva::png('locandina.png')]]);
        $this->assertSame(0, $esito['id']);
        $this->assertSame([], $this->mailer->inviate);
        $this->servizio()->invia(self::STUDENTE, $this->dati(), ['locandina' => [FileDiProva::png('locandina.png')]]);
        $this->assertSame([], $this->mailer->inviate, 'nemmeno per chi non è docente');
    }

    public function testLoScaricamentoSoloAlProprietarioEAgliAmministratori(): void
    {
        $id = $this->invia();
        $repo = $this->c->get(PubblicazioniRepository::class);
        [$pdf, , $png] = $repo->allegati($id); // locandina, copertina per i social, immagine

        $f = $this->servizio()->fileDaScaricare(self::DOCENTE, $id, (int) $pdf['id']);
        $this->assertNotNull($f, 'il docente che ha inviato la richiesta scarica');
        $this->assertSame(['Locandina_Notte_dei_ricercatori.png', 'png'], [$f['nome'], $f['estensione']], 'la locandina si scarica come Locandina_<titolo breve>');
        $this->assertSame('anteprima.png', $this->servizio()->fileDaScaricare(self::DOCENTE, $id, (int) $png['id'])['nome'] ?? '', 'gli altri file mantengono il nome con cui sono stati caricati');
        $this->assertFileExists($f['percorso']);
        $this->assertNotNull($this->servizio()->fileDaScaricare(self::DOCENTE, $id, (int) $png['id']));

        $this->assertNull($this->servizio()->fileDaScaricare(self::ALTRO_DOCENTE, $id, (int) $pdf['id']), 'un altro docente no');
        $this->assertNull($this->servizio()->fileDaScaricare(self::STUDENTE, $id, (int) $pdf['id']), 'uno studente no');
        $this->assertNull($this->servizio()->fileDaScaricare(null, $id, (int) $pdf['id']), 'senza accesso no');
        $this->assertNotNull($this->servizio()->fileDaScaricare(self::ADMIN, $id, (int) $pdf['id']), 'gli amministratori sì');
    }

    public function testLoScaricamentoNonSiInganna(): void
    {
        $id = $this->invia();
        $altra = $this->invia(self::ALTRO_DOCENTE);
        $repo = $this->c->get(PubblicazioniRepository::class);
        $fileDellAltra = $repo->allegati($altra)[0];

        $this->assertNull($this->servizio()->fileDaScaricare(self::DOCENTE, $id, (int) $fileDellAltra['id']), 'un file di un\'altra richiesta non si scarica con l\'id della propria');
        $this->assertNull($this->servizio()->fileDaScaricare(self::DOCENTE, $id, 999999), 'file inesistente');
        $this->assertNull($this->servizio()->fileDaScaricare(self::DOCENTE, 999999, 1), 'richiesta inesistente');

        // un percorso che esce dalla cartella degli allegati non si serve, nemmeno con la riga giusta
        $mio = $repo->allegati($id)[0];
        $this->db->esegui('UPDATE pubblicazioni_allegati SET percorso = ? WHERE id = ?', ['config.php', (int) $mio['id']]);
        $this->assertNull($this->servizio()->fileDaScaricare(self::ADMIN, $id, (int) $mio['id']));
        $this->db->esegui('UPDATE pubblicazioni_allegati SET percorso = ? WHERE id = ?', [$this->cartella . '../config.php', (int) $mio['id']]);
        $this->assertNull($this->servizio()->fileDaScaricare(self::ADMIN, $id, (int) $mio['id']));
    }

    public function testChiVedeLaRichiesta(): void
    {
        $id = $this->invia();
        $p = $this->c->get(PubblicazioniRepository::class)->perId($id);
        $this->assertTrue($this->servizio()->puoVedere(self::DOCENTE, $p));
        $this->assertTrue($this->servizio()->puoVedere(self::ADMIN, $p));
        $this->assertFalse($this->servizio()->puoVedere(self::ALTRO_DOCENTE, $p));
        $this->assertFalse($this->servizio()->puoVedere(null, $p));
        // una riga a mano non ha un docente proprietario: la vedono solo gli amministratori
        $manuale = $this->servizio()->creaManuale(['data_evento' => '2026-12-01', 'richiedente' => 'Ufficio', 'titolo' => 'A mano'], self::ADMIN, ['locandina' => [FileDiProva::pdf()]]);
        $riga = $this->c->get(PubblicazioniRepository::class)->perId($manuale['id']);
        $this->assertFalse($this->servizio()->puoVedere(self::DOCENTE, $riga));
        $this->assertTrue($this->servizio()->puoVedere(self::ADMIN, $riga));
    }
}
