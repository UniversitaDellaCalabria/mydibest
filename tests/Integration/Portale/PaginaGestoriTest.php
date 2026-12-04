<?php

declare(strict_types=1);

namespace Tests\Integration\Portale;

use App\Auth\Abilitazioni\GestoriInAttesa;
use App\Auth\Abilitazioni\ServizioGestori;
use App\Auth\Sessione;
use App\Core\App;
use App\Core\IndirizzoClient;
use App\Core\Schema\Definizioni;
use App\Http\Richiesta;
use App\Http\Risposta;
use App\Http\Vista;
use App\Portale\Pagine\PaginaGestori;
use App\Portale\Pannello\AccessoPannello;
use Tests\Doppi\AuthSessioneInMemoria;
use Tests\Doppi\ClientFinto;
use Tests\Integration\Auth\ProfiliPannelloBase;

require_once RADICE_SITO . '/inc/csp.php';

/**
 * Persone e permessi › Chi gestisce cosa (App\Portale\Pagine\PaginaGestori) senza browser, coi modelli VERI e testata finta.
 * Profili e aree sono quelli di ProfiliPannelloBase (1 amministratore, 4 docente senza nulla, 11 modulo Didattica, 18 ufficio Assistenza).
 */
final class PaginaGestoriTest extends ProfiliPannelloBase
{
    private const FILE = ['header.php', 'footer.php', 'viste/pannello/gestori.php', 'viste/pannello/gestori_persona.php'];

    private AuthSessioneInMemoria $sessione;
    private string $cartella = '';
    private ?string $radicePrima = null;
    /** @var array<string, array{0: string, 1: string}> */
    private array $layoutPrima = [];

    protected function setUp(): void
    {
        parent::setUp();
        $defs = Definizioni::tabelle();
        $cols = Definizioni::colonne();
        $aggiungi = static function (string $tabella, string $spec): void {
            self::$conn->query("ALTER TABLE `$tabella` " . preg_replace('/\s+(AFTER|FIRST)\b(\s+`?\w+`?)?/i', '', $spec));
        };
        foreach (['ultimo_accesso', 'email_personalizzata', 'email_verificata_il'] as $colonna) {
            $aggiungi('utenti', (string) $cols['utenti'][$colonna]);
        }
        $aggiungi('pagine_eventi', (string) $cols['pagine_eventi']['notifiche_gestori_ids']);
        foreach (['abilitazioni_attesa', 'personale_ateneo'] as $t) {
            self::$conn->query("DROP TABLE IF EXISTS `$t`");
            self::$conn->query($defs[$t]);
            foreach ($cols[$t] ?? [] as $spec) {
                $aggiungi($t, (string) (is_array($spec) ? $spec[0] : $spec));
            }
        }
        self::$conn->query('DROP TABLE IF EXISTS log_attivita');
        self::$conn->query('CREATE TABLE log_attivita (id INT AUTO_INCREMENT PRIMARY KEY, utente_id INT DEFAULT NULL, azione VARCHAR(255) NOT NULL, dettagli_json TEXT DEFAULT NULL, indirizzo_ip VARCHAR(45) DEFAULT NULL, data_ora DATETIME DEFAULT CURRENT_TIMESTAMP)');
        $this->db->esegui("INSERT INTO personale_ateneo (id, cognome, nome, email) VALUES ('PX', 'Verdi', 'Elia', 'collega@prova.it'), ('PY', 'Neri', 'Dora', 'nuova@prova.it')");
        $this->entra(1);

        $this->cartella = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pagina_gestori_' . bin2hex(random_bytes(4));
        mkdir($this->cartella . '/viste/pannello', 0777, true);
        file_put_contents($this->cartella . '/header.php', '<?php echo "<html><body>"; ?>');
        file_put_contents($this->cartella . '/footer.php', '</body></html>');
        foreach (array_slice(self::FILE, 2) as $f) {
            copy(RADICE_SITO . '/' . $f, $this->cartella . '/' . $f); // i modelli VERI
        }
        $this->radicePrima = Vista::usaRadice($this->cartella);
        $this->layoutPrima = $this->testataFinta();
    }

    /** @return array<string, array{0: string, 1: string}> i layout di prima */
    private function testataFinta(): array
    {
        return Vista::layout(['sito' => ['header.php', 'footer.php'], 'pannello' => ['header.php', 'footer.php']]);
    }

