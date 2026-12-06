<?php

declare(strict_types=1);

namespace Tests\Integration\Risorse;

use App\Risorse\ServizioRichieste;
use App\Risorse\ServizioRisorse;
use App\Risorse\ServizioServiziRisorsa;

/**
 * «Servizi e analisi» dei laboratori (R8) con database e posta finti. Il Laser (area 1) è un laboratorio a orario, il Microscopio (area 1) lavora su richiesta,
 * l'Aula magna (area 2) è un'aula. Utenti: Dario (6) prenota, Maria (7) chiede, Rita (3) è referente del Microscopio, Gino (2) gestisce l'area 1.
 * «Oggi» = sabato 05/12/2026 09:00: il primo giorno lavorativo dopo è lunedì 07/12.
 */
final class ServiziRisorsaTest extends RichiesteBase
{
    private function servizi(): ServizioServiziRisorsa
    {
        return $this->c->get(ServizioServiziRisorsa::class);
    }

    /** Scrive i servizi di una risorsa come li manderebbe il modulo del pannello. @return list<string> errori */
    private function salva(string $risorsa, array $righe, array $extra = []): array
    {
        $post = ['sv_id' => [], 'sv_nome' => [], 'sv_descr' => [], 'sv_max' => [], 'sv_giorni' => [], 'sv_attivo' => []];
        foreach ($righe as $r) {
            $r += ['id' => 0, 'descr' => '', 'max' => '', 'giorni' => '', 'attivo' => '1'];
            $post['sv_id'][] = (string) $r['id'];
            $post['sv_nome'][] = $r['nome'];
            $post['sv_descr'][] = $r['descr'];
            $post['sv_max'][] = (string) $r['max'];
            $post['sv_giorni'][] = (string) $r['giorni'];
            $post['sv_attivo'][] = (string) $r['attivo'];
        }

        return $this->servizi()->salvaDaModulo($this->riga($risorsa), $post + $extra);
    }

    /** @return list<array<string, mixed>> */
    private function righeSalvate(string $risorsa): array
    {
        return $this->servizi()->righeEditor($this->ris[$risorsa]);
    }

    private function idServizio(string $risorsa, string $nome): int
    {
        return (int) $this->db->valore('SELECT id FROM risorse_servizi WHERE risorsa_id = ? AND nome = ?', [$this->ris[$risorsa], $nome]);
    }

    /** Il Laser con due servizi: «Analisi XRF» (al massimo 5, 10 giorni) e «Diffrazione» (nessun limite, 3 giorni). */
    private function laserConServizi(): void
    {
        self::assertSame([], $this->salva('Laser', [['nome' => 'Analisi XRF', 'max' => 5, 'giorni' => 10, 'descr' => 'Fluorescenza'], ['nome' => 'Diffrazione', 'giorni' => 3]]));
    }

    /** Dario prenota il Laser lunedì 07/12 alle 09:00 con quello che ha scelto nel modulo ($post: sv_scelto, sv_qta, numero_campioni). */
    private function prenota(array $post, int $slot = 1, ?string $ripetiFino = null): array
    {
        $laser = $this->riga('Laser');
        $letto = $this->servizi()->leggi($laser, $post);
        self::assertSame([], $letto['errori'], 'il modulo di questa prova è valido');

        return $this->c->get(ServizioRisorse::class)->prenota($laser, $this->utente(6), '2026-12-07 09:00:00', $slot, 'Prova', $ripetiFino, ['servizi' => $letto]);
    }

    // ───────────────────────────── Chi gestisce: salvare, controllare, copiare ─────────────────────────────

    public function testIServiziSiSalvanoNellOrdineScrittoEConLeLoroRegole(): void
    {
        $this->laserConServizi();

        $righe = $this->righeSalvate('Laser');
        self::assertSame(['Analisi XRF', 'Diffrazione'], array_column($righe, 'nome'));
        self::assertSame(['5', ''], array_column($righe, 'max'), 'vuota = nessun limite');
        self::assertSame(['10', '3'], array_column($righe, 'giorni'));
        self::assertSame('Fluorescenza', $righe[0]['descrizione']);
        self::assertSame([1, 1], array_column($righe, 'attivo'));
        self::assertSame([], $this->righeSalvate('Aula magna'), 'ogni risorsa ha i suoi');
    }

