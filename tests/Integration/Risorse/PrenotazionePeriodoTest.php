<?php

declare(strict_types=1);

namespace Tests\Integration\Risorse;

use App\Risorse\Prenotazioni;

/**
 * Prenotazione di un mezzo «dal… al…» su più giorni (R5a): una prenotazione buona, accavallata con una di più giorni, dentro un'indisponibilità a ore di un
 * giorno in mezzo, con la fine oltre i giorni prenotabili, con orari che non tornano; le risorse a orario e a richiesta rifiutate da questa strada (e il mezzo
 * rifiutato da quella a slot); due inserimenti sovrapposti: uno solo riesce; le query dei calendari trovano il viaggio su ogni giorno toccato.
 * «Oggi» = sabato 05/12/2026, ore 09:00; il lunedì dopo è il 07/12.
 */
final class PrenotazionePeriodoTest extends MezzoBase
{
    private function chiudi(?int $risorsa, string $dal, string $al, ?string $dalle = null, ?string $alle = null, string $motivo = 'Revisione'): void
    {
        $this->db->esegui('INSERT INTO risorse_chiusure (pagina_id, risorsa_id, dal, al, motivo, dalle, alle) VALUES (1, ?, ?, ?, ?, ?, ?)', [$risorsa, $dal, $al, $motivo, $dalle, $alle]);
    }

    public function testUnaPrenotazioneBuonaSuPiuGiorni(): void
    {
        $e = $this->prenota(4, '2026-12-07 09:00', '2026-12-10 18:00', 'Missione CARG');

        self::assertNull($e['errore']);
        self::assertCount(1, $e['codici']);
        self::assertSame('confermata', $e['stato']);
        $p = $this->prenotazioneDi($e['codici'][0]);
        self::assertSame(['2026-12-07 09:00:00', '2026-12-10 18:00:00', 'Missione CARG', 'confermata', 4], [$p['inizio'], $p['fine'], $p['motivo'], $p['stato'], (int) $p['utente_id']]);
        self::assertNull($p['ritirata_il'], 'le colonne nuove partono vuote');
        self::assertNull($p['riconsegnata_il']);
        self::assertSame('dal lunedì 07/12/2026 09:00 al giovedì 10/12/2026 18:00', Prenotazioni::quando($p), 'su più giorni il testo dice dal… al…');
    }

    public function testSiAccettaAncheLaFormaDelCampoDataEOra(): void
    {
        $e = $this->prenota(4, '2026-12-07T09:00', '2026-12-07T18:30');

        self::assertNull($e['errore'], 'datetime-local manda la «T»');
    }

    public function testAccavallataConUnaPrenotazioneDiPiuGiorniMostraQuandoEPreso(): void
    {
        $this->prenota(4, '2026-12-07 09:00', '2026-12-10 18:00');

        $dentro = $this->prenota(6, '2026-12-09 10:00', '2026-12-12 10:00');
        $sopra = $this->prenota(6, '2026-12-06 09:00', '2026-12-08 09:00');
        $contenuta = $this->prenota(6, '2026-12-08 09:00', '2026-12-08 12:00');

        foreach ([$dentro, $sopra, $contenuta] as $e) {
            self::assertSame([], $e['codici']);
            self::assertStringContainsString('Il mezzo è già prenotato dal 07/12/2026 09:00 al 10/12/2026 18:00', (string) $e['errore']);
        }
        self::assertSame(1, (int) $this->db->valore('SELECT COUNT(*) FROM prenotazioni_risorse'), 'nessuna riga in più');
    }

    public function testChiPrendeIlMezzoSubitoDopoLaFineDiUnaltroPuo(): void
    {
        $this->prenota(4, '2026-12-07 09:00', '2026-12-10 18:00');

        self::assertNull($this->prenota(6, '2026-12-10 18:00', '2026-12-11 08:00')['errore'], 'inizia nell\'istante in cui l\'altra finisce');
        self::assertNull($this->prenota(6, '2026-12-07 08:00', '2026-12-07 09:00')['errore'], 'finisce nell\'istante in cui l\'altra comincia');
    }

