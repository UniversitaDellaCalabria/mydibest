<?php

declare(strict_types=1);

namespace Tests\Integration\Risorse;

use App\Auth\Avvisi;
use App\Auth\Flash;
use App\Http\Avvisi as AvvisiNucleo;
use App\Http\ControlloAccesso;
use App\Http\Nucleo;
use App\Http\Richiesta;
use App\Http\Risposta;
use App\Http\Rotta;
use App\Http\Vista;
use App\Portale\Instradamento\Rotte;
use App\Portale\Pagine\PaginaGestisciRisorsa;

/**
 * «Gestisci la risorsa» (App\Portale\Pagine\PaginaGestisciRisorsa) provata senza browser, con Richiesta::finta(): il referente vede e salva, l'estraneo è
 * negato (anche con un POST), le prenotazioni coperte si elencano e si annullano, il token lo pretende il Nucleo. Modello come PaginaApprovaPubblicazioniTest:
 * database di prova, modello VERO in una radice temporanea con testate finte.
 */
final class PaginaGestisciRisorsaTest extends GestisciRisorsaBase
{
    private const MODELLI = ['viste/pubblico/risorsa_gestisci.php', 'viste/pannello/_risorse_orari.php', 'viste/pannello/_risorse_campi.php', 'viste/pannello/_risorse_servizi.php'];

