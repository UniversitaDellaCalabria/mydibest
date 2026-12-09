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
use App\Pubblicazioni\NotifichePubblicazioni;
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
            'pubblicazioni_persone' => Definizioni::tabelle()['pubblicazioni_persone'],
            'personale_ateneo' => Definizioni::tabelle()['personale_ateneo'],
            'utenti' => 'CREATE TABLE utenti (id INT PRIMARY KEY, nome VARCHAR(100), cognome VARCHAR(100) DEFAULT NULL, email VARCHAR(190), persona_id VARCHAR(80) DEFAULT NULL)',
            'ruoli' => 'CREATE TABLE ruoli (id INT PRIMARY KEY, nome VARCHAR(100))',
            'log_attivita' => 'CREATE TABLE log_attivita (id INT AUTO_INCREMENT PRIMARY KEY, utente_id INT DEFAULT NULL, azione VARCHAR(255) NOT NULL, dettagli_json TEXT DEFAULT NULL, indirizzo_ip VARCHAR(45) DEFAULT NULL, data_ora DATETIME DEFAULT CURRENT_TIMESTAMP)',
            'impostazioni_sistema' => "CREATE TABLE impostazioni_sistema (id INT PRIMARY KEY, pubblicazioni_email_notifica VARCHAR(500) NOT NULL DEFAULT 'comunicazione.dibest@unical.it')",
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
            $this->c->get(NotifichePubblicazioni::class)->richiestaDecisa($id, ['id' => 10, 'nome' => 'Dario', 'cognome' => 'Direttore', 'persona_id' => 'P-DIR']);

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
     * Il giro delle email dell'approvazione e dell'inoltro: una richiesta di Maria, approvata da Dario (con Vittorio altro approvatore), con Anna «informata».
     *
     * @return array{id: int, decisa: \Closure, inoltrata: \Closure} «decisa» e «inoltrata» ritornano le email partite, per indirizzo
     */
    private function giro(bool $conInoltro): array
    {
        foreach ([['P-DIR', 'Dario', 'approvatore'], ['P-VIC', 'Vittorio', 'approvatore'], ['P-ANN', 'Anna', 'conoscenza'], ['P-FLO', 'Floriana', $conInoltro ? 'inoltro' : null]] as [$persona, $nome, $ruolo]) {
            $this->db->esegui('INSERT INTO personale_ateneo (id, nome, cognome, email, attivo) VALUES (?, ?, ?, ?, 1)', [$persona, $nome, 'Prova', strtolower($nome) . '@unical.it']);
            if ($ruolo !== null) {
                $this->db->esegui('INSERT INTO pubblicazioni_persone (ruolo, persona_id, nominativo, aggiunta_il) VALUES (?, ?, ?, NOW())', [$ruolo, $persona, $nome . ' Prova']);
            }
        }
        $this->db->esegui('INSERT INTO utenti (id, nome, email) VALUES (?, ?, ?)', [self::DOCENTE['id'], 'Maria', self::DOCENTE['email']]);
        $this->db->esegui("INSERT INTO utenti (id, nome, cognome, email, persona_id) VALUES (10, 'Dario', 'Direttore', 'dario@unical.it', 'P-DIR')");
        $id = $this->invia();
        $stato = $conInoltro ? 'da_inoltrare' : 'ricevuta';
        $this->db->esegui('UPDATE pubblicazioni SET stato = ?, decisa_il = ?, decisa_da = 10 WHERE id = ?', [$stato, '2026-11-19 10:30:00', $id]);
        $partite = function (callable $manda): array {
            $this->mailer->inviate = [];
            $manda();

            return array_column($this->mailer->inviate, null, 'a');
        };

        return [
            'id' => $id,
            'decisa' => fn (): array => $partite(fn () => $this->c->get(NotifichePubblicazioni::class)->richiestaDecisa($id, ['id' => 10, 'nome' => 'Dario', 'cognome' => 'Direttore', 'persona_id' => 'P-DIR'])),
            'inoltrata' => fn (): array => $partite(fn () => $this->c->get(NotifichePubblicazioni::class)->richiestaInoltrata($id, ['id' => 11, 'nome' => 'Floriana', 'cognome' => 'Mantovano', 'persona_id' => 'P-FLO'])),
        ];
    }

    public function testSenzaNessunoCheInoltraLApprovazioneMandaTuttoComePrima(): void
    {
        $g = $this->giro(false);
        $a = $g['decisa']();

        $this->assertSame([...self::UFFICIO, 'maria.rossi@unical.it', 'vittorio@unical.it', 'anna@unical.it'], array_keys($a));
        $this->assertStringContainsString('È stata approvata da Dario Direttore il 19/11/2026 alle 10:30.', $a[self::UFFICIO[0]]['corpo']);
        $this->assertStringNotContainsString('inoltrata', $a[self::UFFICIO[0]]['corpo']);
        $this->assertStringNotContainsString('inoltrata', $a['anna@unical.it']['corpo']);
        $this->assertStringNotContainsString('{{', $a['anna@unical.it']['corpo'], 'nessun segnaposto rimasto');
        $this->assertSame([], $g['inoltrata'](), 'senza inoltro registrato non parte niente');
    }

    public function testConChiInoltraPrimaSoloLuiEPoiGliOperatori(): void
    {
        $g = $this->giro(true);
        $id = $g['id'];
        $a = $g['decisa']();

        $this->assertSame(['floriana@unical.it', 'maria.rossi@unical.it', 'vittorio@unical.it'], array_keys($a), 'né chi lavora né chi è informato');
        $daInoltrare = $a['floriana@unical.it'];
        $this->assertSame('Da inoltrare agli operatori: Notte dei ricercatori', $daInoltrare['oggetto']);
        foreach (['Floriana', 'Rossi Maria', 'Dario Direttore', '19/11/2026 alle 10:30', 'Laboratori aperti', '<p>Il testo completo.</p>', 'Inoltra agli operatori', "href='https://portale.test/eventi/admin/pubblicazioni.php?id=$id'", 'Apri e inoltra'] as $atteso) {
            $this->assertStringContainsString($atteso, $daInoltrare['corpo'], $atteso);
        }
        $this->assertStringNotContainsString('{{', $daInoltrare['corpo']);
        $this->assertStringContainsString('è stata approvata', $a['maria.rossi@unical.it']['corpo'], 'chi ha inviato lo sa subito, senza aspettare l\'inoltro');
        $this->assertSame([], $g['inoltrata'](), 'finché non è inoltrata non parte niente agli operatori');

        $this->db->esegui("UPDATE pubblicazioni SET stato = 'ricevuta', inoltrata_da = 11, inoltrata_il = ?, inoltro_nota = ? WHERE id = ?", ['2026-11-19 11:00:00', "Prima il sito <b>subito</b>\npoi i social", $id]);
        $dopo = $g['inoltrata']();

        $this->assertSame([...self::UFFICIO, 'anna@unical.it'], array_keys($dopo), 'chi lavora e chi è informato; non di nuovo docente, approvatori e chi inoltra');
        $ufficio = $dopo[self::UFFICIO[0]];
        $this->assertSame('Richiesta di pubblicazione: Notte dei ricercatori', $ufficio['oggetto']);
        $this->assertStringContainsString('È stata approvata da Dario Direttore il 19/11/2026 alle 10:30 e inoltrata da Floriana Mantovano il 19/11/2026 alle 11:00.', $ufficio['corpo'], 'chi ha approvato si legge dall\'account');
        $this->assertStringContainsString("href='https://portale.test/eventi/admin/pubblicazioni.php?id=$id'", $ufficio['corpo']);
        $informata = $dopo['anna@unical.it'];
        $this->assertStringContainsString('è stata approvata da Dario Direttore il 19/11/2026 alle 10:30', $informata['corpo']);
        $this->assertStringContainsString('È stata inoltrata agli operatori da Floriana Mantovano il 19/11/2026 alle 11:00.', $informata['corpo']);
        $this->assertStringNotContainsString('admin/pubblicazioni.php', $informata['corpo'], 'per conoscenza: nessun collegamento');
        foreach ([$ufficio, $informata] as $m) {
            $this->assertStringContainsString('Nota di Floriana Mantovano:', $m['corpo']);
            $this->assertStringContainsString("Prima il sito &lt;b&gt;subito&lt;/b&gt;<br>\npoi i social", $m['corpo'], 'la nota è testo, non HTML');
            $this->assertStringContainsString('<p>Il testo completo.</p>', $m['corpo']);
            $this->assertStringNotContainsString('{{', $m['corpo']);
        }

        // senza nota non c'è il riquadro
        $this->db->esegui("UPDATE pubblicazioni SET inoltro_nota = '' WHERE id = ?", [$id]);
        $this->assertStringNotContainsString('Nota di', $g['inoltrata']()[self::UFFICIO[0]]['corpo']);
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
