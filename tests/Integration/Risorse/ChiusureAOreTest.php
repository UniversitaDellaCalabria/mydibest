<?php

declare(strict_types=1);

namespace Tests\Integration\Risorse;

use App\Core\Orologio;
use App\Risorse\RisorsaRepository;
use App\Risorse\ServizioGestioneRisorse;
use App\Risorse\ServizioRisorse;
use App\Risorse\Vista\Calendario;

/**
 * Indisponibilità a ore (R1): slot() chiude solo gli slot che toccano le ore chiuse, il salvataggio di una prenotazione rifiuta un intervallo chiuso
 * anche se arriva da un POST fatto a mano, il calendario disegna in rosso solo quelle ore, le regole del servizio (ore, motivo, annullamento).
 * Lunedì 14/12/2026: aperto 09-13 e 14-18, slot da un'ora.
 */
final class ChiusureAOreTest extends GestisciRisorsaBase
{
    private const LUN = '2026-12-14';

    private function servizio(): ServizioRisorse
    {
        return $this->c->get(ServizioRisorse::class);
    }

    private function repo(): RisorsaRepository
    {
        return $this->c->get(RisorsaRepository::class);
    }

    private function chiudi(?int $risorsa, string $dal, string $al, ?string $dalle = null, ?string $alle = null, string $motivo = 'Manutenzione', int $pagina = 1): void
    {
        $this->db->esegui('INSERT INTO risorse_chiusure (pagina_id, risorsa_id, dal, al, motivo, dalle, alle) VALUES (?, ?, ?, ?, ?, ?, ?)', [$pagina, $risorsa, $dal, $al, $motivo, $dalle, $alle]);
    }

    private function prenotazione(string $risorsa, string $inizio, string $fine, string $stato = 'confermata', string $codice = 'RS-1'): int
    {
        return $this->db->inserisci(
            "INSERT INTO prenotazioni_risorse (risorsa_id, utente_id, nome, cognome, email, inizio, fine, motivo, stato, codice) VALUES (?, 4, 'Ugo', 'Estraneo', 'ugo@x.it', ?, ?, 'Misure', ?, ?)",
            [$this->ris[$risorsa], $inizio, $fine, $stato, $codice]
        );
    }

    /** @return list<string> gli stati degli slot del giorno, nell'ordine */
    private function stati(string $risorsa, string $data = self::LUN): array
    {
        return array_column($this->servizio()->slot($this->riga($risorsa), $data), 'stato');
    }

    public function testUnaChiusuraAOreChiudeSoloGliSlotCheLaToccano(): void
    {
        $this->chiudi($this->ris['Microscopio'], self::LUN, self::LUN, '11:00:00', '13:00:00');

        // 09-10, 10-11 | 11-12, 12-13 | 14-15, 15-16, 16-17, 17-18
        self::assertSame(['libero', 'libero', 'chiuso', 'chiuso', 'libero', 'libero', 'libero', 'libero'], $this->stati('Microscopio'));
        self::assertSame(['libero', 'libero', 'libero', 'libero', 'libero', 'libero', 'libero', 'libero'], $this->stati('Laser'), 'l\'altra risorsa non c\'entra');
    }

    public function testUnaChiusuraAGiornoInteroChiudeTuttoComeSempre(): void
    {
        $this->chiudi($this->ris['Microscopio'], self::LUN, self::LUN);

        self::assertSame(['chiuso'], array_values(array_unique($this->stati('Microscopio'))));
        self::assertSame('Manutenzione', $this->repo()->chiusura($this->ris['Microscopio'], 1, self::LUN), 'chiusura() resta quella del giorno intero');
    }

    public function testUnaChiusuraAOreNonChiudeIlGiornoPerChiusura(): void
    {
        $this->chiudi($this->ris['Microscopio'], self::LUN, self::LUN, '11:00:00', '13:00:00');

        self::assertNull($this->repo()->chiusura($this->ris['Microscopio'], 1, self::LUN), 'il giorno non è chiuso per intero: lo dicono gli slot, non chiusura()');
    }

    public function testUnaChiusuraDiTuttaLAreaVaOltreLaRisorsaMaNonLArea2(): void
    {
        $this->chiudi(null, self::LUN, self::LUN, '14:00:00', '16:00:00', 'Corso di sicurezza', 1);

        self::assertSame(['libero', 'libero', 'libero', 'libero', 'chiuso', 'chiuso', 'libero', 'libero'], $this->stati('Microscopio'));
        self::assertSame(['libero', 'libero', 'libero', 'libero', 'chiuso', 'chiuso', 'libero', 'libero'], $this->stati('Laser'));
        self::assertSame(['libero', 'libero', 'libero', 'libero', 'libero', 'libero', 'libero', 'libero'], $this->stati('Aula magna'), 'un\'altra area non ne è toccata');
    }

