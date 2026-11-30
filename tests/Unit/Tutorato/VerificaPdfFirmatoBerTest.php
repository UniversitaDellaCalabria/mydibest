<?php

declare(strict_types=1);

namespace Tests\Unit\Tutorato;

use App\Tutorato\VerificaPdfFirmato;
use PHPUnit\Framework\TestCase;
use Tests\Doppi\FirmeFinte;

/**
 * Le firme Aruba (anche via U-Sign) sono CMS a lunghezza indefinita (BER: 30 80 … 00 00). La firma qui è vera, generata nella prova con un
 * certificato usa e getta: nel PDF sta come nei file veri, in esadecimale e riempita di zeri fino allo spazio riservato.
 */
final class VerificaPdfFirmatoBerTest extends TestCase
{
    /** @var list<string> */
    private array $file = [];

    protected function tearDown(): void
    {
        foreach ($this->file as $f) {
            @unlink($f);
        }
    }

    private function temporaneo(string $contenuto = ''): string
    {
        $f = (string) tempnam(sys_get_temp_dir(), 'ber');
        file_put_contents($f, $contenuto);

        return $this->file[] = $f;
    }

    /** Firma CMS staccata, in DER. */
    private function firmaDer(string $contenuto): string
    {
        // Una configurazione minima: su Windows OpenSSL non sempre trova la sua
        $conf = ['config' => $this->temporaneo("[req]\ndistinguished_name = dn\n[dn]\n"), 'private_key_bits' => 2048, 'digest_alg' => 'sha256'];
        $chiave = openssl_pkey_new($conf);
        self::assertNotFalse($chiave, 'chiave di prova');
        $richiesta = openssl_csr_new(['commonName' => 'Firmatario di Prova'], $chiave, $conf);
        $certificato = openssl_csr_sign($richiesta, null, $chiave, 2, $conf);
        self::assertNotFalse($certificato, 'certificato di prova');
        $firma = $this->temporaneo();
        self::assertTrue(openssl_cms_sign($this->temporaneo($contenuto), $firma, $certificato, $chiave, [], OPENSSL_CMS_BINARY | OPENSSL_CMS_DETACHED, OPENSSL_ENCODING_DER), 'firma di prova');

        return (string) file_get_contents($firma);
    }

    /** La stessa firma con la sequenza esterna a lunghezza indefinita. */
    private static function indefinita(string $der): string
    {
        self::assertSame(0x30, ord($der[0]));
        self::assertGreaterThan(0x80, ord($der[1]), 'lunghezza DER in più byte');

        return "\x30\x80" . substr($der, 2 + (ord($der[1]) & 0x7f)) . "\x00\x00";
    }

    private function pdfFirmato(bool $ber): string
    {
        $prima = "%PDF-1.4\n%%FIRMA\n/ByteRange [0 AAAAAA BBBBBB CCCCCC]\n/Contents ";
        $dopo = "\n%%EOF\n";
        // La lunghezza dello spazio riservato serve prima di firmare, perché il ByteRange fa parte di ciò che si firma
        $riservato = 8192;
        $a = strlen($prima);
        $intestazione = str_replace(['AAAAAA', 'BBBBBB', 'CCCCCC'], [sprintf('%06d', $a), sprintf('%06d', $a + $riservato + 2), sprintf('%06d', strlen($dopo))], $prima);
        $der = $this->firmaDer($intestazione . $dopo);
        $firma = $ber ? self::indefinita($der) : $der;

        return $intestazione . '<' . str_pad(bin2hex($firma), $riservato, '0') . '>' . $dopo;
    }

    /** @return array<string, array{0: bool}> */
    public static function codifiche(): array
    {
        return ['lunghezza DER' => [false], 'lunghezza indefinita (BER)' => [true]];
    }

    /** @dataProvider codifiche */
    public function testLaFirmaVeraRisultaIntegra(bool $ber): void
    {
        if (!function_exists('openssl_cms_verify')) {
            self::markTestSkipped('OpenSSL senza CMS');
        }
        $v = new VerificaPdfFirmato(new FirmeFinte());
        $pdf = $this->pdfFirmato($ber);
        $info = $v->analizza($pdf);
        self::assertTrue($info['integra']);
        self::assertSame('Firmatario di Prova', $info['nome']);
        // un byte cambiato nel documento: la firma non vale più
        self::assertFalse($v->analizza(str_replace('%PDF-1.4', '%PDF-1.5', $pdf))['integra']);
    }
}
