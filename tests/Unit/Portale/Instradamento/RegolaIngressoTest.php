<?php

declare(strict_types=1);

namespace Tests\Unit\Portale\Instradamento;

use PHPUnit\Framework\TestCase;

/**
 * La regola «2» del .htaccess (riordino della radice, documentazione/piano_riordino_radice.md): /agenda.php o /agenda, se nella radice il file
 * non c'è ma c'è pagine/agenda.php, vanno a ingresso.php; pagine/ direttamente = 403 (regola in alto, prima della 1: vale anche se pagine/.htaccess
 * mancasse). Come RegolaNucleoTest si guarda il TESTO della regola:
 * qui le sue righe vengono applicate a mano a un portale finto (/srv/mydibest/), con le stesse espressioni scritte nel .htaccess.
 */
final class RegolaIngressoTest extends TestCase
{
    private const RADICE = '/srv/mydibest/';

    private static function htaccess(): string
    {
        return (string) file_get_contents(RADICE_SITO . '/.htaccess');
    }

    /** Le righe della regola 2, dal suo commento al commento della regola 3. */
    private static function regola(): string
    {
        $src = self::htaccess();
        $da = strpos($src, '# 2. LE PAGINE IN pagine/');
        $a = strpos($src, '# 3. SE MANCA L\'ESTENSIONE');
        self::assertNotFalse($da, 'la regola 2 c\'è');
        self::assertNotFalse($a);

        return substr($src, (int) $da, (int) $a - (int) $da);
    }

    /** La riga che chiude pagine/: in alto, subito dopo vendor/, prima dello scudo di admin/ e della regola 1. */
    private const VIETATA = 'RewriteRule ^pagine(/|$) - [F,L,NC]';

    /** Espressione regolare di Apache → espressione di preg (stessa sintassi PCRE). */
    private static function re(string $motivo): string
    {
        return '#' . str_replace('#', '\#', $motivo) . '#';
    }

    /**
     * Cosa fa la regola 2 con un indirizzo relativo alla cartella del portale: 'vietato' (403), 'ingresso' (va a ingresso.php) o null (passa
     * alle regole dopo). $inPagine = i file che esistono in pagine/; nella radice finta non c'è nessun file (la regola 1 non ferma niente).
     *
     * @param list<string> $inPagine
     */
    private static function applica(string $indirizzo, array $inPagine): ?string
    {
        $r = self::regola();
        self::assertSame(1, preg_match('/^RewriteRule (\^pagine\S*) - \[F,L,NC\]$/m', self::htaccess(), $vietata), 'pagine/ diretto = 403');
        self::assertSame(1, preg_match('/^RewriteCond %\{REQUEST_FILENAME\} (\^\S+)$/m', $r, $nome), 'la condizione che separa cartella e nome');
        self::assertSame(1, preg_match('/^RewriteCond (%1pagine\/%2\.php) -f$/m', $r, $file), 'la condizione che cerca il file in pagine/');
        self::assertSame(1, preg_match('/^RewriteRule (\S+) ingresso\.php \[QSA,L\]$/m', $r, $verso), 'la riscrittura verso ingresso.php');

        if (preg_match(self::re($vietata[1]) . 'i', $indirizzo) === 1) {   // [NC]: anche /Pagine/ (Windows non distingue maiuscole e minuscole)
            return 'vietato';
        }
        if (preg_match(self::re($verso[1]), $indirizzo) !== 1) {
            return null;
        }
        if (preg_match(self::re($nome[1]), self::RADICE . $indirizzo, $m) !== 1) {
            return null;
        }
        $cercato = str_replace(['%1', '%2'], [$m[1] ?? '', $m[2] ?? ''], $file[1]);

        return in_array($cercato, array_map(static fn (string $f): string => self::RADICE . 'pagine/' . $f, $inPagine), true) ? 'ingresso' : null;
    }

    public function testStaDopoLaRegolaUnoEPrimaDellaTre(): void
    {
        $src = self::htaccess();
        $admin = strpos($src, 'RewriteRule ^admin(/|$) - [NC,L]');
        $uno = strpos($src, '# 1. SE IL FILE O LA CARTELLA ESISTE');
        $due = strpos($src, '# 2. LE PAGINE IN pagine/');
        $tre = strpos($src, '# 3. SE MANCA L\'ESTENSIONE');

        self::assertNotFalse($admin);
        self::assertNotFalse($uno);
        self::assertLessThan($uno, $admin, 'admin/ si ferma prima (regola 0)');
        self::assertGreaterThan($uno, $due, 'un file vero nella radice vince sempre (regola 1)');
        self::assertLessThan($tre, $due, 'prima della regola che aggiunge .php e prima di area.php (regola 4)');
    }