    public function testRiscrivendoSiCambiaSiRiordinaESiTogliQuelloCheNonCePiu(): void
    {
        $this->laserConServizi();
        $xrf = $this->idServizio('Laser', 'Analisi XRF');
        $diff = $this->idServizio('Laser', 'Diffrazione');

        // Diffrazione sale in cima e si rinomina, XRF si spegne, ne arriva una nuova
        self::assertSame([], $this->salva('Laser', [['id' => $diff, 'nome' => 'Diffrazione X', 'giorni' => 4], ['id' => $xrf, 'nome' => 'Analisi XRF', 'max' => 5, 'giorni' => 10, 'attivo' => '0'], ['nome' => 'SEM']]));

        $righe = $this->righeSalvate('Laser');
        self::assertSame(['Diffrazione X', 'Analisi XRF', 'SEM'], array_column($righe, 'nome'));
        self::assertSame([$diff, $xrf], array_slice(array_column($righe, 'id'), 0, 2), 'le righe di prima restano le stesse (stesso id)');
        self::assertSame([1, 0, 1], array_column($righe, 'attivo'));

        // chi non c'è più nel modulo si toglie
        self::assertSame([], $this->salva('Laser', [['id' => $diff, 'nome' => 'Diffrazione X']]));
        self::assertSame(['Diffrazione X'], array_column($this->righeSalvate('Laser'), 'nome'));
    }

    public function testUnaRigaVuotaNonSiSalvaEUnModuloSenzaRigheSvuotaLaLista(): void
    {
        $this->laserConServizi();
        self::assertSame([], $this->salva('Laser', [['nome' => 'Analisi XRF'], ['nome' => '   ']]));
        self::assertSame(['Analisi XRF'], array_column($this->righeSalvate('Laser'), 'nome'));

        self::assertSame([], $this->salva('Laser', []));
        self::assertSame([], $this->righeSalvate('Laser'));
    }

    public function testQuantitaGiorniENomiDuplicatiNonValgonoENonSiScriveNiente(): void
    {
        $this->laserConServizi();
        $prima = $this->righeSalvate('Laser');

        $errori = $this->salva('Laser', [
            ['nome' => 'Uno', 'max' => 'tanti'], ['nome' => 'Due', 'max' => 0], ['nome' => 'Tre', 'giorni' => 366], ['nome' => 'Quattro', 'giorni' => '2,5'],
            ['nome' => 'Cinque', 'max' => 10000], ['nome' => 'sei'], ['nome' => 'SEI'],
        ]);

        self::assertCount(6, $errori);
        self::assertStringContainsString('«Uno»', $errori[0]);
        self::assertStringContainsString('quantità massima', $errori[0]);
        self::assertStringContainsString('giorni lavorativi', $errori[2]);
        self::assertStringContainsString('c\'è due volte', $errori[5], 'Sei e sei sono lo stesso nome, maiuscole a parte');
        self::assertSame($prima, $this->righeSalvate('Laser'), 'con un errore non cambia niente');
    }

    public function testUnMezzoNonHaServizi(): void
    {
        $this->db->esegui("UPDATE risorse SET modalita = 'periodo' WHERE id = ?", [$this->ris['Aula magna']]);

        $errori = $this->salva('Aula magna', [['nome' => 'Lavaggio']]);

        self::assertCount(1, $errori);
        self::assertStringContainsString('mezzo', $errori[0]);
        self::assertSame([], $this->righeSalvate('Aula magna'));
        self::assertSame([], $this->servizi()->attivi($this->riga('Aula magna')));
    }

    public function testLInterruttoreDeiCampioniVaSoloPerLeRisorseAOrario(): void
    {
        self::assertSame([], $this->salva('Laser', [['nome' => 'Analisi XRF']], ['chiede_campioni' => '1']));
        self::assertSame(1, (int) $this->riga('Laser')['chiede_campioni']);
        self::assertSame([], $this->salva('Laser', [['nome' => 'Analisi XRF']]));
        self::assertSame(0, (int) $this->riga('Laser')['chiede_campioni'], 'spento: la casella non c\'è nel POST');

        self::assertSame([], $this->salva('Microscopio', [['nome' => 'Analisi XRF']], ['chiede_campioni' => '1']));
        self::assertSame(0, (int) $this->riga('Microscopio')['chiede_campioni'], 'una richiesta a campioni li chiede già sempre: l\'interruttore non si tocca');
    }