    protected function tearDown(): void
    {
        Vista::usaRadice($this->radicePrima);
        Vista::layout($this->layoutPrima ?: ['sito' => ['header.php', 'footer.php'], 'pannello' => ['header.php', 'footer.php']]);
        foreach (self::FILE as $f) {
            @unlink($this->cartella . '/' . $f);
        }
        @rmdir($this->cartella . '/viste/pannello');
        @rmdir($this->cartella . '/viste');
        @rmdir($this->cartella);
        parent::tearDown();
    }

    /** Un container nuovo con quella persona collegata. */
    private function entra(int $utente): void
    {
        $this->sessione = new AuthSessioneInMemoria();
        $this->sessione->dati = ['utente_id' => $utente];
        $c = App::avvia(self::$conn);
        $c->istanza(Sessione::class, $this->sessione);
        $c->istanza(IndirizzoClient::class, new ClientFinto());
        $this->testataFinta(); // il container nuovo rimette le testate vere del portale
    }

    /** @param array<string, string> $query */
    private function apri(array $query = []): Risposta
    {
        return (App::get(PaginaGestori::class))(Richiesta::finta('GET', '/admin/gestori.php', $query));
    }

    /**
     * @param array<string, mixed> $post
     * @param array<string, string> $query
     */
    private function invia(array $post, array $query = []): Risposta
    {
        return (App::get(PaginaGestori::class))(Richiesta::finta('POST', '/admin/gestori.php', $query, $post));
    }

    private function servizio(): ServizioGestori
    {
        return App::get(ServizioGestori::class);
    }

    private function messaggio(): string
    {
        return (string) ($this->sessione->dati['_flash']['msg'] ?? '');
    }

    private function inAttesa(string $email): int
    {
        return (int) $this->db->valore('SELECT COUNT(*) FROM abilitazioni_attesa WHERE email = ?', [$email]);
    }

    public function testChiNonEAmministratoreNonEntra(): void
    {
        $richiesta = Richiesta::finta('GET', '/admin/gestori.php');
        $this->assertTrue(App::get(AccessoPannello::class)->decidi($richiesta, 'gestori.php'));

        $this->entra(11); // ha tutto il modulo Didattica, ma non è amministratore
        $esito = App::get(AccessoPannello::class)->decidi($richiesta, 'gestori.php');

        $this->assertInstanceOf(Risposta::class, $esito);
        $this->assertSame(403, $esito->codice());
    }

    public function testDueModuliInUnSoloSalva(): void
    {
        $scheda = $this->apri(['persona' => '4'])->corpo();
        $this->assertStringContainsString('name="persona" value="4"', $scheda);
        $this->assertSame(1, substr_count($scheda, 'name="salva"'), 'un solo «Salva»');

        $this->invia(['salva' => '1', 'persona' => '4', 'modulo' => ['didattica', 'forms'], 'area' => ['10' => ['scelta' => 'tutta', 'email' => '1'], '12' => ['scelta' => 'niente']]]);

        $scelta = $this->servizio()->leggi(4);
        $this->assertSame(['didattica', 'forms'], $scelta['moduli']);
        $this->assertSame([10], array_keys($scelta['aree']));
        $this->assertTrue($scelta['aree'][10]['tutta']);
        $this->assertSame('Salvato.', $this->messaggio());
        $this->assertSame(1, (int) $this->db->valore("SELECT COUNT(*) FROM log_attivita WHERE azione = 'Gestori: abilitazioni salvate'"));

        $elenco = $this->apri()->corpo();
        $this->assertStringContainsString('Cognome4 Nome4', $elenco);
        $this->assertStringContainsString('solo: «Eventi»: tutta', $elenco);
    }

    public function testUnValoreFuoriCatalogoNonSalvaNiente(): void
    {
        $this->invia(['salva' => '1', 'persona' => '4', 'modulo' => ['forms'], 'area' => ['10' => ['scelta' => 'parte', 'attivita' => ['999']]]]);

        $this->assertSame(['moduli' => [], 'funzioni' => [], 'aree' => []], $this->servizio()->leggi(4));
        $this->assertStringContainsString('non è valido', $this->messaggio());
    }

