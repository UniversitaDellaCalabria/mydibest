<?php

declare(strict_types=1);

namespace Tests\Integration\Portale;

use App\Auth\Csrf;
use App\Anagrafi\ClientApiAteneo;
use App\Auth\Saml\CollegamentoAnagrafe;
use App\Auth\Sessione;
use App\Core\Container;
use App\Core\Database;
use App\Core\IndirizzoClient;
use App\Core\Orologio;
use App\Core\Schema\Definizioni;
use App\Core\Sito;
use App\Http\Richiesta;
use App\Http\Vista;
use App\Infrastructure\Mail\Mailer;
use App\Infrastructure\Storage\Upload;
use App\Portale\Pagine\PaginaApprovaPubblicazioni;
use App\Pubblicazioni\AllegatiPubblicazioni;
use App\Pubblicazioni\CorrezionePubblicazione;
use App\Pubblicazioni\PersonePubblicazioni;
use App\Pubblicazioni\PubblicazioniRepository;
use App\Pubblicazioni\ServizioPubblicazioni;
use Tests\Doppi\AnagrafiClientApiFinto;
use Tests\Doppi\AuthSessioneInMemoria;
use Tests\Doppi\ClientFinto;
use Tests\Doppi\FileDiProva;
use Tests\Doppi\MailerFinto;
use Tests\Doppi\OrologioFisso;
use Tests\Integration\DatabaseDiProva;

/**
 * La pagina di chi approva (App\Portale\Pagine\PaginaApprovaPubblicazioni) provata senza browser: una Richiesta::finta() entra, si legge la Risposta.
 * Le regole dei passaggi (una sola decisione, il motivo obbligatorio, la fase vista…) le prova già ApprovazionePubblicazioniTest: qui si prova solo la pagina.
 * Modello come PaginaContattiTest: database di prova, modello VERO in una radice temporanea con testate finte.
 */
final class PaginaApprovaPubblicazioniTest extends DatabaseDiProva
{
    private const DOCENTE = ['id' => 3, 'nome' => 'Maria', 'cognome' => 'Rossi', 'email' => 'maria.rossi@unical.it', 'ruolo_id' => 5, 'ruoli_secondari' => '6', 'persona_id' => 'P-DOC'];
    private const DIRETTORE = ['id' => 10, 'nome' => 'Dario', 'cognome' => 'Direttore', 'ruolo_id' => 5, 'ruoli_secondari' => '6', 'persona_id' => 'P-DIR'];
    private const FLORIANA = ['id' => 11, 'nome' => 'Floriana', 'cognome' => 'Mantovano', 'ruolo_id' => 4, 'ruoli_secondari' => '', 'persona_id' => 'P-FLO'];
    private const ALTRA_VOCE = ['id' => 14, 'nome' => 'Piero', 'cognome' => 'Secondo', 'ruolo_id' => 4, 'ruoli_secondari' => '', 'persona_id' => 'P-PR2'];
    private const OPERATORE = ['id' => 4, 'nome' => 'Ugo', 'cognome' => 'Operatore', 'ruolo_id' => 4, 'ruoli_secondari' => ''];

    private Container $c;
    private AuthSessioneInMemoria $sessione;
    private string $cartella;
    private string $radice = '';
    private ?string $radicePrima = null;
    /** @var array<string, array{0: string, 1: string}> */
    private array $layoutPrima = [];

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
        $this->db->esegui('INSERT INTO impostazioni_sistema (id, pubblicazioni_approvazione_attiva) VALUES (1, 1)');
        foreach ([self::DOCENTE, self::DIRETTORE, self::FLORIANA, self::OPERATORE, self::ALTRA_VOCE] as $u) {
            $this->db->esegui('INSERT INTO utenti (id, nome, cognome, persona_id, ruolo_id, ruoli_secondari) VALUES (?, ?, ?, ?, ?, ?)', [$u['id'], $u['nome'], $u['cognome'], $u['persona_id'] ?? null, $u['ruolo_id'], $u['ruoli_secondari']]);
        }
        foreach ([['P-DIR', 'Dario', 'Direttore'], ['P-FLO', 'Floriana', 'Mantovano'], ['P-PR2', 'Piero', 'Secondo']] as [$id, $n, $co]) {
            $this->db->esegui('INSERT INTO personale_ateneo (id, nome, cognome, email, attivo) VALUES (?, ?, ?, ?, 1)', [$id, $n, $co, strtolower($n . '.' . $co) . '@unical.it']);
        }
        $this->cartella = 'cache/prove_pagina_approva_' . bin2hex(random_bytes(4)) . '/';
        $this->sessione = new AuthSessioneInMemoria();

