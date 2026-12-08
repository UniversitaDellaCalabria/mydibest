<?php

declare(strict_types=1);

namespace Tests\Integration\Portale;

/**
 * La scheda della scuola con la firma in Titulus (regola «convenzione_fsl_definitivo» in azione «iter») e la regola dedicata al protocollo in entrata:
 * il pulsante «Invia al protocollo» protocolla solo in entrata, e la convenzione protocollata in entrata ha il suo riquadro con «Invia alla firma
 * del Direttore» (non quello del Direttore nel portale). Data di prova: 5 ottobre 2026.
 */
final class SchedaIterInEntrataTest extends PaginaScuoleFslBase
{
    protected function tabelle(): array
    {
        $titulus = [];
        foreach (['titulus_config', 'titulus_regole', 'titulus_cc', 'titulus_invii', 'titulus_voci_indice', 'titulus_repertori'] as $t) {
            $titulus[$t] = self::tabellaVera($t);
        }

        return parent::tabelle() + $titulus;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->esegui("INSERT INTO titulus_voci_indice (id, voce) VALUES (1, 'Iter Approva e Firma')");
        $this->db->esegui("INSERT INTO titulus_regole (nome, applica_a, tipo_documento, azione, voce_indice_id, uo, rpa_nome, rpa_matricola, cod_titolario)
            VALUES ('Definitivo', 'convenzione_fsl_definitivo', 'partenza', 'iter', 1, '2014', 'Rossi Mario', '12345', '3/14'),
                   ('Entrata', 'convenzione_fsl', 'arrivo', 'protocolla', NULL, '2014', 'Rossi Mario', '12345', '3/14')");
        $this->db->esegui("UPDATE scuole SET pec = 'galilei@pec.istruzione.it' WHERE codice = 'CSIS00001A'");
    }

    /** Le regole di Titulus non restano alle prove che vengono dopo (senza tabelle la scheda è quella senza firma in Titulus). */
    protected function tearDown(): void
    {
        foreach (['titulus_regole', 'titulus_voci_indice', 'titulus_invii', 'titulus_cc', 'titulus_repertori', 'titulus_config'] as $t) {
            $this->db->comando("DROP TABLE IF EXISTS `$t`");
        }
        parent::tearDown();
    }

    /** @param array<string, mixed> $campi */
    private function compilazione(string $stato, array $campi = []): int
    {
        $campi += ['token' => bin2hex(random_bytes(10)), 'scuola_codice' => 'CSIS00001A', 'email' => 'ref@galilei.it', 'stato_iter' => $stato, 'file_firmato' => 'x.pdf',
            'dati_json' => '{"scuola":{"denominazione":"Scuola di prova","dirigente":"Maria Dirigente"},"attivita":[]}', 'aggiornata_il' => '2026-10-01 10:00:00'];

        return $this->db->inserisci('INSERT INTO convenzioni_compilate (' . implode(',', array_keys($campi)) . ') VALUES (' . implode(',', array_fill(0, count($campi), '?')) . ')', array_values($campi));
    }

    private function scheda(): string
    {
        $r = $this->apri(['k' => 'CSIS00001A', 'anno' => 'tutti']);
        self::assertSame(200, $r->codice());

        return $r->corpo();
    }

    public function testCaricataIlPulsanteDiceCheSiProtocollaPrimaInEntrata(): void
    {
        $this->compilazione('caricata_scuola', ['firmata_il' => '2026-10-02 09:00:00']);

        $html = $this->scheda();

        self::assertStringContainsString('name="cv_titulus"', $html, 'il primo clic protocolla solo in entrata');
        self::assertStringNotContainsString('name="cv_iter"', $html, 'la firma del Direttore parte con il secondo clic');
        self::assertStringContainsString('Protocollare la convenzione in entrata in Titulus?', $html);
        self::assertStringContainsString('vanno due documenti nello stesso fascicolo', $html);
        self::assertStringNotContainsString('name="cv_prendi"', $html, 'con la firma in Titulus non si scrive il numero a mano');
    }

    public function testProtocollataInEntrataHaIlRiquadroPerLaFirmaInTitulus(): void
    {
        $id = $this->compilazione('in_carico', ['protocollo_ingresso' => '2026-UCALPRG-0000901', 'protocollo_ingresso_data' => '2026-10-03']);

        $html = $this->scheda();

        self::assertStringContainsString('id="cv' . $id . '"', $html);
        self::assertStringContainsString('Protocollata in entrata con il numero <strong>2026-UCALPRG-0000901</strong> del 03/10/2026', $html);
        self::assertStringContainsString('name="cv_iter" value="' . $id . '"', $html);
        self::assertStringContainsString('Invia alla firma del Direttore</button>', $html);
        self::assertStringContainsString('name="cv_rifiuta"', $html);
        self::assertStringNotContainsString('name="cv_invia_direttore"', $html, 'non si manda al Direttore nel portale');
        self::assertStringContainsString('Manda alla firma del Direttore', $html, 'l\'azione in testata');
        self::assertStringNotContainsString('onclick=', $html);
    }

    public function testPassataAlDirettoreDopoUnRifiutoDiTitulusRestaIlRiquadroDelDirettore(): void
    {
        $this->compilazione('in_carico', ['protocollo_ingresso' => '2026-UCALPRG-0000901', 'iter_riserva' => 'voce non valida']);

        $html = $this->scheda();

        self::assertStringContainsString('name="cv_invia_direttore"', $html);
        self::assertStringNotContainsString('Invia alla firma del Direttore</button>', $html);
    }
}