    public function testLAttivitaArchiviataRestaSalvandoAltro(): void
    {
        $this->db->esegui('UPDATE eventi SET archiviato = 1 WHERE id = 101');
        $this->servizio()->salva(4, ['aree' => [10 => ['tutta' => false, 'tipi' => [], 'attivita' => [101]]]], 1);

        $scheda = $this->apri(['persona' => '4'])->corpo();
        $this->assertMatchesRegularExpression('~value="101" checked> Evento B \(archiviata\)~', $scheda);

        // il modulo rimanda quello che mostrava, con in più un altro modulo e un'altra attività
        $this->invia(['salva' => '1', 'persona' => '4', 'modulo' => ['forms'], 'area' => ['10' => ['scelta' => 'parte', 'attivita' => ['100', '101']]]]);

        $scelta = $this->servizio()->leggi(4);
        $this->assertSame(['forms'], $scelta['moduli']);
        $this->assertEqualsCanonicalizing([100, 101], $scelta['aree'][10]['attivita']);
    }

    public function testUnEmailNonVerificataNonRiceveNulla(): void
    {
        // un account si è scritto a mano l'email di un'altra persona dell'anagrafe, senza confermarla
        $this->db->esegui("INSERT INTO utenti (id, nome, cognome, email, ruolo_id, email_personalizzata) VALUES (30, 'Finto', 'Collega', 'collega@prova.it', 5, 1)");

        $r = $this->apri(['anagrafe' => 'PX']);
        $this->assertSame(200, $r->codice(), 'non si arriva a quell\'account');
        $this->assertStringContainsString('name="anagrafe" value="PX"', $r->corpo());

        $this->invia(['salva' => '1', 'anagrafe' => 'PX', 'funzione' => ['modulo_pubblicazioni']]);

        $this->assertSame(['moduli' => [], 'funzioni' => [], 'aree' => []], $this->servizio()->leggi(30));
        $this->assertSame(1, $this->inAttesa('collega@prova.it'));

        // confermata l'email, la persona dell'anagrafe porta al suo account
        $this->db->esegui('UPDATE utenti SET email_verificata_il = NOW() WHERE id = 30');
        $this->entra(1);
        $this->assertSame(303, $this->apri(['anagrafe' => 'PX'])->codice());
    }

    public function testPersonaSenzaAccount(): void
    {
        $scheda = $this->apri(['anagrafe' => 'PY'])->corpo();
        $this->assertStringContainsString('vale dal primo accesso', $scheda);
        // anche i moduli con il nome lungo si possono mettere in attesa (abilitazioni_attesa.ambito è largo 40)
        $this->assertMatchesRegularExpression('~value="amministrazione" id="m_amministrazione">~', $scheda);

        $this->invia(['salva' => '1', 'anagrafe' => 'PY', 'modulo' => ['forms', 'amministrazione'], 'funzione' => ['assistenza'], 'area' => ['10' => ['scelta' => 'tutta']]]);

        $attesa = App::get(GestoriInAttesa::class)->leggi('nuova@prova.it', 'PY');
        $this->assertSame(['forms', 'amministrazione'], $attesa['moduli']);
        $this->assertSame(['assistenza'], $attesa['funzioni']);
        $this->assertTrue($attesa['aree'][10]['tutta']);
        $this->assertSame(1, (int) $this->db->valore("SELECT COUNT(*) FROM uffici_persone p JOIN uffici u ON u.id = p.ufficio_id WHERE u.chiave = 'assistenza' AND p.email = 'nuova@prova.it'"), 'Assistenza vale subito');

        $elenco = $this->apri()->corpo();
        $this->assertStringContainsString('In attesa del primo accesso', $elenco);
        $this->assertStringContainsString('Dora Neri', $elenco);

        $this->assertSame(1, preg_match('~name="annulla_attesa" value="(\d+)"~', $elenco, $m));
        $this->invia(['annulla_attesa' => $m[1]]);
        $this->assertSame(0, $this->inAttesa('nuova@prova.it'));
    }

