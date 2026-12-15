<?php

declare(strict_types=1);

namespace Tests\Integration\Portale;

use App\Assistenza\Push\ChiaviVapid;
use App\Assistenza\Push\CurvaEc;
use App\Assistenza\Push\InvioPush;
use App\Assistenza\Push\ServizioPush;
use App\Assistenza\Push\SottoscrizioniRepository;
use App\Auth\ScadenzaSessione;
use App\Auth\Sessione;
use App\Core\Ambiente;
use App\Core\Config;
use App\Core\Container;
use App\Core\Database;
use App\Core\IndirizzoClient;
use App\Core\Orologio;
use App\Core\Schema\Definizioni;
use App\Core\Sito;
use App\Http\Richiesta;
use App\Portale\AzioniRapide;
use App\Portale\PulsantiTelefono;
use App\Portale\HomeTelefono;
use App\Portale\Pagine\PaginaAppAzioni;
use App\Portale\Pagine\PaginaPulsantiTelefono;
use App\SosAule\CodaInterventi;
use App\SosAule\ImpostazioniSos;
use App\SosAule\InvitoNotificheSos;
use Tests\Doppi\AuthSessioneInMemoria;
use Tests\Doppi\ClientFinto;
use Tests\Doppi\OrologioFisso;
use Tests\Doppi\ServizioPushFinto;
use Tests\Integration\DatabaseDiProva;

/**
 * GET api/app/v1/azioni, con MariaDB: i pulsanti «Cosa vuoi fare?» per chi non è entrato (con e senza «Sono:»), per uno studente e per un docente, e un
 * modulo spento che fa sparire il suo pulsante. Dati: un'area di eventi e una FSL; laboratori e aule per tutti, l'auto solo per il personale; un modulo di
 * modulistica; pubblicazioni e SOS aperti a docenti e PTA (SOS con un referente).
 */
final class PaginaAppAzioniTest extends DatabaseDiProva
{
    private const STUDENTE = 8;
    private const DOCENTE = 7;

    private Container $c;
    private AuthSessioneInMemoria $sessione;

    protected function tabelle(): array
    {
        $t = Definizioni::tabelle();

        return [
            'utenti' => 'CREATE TABLE utenti (id INT PRIMARY KEY, nome VARCHAR(100), cognome VARCHAR(100), email VARCHAR(255), ruolo_id INT DEFAULT 5)',
            'ruoli' => 'CREATE TABLE ruoli (id INT PRIMARY KEY, nome VARCHAR(100))',
            'impostazioni_sistema' => 'CREATE TABLE impostazioni_sistema (id INT PRIMARY KEY)',
            'configurazione_portale' => 'CREATE TABLE configurazione_portale (id INT PRIMARY KEY, pulsanti_telefono TEXT NULL)',
            'pagine_eventi' => "CREATE TABLE pagine_eventi (id INT PRIMARY KEY, slug VARCHAR(100), titolo VARCHAR(200), sottotitolo VARCHAR(255) DEFAULT '', visibile TINYINT DEFAULT 1, ordine INT DEFAULT 0, gestore_utente_id INT DEFAULT NULL)",
            'risorse' => $t['risorse'],
            'push_sottoscrizioni' => self::tabellaVera('push_sottoscrizioni'),
            'didattica_moduli' => $t['didattica_moduli'],
            'personale_ateneo' => $t['personale_ateneo'],
            'sos_aule' => $t['sos_aule'],
            'sos_referenti' => $t['sos_referenti'],
            'pubblicazioni' => $t['pubblicazioni'],
            'pubblicazioni_persone' => $t['pubblicazioni_persone'],
        ];
    }

