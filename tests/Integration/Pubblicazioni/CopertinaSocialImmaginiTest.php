<?php

declare(strict_types=1);

namespace Tests\Integration\Pubblicazioni;

use App\Pubblicazioni\CopertinaSocial;
use PHPUnit\Framework\TestCase;

/** v160: la copertina per i social fatta davvero con GD da PNG e JPG creati qui (non serve il database; senza l'estensione gd la prova si salta). */
final class CopertinaSocialImmaginiTest extends TestCase
{
    private string $cartella = '';

    protected function setUp(): void
    {
        if (!(new CopertinaSocial())->disponibile()) {
            $this->markTestSkipped('Estensione gd non caricata');
        }
        $this->cartella = sys_get_temp_dir() . '/copertina_' . bin2hex(random_bytes(6));
        mkdir($this->cartella, 0775, true);
    }

    protected function tearDown(): void
    {
        if ($this->cartella !== '') {
            array_map('unlink', glob($this->cartella . '/*') ?: []);
            @rmdir($this->cartella);
        }
    }

    public function testDaUnPngOrizzontaleJpeg1080x1350ConIlBiancoSopraESotto(): void
    {
        $esito = $this->copertina($this->immagine('l.png', 1600, 900, [200, 0, 0]));

        $this->assertColore([255, 255, 255], $esito, 5, 5);
        $this->assertColore([255, 255, 255], $esito, 540, 100);
        $this->assertColore([255, 255, 255], $esito, 540, 1250);
        $this->assertColore([200, 0, 0], $esito, 540, 675);
        // l'immagine arriva fino ai lati
        $this->assertColore([200, 0, 0], $esito, 3, 675);
        $this->assertColore([200, 0, 0], $esito, 1076, 675);
    }

    public function testDaUnJpgVerticaleIlBiancoStaAiLatiEUnaPiccolaSiIngrandisce(): void
    {
        $esito = $this->copertina($this->immagine('v.jpg', 100, 250, [0, 0, 200]));

        $this->assertColore([255, 255, 255], $esito, 5, 5);
        $this->assertColore([255, 255, 255], $esito, 100, 675);
        $this->assertColore([0, 0, 200], $esito, 540, 675);
        $this->assertColore([0, 0, 200], $esito, 540, 3);
        $this->assertColore([0, 0, 200], $esito, 540, 1346);
    }

    public function testLaTrasparenzaDelPngDiventaBiancaAncheConLaTavolozza(): void
    {
        $file = $this->cartella . '/t.png';
        $img = imagecreate(400, 500);
        $trasparente = imagecolorallocate($img, 0, 0, 0);
        imagecolortransparent($img, $trasparente);
        $verde = imagecolorallocate($img, 0, 160, 0);
        imagefilledrectangle($img, 100, 125, 299, 374, $verde);
        imagepng($img, $file);
        imagedestroy($img);

        $esito = $this->copertina($file);

        $this->assertColore([255, 255, 255], $esito, 20, 20);
        $this->assertColore([0, 160, 0], $esito, 540, 675);
    }

    public function testLaFotoGirataDalTelefonoSiRaddrizza(): void
    {
        if (!function_exists('exif_read_data')) {
            $this->markTestSkipped('Estensione exif non caricata');
        }
        // 300×200 scritta «coricata», con l'orientamento 6: si vede 200×300, il rosso (a sinistra nel file) finisce in alto
        $file = $this->cartella . '/g.jpg';
        $img = imagecreatetruecolor(300, 200);
        imagefilledrectangle($img, 0, 0, 149, 199, (int) imagecolorallocate($img, 200, 0, 0));
        imagefilledrectangle($img, 150, 0, 299, 199, (int) imagecolorallocate($img, 0, 0, 200));
        imagejpeg($img, $file, 95);
        imagedestroy($img);
        $this->conOrientamento($file, 6);

        $esito = $this->copertina($file);

        $this->assertColore([200, 0, 0], $esito, 540, 200);
        $this->assertColore([0, 0, 200], $esito, 540, 1150);
        $this->assertColore([255, 255, 255], $esito, 30, 675);
    }

    public function testUnFileCheNonEUnImmagineNonProduceNiente(): void
    {
        $file = $this->cartella . '/finto.jpg';
        file_put_contents($file, 'non sono un\'immagine');
        $c = new CopertinaSocial();

        $this->assertNotNull($c->errore($file));
        $this->assertFalse($c->crea($file, $this->cartella . '/esito.jpg'));
        $this->assertFileDoesNotExist($this->cartella . '/esito.jpg');
    }

    /** @param array{0: int, 1: int, 2: int} $colore */
    private function immagine(string $nome, int $l, int $a, array $colore): string
    {
        $file = $this->cartella . '/' . $nome;
        $img = imagecreatetruecolor($l, $a);
        imagefilledrectangle($img, 0, 0, $l - 1, $a - 1, (int) imagecolorallocate($img, ...$colore));
        str_ends_with($nome, '.png') ? imagepng($img, $file) : imagejpeg($img, $file, 95);
        imagedestroy($img);

        return $file;
    }

    /** Aggiunge al JPEG un blocco EXIF con il solo orientamento. */
    private function conOrientamento(string $file, int $orientamento): void
    {
        $tiff = "II\x2A\x00\x08\x00\x00\x00" . "\x01\x00" . "\x12\x01\x03\x00\x01\x00\x00\x00" . pack('v', $orientamento) . "\x00\x00" . "\x00\x00\x00\x00";
        $blocco = "Exif\x00\x00" . $tiff;
        $jpg = (string) file_get_contents($file);
        file_put_contents($file, substr($jpg, 0, 2) . "\xFF\xE1" . pack('n', strlen($blocco) + 2) . $blocco . substr($jpg, 2));
    }

    private function copertina(string $sorgente): \GdImage
    {
        $esito = $this->cartella . '/esito.jpg';
        $this->assertTrue((new CopertinaSocial())->crea($sorgente, $esito));
        $info = getimagesize($esito);
        $this->assertSame([CopertinaSocial::LARGHEZZA, CopertinaSocial::ALTEZZA, IMAGETYPE_JPEG], [$info[0], $info[1], $info[2]]);

        return imagecreatefromjpeg($esito);
    }

    /** @param array{0: int, 1: int, 2: int} $atteso con un margine: il JPEG non conserva i colori al punto */
    private function assertColore(array $atteso, \GdImage $img, int $x, int $y): void
    {
        $rgb = imagecolorat($img, $x, $y);
        $trovato = [($rgb >> 16) & 255, ($rgb >> 8) & 255, $rgb & 255];
        foreach ($atteso as $i => $v) {
            $this->assertEqualsWithDelta($v, $trovato[$i], 12, "Colore in ($x, $y): " . implode(',', $trovato) . ' invece di ' . implode(',', $atteso));
        }
    }
}
