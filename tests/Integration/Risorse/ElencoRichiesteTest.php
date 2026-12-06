<?php

declare(strict_types=1);

namespace Tests\Integration\Risorse;

use App\Risorse\ElencoRichieste;

/**
 * Prove del passo R4b: l'elenco «Richieste ai laboratori» del pannello e il file da scaricare. Area 1 (Laboratori): il Microscopio e il Laser lavorano
 * su richiesta, ognuno con un suo campo personalizzato; l'Aula magna (area 2) ha anche lei una richiesta, che nell'area 1 non deve comparire MAI.
 * «Oggi» = 05/12/2026.
 */
final class ElencoRichiesteTest extends RichiesteBase
{
    private ElencoRichieste $elenco;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->esegui("UPDATE risorse SET modalita = 'richiesta' WHERE id IN (?, ?)", [$this->ris['Laser'], $this->ris['Aula magna']]);
        $campo = static fn (string $etichetta, string $tipo = 'text'): array => ['etichetta' => $etichetta, 'tipo' => $tipo, 'opzioni' => '', 'obbligatorio' => false, 'aiuto' => ''];
        $this->db->esegui('UPDATE risorse SET campi_json = ? WHERE id = ?', [json_encode([$campo('Tipo di analisi'), $campo('Leggi prima', 'info')], JSON_UNESCAPED_UNICODE), $this->ris['Microscopio']]);
        $this->db->esegui('UPDATE risorse SET campi_json = ? WHERE id = ?', [json_encode([$campo('Matrice')], JSON_UNESCAPED_UNICODE), $this->ris['Laser']]);
        $this->db->esegui('UPDATE risorse SET campi_json = ? WHERE id = ?', [json_encode([$campo('Segreto dell\'altra area')], JSON_UNESCAPED_UNICODE), $this->ris['Aula magna']]);

        $this->richiesta('Microscopio', 'RQ-AAAA0001', 'Acque di falda', 'inviata', '2026-11-20 10:00:00', null, ['Tipo di analisi' => 'XRD']);
        $this->richiesta('Microscopio', 'RQ-AAAA0002', 'Suoli agricoli', 'presa_in_carico', '2026-11-25 10:00:00', '2026-12-01', ['Tipo di analisi' => 'SEM', 'Campo tolto dopo' => 'sì']);
        $this->richiesta('Laser', 'RQ-AAAA0003', 'Polveri sottili', 'pronta', '2026-12-02 10:00:00', '2026-12-04', ['Matrice' => 'aria']);
        $this->richiesta('Aula magna', 'RQ-ZZZZ9999', 'Dell\'altra area', 'inviata', '2026-12-03 10:00:00', null, ['Segreto dell\'altra area' => 'riservato']);

