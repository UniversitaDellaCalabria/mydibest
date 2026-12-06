<?php

declare(strict_types=1);

namespace Tests\Unit\Risorse;

use App\Risorse\ServizioGestioneRisorse;
use App\Risorse\ServizioCampiRisorsa;
use PHPUnit\Framework\TestCase;

/**
 * La lettura e il controllo del modulo di una risorsa (ServizioGestioneRisorse::datiDaModulo): la validazione che stava dentro admin/risorse.php.
 * Senza database: è una funzione dei dati del modulo. Il pannello deve salvare gli stessi valori di prima.
 */
final class DatiDaModuloTest extends TestCase
{
    /** Un modulo completo e giusto, come lo manda il pannello. */
    private function modulo(array $cambia = []): array
    {
        return $cambia + [
            'nome' => '  Microscopio elettronico  ', 'tipo' => 'laboratorio', 'accesso' => 'docenti', 'descrizione' => 'Per <b>campioni</b> piccoli', 'luogo' => 'Cubo 4B',
            'capienza' => '3', 'referente' => 'Dott. Rossi', 'email_notifiche' => 'a@x.it, non-una-email; b@x.it',
            'durata_slot' => '30', 'max_slot' => '4', 'anticipo_ore' => '2', 'max_giorni' => '90',
            'approvazione' => 'on', 'chiede_motivo' => 'on', 'attiva' => 'on', 'colore' => '#1d4ed8',
            'dalle_1_1' => '09:00', 'alle_1_1' => '13:00', 'dalle_1_2' => '14:30', 'alle_1_2' => '17:30', 'dalle_5_1' => '09:00', 'alle_5_1' => '12:00',
        ];
    }

    public function testUnCasoBuono(): void
    {
        $r = ServizioGestioneRisorse::datiDaModulo($this->modulo());

        self::assertNull($r['errore']);
        self::assertSame([
            'nome' => 'Microscopio elettronico', 'descr' => 'Per campioni piccoli', 'luogo' => 'Cubo 4B', 'capienza' => 3, 'attiva' => 1,
            'durata' => 30, 'max_slot' => 4, 'anticipo' => 2, 'max_giorni' => 90, 'accesso' => 'docenti', 'appr' => 1, 'rip' => 0, 'motivo' => 1,
            'tipo' => 'laboratorio', 'referente' => 'Dott. Rossi', 'emails' => 'a@x.it, b@x.it',
        ], $r['dati'], 'spazi tolti, tag tolti, solo le email vere, le caselle assenti valgono 0');
        self::assertSame('#1D4ED8', $r['colore']);
        self::assertSame([[1, '09:00:00', '13:00:00'], [1, '14:30:00', '17:30:00'], [5, '09:00:00', '12:00:00']], $r['fasce']);
        self::assertSame([], $r['avvisi']);
    }

    public function testSenzaNomeEUnErrore(): void
    {
        self::assertSame('Il nome è obbligatorio.', ServizioGestioneRisorse::datiDaModulo($this->modulo(['nome' => '   ']))['errore']);
        self::assertSame('Il nome è obbligatorio.', ServizioGestioneRisorse::datiDaModulo([])['errore']);
    }

    public function testFasceAlContrarioOIncompleteDannoUnAvvisoENonSiSalvano(): void
    {
        $r = ServizioGestioneRisorse::datiDaModulo($this->modulo([
            'dalle_2_1' => '15:00', 'alle_2_1' => '09:00',   // al contrario
            'dalle_3_1' => '09:00', 'alle_3_1' => '',        // manca la fine
            'dalle_4_2' => '10:00', 'alle_4_2' => '10:00',   // uguali = vuota
            'dalle_6_1' => 'non un\'ora', 'alle_6_1' => '11:00',
        ]));

        self::assertSame(['Martedì, fascia 1', 'Mercoledì, fascia 1', 'Giovedì, fascia 2', 'Sabato, fascia 1'], $r['avvisi']);
        self::assertSame([1, 1, 5], array_column($r['fasce'], 0), 'restano solo le fasce giuste');
        self::assertNull($r['errore'], 'le fasce sbagliate non bloccano il salvataggio');
        self::assertSame(' Orari ignorati perché incompleti o al contrario: Martedì, fascia 1; Mercoledì, fascia 1; Giovedì, fascia 2; Sabato, fascia 1.', ServizioGestioneRisorse::testoAvvisiOrari($r['avvisi']));
        self::assertSame('', ServizioGestioneRisorse::testoAvvisiOrari([]));
    }

