<?php

declare(strict_types=1);

namespace Tests\Integration\Risorse;

use App\Risorse\DiarioBordoRepository;
use App\Risorse\ServizioDiarioBordo;

/**
 * Passo D4: il registro di TUTTI i mezzi dell'area in un solo file (ServizioDiarioBordo::tabellaParcoAuto), con la colonna «Mezzo» per prima, le stesse colonne
 * del registro di un mezzo (tabellaRegistro), i campi della testata di tutti i mezzi messi insieme e in fondo i totali per mezzo e generali. Sopra MezzoBase:
 * nell'area 1 il Doblò (diario acceso, campi di partenza), la Panda (diario acceso, un campo «Pulizia» in più) e il Furgone (diario SPENTO, con una tratta che
 * non deve comparire); nell'area 2 la Jeep con il diario acceso (altra area: non compare). «Oggi» = sabato 05/12/2026.
 */
final class RegistroParcoAutoTest extends MezzoBase
{
    private int $panda = 0;
    private int $furgone = 0;
    private int $jeep = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->panda = $this->risorsa(self::AREA1, 'Panda', 'veicolo');
        $this->furgone = $this->risorsa(self::AREA1, 'Furgone', 'veicolo');
        $this->jeep = $this->risorsa(self::AREA2, 'Jeep', 'veicolo');
        $this->db->esegui("UPDATE risorse SET modalita = 'periodo', diario_attivo = 1 WHERE id IN (?, ?, ?)", [$this->doblo, $this->panda, $this->jeep]);
        $this->db->esegui("UPDATE risorse SET modalita = 'periodo', diario_attivo = 0 WHERE id = ?", [$this->furgone]);
        $this->db->esegui('UPDATE risorse SET diario_json = ? WHERE id = ?', [json_encode(['campi' => [
            ['etichetta' => 'Segnalazioni e osservazioni', 'tipo' => 'textarea', 'obbligatorio' => false],
            ['etichetta' => 'Pulizia', 'tipo' => 'text', 'obbligatorio' => false],
        ], 'ruoli' => []], JSON_UNESCAPED_UNICODE), $this->panda]);
    }

    private function diario(): ServizioDiarioBordo
    {
        return $this->c->get(ServizioDiarioBordo::class);
    }

    /** Un viaggio di Ugo sul mezzo con le tratte indicate ([data, km iniziali, km finali, litri]) e le risposte della testata. */
    private function viaggio(int $risorsa, string $codice, array $tratte, array $testata = []): void
    {
        $this->db->esegui(
            "INSERT INTO prenotazioni_risorse (risorsa_id, utente_id, nome, cognome, email, inizio, fine, motivo, stato, codice) VALUES (?, 4, 'Ugo', 'Estraneo', 'ugo@x.it', ?, ?, 'Missione', 'confermata', ?)",
            [$risorsa, $tratte[0][0] . ' 08:00:00', $tratte[count($tratte) - 1][0] . ' 18:00:00', $codice]
        );
        $pid = (int) $this->db->valore('SELECT id FROM prenotazioni_risorse WHERE codice = ?', [$codice]);
        $repo = $this->c->get(DiarioBordoRepository::class);
        $t = $repo->assicuraTestata($risorsa, $pid, 'Ugo');
        if ($testata) {
            $this->db->esegui('UPDATE risorse_diario SET valori_json = ? WHERE id = ?', [json_encode(array_map(static fn ($e, $v) => ['etichetta' => $e, 'valore' => $v], array_keys($testata), $testata), JSON_UNESCAPED_UNICODE), $t['id']]);
        }
        foreach ($tratte as [$data, $ki, $kf, $litri]) {
            $repo->inserisciTratta([
                'diario_id' => (int) $t['id'], 'prenotazione_id' => $pid, 'risorsa_id' => $risorsa, 'data' => $data, 'conducente' => 'Ugo Estraneo', 'partenza_luogo' => 'Rende',
                'partenza_ora' => '08:30:00', 'arrivo_luogo' => 'Cosenza', 'arrivo_ora' => null, 'km_iniziali' => $ki, 'km_finali' => $kf, 'litri' => $litri, 'note' => '',
                'inserita_da' => 'Ugo', 'inserita_da_id' => 4,
            ]);
        }
    }

    /** @return list<list<string>> il CSV del registro di tutto il parco dell'area 1 (intestazione compresa) */
    private function csv(?string $dal = '2026-12-01', ?string $al = '2026-12-31'): array
    {
        return $this->diario()->tabellaParcoAuto(self::AREA1, 'Laboratori', $dal, $al)->righeCsv();
    }

    public function testDueMezziInUnSoloFileConLaColonnaMezzoEITotaliPerMezzoEGenerali(): void
    {
        $this->viaggio($this->doblo, 'RS-DO1', [['2026-12-02', 1000, 1040, 3.5], ['2026-12-03', 1040, 1100, null]], ['Segnalazioni e osservazioni' => 'Spia accesa']);
        $this->viaggio($this->doblo, 'RS-DO-NOV', [['2026-11-20', 900, 1000, null]]);   // fuori dal periodo
        $this->viaggio($this->panda, 'RS-PA1', [['2026-12-04', 5000, 5025, 2.0]], ['Pulizia' => 'Fatta']);

        $csv = $this->csv();
        self::assertSame(['Mezzo', 'Data', 'Conducente', 'Partenza', 'Arrivo', 'Km iniziali', 'Km finali', 'Km percorsi', 'Litri', 'Note', 'Viaggio', 'Verificato', 'Segnalazioni e osservazioni', 'Pulizia'], $csv[0],
            '«Mezzo» per prima, poi le colonne del registro del mezzo, poi i campi della testata di tutti i mezzi (stessa etichetta = una colonna)');
        self::assertCount(1 + 3 + 2 + 1, $csv, 'intestazione, tre tratte del periodo, un totale per mezzo, il totale generale');

        // le tratte: prima il Doblò, poi la Panda (ordine del pannello), ognuna con le celle del registro di un mezzo
        self::assertSame(['Doblò', '02/12/2026', 'Ugo Estraneo', 'Rende 08:30', 'Cosenza', '1000', '1040', '40', '3.5'], array_slice($csv[1], 0, 9));
        self::assertSame(['RS-DO1', 'No', 'Spia accesa', ''], array_slice($csv[1], 10), 'il Doblò non ha il campo «Pulizia»: cella vuota');
        self::assertSame(['Doblò', '03/12/2026'], array_slice($csv[2], 0, 2));
        self::assertSame(['Panda', '04/12/2026', 'Ugo Estraneo'], array_slice($csv[3], 0, 3));
        self::assertSame(['RS-PA1', 'No', '', 'Fatta'], array_slice($csv[3], 10));

        // i totali per mezzo (viaggi e tratte, km sotto «Km percorsi», litri sotto «Litri») e quello generale
        self::assertSame(['Doblò', 'Totale', '1 viaggio · 2 tratte'], array_slice($csv[4], 0, 3));
        self::assertSame(['100', '3.5'], array_slice($csv[4], 7, 2));
        self::assertSame(['Panda', 'Totale', '1 viaggio · 1 tratta'], array_slice($csv[5], 0, 3));
        self::assertSame(['25', '2'], array_slice($csv[5], 7, 2));
        self::assertSame(['Tutti i mezzi', 'Totale', '2 viaggi · 3 tratte'], array_slice($csv[6], 0, 3));
        self::assertSame(['125', '5.5'], array_slice($csv[6], 7, 2));
        foreach ($csv as $r) {
            self::assertCount(14, $r, 'ogni riga ha tutte le colonne');
        }

        $tab = $this->diario()->tabellaParcoAuto(self::AREA1, 'Laboratori', '2026-12-01', '2026-12-31');
        self::assertSame('Registro di tutti i mezzi: Laboratori', $tab->titolo());
        self::assertStringStartsWith('%PDF', $tab->pdf(), 'lo stesso registro in PDF');
        if (class_exists(\ZipArchive::class)) {
            $xlsx = (string) $tab->xlsx();
            self::assertFileExists($xlsx, '…e in Excel');
            $zip = new \ZipArchive();
            $zip->open($xlsx);
            $foglio = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
            $zip->close();
            @unlink($xlsx);
            self::assertStringContainsString('Tutti i mezzi', $foglio);
            self::assertStringContainsString('Panda', $foglio);
        }
    }

    public function testUnMezzoConIlDiarioSpentoOInUnAltraAreaNonCompare(): void
    {
        $this->viaggio($this->doblo, 'RS-DO1', [['2026-12-02', 1000, 1040, null]]);
        $this->viaggio($this->furgone, 'RS-FU1', [['2026-12-02', 300, 350, null]]);   // diario spento (tratte di quando era acceso)
        $this->viaggio($this->jeep, 'RS-JE1', [['2026-12-02', 70, 90, null]]);        // altra area

        $csv = $this->csv();
        $mezzi = array_unique(array_column(array_slice($csv, 1), 0));
        self::assertNotContains('Furgone', $mezzi, 'il diario del Furgone è spento');
        self::assertNotContains('Jeep', $mezzi, 'la Jeep è di un\'altra area');
        self::assertStringNotContainsString('RS-FU1', implode(';', array_merge(...$csv)));
        self::assertStringNotContainsString('RS-JE1', implode(';', array_merge(...$csv)));
        self::assertSame(['Tutti i mezzi', 'Totale', '1 viaggio · 1 tratta'], array_slice($csv[count($csv) - 1], 0, 3));
    }

    public function testUnMezzoSenzaTratteNelPeriodoHaIlSuoTotaleAZeroETuttoIlPeriodoSenzaDate(): void
    {
        $this->viaggio($this->doblo, 'RS-DO-NOV', [['2026-11-20', 900, 1000, null]]);

        $csv = $this->csv();
        self::assertSame([['Doblò', 'Totale', '0 viaggi · 0 tratte'], ['Panda', 'Totale', '0 viaggi · 0 tratte'], ['Tutti i mezzi', 'Totale', '0 viaggi · 0 tratte']],
            array_map(static fn (array $r): array => array_slice($r, 0, 3), array_slice($csv, 1)), 'nessuna tratta a dicembre: solo i totali, a zero');

        $tutto = $this->csv(null, null);
        self::assertSame(['Doblò', '20/11/2026'], array_slice($tutto[1], 0, 2), 'senza date: tutto il periodo');
        self::assertStringContainsString('tutto il periodo', (string) (new \ReflectionProperty($t = $this->diario()->tabellaParcoAuto(self::AREA1, 'Laboratori'), 'sottotitolo'))->getValue($t));
    }

    public function testIlRegistroDelSingoloMezzoResta(): void
    {
        $this->viaggio($this->doblo, 'RS-DO1', [['2026-12-02', 1000, 1040, 3.5]]);
        $csv = $this->diario()->tabellaRegistro($this->riga('Doblò'), '2026-12-01', '2026-12-31')->righeCsv();

        self::assertSame(['Data', 'Conducente', 'Partenza', 'Arrivo', 'Km iniziali', 'Km finali', 'Km percorsi', 'Litri', 'Note', 'Viaggio', 'Verificato', 'Segnalazioni e osservazioni'], $csv[0], 'senza «Mezzo» e senza i campi degli altri mezzi');
        self::assertSame(['Totale', '1 viaggio · 1 tratta', '', '', '', '', '40', '3.5', '', '', '', ''], $csv[2]);
    }
}
