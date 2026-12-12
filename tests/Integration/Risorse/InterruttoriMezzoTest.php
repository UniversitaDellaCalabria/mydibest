<?php

declare(strict_types=1);

namespace Tests\Integration\Risorse;

use App\Core\Schema\Definizioni;
use App\Risorse\PromemoriaPrenotazioni;
use App\Risorse\ServizioCampiRisorsa;
use App\Risorse\ServizioDiarioBordo;
use App\Risorse\ServizioMezzo;

/**
 * Passo D1 (v170): i due interruttori del mezzo, indipendenti. «Ritiro e riconsegna» (risorse.ritiro_riconsegna): spento, niente ritiro né riconsegna (servizio,
 * pulsanti della scheda, anche con un POST a mano), la prenotazione non è mai «da riconsegnare» e il cron non manda l'email; la scheda mostra solo diario e messaggi.
 * «Diario di bordo» acceso = obbligatorio: il blocco delle nuove prenotazioni vale anche con la vecchia colonna diario_blocca a 0. Gli interruttori si salvano dal
 * pannello (ServizioDiarioBordo::salvaConfigurazione) senza toccare diario_blocca; un mezzo nuovo nasce con entrambi accesi; la migrazione accende il ritiro ai
 * mezzi «dal… al…» di prima. Riporti di D2: il blocco vale su tutti i mezzi con il diario; un mezzo a orario con il ritiro rimanda alla scheda del viaggio.
 * Sopra MezzoPaginaBase: il Doblò «dal… al…» con il ritiro acceso, «oggi» = sabato 05/12/2026, ore 09:00.
 */
final class InterruttoriMezzoTest extends MezzoPaginaBase
{
    private function interruttori(bool $diario, bool $ritiro): void
    {
        $this->db->esegui('UPDATE risorse SET diario_attivo = ?, ritiro_riconsegna = ? WHERE id = ?', [$diario ? 1 : 0, $ritiro ? 1 : 0, $this->doblo]);
    }

    /** @return array{0: int, 1: int, 2: int} diario_attivo, ritiro_riconsegna, diario_blocca del Doblò */
    private function letti(): array
    {
        $r = $this->db->riga('SELECT diario_attivo, ritiro_riconsegna, diario_blocca FROM risorse WHERE id = ?', [$this->doblo]) ?? [];

        return [(int) $r['diario_attivo'], (int) $r['ritiro_riconsegna'], (int) $r['diario_blocca']];
    }

    // ───────────────────────────── Ritiro e riconsegna ─────────────────────────────

    public function testConIlRitiroSpentoNonSiRitiraNeSiRiconsegna(): void
    {
        $this->interruttori(true, false);
        $c = $this->inserisci(4, '2026-12-05 08:30:00', '2026-12-06 18:00:00', 'RS-SPENTO');

        self::assertFalse($this->mezzo()->haRitiro($this->mezzo()->perCodice($c) ?? []));
        self::assertSame('Per questo mezzo non si segnano ritiro e riconsegna.', $this->mezzo()->ritira($this->utente(4), $c));
        self::assertSame(['Per questo mezzo non si segnano ritiro e riconsegna.', null], $this->mezzo()->riconsegna($this->utente(4), $c, '1200'));
        self::assertNull($this->prenotazioneDi($c)['ritirata_il']);
        self::assertNull($this->prenotazioneDi($c)['riconsegnata_il']);
    }