    public function testIValoriFuoriMisuraSiRiportanoAiLimiti(): void
    {
        $r = ServizioGestioneRisorse::datiDaModulo($this->modulo(['durata_slot' => '17', 'max_slot' => '99', 'anticipo_ore' => '-5', 'max_giorni' => '1000', 'capienza' => '-4',
            'tipo' => 'astronave', 'accesso' => 'tutti-i-pianeti', 'colore' => 'rosso', 'luogo' => str_repeat('x', 400), 'nome' => str_repeat('N', 200)]))['dati'];

        self::assertSame(60, $r['durata'], 'una durata non ammessa torna 60');
        self::assertSame(12, $r['max_slot']);
        self::assertSame(0, $r['anticipo']);
        self::assertSame(365, $r['max_giorni']);
        self::assertSame(0, $r['capienza'], 'mai negativa');
        self::assertSame('aula', $r['tipo'], 'un tipo che non esiste torna «aula»');
        self::assertSame('tutti', $r['accesso']);
        self::assertSame(255, mb_strlen($r['luogo']));
        self::assertSame(150, mb_strlen($r['nome']));
        self::assertNull(ServizioGestioneRisorse::datiDaModulo($this->modulo(['colore' => 'rosso']))['colore'], 'un colore non valido = nessun colore');
        self::assertNull(ServizioGestioneRisorse::datiDaModulo($this->modulo(['colore_nessuno' => '1']))['colore'], '«nessun colore» spuntato = nessun colore');
        self::assertSame(1, ServizioGestioneRisorse::datiDaModulo($this->modulo(['max_slot' => '0']))['dati']['max_slot'], 'almeno uno slot');
    }

    public function testCapienzaVuotaENullaEUnPostSenzaRegoleDaIValoriDiPartenza(): void
    {
        $r = ServizioGestioneRisorse::datiDaModulo(['nome' => 'Sala', 'capienza' => '']);

        self::assertNull($r['dati']['capienza']);
        self::assertSame([60, 1, 0, 60, 'tutti', 0, 0, 0, 0], [$r['dati']['durata'], $r['dati']['max_slot'], $r['dati']['anticipo'], $r['dati']['max_giorni'], $r['dati']['accesso'],
            $r['dati']['appr'], $r['dati']['rip'], $r['dati']['motivo'], $r['dati']['attiva']], 'quello che il pannello dava prima: stessi valori di partenza');
    }

    public function testUnValoreCheNonEUnTestoNonFaDanni(): void
    {
        $r = ServizioGestioneRisorse::datiDaModulo(['nome' => 'Sala', 'tipo' => ['x'], 'accesso' => ['y'], 'luogo' => ['z']]);

        self::assertNull($r['errore']);
        self::assertSame(['aula', 'tutti', ''], [$r['dati']['tipo'], $r['dati']['accesso'], $r['dati']['luogo']]);
    }

    public function testLeRigheDegliOrariPerLaGrigliaEIlTipoDeiCampi(): void
    {
        $righe = ServizioGestioneRisorse::righeOrari([1 => [['09:00:00', '13:00:00'], ['14:30:00', '17:30:00']], 5 => [['09:00:00', '12:00:00']]]);

        self::assertCount(7, $righe, 'una riga per giorno');
        self::assertSame(['giorno' => '1', 'nome' => 'Lunedì', 'dalle1' => '09:00', 'alle1' => '13:00', 'dalle2' => '14:30', 'alle2' => '17:30'], $righe[0]);
        self::assertSame(['giorno' => '5', 'nome' => 'Venerdì', 'dalle1' => '09:00', 'alle1' => '12:00', 'dalle2' => '', 'alle2' => ''], $righe[4]);
        self::assertSame(['giorno' => '7', 'nome' => 'Domenica', 'dalle1' => '', 'alle1' => '', 'dalle2' => '', 'alle2' => ''], $righe[6]);
        $tipi = ServizioCampiRisorsa::tipiEditor();
        self::assertSame(['chiave' => 'text', 'nome' => 'Testo breve'], $tipi[0]);
        self::assertCount(count(ServizioCampiRisorsa::TIPI), $tipi);
    }
}
