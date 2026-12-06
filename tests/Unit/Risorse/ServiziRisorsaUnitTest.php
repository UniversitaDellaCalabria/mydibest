<?php

declare(strict_types=1);

namespace Tests\Unit\Risorse;

use App\Risorse\ServizioServiziRisorsa;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * Le parti di «Servizi e analisi» (R8) che non toccano il database: come si scrivono le scelte, il tempo indicativo (giorni lavorativi, sabato e domenica
 * esclusi), la data di consegna proposta, le righe dell'editor lette dal modulo, chi chiede i campioni.
 */
final class ServiziRisorsaUnitTest extends TestCase
{
    /** @return array{servizio_id: ?int, nome: string, quantita: int, giorni: ?int} */
    private static function scelta(string $nome, int $quantita, ?int $giorni, ?int $id = 1): array
    {
        return ['servizio_id' => $id, 'nome' => $nome, 'quantita' => $quantita, 'giorni' => $giorni];
    }

    public function testLeScelteSiScrivonoConLaQuantita(): void
    {
        self::assertSame('', ServizioServiziRisorsa::testo([]));
        self::assertSame('Analisi XRF ×3', ServizioServiziRisorsa::testo([self::scelta('Analisi XRF', 3, 5)]));
        self::assertSame('Analisi XRF ×3; Diffrazione ×1', ServizioServiziRisorsa::testo([self::scelta('Analisi XRF', 3, 5), self::scelta('Diffrazione', 1, null, null)]));
    }

    public function testIlTempoIndicativoEIlMassimoDeiGiorniDelleVoceScelte(): void
    {
        self::assertNull(ServizioServiziRisorsa::giorniMassimi([]));
        self::assertNull(ServizioServiziRisorsa::giorniMassimi([self::scelta('A', 1, null)]), 'nessuna voce dice i giorni');
        self::assertSame(10, ServizioServiziRisorsa::giorniMassimi([self::scelta('A', 1, 3), self::scelta('B', 1, 10), self::scelta('C', 5, null)]));
        self::assertSame('fino a 1 giorno lavorativo', ServizioServiziRisorsa::testoTempo(1));
        self::assertSame('fino a 5 giorni lavorativi', ServizioServiziRisorsa::testoTempo(5));
    }

    public function testIGiorniLavorativiSaltanoIlFineSettimana(): void
    {
        $venerdi = new DateTimeImmutable('2026-12-04 15:30:00');
        $sabato = new DateTimeImmutable('2026-12-05 09:00:00');

        self::assertSame('2026-12-04', ServizioServiziRisorsa::aggiungiGiorniLavorativi($venerdi, 0));
        self::assertSame('2026-12-07', ServizioServiziRisorsa::aggiungiGiorniLavorativi($venerdi, 1), 'dopo il venerdì c\'è il lunedì');
        self::assertSame('2026-12-11', ServizioServiziRisorsa::aggiungiGiorniLavorativi($venerdi, 5));
        self::assertSame('2026-12-07', ServizioServiziRisorsa::aggiungiGiorniLavorativi($sabato, 1), 'partendo da un sabato il primo giorno lavorativo è il lunedì');
        self::assertSame('2026-12-09', ServizioServiziRisorsa::aggiungiGiorniLavorativi($sabato, 3));
        self::assertSame('2026-12-18', ServizioServiziRisorsa::aggiungiGiorniLavorativi($sabato, 10));
    }

    public function testLaConsegnaProposta(): void
    {
        $oggi = new DateTimeImmutable('2026-12-05 09:00:00');

        self::assertSame('2026-12-09', ServizioServiziRisorsa::consegnaProposta($oggi, [self::scelta('A', 1, 3)]));
        self::assertSame('2026-12-11', ServizioServiziRisorsa::consegnaProposta($oggi, [self::scelta('A', 1, 3), self::scelta('B', 2, 5)]), 'il massimo tra le voci');
        self::assertSame('', ServizioServiziRisorsa::consegnaProposta($oggi, [self::scelta('A', 1, null)]), 'i servizi non dicono i giorni: nessuna proposta');
        self::assertSame('', ServizioServiziRisorsa::consegnaProposta($oggi, []));
    }

    public function testLeRigheDelModuloSonoQuelleScritteEAnchePiuLeVuote(): void
    {
        $righe = ServizioServiziRisorsa::righeDalModulo([
            'sv_id' => ['4', '0', 'x'], 'sv_nome' => ['  Analisi XRF ', '', 'Diffrazione'], 'sv_descr' => ['breve', '', ''],
            'sv_max' => ['5', '', ' 7 '], 'sv_giorni' => ['10', '', ''], 'sv_attivo' => ['1', '1', '0'],
        ]);

        self::assertCount(3, $righe);
        self::assertSame(['id' => 4, 'nome' => 'Analisi XRF', 'descrizione' => 'breve', 'max' => '5', 'giorni' => '10', 'attivo' => 1], $righe[0]);
        self::assertSame('', $righe[1]['nome'], 'la riga vuota si ritrova (non si salva)');
        self::assertSame(['id' => 0, 'nome' => 'Diffrazione', 'descrizione' => '', 'max' => '7', 'giorni' => '', 'attivo' => 0], $righe[2], 'id non numerico = nuova riga');
        self::assertSame([], ServizioServiziRisorsa::righeDalModulo([]));
    }

    public function testChiChiedeIlNumeroDiCampioni(): void
    {
        self::assertTrue(ServizioServiziRisorsa::chiedeCampioni(['modalita' => 'richiesta']), 'una richiesta a campioni li chiede sempre');
        self::assertTrue(ServizioServiziRisorsa::chiedeCampioni(['modalita' => 'orario', 'chiede_campioni' => '1']));
        self::assertFalse(ServizioServiziRisorsa::chiedeCampioni(['modalita' => 'orario', 'chiede_campioni' => '0']));
        self::assertFalse(ServizioServiziRisorsa::chiedeCampioni(['modalita' => 'periodo', 'chiede_campioni' => '1']), 'un mezzo mai');
        self::assertFalse(ServizioServiziRisorsa::chiedeCampioni([]));
    }
}
