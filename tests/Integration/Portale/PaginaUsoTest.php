<?php

declare(strict_types=1);

namespace Tests\Integration\Portale;

use App\Auth\Flash;
use App\Auth\GruppiUtente;
use App\Auth\Sessione;
use App\Auth\SimulazioneAccesso;
use App\Auth\UtenteRepository;
use App\Core\Ambiente;
use App\Core\App;
use App\Core\Sito;
use App\Http\Richiesta;
use App\Http\Risposta;
use App\Http\Vista;
use App\Infrastructure\Audit\AuditLog;
use App\Portale\AreeRepository;
use App\Portale\CacheConfigurazione;
use App\Portale\CatalogoPagineMenu;
use App\Portale\ConfigurazioneRepository;
use App\Portale\FonteAree;
use App\Portale\MenuRepository;
use App\Portale\Pagine\PaginaUso;
use App\Portale\Pannello\ContestoPannello;
use App\Portale\PulsantiTelefono;
use App\Sistema\ContaUso;
use App\Sistema\UsoRepository;
use Tests\Doppi\AuthSessioneInMemoria;
use Tests\Doppi\OrologioFisso;
use Tests\Integration\DatabaseDiProva;

/** Sistema › Uso del portale (App\Portale\Pagine\PaginaUso) senza browser, col modello VERO e testata finta. Oggi è il 16/12/2026. */
final class PaginaUsoTest extends DatabaseDiProva
{
    private string $radice = '';
    private ?string $radicePrima = null;
    /** @var array<string, array{0: string, 1: string}> */
    private array $layoutPrima = [];