    public function testUnaPrenotazioneAnnullataORifiutataNonOccupaIlMezzo(): void
    {
        $this->inserisci(4, '2026-12-07 09:00:00', '2026-12-10 18:00:00', 'RS-ANN', 'annullata');
        $this->inserisci(4, '2026-12-07 09:00:00', '2026-12-10 18:00:00', 'RS-RIF', 'rifiutata');

        self::assertNull($this->prenota(6, '2026-12-08 09:00', '2026-12-09 09:00')['errore']);
    }

    public function testUnaPrenotazioneDaApprovareOccupaIlMezzoEResta(): void
    {
        $this->db->esegui('UPDATE risorse SET approvazione = 1 WHERE id = ?', [$this->doblo]);

        $prima = $this->prenota(4, '2026-12-07 09:00', '2026-12-09 18:00');
        $dopo = $this->prenota(6, '2026-12-08 09:00', '2026-12-08 12:00');

        self::assertSame('da_approvare', $prima['stato']);
        self::assertSame('da_approvare', (string) $this->prenotazioneDi($prima['codici'][0])['stato']);
        self::assertStringContainsString('già prenotato', (string) $dopo['errore'], 'anche una richiesta in attesa tiene occupato il periodo');
    }

    public function testDentroUnaIndisponibilitaAOreDiUnGiornoInMezzoNonSiPrenota(): void
    {
        $this->chiudi($this->doblo, '2026-12-16', '2026-12-16', '10:00:00', '12:00:00');

        $attraversa = $this->prenota(4, '2026-12-15 09:00', '2026-12-17 18:00');
        $finisceDopo = $this->prenota(4, '2026-12-15 09:00', '2026-12-16 09:30');
        $iniziaDopo = $this->prenota(6, '2026-12-16 12:00', '2026-12-17 09:00');

        self::assertStringContainsString('non è disponibile in quel periodo (Revisione)', (string) $attraversa['errore']);
        self::assertNull($finisceDopo['errore'], 'finisce prima delle ore chiuse');
        self::assertNull($iniziaDopo['errore'], 'comincia dopo le ore chiuse');
    }

    public function testUnaChiusuraDiTuttaLAreaOAGiornoInteroBlocca(): void
    {
        $this->chiudi(null, '2026-12-16', '2026-12-18', null, null, 'Ponte');

        $e = $this->prenota(4, '2026-12-15 09:00', '2026-12-20 18:00');

        self::assertStringContainsString('(Ponte)', (string) $e['errore']);
    }

    public function testLaFineOltreIGiorniPrenotabiliSiRifiuta(): void
    {
        $this->db->esegui('UPDATE risorse SET max_giorni = 10 WHERE id = ?', [$this->doblo]);

        $ok = $this->prenota(4, '2026-12-07 09:00', '2026-12-15 18:00');
        $oltre = $this->prenota(4, '2026-12-20 09:00', '2026-12-30 18:00');

        self::assertNull($ok['errore'], 'oggi + 10 giorni = 15/12');
        self::assertStringContainsString('Si può prenotare al massimo fino al 15/12/2026', (string) $oltre['errore']);
    }

    public function testInizioPassatoFineDopoInizioEPassiDelloSlot(): void
    {
        self::assertStringContainsString('già passato', (string) $this->prenota(4, '2026-12-05 08:00', '2026-12-06 08:00')['errore']);
        self::assertStringContainsString('La fine deve essere dopo l\'inizio', (string) $this->prenota(4, '2026-12-07 10:00', '2026-12-07 10:00')['errore']);
        self::assertStringContainsString('La fine deve essere dopo l\'inizio', (string) $this->prenota(4, '2026-12-07 10:00', '2026-12-06 10:00')['errore']);
        self::assertStringContainsString('a passi di 30 minuti', (string) $this->prenota(4, '2026-12-07 09:10', '2026-12-07 10:00')['errore']);
        self::assertStringContainsString('a passi di 30 minuti', (string) $this->prenota(4, '2026-12-07 09:00', '2026-12-07 10:20')['errore']);
        self::assertStringContainsString('giorno e l\'ora di inizio', (string) $this->prenota(4, '', '2026-12-07 10:00')['errore']);
        self::assertStringContainsString('giorno e l\'ora di inizio', (string) $this->prenota(4, '7 dicembre', '2026-12-07 10:00')['errore']);
        self::assertSame(0, (int) $this->db->valore('SELECT COUNT(*) FROM prenotazioni_risorse'));
    }