    public function testConPiuGiorniLeOreValgonoPerOgniGiorno(): void
    {
        $this->chiudi($this->ris['Laser'], self::LUN, '2026-12-15', '09:00:00', '10:00:00');

        self::assertSame('chiuso', $this->stati('Laser', self::LUN)[0]);
        self::assertSame('chiuso', $this->stati('Laser', '2026-12-15')[0]);
        self::assertSame('libero', $this->stati('Laser', '2026-12-15')[1]);
        self::assertSame('libero', $this->stati('Laser', '2026-12-16')[0], 'il giorno dopo il «al» è libero');
    }

    public function testUnPostFattoAManoNonPrenotaLeOreChiuse(): void
    {
        $this->chiudi($this->ris['Microscopio'], self::LUN, self::LUN, '11:00:00', '13:00:00');
        $r = $this->riga('Microscopio');
        $utente = $this->utente(4);

        $dentro = $this->servizio()->prenota($r, $utente, self::LUN . ' 11:00:00', 1, 'a mano');
        self::assertStringContainsString('chiuso', (string) $dentro['errore']);
        self::assertSame([], $dentro['codici']);

        $aCavallo = $this->servizio()->prenota($r, $utente, self::LUN . ' 10:00:00', 2, 'due slot, il secondo è chiuso');
        self::assertNotNull($aCavallo['errore'], '10-12 tocca le ore chiuse');
        self::assertSame(0, (int) $this->db->valore('SELECT COUNT(*) FROM prenotazioni_risorse'), 'niente è stato scritto');

        $prima = $this->servizio()->prenota($r, $utente, self::LUN . ' 09:00:00', 2, 'prima della chiusura');
        self::assertNull($prima['errore'], '09-11 finisce proprio quando la chiusura comincia');
        self::assertCount(1, $prima['codici']);

        $dopo = $this->servizio()->prenota($r, $utente, self::LUN . ' 14:00:00', 1, 'dopo');
        self::assertNull($dopo['errore']);
    }

    public function testUnIntervalloCheTocca(): void
    {
        $this->chiudi($this->ris['Microscopio'], self::LUN, self::LUN, '11:00:00', '13:00:00');
        $m = $this->ris['Microscopio'];

        self::assertSame('Manutenzione', $this->repo()->chiusuraInIntervallo($m, 1, self::LUN . ' 10:30:00', self::LUN . ' 11:30:00'));
        self::assertNull($this->repo()->chiusuraInIntervallo($m, 1, self::LUN . ' 09:00:00', self::LUN . ' 11:00:00'));
        self::assertNull($this->repo()->chiusuraInIntervallo($m, 1, self::LUN . ' 13:00:00', self::LUN . ' 14:00:00'));
        self::assertSame('Manutenzione', $this->repo()->chiusuraInIntervallo($m, 1, '2026-12-13 20:00:00', '2026-12-14 12:00:00'), 'anche su più giorni');
    }

    public function testIConteggiRestanoCoerentiConLeOre(): void
    {
        $this->prenotazione('Microscopio', self::LUN . ' 10:00:00', self::LUN . ' 11:00:00', 'confermata', 'A');
        $this->prenotazione('Microscopio', self::LUN . ' 12:00:00', self::LUN . ' 13:00:00', 'da_approvare', 'B');
        $this->prenotazione('Microscopio', self::LUN . ' 15:00:00', self::LUN . ' 16:00:00', 'annullata', 'C');
        $m = $this->ris['Microscopio'];

        self::assertSame(2, $this->repo()->prenotazioniNeiGiorni(1, $m, self::LUN, self::LUN), 'giorno intero: tutte le attive');
        self::assertSame(1, $this->repo()->prenotazioniNeiGiorni(1, $m, self::LUN, self::LUN, '11:00:00', '13:00:00'), 'solo quella dentro le ore (12-13)');
        self::assertSame(0, $this->repo()->prenotazioniNeiGiorni(1, $m, self::LUN, self::LUN, '13:00:00', '14:00:00'));
        self::assertSame(1, $this->repo()->prenotazioniDellaRisorsaNeiGiorni($m, self::LUN, self::LUN, '11:00:00', '13:00:00'));
        self::assertSame(2, $this->repo()->prenotazioniDellaRisorsaNeiGiorni($m, self::LUN, self::LUN));
        $coperte = $this->repo()->prenotazioniCoperte(1, $m, self::LUN, self::LUN, '11:00:00', '13:00:00');
        self::assertSame(['B'], array_column($coperte, 'codice'));
        self::assertSame('Microscopio', $coperte[0]['risorsa_nome']);
    }