    public function testConIlRitiroSpentoLaSchedaMostraSoloDiarioEMessaggi(): void
    {
        $c = $this->inserisci(4, '2026-12-05 08:30:00', '2026-12-06 18:00:00', 'RS-SCHEDA');
        $acceso = $this->pagina(4, $c)->corpo();
        self::assertStringContainsString('Ho ritirato il mezzo', $acceso, 'con il ritiro acceso il pulsante c\'è');

        $this->interruttori(true, false);
        $spento = $this->pagina(4, $c);

        self::assertSame(200, $spento->codice());
        foreach (['Ho ritirato il mezzo', 'Ho riconsegnato il mezzo', 'Da ritirare', 'Il ritiro si segna da 1 ora'] as $testo) {
            self::assertStringNotContainsString($testo, $spento->corpo());
        }
        self::assertStringContainsString('id="tratte"', $spento->corpo(), 'il diario resta');
        self::assertStringContainsString('id="messaggi"', $spento->corpo(), 'e i messaggi');

        $post = $this->pagina(4, $c, 'POST', ['azione' => 'ritira']);
        self::assertNull($this->prenotazioneDi($c)['ritirata_il'], 'nemmeno con un POST a mano');
        self::assertNotSame(500, $post->codice());
    }

    public function testConEntrambiSpentiIlMezzoAPeriodoHaAncoraLaSuaScheda(): void
    {
        $this->interruttori(false, false);
        $c = $this->inserisci(4, '2026-12-05 08:30:00', '2026-12-06 18:00:00', 'RS-NULLA');

        $r = $this->pagina(4, $c);
        self::assertSame(200, $r->codice(), 'un mezzo «dal… al…» ha sempre la scheda del viaggio');
        self::assertStringNotContainsString('Ho ritirato il mezzo', $r->corpo());
        self::assertStringNotContainsString('id="tratte"', $r->corpo());
    }

    public function testUnMezzoAOrarioConIlRitiroAccesoSiRitira(): void
    {
        $this->db->esegui("UPDATE risorse SET modalita = 'orario' WHERE id = ?", [$this->doblo]);
        $this->interruttori(false, true);
        $c = $this->inserisci(4, '2026-12-05 08:30:00', '2026-12-05 12:00:00', 'RS-ORARIO');

        self::assertNotNull($this->mezzo()->perCodice($c), 'il ritiro acceso basta per avere la scheda del viaggio');
        self::assertNull($this->mezzo()->ritira($this->utente(4), $c));
        self::assertSame('2026-12-05 09:00:00', $this->prenotazioneDi($c)['ritirata_il']);
    }

    private function scaduta(string $codice): void
    {
        $this->db->esegui(
            "INSERT INTO prenotazioni_risorse (risorsa_id, utente_id, nome, cognome, email, inizio, fine, motivo, stato, codice) VALUES (?, 4, 'Ugo', 'Estraneo', 'ugo@x.it', NOW() - INTERVAL 2 DAY, NOW() - INTERVAL 5 HOUR, 'm', 'confermata', ?)",
            [$this->doblo, $codice]
        );
    }

    public function testConIlRitiroSpentoNienteDaRiconsegnareNeEmail(): void
    {
        $this->scaduta('RS-SCAD');
        $this->interruttori(false, false);
        $cron = $this->c->get(PromemoriaPrenotazioni::class);

        self::assertSame([], $this->repo()->daRiconsegnare());
        self::assertSame([], $this->repo()->daRiconsegnare(4));
        $cron->inviaPromemoria();
        self::assertSame([], array_filter($this->mailer->inviate, static fn (array $m): bool => str_contains($m['oggetto'], 'Hai riconsegnato il mezzo')), 'nessuna email di riconsegna');
        self::assertSame([], array_column(array_filter($this->repo()->prenotazioniDellUtente(self::AREA1, 4), static fn (array $p): bool => $p['codice'] === 'RS-SCAD'), 'codice'), 'e non resta tra le prossime prenotazioni');

        $this->interruttori(false, true);
        self::assertSame(['RS-SCAD'], array_column($this->repo()->daRiconsegnare(4), 'codice'), 'acceso: è da riconsegnare');
        self::assertSame('1', $this->repo()->prenotazioniDellUtente(self::AREA1, 4)[0]['risorsa_ritiro'] ?? null);
        $cron->inviaPromemoria();
        self::assertCount(1, array_filter($this->mailer->inviate, static fn (array $m): bool => str_contains($m['oggetto'], 'Hai riconsegnato il mezzo')));
    }

