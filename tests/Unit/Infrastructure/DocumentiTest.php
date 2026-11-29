<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure;

use App\Infrastructure\Documenti\Excel;
use App\Infrastructure\Documenti\Word;
use App\Infrastructure\Documenti\Xml;
use App\Infrastructure\Sicurezza\Antivirus;
use App\Infrastructure\Storage\Upload;
use PHPUnit\Framework\TestCase;
use ZipArchive;

final class DocumentiTest extends TestCase
{
    public function testTestoXmlSenzaCaratteriDiControllo(): void
    {
        self::assertSame('a &amp; b &lt;c&gt;', Xml::testo("a & b <c>\x01"));
    }

    public function testExcelConIntestazioneEFiltro(): void
    {
        $file = Excel::crea(['Elenco' => ['intestazioni' => ['Nome', 'CFU'], 'righe' => [['Ecologia', 6]]]]);
        $zip = new ZipArchive();

        self::assertNotNull($file);
        self::assertTrue($zip->open($file) === true);
        $foglio = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        self::assertStringContainsString('<autoFilter ref="A1:B2"/>', $foglio);
        self::assertStringContainsString('Ecologia', $foglio);
        $zip->close();
        unlink($file);
    }

    public function testWordConParagrafoInGrassettoETabella(): void
    {
        $corpo = Word::paragrafo('Il **Consiglio** approva', ['al' => 'both']) . Word::tabella(['Esame', 'CFU'], [['Zoologia', '9']]);
        $file = Word::crea($corpo, ['piede' => 'Verbale']);
        $zip = new ZipArchive();

        self::assertNotNull($file);
        self::assertTrue($zip->open($file) === true);
        $doc = (string) $zip->getFromName('word/document.xml');
        self::assertStringContainsString('<w:b/><w:bCs/></w:rPr><w:t xml:space="preserve">Consiglio</w:t>', $doc);
        self::assertStringContainsString('<w:jc w:val="both"/>', $doc);
        self::assertStringContainsString('Zoologia', $doc);
        $zip->close();
        unlink($file);
    }

    public function testUploadRifiutaFileNonCaricatiOEstensioniNonAmmesse(): void
    {
        $up = new Upload();

        self::assertNull($up->salva(['error' => UPLOAD_ERR_NO_FILE], sys_get_temp_dir() . '/', ['pdf'], ['application/pdf']));
        self::assertNull($up->salva(['error' => UPLOAD_ERR_OK, 'name' => 'x.php', 'tmp_name' => __FILE__], sys_get_temp_dir() . '/', ['pdf'], ['application/pdf']));
    }

    /** Antivirus finto: il codice di uscita al posto di clamdscan. Come sopra, la cartella nasce solo se il file ha superato i controlli. */
    public function testUploadRifiutaIlFileInfettoEAccettaSeLAntivirusNonRisponde(): void
    {
        $tmp = (string) tempnam(sys_get_temp_dir(), 'av');
        file_put_contents($tmp, "%PDF-1.4\n%%EOF\n");
        $registro = (string) tempnam(sys_get_temp_dir(), 'log');
        $prima = ini_set('error_log', $registro);
        $comandi = [];
        $prova = static function (string $comando, ?int $codice, string $cartella) use ($tmp, &$comandi): bool {
            $av = new Antivirus($comando, static function (array $c) use ($codice, &$comandi): ?int {
                $comandi[] = $c;

                return $codice;
            }, static fn (): string => '10.0.0.1');
            self::assertNull((new Upload($av))->salva(['error' => UPLOAD_ERR_OK, 'name' => 'a.pdf', 'tmp_name' => $tmp], $cartella, ['pdf'], ['application/pdf'], 'allegato'));
            $passato = is_dir($cartella);
            if ($passato) {
                rmdir($cartella);
            }

            return $passato;
        };

        try {
            self::assertFalse($prova('/finto/clamdscan', 1, $tmp . '_a/'), 'infetto: rifiutato');
            self::assertSame(['/finto/clamdscan', '--no-summary', '--fdpass', $tmp], $comandi[0]);
            $righe = (string) file_get_contents($registro);
            self::assertStringContainsString('[Antivirus] file infetto rifiutato: campo allegato, indirizzo 10.0.0.1', $righe);
            self::assertStringNotContainsString('%PDF', $righe);

            self::assertTrue($prova('/finto/clamdscan', 0, $tmp . '_b/'), 'pulito');
            self::assertTrue($prova('/finto/clamdscan', 2, $tmp . '_c/'), 'non disponibile (errore): accettato');
            self::assertTrue($prova('/finto/clamdscan', null, $tmp . '_d/'), 'non disponibile (non parte o tempo scaduto): accettato');
            self::assertSame(2, substr_count((string) file_get_contents($registro), 'non disponibile'));

            // ANTIVIRUS vuoto: accettato senza chiamare niente e senza righe nel registro
            file_put_contents($registro, '');
            $comandi = [];
            self::assertTrue($prova('', 1, $tmp . '_e/'));
            self::assertSame([], $comandi);
            self::assertSame('', file_get_contents($registro));
            // il programma vero che non esiste: non disponibile, senza errori
            self::assertSame(Antivirus::NON_DISPONIBILE, (new Antivirus('/non/esiste/clamdscan'))->controlla($tmp));
        } finally {
            ini_set('error_log', (string) $prima);
            @unlink($tmp);
            @unlink($registro);
        }
    }