    private string $radice = '';
    private ?string $radicePrima = null;
    /** @var array<string, array{0: string, 1: string}> */
    private array $layoutPrima = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->radice = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pagina_gestisci_' . bin2hex(random_bytes(4));
        mkdir($this->radice . '/viste/pubblico', 0777, true);
        mkdir($this->radice . '/viste/pannello', 0777, true);
        foreach (self::MODELLI as $m) {
            copy(RADICE_SITO . '/' . $m, $this->radice . '/' . $m);   // i modelli VERI (la pagina e i due parziali condivisi col pannello)
        }
        file_put_contents($this->radice . '/header.php', '<?php echo "<html><title>" . htmlspecialchars($page_cfg[\'titolo\'] ?? \'\') . "</title><body>"; ?>');
        file_put_contents($this->radice . '/footer.php', '</body></html>');
        $this->radicePrima = Vista::usaRadice($this->radice);
        $this->layoutPrima = Vista::layout(['sito' => ['header.php', 'footer.php'], 'pannello' => ['header.php', 'footer.php']]);
    }

    protected function tearDown(): void
    {
        Vista::usaRadice($this->radicePrima);
        Vista::layout($this->layoutPrima ?: ['sito' => ['header.php', 'footer.php'], 'pannello' => ['header.php', 'footer.php']]);
        foreach (array_merge(self::MODELLI, ['header.php', 'footer.php']) as $f) {
            @unlink($this->radice . '/' . $f);
        }
        @rmdir($this->radice . '/viste/pubblico');
        @rmdir($this->radice . '/viste/pannello');
        @rmdir($this->radice . '/viste');
        @rmdir($this->radice);
        parent::tearDown();
    }

    /** Una persona (o nessuno, con 0) apre la pagina di una risorsa: la sessione cambia, il container e il database restano. */
    private function come(int $utenteId, string $risorsa, string $metodo = 'GET', array $post = [], array $query = []): Risposta
    {
        // cambia chi è collegato ma non il resto della sessione (il messaggio «Fatto» deve arrivare alla pagina dopo il reindirizzamento)
        unset($this->sessione->dati['utente_id']);
        if ($utenteId > 0) {
            $this->sessione->dati['utente_id'] = $utenteId;
        }
        $id = $this->ris[$risorsa] ?? 99999;
        $post += $metodo === 'POST' ? ['csrf_token' => $this->csrf()->token(), 'id' => $id] : [];

        return $this->c->get(PaginaGestisciRisorsa::class)(Richiesta::finta($metodo, '/risorsa_gestisci.php', ['id' => $id] + $query, $post));
    }

    private function aggiungi(int $utenteId, string $risorsa, array $campi = []): Risposta
    {
        return $this->come($utenteId, $risorsa, 'POST', $campi + ['azione' => 'aggiungi', 'dal' => '2999-03-08', 'al' => '', 'dalle' => '14:00', 'alle' => '16:00', 'motivo' => 'Taratura dello strumento']);
    }

    private function chiusure(): int
    {
        return (int) $this->db->valore('SELECT COUNT(*) FROM risorse_chiusure');
    }

    public function testIlReferenteVedeLaPagina(): void
    {
        $this->db->esegui("INSERT INTO risorse_chiusure (pagina_id, risorsa_id, dal, al, motivo, creata_da) VALUES (1, NULL, '2999-01-05', '2999-01-06', 'Vacanze', 'Gino Gestore')");

        $r = $this->come(3, 'Microscopio');

        self::assertSame(200, $r->codice());
        self::assertStringContainsString('<title>Gestisci la risorsa</title>', $r->corpo());
        self::assertStringContainsString('Gestisci: Microscopio', $r->corpo());
        self::assertStringContainsString('Indisponibilità', $r->corpo());
        self::assertStringContainsString('Vacanze', $r->corpo(), 'anche quelle di tutta l\'area, in sola lettura');
        self::assertStringContainsString("tutta l'area", $r->corpo());
        self::assertStringNotContainsString('name="chiusura" value="1"', $r->corpo(), 'quella dell\'area non ha il pulsante «Togli»');
    }

    public function testChiNonGestisceTrovaUn403EUnaRisorsaCheNonCeLoStessoMessaggio(): void
    {
        $estraneo = $this->come(4, 'Microscopio');
        $inesistente = $this->come(1, 'non esiste');
        $nonSua = $this->come(3, 'Laser');   // Rita è referente del microscopio, non del laser

        foreach ([$estraneo, $nonSua] as $r) {
            self::assertSame(403, $r->codice());
            self::assertStringContainsString('riservata a chi gestisce la risorsa', $r->corpo());
            self::assertStringNotContainsString('Indisponibilità', $r->corpo());
        }
        self::assertSame(403, $inesistente->codice(), 'neanche l\'amministratore: la risorsa non c\'è');
        self::assertSame($estraneo->corpo(), $inesistente->corpo(), 'stesso messaggio: non si scopre quali risorse esistono');
    }

    public function testNonCollegatoVaAlLoginETornaQui(): void
    {
        $r = $this->come(0, 'Microscopio');

        self::assertSame(302, $r->codice());
        self::assertSame('saml_login.php?redirect=' . urlencode('risorsa_gestisci.php?id=' . $this->ris['Microscopio']), $r->intestazione('Location'));
    }

    public function testIlGestoreDellAreaGestisceLeRisorseDellaSuaAreaEBasta(): void
    {
        self::assertSame(200, $this->come(2, 'Laser')->codice(), 'Gino gestisce l\'area dei laboratori');
        self::assertSame(403, $this->come(2, 'Aula magna')->codice(), 'ma non l\'altra');
        self::assertSame(200, $this->come(1, 'Aula magna')->codice(), 'l\'amministratore sì');
    }

    public function testIlReferenteSalvaUnaIndisponibilitaAOre(): void
    {
        $r = $this->aggiungi(3, 'Microscopio');

        self::assertSame(303, $r->codice());
        self::assertSame('risorsa_gestisci.php?id=' . $this->ris['Microscopio'], $r->intestazione('Location'), 'nessuna prenotazione coperta: si torna alla pagina');
        $riga = $this->db->riga('SELECT * FROM risorse_chiusure');
        self::assertSame([1, $this->ris['Microscopio'], '2999-03-08', '2999-03-08', '14:00:00', '16:00:00', 'Taratura dello strumento', 'Rita Referente'],
            [(int) $riga['pagina_id'], (int) $riga['risorsa_id'], $riga['dal'], $riga['al'], $riga['dalle'], $riga['alle'], $riga['motivo'], $riga['creata_da']]);
        self::assertSame(1, (int) $this->db->valore("SELECT COUNT(*) FROM log_attivita WHERE azione = 'Risorsa: indisponibilità aggiunta' AND utente_id = 3"), 'resta nel registro');

        $corpo = $this->come(3, 'Microscopio')->corpo();
        self::assertStringContainsString('Indisponibilità aggiunta.', $corpo, 'il messaggio dopo il salvataggio');
        self::assertStringContainsString('08/03/2999', $corpo);
        self::assertStringContainsString('dalle 14:00 alle 16:00', $corpo);
        self::assertStringContainsString('Taratura dello strumento', $corpo);
        self::assertStringContainsString('Rita Referente', $corpo, 'chi l\'ha messa');
    }

    public function testConUnErroreSiRiapreIlModuloConQuelloCheEraScrittoENienteSiSalva(): void
    {
        $soloInizio = $this->aggiungi(3, 'Microscopio', ['alle' => '', 'motivo' => 'Scritto con cura <b>']);
        self::assertSame(422, $soloInizio->codice());
        self::assertStringContainsString('ora di inizio e quella di fine', $soloInizio->corpo());
        self::assertStringContainsString('value="Scritto con cura &lt;b&gt;"', $soloInizio->corpo(), 'il testo non si perde, ed è escapato');
        self::assertStringContainsString('value="2999-03-08"', $soloInizio->corpo());

        $senzaMotivo = $this->aggiungi(3, 'Microscopio', ['motivo' => '  ']);
        self::assertSame(422, $senzaMotivo->codice());
        self::assertStringContainsString('Scrivi il motivo', $senzaMotivo->corpo());

        $alContrario = $this->aggiungi(3, 'Microscopio', ['dalle' => '16:00', 'alle' => '14:00']);
        self::assertSame(422, $alContrario->codice());

        self::assertSame(0, $this->chiusure());
    }

    public function testUnEstraneoNonScriveNienteNeppureConUnPostFattoAMano(): void
    {
        $r = $this->aggiungi(4, 'Microscopio');
        self::assertSame(403, $r->codice());
        self::assertSame(0, $this->chiusure());

        $this->db->esegui("INSERT INTO risorse_chiusure (pagina_id, risorsa_id, dal, al, motivo) VALUES (1, ?, '2999-03-08', '2999-03-08', 'Mia')", [$this->ris['Microscopio']]);
        $this->come(4, 'Microscopio', 'POST', ['azione' => 'togli', 'chiusura' => (int) $this->db->valore('SELECT MAX(id) FROM risorse_chiusure')]);
        self::assertSame(1, $this->chiusure(), 'non toglie');

        $p = $this->db->inserisci("INSERT INTO prenotazioni_risorse (risorsa_id, utente_id, nome, cognome, email, inizio, fine, stato, codice) VALUES (?, 4, 'Ugo', 'Estraneo', 'ugo@x.it', '2999-03-08 15:00:00', '2999-03-08 16:00:00', 'confermata', 'X')", [$this->ris['Microscopio']]);
        $this->come(4, 'Microscopio', 'POST', ['azione' => 'annulla', 'prenotazione' => $p]);
        self::assertSame('confermata', $this->db->valore('SELECT stato FROM prenotazioni_risorse WHERE id = ?', [$p]));
        self::assertSame([], $this->mailer->inviate);
    }

    public function testDopoIlSalvataggioSiElencanoLePrenotazioniCoperteESiAnnullanoUnaAUna(): void
    {
        $dentro = $this->db->inserisci("INSERT INTO prenotazioni_risorse (risorsa_id, utente_id, nome, cognome, email, inizio, fine, motivo, stato, codice) VALUES (?, 4, 'Ugo', 'Estraneo', 'ugo@x.it', '2999-03-08 15:00:00', '2999-03-08 16:00:00', 'Misure al SEM', 'confermata', 'DENTRO')", [$this->ris['Microscopio']]);
        $inAttesa = $this->db->inserisci("INSERT INTO prenotazioni_risorse (risorsa_id, utente_id, nome, cognome, email, inizio, fine, motivo, stato, codice) VALUES (?, 6, 'Dario', 'Docente', 'dario@x.it', '2999-03-08 14:00:00', '2999-03-08 15:00:00', 'Tesi', 'da_approvare', 'ATTESA')", [$this->ris['Microscopio']]);
        $fuori = $this->db->inserisci("INSERT INTO prenotazioni_risorse (risorsa_id, utente_id, nome, cognome, email, inizio, fine, motivo, stato, codice) VALUES (?, 4, 'Ugo', 'Estraneo', 'ugo@x.it', '2999-03-08 16:00:00', '2999-03-08 17:00:00', 'Dopo', 'confermata', 'FUORI')", [$this->ris['Microscopio']]);

        $r = $this->aggiungi(3, 'Microscopio');

        $cid = (int) $this->db->valore('SELECT MAX(id) FROM risorse_chiusure');
        self::assertSame(303, $r->codice());
        self::assertSame('risorsa_gestisci.php?id=' . $this->ris['Microscopio'] . '&chiusura=' . $cid . '#coperte', $r->intestazione('Location'), 'si torna all\'elenco delle coperte');
        // l'elenco, e nessuna cancellazione automatica
        $corpo = $this->come(3, 'Microscopio', 'GET', [], ['chiusura' => $cid])->corpo();
        self::assertStringContainsString('Ci sono già 2 prenotazioni', $corpo);
        self::assertStringContainsString('Ugo Estraneo', $corpo);
        self::assertStringContainsString('Misure al SEM', $corpo);
        self::assertStringContainsString('Dario Docente', $corpo);
        self::assertStringNotContainsString('FUORI', $corpo, 'la 16-17 non è coperta');
        self::assertSame(['confermata', 'da_approvare', 'confermata'], array_column($this->db->righe('SELECT stato FROM prenotazioni_risorse ORDER BY id'), 'stato'));
        self::assertSame([], $this->mailer->inviate);

        // annulla una, con la nota
        $a = $this->come(3, 'Microscopio', 'POST', ['azione' => 'annulla', 'prenotazione' => $dentro, 'chiusura' => $cid, 'nota' => 'Strumento fermo']);
        self::assertSame(303, $a->codice());
        self::assertSame('risorsa_gestisci.php?id=' . $this->ris['Microscopio'] . '&chiusura=' . $cid . '#coperte', $a->intestazione('Location'));
        self::assertSame('annullata', $this->db->valore('SELECT stato FROM prenotazioni_risorse WHERE id = ?', [$dentro]));
        self::assertSame('Strumento fermo', $this->db->valore('SELECT nota_gestore FROM prenotazioni_risorse WHERE id = ?', [$dentro]));
        self::assertSame('da_approvare', $this->db->valore('SELECT stato FROM prenotazioni_risorse WHERE id = ?', [$inAttesa]), 'le altre restano');
        self::assertSame(['ugo@x.it'], array_column($this->mailer->inviate, 'a'), 'l\'email di annullamento a chi aveva prenotato');
        self::assertSame(1, (int) $this->db->valore("SELECT COUNT(*) FROM log_attivita WHERE utente_id = 3 AND azione LIKE 'Risorsa: prenotazione annullata%'"));

        $dopo = $this->come(3, 'Microscopio', 'GET', [], ['chiusura' => $cid])->corpo();
        self::assertStringContainsString('Prenotazione annullata', $dopo);
        self::assertStringContainsString('Ci sono già 1 prenotazioni', str_replace('C\'è già una prenotazione', 'Ci sono già 1 prenotazioni', $dopo), 'ne resta una');
        self::assertStringNotContainsString('Misure al SEM', $dopo);

        // quando le annulla tutte, la pagina lo dice
        $this->come(3, 'Microscopio', 'POST', ['azione' => 'annulla', 'prenotazione' => $inAttesa, 'chiusura' => $cid]);
        self::assertStringContainsString('non ci sono (più) prenotazioni da annullare', $this->come(3, 'Microscopio', 'GET', [], ['chiusura' => $cid])->corpo());
    }

    public function testDaQuiNonSiAnnullaUnaPrenotazioneDiUnaltraRisorsa(): void
    {
        $altra = $this->db->inserisci("INSERT INTO prenotazioni_risorse (risorsa_id, utente_id, nome, cognome, email, inizio, fine, stato, codice) VALUES (?, 4, 'Ugo', 'Estraneo', 'ugo@x.it', '2999-03-08 15:00:00', '2999-03-08 16:00:00', 'confermata', 'LASER')", [$this->ris['Laser']]);

        $r = $this->come(3, 'Microscopio', 'POST', ['azione' => 'annulla', 'prenotazione' => $altra]);   // Rita è referente solo del microscopio

        self::assertSame(303, $r->codice());
        self::assertSame('confermata', $this->db->valore('SELECT stato FROM prenotazioni_risorse WHERE id = ?', [$altra]));
        self::assertSame([], $this->mailer->inviate);
        self::assertStringContainsString('non trovata per questa risorsa', $this->come(3, 'Microscopio')->corpo());
    }

    public function testSiTogliUnaIndisponibilitaDellaRisorsaMaNonQuellaDellArea(): void
    {
        $this->aggiungi(3, 'Microscopio');
        $mia = (int) $this->db->valore('SELECT MAX(id) FROM risorse_chiusure');
        $this->db->esegui("INSERT INTO risorse_chiusure (pagina_id, risorsa_id, dal, al, motivo) VALUES (1, NULL, '2999-04-01', '2999-04-01', 'Dell''area')");
        $dellArea = (int) $this->db->valore('SELECT MAX(id) FROM risorse_chiusure');

        $this->come(3, 'Microscopio', 'POST', ['azione' => 'togli', 'chiusura' => $dellArea]);
        self::assertSame(2, $this->chiusure(), 'quella di tutta l\'area resta');

        $this->come(3, 'Microscopio', 'POST', ['azione' => 'togli', 'chiusura' => $mia]);
        self::assertSame(1, $this->chiusure());
        self::assertSame(1, (int) $this->db->valore("SELECT COUNT(*) FROM log_attivita WHERE azione = 'Risorsa: indisponibilità tolta'"));
    }

    public function testIlNucleoPretendeIlTokenPrimaDiCostruireLaPagina(): void
    {
        $rotta = array_values(array_filter(Rotte::elenco(), static fn (Rotta $x): bool => $x->percorso === 'risorsa_gestisci'));
        self::assertCount(1, $rotta, 'la rotta c\'è nella tabella');
        $sempreSi = new class implements ControlloAccesso {
            public function verifica(Rotta $rotta, Richiesta $richiesta): bool|Risposta
            {
                return true;   // l'accesso alle pagine pubbliche lo decide la pagina: qui si prova il token
            }
        };
        $nucleo = new Nucleo($this->c, $rotta, $sempreSi, $this->csrf(), $this->c->get(Flash::class), RADICE_SITO);
        $this->sessione->dati = ['utente_id' => 3];
        $id = $this->ris['Microscopio'];
        $campi = ['azione' => 'aggiungi', 'id' => $id, 'dal' => '2999-03-08', 'al' => '', 'dalle' => '', 'alle' => '', 'motivo' => 'Ferie'];

        $guscio = $nucleo->trovaPerFile(RADICE_SITO . '/pagine/risorsa_gestisci.php');   // la strada del guscio: Nucleo::serviFile(__FILE__)
        self::assertNotNull($guscio, 'il guscio pagine/risorsa_gestisci.php ha la sua rotta');
        $senza = $nucleo->serviRotta($guscio, Richiesta::finta('POST', '/risorsa_gestisci.php', ['id' => $id], $campi));
        self::assertSame(403, $senza->codice());
        $sbagliato = $nucleo->serviRotta($guscio, Richiesta::finta('POST', '/risorsa_gestisci.php', ['id' => $id], $campi + ['csrf_token' => 'sbagliato']));
        self::assertSame(403, $sbagliato->codice());
        self::assertSame(0, $this->chiusure(), 'senza il token giusto non si salva niente');

        $buono = $nucleo->serviRotta($guscio, Richiesta::finta('POST', '/risorsa_gestisci.php', ['id' => $id], $campi + ['csrf_token' => $this->csrf()->token()]));
        self::assertSame(303, $buono->codice());
        self::assertSame(1, $this->chiusure());
    }

    // ───────────────────────────── R2: scheda, orari, regole, campi ─────────────────────────────

    /** @return array<string, mixed> la riga della risorsa com'è nel database */
    private function riga2(string $risorsa): array
    {
        return $this->db->riga('SELECT * FROM risorse WHERE id = ?', [$this->ris[$risorsa]]) ?? [];
    }

    private function salvaSezione(int $utenteId, string $risorsa, string $sezione, array $campi): Risposta
    {
        return $this->come($utenteId, $risorsa, 'POST', ['azione' => $sezione] + $campi);
    }

    public function testLaPaginaMostraLeQuattroSezioniConIDatiAttuali(): void
    {
        $this->db->esegui("UPDATE risorse SET descrizione = 'Misure SEM', capienza = 2, colore = '#1D4ED8', durata_slot = 30, accesso = 'docenti', approvazione = 1, campi_json = ? WHERE id = ?",
            [json_encode([['etichetta' => 'Tipo di analisi', 'tipo' => 'select', 'opzioni' => 'EDS, EBSD', 'obbligatorio' => true, 'aiuto' => 'Scegli']], JSON_UNESCAPED_UNICODE), $this->ris['Microscopio']]);

        $corpo = $this->come(3, 'Microscopio')->corpo();

        foreach (['id="scheda"', 'id="orari"', 'id="regole"', 'id="campi"'] as $ancora) {
            self::assertStringContainsString($ancora, $corpo);
        }
        self::assertStringContainsString('value="Microscopio"', $corpo);
        self::assertStringContainsString('Misure SEM</textarea>', $corpo);
        self::assertStringContainsString('name="dalle_1_1" value="09:00"', $corpo, 'la griglia degli orari: il parziale condiviso col pannello');
        self::assertStringContainsString('name="alle_1_2" value="18:00"', $corpo);
        self::assertStringContainsString('<option value="30" selected>30 min</option>', $corpo);
        self::assertStringContainsString('<option value="docenti" selected>', $corpo);
        self::assertStringContainsString('value="Tipo di analisi"', $corpo, 'l\'editor dei campi: il parziale condiviso col pannello');
        self::assertStringContainsString('value="EDS, EBSD"', $corpo);
        self::assertStringContainsString('<script nonce=', $corpo, 'lo script dell\'editor col nonce');
        self::assertStringNotContainsString('onclick=', $corpo);
        self::assertStringNotContainsString('name="referente"', $corpo, 'referenti, tipo ed email restano del pannello');
        self::assertStringNotContainsString('name="email_notifiche"', $corpo);
        self::assertStringNotContainsString('name="tipo"', $corpo);
    }

    public function testIlReferenteSalvaSchedaRegoleOrariECampiUnaSezioneAllaVolta(): void
    {
        $id = $this->ris['Microscopio'];

        $r = $this->salvaSezione(3, 'Microscopio', 'scheda', ['nome' => 'Microscopio SEM', 'descrizione' => '<b>Misure</b> al SEM', 'luogo' => 'Cubo 5', 'capienza' => '3', 'colore' => '#aa00bb', 'attiva' => 'on']);
        self::assertSame(303, $r->codice());
        self::assertSame('risorsa_gestisci.php?id=' . $id . '#scheda', $r->intestazione('Location'));
        $x = $this->riga2('Microscopio');
        self::assertSame(['Microscopio SEM', 'Misure al SEM', 'Cubo 5', 3, '#AA00BB', 1], [$x['nome'], $x['descrizione'], $x['luogo'], (int) $x['capienza'], $x['colore'], (int) $x['attiva']]);
        self::assertSame(60, (int) $x['durata_slot'], 'la scheda non tocca le regole');
        self::assertStringContainsString('Scheda salvata.', $this->come(3, 'Microscopio')->corpo());

        $r = $this->salvaSezione(3, 'Microscopio', 'regole', ['durata_slot' => '30', 'max_slot' => '99', 'anticipo_ore' => '-5', 'max_giorni' => '1000', 'accesso' => 'docenti', 'approvazione' => 'on', 'chiede_motivo' => 'on']);
        self::assertSame('risorsa_gestisci.php?id=' . $id . '#regole', $r->intestazione('Location'));
        $x = $this->riga2('Microscopio');
        self::assertSame([30, 12, 0, 365, 'docenti', 1, 0, 1], [(int) $x['durata_slot'], (int) $x['max_slot'], (int) $x['anticipo_ore'], (int) $x['max_giorni'], $x['accesso'], (int) $x['approvazione'], (int) $x['ripetizione'], (int) $x['chiede_motivo']],
            'valori fuori misura riportati ai limiti, caselle assenti = 0');
        self::assertSame(['Microscopio SEM', 1], [$x['nome'], (int) $x['attiva']], 'le regole non toccano la scheda: «prenotabile» resta com\'era');

        $r = $this->salvaSezione(3, 'Microscopio', 'orari', ['dalle_1_1' => '08:00', 'alle_1_1' => '12:00', 'dalle_2_1' => '15:00', 'alle_2_1' => '09:00', 'dalle_3_1' => '10:00', 'alle_3_1' => '11:00', 'dalle_3_2' => '14:00', 'alle_3_2' => '16:00']);
        self::assertSame('risorsa_gestisci.php?id=' . $id . '#orari', $r->intestazione('Location'));
        self::assertSame([[1, '08:00:00', '12:00:00'], [3, '10:00:00', '11:00:00'], [3, '14:00:00', '16:00:00']],
            array_map(static fn (array $o): array => [(int) $o['giorno'], $o['dalle'], $o['alle']], $this->db->righe('SELECT giorno, dalle, alle FROM risorse_orari WHERE risorsa_id = ? ORDER BY giorno, dalle', [$id])), 'le vecchie fasce sostituite, quella al contrario no');
        $dopo = $this->come(3, 'Microscopio')->corpo();
        self::assertStringContainsString('Orari salvati.', $dopo);
        self::assertStringContainsString('Orari ignorati perché incompleti o al contrario: Martedì, fascia 1.', $dopo, 'l\'avviso come nel pannello');
        self::assertSame(30, (int) $this->riga2('Microscopio')['durata_slot'], 'gli orari non toccano le regole');

        $r = $this->salvaSezione(3, 'Microscopio', 'campi', ['c_etichetta' => ['Tipo di analisi', '', 'Gruppo'], 'c_tipo' => ['select', 'text', 'text'], 'c_opzioni' => ['EDS, EBSD', '', ''], 'c_obbl' => ['1', '0', '0'], 'c_aiuto' => ['Scegli', '', '']]);
        self::assertSame('risorsa_gestisci.php?id=' . $id . '#campi', $r->intestazione('Location'));
        $campi = json_decode((string) $this->riga2('Microscopio')['campi_json'], true);
        self::assertSame(['Tipo di analisi', 'Gruppo'], array_column($campi, 'etichetta'), 'la riga vuota si scarta');
        self::assertSame([true, false], array_column($campi, 'obbligatorio'));
        self::assertSame('EDS, EBSD', $campi[0]['opzioni']);

        self::assertSame(4, (int) $this->db->valore("SELECT COUNT(*) FROM log_attivita WHERE utente_id = 3 AND azione IN ('Risorsa: scheda salvata', 'Risorsa: regole di prenotazione salvate', 'Risorsa: orari salvati', 'Risorsa: campi della prenotazione salvati')"), 'ogni salvataggio nel registro');
        self::assertStringContainsString('value="Tipo di analisi"', $this->come(3, 'Microscopio')->corpo(), 'e il modulo di prenotazione di oggi li legge: stessi campi del pannello');
    }

    public function testUnPostConAreaTipoReferentiEEmailNonLiCambia(): void
    {
        $this->db->esegui("UPDATE risorse SET referente = 'Dott. Rossi', email_notifiche = 'lab@x.it', persona_id = 'P-DOC' WHERE id = ?", [$this->ris['Microscopio']]);
        $prima = $this->riga2('Microscopio');
        $responsabiliPrima = $this->db->righe('SELECT * FROM risorse_responsabili ORDER BY id');
        $intrusi = ['pagina_id' => '2', 'tipo' => 'veicolo', 'referente' => 'Mario Intruso', 'email_notifiche' => 'intruso@x.it', 'persona_id' => 'P-INTRUSO', 'ufficio' => '99',
            'responsabili' => ['P-X'], 'aggiungi_responsabile' => '1', 'ufficio_id' => '1', 'elimina_risorsa' => (string) $this->ris['Microscopio'], 'diario_attivo' => '1', 'risorsa_id' => (string) $this->ris['Laser']];

        $this->salvaSezione(3, 'Microscopio', 'scheda', $intrusi + ['nome' => 'Nuovo nome', 'attiva' => 'on']);
        $this->salvaSezione(3, 'Microscopio', 'regole', $intrusi + ['durata_slot' => '45']);
        $this->salvaSezione(3, 'Microscopio', 'orari', $intrusi + ['dalle_1_1' => '08:00', 'alle_1_1' => '09:00']);
        $this->salvaSezione(3, 'Microscopio', 'campi', $intrusi + ['c_etichetta' => ['Domanda'], 'c_tipo' => ['text']]);

        $dopo = $this->riga2('Microscopio');
        foreach (['pagina_id', 'tipo', 'referente', 'email_notifiche', 'persona_id', 'ufficio', 'diario_attivo'] as $campo) {
            self::assertSame($prima[$campo], $dopo[$campo], "«{$campo}» non si cambia da qui");
        }
        self::assertSame(['Nuovo nome', 45], [$dopo['nome'], (int) $dopo['durata_slot']], 'quello della sezione sì');
        self::assertSame($responsabiliPrima, $this->db->righe('SELECT * FROM risorse_responsabili ORDER BY id'), 'nessun referente cambia');
        self::assertSame(1, (int) $this->db->valore('SELECT COUNT(*) FROM risorse WHERE id = ?', [$this->ris['Microscopio']]), 'nessuna eliminazione');
        self::assertSame($this->riga('Laser')['nome'], $this->riga2('Laser')['nome'], 'e l\'altra risorsa non si tocca');
        self::assertSame(0, (int) $this->db->valore('SELECT COUNT(*) FROM risorse_orari WHERE risorsa_id = ? AND giorno = 7', [$this->ris['Laser']]));
    }

    public function testUnEstraneoOUnReferenteDiUnAltraRisorsaNonSalvaNiente(): void
    {
        $prima = $this->riga2('Microscopio');
        $orariPrima = $this->db->righe('SELECT * FROM risorse_orari WHERE risorsa_id = ? ORDER BY id', [$this->ris['Microscopio']]);

        foreach ([[4, 'Ugo estraneo'], [0, 'non collegato']] as [$chi, $descr]) {
            self::assertContains($this->salvaSezione($chi, 'Microscopio', 'scheda', ['nome' => 'Rubata', 'attiva' => 'on'])->codice(), [302, 403], $descr);
        }
        self::assertSame(403, $this->salvaSezione(4, 'Microscopio', 'regole', ['durata_slot' => '10'])->codice());
        self::assertSame(403, $this->salvaSezione(4, 'Microscopio', 'orari', ['dalle_1_1' => '01:00', 'alle_1_1' => '02:00'])->codice());
        self::assertSame(403, $this->salvaSezione(4, 'Microscopio', 'campi', ['c_etichetta' => ['Spia'], 'c_tipo' => ['text']])->codice());
        self::assertSame(403, $this->salvaSezione(3, 'Laser', 'scheda', ['nome' => 'Non è sua', 'attiva' => 'on'])->codice(), 'Rita è referente del microscopio, non del laser');

        self::assertSame($prima, $this->riga2('Microscopio'));
        self::assertSame($orariPrima, $this->db->righe('SELECT * FROM risorse_orari WHERE risorsa_id = ? ORDER BY id', [$this->ris['Microscopio']]));
        self::assertSame('Laser', $this->riga2('Laser')['nome']);
        self::assertSame(0, (int) $this->db->valore("SELECT COUNT(*) FROM log_attivita WHERE azione LIKE 'Risorsa: %salvat%'"));
    }

    public function testIlGestoreDellAreaSalvaLeSezioniDiUnaRisorsaCheNonSegue(): void
    {
        $r = $this->salvaSezione(2, 'Laser', 'regole', ['durata_slot' => '120', 'max_slot' => '2']);   // Gino gestisce l'area dei laboratori, non è referente del laser

        self::assertSame(303, $r->codice());
        self::assertSame(120, (int) $this->riga2('Laser')['durata_slot']);
        self::assertSame(403, $this->salvaSezione(2, 'Aula magna', 'regole', ['durata_slot' => '10'])->codice(), 'ma non l\'altra area');
    }

    public function testSenzaNomeLaSchedaNonSiSalvaESiRiapreConQuelloCheEraScritto(): void
    {
        $r = $this->salvaSezione(3, 'Microscopio', 'scheda', ['nome' => '   ', 'descrizione' => 'Testo lungo scritto con cura <i>', 'luogo' => 'Cubo 9']);

        self::assertSame(422, $r->codice());
        self::assertStringContainsString('Il nome è obbligatorio.', $r->corpo());
        self::assertStringContainsString('Testo lungo scritto con cura &lt;i&gt;</textarea>', $r->corpo(), 'il testo non si perde, ed è escapato');
        self::assertStringContainsString('value="Cubo 9"', $r->corpo());
        self::assertSame('Microscopio', $this->riga2('Microscopio')['nome']);
        self::assertSame('Cubo 4B', $this->riga2('Microscopio')['luogo']);
    }

    public function testLaNotaDellAnnullamentoArrivaNellEmailEsiSalvaSoloSeAnnullaRiesce(): void
    {
        $p = $this->db->inserisci("INSERT INTO prenotazioni_risorse (risorsa_id, utente_id, nome, cognome, email, inizio, fine, motivo, stato, codice) VALUES (?, 4, 'Ugo', 'Estraneo', 'ugo@x.it', '2999-03-08 15:00:00', '2999-03-08 16:00:00', 'Misure', 'confermata', 'CONNOTA')", [$this->ris['Microscopio']]);

        $this->come(3, 'Microscopio', 'POST', ['azione' => 'annulla', 'prenotazione' => $p, 'nota' => 'Strumento fermo <per> manutenzione']);

        self::assertSame(['ugo@x.it'], array_column($this->mailer->inviate, 'a'));
        $corpo = $this->mailer->inviate[0]['corpo'];
        self::assertStringContainsString('Nota di chi gestisce la risorsa: <strong>Strumento fermo &lt;per&gt; manutenzione</strong>', $corpo, 'la nota è nell\'email, escapata');
        self::assertSame('Strumento fermo <per> manutenzione', $this->db->valore('SELECT nota_gestore FROM prenotazioni_risorse WHERE id = ?', [$p]));

        // senza nota: nessuna frase vuota nell'email
        $q = $this->db->inserisci("INSERT INTO prenotazioni_risorse (risorsa_id, utente_id, nome, cognome, email, inizio, fine, stato, codice) VALUES (?, 4, 'Ugo', 'Estraneo', 'ugo2@x.it', '2999-03-09 15:00:00', '2999-03-09 16:00:00', 'confermata', 'SENZANOTA')", [$this->ris['Microscopio']]);
        $this->come(3, 'Microscopio', 'POST', ['azione' => 'annulla', 'prenotazione' => $q, 'nota' => '  ']);
        self::assertStringNotContainsString('Nota di chi gestisce', $this->mailer->inviate[1]['corpo']);

        // un'altra persona la ha già annullata: la nota di chi arriva dopo NON si salva, e nessuna seconda email
        $mail = count($this->mailer->inviate);
        $this->come(3, 'Microscopio', 'POST', ['azione' => 'annulla', 'prenotazione' => $p, 'nota' => 'Nota tardiva']);
        self::assertSame('Strumento fermo <per> manutenzione', $this->db->valore('SELECT nota_gestore FROM prenotazioni_risorse WHERE id = ?', [$p]), 'la nota tardiva non sovrascrive');
        self::assertCount($mail, $this->mailer->inviate);
        self::assertStringContainsString('già stata annullata o gestita', $this->come(3, 'Microscopio')->corpo());
    }

    public function testLaPaginaHaIlCalendarioConINomiEIlCollegamentoGiusto(): void
    {
        $m = $this->ris['Microscopio'];
        $this->db->esegui("INSERT INTO prenotazioni_risorse (risorsa_id, utente_id, nome, cognome, email, inizio, fine, motivo, stato, codice) VALUES (?, 4, 'Ugo', 'Estraneo', 'ugo@x.it', '2026-12-14 09:00:00', '2026-12-14 11:00:00', 'Misure', 'confermata', 'CAL-1')", [$m]);
        $this->db->esegui("INSERT INTO prenotazioni_risorse (risorsa_id, utente_id, nome, cognome, email, inizio, fine, motivo, stato, codice) VALUES (?, 4, 'Ugo', 'Estraneo', 'ugo@x.it', '2026-12-14 09:00:00', '2026-12-14 11:00:00', 'Misure', 'confermata', 'CAL-2')", [$this->ris['Laser']]);

        // Il referente: la sezione c'è in cima, con il nome, e il collegamento porta a «Le mie risorse» (non ha il pannello)
        $r = $this->come(3, 'Microscopio', 'GET', [], ['vista' => 'condensata', 'data' => '2026-12-14']);
        self::assertSame(200, $r->codice());
        self::assertStringContainsString('<section id="calendario"', $r->corpo());
        self::assertLessThan(strpos($r->corpo(), 'id="indisponibilita"'), strpos($r->corpo(), 'id="calendario"'), 'il calendario è in cima');
        self::assertStringContainsString('<a href="#calendario">Calendario</a>', $r->corpo());
        self::assertStringContainsString('09:00–11:00 Estraneo', $r->corpo(), 'chi gestisce la risorsa vede il nome');
        self::assertStringContainsString('href="risorse_responsabile.php#ris' . $m . '"', $r->corpo());
        self::assertStringNotContainsString('CAL-2', $r->corpo(), 'solo la sua risorsa');
        self::assertStringNotContainsString('calRisTipo', $r->corpo(), 'una sola risorsa: niente filtri');
        self::assertStringContainsString('risorsa_gestisci.php?id=' . $m . '&amp;vista=giorno&amp;data=2026-12-15#calendario', $r->corpo(), 'la navigazione resta in questa pagina');

        // Il gestore dell'area: la prenotazione porta all'elenco del pannello, già filtrato sul suo codice
        $g = $this->come(2, 'Microscopio', 'GET', [], ['vista' => 'condensata', 'data' => '2026-12-14']);
        self::assertStringContainsString('href="admin/prenotazioni_risorse.php?p_id=1&amp;modo=elenco&amp;periodo=tutte&amp;q=CAL-1"', $g->corpo());

        // Un'ora libera porta alla prenotazione di quell'ora dalla pagina dell'area (slug «laboratori»)
        $giorno = $this->come(3, 'Microscopio', 'GET', [], ['vista' => 'giorno', 'data' => '2026-12-14']);
        self::assertStringContainsString('href="laboratori.php?risorsa=' . $m . '&amp;dal=2026-12-14&amp;slot=2026-12-14+14%3A00%3A00"', $giorno->corpo());
        self::assertStringNotContainsString('slot=2026-12-14+09%3A00%3A00', $giorno->corpo(), "l'ora occupata no");

        // Una vista o una data sbagliate non rompono la pagina: settimana e oggi
        $x = $this->come(3, 'Microscopio', 'GET', [], ['vista' => '<script>', 'data' => 'ieri']);
        self::assertSame(200, $x->codice());
        self::assertStringContainsString('aria-current="true">Settimana', $x->corpo());
        self::assertStringNotContainsString('<script>alert', $x->corpo());
    }

    // ───────────────────────────── Laboratori a campioni (R4b): la sezione «Richieste» ─────────────────────────────

    private function aRichiesta(string $risorsa = 'Microscopio'): void
    {
        $this->db->esegui("UPDATE risorse SET modalita = 'richiesta' WHERE id = ?", [$this->ris[$risorsa]]);
    }

    private function richiesta(string $codice, string $stato, string $titolo, ?string $consegna = null, string $risorsa = 'Microscopio'): void
    {
        $this->db->esegui(
            "INSERT INTO richieste_risorse (risorsa_id, utente_id, nome, cognome, email, codice, titolo, numero_campioni, stato, consegna_stimata, creata_il, aggiornata_il)
             VALUES (?, 4, 'Ugo', 'Estraneo', 'ugo@x.it', ?, ?, 3, ?, ?, '2026-11-20 10:00:00', '2026-11-20 10:00:00')",
            [$this->ris[$risorsa], $codice, $titolo, $stato, $consegna]
        );
    }

    public function testUnLaboratorioACampioniHaLaSezioneRichiesteConIConteggiENonGliOrari(): void
    {
        $this->aRichiesta();
        $this->richiesta('RQ-GEST0001', 'inviata', 'Acque di falda');
        $this->richiesta('RQ-GEST0002', 'presa_in_carico', 'Suoli agricoli', '2026-12-01');
        $this->richiesta('RQ-GEST0003', 'chiusa', 'Roba vecchia');
        $this->richiesta('RQ-GEST0004', 'inviata', 'Del Laser, non di questa risorsa', null, 'Laser');
        $m = $this->ris['Microscopio'];

        $corpo = $this->come(3, 'Microscopio')->corpo();

        self::assertStringContainsString('<section id="richieste"', $corpo);
        self::assertStringContainsString('<a href="#richieste">Richieste</a>', $corpo);
        self::assertStringContainsString('Acque di falda', $corpo, 'di partenza si vedono le aperte');
        self::assertStringContainsString('Suoli agricoli', $corpo);
        self::assertStringNotContainsString('Roba vecchia', $corpo, 'le chiuse stanno in un altro elenco');
        self::assertStringNotContainsString('Del Laser', $corpo, 'solo le richieste di questa risorsa');
        self::assertStringContainsString('href="richiesta_risorsa.php?c=RQ-GEST0001"', $corpo);
        self::assertStringContainsString('in ritardo', $corpo, 'consegna stimata il 01/12 e non ancora pronta (oggi: 05/12)');
        self::assertMatchesRegularExpression('/Aperte <span class="badge [^"]*">2<\/span>/', $corpo);
        self::assertMatchesRegularExpression('/Inviate <span class="badge [^"]*">1<\/span>/', $corpo);
        self::assertMatchesRegularExpression('/Tutte <span class="badge [^"]*">3<\/span>/', $corpo);
        self::assertStringContainsString('href="risorsa_gestisci.php?id=' . $m . '&amp;gruppo=inviate#richieste"', $corpo);

        // Un laboratorio a richiesta non ha orari né slot: la sezione e il collegamento spariscono, i campi di durata restano (nascosti) per non perdere i valori salvati
        self::assertStringNotContainsString('id="orari"', $corpo);
        self::assertStringNotContainsString('<a href="#orari">Orari</a>', $corpo);
        self::assertStringNotContainsString('name="dalle_1_1"', $corpo);
        self::assertMatchesRegularExpression('/<div class="col-6 col-md-3 d-none"><label[^>]*for="grDur">/', $corpo);
        self::assertStringContainsString('name="durata_slot"', $corpo);
        self::assertStringContainsString('name="max_slot"', $corpo);
        self::assertStringContainsString('name="anticipo_ore"', $corpo);
        self::assertStringContainsString('name="max_giorni"', $corpo);
        self::assertStringContainsString('id="campi"', $corpo, 'le domande da fare a chi chiede restano');
    }

    public function testIlFiltroDellaSezioneRichiesteSiScegliConGruppoEUnoSconosciutoTornaAlleAperte(): void
    {
        $this->aRichiesta();
        $this->richiesta('RQ-GEST0001', 'inviata', 'Acque di falda');
        $this->richiesta('RQ-GEST0002', 'pronta', 'Polveri pronte');
        $this->richiesta('RQ-GEST0003', 'chiusa', 'Roba vecchia');

        $inviate = $this->come(3, 'Microscopio', 'GET', [], ['gruppo' => 'inviate'])->corpo();
        self::assertStringContainsString('Acque di falda', $inviate);
        self::assertStringNotContainsString('Polveri pronte', $inviate);
        self::assertStringContainsString('aria-current="true">Inviate', $inviate);

        $chiuse = $this->come(3, 'Microscopio', 'GET', [], ['gruppo' => 'chiuse'])->corpo();
        self::assertStringContainsString('Roba vecchia', $chiuse);
        self::assertStringNotContainsString('Acque di falda', $chiuse);

        $tutte = $this->come(3, 'Microscopio', 'GET', [], ['gruppo' => 'tutte'])->corpo();
        foreach (['Acque di falda', 'Polveri pronte', 'Roba vecchia'] as $titolo) {
            self::assertStringContainsString($titolo, $tutte);
        }

        $strano = $this->come(3, 'Microscopio', 'GET', [], ['gruppo' => "'; DROP TABLE richieste_risorse; --"]);
        self::assertSame(200, $strano->codice());
        self::assertStringContainsString('aria-current="true">Aperte', $strano->corpo());
        self::assertSame(3, (int) $this->db->valore('SELECT COUNT(*) FROM richieste_risorse'));

        $vuoto = $this->come(3, 'Microscopio', 'GET', [], ['gruppo' => 'in_lavorazione'])->corpo();
        self::assertStringContainsString('Nessuna richiesta in questo elenco.', $vuoto);
    }

    public function testUnaRisorsaAOrarioNonHaLaSezioneRichiesteEHaGliOrari(): void
    {
        $this->richiesta('RQ-GEST0001', 'inviata', 'Acque di falda');   // una richiesta rimasta da prima che passasse a orario: non compare

        $corpo = $this->come(3, 'Microscopio')->corpo();

        self::assertStringNotContainsString('id="richieste"', $corpo);
        self::assertStringNotContainsString('<a href="#richieste">', $corpo);
        self::assertStringNotContainsString('Acque di falda', $corpo);
        self::assertStringContainsString('id="orari"', $corpo);
        self::assertStringContainsString('<a href="#orari">Orari</a>', $corpo);
        self::assertStringNotContainsString('col-6 col-md-3 d-none', $corpo, 'i campi di durata si vedono');
    }

    public function testLaSezioneRichiesteLaVedeSoloChiGestisceLaRisorsa(): void
    {
        $this->aRichiesta();
        $this->richiesta('RQ-GEST0001', 'inviata', 'Acque di falda');

        self::assertStringContainsString('Acque di falda', $this->come(2, 'Microscopio')->corpo(), 'il gestore dell\'area');
        self::assertStringContainsString('Acque di falda', $this->come(1, 'Microscopio')->corpo(), 'l\'amministratore');
        $estraneo = $this->come(4, 'Microscopio');
        self::assertSame(403, $estraneo->codice());
        self::assertStringNotContainsString('Acque di falda', $estraneo->corpo());
    }

    public function testSalvareLeRegoleDiUnLaboratorioACampioniNonAzzeraLaDurata(): void
    {
        $this->aRichiesta();
        $this->db->esegui('UPDATE risorse SET durata_slot = 90, max_slot = 3, anticipo_ore = 5, max_giorni = 120 WHERE id = ?', [$this->ris['Microscopio']]);

        $corpo = $this->come(3, 'Microscopio')->corpo();
        self::assertStringContainsString('name="durata_slot"', $corpo);

        // il modulo rimanda i valori che ha (nascosti): quello che era salvato resta
        $this->salvaSezione(3, 'Microscopio', 'regole', ['durata_slot' => '90', 'max_slot' => '3', 'anticipo_ore' => '5', 'max_giorni' => '120', 'accesso' => 'docenti']);

        $dopo = $this->riga2('Microscopio');
        self::assertSame([90, 3, 5, 120, 'docenti'], [(int) $dopo['durata_slot'], (int) $dopo['max_slot'], (int) $dopo['anticipo_ore'], (int) $dopo['max_giorni'], $dopo['accesso']]);
        self::assertSame('richiesta', $dopo['modalita'], 'e il modo di prenotare non cambia da qui');
    }

    // ───────────────────────────── Servizi e analisi (R8) ─────────────────────────────

    /** @return array<string, mixed> il modulo dei servizi come lo manda il browser (righe parallele) */
    private static function moduloServizi(array $righe, array $extra = []): array
    {
        $m = ['azione' => 'servizi', 'sv_id' => [], 'sv_nome' => [], 'sv_descr' => [], 'sv_max' => [], 'sv_giorni' => [], 'sv_attivo' => []];
        foreach ($righe as $r) {
            $r += ['id' => '0', 'descr' => '', 'max' => '', 'giorni' => '', 'attivo' => '1'];
            $m['sv_id'][] = (string) $r['id'];
            $m['sv_nome'][] = $r['nome'];
            $m['sv_descr'][] = $r['descr'];
            $m['sv_max'][] = (string) $r['max'];
            $m['sv_giorni'][] = (string) $r['giorni'];
            $m['sv_attivo'][] = (string) $r['attivo'];
        }

        return $m + $extra;
    }

    /** @return list<string> i nomi dei servizi di una risorsa, nell'ordine */
    private function nomiServizi(string $risorsa): array
    {
        return array_column($this->db->righe('SELECT nome FROM risorse_servizi WHERE risorsa_id = ? ORDER BY ordine, id', [$this->ris[$risorsa]]), 'nome');
    }

    public function testIlReferenteVedeLaSezioneServiziESalvaLaLista(): void
    {
        $pagina = $this->come(3, 'Microscopio')->corpo();
        self::assertStringContainsString('id="servizi"', $pagina);
        self::assertStringContainsString('href="#servizi"', $pagina, 'la voce nel menu della pagina');
        self::assertStringContainsString('Aggiungi un servizio', $pagina);
        self::assertStringContainsString('name="chiede_campioni"', $pagina, 'un laboratorio a orario può chiedere i campioni');
        self::assertMatchesRegularExpression('/<script nonce="[^"]+">/', $pagina);

        $r = $this->come(3, 'Microscopio', 'POST', self::moduloServizi([['nome' => 'Analisi XRF', 'max' => 5, 'giorni' => 10, 'descr' => 'Fluorescenza'], ['nome' => 'Diffrazione']], ['chiede_campioni' => '1']));

        self::assertSame(303, $r->codice());
        self::assertSame('risorsa_gestisci.php?id=' . $this->ris['Microscopio'] . '#servizi', $r->intestazione('Location'));
        self::assertSame(['Analisi XRF', 'Diffrazione'], $this->nomiServizi('Microscopio'));
        self::assertSame(1, (int) $this->riga('Microscopio')['chiede_campioni']);
        self::assertStringContainsString('Servizi e analisi salvati', $this->c->get(Flash::class)->html());
        self::assertSame(1, (int) $this->db->valore("SELECT COUNT(*) FROM log_attivita WHERE azione = 'Risorsa: servizi e analisi salvati' AND utente_id = 3"), 'resta nel registro');

        $dopo = $this->come(3, 'Microscopio')->corpo();
        self::assertStringContainsString('value="Analisi XRF"', $dopo);
        self::assertStringContainsString('value="Fluorescenza"', $dopo);
        self::assertStringContainsString('id="svChiedeCampioni" name="chiede_campioni" value="1" checked', $dopo);
    }

    public function testUnErroreNeiServiziRiapreLaSezioneConQuelloCheEraScrittoESenzaSalvare(): void
    {
        $this->come(3, 'Microscopio', 'POST', self::moduloServizi([['nome' => 'Analisi XRF']]));

        $r = $this->come(3, 'Microscopio', 'POST', self::moduloServizi([['nome' => 'Nuova <b>voce</b>', 'max' => 'molti'], ['nome' => 'Altra', 'giorni' => 1000]]));

        self::assertSame(422, $r->codice());
        self::assertStringContainsString('quantità massima', $r->corpo());
        self::assertStringContainsString('giorni lavorativi', $r->corpo());
        self::assertStringContainsString('value="Nuova &lt;b&gt;voce&lt;/b&gt;"', $r->corpo(), 'quello che era scritto torna, escapato');
        self::assertStringContainsString('value="molti"', $r->corpo());
        self::assertStringNotContainsString('Nuova <b>voce</b>', $r->corpo());
        self::assertSame(['Analisi XRF'], $this->nomiServizi('Microscopio'), 'con un errore non cambia niente');
    }

    public function testChiNonGestisceNonCambiaIServiziNeConUnPostAMano(): void
    {
        foreach ([[4, 'Microscopio'], [3, 'Laser'], [0, 'Microscopio']] as [$chi, $ris]) {
            $r = $this->come($chi, $ris, 'POST', self::moduloServizi([['nome' => 'Intruso']]));
            self::assertContains($r->codice(), [302, 403], "utente $chi su $ris");
        }
        self::assertSame([], $this->nomiServizi('Microscopio'));
        self::assertSame([], $this->nomiServizi('Laser'));
    }

    public function testSiCopiaDaUnAltraRisorsaDellaStessaAreaMaNonDiUnAltraArea(): void
    {
        $this->come(2, 'Laser', 'POST', self::moduloServizi([['nome' => 'Analisi XRF', 'max' => 5], ['nome' => 'Diffrazione']]));
        $this->come(1, 'Aula magna', 'POST', self::moduloServizi([['nome' => 'Dell\'altra area']]));
        $pagina = $this->come(3, 'Microscopio')->corpo();
        self::assertStringContainsString('Copia i servizi da', $pagina);
        self::assertStringContainsString('<option value="' . $this->ris['Laser'] . '">Laser</option>', $pagina);
        self::assertStringNotContainsString('Aula magna', $pagina, 'le risorse di un\'altra area non si offrono');

        $dellaltra = $this->come(3, 'Microscopio', 'POST', ['azione' => 'copia_servizi', 'da_risorsa' => (string) $this->ris['Aula magna']]);
        self::assertSame(303, $dellaltra->codice());
        self::assertSame([], $this->nomiServizi('Microscopio'), 'un POST a mano con una risorsa di un\'altra area non copia');

        $r = $this->come(3, 'Microscopio', 'POST', ['azione' => 'copia_servizi', 'da_risorsa' => (string) $this->ris['Laser']]);

        self::assertSame(303, $r->codice());
        self::assertSame(['Analisi XRF', 'Diffrazione'], $this->nomiServizi('Microscopio'));
        self::assertStringContainsString('Servizi copiati', $this->c->get(Flash::class)->html());
    }

    public function testUnMezzoNonHaLaSezioneServiziENonLiAccetta(): void
    {
        $this->db->esegui("UPDATE risorse SET modalita = 'periodo' WHERE id = ?", [$this->ris['Microscopio']]);

        self::assertStringNotContainsString('id="servizi"', $this->come(3, 'Microscopio')->corpo());

        $r = $this->come(3, 'Microscopio', 'POST', self::moduloServizi([['nome' => 'Lavaggio']]));
        self::assertSame(422, $r->codice());
        self::assertStringContainsString('mezzo', $r->corpo());
        self::assertSame([], $this->nomiServizi('Microscopio'));
    }

    public function testInUnLaboratorioARichiestaNonCeLInterruttoreDeiCampioni(): void
    {
        $this->db->esegui("UPDATE risorse SET modalita = 'richiesta' WHERE id = ?", [$this->ris['Microscopio']]);

        $corpo = $this->come(3, 'Microscopio')->corpo();

        self::assertStringContainsString('id="servizi"', $corpo);
        self::assertStringNotContainsString('name="chiede_campioni"', $corpo, 'la richiesta a campioni li chiede già sempre');
    }

    // ───────────────────────────── D1: diario di bordo e ritiro (v170) ─────────────────────────────

    /** @return array{0: int, 1: int} diario_attivo, ritiro_riconsegna */
    private function interruttori(string $risorsa): array
    {
        $r = $this->db->riga('SELECT diario_attivo, ritiro_riconsegna FROM risorse WHERE id = ?', [$this->ris[$risorsa]]) ?? [];

        return [(int) $r['diario_attivo'], (int) $r['ritiro_riconsegna']];
    }

    public function testUnMezzoHaIDueInterruttoriCheSiSalvanoIndipendenti(): void
    {
        $this->ris['Panda'] = $this->risorsa(self::AREA1, 'Panda', 'veicolo');

        $pagina = $this->come(2, 'Panda')->corpo();
        self::assertStringContainsString('id="mezzo"', $pagina);
        self::assertStringContainsString('Diario di bordo obbligatorio', $pagina);
        self::assertStringContainsString('finché non lo fa non può prenotare di nuovo e riceve un promemoria al giorno', $pagina);
        self::assertStringContainsString('Chi prenota segna quando prende il mezzo e quando lo riporta, con i km.', $pagina);

        $r = $this->come(2, 'Panda', 'POST', ['azione' => 'mezzo', 'diario_attivo' => '1']);
        self::assertSame(303, $r->codice());
        self::assertSame('risorsa_gestisci.php?id=' . $this->ris['Panda'] . '#mezzo', $r->intestazione('Location'));
        self::assertSame([1, 0], $this->interruttori('Panda'));
        self::assertSame(1, (int) $this->db->valore("SELECT COUNT(*) FROM log_attivita WHERE azione = 'Risorsa: diario di bordo e ritiro configurati' AND utente_id = 2"), 'resta nel registro');

        $this->come(2, 'Panda', 'POST', ['azione' => 'mezzo', 'ritiro_riconsegna' => '1']);
        self::assertSame([0, 1], $this->interruttori('Panda'), 'spento uno, acceso l\'altro');
        $dopo = $this->come(2, 'Panda')->corpo();
        self::assertMatchesRegularExpression('/id="gmRit"[^>]*checked/', $dopo, 'la pagina li rilegge');
        self::assertDoesNotMatchRegularExpression('/id="gmDia"[^>]*checked/', $dopo);

        self::assertSame(403, $this->come(4, 'Panda', 'POST', ['azione' => 'mezzo', 'diario_attivo' => '1', 'ritiro_riconsegna' => '1'])->codice(), 'un estraneo no, anche con un POST a mano');
        self::assertSame([0, 1], $this->interruttori('Panda'));
    }

    public function testIlReferenteDiUnMezzoAccendeGliInterruttori(): void
    {
        $this->db->esegui("UPDATE risorse SET modalita = 'periodo' WHERE id = ?", [$this->ris['Microscopio']]);   // Rita è referente del Microscopio: qui fa da mezzo

        $this->come(3, 'Microscopio', 'POST', ['azione' => 'mezzo', 'diario_attivo' => '1', 'ritiro_riconsegna' => '1']);

        self::assertSame([1, 1], $this->interruttori('Microscopio'));
    }

    public function testUnLaboratorioNonHaGliInterruttoriENonLiAccetta(): void
    {
        self::assertStringNotContainsString('id="mezzo"', $this->come(3, 'Microscopio')->corpo());

        $r = $this->come(3, 'Microscopio', 'POST', ['azione' => 'mezzo', 'diario_attivo' => '1', 'ritiro_riconsegna' => '1']);

        self::assertSame(303, $r->codice());
        self::assertSame([0, 0], $this->interruttori('Microscopio'), 'un POST a mano non accende niente');
        self::assertStringContainsString('solo per auto e mezzi', $this->c->get(Flash::class)->html());
    }
}