    protected function setUp(): void
    {
        require_once RADICE_SITO . '/inc/sezioni.php';
        if (self::$conn !== null) {
            self::$conn->query('DROP TABLE IF EXISTS `pubblicazioni_allegati`'); // di altre prove: punta a pubblicazioni e la terrebbe piena
        }
        parent::setUp();
        $this->allineaColonne();
        $this->db->esegui("INSERT INTO ruoli (id, nome) VALUES (3, 'Studenti'), (6, 'Docenti')");
        $this->db->esegui("INSERT INTO utenti (id, nome, cognome, email, ruolo_id) VALUES (7, 'Mario', 'Bianchi', 'mario@unical.it', 6), (8, 'Anna', 'Neri', 'anna@studenti.unical.it', 3)");
        $this->db->esegui("INSERT INTO impostazioni_sistema (id, sos_aperto, pubblicazioni_aperta, assistenza_attiva) VALUES (1, 1, 1, 1)");
        $this->db->esegui('INSERT INTO configurazione_portale (id) VALUES (1)');
        $this->db->esegui("INSERT INTO pagine_eventi (id, slug, titolo, tipo_area) VALUES (1, 'openlab', 'OpenLab', 'eventi'), (2, 'fsl', 'FSL', 'fsl'), (3, 'laboratori', 'Laboratori', 'calendario'), (4, 'auto', 'Parco auto', 'calendario')");
        foreach ([[3, 'Microscopio', 'laboratorio', 'tutti'], [3, 'Aula 1', 'aula', 'tutti'], [4, 'Panda', 'veicolo', 'personale']] as [$area, $nome, $tipo, $accesso]) {
            $this->db->esegui('INSERT INTO risorse (pagina_id, nome, tipo, accesso, attiva) VALUES (?, ?, ?, ?, 1)', [$area, $nome, $tipo, $accesso]);
        }
        $this->db->esegui("INSERT INTO didattica_moduli (titolo, categoria, attivo, ambito) VALUES ('Domanda di laurea', 'Tesi', 1, 'didattica')");
        $this->db->esegui("INSERT INTO personale_ateneo (id, nome, cognome, email, attivo) VALUES ('P1', 'Luca', 'Verdi', 'luca@unical.it', 1)");
        $this->db->esegui("INSERT INTO sos_referenti (ambito, persona_id) VALUES ('riserva', 'P1')");

        $this->sessione = new AuthSessioneInMemoria();
        $c = new Container();
        $c->istanza(Container::class, $c);
        // come App: ogni modulo registra i suoi servizi (le regole dei pulsanti attraversano più moduli)
        foreach (glob(RADICE_SITO . '/src/*/Registrazione.php') ?: [] as $f) {
            $registrazione = 'App\\' . basename(dirname($f)) . '\\Registrazione';
            $registrazione::registra($c);
        }
        // dopo registra(): set() butta via le istanze messe prima
        $c->istanza(Database::class, $this->db);
        $c->istanza(Sessione::class, $this->sessione);
        $c->istanza(Orologio::class, new OrologioFisso('2026-12-13 10:00:00'));
        $c->istanza(IndirizzoClient::class, new ClientFinto());
        $c->istanza(Sito::class, new Sito(dirname(__DIR__, 3), 'https://portale.test/mydibest'));
        $c->istanza(\App\Infrastructure\Mail\Mailer::class, new \App\Infrastructure\Mail\MailerDaFunzione($this->db));
        $this->c = $c;
    }

    /** @return array<string, mixed> */
    private function chiedi(?int $utente = null, string $sono = ''): array
    {
        unset($this->sessione->dati['utente_id']);
        if ($utente !== null) {
            $this->sessione->dati['utente_id'] = $utente;
        }
        $c = $this->c->get(PaginaAppAzioni::class);
        $r = $c(Richiesta::finta('GET', '/mydibest/api/app/v1/azioni' . ($sono !== '' ? '?sono=' . $sono : ''), $sono !== '' ? ['sono' => $sono] : []));
        self::assertSame(200, $r->codice());

        return json_decode($r->corpo(), true, 8, JSON_THROW_ON_ERROR);
    }

    /** @param array<string, mixed> $d @return list<string> */
    private static function chiavi(array $d): array
    {
        return array_column($d['azioni'], 'chiave');
    }

