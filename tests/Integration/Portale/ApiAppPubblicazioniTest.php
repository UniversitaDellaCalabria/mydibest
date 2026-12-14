<?php

declare(strict_types=1);

namespace Tests\Integration\Portale;

use App\Anagrafi\ClientApiAteneo;
use App\Auth\Csrf;
use App\Auth\Saml\CollegamentoAnagrafe;
use App\Auth\Sessione;
use App\Core\Container;
use App\Core\Database;
use App\Core\IndirizzoClient;
use App\Core\Orologio;
use App\Core\Schema\Definizioni;
use App\Core\Sito;
use App\Http\ControlloAccesso;
use App\Http\Nucleo;
use App\Http\Richiesta;
use App\Http\Risposta;
use App\Http\Rotta;
use App\Infrastructure\Mail\Mailer;
use App\Infrastructure\Storage\Upload;
use App\Portale\Instradamento\Rotte;
use App\Portale\Pagine\PaginaAppPubblicazioni;
use App\Pubblicazioni\AllegatiPubblicazioni;
use App\Pubblicazioni\ImpostazioniPubblicazioni;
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
 * API dell'app per le richieste di pubblicazione (api/app/v1/pubblicazioni), con MariaDB. Flusso: Floriana primo approvatore della Cittadinanza,
 * Piero primo approvatore dei Docenti, Rita controlla e corregge, Dario è il Direttore. Maria e Nino sono docenti che chiedono.
 */
final class ApiAppPubblicazioniTest extends DatabaseDiProva
{
    private const DOCENTE = ['id' => 3, 'nome' => 'Maria', 'cognome' => 'Rossi', 'email' => 'maria.rossi@unical.it', 'ruolo_id' => 5, 'ruoli_secondari' => '6', 'persona_id' => 'P-DOC'];
    private const ALTRO_DOCENTE = ['id' => 5, 'nome' => 'Nino', 'cognome' => 'Bianchi', 'email' => 'nino.bianchi@unical.it', 'ruolo_id' => 5, 'ruoli_secondari' => '6', 'persona_id' => 'P-DOC2'];
    private const DIRETTORE = ['id' => 10, 'nome' => 'Dario', 'cognome' => 'Direttore', 'ruolo_id' => 5, 'ruoli_secondari' => '6', 'persona_id' => 'P-DIR'];
    private const PRIMA = ['id' => 11, 'nome' => 'Floriana', 'cognome' => 'Mantovano', 'ruolo_id' => 4, 'ruoli_secondari' => '', 'persona_id' => 'P-FLO'];
    private const ALTRA_VOCE = ['id' => 14, 'nome' => 'Piero', 'cognome' => 'Secondo', 'ruolo_id' => 4, 'ruoli_secondari' => '', 'persona_id' => 'P-PR2'];
    private const REVISORE = ['id' => 15, 'nome' => 'Rita', 'cognome' => 'Revisore', 'ruolo_id' => 4, 'ruoli_secondari' => '', 'persona_id' => 'P-REV'];
    private const OPERATORE = ['id' => 4, 'nome' => 'Ugo', 'cognome' => 'Operatore', 'ruolo_id' => 4, 'ruoli_secondari' => ''];

    private Container $c;
    private AuthSessioneInMemoria $sessione;
    private MailerFinto $posta;
    private string $cartella = '';

