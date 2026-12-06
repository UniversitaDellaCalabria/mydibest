<?php

declare(strict_types=1);

namespace Tests\Unit\Risorse;

use App\Risorse\LibreBooking\Valori;
use PHPUnit\Framework\TestCase;

/**
 * Passo R6: le funzioni pure dell'importazione da LibreBooking. La più importante: le date di LibreBooking sono in UTC e si portano all'ora d'Italia
 * (dicembre +1 ora, luglio +2). Poi la lettura del testo libero del diario delle auto, gli orari dal layout, le indisponibilità e i gruppi.
 */
final class LibreBookingValoriTest extends TestCase
{
    public function testLeDateDiLibreBookingSonoUtcEDiventanoOraItalianaConLOraLegale(): void
    {
        // il caso vero verificato il 06/12/2026: nel database 09:00–11:00, nel cruscotto 10:00–12:00
        self::assertSame('2026-12-15 10:00:00', Valori::daUtc('2026-12-15 09:00:00'), 'dicembre: ora solare, +1 ora');
        self::assertSame('2026-12-15 12:00:00', Valori::daUtc('2026-12-15 11:00:00'));
        self::assertSame('2027-07-14 11:30:00', Valori::daUtc('2027-07-14 09:30:00'), 'luglio: ora legale, +2 ore');
        // mezzanotte: il giorno cambia
        self::assertSame('2026-12-16 00:30:00', Valori::daUtc('2026-12-15 23:30:00'));
        self::assertSame('2027-07-15 01:00:00', Valori::daUtc('2027-07-14 23:00:00'));
        // il giorno del cambio d'ora (25/10/2026: alle 03:00 legali si torna alle 02:00 solari)
        self::assertSame('2026-10-25 02:30:00', Valori::daUtc('2026-10-25 00:30:00'), 'prima del cambio: +2');
        self::assertSame('2026-10-25 03:30:00', Valori::daUtc('2026-10-25 02:30:00'), 'dopo il cambio: +1');
    }

    public function testAUtcFaLaStradaInversaEUnaDataVuotaRestaVuota(): void
    {
        self::assertSame('2026-12-15 09:00:00', Valori::aUtc('2026-12-15 10:00:00'));
        self::assertSame('2027-07-14 09:30:00', Valori::aUtc('2027-07-14 11:30:00'));
        self::assertNull(Valori::daUtcONull(null));
        self::assertNull(Valori::daUtcONull(''));
        self::assertNull(Valori::daUtcONull('0000-00-00 00:00:00'));
        self::assertSame('2026-12-15 10:00:00', Valori::daUtcONull('2026-12-15 09:00:00'));
    }

    public function testIlTestoDiLibreBookingPerdeLeEntitaHtml(): void
    {
        self::assertSame("15 minuti sott'acqua: esperienza immersiva", Valori::testo('15 minuti sott&#039;acqua: esperienza  immersiva'));
        self::assertSame('Fiat Doblò (CN640MY)', Valori::testo("Fiat Doblò\t(CN640MY)"), 'le tabulazioni diventano uno spazio');
        self::assertSame('Rende "centro"', Valori::testo('Rende &quot;centro&quot;<b></b>'));
        self::assertSame("Riga uno\nRiga due", Valori::testoLungo('Riga uno<br />Riga due'));
        self::assertSame('', Valori::testo(null));
    }

    public function testDataOraKmELitriScrittiAMano(): void
    {
        self::assertSame('2025-12-12', Valori::data('12/12/2025'));
        self::assertSame('2025-12-12', Valori::data('12-12-25'));
        self::assertSame('2025-03-05', Valori::data('5.3.2025'), 'giorno prima del mese');
        self::assertSame('2025-12-12', Valori::data('12/12/2025 - 14/12/2025'), 'se ce n\'è più di una, la prima');
        self::assertNull(Valori::data('5 dicembre 2025'));
        self::assertNull(Valori::data('31/02/2025'), 'una data che non esiste');
        self::assertNull(Valori::data(''));

        self::assertSame('09:30:00', Valori::ora('9.30'));
        self::assertSame('09:30:00', Valori::ora('9:30'));
        self::assertSame('09:30:00', Valori::ora('9 .30'));
        self::assertSame('15:00:00', Valori::ora('15'));
        self::assertSame('15:45:00', Valori::ora('3:45 pm'));
        self::assertSame('00:10:00', Valori::ora('12:10 am'));
        self::assertNull(Valori::ora('mattina'));
        self::assertNull(Valori::ora('25:00'));

        self::assertSame(123456, Valori::intero('123456'));
        self::assertSame(123456, Valori::intero('123.456'));
        self::assertSame(123456, Valori::intero(' 123456 km'));
        self::assertNull(Valori::intero('circa 123456'));
        self::assertNull(Valori::intero('12,5'));

        self::assertSame(34.5, Valori::decimale('34,5'));
        self::assertSame(34.5, Valori::decimale('34.50'));
        self::assertSame(40.0, Valori::decimale('40 litri'));
        self::assertNull(Valori::decimale('34,5 diesel - 10 benzina'));
    }