    public function testPersonaEsterna(): void
    {
        $this->assertStringContainsString('nuova=1', $this->apri()->corpo());
        $scheda = $this->apri(['nuova' => '1'])->corpo();
        $this->assertStringContainsString('name="nuova" value="1"', $scheda);
        $this->assertStringContainsString('name="email" id="gstEmail"', $scheda);

        $r = $this->invia(['salva' => '1', 'nuova' => '1', 'nome' => 'Ugo Esterno', 'email' => 'Ugo@Fuori.it', 'modulo' => ['forms']], ['nuova' => '1']);

        $this->assertSame(303, $r->codice());
        $this->assertStringNotContainsString('fuori.it', (string) $r->intestazione('Location'), 'l\'email non passa nell\'indirizzo');
        $this->assertSame(['forms'], App::get(GestoriInAttesa::class)->leggi('ugo@fuori.it', '')['moduli']);
        $this->assertStringContainsString('Ugo Esterno', $this->apri()->corpo());

        // la stessa email una seconda volta: si apre ciò che c'è già, senza salvare
        $r = $this->invia(['salva' => '1', 'nuova' => '1', 'nome' => 'Altro nome', 'email' => 'ugo@fuori.it', 'modulo' => ['didattica']]);

        $this->assertStringContainsString('&attesa=', (string) $r->intestazione('Location'));
        $this->assertStringNotContainsString('fuori.it', (string) $r->intestazione('Location'));
        $this->assertSame(['forms'], App::get(GestoriInAttesa::class)->leggi('ugo@fuori.it', '')['moduli']);
        $this->assertSame(1, $this->inAttesa('ugo@fuori.it'));
    }

    public function testSenzaNessunaSpuntaNonDiceSalvato(): void
    {
        $r = $this->invia(['salva' => '1', 'nuova' => '1', 'nome' => 'Ugo Esterno', 'email' => 'vuoto@fuori.it'], ['nuova' => '1']);

        $this->assertStringContainsString('&nuova=1', (string) $r->intestazione('Location'));
        $this->assertStringContainsString('Non c\'era niente da salvare', $this->messaggio());
        $this->assertStringNotContainsString('Salvato', $this->messaggio());
        $this->assertSame(0, $this->inAttesa('vuoto@fuori.it'));

        $this->invia(['salva' => '1', 'anagrafe' => 'PY']);

        $this->assertStringContainsString('Non c\'era niente da salvare', $this->messaggio());
        $this->assertSame(0, $this->inAttesa('nuova@prova.it'));
    }

    public function testEmailGiaVerificataSuUnAccountSiApreSenzaSalvare(): void
    {
        $r = $this->invia(['salva' => '1', 'nuova' => '1', 'nome' => 'Chiunque', 'email' => 'u4@prova.it', 'modulo' => ['forms']]);

        $this->assertStringContainsString('&persona=4', (string) $r->intestazione('Location'));
        $this->assertSame(['moduli' => [], 'funzioni' => [], 'aree' => []], $this->servizio()->leggi(4));
        $this->assertSame(0, $this->inAttesa('u4@prova.it'));
        $this->assertStringContainsString('Non è stato salvato niente', $this->messaggio());
    }

    public function testLaSchedaDiceCosaArrivaDagliUfficiELElencoNonRipete(): void
    {
        $scheda = $this->apri(['persona' => '18'])->corpo();
        $this->assertStringContainsString('Dagli uffici:', $scheda);
        $this->assertStringContainsString('(ufficio «Assistenza»)', $scheda);
        $this->assertStringNotContainsString('Dagli uffici:', $this->apri(['persona' => '4'])->corpo());

        // chi è nell'ufficio Assistenza e ha un account: una volta sola, con l'account
        $elenco = $this->apri(['modulo' => 'didattica'])->corpo();
        $this->assertStringContainsString('Cognome18 Nome18', $elenco);
        $this->assertStringNotContainsString('>Assistente<', $elenco);
    }

    public function testLaVistaDiUnModuloMostraAncheChiArrivaDaUnUfficio(): void
    {
        // nell'ufficio Assistenza c'è anche chi non ha un account (chi ce l'ha compare una volta sola, fra le persone)
        $this->db->esegui("INSERT INTO uffici_persone (ufficio_id, email, nominativo) SELECT id, 'senza@prova.it', 'Senza Account' FROM uffici WHERE chiave = 'assistenza'");
        $corpo = $this->apri(['modulo' => 'didattica'])->corpo();

        $this->assertStringContainsString('Cognome11 Nome11', $corpo);
        $this->assertStringContainsString('tutto il modulo', $corpo);
        $this->assertStringContainsString('dall\'ufficio «Assistenza»', $corpo);
        $this->assertStringNotContainsString('Amministratori', $corpo);
    }
}