    public function testSenzaAccessoLeAzioniPubblicheELeSceltePerIlProfilo(): void
    {
        $d = $this->chiedi();

        self::assertTrue($d['ok']);
        self::assertFalse($d['collegato']);
        self::assertSame('', $d['nome']);
        self::assertSame(['studente', 'personale', 'scuola', 'azienda'], array_column($d['scelte'], 'chiave'));
        self::assertSame(['evento', 'scuola', 'laboratorio', 'aula', 'auto', 'modulistica', 'convenzione', 'assistenza'], self::chiavi($d));
        $perChiave = array_column($d['azioni'], null, 'chiave');
        self::assertSame('fsl.php', $perChiave['scuola']['link']);
        self::assertSame('prenotazioni.php#gruppo-laboratori', $perChiave['laboratorio']['link']);
        self::assertTrue($perChiave['laboratorio']['accesso'], 'per prenotare serve l\'accesso');
        self::assertFalse($perChiave['evento']['accesso']);
    }

    public function testLaSceltaDiChiNonEntratoCambiaIPulsantiSenzaDarePermessi(): void
    {
        self::assertSame(['evento', 'scuola', 'laboratorio', 'aula', 'modulistica', 'assistenza'], self::chiavi($this->chiedi(null, 'studente')));
        self::assertSame(['evento', 'scuola', 'laboratorio', 'aula', 'auto', 'pubblicazione', 'sos', 'assistenza'], self::chiavi($this->chiedi(null, 'personale')));
        self::assertSame(['evento', 'scuola', 'laboratorio', 'aula', 'assistenza'], self::chiavi($this->chiedi(null, 'scuola')));
        self::assertSame(['evento', 'laboratorio', 'aula', 'convenzione', 'assistenza'], self::chiavi($this->chiedi(null, 'azienda')));
        self::assertSame('', $this->chiedi(null, 'rettore')['sono'], 'una scelta inventata non vale');
    }

    public function testLoStudenteVedeLeSueAzioni(): void
    {
        $d = $this->chiedi(self::STUDENTE, 'personale');

        self::assertTrue($d['collegato']);
        self::assertSame('Anna', $d['nome']);
        self::assertSame([], $d['scelte']);
        self::assertSame('', $d['sono'], 'a chi è entrato la scelta non conta');
        self::assertSame(['evento', 'scuola', 'laboratorio', 'aula', 'modulistica', 'assistenza'], self::chiavi($d));
        self::assertNotContains(true, array_column($d['azioni'], 'accesso'));
    }

    public function testIlDocenteVedeAutoPubblicazioneESos(): void
    {
        self::assertSame(['evento', 'scuola', 'laboratorio', 'aula', 'auto', 'pubblicazione', 'mie_pubblicazioni', 'sos', 'assistenza'], self::chiavi($this->chiedi(self::DOCENTE)));
    }

    public function testLePubblicazioniHannoIPulsantiDiChiChiedeEDiChiApprova(): void
    {
        // a procedura chiusa «Le mie pubblicazioni» resta solo a chi ne ha già inviata una
        $this->db->esegui('UPDATE impostazioni_sistema SET pubblicazioni_aperta = 0 WHERE id = 1');
        self::assertNotContains('mie_pubblicazioni', self::chiavi($this->chiedi(self::DOCENTE)));
        self::assertNotContains('pubblicazioni_approva', self::chiavi($this->chiedi(self::DOCENTE)));
        $this->db->esegui("INSERT INTO pubblicazioni (utente_id, richiedente, titolo, data_evento, stato, origine) VALUES (7, 'Bianchi Mario', 'Notte', '2026-12-05', 'da_decidere', 'form')");
        self::assertContains('mie_pubblicazioni', self::chiavi($this->chiedi(self::DOCENTE)));

        // Mario diventa il Direttore
        $this->db->esegui("UPDATE utenti SET persona_id = 'P1' WHERE id = 7");
        $this->db->esegui("INSERT INTO pubblicazioni_persone (ruolo, persona_id) VALUES ('direttore', 'P1')");

        $mio = array_values(array_filter($this->chiedi(self::DOCENTE)['azioni'], static fn (array $a): bool => $a['chiave'] === 'pubblicazioni_approva'));
        self::assertSame('Pubblicazioni da approvare (1)', $mio[0]['titolo']);
        self::assertStringEndsWith('approva_pubblicazioni.php', $mio[0]['link']);
    }

