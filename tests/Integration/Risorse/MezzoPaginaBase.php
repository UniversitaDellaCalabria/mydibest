<?php

declare(strict_types=1);

namespace Tests\Integration\Risorse;

use App\Http\Richiesta;
use App\Http\Risposta;
use App\Http\Vista;
use App\Portale\Pagine\PaginaMezzo;

/**
 * Base delle prove che aprono la scheda del viaggio (prenotazione_mezzo.php, PaginaMezzo) con Richiesta::finta(): il modello VERO in una radice temporanea con
 * testate finte. Sopra MezzoBase (un mezzo «dal… al…», «oggi» = sabato 05/12/2026, ore 09:00).
 */
abstract class MezzoPaginaBase extends MezzoBase
{
    private const MODELLI = ['viste/pubblico/prenotazione_mezzo.php'];

    protected string $radiceVista = '';
    protected ?string $radicePrima = null;
    /** @var array<string, array{0: string, 1: string}> */
    protected array $layoutPrima = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->radiceVista = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pagina_mezzo_' . bin2hex(random_bytes(4));
        mkdir($this->radiceVista . '/viste/pubblico', 0777, true);
        foreach (self::MODELLI as $m) {
            copy(RADICE_SITO . '/' . $m, $this->radiceVista . '/' . $m);   // i modelli VERI
        }
        file_put_contents($this->radiceVista . '/header.php', '<?php echo "<html><title>" . htmlspecialchars($page_cfg[\'titolo\'] ?? \'\') . "</title><body>"; ?>');
        file_put_contents($this->radiceVista . '/footer.php', '</body></html>');
        $this->radicePrima = Vista::usaRadice($this->radiceVista);
        $this->layoutPrima = Vista::layout(['sito' => ['header.php', 'footer.php'], 'pannello' => ['header.php', 'footer.php']]);
    }

    protected function tearDown(): void
    {
        Vista::usaRadice($this->radicePrima);
        Vista::layout($this->layoutPrima ?: ['sito' => ['header.php', 'footer.php'], 'pannello' => ['header.php', 'footer.php']]);
        $this->togli($this->radiceVista);
        parent::tearDown();
    }

    protected function togli(string $cartella): void
    {
        if ($cartella === '' || !is_dir($cartella)) {
            return;
        }
        foreach (scandir($cartella) ?: [] as $v) {
            if ($v !== '.' && $v !== '..') {
                is_dir("$cartella/$v") ? $this->togli("$cartella/$v") : @unlink("$cartella/$v");
            }
        }
        @rmdir($cartella);
    }

    /** @param array<string, mixed> $post */
    protected function pagina(?int $utenteId, string $codice, string $metodo = 'GET', array $post = []): Risposta
    {
        unset($this->sessione->dati['utente_id']);
        if ($utenteId !== null && $utenteId > 0) {
            $this->sessione->dati['utente_id'] = $utenteId;
        }
        $post += $metodo === 'POST' ? ['csrf_token' => $this->csrf()->token(), 'c' => $codice] : [];

        return $this->c->get(PaginaMezzo::class)(Richiesta::finta($metodo, '/prenotazione_mezzo.php', ['c' => $codice], $post));
    }
}