    /** Un giorno futuro calcolato da oggi (le date fisse diventano passate e si sovrappongono ai viaggi «scaduti» creati da NOW()). */
    private static function giorno(int $traGiorni, string $ora): string
    {
        return date('Y-m-d', strtotime('+' . $traGiorni . ' days')) . ' ' . $ora;
    }

    // ───────────────────────────── Diario obbligatorio ─────────────────────────────

    public function testConIlDiarioAccesoIlBloccoValeAncheSeDiarioBloccaEZero(): void
    {
        $this->db->esegui('UPDATE risorse SET diario_attivo = 1, diario_blocca = 0 WHERE id = ?', [$this->doblo]);
        $this->scaduta('RS-SENZADIARIO');   // un viaggio finito senza tratte

        $esito = $this->prenota(4, self::giorno(20, '09:00'), self::giorno(21, '18:00'));
        self::assertStringContainsString('compila il diario di bordo del viaggio', (string) $esito['errore']);
        self::assertNull($this->prenota(6, self::giorno(20, '09:00'), self::giorno(21, '18:00'))['errore'], 'chi ha il diario in regola prenota');

        $this->db->esegui('UPDATE risorse SET diario_attivo = 0 WHERE id = ?', [$this->doblo]);
        self::assertNull($this->prenota(4, self::giorno(24, '09:00'), self::giorno(25, '18:00'))['errore'], 'diario spento: nessun blocco');
    }

    public function testUnViaggioSenzaDiarioColDobloBloccaAncheLaPanda(): void
    {
        // D2 punto 0 (a): il blocco vale su TUTTI i mezzi con il diario acceso, e il messaggio nomina il mezzo del viaggio da compilare
        $this->db->esegui('UPDATE risorse SET diario_attivo = 1 WHERE id = ?', [$this->doblo]);
        $this->ris['Panda'] = $this->risorsa(self::AREA1, 'Panda', 'veicolo');
        $this->db->esegui('DELETE FROM risorse_orari WHERE risorsa_id = ?', [$this->ris['Panda']]);
        $this->db->esegui("UPDATE risorse SET modalita = 'periodo', diario_attivo = 1, ritiro_riconsegna = 1, durata_slot = 30, max_giorni = 60, anticipo_ore = 0, chiede_motivo = 0 WHERE id = ?", [$this->ris['Panda']]);
        $this->scaduta('RS-DOBLO-VUOTO');   // viaggio finito col Doblò, senza tratte

        $esito = $this->prenota(4, self::giorno(20, '09:00'), self::giorno(21, '18:00'), 'Missione', 'Panda');
        self::assertStringContainsString('compila il diario di bordo del viaggio', (string) $esito['errore']);
        self::assertStringContainsString('«Doblò»', (string) $esito['errore'], 'il messaggio dice di quale mezzo');
        self::assertSame([], $esito['codici']);

        $this->db->esegui('UPDATE risorse SET diario_attivo = 0 WHERE id = ?', [$this->ris['Panda']]);
        self::assertNull($this->prenota(4, self::giorno(20, '09:00'), self::giorno(21, '18:00'), 'Missione', 'Panda')['errore'], 'una Panda senza diario non chiede il diario degli altri mezzi');
    }

    public function testUnMezzoAOrarioConIlRitiroAccesoRimandaAllaSchedaDelViaggio(): void
    {
        // D2 punto 0 (b): da prenotazione_risorsa.php i pulsanti del ritiro si raggiungono anche per un mezzo a orario
        $this->db->esegui("UPDATE risorse SET modalita = 'orario' WHERE id = ?", [$this->doblo]);
        $this->interruttori(false, true);
        $c = $this->inserisci(4, '2026-12-09 09:00:00', '2026-12-09 12:00:00', 'RS-ORA-RIT');

        $r = $this->paginaScheda(4, $c);
        self::assertSame(302, $r->codice());
        self::assertSame('prenotazione_mezzo.php?c=RS-ORA-RIT', $r->intestazione('Location'));

        $this->interruttori(false, false);
        self::assertSame(200, $this->paginaScheda(4, $c)->codice(), 'a orario senza ritiro resta la scheda delle prenotazioni');
    }