    public function testGliAttributiDelDiarioSiRiconosconoDallEtichettaSoloPerIMezzi(): void
    {
        self::assertSame('tratta_data', Valori::ruoloAttributo('Data', true));
        self::assertNull(Valori::ruoloAttributo('Data', false), 'un campo «Data» di un laboratorio è un campo come gli altri');
        self::assertSame('tratta_conducente', Valori::ruoloAttributo('Nome e Cognome Conducente', true));
        self::assertSame('tratta_partenza', Valori::ruoloAttributo('Luogo di partenza', true));
        self::assertSame('tratta_arrivo', Valori::ruoloAttributo('Luogo di arrivo', true));
        self::assertSame('tratta_ora_partenza', Valori::ruoloAttributo('Ora Partenza', true));
        self::assertSame('tratta_ora_arrivo', Valori::ruoloAttributo('Ora Arrivo', true));
        self::assertSame('tratta_km_iniziali', Valori::ruoloAttributo('KM iniziali - Da contachilometri', true));
        self::assertSame('tratta_km_finali', Valori::ruoloAttributo('Km Finali - Da contachilometri', true));
        self::assertSame('tratta_litri', Valori::ruoloAttributo('Rifornimento Carburante - in litri', true));
        self::assertSame('testata', Valori::ruoloAttributo('Segnalazioni e/o osservazioni', true));
        self::assertSame('ignora', Valori::ruoloAttributo('DIARO DI BORDO - DA COMPILARE DURANTE LA MISSIONE', true), 'l\'intestazione del diario (con il suo errore di battitura)');
        self::assertSame('ignora', Valori::ruoloAttributo('Sui seguenti campioni -Allegare file in basso', false));
        self::assertSame('nota_gestore', Valori::ruoloAttributo('Eventuali note da parte degli amministratori', false));
        self::assertNull(Valori::ruoloAttributo('Numero di Cellulare', false));
        self::assertNull(Valori::ruoloAttributo('Ruolo', true));
    }

    public function testITipiDiCampoDiLibreBooking(): void
    {
        self::assertSame('text', Valori::tipoCampo(1));
        self::assertSame('textarea', Valori::tipoCampo(2));
        self::assertSame('select', Valori::tipoCampo(3));
        self::assertSame('checkbox', Valori::tipoCampo(4));
        self::assertSame('date', Valori::tipoCampo(5));
        self::assertSame('text', Valori::tipoCampo(99));
    }