    public function testUnaPrenotazioneDiTreGiorniECopertaDaUnaChiusuraAOreDelGiornoDiMezzo(): void
    {
        // lun 14 09:00 → mer 16 18:00 (un mezzo prenotato «dal… al…»): il martedì è dentro, anche se non è né il primo né l'ultimo giorno
        $this->prenotazione('Microscopio', self::LUN . ' 09:00:00', '2026-12-16 18:00:00', 'confermata', 'LUNGA');
        $m = $this->ris['Microscopio'];
        $mar = '2026-12-15';

        self::assertSame(1, $this->repo()->prenotazioniDellaRisorsaNeiGiorni($m, $mar, $mar, '11:00:00', '13:00:00'), 'le ore del martedì cadono dentro il viaggio');
        self::assertSame(1, $this->repo()->prenotazioniNeiGiorni(1, $m, $mar, $mar, '11:00:00', '13:00:00'));
        self::assertSame(['LUNGA'], array_column($this->repo()->prenotazioniCoperte(1, $m, $mar, $mar, '11:00:00', '13:00:00'), 'codice'));
        self::assertSame(['LUNGA'], array_column($this->repo()->prenotazioniCoperte(1, $m, $mar, $mar), 'codice'), 'a giorno intero idem');
        // la chiusura che precede l'inizio o segue la fine non la tocca
        self::assertSame(0, $this->repo()->prenotazioniDellaRisorsaNeiGiorni($m, self::LUN, self::LUN, '07:00:00', '09:00:00'));
        self::assertSame(0, $this->repo()->prenotazioniDellaRisorsaNeiGiorni($m, '2026-12-16', '2026-12-16', '18:00:00', '20:00:00'));
        self::assertSame(0, $this->repo()->prenotazioniDellaRisorsaNeiGiorni($m, '2026-12-17', '2026-12-17'));
        // una chiusura su tre giorni con le stesse ore ogni giorno la prende una volta sola
        self::assertSame(1, $this->repo()->prenotazioniDellaRisorsaNeiGiorni($m, self::LUN, '2026-12-16', '12:00:00', '13:00:00'));
    }

    public function testIlCalendarioDisegnaInRossoSoloLeOreChiuse(): void
    {
        $this->chiudi($this->ris['Microscopio'], self::LUN, self::LUN, '11:00:00', '13:00:00', 'Taratura');
        $this->chiudi($this->ris['Laser'], self::LUN, self::LUN, null, null, 'Ferie');

        $html = (new Calendario($this->repo(), $this->c->get(Orologio::class)))->html([$this->riga('Microscopio'), $this->riga('Laser')], [
            'vista' => 'giorno', 'data' => self::LUN, 'uid' => 0,
            'url' => static fn (array $c): string => '?x=1', 'url_risorsa' => static fn (int $id, string $d): string => "?r=$id",
        ]);

        self::assertStringContainsString('title="Taratura · dalle 11:00 alle 13:00"', $html, 'il motivo e le ore nel title');
        self::assertSame(1, substr_count($html, 'cal-ris-chiuso-ore'), 'un solo blocco a ore, quello del microscopio');
        self::assertStringContainsString('title="Ferie">Ferie</span>', $html, 'la chiusura a giorno intero resta un blocco a tutta riga col motivo');
        self::assertSame(1, substr_count($html, 'left:0;width:100%;'), 'a tutta riga solo il laser, non il microscopio');
    }

    // ───────────────────────── Le regole del servizio ─────────────────────────

    private function gestione(): ServizioGestioneRisorse
    {
        return $this->c->get(ServizioGestioneRisorse::class);
    }

    public function testIlServizioControllaDateOreEMotivo(): void
    {
        $m = $this->ris['Microscopio'];
        $prova = fn (string $dal, string $al, string $dalle, string $alle, string $motivo, bool $obbl = true): array => $this->gestione()->aggiungiChiusura(1, $m, $dal, $al, $dalle, $alle, $motivo, 'Rita', $obbl);

        self::assertNotNull($prova('', '', '', '', 'x')['errore'], 'senza data');
        self::assertNotNull($prova('2999-02-30', '', '', '', 'x')['errore'], 'una data che non esiste');
        self::assertNotNull($prova('2999-03-10', '2999-03-09', '', '', 'x')['errore'], 'al prima di dal');
        self::assertNotNull($prova('2999-03-10', '', '14:00', '', 'x')['errore'], 'solo l\'ora di inizio');
        self::assertNotNull($prova('2999-03-10', '', '16:00', '14:00', 'x')['errore'], 'fine prima dell\'inizio');
        self::assertNotNull($prova('2999-03-10', '', '', '', '   ')['errore'], 'motivo obbligatorio');
        self::assertSame(0, (int) $this->db->valore('SELECT COUNT(*) FROM risorse_chiusure'), 'con un errore non si salva niente');

        $ok = $prova('2999-03-10', '', '14:00', '16:00', 'Taratura');
        self::assertNull($ok['errore']);
        self::assertGreaterThan(0, $ok['id']);
        $riga = $this->db->riga('SELECT * FROM risorse_chiusure WHERE id = ?', [$ok['id']]);
        self::assertSame(['2999-03-10', '2999-03-10', '14:00:00', '16:00:00', 'Rita'], [$riga['dal'], $riga['al'], $riga['dalle'], $riga['alle'], $riga['creata_da']], 'al vuoto = solo dal');

        self::assertNull($prova('2999-04-01', '', '', '', '', false)['errore'], 'nel pannello il motivo può mancare, come prima');
    }