    public function testConUnAnticipoMinimoLInizioDeveRispettarlo(): void
    {
        $this->db->esegui('UPDATE risorse SET anticipo_ore = 48 WHERE id = ?', [$this->doblo]);

        self::assertStringContainsString('almeno 48 ore di anticipo', (string) $this->prenota(4, '2026-12-06 09:00', '2026-12-08 09:00')['errore']);
        self::assertNull($this->prenota(4, '2026-12-07 09:00', '2026-12-08 09:00')['errore']);
    }

    public function testSeIlMezzoHaOrariInizioEFineDevonoCadereInUnaFascia(): void
    {
        foreach ([1, 2, 3, 4, 5] as $g) {
            $this->db->esegui("INSERT INTO risorse_orari (risorsa_id, giorno, dalle, alle) VALUES (?, ?, '08:00:00', '18:00:00')", [$this->doblo, $g]);
        }

        self::assertStringContainsString('L\'inizio è fuori dagli orari', (string) $this->prenota(4, '2026-12-07 07:30', '2026-12-08 12:00')['errore']);
        self::assertStringContainsString('La fine è fuori dagli orari', (string) $this->prenota(4, '2026-12-07 09:00', '2026-12-08 18:30')['errore']);
        self::assertStringContainsString('La fine è fuori dagli orari', (string) $this->prenota(4, '2026-12-07 09:00', '2026-12-12 12:00')['errore'], 'il sabato non ha fasce');
        self::assertNull($this->prenota(4, '2026-12-07 08:00', '2026-12-08 18:00')['errore'], 'inizio all\'apertura e fine alla chiusura valgono');
    }

    public function testUnMezzoSenzaOrariSiPrendeEPortaAQualunqueOra(): void
    {
        self::assertNull($this->prenota(4, '2026-12-12 00:00', '2026-12-13 23:30')['errore'], 'anche di sabato, di notte');
    }

    public function testRisorseAOrarioEARichiestaSonoRifiutateDaQuestaStrada(): void
    {
        $orario = $this->servizio()->prenotaPeriodo($this->riga('Laser'), $this->utente(4), '2026-12-07 09:00', '2026-12-08 09:00');
        $this->db->esegui("UPDATE risorse SET modalita = 'richiesta' WHERE id = ?", [$this->ris['Laser']]);
        $richiesta = $this->servizio()->prenotaPeriodo($this->riga('Laser'), $this->utente(4), '2026-12-07 09:00', '2026-12-08 09:00');

        foreach ([$orario, $richiesta] as $e) {
            self::assertSame([], $e['codici']);
            self::assertStringContainsString('non si prenota «dal… al…»', (string) $e['errore']);
        }
        self::assertSame(0, (int) $this->db->valore('SELECT COUNT(*) FROM prenotazioni_risorse'));
    }

    public function testIlMezzoNonSiPrenotaASlot(): void
    {
        $e = $this->servizio()->prenota($this->riga('Doblò'), $this->utente(4), '2026-12-07 09:00:00', 2);

        self::assertSame([], $e['codici']);
        self::assertStringContainsString('non si prenota a orario', (string) $e['errore']);
    }

    public function testNonAbilitatiENonAttiviSonoRifiutati(): void
    {
        $this->db->esegui("UPDATE risorse SET accesso = 'docenti' WHERE id = ?", [$this->doblo]);
        self::assertStringContainsString('Non sei abilitato', (string) $this->prenota(4, '2026-12-07 09:00', '2026-12-08 09:00')['errore']);
        self::assertNull($this->prenota(2, '2026-12-07 09:00', '2026-12-08 09:00')['errore'], 'chi gestisce l\'area prenota sempre');

        $this->db->esegui('UPDATE risorse SET attiva = 0 WHERE id = ?', [$this->doblo]);
        self::assertStringContainsString('non è prenotabile', (string) $this->prenota(2, '2026-12-10 09:00', '2026-12-11 09:00')['errore']);
    }