    protected function tabelle(): array
    {
        return [
            'uso_giornaliero' => self::tabellaVera('uso_giornaliero'),
            'configurazione_portale' => 'CREATE TABLE configurazione_portale (id INT PRIMARY KEY, pulsanti_telefono TEXT NULL, uso_attivo TINYINT NOT NULL DEFAULT 0)',
            'pagine_eventi' => 'CREATE TABLE pagine_eventi (id INT PRIMARY KEY, slug VARCHAR(80), titolo VARCHAR(120), ordine INT NOT NULL DEFAULT 0)',
            'menu_voci' => 'CREATE TABLE menu_voci (id INT AUTO_INCREMENT PRIMARY KEY, etichetta VARCHAR(120), url VARCHAR(255), ordine INT NOT NULL DEFAULT 0)',
            'utenti' => 'CREATE TABLE utenti (id INT PRIMARY KEY, ruolo_id INT, ruoli_secondari VARCHAR(100), matricola_studente VARCHAR(20))',
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->radice = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pagina_uso_' . bin2hex(random_bytes(4));
        mkdir($this->radice . '/viste/pannello', 0777, true);
        mkdir($this->radice . '/cache');
        file_put_contents($this->radice . '/header.php', '<?php echo "<html><body>"; ?>');
        file_put_contents($this->radice . '/footer.php', '</body></html>');
        copy(RADICE_SITO . '/viste/pannello/uso.php', $this->radice . '/viste/pannello/uso.php'); // il modello VERO
        $c = App::avvia(self::$conn);
        $c->istanza(Sessione::class, new AuthSessioneInMemoria());
        $this->radicePrima = Vista::usaRadice($this->radice);
        $this->layoutPrima = Vista::layout(['sito' => ['header.php', 'footer.php'], 'pannello' => ['header.php', 'footer.php']]);
        $this->db->esegui('INSERT INTO configurazione_portale (id, uso_attivo) VALUES (1, 1)');
        $this->db->esegui("INSERT INTO pagine_eventi (id, slug, titolo) VALUES (4, 'fsl', 'Formazione Scuola Lavoro')");
        $this->db->esegui("INSERT INTO menu_voci (etichetta, url) VALUES ('Agenda degli eventi', 'agenda.php')");
    }

    protected function tearDown(): void
    {
        Vista::usaRadice($this->radicePrima);
        Vista::layout($this->layoutPrima ?: ['sito' => ['header.php', 'footer.php'], 'pannello' => ['header.php', 'footer.php']]);
        foreach (['viste/pannello/uso.php', 'header.php', 'footer.php', 'cache/configurazione_portale.json'] as $f) {
            @unlink($this->radice . '/' . $f);
        }
        foreach (['viste/pannello', 'viste', 'cache', ''] as $d) {
            @rmdir($this->radice . '/' . $d);
        }
        parent::tearDown();
    }

    /** @param array<string, string> $query */
    private function apri(array $query = []): Risposta
    {
        $sito = new Sito($this->radice, 'http://127.0.0.1/mydibest');
        $configurazione = new ConfigurazioneRepository($this->db);
        $utenti = new UtenteRepository($this->db);
        $sessione = new AuthSessioneInMemoria();
        $orologio = new OrologioFisso('2026-12-16 10:00:00');
        $uso = new UsoRepository($this->db);
        $pulsanti = new PulsantiTelefono($configurazione);
        $conta = new ContaUso(
            $uso, $configurazione, new CacheConfigurazione($configurazione, $sito), $pulsanti, new AreeRepository($this->db), $utenti, new GruppiUtente($this->db),
            new SimulazioneAccesso($sessione, $utenti, new AuditLog($this->db)), $sessione, new Ambiente(), $sito, $orologio,
        );
        $aree = new class () implements FonteAree {
            public function areeVisibili(): array
            {
                return [];
            }
        };
        $menu = new MenuRepository($this->db);
        $pagina = new PaginaUso($uso, $conta, $pulsanti, new AreeRepository($this->db), $menu, new CatalogoPagineMenu($menu, $aree), App::get(ContestoPannello::class), App::get(Flash::class), $orologio);

        return $pagina(Richiesta::finta('GET', '/admin/uso.php', $query));
    }

    private function metti(string $giorno, string $tipo, string $chiave, int $n, string $profilo = 'studente'): void
    {
        $this->db->esegui("INSERT INTO uso_giornaliero (giorno, tipo, chiave, dispositivo, profilo, n) VALUES (?, ?, ?, 'telefono', ?, ?)", [$giorno, $tipo, $chiave, $profilo, $n]);
    }

    private function dati(): void
    {
        $this->metti('2026-10-01', 'pagina', 'agenda', 10);      // prima di tutto: i 30 giorni di prima sono coperti
        $this->metti('2026-11-01', 'pagina', 'agenda', 10);
        $this->metti('2026-12-15', 'pagina', 'agenda', 20);
        $this->metti('2026-12-15', 'pagina', 'area:4', 7);
        $this->metti('2026-12-15', 'pagina', 'admin/sistema', 3, 'gestione');
        $this->metti('2026-12-16', 'pulsante', 'evento', 6);
        $this->metti('2026-12-16', 'pagina', 'richiesta_pubblicazione', 5);
        $this->metti('2026-12-16', 'pagina', 'index', 5);
        $this->metti('2026-12-16', 'modulo', 'evento', 8);
        $this->metti('2026-12-16', 'inviato', 'evento', 2);
        $this->metti('2026-12-16', 'inviato', 'pratica', 1);
    }

    public function testConIDati(): void
    {
        $this->dati();

        $html = $this->apri()->corpo();

        foreach (['Il conteggio è <strong>acceso</strong>', 'sistema.php?p_id=0#uso', 'Ci sono dati dal 01/10/2026', 'Sono aperture, non persone.',
            'Agenda degli eventi', 'Formazione Scuola Lavoro', 'Sistema e registri', 'Richiesta di pubblicazione di un’iniziativa', '>Home<span', 'Accesi e mai usati in questo periodo', 'mai usato',
            'Su 100 iniziati arrivano in fondo: <strong>25</strong>', 'non calcolabile', 'meno di 5', '+100%', 'Telefono', 'Studenti', 'Azioni rapide', 'Prendo io una chat'] as $atteso) {
            self::assertStringContainsString($atteso, $html, $atteso);
        }
        self::assertStringNotContainsString('class="ui-vuoto"', $html);
        self::assertStringNotContainsString('Mostra tutte', $html);
        self::assertMatchesRegularExpression('~aria-current="page">30 giorni<~', $html);
    }

    public function testOltreVentiPagineSiChiedeDiMostrarleTutte(): void
    {
        for ($i = 1; $i <= 23; ++$i) {
            $this->metti('2026-12-16', 'pagina', 'pagina_' . $i, 100 - $i);
        }

        $html = $this->apri()->corpo();
        self::assertStringContainsString('Mostra tutte (23)', $html);
        self::assertStringNotContainsString('pagina_23<', $html);
        self::assertStringContainsString('pagina_23<', $this->apri(['tutte' => '1'])->corpo(), 'senza un nome resta la chiave');
    }

    public function testSenzaDati(): void
    {
        $this->db->esegui('UPDATE configurazione_portale SET uso_attivo = 0');

        $html = $this->apri()->corpo();

        self::assertStringContainsString('class="ui-vuoto"', $html);
        self::assertStringContainsString('Il conteggio è spento', $html);
        self::assertStringContainsString('Non ci sono ancora dati.', $html);
        self::assertStringNotContainsString('scarica=', $html);
    }

    public function testUnPeriodoInventatoValeTrentaGiorni(): void
    {
        $this->dati();

        foreach (['999', 'sempre', '', "7' OR 1=1"] as $inventato) {
            self::assertStringContainsString('Dal 17/11/2026 al 16/12/2026', $this->apri(['periodo' => $inventato])->corpo());
        }
        self::assertStringContainsString('Dal 10/12/2026 al 16/12/2026', $this->apri(['periodo' => '7'])->corpo());
        self::assertStringContainsString('nessun dato prima', $this->apri(['periodo' => '12m'])->corpo(), 'un anno prima non c\'era niente');
    }

    public function testEsportazioneNeiTreFormati(): void
    {
        $this->dati();

        $csv = $this->apri(['scarica' => 'csv']);
        self::assertStringContainsString('text/csv', implode(' ', $csv->intestazioni()));
        self::assertStringContainsString('Agenda degli eventi', $csv->corpo());
        self::assertStringContainsString('meno di 5', $csv->corpo());
        self::assertStringContainsString('"Pagine di gestione (pannello)";"meno di 5"', $csv->corpo(), 'il numero piccolo non esce nel file');

        $pdf = $this->apri(['scarica' => 'pdf']);
        self::assertStringStartsWith('%PDF', $pdf->corpo());

        if (class_exists(\ZipArchive::class)) {
            $xlsx = $this->apri(['scarica' => 'xlsx']);
            self::assertSame(200, $xlsx->codice());
            self::assertStringContainsString('spreadsheetml', implode(' ', $xlsx->intestazioni()));
        }
        self::assertSame(303, $this->apri(['scarica' => 'docx'])->codice());
    }
}