    public function testSiCopiaDaUnAltraRisorsaESostituisceQuelliDiPrima(): void
    {
        $this->laserConServizi();
        self::assertSame([], $this->salva('Microscopio', [['nome' => 'Vecchio servizio']]));

        self::assertTrue($this->servizi()->copiaDa($this->ris['Microscopio'], $this->ris['Laser']));

        $copiati = $this->righeSalvate('Microscopio');
        self::assertSame(['Analisi XRF', 'Diffrazione'], array_column($copiati, 'nome'));
        self::assertSame(['5', ''], array_column($copiati, 'max'));
        self::assertSame(['10', '3'], array_column($copiati, 'giorni'));
        self::assertSame(['Analisi XRF', 'Diffrazione'], array_column($this->righeSalvate('Laser'), 'nome'), 'l\'originale resta com\'era');
        self::assertNotSame(array_column($this->righeSalvate('Laser'), 'id'), array_column($copiati, 'id'), 'sono righe nuove, non le stesse');
    }

    public function testCopiareDaSeStessiDaUnaRisorsaSenzaServiziODaUnaCheNonCeNonCambiaNiente(): void
    {
        $this->laserConServizi();

        self::assertFalse($this->servizi()->copiaDa($this->ris['Laser'], $this->ris['Laser']));
        self::assertFalse($this->servizi()->copiaDa($this->ris['Laser'], $this->ris['Microscopio']), 'l\'altra non ne ha');
        self::assertFalse($this->servizi()->copiaDa($this->ris['Laser'], 99999));
        self::assertSame(['Analisi XRF', 'Diffrazione'], array_column($this->righeSalvate('Laser'), 'nome'));
    }

    // ───────────────────────────── Chi sceglie: leggere e controllare il modulo ─────────────────────────────

    public function testSenzaServiziNonSiChiedeNienteEIlModuloEVuoto(): void
    {
        $letto = $this->servizi()->leggi($this->riga('Laser'), []);

        self::assertSame(['scelte' => [], 'campioni' => null, 'errori' => []], $letto);
        self::assertSame([], $this->servizi()->righeModulo($this->riga('Laser')));
    }

    public function testConServiziNeServeAlmenoUno(): void
    {
        $this->laserConServizi();

        $letto = $this->servizi()->leggi($this->riga('Laser'), []);
        self::assertSame(['Scegli almeno un servizio o un\'analisi.'], $letto['errori']);

        $vuoto = $this->servizi()->leggi($this->riga('Laser'), ['sv_scelto' => [], 'sv_qta' => [$this->idServizio('Laser', 'Diffrazione') => '2']]);
        self::assertSame(['Scegli almeno un servizio o un\'analisi.'], $vuoto['errori'], 'una quantità senza la voce scelta non vale');
    }

    public function testSiLeggeLaQuantitaEIlNomeEIGiorniSonoCopiati(): void
    {
        $this->laserConServizi();
        $xrf = $this->idServizio('Laser', 'Analisi XRF');
        $diff = $this->idServizio('Laser', 'Diffrazione');

        $letto = $this->servizi()->leggi($this->riga('Laser'), ['sv_scelto' => [$xrf => '1', $diff => '1'], 'sv_qta' => [$xrf => '3', $diff => '']]);

        self::assertSame([], $letto['errori']);
        self::assertSame(
            [['servizio_id' => $xrf, 'nome' => 'Analisi XRF', 'quantita' => 3, 'giorni' => 10], ['servizio_id' => $diff, 'nome' => 'Diffrazione', 'quantita' => 1, 'giorni' => 3]],
            $letto['scelte'],
            'la quantità vuota vale 1'
        );
        self::assertNull($letto['campioni']);
    }