    protected function tabelle(): array
    {
        return [
            'pubblicazioni' => Definizioni::tabelle()['pubblicazioni'],
            'pubblicazioni_allegati' => Definizioni::tabelle()['pubblicazioni_allegati'],
            'pubblicazioni_persone' => Definizioni::tabelle()['pubblicazioni_persone'],
            'pubblicazioni_campi' => Definizioni::tabelle()['pubblicazioni_campi'],
            'personale_ateneo' => Definizioni::tabelle()['personale_ateneo'],
            'utenti' => 'CREATE TABLE utenti (id INT PRIMARY KEY, nome VARCHAR(100), cognome VARCHAR(100), email VARCHAR(200) DEFAULT \'\', persona_id VARCHAR(80) DEFAULT NULL, ruolo_id INT DEFAULT 5, ruoli_secondari VARCHAR(255) DEFAULT \'\')',
            'ruoli' => 'CREATE TABLE ruoli (id INT PRIMARY KEY, nome VARCHAR(100))',
            'log_attivita' => 'CREATE TABLE log_attivita (id INT AUTO_INCREMENT PRIMARY KEY, utente_id INT DEFAULT NULL, azione VARCHAR(255) NOT NULL, dettagli_json TEXT DEFAULT NULL, indirizzo_ip VARCHAR(45) DEFAULT NULL, data_ora DATETIME DEFAULT CURRENT_TIMESTAMP)',
            'impostazioni_sistema' => "CREATE TABLE impostazioni_sistema (id INT PRIMARY KEY, pubblicazioni_email_notifica VARCHAR(500) NOT NULL DEFAULT 'comunicazione.dibest@unical.it', pubblicazioni_approvazione_attiva TINYINT(1) NOT NULL DEFAULT 0, pubblicazioni_aperta TINYINT(1) NOT NULL DEFAULT 1)",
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
        foreach ([self::DOCENTE, self::ALTRO_DOCENTE, self::DIRETTORE, self::PRIMA, self::ALTRA_VOCE, self::REVISORE, self::OPERATORE] as $u) {
            $this->db->esegui('INSERT INTO utenti (id, nome, cognome, email, persona_id, ruolo_id, ruoli_secondari) VALUES (?, ?, ?, ?, ?, ?, ?)', [$u['id'], $u['nome'], $u['cognome'], $u['email'] ?? '', $u['persona_id'] ?? null, $u['ruolo_id'], $u['ruoli_secondari']]);
        }
        foreach ([['P-DIR', 'Dario', 'Direttore'], ['P-FLO', 'Floriana', 'Mantovano'], ['P-PR2', 'Piero', 'Secondo'], ['P-REV', 'Rita', 'Revisore'], ['P-UFF', 'Ufficio', 'Comunicazione']] as [$id, $n, $co]) {
            $this->db->esegui('INSERT INTO personale_ateneo (id, nome, cognome, email, attivo) VALUES (?, ?, ?, ?, 1)', [$id, $n, $co, strtolower($n . '.' . $co) . '@unical.it']);
        }
        $this->cartella = 'cache/prove_api_pubblicazioni_' . bin2hex(random_bytes(4)) . '/';
        $this->sessione = new AuthSessioneInMemoria();
        $this->posta = new MailerFinto();

        $c = new Container();
        $c->istanza(Container::class, $c);
        $c->istanza(Database::class, $this->db);
        $c->istanza(Sessione::class, $this->sessione);
        $c->istanza(CollegamentoAnagrafe::class, new class implements CollegamentoAnagrafe {
            public function collega(int $utenteId, string $emailSso): ?string
            {
                return null;
            }
        });
        $c->istanza(Orologio::class, new OrologioFisso('2026-11-19 10:00:00'));
        $c->istanza(IndirizzoClient::class, new ClientFinto());
        $c->istanza(Sito::class, new Sito(dirname(__DIR__, 3), 'https://portale.test/eventi'));
        $c->istanza(Mailer::class, $this->posta);
        $c->istanza(ClientApiAteneo::class, new AnagrafiClientApiFinto());
        $c->set(AllegatiPubblicazioni::class, fn (Container $c): AllegatiPubblicazioni => new AllegatiPubblicazioni($c->get(Upload::class), $c->get(Sito::class), $this->cartella, false));
        $this->c = $c;
        $persone = $c->get(PersonePubblicazioni::class);
        $persone->aggiungi('approvatore', 'P-FLO', 1, ['per_cittadinanza']);
        $persone->aggiungi('approvatore', 'P-PR2', 1, ['per_docenti']);
        $persone->aggiungi('revisore', 'P-REV', 1);
        $persone->aggiungi('direttore', 'P-DIR', 1);
        $persone->aggiungi('ufficio', 'P-UFF', 1);
    }

    protected function tearDown(): void
    {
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

    private function inviata(array $chi = self::DOCENTE, string $titolo = 'Notte dei ricercatori'): int
    {
        $esito = $this->c->get(ServizioPubblicazioni::class)->invia($chi, [
            'data_evento' => '2026-12-05', 'url_docente' => 'https://www.unical.it/eventi/notte', 'titolo' => $titolo, 'sottotitolo' => 'Laboratori aperti',
            'contenuto' => '<p>Il testo completo.</p>', 'descrizione' => '<p>Una serata.</p>', 'modalita' => 'mista', 'per_cittadinanza' => '1', 'note' => '', 'tag' => '', 'data_inizio_pubblicazione' => '2026-11-20', 'social_testo' => 'Vieni alla Notte dei ricercatori',
        ], ['locandina' => [FileDiProva::png('locandina.png')]]);
        self::assertSame([], $esito['errori']);

        return $esito['id'];
    }

    private function riga(int $id): array
    {
        return $this->c->get(PubblicazioniRepository::class)->perId($id);
    }

    /** @return array{0: int, 1: array<string, mixed>} codice e corpo */
    private function chiama(?array $utente, string $metodo, array $query = [], array $post = []): array
    {
        $this->sessione->dati = $utente === null ? [] : ['utente_id' => $utente['id']];
        $pagina = $this->c->get(PaginaAppPubblicazioni::class);
        $r = $pagina(Richiesta::finta($metodo, '/api/app/v1/pubblicazioni', $query, $post));

        return [$r->codice(), (array) json_decode($r->corpo(), true)];
    }

    /** Decide come fa l'app: apre la scheda e rimanda fase e versione di quello che ha letto. */
    private function decide(array $utente, int $id, string $azione = 'approva', string $motivo = ''): array
    {
        [$codice, $s] = $this->chiama($utente, 'GET', ['id' => (string) $id]);
        self::assertSame(200, $codice, (string) json_encode($s));

        return $this->chiama($utente, 'POST', [], ['id' => (string) $id, 'azione' => $azione, 'motivo' => $motivo, 'fase' => $s['fase'], 'versione' => $s['versione']])[1];
    }

    /** @return list<int> le richieste che quella persona ha da approvare */
    private function daApprovare(array $utente): array
    {
        return array_column($this->chiama($utente, 'GET')[1]['da_approvare'], 'id');
    }

    public function testChiNonECollegatoRiceve401(): void
    {
        $id = $this->inviata();
        foreach ([['GET', [], []], ['GET', ['id' => (string) $id], []], ['POST', [], ['id' => (string) $id, 'azione' => 'approva', 'fase' => 'da_approvare']]] as [$metodo, $query, $post]) {
            [$codice, $j] = $this->chiama(null, $metodo, $query, $post);
            self::assertSame(401, $codice);
            self::assertFalse($j['ok']);
        }
        self::assertSame('da_approvare', $this->riga($id)['stato']);
    }

    /** @return list<array{0: string, 1: string}> stato e nota dei tre passaggi della prima richiesta di Maria, come li riceve l'app */
    private function passiDiMaria(): array
    {
        $mie = $this->chiama(self::DOCENTE, 'GET')[1]['mie'];
        // la stessa fonte della tessera dell'area personale
        self::assertSame(ServizioPubblicazioni::perChiHaInviato($this->riga($mie[0]['id']))['passi'], $mie[0]['passi']);
        self::assertSame(['Primo approvatore', 'Controllo', 'Direttore'], array_column($mie[0]['passi'], 'titolo'));
        $scritto = (string) json_encode($mie);
        foreach (['Floriana', 'Mantovano', 'Rita', 'Revisore\\b', 'Dario'] as $nome) {
            self::assertDoesNotMatchRegularExpression('/' . $nome . '/', $scritto, 'nessun nome di chi approva');
        }

        return array_map(static fn (array $p): array => [$p['stato'], $p['nota']], $mie[0]['passi']);
    }

    public function testChiChiedeVedeITrePassaggiSenzaNomi(): void
    {
        $id = $this->inviata();
        self::assertSame([['corrente', 'in corso'], ['da_fare', 'da fare'], ['da_fare', 'da fare']], $this->passiDiMaria());

        self::assertTrue($this->decide(self::PRIMA, $id)['ok']);
        self::assertSame([['fatto', 'fatto il 19/11/2026'], ['corrente', 'in corso'], ['da_fare', 'da fare']], $this->passiDiMaria());

        self::assertTrue($this->decide(self::REVISORE, $id, 'respingi', 'Manca il programma.')['ok']);
        self::assertSame('da_rivedere', $this->riga($id)['respinta_fase']);
        self::assertSame([['fatto', 'fatto il 19/11/2026'], ['fermo', 'respinta il 19/11/2026'], ['da_fare', 'non serve più']], $this->passiDiMaria());
        self::assertSame('Manca il programma.', $this->chiama(self::DOCENTE, 'GET')[1]['mie'][0]['motivo']);
    }

    public function testApprovataDalDirettoreIPassaggiSonoFattiELAvvisoApreLeMieRichieste(): void
    {
        $id = $this->inviata();
        foreach ([self::PRIMA, self::REVISORE, self::DIRETTORE] as $chi) {
            self::assertTrue($this->decide($chi, $id)['ok']);
        }

        self::assertSame(array_fill(0, 3, ['fatto', 'fatto il 19/11/2026']), $this->passiDiMaria());
        $aMaria = array_values(array_filter($this->posta->inviate, static fn (array $m): bool => $m['a'] === self::DOCENTE['email']));
        self::assertCount(2, $aMaria, 'la ricevuta dell\'invio e l\'approvazione finale');
        self::assertStringContainsString('area_personale.php?vista=pubblicazioni', end($aMaria)['corpo']);
    }

    public function testSenzaUnPercorsoDiApprovazioneNonCiSonoPassaggi(): void
    {
        $id = $this->inviata();
        // segnata «Respinta» dal pannello: nessuna decisione registrata
        $this->db->esegui("UPDATE pubblicazioni SET stato = 'respinta' WHERE id = ?", [$id]);
        self::assertSame([], ServizioPubblicazioni::perChiHaInviato($this->riga($id))['passi']);
        // una richiesta di prima dell'approvazione
        $this->db->esegui("UPDATE pubblicazioni SET stato = 'ricevuta' WHERE id = ?", [$id]);
        self::assertSame([], ServizioPubblicazioni::perChiHaInviato($this->riga($id))['passi']);
        // un rifiuto di prima della colonna respinta_fase: si ricava da quello che è già stato fatto
        $this->db->esegui("UPDATE pubblicazioni SET stato = 'respinta', primo_il = '2026-11-18 09:00:00', decisa_il = '2026-11-19 09:00:00' WHERE id = ?", [$id]);
        self::assertSame(['fatto', 'fermo', 'da_fare'], array_column(ServizioPubblicazioni::perChiHaInviato($this->riga($id))['passi'], 'stato'));
    }

    public function testChiChiedeVedeSoloLeProprieRichieste(): void
    {
        $mia = $this->inviata();
        $altrui = $this->inviata(self::ALTRO_DOCENTE, 'Seminario di botanica');

        [$codice, $j] = $this->chiama(self::DOCENTE, 'GET');

        self::assertSame(200, $codice);
        self::assertSame([$mia], array_column($j['mie'], 'id'));
        self::assertSame('In attesa di approvazione', $j['mie'][0]['stato'], 'lo stato in parole resta uno solo per i tre passaggi');
        self::assertSame('05/12/2026', $j['mie'][0]['data_evento']);
        self::assertFalse($j['puo_approvare']);
        self::assertSame([], $j['da_approvare']);
        self::assertSame([], $j['decise']);
        self::assertTrue($j['nuova']);
        self::assertStringNotContainsString('botanica', (string) json_encode($j));
        foreach ([$mia, $altrui] as $id) {
            self::assertSame(403, $this->chiama(self::DOCENTE, 'GET', ['id' => (string) $id])[0], 'la scheda è di chi approva, come nel portale');
            self::assertSame(403, $this->chiama(self::DOCENTE, 'POST', [], ['id' => (string) $id, 'azione' => 'approva', 'fase' => 'da_approvare'])[0]);
        }
        self::assertSame('da_approvare', $this->riga($mia)['stato']);
    }

    public function testOgniApprovatoreDecideSoloAlSuoPassaggio(): void
    {
        $id = $this->inviata();
        self::assertSame([$id], $this->daApprovare(self::PRIMA));
        self::assertSame([], $this->daApprovare(self::REVISORE));
        self::assertSame([], $this->daApprovare(self::DIRETTORE));
        foreach ([self::REVISORE, self::DIRETTORE] as $non) {
            [, $s] = $this->chiama($non, 'GET', ['id' => (string) $id]);
            self::assertFalse($s['puo_decidere']);
            self::assertStringContainsString('Adesso non tocca a te', $s['messaggio']);
            self::assertFalse($this->decide($non, $id)['ok']);
        }
        self::assertSame('da_approvare', $this->riga($id)['stato']);

        [, $s] = $this->chiama(self::PRIMA, 'GET', ['id' => (string) $id]);
        self::assertTrue($s['puo_decidere']);
        self::assertFalse($s['puo_correggere']);
        self::assertSame('Approva', $s['approva']);
        self::assertSame(['corrente', 'da_fare', 'da_fare'], array_column($s['passi'], 'stato'));
        self::assertSame('Locandina', $s['file'][0]['etichetta']);
        self::assertTrue($s['file'][0]['immagine']);
        self::assertStringStartsWith('allegato_pubblicazione.php?p=' . $id . '&a=', $s['file'][0]['url']);
        self::assertStringContainsString('Il testo completo.', (string) json_encode($s['righe'], JSON_UNESCAPED_UNICODE));
        self::assertTrue($this->decide(self::PRIMA, $id)['ok']);
        self::assertSame('da_rivedere', $this->riga($id)['stato']);
        self::assertSame([], $this->daApprovare(self::PRIMA));
        self::assertFalse($this->decide(self::PRIMA, $id)['ok'], 'il controllo non è suo');
        self::assertFalse($this->decide(self::DIRETTORE, $id)['ok']);

        self::assertSame([$id], $this->daApprovare(self::REVISORE));
        [, $s] = $this->chiama(self::REVISORE, 'GET', ['id' => (string) $id]);
        self::assertTrue($s['puo_correggere']);
        self::assertSame('Approva', $s['approva'], 'nell\'app non c\'è niente da salvare');
        self::assertStringNotContainsString('correzioni che hai scritto', $s['conferma_approva']);
        self::assertSame('approva_pubblicazioni.php?id=' . $id, $s['link']);
        self::assertTrue($this->decide(self::REVISORE, $id)['ok']);
        self::assertSame('da_decidere', $this->riga($id)['stato']);

        self::assertSame([$id], $this->daApprovare(self::DIRETTORE));
        [, $s] = $this->chiama(self::DIRETTORE, 'GET', ['id' => (string) $id]);
        self::assertSame('Approva e manda all\'ufficio', $s['approva']);
        $prima = count($this->posta->inviate);
        $j = $this->decide(self::DIRETTORE, $id);

        self::assertTrue($j['ok'], (string) json_encode($j));
        self::assertSame('ricevuta', $this->riga($id)['stato']);
        self::assertSame(1, (int) $this->riga($id)['nel_monitoraggio'], 'è nel file Excel, come dalla pagina');
        self::assertGreaterThan($prima, count($this->posta->inviate), 'con le email della pagina');
        self::assertStringContainsString("L'hai approvata tu", $this->chiama(self::DIRETTORE, 'GET', ['id' => (string) $id])[1]['messaggio']);
        [, $j] = $this->chiama(self::DIRETTORE, 'GET');
        self::assertSame([$id], array_column($j['decise'], 'id'));
        self::assertSame('Approvata', $this->chiama(self::DOCENTE, 'GET')[1]['mie'][0]['stato']);
    }

    public function testRespingereSenzaMotivoERifiutatoEColMotivoArrivaAChiHaChiesto(): void
    {
        $id = $this->inviata();

        foreach (['', '   '] as $vuoto) {
            $j = $this->decide(self::PRIMA, $id, 'respingi', $vuoto);
            self::assertFalse($j['ok']);
            self::assertStringContainsString('Scrivi il motivo', $j['errore']);
        }
        self::assertSame('da_approvare', $this->riga($id)['stato']);

        self::assertTrue($this->decide(self::PRIMA, $id, 'respingi', 'Manca la data')['ok']);

        self::assertSame('respinta', $this->riga($id)['stato']);
        $mia = $this->chiama(self::DOCENTE, 'GET')[1]['mie'][0];
        self::assertSame(['Respinta', 'Manca la data'], [$mia['stato'], $mia['motivo']]);
    }

    public function testChiNonApprovaOHaUnaltraVoceERifiutato(): void
    {
        $id = $this->inviata();
        foreach ([self::OPERATORE, self::ALTRA_VOCE] as $non) {
            self::assertSame(403, $this->chiama($non, 'GET', ['id' => (string) $id])[0]);
            foreach (['approva', 'respingi'] as $azione) {
                self::assertSame(403, $this->chiama($non, 'POST', [], ['id' => (string) $id, 'azione' => $azione, 'motivo' => 'no', 'fase' => 'da_approvare'])[0]);
            }
            self::assertSame([], $this->daApprovare($non));
        }
        self::assertSame('da_approvare', $this->riga($id)['stato']);
        self::assertSame(404, $this->chiama(self::PRIMA, 'GET', ['id' => '999'])[0]);
        self::assertSame(422, $this->chiama(self::PRIMA, 'POST', [], ['id' => (string) $id, 'azione' => 'cancella'])[0]);
        self::assertSame(405, $this->chiama(self::PRIMA, 'PUT')[0]);
    }

    public function testSeIlTestoECambiatoDopoLaLetturaIlControlloNonSiApprova(): void
    {
        $id = $this->inviata();
        $this->decide(self::PRIMA, $id);
        [, $s] = $this->chiama(self::REVISORE, 'GET', ['id' => (string) $id]);
        $this->db->esegui("UPDATE pubblicazioni SET titolo = 'Titolo corretto da un altro' WHERE id = ?", [$id]);

        [, $j] = $this->chiama(self::REVISORE, 'POST', [], ['id' => (string) $id, 'azione' => 'approva', 'fase' => 'da_rivedere', 'versione' => $s['versione']]);

        self::assertFalse($j['ok']);
        self::assertStringContainsString('corretti dopo che li hai letti', $j['errore']);
        self::assertSame('da_rivedere', $this->riga($id)['stato']);
        [, $j] = $this->chiama(self::REVISORE, 'POST', [], ['id' => (string) $id, 'azione' => 'approva', 'fase' => 'da_rivedere']);
        self::assertFalse($j['ok'], 'senza dire cosa ha letto non si approva');
        self::assertTrue($this->decide(self::REVISORE, $id)['ok'], 'riletto, si approva');
    }

    public function testAProceduraChiusaRestanoLeRichiesteMaNonSeNeChiedonoAltre(): void
    {
        $this->inviata();
        $this->db->esegui('UPDATE impostazioni_sistema SET pubblicazioni_aperta = 0 WHERE id = 1');
        $imp = $this->c->get(ImpostazioniPubblicazioni::class);
        (new \ReflectionProperty($imp, 'cache'))->setValue($imp, null);   // le aveva lette l'invio

        [, $j] = $this->chiama(self::DOCENTE, 'GET');

        self::assertFalse($j['nuova']);
        self::assertNotSame('', $j['chiusa']);
        self::assertCount(1, $j['mie']);
    }

    public function testSenzaTokenIlNucleoRifiuta(): void
    {
        $id = $this->inviata();
        $this->sessione->dati = ['utente_id' => self::PRIMA['id']];
        $passa = new class () implements ControlloAccesso {
            public function verifica(Rotta $rotta, Richiesta $richiesta): bool|Risposta
            {
                return true;
            }
        };
        $csrf = $this->c->get(Csrf::class);
        $nucleo = new Nucleo($this->c, Rotte::elenco(), $passa, $csrf, $this->c->get(\App\Auth\Flash::class), RADICE_SITO);
        $manda = static fn (array $p): Risposta => $nucleo->servi(Richiesta::finta('POST', '/mydibest/api/app/v1/pubblicazioni', [], $p, '/mydibest'));
        $post = ['id' => (string) $id, 'azione' => 'approva', 'fase' => 'da_approvare'];

        self::assertSame(403, $manda($post)->codice());
        self::assertSame(403, $manda($post + ['csrf_token' => 'sbagliato'])->codice());
        self::assertSame('da_approvare', $this->riga($id)['stato']);
        self::assertSame(200, $manda($post + ['csrf_token' => (string) $csrf->token()])->codice());
        self::assertSame('da_rivedere', $this->riga($id)['stato']);
    }
}