    public function testDueInserimentiSovrappostiUnoSoloRiesce(): void
    {
        $a = $this->repo()->inserisciSeLibero($this->doblo, 4, 'Ugo', 'Estraneo', 'ugo@x.it', '2026-12-07 09:00:00', '2026-12-09 18:00:00', 'A', 'confermata', 'RS-A1');
        $b = $this->repo()->inserisciSeLibero($this->doblo, 6, 'Dario', 'Docente', 'dario@x.it', '2026-12-08 09:00:00', '2026-12-10 18:00:00', 'B', 'confermata', 'RS-B1');

        self::assertNull($a, 'il primo entra');
        self::assertIsArray($b);
        self::assertSame('2026-12-07 09:00:00', $b['inizio'], 'il secondo vede il primo dentro la stessa transazione e viene rifiutato');
        self::assertSame(1, (int) $this->db->valore('SELECT COUNT(*) FROM prenotazioni_risorse'));
        self::assertSame(0, (int) $this->db->valore("SELECT COUNT(*) FROM prenotazioni_risorse WHERE codice = 'RS-B1'"));
    }

    public function testDueRichiesteVicineDalServizioUnaSolaRiesce(): void
    {
        $a = $this->prenota(4, '2026-12-07 09:00', '2026-12-09 18:00');
        $b = $this->prenota(6, '2026-12-08 09:00', '2026-12-10 18:00');

        self::assertNull($a['errore']);
        self::assertNotNull($b['errore']);
        self::assertSame(1, (int) $this->db->valore("SELECT COUNT(*) FROM prenotazioni_risorse WHERE stato = 'confermata'"));
    }

    public function testLeRisposteEIConducentiSiSalvanoNellaStessaOperazione(): void
    {
        $e = $this->prenota(4, '2026-12-07 09:00', '2026-12-08 09:00', 'Missione', 'Doblò', ['risposte_json' => '{"Meta":"Cosenza"}', 'co_conducenti_json' => '[{"nome":"Dario Docente","persona_id":null,"email":"dario@x.it"}]']);

        $p = $this->prenotazioneDi($e['codici'][0]);
        self::assertSame('{"Meta":"Cosenza"}', $p['risposte_json']);
        self::assertStringContainsString('dario@x.it', (string) $p['co_conducenti_json']);
    }

    public function testLeQueryDeiCalendariTrovanoIlViaggioSuOgniGiornoToccato(): void
    {
        $this->prenota(4, '2026-12-07 09:00', '2026-12-10 18:00');
        $d = $this->doblo;

        // occupati e slot del giorno di mezzo (iniziata prima e finita dopo)
        self::assertCount(1, $this->repo()->occupatiNelGiorno($d, '2026-12-08'));
        self::assertCount(1, $this->repo()->occupatiNelGiorno($d, '2026-12-10'));
        self::assertCount(0, $this->repo()->occupatiNelGiorno($d, '2026-12-11'));
        self::assertCount(0, $this->repo()->occupatiNelGiorno($d, '2026-12-06'));
        self::assertSame(['occupato'], array_values(array_unique(array_column($this->servizio()->slot($this->riga('Doblò'), '2026-12-08'), 'stato'))), 'tutto il giorno di mezzo è occupato');
        // periodo del calendario
        self::assertCount(1, $this->repo()->nelPeriodo([$d], '2026-12-08', '2026-12-08')[$d]);
        self::assertSame([], $this->repo()->nelPeriodo([$d], '2026-12-11', '2026-12-20'));
        // coperta da una chiusura nel giorno di mezzo, intera o a ore
        self::assertSame(1, $this->repo()->prenotazioniDellaRisorsaNeiGiorni($d, '2026-12-08', '2026-12-08'));
        self::assertSame(1, $this->repo()->prenotazioniDellaRisorsaNeiGiorni($d, '2026-12-08', '2026-12-08', '10:00:00', '12:00:00'));
        self::assertSame(0, $this->repo()->prenotazioniDellaRisorsaNeiGiorni($d, '2026-12-11', '2026-12-11'));
        self::assertSame(['RS'], array_map(static fn (string $c): string => substr($c, 0, 2), array_column($this->repo()->prenotazioniCoperte(1, $d, '2026-12-09', '2026-12-09', '14:00:00', '15:00:00'), 'codice')));
    }
}