    public function testUnaQuantitaOltreIlMassimoONonValidaEUnErrore(): void
    {
        $this->laserConServizi();
        $xrf = $this->idServizio('Laser', 'Analisi XRF');
        $diff = $this->idServizio('Laser', 'Diffrazione');

        $oltre = $this->servizi()->leggi($this->riga('Laser'), ['sv_scelto' => [$xrf => '1'], 'sv_qta' => [$xrf => '6']]);
        self::assertCount(1, $oltre['errori']);
        self::assertStringContainsString('«Analisi XRF»: al massimo 5', $oltre['errori'][0]);
        self::assertSame([], $oltre['scelte']);

        $limite = $this->servizi()->leggi($this->riga('Laser'), ['sv_scelto' => [$xrf => '1'], 'sv_qta' => [$xrf => '5']]);
        self::assertSame([], $limite['errori'], 'il massimo è compreso');

        foreach (['0', '-1', 'due', '1.5', '99999'] as $q) {
            $letto = $this->servizi()->leggi($this->riga('Laser'), ['sv_scelto' => [$diff => '1'], 'sv_qta' => [$diff => $q]]);
            self::assertCount(1, $letto['errori'], "quantità «{$q}»");
            self::assertStringContainsString('quantità', $letto['errori'][0]);
        }
    }

    public function testUnServizioSpentoOUnIdDiUnAltraRisorsaNonSiPuoScegliere(): void
    {
        $this->laserConServizi();
        $this->salva('Microscopio', [['nome' => 'Del microscopio']]);
        $xrf = $this->idServizio('Laser', 'Analisi XRF');
        $diff = $this->idServizio('Laser', 'Diffrazione');
        $altrui = $this->idServizio('Microscopio', 'Del microscopio');
        $this->db->esegui('UPDATE risorse_servizi SET attivo = 0 WHERE id = ?', [$xrf]);

        $letto = $this->servizi()->leggi($this->riga('Laser'), ['sv_scelto' => [$xrf => '1', $altrui => '1']]);
        self::assertSame(['Scegli almeno un servizio o un\'analisi.'], $letto['errori'], 'la voce spenta e quella di un altro laboratorio sono ignorate');
        self::assertSame(['Diffrazione'], array_column($this->servizi()->righeModulo($this->riga('Laser')), 'nome'), 'nel modulo c\'è solo quel che è acceso');
        self::assertSame([$diff], array_column($this->servizi()->righeModulo($this->riga('Laser')), 'id'));
    }

    public function testIlNumeroDeiCampioniSiChiedeSoloSeLaRisorsaLoVuole(): void
    {
        $this->salva('Laser', [['nome' => 'Analisi XRF']], ['chiede_campioni' => '1']);
        $xrf = $this->idServizio('Laser', 'Analisi XRF');
        $scelta = ['sv_scelto' => [$xrf => '1']];

        foreach (['', '0', 'tanti', '-3', '12345'] as $n) {
            $letto = $this->servizi()->leggi($this->riga('Laser'), $scelta + ['numero_campioni' => $n]);
            self::assertCount(1, $letto['errori'], "campioni «{$n}»");
            self::assertStringContainsString('campioni', $letto['errori'][0]);
            self::assertNull($letto['campioni']);
        }
        self::assertSame(8, $this->servizi()->leggi($this->riga('Laser'), $scelta + ['numero_campioni' => '8'])['campioni']);

        // senza l'interruttore il numero non si chiede e quel che arriva si ignora
        $this->salva('Laser', [['nome' => 'Analisi XRF']]);
        self::assertNull($this->servizi()->leggi($this->riga('Laser'), $scelta + ['numero_campioni' => '8'])['campioni']);
    }

    public function testIRigheDelModuloRiportanoQuelloCheEraScrittoDopoUnErrore(): void
    {
        $this->laserConServizi();
        $diff = $this->idServizio('Laser', 'Diffrazione');

        $righe = $this->servizi()->righeModulo($this->riga('Laser'), ['sv_scelto' => [$diff => '1'], 'sv_qta' => [$diff => ' 2 ']]);

        self::assertSame([0, 1], array_column($righe, 'scelto'));
        self::assertSame(['', '2'], array_column($righe, 'qta'));
        self::assertSame(['10', '3'], array_column($righe, 'giorni'));
    }

    // ───────────────────────────── Prenotare un laboratorio a orario ─────────────────────────────

