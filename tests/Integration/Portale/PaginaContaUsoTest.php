<?php

declare(strict_types=1);

namespace Tests\Integration\Portale;

use App\Auth\GruppiUtente;
use App\Auth\SimulazioneAccesso;
use App\Auth\UtenteRepository;
use App\Core\Ambiente;
use App\Core\Sito;
use App\Http\Richiesta;
use App\Infrastructure\Audit\AuditLog;
use App\Portale\AreeRepository;
use App\Portale\CacheConfigurazione;
use App\Portale\ConfigurazioneRepository;
use App\Portale\Pagine\PaginaContaUso;
use App\Portale\PulsantiTelefono;
use App\Sistema\ContaUso;
use App\Sistema\UsoRepository;
use Tests\Doppi\AuthSessioneInMemoria;
use Tests\Doppi\OrologioFisso;
use Tests\Integration\DatabaseDiProva;

/** Il conteggio d'uso (App\Portale\Pagine\PaginaContaUso) con una Richiesta::finta() e il database di prova. La radice del sito è temporanea. */
final class PaginaContaUsoTest extends DatabaseDiProva
{
    private const TELEFONO = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) Mobile/15E148';

    private string $radice = '';
    private AuthSessioneInMemoria $sessione;
    private Ambiente $ambiente;

    protected function tabelle(): array
    {
        return [
            'uso_giornaliero' => self::tabellaVera('uso_giornaliero'),
            'configurazione_portale' => 'CREATE TABLE configurazione_portale (id INT PRIMARY KEY, pulsanti_telefono TEXT NULL, uso_attivo TINYINT NOT NULL DEFAULT 0)',
            'pagine_eventi' => 'CREATE TABLE pagine_eventi (id INT PRIMARY KEY, slug VARCHAR(80), titolo VARCHAR(120))',
            'utenti' => 'CREATE TABLE utenti (id INT PRIMARY KEY, ruolo_id INT, ruoli_secondari VARCHAR(100), matricola_studente VARCHAR(20))',
            'ruoli' => 'CREATE TABLE ruoli (id INT PRIMARY KEY, nome VARCHAR(80))',
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->radice = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'conta_uso_' . bin2hex(random_bytes(4));
        foreach (['pagine/agenda.php', 'admin/sistema.php', 'index.php'] as $f) {
            @mkdir(dirname($this->radice . '/' . $f), 0777, true);
            file_put_contents($this->radice . '/' . $f, '');
        }
        mkdir($this->radice . '/cache');
        $this->sessione = new AuthSessioneInMemoria();
        $this->ambiente = new Ambiente();
        $this->db->esegui('INSERT INTO configurazione_portale (id, uso_attivo) VALUES (1, 1)');
        $this->db->esegui("INSERT INTO pagine_eventi (id, slug, titolo) VALUES (4, 'fsl', 'FSL')");
        $this->db->esegui('INSERT INTO utenti (id, ruolo_id, ruoli_secondari, matricola_studente) VALUES (7, 3, \'\', NULL)');
    }

    protected function tearDown(): void
    {
        foreach (['pagine/agenda.php', 'admin/sistema.php', 'index.php', 'cache/configurazione_portale.json', 'cache/uso_pulizia.txt'] as $f) {
            if (is_file($this->radice . '/' . $f)) {
                unlink($this->radice . '/' . $f);
            }
        }
        foreach (['pagine', 'admin', 'cache', ''] as $d) {
            if (is_dir($this->radice . '/' . $d)) {
                rmdir($this->radice . '/' . $d);
            }
        }
        parent::tearDown();
    }

    private function conta(): ContaUso
    {
        $sito = new Sito($this->radice, 'http://127.0.0.1/mydibest');
        $configurazione = new ConfigurazioneRepository($this->db);
        $utenti = new UtenteRepository($this->db);

        return new ContaUso(
            new UsoRepository($this->db), $configurazione, new CacheConfigurazione($configurazione, $sito), new PulsantiTelefono($configurazione),
            new AreeRepository($this->db), $utenti, new GruppiUtente($this->db), new SimulazioneAccesso($this->sessione, $utenti, new AuditLog($this->db)),
            $this->sessione, $this->ambiente, $sito, new OrologioFisso('2026-12-16 10:00:00'),
        );
    }

    /** @param array<string, string> $intestazioni */
    private function invia(string $tipo, string $chiave, array $intestazioni = ['Sec-Fetch-Site' => 'same-origin', 'User-Agent' => self::TELEFONO], string $metodo = 'POST'): void
    {
        $r = (new PaginaContaUso($this->conta()))(Richiesta::finta($metodo, '/mydibest/conta_uso.php', [], ['tipo' => $tipo, 'chiave' => $chiave], '', [], [], $intestazioni));

        self::assertSame(204, $r->codice());
        self::assertSame('', $r->corpo());
    }

    /** @return list<string> «giorno tipo chiave dispositivo profilo n» */
    private function righe(): array
    {
        return array_map(static fn (array $r): string => implode(' ', $r), $this->db->righe('SELECT giorno, tipo, chiave, dispositivo, profilo, n FROM uso_giornaliero ORDER BY tipo, chiave, profilo'));
    }

    public function testDueVisiteFannoDue(): void
    {
        $this->invia('pagina', 'agenda');
        $this->invia('pagina', 'agenda');

        self::assertSame(['2026-12-16 pagina agenda telefono ospite 2'], $this->righe());
    }

    public function testAreePulsantiEGestione(): void
    {
        $this->sessione->dati = ['utente_id' => 7];
        $this->invia('pagina', 'area:4');
        $this->invia('pulsante', 'evento');
        $this->invia('pagina', 'admin/sistema');

        self::assertSame([
            '2026-12-16 pagina admin/sistema telefono gestione 1',
            '2026-12-16 pagina area:4 telefono studente 1',
            '2026-12-16 pulsante evento telefono studente 1',
        ], $this->righe());
    }

    public function testChiaviInventateNiente(): void
    {
        foreach ([['pagina', '../config'], ['pagina', 'non_esiste'], ['pagina', 'area:99'], ['pagina', 'area:0'], ['pulsante', 'mio_1'], ['pulsante', 'agenda'],
            ['altro', 'agenda'], ['pagina', '']] as [$tipo, $chiave]) {
            $this->invia($tipo, $chiave);
        }

        self::assertSame([], $this->righe());
    }

    public function testITrePulsantiDiFaiSubitoSiContano(): void
    {
        foreach (array_keys(ContaUso::AZIONI_RAPIDE) as $chiave) {
            $this->invia('pulsante', $chiave);
        }
        $this->invia('pulsante', 'rapida_rifiuto');

        self::assertSame(['2026-12-16 pulsante rapida_chat telefono ospite 1', '2026-12-16 pulsante rapida_iscrizione telefono ospite 1', '2026-12-16 pulsante rapida_risorsa telefono ospite 1'], $this->righe());
    }

    public function testModuloIniziatoSiAccetta(): void
    {
        $this->invia('modulo', 'evento');
        $this->invia('modulo', 'evento');
        foreach (ContaUso::MODULI as $chiave => $nome) {
            $this->invia('modulo', $chiave);
        }

        self::assertSame(['2026-12-16 modulo convenzione telefono ospite 1', '2026-12-16 modulo evento telefono ospite 3', '2026-12-16 modulo pratica telefono ospite 1',
            '2026-12-16 modulo pubblicazione telefono ospite 1', '2026-12-16 modulo risorsa telefono ospite 1'], $this->righe());
    }

    public function testIlBrowserNonPuoDireInviatoNeInventareUnModulo(): void
    {
        foreach ([['inviato', 'evento'], ['inviato', 'pratica'], ['modulo', 'sondaggio'], ['modulo', '../config'], ['modulo', 'agenda'], ['modulo', '']] as [$tipo, $chiave]) {
            $this->invia($tipo, $chiave);
        }

        self::assertSame([], $this->righe());
    }

    public function testInviatoLoContaSoloIlServerConLeStesseEsclusioni(): void
    {
        $this->sessione->dati = ['utente_id' => 7];
        $this->conta()->inviato('pratica', self::TELEFONO);
        $this->conta()->inviato('pratica');
        $this->conta()->inviato('inventato', self::TELEFONO);
        $righe = $this->righe();
        sort($righe);
        self::assertSame(['2026-12-16 inviato pratica computer studente 1', '2026-12-16 inviato pratica telefono studente 1'], $righe);

        $this->db->esegui('DELETE FROM uso_giornaliero');
        $this->ambiente = new Ambiente(true);
        $this->conta()->inviato('pratica', self::TELEFONO);
        $this->ambiente = new Ambiente();
        $this->db->esegui('UPDATE configurazione_portale SET uso_attivo = 0');
        @unlink($this->radice . '/cache/configurazione_portale.json');
        $this->conta()->inviato('pratica', self::TELEFONO);

        self::assertSame([], $this->righe());
    }

    public function testADatabaseRottoLInvioNonSiFerma(): void
    {
        $this->sessione->dati = ['utente_id' => 7];
        $this->db->comando('DROP TABLE uso_giornaliero');
        $this->db->comando('DROP TABLE utenti');
        $registro = $this->radice . '/cache/uso_pulizia.txt';
        $prima = ini_set('error_log', $registro);
        try {
            $this->conta()->inviato('evento', self::TELEFONO);
        } finally {
            ini_set('error_log', (string) $prima);
        }

        self::assertStringContainsString('[ContaUso]', (string) file_get_contents($registro));
    }

    public function testSpentoNiente(): void
    {
        $this->db->esegui('UPDATE configurazione_portale SET uso_attivo = 0');
        $this->invia('pagina', 'agenda');

        self::assertSame([], $this->righe());
        self::assertSame('', $this->conta()->script('/mydibest/agenda.php'), 'spento: uso.js non si carica');
    }

    public function testAccesoCaricaLoScriptConLaChiaveDelServer(): void
    {
        $html = $this->conta()->script('/mydibest/area.php', 4);

        self::assertStringContainsString('src="/mydibest/assets/js/uso.js?v=', $html);
        self::assertStringContainsString('data-pagina="area:4" data-indirizzo="/mydibest/conta_uso.php" defer', $html);
    }

    public function testAccendereESpegnereSvuotaLaCache(): void
    {
        self::assertTrue($this->conta()->acceso());
        $this->conta()->imposta(false);

        self::assertFalse($this->conta()->acceso());
    }

    public function testAltroSitoNiente(): void
    {
        $this->invia('pagina', 'agenda', ['Sec-Fetch-Site' => 'cross-site']);
        $this->invia('pagina', 'agenda', ['Origin' => 'https://altro.example', 'Host' => '127.0.0.1']);
        $this->invia('pagina', 'agenda', []);

        self::assertSame([], $this->righe());
        $this->invia('pagina', 'agenda', ['Origin' => 'http://127.0.0.1', 'Host' => '127.0.0.1']);
        self::assertSame(['2026-12-16 pagina agenda computer ospite 1'], $this->righe(), 'un browser senza Sec-Fetch si riconosce da Origin');
    }

    public function testSimulazioneNiente(): void
    {
        $this->sessione->dati = ['utente_id' => 7, SimulazioneAccesso::CHIAVE => ['origine' => ['utente_id' => 1], 'fino' => time() + 600, 'target_id' => 7, 'nome' => 'X']];
        $this->invia('pagina', 'agenda');

        self::assertSame([], $this->righe());
        self::assertSame('', $this->conta()->script('/mydibest/agenda.php'), 'in simulazione uso.js non si carica: la guardia rifiuterebbe il POST');
    }

    public function testCopiaDiProvaNiente(): void
    {
        $this->ambiente = new Ambiente(true);
        $this->invia('pagina', 'agenda');

        self::assertSame([], $this->righe());
    }

    public function testUnGetNonConta(): void
    {
        $this->invia('pagina', 'agenda', ['Sec-Fetch-Site' => 'same-origin'], 'GET');

        self::assertSame([], $this->righe());
    }

    public function testUnErroreRispondeComunque204(): void
    {
        $this->db->comando('DROP TABLE uso_giornaliero');
        $prima = ini_set('error_log', $this->radice . '/cache/uso_pulizia.txt');
        try {
            $this->invia('pagina', 'agenda');
        } finally {
            ini_set('error_log', (string) $prima);
        }
        self::assertStringContainsString('[ContaUso]', (string) file_get_contents($this->radice . '/cache/uso_pulizia.txt'));
    }

    public function testLaPuliziaTieneVentiquattroMesiEGiraUnaVoltaAlGiorno(): void
    {
        $repo = new UsoRepository($this->db);
        foreach (['2024-12-15', '2024-12-16', '2026-12-01'] as $giorno) {
            $repo->aggiungi($giorno, 'pagina', 'agenda', 'computer', 'ospite');
        }

        self::assertSame(1, $this->conta()->pulisci());
        self::assertSame(2, (int) $this->db->valore('SELECT COUNT(*) FROM uso_giornaliero'));
        $repo->aggiungi('2020-01-01', 'pagina', 'agenda', 'computer', 'ospite');
        self::assertSame(0, $this->conta()->pulisci(), 'oggi ha già pulito');
    }
}