        $c = new Container();
        $c->istanza(Container::class, $c);
        $c->istanza(Database::class, $this->db);
        $c->istanza(Sessione::class, $this->sessione);
        // chi arriva ha già la sessione: l'accesso con l'SSO (che userebbe il collegamento con l'anagrafe) non parte mai
        $c->istanza(CollegamentoAnagrafe::class, new class implements CollegamentoAnagrafe {
            public function collega(int $utenteId, string $emailSso): ?string
            {
                return null;
            }
        });
        $c->istanza(Orologio::class, new OrologioFisso('2026-11-19 10:00:00'));
        $c->istanza(IndirizzoClient::class, new ClientFinto());
        $c->istanza(Sito::class, new Sito(dirname(__DIR__, 3), 'https://portale.test/eventi'));
        $c->istanza(Mailer::class, new MailerFinto());
        $c->istanza(ClientApiAteneo::class, new AnagrafiClientApiFinto());
        $c->set(AllegatiPubblicazioni::class, fn (Container $c): AllegatiPubblicazioni => new AllegatiPubblicazioni($c->get(Upload::class), $c->get(Sito::class), $this->cartella, false));
        $this->c = $c;
        // Floriana è informata della Cittadinanza E controlla, Piero è informato dei Docenti, Dario il Direttore
        $persone = $c->get(PersonePubblicazioni::class);
        $persone->aggiungi('approvatore', 'P-FLO', 1, ['per_cittadinanza']);
        $persone->aggiungi('approvatore', 'P-PR2', 1, ['per_docenti']);
        $persone->aggiungi('revisore', 'P-FLO', 1);
        $persone->aggiungi('direttore', 'P-DIR', 1);