    public function testChiIntervieneInAulaHaIlPulsanteDelleRichiesteSos(): void
    {
        // Mario diventa responsabile di riserva (P1)
        $this->db->esegui("UPDATE utenti SET persona_id = 'P1' WHERE id = 7");

        $azioni = $this->chiedi(self::DOCENTE)['azioni'];
        $mio = array_values(array_filter($azioni, static fn (array $a): bool => $a['chiave'] === 'sos_interventi'));
        self::assertCount(1, $mio);
        self::assertStringEndsWith('sos_interventi.php', $mio[0]['link']);
    }

    public function testLInvitoSosAChiIntervieneSenzaDispositiviIscritti(): void
    {
        $mario = fn (): ?array => $this->db->riga('SELECT * FROM utenti WHERE id = 7');
        $push = static function (bool $attivo, bool $iscritto): ServizioPush {
            $chiavi = $attivo ? CurvaEc::genera() : null;
            $vapid = new ChiaviVapid(new Config($chiavi === null ? [] : ['PUSH_VAPID_PUBLIC' => CurvaEc::b64uCodifica($chiavi['pubblica']), 'PUSH_VAPID_PRIVATE' => CurvaEc::b64uCodifica($chiavi['privata'])]), new OrologioFisso('2026-12-13 10:00:00'));
            $repo = new SottoscrizioniRepository(self::$conn === null ? throw new \LogicException() : new Database(self::$conn));
            if ($iscritto) {
                $repo->salva(['endpoint' => 'https://push.example.org/telefono-di-mario', 'p256dh' => 'x', 'auth' => 'y'], SottoscrizioniRepository::PERSONA, 7, null, 'Chrome', '2026-12-13 09:00:00');
            }

            return new ServizioPush(new InvioPush($vapid, new ServizioPushFinto(), new Ambiente(false)), $repo, $vapid, new OrologioFisso('2026-12-13 10:00:00'));
        };
        $serve = fn (ServizioPush $p): bool => (new InvitoNotificheSos($this->c->get(ImpostazioniSos::class), $this->c->get(CodaInterventi::class), $p))->serve($mario());

        self::assertFalse($serve($push(true, false)), 'non interviene in aula');
        $this->db->esegui("UPDATE utenti SET persona_id = 'P1' WHERE id = 7");
        self::assertTrue($serve($push(true, false)));
        self::assertFalse($serve($push(false, false)), 'senza chiavi del server le notifiche non ci sono');
        self::assertFalse($serve($push(true, true)), 'ha già un telefono iscritto');
    }

    public function testUnModuloSpentoFaSparireIlSuoPulsante(): void
    {
        $this->db->esegui('UPDATE impostazioni_sistema SET sos_aperto = 0, pubblicazioni_aperta = 0, assistenza_attiva = 0 WHERE id = 1');
        $this->db->esegui("UPDATE risorse SET attiva = 0 WHERE tipo = 'veicolo'");
        $this->db->esegui('UPDATE pagine_eventi SET visibile = 0 WHERE id IN (1, 2)');

        // il container tiene le impostazioni già lette: se ne fa uno nuovo, come succede a ogni richiesta
        self::assertSame(['laboratorio', 'aula'], self::chiavi($this->chiedi(self::DOCENTE)));
    }

    public function testConPiuAreeFslVinceQuellaCheSiChiamaFsl(): void
    {
        $this->db->esegui("UPDATE pagine_eventi SET tipo_area = 'fsl' WHERE id = 1");

        self::assertSame('fsl.php', array_column($this->chiedi()['azioni'], 'link', 'chiave')['scuola']);
    }

