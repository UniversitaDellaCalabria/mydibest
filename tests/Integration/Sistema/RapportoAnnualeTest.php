<?php

declare(strict_types=1);

namespace Tests\Integration\Sistema;

use App\Http\Vista;
use App\Sistema\RapportoAnnuale;
use Tests\Integration\DatabaseDiProva;

/** Rapporto annuale (Sistema › Rapporto annuale): i numeri di un anno, area per area e modulo per modulo, e il modello della pagina. */
final class RapportoAnnualeTest extends DatabaseDiProva
{
    protected function tabelle(): array
    {
        $t = [
            'pagine_eventi' => "CREATE TABLE pagine_eventi (id INT AUTO_INCREMENT PRIMARY KEY, titolo VARCHAR(200) NOT NULL DEFAULT '')",
            'eventi' => "CREATE TABLE eventi (id INT AUTO_INCREMENT PRIMARY KEY, pagina_id INT NOT NULL, titolo VARCHAR(200) NOT NULL DEFAULT '')",
            'turni' => 'CREATE TABLE turni (id INT AUTO_INCREMENT PRIMARY KEY, evento_id INT NOT NULL, data_turno DATE DEFAULT NULL)',
            'prenotazioni' => "CREATE TABLE prenotazioni (id INT AUTO_INCREMENT PRIMARY KEY, turno_id INT NOT NULL, stato VARCHAR(50) DEFAULT 'confermata', presente INT DEFAULT 0)",
        ];
        foreach (['convenzioni_scuole', 'convenzioni_tesi', 'tutorato_incarichi', 'pratiche', 'prenotazioni_risorse', 'assistenza_conversazioni', 'sos_segnalazioni', 'pubblicazioni'] as $nome) {
            $t[$nome] = self::tabellaVera($nome);
        }

        return $t;
    }

    protected function setUp(): void
    {
        parent::setUp();
        // una tabella legata da chiavi esterne (sos_cronologia → sos_segnalazioni) non si cancella e resta con le righe di altre prove: si svuota
        foreach (array_keys($this->tabelle()) as $nome) {
            self::$conn->query("DELETE FROM `$nome`");
        }
        $this->db->esegui("INSERT INTO pagine_eventi (id, titolo) VALUES (1, 'Orientamento'), (2, 'Open Lab'), (3, 'Vuota')");
        $this->db->esegui("INSERT INTO eventi (id, pagina_id, titolo) VALUES (10, 1, 'Porte aperte'), (11, 1, 'Seminario'), (20, 2, 'Laboratorio')");
        // turni: due nel 2026 per Orientamento (eventi 10 e 11), uno nel 2026 e uno nel 2025 per Open Lab
        $this->db->esegui("INSERT INTO turni (id, evento_id, data_turno) VALUES (100, 10, '2026-03-01'), (101, 11, '2026-12-31'), (200, 20, '2026-05-05'), (201, 20, '2025-12-31')");
        $this->db->esegui("INSERT INTO prenotazioni (turno_id, stato, presente) VALUES
            (100, 'confermata', 1), (100, 'confermata', 1), (100, 'confermata', 0), (100, 'annullata', 0), (101, 'confermata', 1),
            (200, 'confermata', 0), (201, 'confermata', 1)");
        $this->db->esegui("INSERT INTO convenzioni_scuole (scuola_codice, data_stipula, scadenza) VALUES ('A1', '2026-02-01', '2029-02-01'), ('B2', '2024-01-01', '2026-06-30'), ('C3', '2025-01-01', NULL)");
        $this->db->esegui("INSERT INTO tutorato_incarichi (bando_id, codice, stato, ore, creata_il) VALUES (1, 'T1', 'firmata', 20.5, '2026-04-01'), (1, 'T2', 'annullata', 30, '2026-04-01'), (1, 'T3', 'bozza', 10, '2025-04-01')");
        $this->db->esegui("INSERT INTO prenotazioni_risorse (risorsa_id, inizio, fine, stato, codice) VALUES (1, '2026-01-10 09:00', '2026-01-10 10:00', 'confermata', 'R1'), (1, '2026-01-11 09:00', '2026-01-11 10:00', 'annullata', 'R2')");
    }

    public function testEventiAreaPerAreaConIlTotale(): void
    {
        $e = (new RapportoAnnuale($this->db))->eventiPerArea(2026);

        $this->assertSame([
            ['area' => 'Orientamento', 'eventi' => 2, 'turni' => 2, 'iscrizioni' => 4, 'presenze' => 3],
            ['area' => 'Open Lab', 'eventi' => 1, 'turni' => 1, 'iscrizioni' => 1, 'presenze' => 0],
            ['area' => 'Totale', 'eventi' => 3, 'turni' => 3, 'iscrizioni' => 5, 'presenze' => 3],
        ], $e, 'contano solo i turni del 2026 (anche il 31 dicembre); le iscrizioni annullate no; le aree senza turni non compaiono');
        $this->assertSame([], (new RapportoAnnuale($this->db))->eventiPerArea(2019), 'un anno senza turni non ha righe (nemmeno il totale)');
    }

    public function testGliAltriModuliEGliAnni(): void
    {
        $r = new RapportoAnnuale($this->db);
        $n = array_column($r->altriNumeri(2026), 'valore', 'voce');

        $this->assertSame(1, $n['Convenzioni con le scuole stipulate nell\'anno']);
        $this->assertSame(2, $n['Convenzioni con le scuole valide al 31 dicembre'], 'A1 (scade nel 2029) e C3 (senza scadenza); B2 è scaduta a giugno');
        $this->assertSame(1, $n['Lettere di incarico (non annullate)']);
        $this->assertSame(21, $n['Ore di tutorato assegnate'], 'arrotondate, senza le annullate né gli altri anni');
        $this->assertSame(1, $n['Prenotazioni di aule, laboratori e mezzi']);
        $this->assertSame(0, $n['Segnalazioni dalle aule']);

        $this->assertSame([2026, 2025], $r->anni(2026), 'dal primo turno registrato all\'anno in corso');
    }

    public function testIlModelloDellaPagina(): void
    {
        $r = new RapportoAnnuale($this->db);
        $html = Vista::rendi('pannello/rapporto_annuale', [
            'area' => 0, 'anno' => 2026, 'inCorso' => 1, 'scarica' => 'rapporto_annuale.php?p_id=0&anno=2026',
            'anni' => [['valore' => 2026, 'scelto' => 1], ['valore' => 2025, 'scelto' => 0]],
            'eventi' => $r->eventiPerArea(2026),
            'altri' => array_map(static fn (array $x): array => ['modulo' => $x['modulo'], 'voce' => $x['voce'], 'valore' => (string) $x['valore']], $r->altriNumeri(2026)),
        ]);

        $this->assertStringContainsString('Rapporto annuale 2026', $html);
        $this->assertStringContainsString('Orientamento', $html);
        $this->assertStringContainsString('<option value="2026" selected>', $html);
        $this->assertStringContainsString('rapporto_annuale.php?p_id=0&amp;anno=2026&amp;scarica=pdf', $html, 'il link di scarico escapato una volta sola');
        $this->assertStringContainsString('L\'anno è in corso', $html);
    }
}