    // ───────────────────────────── Salvataggio dal pannello, mezzo nuovo, migrazione ─────────────────────────────

    public function testGliInterruttoriSiSalvanoDalPannelloSenzaToccareDiarioBlocca(): void
    {
        $this->db->esegui('UPDATE risorse SET diario_blocca = 1 WHERE id = ?', [$this->doblo]);
        $diario = $this->c->get(ServizioDiarioBordo::class);
        $campi = $this->c->get(ServizioCampiRisorsa::class);

        $diario->salvaConfigurazione($this->doblo, ['diario_attivo' => '1'], $campi);
        self::assertSame([1, 0, 1], $this->letti(), 'diario acceso, ritiro spento; diario_blocca non si scrive più');

        $diario->salvaConfigurazione($this->doblo, ['ritiro_riconsegna' => '1', 'diario_blocca' => '0'], $campi);
        self::assertSame([0, 1, 1], $this->letti(), 'indipendenti; un diario_blocca nel POST si ignora');

        $diario->salvaConfigurazione($this->doblo, ['diario_attivo' => '1', 'ritiro_riconsegna' => '1'], $campi);
        self::assertSame([1, 1, 1], $this->letti());
        self::assertTrue(ServizioMezzo::eUnMezzo($this->riga('Doblò')));
    }

    public function testUnMezzoNuovoNasceConDiarioERitiroAccesi(): void
    {
        $v = ['nome' => 'Panda', 'tipo' => 'veicolo', 'descr' => '', 'luogo' => 'Garage', 'capienza' => null, 'referente' => '', 'emails' => '', 'durata' => 30, 'max_slot' => 2,
            'anticipo' => 0, 'max_giorni' => 60, 'accesso' => 'tutti', 'appr' => 0, 'rip' => 0, 'motivo' => 1, 'attiva' => 1];
        $panda = $this->repo()->crea(self::AREA1, $v);
        $aula = $this->repo()->crea(self::AREA1, ['nome' => 'Aula 2', 'tipo' => 'aula'] + $v);

        $riga = $this->db->riga('SELECT diario_attivo, ritiro_riconsegna FROM risorse WHERE id = ?', [$panda]) ?? [];
        self::assertSame([1, 1], [(int) $riga['diario_attivo'], (int) $riga['ritiro_riconsegna']]);
        $riga = $this->db->riga('SELECT diario_attivo, ritiro_riconsegna FROM risorse WHERE id = ?', [$aula]) ?? [];
        self::assertSame([0, 0], [(int) $riga['diario_attivo'], (int) $riga['ritiro_riconsegna']], 'le altre risorse nascono spente');
        self::assertFalse(ServizioMezzo::eUnMezzo($this->riga('Laser')), 'un laboratorio non è un mezzo');
    }

    public function testLaMigrazioneAccendeIlRitiroAiMezziDalAlDiPrima(): void
    {
        [$alter, $dopo] = Definizioni::colonne()['risorse']['ritiro_riconsegna'];
        self::assertArrayHasKey('diario_promemoria_n', Definizioni::colonne()['prenotazioni_risorse'], 'nella stessa v170 la colonna che usa D3');
        $this->db->esegui('ALTER TABLE risorse DROP COLUMN ritiro_riconsegna');

        $this->db->esegui("ALTER TABLE risorse $alter");
        $this->db->esegui($dopo);

        self::assertSame(1, (int) $this->db->valore('SELECT ritiro_riconsegna FROM risorse WHERE id = ?', [$this->doblo]), 'il Doblò «dal… al…» lo aveva già: resta acceso');
        self::assertSame(0, (int) $this->db->valore('SELECT ritiro_riconsegna FROM risorse WHERE id = ?', [$this->ris['Laser']]), 'le risorse a orario no');
    }
}