    public function testIlServizioContaLePrenotazioniCoperte(): void
    {
        $this->prenotazione('Microscopio', '2999-03-10 15:00:00', '2999-03-10 16:00:00', 'confermata', 'A');
        $this->prenotazione('Microscopio', '2999-03-10 09:00:00', '2999-03-10 10:00:00', 'confermata', 'B');

        $esito = $this->gestione()->aggiungiChiusura(1, $this->ris['Microscopio'], '2999-03-10', '', '14:00', '16:00', 'Taratura', 'Rita', true);

        self::assertSame(1, $esito['coperte'], 'solo la 15-16; nessuna è stata cancellata');
        self::assertSame(2, (int) $this->db->valore("SELECT COUNT(*) FROM prenotazioni_risorse WHERE stato = 'confermata'"));
    }

    public function testSiTogliSoloUnaChiusuraDellaPropriaRisorsa(): void
    {
        $this->chiudi($this->ris['Microscopio'], '2999-03-10', '2999-03-10');
        $mia = (int) $this->db->valore('SELECT MAX(id) FROM risorse_chiusure');
        $this->chiudi(null, '2999-03-11', '2999-03-11', null, null, 'Ponte');
        $dellArea = (int) $this->db->valore('SELECT MAX(id) FROM risorse_chiusure');
        $this->chiudi($this->ris['Laser'], '2999-03-12', '2999-03-12');
        $altra = (int) $this->db->valore('SELECT MAX(id) FROM risorse_chiusure');
        $m = $this->ris['Microscopio'];

        self::assertFalse($this->gestione()->togliChiusura($m, $dellArea), 'quelle di tutta l\'area sono del gestore');
        self::assertFalse($this->gestione()->togliChiusura($m, $altra), 'né quelle di un\'altra risorsa');
        self::assertFalse($this->gestione()->togliChiusura($m, 99999));
        self::assertSame(3, (int) $this->db->valore('SELECT COUNT(*) FROM risorse_chiusure'));
        self::assertTrue($this->gestione()->togliChiusura($m, $mia));
        self::assertSame(2, (int) $this->db->valore('SELECT COUNT(*) FROM risorse_chiusure'));
    }

    public function testAnnullareUnaPrenotazioneCoperta(): void
    {
        $p = $this->prenotazione('Microscopio', '2999-03-10 15:00:00', '2999-03-10 16:00:00', 'confermata', 'A');
        $altra = $this->prenotazione('Laser', '2999-03-10 15:00:00', '2999-03-10 16:00:00', 'confermata', 'B');
        $m = $this->ris['Microscopio'];

        self::assertNotNull($this->gestione()->annullaPrenotazione($m, $altra, 'x'), 'una prenotazione di un\'altra risorsa non si annulla da qui');
        self::assertSame('confermata', $this->db->valore('SELECT stato FROM prenotazioni_risorse WHERE id = ?', [$altra]));

        self::assertNull($this->gestione()->annullaPrenotazione($m, $p, 'Lo strumento è fermo per la taratura'));
        self::assertSame('annullata', $this->db->valore('SELECT stato FROM prenotazioni_risorse WHERE id = ?', [$p]));
        self::assertSame('Lo strumento è fermo per la taratura', $this->db->valore('SELECT nota_gestore FROM prenotazioni_risorse WHERE id = ?', [$p]));
        self::assertCount(1, $this->mailer->inviate, 'chi aveva prenotato riceve l\'email di annullamento');
        self::assertSame('ugo@x.it', $this->mailer->inviate[0]['a']);

        self::assertNotNull($this->gestione()->annullaPrenotazione($m, $p, ''), 'la seconda volta era già annullata');
        self::assertCount(1, $this->mailer->inviate, 'e non parte un\'altra email');
    }
}
