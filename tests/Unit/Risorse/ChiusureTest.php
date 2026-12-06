<?php

declare(strict_types=1);

namespace Tests\Unit\Risorse;

use App\Risorse\Chiusure;
use PHPUnit\Framework\TestCase;

/** La regola «cosa tocca un'indisponibilità» (App\Risorse\Chiusure): giorno intero o ore, senza database. */
final class ChiusureTest extends TestCase
{
    private const GIORNO = '2026-12-14';

    private static function t(string $ora): int
    {
        return (int) strtotime(self::GIORNO . ' ' . $ora);
    }

    public function testUnaChiusuraSenzaOreCopreTuttoIlGiorno(): void
    {
        $c = ['dalle' => null, 'alle' => null, 'motivo' => 'Ponte'];

        self::assertTrue(Chiusure::giornoIntero($c));
        self::assertTrue(Chiusure::tocca($c, self::GIORNO, self::t('09:00:00'), self::t('10:00:00')));
        self::assertTrue(Chiusure::tocca($c, self::GIORNO, self::t('17:00:00'), self::t('18:00:00')));
        self::assertSame('tutto il giorno', Chiusure::testoOre($c));
    }

    public function testConLeOreTocca_SoloChiSiSovrappone(): void
    {
        $c = ['dalle' => '11:00:00', 'alle' => '13:00:00', 'motivo' => 'Manutenzione'];

        self::assertFalse(Chiusure::giornoIntero($c));
        self::assertFalse(Chiusure::tocca($c, self::GIORNO, self::t('09:00:00'), self::t('10:00:00')), 'prima');
        self::assertFalse(Chiusure::tocca($c, self::GIORNO, self::t('10:00:00'), self::t('11:00:00')), 'finisce proprio quando la chiusura comincia');
        self::assertTrue(Chiusure::tocca($c, self::GIORNO, self::t('10:30:00'), self::t('11:30:00')), 'a cavallo dell\'inizio');
        self::assertTrue(Chiusure::tocca($c, self::GIORNO, self::t('11:00:00'), self::t('12:00:00')), 'dentro');
        self::assertTrue(Chiusure::tocca($c, self::GIORNO, self::t('12:30:00'), self::t('13:30:00')), 'a cavallo della fine');
        self::assertFalse(Chiusure::tocca($c, self::GIORNO, self::t('13:00:00'), self::t('14:00:00')), 'comincia proprio quando la chiusura finisce');
        self::assertSame('dalle 11:00 alle 13:00', Chiusure::testoOre($c));
    }

    public function testIlMotivoDellaPrimaChiusuraCheTocca(): void
    {
        $g = [['dalle' => '11:00:00', 'alle' => '12:00:00', 'motivo' => ''], ['dalle' => '15:00', 'alle' => '16:00', 'motivo' => 'Corso di formazione']];

        self::assertSame('Chiuso', Chiusure::motivoPerIntervallo($g, self::GIORNO, self::t('11:00:00'), self::t('12:00:00')), 'senza motivo: «Chiuso»');
        self::assertSame('Corso di formazione', Chiusure::motivoPerIntervallo($g, self::GIORNO, self::t('15:30:00'), self::t('16:30:00')), 'le ore anche senza i secondi');
        self::assertNull(Chiusure::motivoPerIntervallo($g, self::GIORNO, self::t('13:00:00'), self::t('14:00:00')));
        self::assertNull(Chiusure::motivoPerIntervallo([], self::GIORNO, self::t('13:00:00'), self::t('14:00:00')));
    }

    public function testControlloDelleOre(): void
    {
        self::assertSame([null, null, null], Chiusure::controllaOre('', ''), 'tutte e due vuote = giorno intero');
        self::assertSame(['11:00:00', '13:30:00', null], Chiusure::controllaOre('11:00', '13:30'));
        foreach ([['11:00', ''], ['', '13:00'], ['25:00', '26:00'], ['11:00', 'tardi']] as [$da, $a]) {
            self::assertNotNull(Chiusure::controllaOre($da, $a)[2], '«' . $da . '»–«' . $a . '» non vale');
        }
        self::assertStringContainsString('dopo quella di inizio', (string) Chiusure::controllaOre('13:00', '11:00')[2]);
        self::assertNotNull(Chiusure::controllaOre('11:00', '11:00')[2], 'zero ore non vale');
    }
}
