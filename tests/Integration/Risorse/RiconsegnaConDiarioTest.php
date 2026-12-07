<?php

declare(strict_types=1);

namespace Tests\Integration\Risorse;

use App\Risorse\DiarioBordoRepository;
use App\Risorse\ServizioDiarioBordo;

/**
 * Passo D2: la riconsegna insieme al diario. Con il diario E il ritiro accesi e un viaggio ancora senza tratte, il modulo «Riconsegna» chiede anche la tratta
 * (partenza, arrivo, km iniziali proposti dagli ultimi noti, litri e note; km finali = quelli della riconsegna) e salva tratta e riconsegna insieme o niente; le
 * regole della tratta sono quelle di ServizioDiarioBordo::leggiTratta. Con tratte già scritte, o con il diario spento, la riconsegna resta quella di prima (solo km).
 * Sopra MezzoPaginaBase: il Doblò «dal… al…» con il ritiro acceso (qui anche il diario), «oggi» = sabato 05/12/2026, ore 09:00. Ugo (4) prenota.
 */
final class RiconsegnaConDiarioTest extends MezzoPaginaBase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->db->esegui('UPDATE risorse SET diario_attivo = 1 WHERE id = ?', [$this->doblo]);
        // un viaggio di prima, riconsegnato a 1000 km: sono gli ultimi km noti del Doblò
        $this->inserisci(6, '2026-12-01 09:00:00', '2026-12-01 18:00:00', 'RS-PRIMA', 'confermata', '2026-12-01 09:00:00', '2026-12-01 17:00:00', 1000);
    }

    /** Il viaggio di Ugo dal 04 alle 08:30 di oggi, già finito e mai ritirato. */
    private function viaggio(string $codice = 'RS-D2'): string
    {
        return $this->inserisci(4, '2026-12-04 08:00:00', '2026-12-05 08:30:00', $codice);
    }

    /** @return array<string, string> il modulo della riconsegna con la tratta */
    private function modulo(string $km, array $extra = []): array
    {
        return $extra + ['azione' => 'riconsegna', 'km' => $km, 't_partenza_luogo' => 'Rende', 't_arrivo_luogo' => 'Lamezia Terme', 't_km_iniziali' => '1000', 't_litri' => '5,5', 't_note' => 'Convegno'];
    }

    /** @return list<array<string, mixed>> */
    private function tratte(string $codice): array
    {
        return $this->c->get(DiarioBordoRepository::class)->tratte((int) $this->prenotazioneDi($codice)['id']);
    }

    public function testSenzaTratteIlModuloChiedeLaTrattaConIKmProposti(): void
    {
        $c = $this->viaggio();
        $scheda = $this->pagina(4, $c)->corpo();

        self::assertTrue($this->mezzo()->chiedeTratta($this->mezzo()->perCodice($c) ?? []));
        self::assertStringContainsString('Riconsegna e compila il diario', $scheda);
        self::assertStringNotContainsString('Ho riconsegnato il mezzo', $scheda);
        foreach (['id="mz-pl"', 'id="mz-al"', 'id="mz-li"', 'id="mz-note"'] as $campo) {
            self::assertStringContainsString($campo, $scheda);
        }
        self::assertMatchesRegularExpression('/id="mz-ki" name="t_km_iniziali"[^>]*value="1000"/', $scheda, 'i km iniziali sono gli ultimi noti del mezzo');
    }

    public function testLaRiconsegnaSenzaTratteScriveTrattaERiconsegnaInsieme(): void
    {
        $c = $this->viaggio();
        $r = $this->pagina(4, $c, 'POST', $this->modulo('1080'));

        self::assertSame(303, $r->codice());
        self::assertSame('prenotazione_mezzo.php?c=RS-D2', $r->intestazione('Location'));
        $p = $this->prenotazioneDi($c);
        self::assertSame('2026-12-05 09:00:00', $p['riconsegnata_il']);
        self::assertSame(1080, (int) $p['km_riconsegna']);
        $tratte = $this->tratte($c);
        self::assertCount(1, $tratte);
        $t = $tratte[0];
        self::assertSame(['2026-12-05', 'Ugo Estraneo', 'Rende', 'Lamezia Terme', 1000, 1080, 'Convegno', 4],
            [(string) $t['data'], (string) $t['conducente'], (string) $t['partenza_luogo'], (string) $t['arrivo_luogo'], (int) $t['km_iniziali'], (int) $t['km_finali'], (string) $t['note'], (int) $t['inserita_da_id']]);
        self::assertSame(5.5, (float) $t['litri']);
        $testata = $this->c->get(ServizioDiarioBordo::class)->diarioDi((int) $p['id']);
        self::assertSame(80, (int) ($testata['km_percorsi'] ?? 0), 'la testata somma la tratta');

        $dopo = $this->pagina(4, $c)->corpo();
        self::assertStringNotContainsString('Riconsegna e compila il diario', $dopo, 'riconsegnato: il modulo non c\'è più');
        self::assertStringContainsString('Lamezia Terme', $dopo, 'la tratta è nel diario');
        self::assertSame([], $this->c->get(DiarioBordoRepository::class)->senzaDiario(4, 'ugo@x.it'), 'il viaggio conta come compilato: niente blocco');
    }

    public function testUnaTrattaSbagliataNonScriveNiente(): void
    {
        $c = $this->viaggio();

        // km finali sotto gli iniziali: blocca, e la scheda si riapre con quello che era scritto
        $r = $this->pagina(4, $c, 'POST', $this->modulo('900'));
        self::assertSame(422, $r->codice());
        self::assertStringContainsString('non possono essere inferiori ai km iniziali', $r->corpo());
        self::assertStringContainsString('value="Lamezia Terme"', $r->corpo());
        self::assertStringContainsString('value="900"', $r->corpo());

        // senza i luoghi (anche un POST fatto a mano con i soli km)
        self::assertSame(['Scrivi il luogo di partenza e quello di arrivo.', null], $this->mezzo()->riconsegna($this->utente(4), $c, '1080'));
        self::assertSame('Scrivi il luogo di partenza e quello di arrivo.', $this->mezzo()->riconsegna($this->utente(4), $c, '1080', $this->modulo('1080', ['t_arrivo_luogo' => ' ']))[0]);
        // litri non numerici
        self::assertStringContainsString('I litri si scrivono come numero', (string) $this->mezzo()->riconsegna($this->utente(4), $c, '1080', $this->modulo('1080', ['t_litri' => 'pieno']))[0]);

        $p = $this->prenotazioneDi($c);
        self::assertNull($p['riconsegnata_il'], 'niente riconsegna');
        self::assertNull($p['km_riconsegna']);
        self::assertSame([], $this->tratte($c), 'niente tratta');
        self::assertNull($this->c->get(ServizioDiarioBordo::class)->diarioDi((int) $p['id']), 'nemmeno la testata');
    }

    public function testKmInizialiSottoGliUltimiNotiAvvisanoUnaVolta(): void
    {
        $c = $this->viaggio();
        [$errore, $avviso] = $this->mezzo()->riconsegna($this->utente(4), $c, '980', $this->modulo('980', ['t_km_iniziali' => '900']));

        self::assertNull($errore);
        self::assertSame(1, substr_count((string) $avviso, 'inferiori agli ultimi km noti'), 'un avviso solo, quello della tratta');
        self::assertSame(980, (int) $this->prenotazioneDi($c)['km_riconsegna'], 'si salva lo stesso');
        self::assertCount(1, $this->tratte($c));
    }

    public function testConTratteGiaScritteLaRiconsegnaEQuellaDiPrima(): void
    {
        $c = $this->viaggio();
        $p = $this->prenotazioneDi($c) + ['pagina_id' => self::AREA1];
        $this->c->get(ServizioDiarioBordo::class)->aggiungiTratta($p, $this->utente(4), ['t_data' => '2026-12-04', 't_conducente' => 'Ugo Estraneo', 't_partenza_luogo' => 'Rende',
            't_arrivo_luogo' => 'Cosenza', 't_km_iniziali' => '1000', 't_km_finali' => '1040']);

        $scheda = $this->pagina(4, $c)->corpo();
        self::assertFalse($this->mezzo()->chiedeTratta($this->mezzo()->perCodice($c) ?? []));
        self::assertStringContainsString('Ho riconsegnato il mezzo', $scheda);
        self::assertStringNotContainsString('Riconsegna e compila il diario', $scheda);
        self::assertStringNotContainsString('id="mz-pl"', $scheda);
        self::assertMatchesRegularExpression('/id="mz-km" name="km"[^>]*value="1040"/', $scheda, 'proposti i km finali dell\'ultima tratta');

        self::assertSame([null, null], $this->mezzo()->riconsegna($this->utente(4), $c, '1040'));
        self::assertCount(1, $this->tratte($c), 'nessuna tratta in più');
    }

    /** D3 punto 0: «Chi guidava» è proposto con chi HA PRENOTATO; se riconsegna il gestore la tratta non porta il suo nome; vuoto = chi ha prenotato; si può cambiare. */
    public function testChiGuidavaEChiHaPrenotatoAncheSeRiconsegnaIlGestore(): void
    {
        $this->db->esegui("INSERT INTO personale_ateneo (id, nome, cognome, email, attivo, gruppo) VALUES ('p-dario', 'Dario', 'Docente', 'dario@x.it', 1, 'docenti')");
        $c = $this->viaggio();

        $scheda = $this->pagina(2, $c)->corpo();   // Gino gestisce l'area del Doblò
        self::assertMatchesRegularExpression('/id="mz-cond" name="t_conducente"[^>]*value="Ugo Estraneo"/', $scheda, 'proposto chi ha prenotato, non chi apre la scheda');
        self::assertStringContainsString('<datalist id="mz-dl-conducenti"><option value="Docente Dario">', $scheda, 'gli stessi nominativi del diario');
        self::assertStringContainsString('list="mz-dl-conducenti"', $scheda);

        $r = $this->pagina(2, $c, 'POST', $this->modulo('1080', ['t_conducente' => '']));
        self::assertSame(303, $r->codice());
        $t = $this->tratte($c)[0];
        self::assertSame('Ugo Estraneo', (string) $t['conducente'], 'vuoto = chi ha prenotato, non il gestore che riconsegna');
        self::assertSame(2, (int) $t['inserita_da_id'], 'chi l\'ha scritta resta il gestore');

        $c2 = $this->inserisci(4, '2026-12-04 09:00:00', '2026-12-04 10:00:00', 'RS-D2B');
        self::assertNull($this->mezzo()->riconsegna($this->utente(2), $c2, '1120', $this->modulo('1120', ['t_conducente' => 'Docente Dario', 't_km_iniziali' => '1080']))[0]);
        self::assertSame('Docente Dario', (string) $this->tratte($c2)[0]['conducente'], 'chi guidava davvero, scritto nel campo');
    }

    public function testConIlDiarioSpentoLaRiconsegnaChiedeSoloIKm(): void
    {
        $this->db->esegui('UPDATE risorse SET diario_attivo = 0 WHERE id = ?', [$this->doblo]);
        $c = $this->viaggio();

        self::assertFalse($this->mezzo()->chiedeTratta($this->mezzo()->perCodice($c) ?? []));
        self::assertStringContainsString('Ho riconsegnato il mezzo', $this->pagina(4, $c)->corpo());
        self::assertSame([null, null], $this->mezzo()->riconsegna($this->utente(4), $c, '1050'));
        self::assertSame([], $this->tratte($c));
    }
}
