<?php

declare(strict_types=1);

namespace Tests\Integration\Risorse;

use App\Http\Vista;
use App\Risorse\ServizioCampiRisorsa;
use App\Risorse\ServizioServiziRisorsa;

/**
 * Il modulo di prenotazione più facile (U1). (1) I campi si aprono con le risposte delle ultime prenotazioni della stessa persona nella stessa area:
 * la più recente vince (anche se lasciata vuota), un campo che l'ultima risorsa non chiedeva si prende da una di prima, mai file né dichiarazioni,
 * mai le risposte di altri o di altre aree.
 * (2) La scelta dei servizi (viste/pubblico/_servizi_scelta, il modello VERO): con il massimo 1 la quantità non c'è e vale 1; con più di 8 voci c'è
 * «Cerca un'analisi»; il numero di campioni ha l'aiuto «Quanti campioni porti in laboratorio».
 * Base: GestisciRisorsaBase (Laser e Microscopio nell'area 1, Aula magna nell'area 2; Dario = 6, Ugo = 4).
 */
final class ModuloFacileTest extends GestisciRisorsaBase
{
    private const DARIO = 6;
    private const UGO = 4;

    /** Cellulare, Ruolo (tendina), Progetto, Dichiarazione, Documento (file), Ricevuta (casella sì/no). */
    private const CAMPI = '[{"etichetta":"Cellulare","tipo":"tel"},{"etichetta":"Ruolo","tipo":"select","opzioni":"Docente, Dottorando, Assegnista"},'
        . '{"etichetta":"Progetto","tipo":"text"},{"etichetta":"Accetto il regolamento del laboratorio","tipo":"dichiarazione","obbligatorio":true},'
        . '{"etichetta":"Documento","tipo":"file"},{"etichetta":"Serve la ricevuta","tipo":"checkbox"}]';