    public function testIPulsantiSceltiDalPannelloValgonoPerLApp(): void
    {
        $this->c->get(PulsantiTelefono::class)->salva([
            ['chiave' => 'assistenza', 'acceso' => '1', 'titolo' => 'Scrivici', 'chi' => ['studente', 'inventato']],
            ['chiave' => 'mio_nuovo', 'acceso' => '1', 'titolo' => 'Moduli per gli studenti', 'chi' => ['studente'], 'link' => 'https://www.unical.it/moduli', 'icona' => 'modulistica'],
            ['chiave' => 'mio_7', 'acceso' => '1', 'titolo' => 'Senza indirizzo buono', 'chi' => ['studente'], 'link' => 'javascript:alert(1)'],
            ['chiave' => 'evento', 'titolo' => '', 'chi' => ['studente']], // spento
            ['chiave' => 'modulistica', 'acceso' => '1', 'titolo' => '', 'chi' => ['personale']],
            ['chiave' => 'mai_visto', 'acceso' => '1', 'titolo' => 'X', 'chi' => ['studente']],
        ]);

        $d = $this->chiedi(null, 'studente');
        self::assertSame(['assistenza', 'mio_1', 'scuola', 'laboratorio', 'aula'], self::chiavi($d), 'ordine scelto, spenti via, quelli mai salvati in fondo');
        self::assertSame('Scrivici', $d['azioni'][0]['titolo']);
        self::assertSame(['chiave' => 'mio_1', 'titolo' => 'Moduli per gli studenti', 'icona' => 'modulistica', 'link' => 'https://www.unical.it/moduli', 'accesso' => false], $d['azioni'][1]);
        self::assertSame(['modulistica', 'scuola'], array_slice(self::chiavi($this->chiedi(self::DOCENTE)), 0, 2), 'i docenti ora vedono la modulistica');

        $this->c->get(PulsantiTelefono::class)->ripristina();
        self::assertSame('evento', self::chiavi($this->chiedi(null, 'studente'))[0]);
    }

    public function testUnPulsanteSceltoNonAccendeUnServizioSpento(): void
    {
        $this->db->esegui('UPDATE didattica_moduli SET attivo = 0');
        $this->c->get(PulsantiTelefono::class)->salva([['chiave' => 'modulistica', 'acceso' => '1', 'titolo' => 'Modulistica', 'chi' => array_keys(PulsantiTelefono::GRUPPI)]]);

        self::assertNotContains('modulistica', self::chiavi($this->chiedi(null, 'studente')));
    }

    public function testIlPannelloSalvaIPulsantiESeUnoESbagliatoNonSalvaNiente(): void
    {
        $invia = fn (array $post) => ($this->c->get(PaginaPulsantiTelefono::class))(Richiesta::finta('POST', '/mydibest/admin/pulsanti_telefono.php', [], $post));
        $salvato = fn (): string => (string) $this->db->valore('SELECT pulsanti_telefono FROM configurazione_portale WHERE id = 1');
        $buono = ['chiave' => 'mio_nuovo', 'acceso' => '1', 'titolo' => 'Moduli', 'link' => 'modulistica.php', 'chi' => ['studente']];

        self::assertStringStartsWith('pulsanti_telefono.php', (string) $invia(['voci' => [$buono, ['titolo' => ''] + $buono]])->intestazione('Location'));
        self::assertSame('', $salvato(), 'un pulsante senza nome: niente a metà');
        $invia([]);
        self::assertSame('', $salvato(), 'un invio vuoto non cancella i pulsanti');
        $invia(['voci' => [$buono]]);
        self::assertSame('mio_1', json_decode($salvato(), true)[0]['chiave']);
        $invia(['ripristina' => '1']);
        self::assertSame('', $salvato());
    }

    /** @dataProvider indirizzi */
    public function testGliIndirizziDeiPulsantiAggiunti(string $link, bool $valido): void
    {
        self::assertSame($valido, PulsantiTelefono::linkValido($link));
    }