    public function testUnaPrenotazioneSalvaLeSceltePerNomeEIlNumeroDiCampioni(): void
    {
        $this->salva('Laser', [['nome' => 'Analisi XRF', 'max' => 5, 'giorni' => 10], ['nome' => 'Diffrazione', 'giorni' => 3]], ['chiede_campioni' => '1']);
        $xrf = $this->idServizio('Laser', 'Analisi XRF');
        $diff = $this->idServizio('Laser', 'Diffrazione');

        $e = $this->prenota(['sv_scelto' => [$xrf => '1', $diff => '1'], 'sv_qta' => [$xrf => '3'], 'numero_campioni' => '12']);

        self::assertNull($e['errore']);
        self::assertCount(1, $e['codici']);
        $p = $this->db->riga('SELECT * FROM prenotazioni_risorse WHERE codice = ?', [$e['codici'][0]]);
        self::assertSame(12, (int) $p['numero_campioni']);
        $scelte = $this->servizi()->dellaPrenotazione((int) $p['id']);
        self::assertSame('Analisi XRF ×3; Diffrazione ×1', ServizioServiziRisorsa::testo($scelte));
        self::assertSame([$xrf, $diff], array_column($scelte, 'servizio_id'));
        self::assertSame([], $this->servizi()->dellaRichiesta((int) $p['id']), 'sono della prenotazione, non di una richiesta con lo stesso numero');
    }

    public function testConServiziUnaPrenotazioneSenzaSceltaVieneRifiutataAncheSeLaPaginaNonHaControllato(): void
    {
        $this->laserConServizi();
        $laser = $this->riga('Laser');
        $servizio = $this->c->get(ServizioRisorse::class);

        $senza = $servizio->prenota($laser, $this->utente(6), '2026-12-07 09:00:00', 1, 'Prova');
        $vuota = $servizio->prenota($laser, $this->utente(6), '2026-12-07 09:00:00', 1, 'Prova', null, ['servizi' => ['scelte' => [], 'campioni' => null]]);

        foreach ([$senza, $vuota] as $e) {
            self::assertStringContainsString('Scegli almeno un servizio', (string) $e['errore']);
            self::assertSame([], $e['codici']);
        }
        self::assertSame(0, (int) $this->db->valore('SELECT COUNT(*) FROM prenotazioni_risorse'), 'niente scritto');
    }

    public function testConLInterruttoreDeiCampioniSenzaIlNumeroNonSiPrenota(): void
    {
        $this->salva('Laser', [['nome' => 'Analisi XRF']], ['chiede_campioni' => '1']);
        $laser = $this->riga('Laser');
        $xrf = $this->idServizio('Laser', 'Analisi XRF');
        $scelte = [['servizio_id' => $xrf, 'nome' => 'Analisi XRF', 'quantita' => 1, 'giorni' => null]];

        $e = $this->c->get(ServizioRisorse::class)->prenota($laser, $this->utente(6), '2026-12-07 09:00:00', 1, 'Prova', null, ['servizi' => ['scelte' => $scelte, 'campioni' => null]]);

        self::assertStringContainsString('quanti campioni', (string) $e['errore']);
        self::assertSame(0, (int) $this->db->valore('SELECT COUNT(*) FROM prenotazioni_risorse'));
    }

    public function testUnaRisorsaSenzaServiziSiPrenotaComePrima(): void
    {
        $aula = $this->riga('Aula magna');

        $e = $this->c->get(ServizioRisorse::class)->prenota($aula, $this->utente(6), '2026-12-07 09:00:00', 1, 'Lezione');

        self::assertNull($e['errore']);
        self::assertSame(0, (int) $this->db->valore('SELECT COUNT(*) FROM risorse_servizi_scelti'));
        self::assertNull($this->db->valore('SELECT numero_campioni FROM prenotazioni_risorse WHERE codice = ?', [$e['codici'][0]]));
    }

    public function testUnaSerieDiDateDaAOgniDataLeSueScelte(): void
    {
        $this->laserConServizi();
        $this->db->esegui('UPDATE risorse SET ripetizione = 1 WHERE id = ?', [$this->ris['Laser']]);
        $xrf = $this->idServizio('Laser', 'Analisi XRF');

        $e = $this->prenota(['sv_scelto' => [$xrf => '1'], 'sv_qta' => [$xrf => '2']], 1, '2026-12-21');

        self::assertNull($e['errore']);
        self::assertCount(3, $e['codici'], '07, 14 e 21 dicembre');
        foreach ($e['codici'] as $codice) {
            $id = (int) $this->db->valore('SELECT id FROM prenotazioni_risorse WHERE codice = ?', [$codice]);
            self::assertSame('Analisi XRF ×2', ServizioServiziRisorsa::testo($this->servizi()->dellaPrenotazione($id)), "la data $codice");
        }
        self::assertSame(3, (int) $this->db->valore('SELECT COUNT(*) FROM risorse_servizi_scelti WHERE prenotazione_id IS NOT NULL'));
    }

