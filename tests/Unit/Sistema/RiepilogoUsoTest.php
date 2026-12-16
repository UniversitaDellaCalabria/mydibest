<?php

declare(strict_types=1);

namespace Tests\Unit\Sistema;

use App\Sistema\ContaUso;
use App\Sistema\RiepilogoUso;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/** I conti della pagina «Uso del portale» (App\Sistema\RiepilogoUso). */
final class RiepilogoUsoTest extends TestCase
{
    /** @return array{tipo: string, chiave: string, dispositivo: string, profilo: string, n: int} */
    private static function riga(string $tipo, string $chiave, int $n, string $profilo = 'ospite', string $dispositivo = 'computer'): array
    {
        return ['tipo' => $tipo, 'chiave' => $chiave, 'dispositivo' => $dispositivo, 'profilo' => $profilo, 'n' => $n];
    }

    public function testIlPeriodoDiPrimaHaLoStessoNumeroDiGiorni(): void
    {
        $oggi = new DateTimeImmutable('2026-12-16 15:30:00');

        self::assertSame(['dal' => '2026-12-10', 'al' => '2026-12-16', 'primaDal' => '2026-12-03', 'primaAl' => '2026-12-09'], RiepilogoUso::periodo('7', $oggi));
        self::assertSame(['dal' => '2026-11-17', 'al' => '2026-12-16', 'primaDal' => '2026-10-18', 'primaAl' => '2026-11-16'], RiepilogoUso::periodo('30', $oggi));
        self::assertSame(['dal' => '2025-12-17', 'al' => '2026-12-16', 'primaDal' => '2024-12-17', 'primaAl' => '2025-12-16'], RiepilogoUso::periodo('12m', $oggi));
    }

    public function testSenzaDatiPrimaNienteePercentuale(): void
    {
        self::assertSame('nessun dato prima', RiepilogoUso::variazione(10, 0, true), 'prima era zero');
        self::assertSame('nessun dato prima', RiepilogoUso::variazione(10, 5, false), 'i dati non coprono il periodo di prima');
        self::assertSame('+100%', RiepilogoUso::variazione(10, 5, true));
        self::assertSame('−50%', RiepilogoUso::variazione(5, 10, true));
        self::assertSame('uguale', RiepilogoUso::variazione(5, 5, true));
    }

    public function testNeiGruppiDaUnoAQuattroDiventanoMenoDiCinque(): void
    {
        self::assertSame(['0', 'meno di 5', 'meno di 5', '5', '1.200'], array_map(RiepilogoUso::numeroDiGruppo(...), [0, 1, 4, 5, 1200]));

        $gruppi = RiepilogoUso::gruppi(
            [self::riga('pagina', 'agenda', 3, 'scuola'), self::riga('pagina', 'agenda', 12, 'studente'), self::riga('pagina', 'fsl', 8, 'studente'), self::riga('pulsante', 'evento', 50, 'azienda')],
            [self::riga('pagina', 'agenda', 10, 'scuola'), self::riga('pagina', 'agenda', 10, 'studente'), self::riga('pagina', 'agenda', 2, 'ospite')],
            true
        );

        self::assertSame([
            ['nome' => 'Studenti', 'valore' => '20', 'prima' => '10', 'variazione' => '+100%', 'quanto' => 20],
            ['nome' => 'Senza accesso', 'valore' => '0', 'prima' => 'meno di 5', 'variazione' => '—', 'quanto' => 0],
            ['nome' => 'Scuole', 'valore' => 'meno di 5', 'prima' => '10', 'variazione' => '—', 'quanto' => 0],
        ], $gruppi, 'il numero nascosto non dà né barra né variazione, e i clic sui pulsanti non sono aperture');
    }

    public function testModuliSuCento(): void
    {
        self::assertSame('50', RiepilogoUso::suCento(10, 5));
        self::assertSame('99', RiepilogoUso::suCento(200, 199), 'non si arrotonda a 100');
        self::assertSame('100', RiepilogoUso::suCento(3, 3));
        self::assertSame('0', RiepilogoUso::suCento(3, 0));
        self::assertSame('—', RiepilogoUso::suCento(0, 0));
        self::assertSame('non calcolabile', RiepilogoUso::suCento(2, 3));
        self::assertSame('non calcolabile', RiepilogoUso::suCento(0, 1));

        $moduli = RiepilogoUso::moduli([self::riga('modulo', 'evento', 4), self::riga('inviato', 'evento', 1), self::riga('inviato', 'pratica', 2)], [], false);
        self::assertSame(['pratica', 'evento', 'risorsa', 'pubblicazione', 'convenzione'], array_column($moduli, 'chiave'), 'ci sono tutti e cinque');
        self::assertSame(['non calcolabile', '25', '—', '—', '—'], array_column($moduli, 'suCento'));
    }

    public function testIPulsantiAccesiMaiUsatiRestanoEQuelliSpentiSoloSeUsati(): void
    {
        $elenco = [['chiave' => 'evento', 'acceso' => true], ['chiave' => 'scuola', 'acceso' => true], ['chiave' => 'aula', 'acceso' => false], ['chiave' => 'sos', 'acceso' => false]];

        $p = RiepilogoUso::pulsanti([self::riga('pulsante', 'aula', 2), self::riga('pagina', 'scuola', 9)], [], false, $elenco);

        self::assertSame(['aula', 'evento', 'scuola'], array_column($p, 'chiave'));
        self::assertSame([2, 0, 0], array_column($p, 'n'), 'una pagina con lo stesso nome non è un clic');
    }

    public function testLeAzioniRapideStannoNellaLoroTabellaEFuoriDaiPulsanti(): void
    {
        $ora = [self::riga('pulsante', 'rapida_iscrizione', 3), self::riga('pulsante', 'evento', 2)];

        self::assertSame([3, 0, 0], array_column(RiepilogoUso::azioniRapide($ora, [], false), 'n'));
        self::assertSame(array_values(ContaUso::AZIONI_RAPIDE), array_column(RiepilogoUso::azioniRapide($ora, [], false), 'nome'));
        $p = RiepilogoUso::pulsanti($ora, [], false, [['chiave' => 'evento', 'acceso' => true]]);
        self::assertSame(['evento'], array_column($p, 'chiave'), 'né in «Cosa vuoi fare?» né tra i mai usati');
    }

    public function testLePagineDelPannelloStannoAParte(): void
    {
        $p = RiepilogoUso::pagine(
            [self::riga('pagina', 'agenda', 2), self::riga('pagina', 'admin/sistema', 9, 'gestione'), self::riga('pagina', 'index', 5), self::riga('pagina', 'agenda', 6, 'studente', 'telefono')],
            [self::riga('pagina', 'agenda', 4)],
            true
        );

        self::assertSame(['agenda', 'index'], array_column($p['pubbliche'], 'chiave'));
        self::assertSame([8, 5], array_column($p['pubbliche'], 'n'));
        self::assertSame(['+100%', 'nessun dato prima'], array_column($p['pubbliche'], 'variazione'));
        self::assertSame(['admin/sistema'], array_column($p['pannello'], 'chiave'));
    }
}