    /** @return array<string, array{string, bool}> */
    public static function indirizzi(): array
    {
        return [
            'pagina' => ['modulistica.php', true], 'pagina con filtro e ancora' => ['agenda.php?scuole=1#oggi', true], 'https' => ['https://dibest.unical.it/scuole/', true],
            'http' => ['http://dibest.unical.it', false], 'script' => ['javascript:alert(1)', false], 'altro sito senza schema' => ['//cattivo.example/x.php', false],
            'fuori dal portale' => ['../altro/x.php', false], 'apici' => ['a.php?x="y', false], 'vuoto' => ['', false],
        ];
    }

    public function testASessioneScadutaRispondeComeAChiNonEEntratoEFaProseguireSoloQuestaApi(): void
    {
        $this->sessione->scrivi(ScadenzaSessione::DA_CHIUDERE, true);

        $d = $this->chiedi();

        self::assertFalse($d['collegato']);
        self::assertTrue($d['scaduta']);
        self::assertTrue(ScadenzaSessione::pubblicaAncheScaduta('/mydibest/api/app/v1/azioni', 'GET'));
        self::assertFalse(ScadenzaSessione::pubblicaAncheScaduta('/mydibest/api/app/v1/azioni', 'POST'));
        self::assertFalse(ScadenzaSessione::pubblicaAncheScaduta('/mydibest/api/app/v1/home', 'GET'));
        self::assertFalse(ScadenzaSessione::pubblicaAncheScaduta('/mydibest/area_personale.php', 'GET'));
    }

    public function testLaHomeDelSitoSulTelefonoHaGliStessiPulsantiDellApp(): void
    {
        $home = $this->c->get(HomeTelefono::class);

        $d = $home->dati(null, 'studente');
        self::assertSame(0, $d['entrato']);
        self::assertSame(array_column($this->chiedi(null, 'studente')['azioni'], 'titolo'), array_column($d['azioni'], 'titolo'));
        self::assertSame([1, 0, 0, 0], array_column($d['scelte'], 'attiva'));
        self::assertSame(['scelte' => $d['scelte'], 'azioni' => $d['azioni']], $home->pulsanti(null, 'studente'), 'da computer gli stessi pulsanti');
        self::assertSame('index.php#cosa-vuoi-fare', $d['scelte'][0]['url'], 'un altro tocco toglie la scelta');
        self::assertSame('index.php?sono=scuola#cosa-vuoi-fare', $d['scelte'][2]['url']);
        self::assertNotContains('fa-arrow-right', array_column($d['azioni'], 'icona'), 'ogni pulsante ha la sua icona');
        self::assertSame([0, 0, 0, 0], array_column($home->dati(null, 'rettore')['scelte'], 'attiva'), 'una scelta inventata non vale');
    }

    /** @dataProvider browser */
    public function testLaHomeDaTelefonoServeSoloAUnTelefonoFuoriDallApp(string $ua, bool $attesa): void
    {
        self::assertSame($attesa, HomeTelefono::serve($ua));
    }

    /** @return array<string, array{string, bool}> */
    public static function browser(): array
    {
        return [
            'Chrome su Android' => ['Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 Chrome/130 Mobile Safari/537.36', true],
            'Safari su iPhone' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) Version/18.0 Mobile/15E148 Safari/604.1', true],
            'iPad' => ['Mozilla/5.0 (iPad; CPU OS 12_0 like Mac OS X) Mobile/15E148 Safari/604.1', false],
            'computer' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/130 Safari/537.36', false],
            'l\'app Android, che ha la sua Home' => ['Mozilla/5.0 (Linux; Android 14) Chrome/130 Mobile Safari/537.36 MyDiBESTApp/2.1 (Android)', false],
            'nessuno' => ['', false],
        ];
    }

    public function testSoloLettura(): void
    {
        $r = ($this->c->get(PaginaAppAzioni::class))(Richiesta::finta('POST', '/mydibest/api/app/v1/azioni'));

        self::assertSame(405, $r->codice());
        self::assertTrue(AzioniRapide::sceltaValida('scuola'));
    }
}