    public function testLeSceltePerNomeRestanoLeggibiliDopoChePiuIlServizioESiRinominatoOTolto(): void
    {
        $this->laserConServizi();
        $xrf = $this->idServizio('Laser', 'Analisi XRF');
        $diff = $this->idServizio('Laser', 'Diffrazione');
        $e = $this->prenota(['sv_scelto' => [$xrf => '1', $diff => '1'], 'sv_qta' => [$xrf => '4']]);
        $id = (int) $this->db->valore('SELECT id FROM prenotazioni_risorse WHERE codice = ?', [$e['codici'][0]]);

        // Analisi XRF si rinomina, Diffrazione si toglie dal laboratorio
        self::assertSame([], $this->salva('Laser', [['id' => $xrf, 'nome' => 'XRF portatile', 'max' => 5, 'giorni' => 10]]));

        $scelte = $this->servizi()->dellaPrenotazione($id);
        self::assertSame('Analisi XRF ×4; Diffrazione ×1', ServizioServiziRisorsa::testo($scelte), 'il nome è quello di quando si è prenotato');
        self::assertSame([$xrf, null], array_column($scelte, 'servizio_id'), 'Diffrazione non c\'è più: il collegamento si scioglie, la scelta resta');
        self::assertSame([10, 3], array_column($scelte, 'giorni'));
        self::assertSame(['XRF portatile'], array_column($this->servizi()->righeModulo($this->riga('Laser')), 'nome'), 'chi prenota adesso vede quello di oggi');
    }

    public function testEliminareLaRisorsaPortaViaServiziEScelte(): void
    {
        $this->laserConServizi();
        $xrf = $this->idServizio('Laser', 'Analisi XRF');
        $this->prenota(['sv_scelto' => [$xrf => '1']]);
        self::assertSame(1, (int) $this->db->valore('SELECT COUNT(*) FROM risorse_servizi_scelti'));

        $this->c->get(\App\Risorse\RisorsaRepository::class)->elimina($this->ris['Laser']);

        self::assertSame(0, (int) $this->db->valore('SELECT COUNT(*) FROM risorse_servizi WHERE risorsa_id = ?', [$this->ris['Laser']]));
        self::assertSame(0, (int) $this->db->valore('SELECT COUNT(*) FROM risorse_servizi_scelti'));
    }

    public function testLEmailDellaPrenotazioneDiceServiziEQuantitaECampioni(): void
    {
        $this->db->esegui("UPDATE risorse SET email_notifiche = 'lab@x.it' WHERE id = ?", [$this->ris['Laser']]);
        $this->salva('Laser', [['nome' => 'Analisi XRF', 'giorni' => 10]], ['chiede_campioni' => '1']);
        $xrf = $this->idServizio('Laser', 'Analisi XRF');

        $e = $this->prenota(['sv_scelto' => [$xrf => '1'], 'sv_qta' => [$xrf => '3'], 'numero_campioni' => '12']);
        // le email le manda la pagina dopo aver prenotato: qui si fa lo stesso con la prenotazione appena scritta
        $p = $this->c->get(ServizioRisorse::class)->prenotazione($e['codici'][0]);
        self::assertNotNull($p);
        $notifiche = $this->c->get(\App\Risorse\NotificheRisorse::class);
        $notifiche->emailPrenotazione($p, 'registrata');
        $notifiche->notificaGestori($p, 'nuova');

        foreach (['dario@x.it' => 'a chi ha prenotato', 'lab@x.it' => 'a chi gestisce'] as $a => $chi) {
            $per = array_values(array_filter($this->mailer->inviate, static fn (array $m): bool => $m['a'] === $a));
            self::assertNotEmpty($per, "l'email $chi parte");
            self::assertStringContainsString('Servizi e analisi', $per[0]['corpo'], $chi);
            self::assertStringContainsString('Analisi XRF ×3', $per[0]['corpo'], $chi);
            self::assertStringContainsString('Campioni', $per[0]['corpo'], $chi);
            self::assertStringContainsString('12', $per[0]['corpo'], $chi);
        }
    }