        $this->radice = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pagina_approva_' . bin2hex(random_bytes(4));
        mkdir($this->radice . '/viste/pubblico', 0777, true);
        copy(RADICE_SITO . '/viste/pubblico/approva_pubblicazioni.php', $this->radice . '/viste/pubblico/approva_pubblicazioni.php');   // il modello VERO
        file_put_contents($this->radice . '/header.php', '<?php echo "<html><title>" . htmlspecialchars($page_cfg[\'titolo\'] ?? \'\') . "</title><body>"; ?>');
        file_put_contents($this->radice . '/footer.php', '</body></html>');
        $this->radicePrima = Vista::usaRadice($this->radice);
        $this->layoutPrima = Vista::layout(['sito' => ['header.php', 'footer.php'], 'pannello' => ['header.php', 'footer.php']]);
    }

    protected function tearDown(): void
    {
        Vista::usaRadice($this->radicePrima);
        Vista::layout($this->layoutPrima ?: ['sito' => ['header.php', 'footer.php'], 'pannello' => ['header.php', 'footer.php']]);
        foreach (['viste/pubblico/approva_pubblicazioni.php', 'header.php', 'footer.php'] as $f) {
            @unlink($this->radice . '/' . $f);
        }
        @rmdir($this->radice . '/viste/pubblico');
        @rmdir($this->radice . '/viste');
        @rmdir($this->radice);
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

    private function inviata(): int
    {
        $esito = $this->c->get(ServizioPubblicazioni::class)->invia(self::DOCENTE, [
            'data_evento' => '2026-12-05', 'url_docente' => 'https://www.unical.it/eventi/notte', 'titolo' => 'Notte dei ricercatori', 'sottotitolo' => 'Laboratori aperti',
            'contenuto' => '<p>Il testo completo.</p>', 'descrizione' => '<p>Una serata.</p>', 'modalita' => 'mista', 'per_cittadinanza' => '1', 'note' => '', 'tag' => '', 'data_inizio_pubblicazione' => '2026-11-20', 'social_testo' => 'Vieni alla Notte dei ricercatori',
        ], ['locandina' => [FileDiProva::png('locandina.png')]]);
        $this->assertSame([], $esito['errori']);

        return $esito['id'];
    }

    private function stato(int $id): string
    {
        return (string) $this->c->get(PubblicazioniRepository::class)->perId($id)['stato'];
    }

    /** Un'altra persona apre la pagina: la sessione cambia, il container (e il database) restano. */
    private function come(array $utente, string $metodo, array $query = [], array $post = []): \App\Http\Risposta
    {
        $this->sessione->dati = ['utente_id' => $utente['id']];
        $pagina = $this->c->get(PaginaApprovaPubblicazioni::class);
        $post += $metodo === 'POST' ? ['csrf_token' => $this->c->get(Csrf::class)->token()] : [];

        return $pagina(Richiesta::finta($metodo, '/approva_pubblicazioni.php', $query, $post));
    }

    /** Decide un passaggio come farebbe il modulo della pagina: manda anche la fase che la persona aveva davanti. */
    private function decide(array $utente, int $id, string $fase, array $altro = []): \App\Http\Risposta
    {
        return $this->come($utente, 'POST', ['id' => $id], ['id' => $id, 'fase' => $fase] + $altro);
    }

    public function testChiNonApprovaNonEntra(): void
    {
        $id = $this->inviata();

        $r = $this->come(self::OPERATORE, 'GET');
        self::assertSame(403, $r->codice());
        self::assertStringContainsString('riservata a chi approva', $r->corpo());
        self::assertStringNotContainsString('Notte dei ricercatori', $r->corpo(), 'niente titoli a chi non approva');

        $r = $this->decide(self::OPERATORE, $id, 'da_rivedere');
        self::assertSame(403, $r->codice(), 'neanche con un POST');
        self::assertSame('da_rivedere', $this->stato($id), 'e la richiesta resta com\'era');
    }

    public function testChiEInformatoDiUnaltraVoceNonVedeLaRichiesta(): void
    {
        $id = $this->inviata();   // Cittadinanza: Piero è informato dei Docenti

        $elenco = $this->come(self::ALTRA_VOCE, 'GET')->corpo();
        self::assertStringContainsString('per conoscenza', $elenco);
        self::assertStringNotContainsString('Notte dei ricercatori', $elenco, 'non è nel suo elenco');
        $r = $this->come(self::ALTRA_VOCE, 'GET', ['id' => $id]);
        self::assertSame(403, $r->codice(), 'e non la apre scrivendo l\'indirizzo');
        self::assertStringNotContainsString('Notte dei ricercatori', $r->corpo());
    }

    public function testChiEInformatoLeggeLaRichiestaMaNonHaPulsantiENonDecide(): void
    {
        $this->c->get(PersonePubblicazioni::class)->collega('P-PR2', ['per_cittadinanza']);
        $id = $this->inviata();

        $elenco = $this->come(self::ALTRA_VOCE, 'GET')->corpo();
        self::assertStringContainsString('Notte dei ricercatori', $elenco);
        $corpo = $this->come(self::ALTRA_VOCE, 'GET', ['id' => $id])->corpo();
        self::assertStringContainsString('La ricevi per conoscenza', $corpo);
        self::assertStringContainsString('Il testo completo.', $corpo);
        self::assertStringNotContainsString('<form', $corpo, 'nessun modulo e nessun pulsante');
        foreach ([[], ['respingi' => '1', 'motivo' => 'No']] as $altro) {
            $this->decide(self::ALTRA_VOCE, $id, 'da_rivedere', $altro);
        }
        $this->come(self::ALTRA_VOCE, 'POST', ['id' => $id], $this->modulo($id, ['titolo' => 'Cambiato']));
        $p = $this->c->get(PubblicazioniRepository::class)->perId($id);
        self::assertSame(['da_rivedere', 'Notte dei ricercatori'], [$p['stato'], $p['titolo']], 'anche forzando il modulo non cambia niente');
    }

    public function testChiControllaDecideESiTornaAllaRichiesta(): void
    {
        $id = $this->inviata();
        self::assertSame('da_rivedere', $this->stato($id), 'nasce subito da chi controlla');
        self::assertStringContainsString('Notte dei ricercatori', $this->come(self::FLORIANA, 'GET')->corpo(), 'sta nel suo elenco');
        self::assertStringNotContainsString('Notte dei ricercatori', $this->come(self::DIRETTORE, 'GET')->corpo(), 'il Direttore la vedrà quando toccherà a lui');
        $corpo = $this->come(self::DIRETTORE, 'GET', ['id' => $id])->corpo();
        self::assertStringContainsString('Notte dei ricercatori', $corpo, 'il Direttore la apre, anche se non tocca ancora a lui');
        self::assertStringNotContainsString('name="approva"', $corpo, 'ma non ha i pulsanti');

        $r = $this->decide(self::FLORIANA, $id, 'da_rivedere');

        self::assertSame(303, $r->codice());
        self::assertSame('approva_pubblicazioni.php?id=' . $id, $r->intestazione('Location'));
        self::assertSame('da_decidere', $this->stato($id));
    }

    public function testIlModuloVecchioNonApprovaAncheIlPassaggioDopo(): void
    {
        $id = $this->inviata();
        // una pagina rimasta aperta da quando c'era il primo approvatore
        $r = $this->decide(self::FLORIANA, $id, 'da_approvare');

        self::assertSame(303, $r->codice(), 'si torna alla richiesta, nessuna pagina d\'errore');
        self::assertSame('da_rivedere', $this->stato($id), 'il controllo non lo ha fatto lei per sbaglio');
        // e senza fase non si decide niente
        $this->come(self::FLORIANA, 'POST', ['id' => $id], ['id' => $id]);
        self::assertSame('da_rivedere', $this->stato($id));
    }

    public function testIDuePassaggiDallaPaginaFinoAlFileExcel(): void
    {
        $id = $this->inviata();
        self::assertStringContainsString('Notte dei ricercatori', $this->come(self::FLORIANA, 'GET')->corpo(), 'ora tocca a chi controlla: è nel suo elenco');
        $this->decide(self::FLORIANA, $id, 'da_rivedere');
        self::assertSame('da_decidere', $this->stato($id));
        self::assertStringContainsString('Notte dei ricercatori', $this->come(self::DIRETTORE, 'GET')->corpo(), 'ora tocca al Direttore');

        $r = $this->decide(self::DIRETTORE, $id, 'da_decidere');

        self::assertSame(303, $r->codice());
        self::assertSame('ricevuta', $this->stato($id), 'approvata: passa all\'ufficio');
        self::assertSame(1, (int) $this->c->get(PubblicazioniRepository::class)->perId($id)['nel_monitoraggio'], 'ed è già nel file Excel');
        $corpo = $this->come(self::DIRETTORE, 'GET', ['id' => $id])->corpo();
        self::assertStringContainsString("L'hai approvata tu il 19/11/2026", $corpo, 'chi ha deciso lo legge in prima persona');
        self::assertStringNotContainsString('Non devi fare niente', $corpo);
    }

    public function testRespingereVuoleIlMotivoEDaUnaRichiestaRespinta(): void
    {
        $id = $this->inviata();

        $r = $this->decide(self::FLORIANA, $id, 'da_rivedere', ['respingi' => '1', 'motivo' => '  ']);
        self::assertSame(303, $r->codice());
        self::assertStringContainsString('respingi=1', (string) $r->intestazione('Location'), 'senza motivo si riapre il campo del motivo');
        self::assertSame('da_rivedere', $this->stato($id));

        $this->decide(self::FLORIANA, $id, 'da_rivedere', ['respingi' => '1', 'motivo' => 'Manca la data di fine']);
        self::assertSame('respinta', $this->stato($id));
        $corpo = $this->come(self::DIRETTORE, 'GET', ['id' => $id])->corpo();
        self::assertStringContainsString('Manca la data di fine', $corpo);
    }

    public function testSeUnAltroHaGiaDecisoUnMessaggioChiaroENonUnErroreTecnico(): void
    {
        $id = $this->inviata();
        $this->decide(self::FLORIANA, $id, 'da_rivedere');
        $this->decide(self::DIRETTORE, $id, 'da_decidere');

        $r = $this->decide(self::FLORIANA, $id, 'da_decidere');
        self::assertSame(303, $r->codice(), 'si torna alla richiesta, nessuna pagina d\'errore');

        $corpo = $this->come(self::FLORIANA, 'GET', ['id' => $id])->corpo();
        self::assertStringContainsString('Dario Direttore', $corpo);
        self::assertStringContainsString('Non devi fare niente', $corpo);
        self::assertStringNotContainsString('name="respingi"', $corpo, 'e i pulsanti non ci sono più');
        self::assertSame('ricevuta', $this->stato($id));
    }
    // ───── Passo 4: i tre passaggi in alto, il modulo di correzione, i testi rivisti ─────

    /** Quello che il modulo di correzione rimanda: i valori com'erano all'apertura, con sopra i cambi. @param array<string, mixed> $cambi */
    private function modulo(int $id, array $cambi = []): array
    {
        $servizio = $this->c->get(CorrezionePubblicazione::class);
        $p = $this->c->get(PubblicazioniRepository::class)->perId($id);

        return $cambi + $servizio->valoriSalvati($p) + ['id' => $id, 'fase' => 'da_rivedere', 'versione' => $servizio->versione($p), 'correggi' => 'salva'];
    }

    private function inControllo(): int
    {
        $id = $this->inviata();
        self::assertSame('da_rivedere', $this->stato($id));

        return $id;
    }

    public function testInAltoCisonoIPassaggiEChiControllaTrovaIlModulo(): void
    {
        $id = $this->inControllo();

        $corpo = $this->come(self::FLORIANA, 'GET', ['id' => $id])->corpo();

        self::assertStringContainsString('ui-percorso', $corpo, 'i passaggi in alto');
        self::assertStringNotContainsString('Primo approvatore', $corpo, 'il primo approvatore non c\'è più');
        self::assertStringContainsString('name="correggi" value="salva"', $corpo);
        self::assertStringContainsString('name="correggi" value="approva"', $corpo);
        self::assertStringContainsString('Salva e approva', $corpo);
        self::assertStringContainsString('id="cr-titolo"', $corpo);
        self::assertStringContainsString('name="versione"', $corpo);
        self::assertStringNotContainsString('type="file"', $corpo, 'i file non si toccano');
        self::assertStringNotContainsString('name="approva"', $corpo, 'chi controlla approva dal modulo, col salvataggio');
        self::assertStringContainsString('non vengono salvate', $corpo, 'chi respinge sa che le correzioni non salvate si perdono');
        self::assertStringContainsString('allegato_pubblicazione.php?p=' . $id, $corpo, 'la locandina si guarda');
        // chi non controlla non ha il modulo, nemmeno aprendo la stessa richiesta
        $corpo = $this->come(self::DIRETTORE, 'GET', ['id' => $id])->corpo();
        self::assertStringNotContainsString('name="correggi"', $corpo);
        self::assertStringContainsString('Adesso non tocca a te', $corpo);
    }

    public function testSalvareLeCorrezioniTornaAllaRichiestaEIlDirettoreLeLegge(): void
    {
        $id = $this->inControllo();

        $r = $this->come(self::FLORIANA, 'POST', ['id' => $id], $this->modulo($id, ['titolo' => 'Notte europea', 'contenuto' => '<p>Testo <em>riveduto</em>.</p>']));

        self::assertSame(303, $r->codice());
        self::assertSame('approva_pubblicazioni.php?id=' . $id, $r->intestazione('Location'));
        self::assertSame('da_rivedere', $this->stato($id), 'salvare non approva');
        self::assertSame('Notte europea', $this->c->get(PubblicazioniRepository::class)->perId($id)['titolo']);

        $r = $this->come(self::FLORIANA, 'POST', ['id' => $id], ['correggi' => 'approva'] + $this->modulo($id));   // «Salva e approva» senza altre correzioni
        self::assertSame('da_decidere', $this->stato($id));
        $mail = array_values(array_filter($this->c->get(Mailer::class)->inviate, static fn (array $m): bool => $m['a'] === 'dario.direttore@unical.it'));
        self::assertNotSame([], $mail, 'l\'email al Direttore parte dopo');
        self::assertStringContainsString('I testi sono stati rivisti da Floriana Mantovano', $mail[0]['corpo']);

        $corpo = $this->come(self::DIRETTORE, 'GET', ['id' => $id])->corpo();
        self::assertStringContainsString('Testi rivisti da Floriana Mantovano: titolo, contenuto', $corpo);
        self::assertStringContainsString("Com'era scritto prima", $corpo);
        self::assertStringContainsString('Notte dei ricercatori', $corpo, 'il valore di prima si può aprire');
        self::assertStringNotContainsString('name="correggi"', $corpo, 'il Direttore legge e approva, non corregge');
        self::assertStringContainsString('Approva e manda all&#039;ufficio', $corpo);
    }

    public function testSeUnCampoNonVaLaPaginaSiRidisegnaConQuelloCheLaPersonaAvevaScritto(): void
    {
        $id = $this->inControllo();

        $r = $this->come(self::FLORIANA, 'POST', ['id' => $id], $this->modulo($id, ['titolo' => '', 'tag' => 'scritto-da-floriana']));

        self::assertSame(200, $r->codice(), 'niente redirect: i campi non si perdono');
        $corpo = $r->corpo();
        self::assertStringContainsString('non è stato salvato niente', $corpo);
        self::assertStringContainsString('scritto-da-floriana', $corpo, 'quello che aveva scritto è ancora lì');
        self::assertStringContainsString('cr-errore', $corpo);
        self::assertSame('Notte dei ricercatori', $this->c->get(PubblicazioniRepository::class)->perId($id)['titolo']);
    }

    public function testDuePersoneInsiemeLaSecondaVedeChiHaCorrettoENonPerdeIlTesto(): void
    {
        $id = $this->inControllo();
        $vecchio = $this->modulo($id, ['sottotitolo' => 'Il mio sottotitolo']);
        $this->come(self::FLORIANA, 'POST', ['id' => $id], $this->modulo($id, ['titolo' => 'Titolo dell\'altra persona']));

        $r = $this->come(self::FLORIANA, 'POST', ['id' => $id], $vecchio);

        self::assertSame(200, $r->codice());
        $corpo = $r->corpo();
        self::assertStringContainsString('ha corretto questa richiesta', $corpo);
        self::assertStringContainsString('Il mio sottotitolo', $corpo, 'il testo scritto resta nel modulo');
        self::assertStringContainsString("Com'è salvato adesso", $corpo);
        self::assertStringContainsString('Laboratori aperti', $corpo, 'con il valore di adesso');
        self::assertSame('Laboratori aperti', $this->c->get(PubblicazioniRepository::class)->perId($id)['sottotitolo']);
        // il modulo ridisegnato porta la versione nuova: premendo di nuovo si salva
        preg_match('/name="versione" value="([a-f0-9]+)"/', $corpo, $m);
        $r = $this->come(self::FLORIANA, 'POST', ['id' => $id], ['versione' => $m[1]] + $vecchio);
        self::assertSame(303, $r->codice());
        self::assertSame('Il mio sottotitolo', $this->c->get(PubblicazioniRepository::class)->perId($id)['sottotitolo']);
    }

    public function testUnContenutoConHtmlNonPulitoNonSiStampaMai(): void
    {
        $id = $this->inControllo();
        $this->come(self::FLORIANA, 'POST', ['id' => $id], $this->modulo($id, ['contenuto' => '<p>Nuovo</p>']));
        // il valore di prima, anche se nel registro c'è markup sporco, passa dalla pulizia
        $this->db->esegui('UPDATE log_attivita SET dettagli_json = REPLACE(dettagli_json, ?, ?) WHERE azione LIKE ?', ['Il testo completo.', 'Il testo <script>alert(1)<\\/script><img src=x onerror=alert(2)>', '%testi corretti']);

        $corpo = $this->come(self::DIRETTORE, 'GET', ['id' => $id])->corpo();

        self::assertStringContainsString('Testi rivisti da', $corpo);
        self::assertStringNotContainsString('<script>alert(1)', $corpo);
        self::assertStringNotContainsString('onerror=', $corpo);
    }

    public function testChiRespingeConCorrezioniNonSalvateNonLeSalvaEIlRifiutoFunziona(): void
    {
        $id = $this->inControllo();

        $r = $this->come(self::FLORIANA, 'POST', ['id' => $id], ['id' => $id, 'fase' => 'da_rivedere', 'respingi' => '1', 'motivo' => 'Va rifatta', 'titolo' => 'Titolo non salvato']);

        self::assertSame(303, $r->codice());
        $p = $this->c->get(PubblicazioniRepository::class)->perId($id);
        self::assertSame(['respinta', 'Notte dei ricercatori'], [$p['stato'], $p['titolo']], 'il rifiuto non porta con sé le correzioni scritte e non salvate');
    }

    // ───── Passo F: i passaggi che non ci sono stati non hanno il segno verde ─────

    public function testUnaRichiestaRespintaHaIPassaggiFermiENonVerdi(): void
    {
        $id = $this->inviata();
        $this->decide(self::FLORIANA, $id, 'da_rivedere', ['respingi' => '1', 'motivo' => 'Manca la data']);

        $corpo = $this->come(self::DIRETTORE, 'GET', ['id' => $id])->corpo();

        self::assertSame(2, substr_count($corpo, 'data-stato="fermo"'), 'nessun passaggio è andato in fondo: tutti e due sono grigi');
        self::assertSame(0, substr_count($corpo, 'data-stato="fatto"'), 'e nessuno ha il segno verde di «fatto»');
        self::assertStringContainsString('non approvata', $corpo);
    }

    public function testUnaSceltaDiChiHaInviatoChePiuNonEnellElencoSiMostraSpuntata(): void
    {
        $this->db->esegui("INSERT INTO pubblicazioni_campi (chiave, etichetta, tipo, opzioni, passo, visibile, obbligatorio) VALUES ('x_1', 'Livello', 'radio', 'Base, Avanzato', 3, 1, 0)");
        $id = $this->inControllo();
        $this->db->esegui('UPDATE pubblicazioni SET campi_extra_json = ? WHERE id = ?', ['{"x_1":"Intermedio"}', $id]);

        $corpo = $this->come(self::FLORIANA, 'GET', ['id' => $id])->corpo();

        self::assertMatchesRegularExpression('/<input[^>]*name="x_1"[^>]*value="Intermedio"[^>]* checked>/', $corpo, 'la scelta di prima si vede, già spuntata');
        self::assertStringContainsString('non più nell&#039;elenco', $corpo, 'e dice perché è lì');
        self::assertStringContainsString('value="Base"', $corpo, 'insieme alle scelte di oggi');
        // salvando una correzione senza toccarla, resta com'è
        $this->come(self::FLORIANA, 'POST', ['id' => $id], $this->modulo($id, ['titolo' => 'Titolo nuovo', 'x_1' => 'Intermedio']));
        $p = $this->c->get(PubblicazioniRepository::class)->perId($id);
        self::assertSame(['Titolo nuovo', 'Intermedio'], [$p['titolo'], $p['x_1']]);
    }

    public function testUnPassaggioSaltatoNonHaIlSegnoVerdeMaQuelloFattoSi(): void
    {
        $id = $this->inControllo();
        $this->decide(self::FLORIANA, $id, 'da_rivedere');
        $this->decide(self::DIRETTORE, $id, 'da_decidere');
        // come una richiesta di quando c'era il primo approvatore, in cui nessuno ha controllato
        $this->db->esegui("UPDATE pubblicazioni SET primo_da = 11, primo_il = '2026-11-18 09:00:00', rivista_da = NULL, rivista_il = NULL WHERE id = ?", [$id]);

        $corpo = $this->come(self::DIRETTORE, 'GET', ['id' => $id])->corpo();

        self::assertSame(1, substr_count($corpo, 'data-stato="fermo"'), 'il controllo che non c\'è stato è grigio');
        self::assertSame(2, substr_count($corpo, 'data-stato="fatto"'), 'gli altri due, fatti davvero, restano verdi');
        self::assertStringContainsString('non c&#039;è stato', $corpo);
        self::assertStringContainsString('Primo approvatore', $corpo, 'la storia di allora resta');
    }
}