    private int $codice = 0;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['Laser', 'Microscopio', 'Aula magna'] as $n) {
            $this->db->esegui('UPDATE risorse SET campi_json = ? WHERE id = ?', [self::CAMPI, $this->ris[$n]]);
        }
        if (!function_exists('csp_nonce')) {
            require_once RADICE_SITO . '/inc/csp.php';
        }
    }

    private function campi(): ServizioCampiRisorsa
    {
        return $this->c->get(ServizioCampiRisorsa::class);
    }

    /** Una prenotazione di $utente su $risorsa con le risposte lette dal modulo come fa calendario_area.php ($post: campo_c1…). */
    private function prenotazione(int $utente, string $risorsa, array $post, string $stato = 'confermata'): void
    {
        [$json, $errori] = $this->campi()->leggi($this->campi()->campi($this->riga($risorsa)), $post + ['campo_c4' => '1']);
        self::assertSame([], $errori, 'il modulo di questa prova è valido');
        $this->db->esegui("INSERT INTO prenotazioni_risorse (risorsa_id, utente_id, inizio, fine, stato, codice, risposte_json) VALUES (?, ?, '2026-12-07 09:00:00', '2026-12-07 10:00:00', ?, ?, ?)",
            [$this->ris[$risorsa], $utente, $stato, 'RS-U1-' . ++$this->codice, $json]);
    }

    /** @return array<string, string> */
    private function valori(int $utente, int $area = self::AREA1, string $risorsa = 'Laser'): array
    {
        return $this->campi()->valoriDaUltimePrenotazioni($this->campi()->campi($this->riga($risorsa)), $area, $utente);
    }

    public function testSenzaPrenotazioniPrecedentiNonSiPrecompilaNiente(): void
    {
        self::assertSame([], $this->valori(self::DARIO));
    }

    public function testIlModuloSiApreConLeRisposteDellUltimaPrenotazioneNellArea(): void
    {
        $this->prenotazione(self::DARIO, 'Microscopio', ['campo_c1' => '3331112222', 'campo_c2' => 'Docente', 'campo_c3' => 'PRIN 2022']);
        $this->prenotazione(self::DARIO, 'Laser', ['campo_c1' => '3339998888', 'campo_c2' => 'Dottorando', 'campo_c3' => 'PNRR Tech4You', 'campo_c6' => '1']);

        $v = $this->valori(self::DARIO);

        self::assertSame('3339998888', $v['c1'], 'la prenotazione più recente vince');
        self::assertSame('Dottorando', $v['c2']);
        self::assertSame('PNRR Tech4You', $v['c3']);
        self::assertSame('Sì', $v['c6'], 'la casella sì/no spuntata l\'ultima volta');
        self::assertArrayNotHasKey('c4', $v, 'una dichiarazione si accetta ogni volta');
        self::assertArrayNotHasKey('c5', $v, 'un file non si precompila mai');

        // e il campo si disegna già compilato e modificabile (la tendina con la scelta di prima)
        $html = $this->c->get(\App\Didattica\HtmlCampi::class)->campo($this->campi()->campi($this->riga('Laser'))[1], $v['c2']);
        self::assertStringContainsString('<option selected>Dottorando</option>', $html);
    }

    public function testUnCampoCheLUltimaRisorsaNonChiedevaSiPrendeDaUnaPrenotazioneDiPrima(): void
    {
        $this->prenotazione(self::DARIO, 'Laser', ['campo_c1' => '3331112222', 'campo_c3' => 'PRIN 2022', 'campo_c6' => '1'], 'annullata');
        // il Microscopio chiede solo il cellulare
        $this->db->esegui('UPDATE risorse SET campi_json = ? WHERE id = ?', ['[{"etichetta":"Cellulare","tipo":"tel"}]', $this->ris['Microscopio']]);
        [$json] = $this->campi()->leggi($this->campi()->campi($this->riga('Microscopio')), ['campo_c1' => '3339998888']);
        $this->db->esegui("INSERT INTO prenotazioni_risorse (risorsa_id, utente_id, inizio, fine, codice, risposte_json) VALUES (?, ?, '2026-12-08 09:00:00', '2026-12-08 10:00:00', 'RS-U1-M', ?)", [$this->ris['Microscopio'], self::DARIO, $json]);

        $v = $this->valori(self::DARIO);

        self::assertSame('3339998888', $v['c1'], 'il cellulare dall\'ultima');
        self::assertSame('PRIN 2022', $v['c3'], 'il progetto da quella prima (anche annullata: le risposte restano sue)');
        self::assertSame('Sì', $v['c6']);
    }

    public function testUnCampoLasciatoVuotoLUltimaVoltaRestaVuoto(): void
    {
        $this->prenotazione(self::DARIO, 'Laser', ['campo_c1' => '3331112222', 'campo_c3' => 'PRIN 2022', 'campo_c6' => '1']);
        $this->prenotazione(self::DARIO, 'Laser', ['campo_c1' => '3339998888', 'campo_c3' => '']);

        self::assertSame(['c1' => '3339998888'], $this->valori(self::DARIO), 'progetto vuoto e casella non spuntata l\'ultima volta: non si ripescano da prima');
    }

    public function testLeRisposteDiAltrePersoneODiAltreAreeNonContano(): void
    {
        $this->prenotazione(self::UGO, 'Laser', ['campo_c1' => '3470000000']);
        $this->prenotazione(self::DARIO, 'Aula magna', ['campo_c1' => '3331112222']);

        self::assertSame([], $this->valori(self::DARIO), 'Ugo è un altro, l\'Aula magna è un\'altra area');
        self::assertSame('3331112222', $this->valori(self::DARIO, self::AREA2, 'Aula magna')['c1'], 'nella sua area sì');
        self::assertSame([], $this->valori(0), 'chi non è collegato non ha niente');
    }

    public function testUnaRispostaASceltaCheNonCePiuNonSelezionaNiente(): void
    {
        $this->prenotazione(self::DARIO, 'Laser', ['campo_c2' => 'Assegnista']);
        $this->db->esegui('UPDATE risorse SET campi_json = ? WHERE id = ?', [str_replace(', Assegnista', '', self::CAMPI), $this->ris['Laser']]);

        $c2 = $this->campi()->campi($this->riga('Laser'))[1];
        $html = $this->c->get(\App\Didattica\HtmlCampi::class)->campo($c2, $this->valori(self::DARIO)['c2'] ?? '');

        self::assertStringNotContainsString(' selected', $html, 'la tendina resta da scegliere: il valore di prima non è più tra le scelte');
    }

    // ───────────────────────────── Scelta dei servizi ─────────────────────────────

    /** @param list<array{nome: string, max?: string}> $voci */
    private function sceltaServizi(array $voci, int $campioni = 0): string
    {
        $righe = [];
        foreach ($voci as $i => $v) {
            $righe[] = ['id' => 100 + $i, 'nome' => $v['nome'], 'descrizione' => '', 'max' => $v['max'] ?? '', 'giorni' => '', 'scelto' => 0, 'qta' => ''];
        }

        return Vista::rendi('pubblico/_servizi_scelta', ['righe' => $righe, 'mostraCampioni' => $campioni, 'valCampioni' => '']);
    }

    public function testConIlMassimoUnoLaQuantitaNonCeEValeUno(): void
    {
        $html = $this->sceltaServizi([['nome' => 'Analisi SEM', 'max' => '1'], ['nome' => 'Analisi XRF', 'max' => '20'], ['nome' => 'Diffrazione']]);

        self::assertStringNotContainsString('name="sv_qta[100]"', $html, 'massimo 1: niente casella della quantità');
        self::assertStringContainsString('name="sv_qta[101]"', $html);
        self::assertStringContainsString('name="sv_qta[102]"', $html);
        self::assertSame(2, substr_count($html, 'class="col-12 col-md-4 sv-qta-box"'), 'le caselle della quantità si nascondono finché la voce non è spuntata (lo fa lo script)');

        // il servizio con massimo 1, scelto senza quantità, si salva con quantità 1
        $this->db->esegui("INSERT INTO risorse_servizi (risorsa_id, nome, descrizione, quantita_max, giorni_stimati, ordine, attivo) VALUES (?, 'Analisi SEM', '', 1, 5, 1, 1)", [$this->ris['Laser']]);
        $id = (int) $this->db->valore('SELECT id FROM risorse_servizi WHERE risorsa_id = ?', [$this->ris['Laser']]);
        $letto = $this->c->get(ServizioServiziRisorsa::class)->leggi($this->riga('Laser'), ['sv_scelto' => [$id => '1']]);
        self::assertSame([], $letto['errori']);
        self::assertSame(1, $letto['scelte'][0]['quantita']);
        self::assertStringNotContainsString('name="sv_qta[' . $id . ']"', Vista::rendi('pubblico/_servizi_scelta', ['righe' => $this->c->get(ServizioServiziRisorsa::class)->righeModulo($this->riga('Laser')), 'mostraCampioni' => 0, 'valCampioni' => '']));
    }

    public function testConPiuDiOttoVociCeLaRicercaConOttoNo(): void
    {
        $otto = array_map(static fn (int $i): array => ['nome' => 'Analisi ' . $i], range(1, 8));

        self::assertStringNotContainsString('id="svCerca"', $this->sceltaServizi($otto));
        $nove = $this->sceltaServizi([...$otto, ['nome' => 'Analisi 9']]);
        self::assertStringContainsString('id="svCerca"', $nove);
        self::assertStringContainsString('Cerca un\'analisi', $nove);
        self::assertMatchesRegularExpression('/<div class="mb-2 sv-cerca" hidden>/', $nove, 'senza JS la casella non si vede e l\'elenco è intero');
    }

    public function testIlNumeroDeiCampioniDiceQuantiNePortiInLaboratorio(): void
    {
        $html = $this->sceltaServizi([['nome' => 'Analisi XRF']], 1);

        self::assertStringContainsString('Quanti campioni porti in laboratorio.', $html);
        self::assertStringNotContainsString('Un numero.', $html);
    }
}