    public function testPagineEChiusaPrimaDellaRegolaUno(): void
    {
        // Se la chiusura stesse dopo la regola 1, un file che esiste (pagine/agenda.php) verrebbe servito da Apache prima del divieto e
        // tutto dipenderebbe da pagine/.htaccess: basterebbe un AllowOverride che non lo legge, o il file dimenticato, per aprire pagine/.
        $src = self::htaccess();
        $vendor = strpos($src, 'RewriteRule ^(?!assets/)(.*/)?vendor/ - [F,L]');
        $vietata = strpos($src, self::VIETATA);
        $admin = strpos($src, '# 0. SCUDO CARTELLA ADMIN');
        $uno = strpos($src, '# 1. SE IL FILE O LA CARTELLA ESISTE');

        self::assertNotFalse($vendor);
        self::assertNotFalse($vietata, 'la riga che chiude pagine/ esiste');
        self::assertSame(1, substr_count($src, self::VIETATA), 'una volta sola');
        self::assertGreaterThan($vendor, $vietata, 'subito dopo vendor/');
        self::assertLessThan((int) $admin, $vietata, 'prima dello scudo di admin/');
        self::assertLessThan((int) $uno, $vietata, 'prima della regola 1 (file che esistono)');
        self::assertStringNotContainsString(self::VIETATA, self::regola(), 'non più dentro la regola 2');
    }

    public function testVuoleCheNellaRadiceIlFileNonCiSia(): void
    {
        self::assertStringContainsString('RewriteCond %{REQUEST_FILENAME} !-f', self::regola());
    }

    /** @dataProvider indirizziDelleSpostate */
    public function testLePagineInPagineVannoAIngresso(string $indirizzo): void
    {
        self::assertSame('ingresso', self::applica($indirizzo, ['agenda.php', 'area_personale.php', 'logout-success.php']), $indirizzo);
    }

    /** @return array<string, array{string}> */
    public static function indirizziDelleSpostate(): array
    {
        return [
            'con .php' => ['agenda.php'], 'senza estensione' => ['agenda'], 'trattino basso' => ['area_personale.php'],
            'trattino' => ['logout-success.php'], 'trattino senza estensione' => ['logout-success'],
        ];
    }

    public function testIlNomeCercatoInPagineNonHaDueVolteLEstensione(): void
    {
        // agenda.php → pagine/agenda.php (non pagine/agenda.php.php): la condizione separa il nome dal «.php»
        self::assertSame('ingresso', self::applica('agenda.php', ['agenda.php']));
        self::assertNull(self::applica('agenda.php', ['agenda.php.php']));
    }

    /** @dataProvider indirizziCheNonCiArrivano */
    public function testGliAltriIndirizziNonVannoAIngresso(string $indirizzo): void
    {
        self::assertNull(self::applica($indirizzo, ['agenda.php', 'eventi.php', 'x.php']), $indirizzo);
    }

    /** @return array<string, array{string}> */
    public static function indirizziCheNonCiArrivano(): array
    {
        return [
            'slug di un\'area (non è una pagina)' => ['openlab.php'], 'slug senza estensione' => ['openlab'],
            'risorsa' => ['assets/css/x.php'], 'pannello' => ['admin/eventi.php'], 'nome con una barra' => ['qualcosa/agenda.php'],
            'barra finale' => ['agenda/'], 'risalita' => ['../agenda.php'], 'punto nel nome' => ['agenda.v2.php'], 'altra estensione' => ['agenda.html'],
        ];
    }

    /** @dataProvider indirizziDiPagine */
    public function testLaCartellaPagineDirettamenteEVietata(string $indirizzo): void
    {
        self::assertSame('vietato', self::applica($indirizzo, ['x.php']), $indirizzo);
    }

    /** @return array<string, array{string}> */
    public static function indirizziDiPagine(): array
    {
        return ['un file' => ['pagine/x.php'], 'un file che non c\'è' => ['pagine/agenda.php'], 'la cartella' => ['pagine/'], 'senza barra' => ['pagine'],
            'maiuscole' => ['Pagine/x.php']];
    }

    public function testUnNomeCheIniziaConPagineNonEVietato(): void
    {
        self::assertNull(self::applica('pagine_vecchie.php', []));
    }

    public function testIlRouterLocaleFaLoStesso(): void
    {
        $router = (string) file_get_contents(RADICE_SITO . '/strumenti/locale/router.php');
        $vietata = strpos($router, "'#^pagine(/|\$)#i'");
        $ingresso = strpos($router, "'/ingresso.php'");
        $nucleo = strpos($router, "is_file(\$__r_radice . '/nucleo.php')");
        $area = strpos($router, "'/area.php'");

        self::assertNotFalse($vietata, 'pagine/ = 403 anche in locale');
        self::assertNotFalse($ingresso, 'il ramo di ingresso.php');
        self::assertLessThan((int) $nucleo, (int) $ingresso, 'prima del ramo del nucleo');
        self::assertLessThan((int) $area, (int) $ingresso, 'prima del ramo delle aree');
    }

    public function testIngressoPhpEUnIngressoCortoSenzaConfig(): void
    {
        $src = (string) file_get_contents(RADICE_SITO . '/ingresso.php');
        $righe = array_filter(explode("\n", $src), static fn (string $r): bool => trim($r) !== '' && !str_starts_with(trim($r), '//'));

        self::assertLessThan(30, count($righe), 'ingresso.php sono una ventina di righe');
        self::assertSame(0, preg_match('/(require|include)(_once)?\b[^;]*config\.php/', $src), 'il 404 non apre database e sessione: config.php lo include la pagina');
        self::assertStringContainsString('chdir(__DIR__)', $src);
    }
}