        $this->elenco = $this->c->get(ElencoRichieste::class);
    }

    /** @param array<string, string> $risposte etichetta => valore */
    private function richiesta(string $risorsa, string $codice, string $titolo, string $stato, string $creata, ?string $consegna, array $risposte): void
    {
        $valori = [];
        foreach ($risposte as $etichetta => $valore) {
            $valori[] = ['etichetta' => $etichetta, 'tipo' => 'text', 'valore' => $valore];
        }
        $this->db->esegui(
            "INSERT INTO richieste_risorse (risorsa_id, utente_id, nome, cognome, email, codice, titolo, numero_campioni, valori_json, stato, consegna_stimata, preso_da, creata_il, aggiornata_il, chiusa_il)
             VALUES (?, ?, 'Maria', 'Richiedente', 'maria@x.it', ?, ?, 5, ?, ?, ?, ?, ?, ?, ?)",
            [$this->ris[$risorsa], self::MARIA, $codice, $titolo, json_encode($valori, JSON_UNESCAPED_UNICODE), $stato, $consegna, $stato === 'inviata' ? '' : 'Rita Referente', $creata, $creata, $stato === 'pronta' ? '2026-12-04 17:00:00' : null]
        );
    }

    /** @return list<string> i codici di quello che passa i filtri, nell'ordine dell'elenco */
    private function codici(array $get = []): array
    {
        return array_column($this->elenco->righe(self::AREA1, $this->elenco->filtri(self::AREA1, $get)), 'codice');
    }

    public function testISoliLaboratoriARichiestaDellAreaCompaiono(): void
    {
        $nomi = array_column($this->elenco->laboratori(self::AREA1), 'nome');
        sort($nomi);
        self::assertSame(['Laser', 'Microscopio'], $nomi);
        self::assertSame(['Aula magna'], array_column($this->elenco->laboratori(self::AREA2), 'nome'));
        $this->db->esegui("UPDATE risorse SET modalita = 'orario' WHERE pagina_id = 1");
        self::assertSame([], $this->elenco->laboratori(self::AREA1), 'nessun laboratorio a richiesta: la scheda «Richieste» non compare');
    }

    public function testSenzaFiltriCeTuttoLAreaEMaiQuellaDiUnAltra(): void
    {
        self::assertSame(['RQ-AAAA0003', 'RQ-AAAA0002', 'RQ-AAAA0001'], $this->codici(), 'le più recenti prima; la richiesta dell\'Aula magna (area 2) non c\'è');
    }

    public function testFiltroPerStato(): void
    {
        self::assertSame(['RQ-AAAA0002'], $this->codici(['stato' => 'presa_in_carico']));
        self::assertSame(['RQ-AAAA0003', 'RQ-AAAA0002', 'RQ-AAAA0001'], $this->codici(['stato' => 'inventato']), 'uno stato che non esiste = nessun filtro');
    }

    public function testFiltroPerLaboratorioEUnLaboratorioDiUnAltraAreaNonVale(): void
    {
        self::assertSame(['RQ-AAAA0003'], $this->codici(['risorsa' => (string) $this->ris['Laser']]));
        self::assertSame(['RQ-AAAA0002', 'RQ-AAAA0001'], $this->codici(['risorsa' => (string) $this->ris['Microscopio']]));
        self::assertSame(['RQ-AAAA0003', 'RQ-AAAA0002', 'RQ-AAAA0001'], $this->codici(['risorsa' => (string) $this->ris['Aula magna']]), 'l\'Aula magna è di un\'altra area: il filtro cade e non trapela nulla');
        self::assertSame(0, $this->elenco->filtri(self::AREA1, ['risorsa' => (string) $this->ris['Aula magna']])['risorsa']);
    }

    public function testFiltroPerPeriodoDiInvio(): void
    {
        self::assertSame(['RQ-AAAA0003'], $this->codici(['dal' => '2026-12-01']));
        self::assertSame(['RQ-AAAA0002', 'RQ-AAAA0001'], $this->codici(['al' => '2026-11-25']), 'il giorno finale è compreso fino a mezzanotte');
        self::assertSame(['RQ-AAAA0002'], $this->codici(['dal' => '2026-11-21', 'al' => '2026-11-30']));
        self::assertSame(['RQ-AAAA0003', 'RQ-AAAA0002', 'RQ-AAAA0001'], $this->codici(['dal' => '31/12/2026', 'al' => '2026-02-30']), 'date che non esistono: ignorate');
    }

    public function testFiltroPerTestoSuTitoloRichiedenteEmailECodiceSenzaCaratteriJolly(): void
    {
        self::assertSame(['RQ-AAAA0002'], $this->codici(['q' => 'suoli']));
        self::assertSame(['RQ-AAAA0003', 'RQ-AAAA0002', 'RQ-AAAA0001'], $this->codici(['q' => 'maria richiedente']));
        self::assertSame(['RQ-AAAA0001'], $this->codici(['q' => 'AAAA0001']));
        self::assertSame(['RQ-AAAA0003', 'RQ-AAAA0002', 'RQ-AAAA0001'], $this->codici(['q' => 'maria@x.it']));
        self::assertSame([], $this->codici(['q' => '%']), 'il segno % cerca un «%» vero, non tutto');
        self::assertSame([], $this->codici(['q' => 'altra area']), 'nemmeno cercando un titolo dell\'altra area');
        self::assertSame(80, mb_strlen($this->elenco->filtri(self::AREA1, ['q' => str_repeat('a', 200)])['q']));
    }

    public function testIlFileHaUnaColonnaPerOgniCampoPersonalizzatoESoloDiQuestArea(): void
    {
        $csv = $this->elenco->tabella(self::AREA1, $this->elenco->filtri(self::AREA1, []), 'Laboratori')->csv();
        $righe = array_map(static fn (string $r): array => str_getcsv($r, ';', '"', '\\'), array_values(array_filter(explode("\n", ltrim($csv, "\xEF\xBB\xBF")), static fn (string $r): bool => trim($r) !== '')));

        self::assertSame(
            ['Codice', 'Inviata il', 'Richiedente', 'Email', 'Laboratorio', 'Titolo', 'Campioni', 'Servizi', 'Stato', 'Consegna stimata', 'Presa in carico da', 'Chiusa il', 'Matrice', 'Tipo di analisi', 'Campo tolto dopo'],
            $righe[0],
            'una colonna per campo (quelli di oggi nell\'ordine dei laboratori, poi quelli rimasti solo nelle risposte); «Leggi prima» è un testo informativo, non un dato'
        );
        self::assertCount(4, $righe, 'intestazione + 3 richieste');
        self::assertSame(['RQ-AAAA0003', '02/12/2026', 'Maria Richiedente', 'maria@x.it', 'Laser', 'Polveri sottili', '5', '', 'Pronta', '04/12/2026', 'Rita Referente', '04/12/2026', 'aria', '', ''], $righe[1]);
        self::assertSame(['RQ-AAAA0002', '25/11/2026', 'Maria Richiedente', 'maria@x.it', 'Microscopio', 'Suoli agricoli', '5', '', 'Presa in carico', '01/12/2026', 'Rita Referente', '', '', 'SEM', 'sì'], $righe[2]);
        self::assertSame('XRD', $righe[3][13]);
        self::assertStringNotContainsString('ZZZZ9999', $csv);
        self::assertStringNotContainsString('altra area', mb_strtolower($csv));
        self::assertStringNotContainsString('riservato', $csv);
        self::assertStringNotContainsString('Leggi prima', $csv);
    }

    public function testIServiziSceltiSiVedonoNelFileENelleRighePerLoSchermo(): void
    {
        $servizi = $this->c->get(\App\Risorse\ServizioServiziRisorsa::class);
        $id = (int) $this->db->valore("SELECT id FROM richieste_risorse WHERE codice = 'RQ-AAAA0002'");
        $servizi->salvaPerRichiesta($id, [['servizio_id' => null, 'nome' => 'Analisi XRF', 'quantita' => 3, 'giorni' => 5], ['servizio_id' => null, 'nome' => 'Diffrazione', 'quantita' => 1, 'giorni' => null]]);

        $righe = array_map(static fn (string $r): array => str_getcsv($r, ';', '"', '\\'), array_values(array_filter(explode("
", ltrim($this->elenco->tabella(self::AREA1, $this->elenco->filtri(self::AREA1, []), 'Laboratori')->csv(), "ï»¿")), static fn (string $r): bool => trim($r) !== '')));
        $colonna = array_search('Servizi', $righe[0], true);
        self::assertSame(7, $colonna);
        self::assertSame('', $righe[1][7], 'chi non ha scelto servizi ha la cella vuota');
        self::assertSame('Analisi XRF ×3; Diffrazione ×1', $righe[2][7]);

        $voci = $this->elenco->voci($this->elenco->righe(self::AREA1, $this->elenco->filtri(self::AREA1, [])), '../richiesta_risorsa.php?c=', '2026-12-05');
        self::assertSame('Analisi XRF ×3; Diffrazione ×1', array_column($voci, null, 'codice')['RQ-AAAA0002']['servizi']);
        self::assertSame('', array_column($voci, null, 'codice')['RQ-AAAA0001']['servizi']);
    }

    public function testFiltrandoUnLaboratorioNelFileRestanoSoloISuoiCampi(): void
    {
        $csv = $this->elenco->tabella(self::AREA1, $this->elenco->filtri(self::AREA1, ['risorsa' => (string) $this->ris['Laser']]), 'Laboratori')->csv();

        self::assertStringContainsString('Matrice', $csv);
        self::assertStringNotContainsString('Tipo di analisi', $csv, 'il campo del Microscopio non serve in un file del solo Laser');
        self::assertStringContainsString('RQ-AAAA0003', $csv);
        self::assertStringNotContainsString('RQ-AAAA0001', $csv);
    }

    public function testUnLaboratorioSenzaCampiDaSoloLeColonneFisse(): void
    {
        $this->db->esegui("UPDATE risorse SET campi_json = NULL WHERE pagina_id = 1");
        $this->db->esegui("UPDATE richieste_risorse SET valori_json = NULL");

        $righe = array_map(static fn (string $r): array => str_getcsv($r, ';', '"', '\\'), array_values(array_filter(explode("\n", ltrim($this->elenco->tabella(self::AREA1, $this->elenco->filtri(self::AREA1, []), 'Laboratori')->csv(), "\xEF\xBB\xBF")), static fn (string $r): bool => trim($r) !== '')));

        self::assertCount(12, $righe[0]);
        self::assertSame('Chiusa il', $righe[0][11]);
    }

    public function testLeRighePerLoSchermoHannoLinkDateEIlRitardo(): void
    {
        $voci = $this->elenco->voci($this->elenco->righe(self::AREA1, $this->elenco->filtri(self::AREA1, [])), '../richiesta_risorsa.php?c=', '2026-12-05');
        $perCodice = array_column($voci, null, 'codice');

        self::assertSame('../richiesta_risorsa.php?c=RQ-AAAA0002', $perCodice['RQ-AAAA0002']['url']);
        self::assertSame('25/11/2026', $perCodice['RQ-AAAA0002']['inviata']);
        self::assertSame('Presa in carico', $perCodice['RQ-AAAA0002']['stato']);
        self::assertSame(1, $perCodice['RQ-AAAA0002']['ritardo'], 'consegna stimata passata e non ancora pronta');
        self::assertSame(0, $perCodice['RQ-AAAA0003']['ritardo'], 'pronta: niente ritardo');
        self::assertSame(0, $perCodice['RQ-AAAA0001']['ritardo'], 'senza consegna stimata: niente ritardo');
        self::assertSame([['domanda' => 'Tipo di analisi', 'risposta' => 'SEM'], ['domanda' => 'Campo tolto dopo', 'risposta' => 'sì']], $perCodice['RQ-AAAA0002']['risposte']);
    }

    public function testOgniRigaHaIlPulsanteMessaggiColNumeroDeiMessaggiSenzaLeRigheAutomatiche(): void
    {
        $id = fn (string $codice): int => (int) $this->db->valore('SELECT id FROM richieste_risorse WHERE codice = ?', [$codice]);
        $messaggio = fn (string $codice, string $ruolo, string $testo) => $this->db->esegui(
            "INSERT INTO richieste_risorse_messaggi (richiesta_id, utente_id, autore, ruolo, testo, stato_nuovo, allegato_nome, allegato_file, creato_il) VALUES (?, NULL, 'X', ?, ?, NULL, '', '', '2026-12-04 10:00:00')",
            [$id($codice), $ruolo, $testo]
        );
        $messaggio('RQ-AAAA0002', 'sistema', 'Presa in carico da Rita Referente.');
        $messaggio('RQ-AAAA0002', 'richiedente', 'Quando posso portare i campioni?');
        $messaggio('RQ-AAAA0002', 'referente', 'Lunedì mattina.');
        $messaggio('RQ-AAAA0001', 'sistema', 'Richiesta inviata.');

        $voci = $this->elenco->voci($this->elenco->righe(self::AREA1, $this->elenco->filtri(self::AREA1, [])), '../richiesta_risorsa.php?c=', '2026-12-05');
        $perCodice = array_column($voci, null, 'codice');
        self::assertSame(2, $perCodice['RQ-AAAA0002']['messaggi'], 'contano i messaggi, non le righe automatiche');
        self::assertSame(0, $perCodice['RQ-AAAA0001']['messaggi']);
        self::assertSame(0, $perCodice['RQ-AAAA0003']['messaggi']);
        self::assertSame([$id('RQ-AAAA0002') => 2], $this->c->get(\App\Risorse\RichiestaRisorsaRepository::class)->quantiMessaggi([$id('RQ-AAAA0001'), $id('RQ-AAAA0002'), 0]));
        self::assertSame([], $this->c->get(\App\Risorse\RichiestaRisorsaRepository::class)->quantiMessaggi([]), 'un elenco vuoto non interroga niente');

        $html = \App\Http\Vista::rendi('pannello/richieste_laboratori', ['pid' => self::AREA1, 'filtri' => $this->elenco->filtri(self::AREA1, []), 'stati' => [], 'laboratori' => [], 'filtrato' => 0,
            'scaricaHtml' => '', 'totale' => count($voci), 'voci' => $voci]);
        self::assertMatchesRegularExpression('~href="\.\./richiesta_risorsa\.php\?c=RQ-AAAA0002#messaggi"><i class="fa fa-comments me-md-1" aria-hidden="true"></i><span class="d-none d-md-inline">Messaggi</span><span class="visually-hidden d-md-none">Messaggi</span> <span class="badge text-bg-primary">2</span>~', $html,
            'il pulsante porta alla scheda, già sui messaggi, con il numero');
        self::assertMatchesRegularExpression('~href="\.\./richiesta_risorsa\.php\?c=RQ-AAAA0001#messaggi"><i class="fa fa-comments me-md-1" aria-hidden="true"></i><span class="d-none d-md-inline">Messaggi</span><span class="visually-hidden d-md-none">Messaggi</span><span class="visually-hidden">~', $html, 'senza messaggi niente numero');
        self::assertStringContainsString('href="../richiesta_risorsa.php?c=RQ-AAAA0001"><i class="fa fa-folder-open me-1" aria-hidden="true"></i>Apri', $html, 'accanto ad «Apri»');
    }
}
