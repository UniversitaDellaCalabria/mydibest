<?php

declare(strict_types=1);

namespace Tests\Unit\Auth\Passkey;

use App\Assistenza\Push\CurvaEc;
use App\Auth\Passkey\Gettone;
use App\Core\Ambiente;
use PHPUnit\Framework\TestCase;

final class GettoneTest extends TestCase
{
    public function testTrentaDueByteACasoSempreDiversi(): void
    {
        $a = Gettone::nuovo();
        $b = Gettone::nuovo();

        self::assertNotSame($a, $b);
        self::assertSame(32, strlen(CurvaEc::b64uDecodifica($a)));
        self::assertTrue(Gettone::ben_formato($a));
    }

    public function testNelDatabaseVaLImprontaNonIlGettone(): void
    {
        $g = Gettone::nuovo();

        self::assertSame(hash('sha256', $g), Gettone::impronta($g));
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', Gettone::impronta($g));
        self::assertStringNotContainsString($g, Gettone::impronta($g));
    }

    public function testUnCookieScrittoAManoNonHaLaForma(): void
    {
        foreach (['', 'abc', str_repeat('a', 42), str_repeat('a', 44), str_repeat('a', 42) . ';', str_repeat('a', 43) . "\n"] as $testo) {
            self::assertFalse(Gettone::ben_formato($testo), var_export($testo, true));
        }
    }

    public function testIlCookieHaUnNomeSuoNellaCopiaDiProva(): void
    {
        self::assertSame('portale_ricorda', (new Ambiente())->nomeCookieRicorda());
        self::assertSame('portale_ricorda_pp', (new Ambiente(prova: true))->nomeCookieRicorda());
    }
}