    public function testTraIFileDellaRichiestaSiTrovaQuelloInfettoAncheNeiCampiMultipli(): void
    {
        $pulito = (string) tempnam(sys_get_temp_dir(), 'ok');
        $infetto = (string) tempnam(sys_get_temp_dir(), 'ko');
        $registro = (string) tempnam(sys_get_temp_dir(), 'log');
        $prima = ini_set('error_log', $registro);
        $av = new Antivirus('/finto', static fn (array $c): int => $c[3] === $infetto ? 1 : 0);

        try {
            self::assertNull($av->campoInfetto(['uno' => ['tmp_name' => $pulito], 'vuoto' => ['tmp_name' => '']]));
            self::assertSame('allegati', $av->campoInfetto(['uno' => ['tmp_name' => $pulito], 'allegati' => ['tmp_name' => [$pulito, '', $infetto]]]));
        } finally {
            ini_set('error_log', (string) $prima);
            @unlink($pulito);
            @unlink($infetto);
            @unlink($registro);
        }
    }

    /**
     * In prova move_uploaded_file() dà sempre false, quindi il solo «null» non dice niente: la cartella di destinazione
     * nasce solo se il file ha superato i controlli, ed è quella che si guarda.
     */
    public function testUploadRifiutaSempreSvgEHtmlAncheSeIlChiamanteLiAmmette(): void
    {
        $up = new Upload();
        $tmp = (string) tempnam(sys_get_temp_dir(), 'up');
        $cartella = $tmp . '_dest/';
        $prova = static function (string $nome, string $contenuto, array $estensioni, array $mime) use ($up, $tmp, $cartella): bool {
            file_put_contents($tmp, $contenuto);
            self::assertNull($up->salva(['error' => UPLOAD_ERR_OK, 'name' => $nome, 'tmp_name' => $tmp], $cartella, $estensioni, $mime));

            return is_dir($cartella);
        };
        $svg = '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';
        $html = '<!DOCTYPE html><html><head><title>x</title></head><body><script>alert(1)</script></body></html>';
        $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
        $tipi = ['image/png', 'image/svg+xml', 'text/html', 'text/xml'];

        try {
            self::assertFalse($prova('logo.svg', $svg, ['svg'], $tipi), 'estensione .svg');
            self::assertFalse($prova('logo.SVG', $png, ['svg'], $tipi), 'estensione .svg in maiuscolo, contenuto innocuo');
            self::assertFalse($prova('logo.png', $svg, ['png'], $tipi), 'SVG rinominato .png');
            self::assertFalse($prova('pagina.png', $html, ['png'], $tipi), 'HTML rinominato .png');
            self::assertSame('text/html', mime_content_type($tmp), 'il tipo vero del file di prova è text/html');
            self::assertTrue($prova('vero.png', $png, ['png'], $tipi), 'controprova: un PNG vero supera i controlli');
        } finally {
            @unlink($tmp);
            @rmdir($cartella);
        }
    }
}