    // ───────────────────────────── Chiedere a un laboratorio a campioni ─────────────────────────────

    /** Maria chiede al Microscopio. @return array{errori: list<string>, codice: ?string} */
    private function chiedi(array $post): array
    {
        return $this->c->get(ServizioRichieste::class)->crea($this->riga('Microscopio'), $this->utente(self::MARIA), $post + ['titolo' => 'Analisi di 6 campioni', 'numero_campioni' => '6', 'descrizione' => 'Rocce']);
    }

    private function microscopioConServizi(): void
    {
        self::assertSame([], $this->salva('Microscopio', [['nome' => 'Analisi XRF', 'max' => 5, 'giorni' => 3], ['nome' => 'Diffrazione', 'giorni' => 5], ['nome' => 'Preparazione']]));
    }

    public function testUnaRichiestaConServiziSalvaLeSceltePerNomeEProponeLaConsegna(): void
    {
        $this->microscopioConServizi();
        $xrf = $this->idServizio('Microscopio', 'Analisi XRF');
        $diff = $this->idServizio('Microscopio', 'Diffrazione');

        $esito = $this->chiedi(['sv_scelto' => [$xrf => '1', $diff => '1'], 'sv_qta' => [$xrf => '2']]);

        self::assertSame([], $esito['errori']);
        $id = (int) $this->db->valore('SELECT id FROM richieste_risorse WHERE codice = ?', [$esito['codice']]);
        $servizio = $this->c->get(ServizioRichieste::class);
        self::assertSame('Analisi XRF ×2; Diffrazione ×1', ServizioServiziRisorsa::testo($servizio->servizi($id)));
        self::assertSame(6, (int) $this->db->valore('SELECT numero_campioni FROM richieste_risorse WHERE id = ?', [$id]), 'i campioni della richiesta restano il suo campo');
        // oggi è sabato 05/12: il massimo è 5 giorni lavorativi (Diffrazione) → venerdì 11/12
        self::assertSame('2026-12-11', $servizio->consegnaProposta($id));
        self::assertSame(['rita@x.it'], $this->destinatari());
        self::assertStringContainsString('Analisi XRF ×2; Diffrazione ×1', $this->mailer->inviate[0]['corpo'], 'le scelte stanno nell\'email al referente');
    }

    public function testLaConsegnaNonSiPropoSeIServiziNonDiconoIGiorni(): void
    {
        $this->microscopioConServizi();
        $esito = $this->chiedi(['sv_scelto' => [$this->idServizio('Microscopio', 'Preparazione') => '1']]);
        $id = (int) $this->db->valore('SELECT id FROM richieste_risorse WHERE codice = ?', [$esito['codice']]);

        self::assertSame('', $this->c->get(ServizioRichieste::class)->consegnaProposta($id));
    }

    public function testUnaRichiestaSenzaSceltaOConQuantitaOltreIlMassimoNonSiCrea(): void
    {
        $this->microscopioConServizi();
        $xrf = $this->idServizio('Microscopio', 'Analisi XRF');

        $senza = $this->chiedi([]);
        $oltre = $this->chiedi(['sv_scelto' => [$xrf => '1'], 'sv_qta' => [$xrf => '6']]);
        $campioni = $this->chiedi(['sv_scelto' => [$xrf => '1'], 'numero_campioni' => '']);

        self::assertNull($senza['codice']);
        self::assertStringContainsString('Scegli almeno un servizio', implode(' ', $senza['errori']));
        self::assertNull($oltre['codice']);
        self::assertStringContainsString('al massimo 5', implode(' ', $oltre['errori']));
        self::assertNull($campioni['codice'], 'i campioni restano obbligatori');
        self::assertSame(0, (int) $this->db->valore('SELECT COUNT(*) FROM richieste_risorse'));
        self::assertSame([], $this->destinatari());
    }

    public function testUnaRichiestaSenzaServiziNellaRisorsaVaComePrima(): void
    {
        $esito = $this->chiedi([]);

        self::assertSame([], $esito['errori']);
        $id = (int) $this->db->valore('SELECT id FROM richieste_risorse WHERE codice = ?', [$esito['codice']]);
        self::assertSame([], $this->c->get(ServizioRichieste::class)->servizi($id));
        self::assertSame('', $this->c->get(ServizioRichieste::class)->consegnaProposta($id));
    }
}
