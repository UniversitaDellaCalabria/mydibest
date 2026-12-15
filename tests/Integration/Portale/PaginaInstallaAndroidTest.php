<?php

declare(strict_types=1);

namespace Tests\Integration\Portale;

use App\Http\Richiesta;
use App\Http\Vista;
use App\Portale\Pagine\PaginaInstallaAndroid;
use PHPUnit\Framework\TestCase;

/**
 * «Usa MyDiBEST sul tuo Android» provata senza browser e senza database: modello vero in una radice temporanea con testate finte.
 */
final class PaginaInstallaAndroidTest extends TestCase
{
    private string $radice = '';
    private ?string $radicePrima = null;
    /** @var array<string, array{0: string, 1: string}> */
    private array $layoutPrima = [];

    protected function setUp(): void
    {
        $this->radice = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pagina_android_' . bin2hex(random_bytes(4));
        mkdir($this->radice . '/viste/pubblico', 0777, true);
        copy(RADICE_SITO . '/viste/pubblico/installa_android.php', $this->radice . '/viste/pubblico/installa_android.php');   // il modello VERO
        file_put_contents($this->radice . '/header.php', '<?php echo "<html><title>" . htmlspecialchars($page_cfg[\'titolo\'] ?? \'\') . "</title><body>"; ?>');
        file_put_contents($this->radice . '/footer.php', '</body></html>');
        $this->radicePrima = Vista::usaRadice($this->radice);
        $this->layoutPrima = Vista::layout(['sito' => ['header.php', 'footer.php'], 'pannello' => ['header.php', 'footer.php']]);
        if (!function_exists('csp_nonce')) {
            eval('function csp_nonce(): string { return "nonce-di-prova"; }');
        }
    }

    protected function tearDown(): void
    {
        Vista::usaRadice($this->radicePrima);
        Vista::layout($this->layoutPrima ?: ['sito' => ['header.php', 'footer.php'], 'pannello' => ['header.php', 'footer.php']]);
        foreach (['viste/pubblico/installa_android.php', 'header.php', 'footer.php'] as $f) {
            @unlink($this->radice . '/' . $f);
        }
        @rmdir($this->radice . '/viste/pubblico');
        @rmdir($this->radice . '/viste');
        @rmdir($this->radice);
    }

    public function testLaGuidaSiVedeDentroLaTestataDelSito(): void
    {
        $r = (new PaginaInstallaAndroid())(Richiesta::finta('GET', '/installa_android.php'));

        self::assertSame(200, $r->codice());
        self::assertStringContainsString('<title>Usa MyDiBEST sul tuo Android</title>', $r->corpo());
        self::assertStringContainsString('Installa app', $r->corpo());
        self::assertStringContainsString('Ricevi le notifiche su questo dispositivo', $r->corpo(), 'il passo 5 rimanda alla striscia vera dell\'area personale');
        self::assertStringContainsString('Chrome', $r->corpo());
        self::assertStringContainsString('href="https://github.com/UniversitaDellaCalabria/mydibest-android/releases/download/b-2.1/MyDiBEST-2.1.apk"', $r->corpo(), 'il pulsante porta all\'APK pubblicato');
        self::assertStringContainsString('Consenti da questa fonte', $r->corpo());
    }

    public function testLoScriptHaIlNonceENessunGestoreInLinea(): void
    {
        $corpo = (new PaginaInstallaAndroid())(Richiesta::finta('GET', '/installa_android.php'))->corpo();

        self::assertStringContainsString('<script nonce="', $corpo);
        self::assertDoesNotMatchRegularExpression('/\son[a-z]+\s*=/i', $corpo, 'niente onclick= e simili: la CSP non li ammette');
    }
}
