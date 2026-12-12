<?php

declare(strict_types=1);

namespace Tests\Unit\Auth\Passkey;

use App\Auth\Passkey\Cbor;
use App\Auth\Passkey\PasskeyNonValida;
use PHPUnit\Framework\TestCase;

final class CborTest extends TestCase
{
    private static function leggi(string $esadecimale): mixed
    {
        $dati = (string) hex2bin($esadecimale);
        $pos = 0;

        return Cbor::leggi($dati, $pos);
    }

    /** Gli esempi dell'appendice A della RFC 8949. */
    public function testGliEsempiDellaRfc(): void
    {
        self::assertSame(0, self::leggi('00'));
        self::assertSame(23, self::leggi('17'));
        self::assertSame(24, self::leggi('1818'));
        self::assertSame(1000, self::leggi('1903e8'));
        self::assertSame(1000000, self::leggi('1a000f4240'));
        self::assertSame(1000000000000, self::leggi('1b000000e8d4a51000'));
        self::assertSame(-1, self::leggi('20'));
        self::assertSame(-100, self::leggi('3863'));
        self::assertSame(-257, self::leggi('390100'));
        self::assertSame("\x01\x02\x03\x04", self::leggi('4401020304'));
        self::assertSame('IETF', self::leggi('6449455446'));
        self::assertSame([1, [2, 3], [4, 5]], self::leggi('8301820203820405'));
        self::assertSame(['a' => 1, 'b' => [2, 3]], self::leggi('a26161016162820203'));
        self::assertSame([1 => 2, 3 => 4], self::leggi('a201020304'));
    }

    public function testDopoIlValoreLaPosizioneEQuellaDeiByteSeguenti(): void
    {
        $dati = hex2bin('a10102') . 'resto';
        $pos = 0;

        self::assertSame([1 => 2], Cbor::leggi($dati, $pos));
        self::assertSame(3, $pos);
    }

    /** @return iterable<string, array{string}> */
    public static function datiRifiutati(): iterable
    {
        yield 'vuoto' => [''];
        yield 'testo troncato' => ['644945'];
        yield 'lunghezza troncata' => ['19e8'];
        yield 'mappa troncata' => ['a20102'];
        yield 'lunghezza aperta' => ['9f0102ff'];
        yield 'etichetta' => ['c11a514b67b0'];
        yield 'virgola mobile' => ['fb3ff199999999999a'];
        yield 'booleano' => ['f5'];
        yield 'chiave ripetuta' => ['a201020103'];
        yield 'chiave che è un elenco' => ['a1800102'];
        yield 'numero enorme' => ['1bffffffffffffffff'];
        yield 'lunghezza maggiore dei dati' => ['5affffffff00'];
        yield 'annidato troppo' => [str_repeat('81', 20) . '00'];
    }

    /** @dataProvider datiRifiutati */
    public function testSiRifiutano(string $esadecimale): void
    {
        $this->expectException(PasskeyNonValida::class);
        self::leggi($esadecimale);
    }
}
