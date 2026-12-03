<?php

declare(strict_types=1);

namespace Tests\Unit\Sicurezza;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/** Il testo della Content-Security-Policy (csp_intestazione(), inc/csp.php). */
final class CspIntestazioneTest extends TestCase
{
    private ?string $script = null;

    protected function setUp(): void
    {
        require_once RADICE_SITO . '/inc/csp.php';
        $this->script = $_SERVER['SCRIPT_NAME'] ?? null;
        $_SERVER['SCRIPT_NAME'] = '/mydibest/firme.php';
    }

    protected function tearDown(): void
    {
        $_SERVER['SCRIPT_NAME'] = $this->script;
    }

    /** Il testo che config.php scriveva da sé: senza altri server deve restare identico. */
    private function diSempre(string $radice): string
    {
        return "default-src 'self'; script-src 'self' 'nonce-" . csp_nonce() . "'; style-src 'self' 'unsafe-inline'; font-src 'self' data:; "
            . "img-src 'self' data: blob:; connect-src 'self'; base-uri 'self'; object-src 'none'; frame-ancestors 'self'; report-uri " . $radice . '/csp_report.php';
    }

    public function testSenzaAltriServerEIdenticaAPrima(): void
    {
        self::assertSame($this->diSempre('/mydibest'), csp_intestazione());
        self::assertSame($this->diSempre('/mydibest'), csp_intestazione([]));
        $_SERVER['SCRIPT_NAME'] = '/mydibest/admin/index.php';
        self::assertSame($this->diSempre('/mydibest'), csp_intestazione(), 'dal pannello csp_report.php sta nella radice del portale');
        self::assertStringNotContainsString('frame-src', csp_intestazione());
    }

    public function testUnServerSiAggiungeAScriptCollegamentiERiquadri(): void
    {
        $o = 'https://unical.webfirma.pp.cineca.it';
        $csp = csp_intestazione([$o]);
        self::assertStringContainsString("script-src 'self' 'nonce-" . csp_nonce() . "' " . $o . ';', $csp);
        self::assertStringContainsString("connect-src 'self' " . $o . ';', $csp);
        self::assertStringContainsString("frame-src 'self' " . $o . ';', $csp);
        self::assertSame(3, substr_count($csp, $o), 'e da nessun\'altra parte');
        self::assertStringNotContainsString("script-src 'self' 'unsafe-inline'", $csp);
        self::assertStringContainsString("frame-ancestors 'self'", $csp);
        self::assertStringContainsString('https://firma.example.org:8443;', csp_intestazione(['https://firma.example.org:8443']));
    }

    /** @return list<array{0: mixed}> */
    public static function origini(): array
    {
        return [
            ['http://firma.example.org'], ['https://firma.example.org/my-web-firma'], ['https://firma.example.org/'], ['*'], ['https:'],
            ["https://firma.example.org; script-src 'unsafe-inline'"], ["https://firma.example.org\n"], ['https://*.example.org'], [''], [null],
        ];
    }

    /** @dataProvider origini */
    public function testSoloUnServerHttpsSenzaPercorso(mixed $origine): void
    {
        $this->expectException(InvalidArgumentException::class);
        csp_intestazione([$origine]);
    }
}