    public function testGliOrariVengonoDalLayoutUnendoLeFasceCheSiToccano(): void
    {
        // il layout di LibreBooking dei laboratori: 08–19 prenotabile a mezz'ora, il resto no; senza giorno = tutti i giorni
        $blocchi = [['day_of_week' => null, 'availability_code' => 2, 'start_time' => '00:00:00', 'end_time' => '08:00:00']];
        for ($m = 8 * 60; $m < 19 * 60; $m += 30) {
            $blocchi[] = ['day_of_week' => null, 'availability_code' => 1, 'start_time' => sprintf('%02d:%02d:00', intdiv($m, 60), $m % 60), 'end_time' => sprintf('%02d:%02d:00', intdiv($m + 30, 60), ($m + 30) % 60)];
        }
        $blocchi[] = ['day_of_week' => null, 'availability_code' => 2, 'start_time' => '19:00:00', 'end_time' => '00:00:00'];
        $troppe = 0;
        $fasce = Valori::fasce($blocchi, $troppe);
        self::assertSame([1, 2, 3, 4, 5, 6, 7], array_keys($fasce));
        self::assertSame([['08:00:00', '19:00:00']], $fasce[1]);
        self::assertSame([['08:00:00', '19:00:00']], $fasce[7]);
        self::assertSame(0, $troppe);

        // fasce staccate (mattina e pomeriggio), un giorno solo: 1 = lunedì (in LibreBooking 1 = lunedì, 0 = domenica)
        $perGiorno = [
            ['day_of_week' => 1, 'availability_code' => 1, 'start_time' => '09:00:00', 'end_time' => '13:00:00'],
            ['day_of_week' => 1, 'availability_code' => 1, 'start_time' => '14:00:00', 'end_time' => '18:00:00'],
            ['day_of_week' => 0, 'availability_code' => 1, 'start_time' => '10:00:00', 'end_time' => '12:00:00'],
        ];
        $f2 = Valori::fasce($perGiorno);
        self::assertSame([['09:00:00', '13:00:00'], ['14:00:00', '18:00:00']], $f2[1]);
        self::assertSame([['10:00:00', '12:00:00']], $f2[7], 'la domenica di LibreBooking (0) è il 7 del portale');
        self::assertArrayNotHasKey(2, $f2, 'con i giorni scritti valgono solo quelli');

        // più di due fasce in un giorno: il portale ne ha due, le altre si contano; una fascia che arriva a mezzanotte finisce alle 23:59
        $tre = [
            ['day_of_week' => null, 'availability_code' => 1, 'start_time' => '08:00:00', 'end_time' => '09:00:00'],
            ['day_of_week' => null, 'availability_code' => 1, 'start_time' => '10:00:00', 'end_time' => '11:00:00'],
            ['day_of_week' => null, 'availability_code' => 1, 'start_time' => '22:00:00', 'end_time' => '00:00:00'],
        ];
        $f3 = Valori::fasce($tre, $troppe);
        self::assertSame([['08:00:00', '09:00:00'], ['10:00:00', '11:00:00']], $f3[1]);
        self::assertSame(7, $troppe, 'una fascia di troppo in ognuno dei sette giorni');
        $solo = Valori::fasce([['day_of_week' => null, 'availability_code' => 1, 'start_time' => '22:00:00', 'end_time' => '00:00:00']]);
        self::assertSame([['22:00:00', '23:59:00']], $solo[3]);
    }

    public function testLeIndisponibilitaDiventanoGiorniInteriOOre(): void
    {
        // giorni interi (da mezzanotte a mezzanotte): l'ultimo giorno è quello prima della fine
        self::assertSame([['dal' => '2026-12-20', 'al' => '2026-12-22', 'dalle' => null, 'alle' => null]], Valori::chiusure('2026-12-20 00:00:00', '2026-12-23 00:00:00'));
        // un giorno solo con le ore
        self::assertSame([['dal' => '2026-12-20', 'al' => '2026-12-20', 'dalle' => '11:00:00', 'alle' => '13:00:00']], Valori::chiusure('2026-12-20 11:00:00', '2026-12-20 13:00:00'));
        // un giorno intero
        self::assertSame([['dal' => '2026-12-20', 'al' => '2026-12-20', 'dalle' => null, 'alle' => null]], Valori::chiusure('2026-12-20 00:00:00', '2026-12-20 23:59:59'));
        // da venerdì 10:00 a lunedì 10:00: ore del primo giorno, giorni interi in mezzo, ore dell'ultimo
        self::assertSame([
            ['dal' => '2026-12-18', 'al' => '2026-12-18', 'dalle' => '10:00:00', 'alle' => '23:59:59'],
            ['dal' => '2026-12-19', 'al' => '2026-12-20', 'dalle' => null, 'alle' => null],
            ['dal' => '2026-12-21', 'al' => '2026-12-21', 'dalle' => '00:00:00', 'alle' => '10:00:00'],
        ], Valori::chiusure('2026-12-18 10:00:00', '2026-12-21 10:00:00'));
        self::assertSame([], Valori::chiusure('2026-12-20 10:00:00', '2026-12-20 10:00:00'), 'fine non dopo l\'inizio: niente');
    }

    public function testEmailEGruppiDiAccesso(): void
    {
        self::assertSame(['a@x.it', 'b@x.it'], Valori::emails('A@x.it, b@x.it; A@X.IT, non una email'));
        self::assertSame([], Valori::emails(null));
        self::assertSame('personale', Valori::accessoDaGruppi(['Dipendenti']));
        self::assertSame('tutti', Valori::accessoDaGruppi(['Dipendenti', 'Studenti']));
        self::assertSame('tutti', Valori::accessoDaGruppi([]), 'senza gruppi: nessuna restrizione da riportare');
    }
}
