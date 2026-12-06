<?php

declare(strict_types=1);

namespace Tests\Integration\Risorse;

use App\Core\Sito;
use App\Infrastructure\Storage\Upload;
use App\Risorse\AllegatiRichieste;
use App\Risorse\ServizioMessaggiPrenotazione;
use App\Risorse\ServizioModificaPrenotazione;
use App\Risorse\ServizioSchedaPrenotazione;
use App\Risorse\ServizioServiziRisorsa;

/**
 * R10: chi gestisce la risorsa MODIFICA la prenotazione dalla scheda (quando, motivo, campioni, servizi, campi) con gli stessi controlli della prenotazione ed email con il prima e il
 * dopo; chi ha prenotato e chi gestisce si scrivono (tabella prenotazioni_risorse_messaggi, file facoltativo, email all'altra parte); la cronologia legge solo quella tabella.
 * «Oggi» = sabato 05/12/2026, ore 09:00. Persone: Ugo (4) prenota, Maria (7) è un'estranea, Gino (2) gestisce l'area 1, Ada (1) è amministratrice, Rita (3) è referente del
 * Microscopio SENZA il permesso di approvare, Gea (5) gestisce l'area 2. Il Microscopio è a orario (slot da 60 minuti, fino a 4, lun-ven 9-13 e 14-18), il Doblò è un mezzo.
 */
final class ModificaPrenotazioneTest extends MezzoPaginaBase
{
    private string $radiceFile = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->radiceFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'modifica_pren_' . bin2hex(random_bytes(4));
        mkdir($this->radiceFile, 0777, true);
        $sito = new Sito($this->radiceFile, 'https://portale.test/eventi');
        $this->c->istanza(Sito::class, $sito);
        $this->c->istanza(AllegatiRichieste::class, new AllegatiRichieste($this->c->get(Upload::class), $sito, false));
    }

    protected function tearDown(): void
    {
        $this->togli($this->radiceFile);
        parent::tearDown();
    }

    /** Una prenotazione del Microscopio scritta nel database: ritorna il codice. */
    private function scrivi(int $utente, string $codice, string $stato = 'confermata', string $inizio = '2026-12-09 10:00:00', string $fine = '2026-12-09 11:00:00', string $risorsa = 'Microscopio'): string
    {
        $u = $this->utente($utente);
        $this->db->esegui(
            'INSERT INTO prenotazioni_risorse (risorsa_id, utente_id, nome, cognome, email, inizio, fine, motivo, stato, codice, creata_il) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$this->ris[$risorsa], $utente, $u['nome'], $u['cognome'], strtolower((string) $u['email']), $inizio, $fine, 'Analisi dei campioni', $stato, $codice, '2026-12-04 15:30:00']
        );

        return $codice;
    }

    /** @return list<array{a: string, oggetto: string, corpo: string, colore: ?string, allegati: array<int, mixed>}> */
    private function email(string $a): array
    {
        return array_values(array_filter($this->mailer->inviate, static fn (array $m): bool => $m['a'] === $a));
    }

    /** I valori del modulo di modifica di una prenotazione a orario (come li scrive la scheda). @param array<string, mixed> $extra */
    private function modulo(array $extra = []): array
    {
        return $extra + ['azione' => 'modifica', 'giorno' => '2026-12-09', 'ora' => '10:00', 'slot' => '1', 'motivo' => 'Analisi dei campioni', 'nota' => ''];
    }

    /** @return array<string, mixed> */
    private function intatta(string $codice): array
    {
        return $this->prenotazioneDi($codice);
    }

    private function messaggiDi(string $codice): int
    {
        return (int) $this->db->valore('SELECT COUNT(*) FROM prenotazioni_risorse_messaggi WHERE prenotazione_id = ?', [$this->prenotazioneDi($codice)['id']]);
    }

    /** Un file come lo darebbe $_FILES. @return array<string, mixed> */
    private function file(string $nome = 'campioni.pdf', ?string $contenuto = null): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'pm');
        file_put_contents($tmp, $contenuto ?? "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");

        return ['name' => $nome, 'type' => 'application/pdf', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => (int) filesize($tmp)];
    }

    // ───────────────────────────── Modificare ─────────────────────────────

    public function testChiGestisceModificaQuandoEMotivoEChiHaPrenotatoRiceveIlPrimaEDopo(): void
    {
        $c = $this->scrivi(4, 'RS-MOD1');
        $this->db->esegui('UPDATE prenotazioni_risorse SET promemoria_inviato = 1 WHERE codice = ?', [$c]);
        $r = $this->paginaScheda(2, $c, 'POST', $this->modulo(['giorno' => '2026-12-10', 'ora' => '11:00', 'slot' => '2', 'motivo' => 'Misure SEM', 'nota' => 'Lo strumento giovedì è libero']));
        self::assertSame(303, $r->codice());
        self::assertSame('prenotazione_risorsa.php?c=RS-MOD1', $r->intestazione('Location'));

        $p = $this->prenotazioneDi($c);
        self::assertSame(['2026-12-10 11:00:00', '2026-12-10 13:00:00', 'Misure SEM', 'confermata'], [$p['inizio'], $p['fine'], $p['motivo'], $p['stato']], 'lo stato non cambia');
        self::assertSame(0, (int) $p['promemoria_inviato'], 'spostata: il promemoria riparte per la data nuova');

        $mail = $this->email('ugo@x.it');
        self::assertCount(1, $mail);
        self::assertSame('Prenotazione modificata: Microscopio', $mail[0]['oggetto']);
        foreach (['Mercoledì 09/12/2026, 10:00–11:00', 'Giovedì 10/12/2026, 11:00–13:00', 'Analisi dei campioni', 'Misure SEM', 'Lo strumento giovedì è libero', 'prenotazione_risorsa.php?c=RS-MOD1'] as $atteso) {
            self::assertStringContainsString($atteso, $mail[0]['corpo'], $atteso);
        }
        self::assertSame([], $this->email('gestore@x.it'), 'chi modifica non riceve un\'email');

        // cronologia: una riga automatica con il prima e il dopo e la nota come messaggio di chi gestisce
        $righe = $this->db->righe('SELECT ruolo, autore, testo FROM prenotazioni_risorse_messaggi WHERE prenotazione_id = ? ORDER BY id', [$p['id']]);
        self::assertSame(['sistema', 'gestore'], array_column($righe, 'ruolo'));
        self::assertStringContainsString('Modificata da Gino Gestore', $righe[0]['testo']);
        self::assertStringContainsString('era «Mercoledì 09/12/2026, 10:00–11:00», ora «Giovedì 10/12/2026, 11:00–13:00»', $righe[0]['testo']);
        self::assertSame('Lo strumento giovedì è libero', $righe[1]['testo']);
        self::assertSame(1, (int) $this->db->valore("SELECT COUNT(*) FROM log_attivita WHERE azione = 'Prenotazione risorsa: modificata' AND dettagli_json LIKE '%RS-MOD1%'"), 'resta nel registro per il controllo');
        $html = $this->paginaScheda(2, $c)->corpo();
        self::assertStringContainsString('Modificata da Gino Gestore', $html);
        self::assertStringContainsString('Lo strumento giovedì è libero', $html);
    }

    public function testNienteDaCambiareNonScriveNiente(): void
    {
        $c = $this->scrivi(4, 'RS-MOD0');
        $r = $this->paginaScheda(2, $c, 'POST', $this->modulo());
        self::assertSame(422, $r->codice());
        self::assertStringContainsString('Non hai cambiato niente', $r->corpo());
        self::assertSame(0, $this->messaggiDi($c));
        self::assertSame([], $this->mailer->inviate);
    }

    public function testSovrapposizioneOrariFuoriGiorniChiusiEPassatoNonScrivonoNiente(): void
    {
        $c = $this->scrivi(4, 'RS-MOD2');
        $this->scrivi(7, 'RS-ALTRA', 'confermata', '2026-12-10 11:00:00', '2026-12-10 12:00:00');
        $prima = $this->intatta($c);

        $casi = [
            'sovrapposta' => [['giorno' => '2026-12-10', 'ora' => '11:00'], 'già prenotata'],
            'sovrapposta a metà' => [['giorno' => '2026-12-10', 'ora' => '10:00', 'slot' => '2'], 'già prenotata'],
            'fuori orario' => [['ora' => '20:00'], 'non sta dentro gli orari'],
            'fuori dai passi' => [['ora' => '10:30'], 'non sta dentro gli orari'],
            'domenica' => [['giorno' => '2026-12-13'], 'non sta dentro gli orari'],
            'passata' => [['giorno' => '2026-12-04'], 'già passato'],
            'troppo lunga' => [['slot' => '9'], 'La durata va da 1 a 4 slot'],
            'senza motivo' => [['motivo' => '  '], 'Indica il motivo'],
        ];
        foreach ($casi as $nome => [$extra, $messaggio]) {
            $r = $this->paginaScheda(2, $c, 'POST', $this->modulo($extra));
            self::assertSame(422, $r->codice(), $nome);
            self::assertStringContainsString($messaggio, $r->corpo(), $nome);
            self::assertSame($prima, $this->intatta($c), "$nome: niente cambia");
        }
        self::assertSame(0, $this->messaggiDi($c));
        self::assertSame([], $this->mailer->inviate);

        // una chiusura (indisponibilità) in quel momento
        $this->db->esegui("INSERT INTO risorse_chiusure (pagina_id, risorsa_id, dal, al, motivo) VALUES (1, ?, '2026-12-11', '2026-12-11', 'Manutenzione')", [$this->ris['Microscopio']]);
        $r = $this->paginaScheda(2, $c, 'POST', $this->modulo(['giorno' => '2026-12-11']));
        self::assertSame(422, $r->codice());
        self::assertStringContainsString('Manutenzione', $r->corpo());
        self::assertSame($prima, $this->intatta($c));
        // e quello che era scritto resta nel modulo
        self::assertStringContainsString('value="2026-12-11"', $r->corpo());
    }

    public function testChiPuoModificareESoloChiGestisceLaRisorsa(): void
    {
        $c = $this->scrivi(4, 'RS-MOD3');
        $tentativo = $this->modulo(['ora' => '14:00']);

        foreach ([4 => 'chi ha prenotato', 7 => 'un\'estranea', 5 => 'il gestore di un\'altra area'] as $uid => $chi) {
            $r = $this->paginaScheda($uid, $c, 'POST', $tentativo);
            self::assertContains($r->codice(), [403, 422], $chi);
            self::assertSame('2026-12-09 10:00:00', $this->prenotazioneDi($c)['inizio'], "$chi: niente cambia");
        }
        self::assertSame(422, $this->paginaScheda(4, $c, 'POST', $tentativo)->codice());
        self::assertSame(403, $this->paginaScheda(7, $c, 'POST', $tentativo)->codice());
        self::assertSame(302, $this->paginaScheda(null, $c, 'POST', $tentativo)->codice());
        self::assertSame('La prenotazione la modifica solo chi gestisce la risorsa. Se sei tu ad averla fatta puoi annullarla e prenotare di nuovo.', $this->c->get(ServizioModificaPrenotazione::class)->modifica($this->utente(4), $c, $tentativo)[0]);

        // il modulo si vede solo a chi può usarlo
        self::assertStringNotContainsString('id="pr-modulo-modifica"', $this->paginaScheda(4, $c)->corpo());
        self::assertStringContainsString('id="pr-modulo-modifica"', $this->paginaScheda(2, $c)->corpo());
        self::assertStringContainsString('id="pr-modulo-modifica"', $this->paginaScheda(1, $c)->corpo(), 'l\'amministratrice');

        // il referente anche senza il permesso di approvare (decide la risorsa, non l'approvazione)
        self::assertSame(303, $this->paginaScheda(3, $c, 'POST', $tentativo)->codice());
        self::assertSame('2026-12-09 14:00:00', $this->prenotazioneDi($c)['inizio']);
    }

    public function testUnaPrenotazioneFinitaAnnullataORifiutataNonSiModifica(): void
    {
        $finita = $this->scrivi(4, 'RS-FINITA', 'confermata', '2026-12-01 10:00:00', '2026-12-01 11:00:00');
        $annullata = $this->scrivi(4, 'RS-ANNU', 'annullata');
        $rifiutata = $this->scrivi(4, 'RS-RIFI', 'rifiutata');
        foreach ([$finita, $annullata, $rifiutata] as $c) {
            $r = $this->paginaScheda(2, $c, 'POST', $this->modulo(['ora' => '14:00', 'giorno' => '2026-12-10']));
            self::assertSame(422, $r->codice(), $c);
            self::assertStringContainsString('finita o non è più attiva', $r->corpo(), $c);
            self::assertStringNotContainsString('id="pr-modulo-modifica"', $this->paginaScheda(2, $c)->corpo(), "$c: niente modulo");
        }
        self::assertSame('2026-12-01 10:00:00', $this->prenotazioneDi($finita)['inizio']);
    }

    public function testServiziCampioniECampiSiModificanoConGliStessiControlliDellaPrenotazione(): void
    {
        $rid = $this->ris['Microscopio'];
        $this->db->esegui('UPDATE risorse SET campi_json = ?, chiede_campioni = 1 WHERE id = ?', [json_encode([['etichetta' => 'Tipo di analisi', 'tipo' => 'text', 'opzioni' => '', 'obbligatorio' => true, 'aiuto' => '']], JSON_UNESCAPED_UNICODE), $rid]);
        $servizi = $this->c->get(ServizioServiziRisorsa::class);
        self::assertSame([], $servizi->salvaDaModulo($this->riga('Microscopio'), [
            'sv_id' => ['0', '0'], 'sv_nome' => ['Analisi XRF', 'Diffrazione'], 'sv_descr' => ['', ''], 'sv_max' => ['20', ''], 'sv_giorni' => ['10', '3'], 'sv_attivo' => ['1', '1'], 'chiede_campioni' => '1',
        ]));
        $xrf = (int) $this->db->valore("SELECT id FROM risorse_servizi WHERE nome = 'Analisi XRF'");
        $dif = (int) $this->db->valore("SELECT id FROM risorse_servizi WHERE nome = 'Diffrazione'");
        $c = $this->scrivi(4, 'RS-MODS');
        $id = (int) $this->prenotazioneDi($c)['id'];
        $servizi->salvaPerPrenotazione($id, [['servizio_id' => $xrf, 'nome' => 'Analisi XRF', 'quantita' => 6, 'giorni' => 10]], 6);
        $this->db->esegui('UPDATE prenotazioni_risorse SET risposte_json = ? WHERE id = ?', [json_encode([['etichetta' => 'Tipo di analisi', 'valore' => 'XRF']], JSON_UNESCAPED_UNICODE), $id]);

        // il modulo si apre con quello che c'è
        $html = $this->paginaScheda(2, $c)->corpo();
        self::assertMatchesRegularExpression('/name="sv_qta\[' . $xrf . '\]"[^>]*value="6"/', $html, 'la quantità di prima');
        self::assertMatchesRegularExpression('/name="sv_scelto\[' . $xrf . '\]"[^>]*checked/', $html);
        self::assertMatchesRegularExpression('/name="numero_campioni"[^>]*value="6"/', $html);
        self::assertStringContainsString('name="campo_c1"', $html);
        self::assertStringContainsString('value="XRF"', $html, 'la risposta di prima');

        // senza scelte, con una quantità oltre il massimo, senza campioni o senza il campo obbligatorio: niente si scrive
        $base = $this->modulo(['sv_scelto' => [$xrf => '1', $dif => '1'], 'sv_qta' => [$xrf => '8', $dif => '2'], 'numero_campioni' => '10', 'campo_c1' => 'ICP']);
        foreach ([['sv_scelto' => [], 'sv_qta' => []], ['sv_qta' => [$xrf => '99', $dif => '2']], ['numero_campioni' => 'tanti'], ['campo_c1' => '']] as $i => $guasto) {
            $r = $this->paginaScheda(2, $c, 'POST', $guasto + $base);
            self::assertSame(422, $r->codice(), "caso $i");
            self::assertSame(6, (int) $this->prenotazioneDi($c)['numero_campioni'], "caso $i: niente cambia");
        }
        self::assertSame(1, (int) $this->db->valore('SELECT COUNT(*) FROM risorse_servizi_scelti WHERE prenotazione_id = ?', [$id]));
        self::assertSame([], $this->mailer->inviate);

        // modificato
        $r = $this->paginaScheda(2, $c, 'POST', $base);
        self::assertSame(303, $r->codice());
        self::assertSame(10, (int) $this->prenotazioneDi($c)['numero_campioni']);
        self::assertSame(2, (int) $this->db->valore('SELECT COUNT(*) FROM risorse_servizi_scelti WHERE prenotazione_id = ?', [$id]));
        self::assertSame(8, (int) $this->db->valore('SELECT quantita FROM risorse_servizi_scelti WHERE prenotazione_id = ? AND servizio_id = ?', [$id, $xrf]));
        self::assertStringContainsString('ICP', (string) $this->prenotazioneDi($c)['risposte_json']);
        $mail = $this->email('ugo@x.it');
        self::assertCount(1, $mail);
        foreach (['Servizi e analisi', 'Diffrazione', 'Campioni', 'era «6», ora «10»'] as $atteso) {
            self::assertStringContainsString($atteso, $mail[0]['corpo'] . ' ' . (string) $this->db->valore('SELECT testo FROM prenotazioni_risorse_messaggi WHERE prenotazione_id = ? ORDER BY id LIMIT 1', [$id]), $atteso);
        }
        self::assertStringContainsString('Tipo di analisi', (string) $this->db->valore('SELECT testo FROM prenotazioni_risorse_messaggi WHERE prenotazione_id = ? ORDER BY id LIMIT 1', [$id]), 'anche la risposta ai campi è nel prima e dopo');
    }

    public function testLaDescrizioneEntraNelModuloDiModificaSoloPerIlLaboratorioAOrario(): void
    {
        // F2: la «Descrizione» di R12 si vede e si cambia dal modulo di modifica, ma solo per i laboratori a orario
        $c = $this->scrivi(4, 'RS-MODD');
        $id = (int) $this->prenotazioneDi($c)['id'];
        $this->db->esegui('UPDATE prenotazioni_risorse SET descrizione = ? WHERE id = ?', ['Dieci sezioni sottili da misurare', $id]);

        $html = $this->paginaScheda(2, $c)->corpo();
        self::assertMatchesRegularExpression('/<textarea[^>]*name="descrizione"[^>]*>Dieci sezioni sottili da misurare<\/textarea>/', $html, 'il modulo si apre con la descrizione di adesso');

        // cambiata (con un tag e a capo che non passano): scritta pulita, nel prima e dopo, email a chi ha prenotato, stato e orario invariati
        $r = $this->paginaScheda(2, $c, 'POST', $this->modulo(['descrizione' => "  Venti sezioni <b>sottili</b>\nda misurare "]));
        self::assertSame(303, $r->codice());
        $p = $this->prenotazioneDi($c);
        self::assertSame("Venti sezioni sottili\nda misurare", $p['descrizione']);
        self::assertSame(['2026-12-09 10:00:00', '2026-12-09 11:00:00', 'confermata'], [$p['inizio'], $p['fine'], $p['stato']]);
        $mail = $this->email('ugo@x.it');
        self::assertCount(1, $mail);
        self::assertStringContainsString('Descrizione', $mail[0]['corpo']);
        self::assertStringContainsString('Dieci sezioni sottili da misurare', $mail[0]['corpo']);
        self::assertStringContainsString('Venti sezioni sottili', $mail[0]['corpo']);
        self::assertStringContainsString('Descrizione: era «Dieci sezioni sottili da misurare», ora «Venti sezioni sottili', (string) $this->db->valore('SELECT testo FROM prenotazioni_risorse_messaggi WHERE prenotazione_id = ? ORDER BY id LIMIT 1', [$id]));

        // la stessa descrizione non è un cambiamento; svuotarla sì
        $r = $this->paginaScheda(2, $c, 'POST', $this->modulo(['descrizione' => "Venti sezioni sottili\nda misurare"]));
        self::assertSame(422, $r->codice());
        self::assertStringContainsString('Non hai cambiato niente', $r->corpo());
        $r = $this->paginaScheda(2, $c, 'POST', $this->modulo(['descrizione' => '']));
        self::assertSame(303, $r->codice());
        self::assertSame('', (string) $this->prenotazioneDi($c)['descrizione']);

        // troppo lunga: tagliata a 5000 caratteri
        $this->paginaScheda(2, $c, 'POST', $this->modulo(['descrizione' => str_repeat('a', 5200)]));
        self::assertSame(5000, mb_strlen((string) $this->prenotazioneDi($c)['descrizione']));

        // un'aula non ha il campo, e un POST a mano non scrive niente (e non conta come cambiamento)
        $aula = $this->scrivi(4, 'RS-MODAULA', 'confermata', '2026-12-09 10:00:00', '2026-12-09 11:00:00', 'Aula magna');
        $html = $this->paginaScheda(5, $aula)->corpo();
        self::assertStringContainsString('Modifica la prenotazione', $html);
        self::assertStringNotContainsString('name="descrizione"', $html);
        $r = $this->paginaScheda(5, $aula, 'POST', $this->modulo(['descrizione' => 'Scritta a mano']));
        self::assertSame(422, $r->codice());
        self::assertStringContainsString('Non hai cambiato niente', $r->corpo());
        self::assertSame('', trim((string) $this->prenotazioneDi($aula)['descrizione']));
    }

    public function testUnMezzoSiModificaConDalAlEGliStessiControlli(): void
    {
        $c = $this->inserisci(4, '2026-12-08 08:00:00', '2026-12-09 18:00:00', 'RS-MEZZO');
        $altra = $this->inserisci(7, '2026-12-12 08:00:00', '2026-12-13 18:00:00', 'RS-MEZALTRO');

        // sovrapposto a un'altra prenotazione, fine prima dell'inizio, passo sbagliato: niente cambia
        foreach ([['fine' => '2026-12-12T09:00', 'm' => 'già prenotata'], ['inizio' => '2026-12-10T12:00', 'fine' => '2026-12-10T10:00', 'm' => 'La fine deve essere dopo'], ['inizio' => '2026-12-08T08:10', 'm' => 'passi di 30 minuti']] as $i => $caso) {
            $r = $this->pagina(2, $c, 'POST', array_diff_key($caso, ['m' => 1]) + ['azione' => 'modifica', 'inizio' => '2026-12-08T08:00', 'fine' => '2026-12-09T18:00', 'motivo' => 'Missione']);
            self::assertSame(422, $r->codice(), "caso $i");
            self::assertStringContainsString($caso['m'], $r->corpo(), "caso $i");
        }
        self::assertSame('2026-12-09 18:00:00', $this->prenotazioneDi($c)['fine']);

        $r = $this->pagina(2, $c, 'POST', ['azione' => 'modifica', 'inizio' => '2026-12-08T09:00', 'fine' => '2026-12-10T12:00', 'motivo' => 'Missione a Roma', 'nota' => 'Il mezzo serve da giovedì']);
        self::assertSame(303, $r->codice());
        $p = $this->prenotazioneDi($c);
        self::assertSame(['2026-12-08 09:00:00', '2026-12-10 12:00:00', 'Missione a Roma'], [$p['inizio'], $p['fine'], $p['motivo']]);
        $mail = $this->email('ugo@x.it');
        self::assertCount(1, $mail);
        self::assertStringContainsString('Il mezzo serve da giovedì', $mail[0]['corpo']);
        self::assertStringContainsString('08/12/2026 09:00', $mail[0]['corpo']);
        self::assertStringContainsString('Modificata da Gino Gestore', $this->pagina(2, $c)->corpo(), 'la scheda del viaggio ha la cronologia');

        // chi ha prenotato il mezzo non lo modifica; un mezzo già riconsegnato nemmeno chi gestisce
        self::assertSame(422, $this->pagina(4, $c, 'POST', ['azione' => 'modifica', 'inizio' => '2026-12-08T10:00', 'fine' => '2026-12-10T12:00'])->codice());
        $reso = $this->inserisci(4, '2026-12-14 08:00:00', '2026-12-14 18:00:00', 'RS-RESO', 'confermata', '2026-12-05 08:30:00', '2026-12-05 08:50:00', 10);
        $this->db->esegui("UPDATE prenotazioni_risorse SET fine = '2026-12-14 18:00:00' WHERE codice = ?", [$reso]);
        $r = $this->pagina(2, $reso, 'POST', ['azione' => 'modifica', 'inizio' => '2026-12-14T09:00', 'fine' => '2026-12-14T18:00']);
        self::assertSame(422, $r->codice());
        self::assertSame('2026-12-14 08:00:00', $this->prenotazioneDi($reso)['inizio']);
        self::assertSame($altra, $this->prenotazioneDi($altra)['codice']);
    }

    // ───────────────────────────── Messaggi ─────────────────────────────

    public function testMessaggiTraChiHaPrenotatoEChiGestisceConFileEdEmailAllAltraParte(): void
    {
        $c = $this->scrivi(4, 'RS-MSG', 'da_approvare');

        // chi ha prenotato scrive ai gestori (con un file)
        $r = $this->paginaScheda(4, $c, 'POST', ['azione' => 'messaggio', 'testo' => 'Posso portare i campioni giovedì?'], ['allegato' => $this->file('elenco.pdf')]);
        self::assertSame(303, $r->codice());
        self::assertSame('prenotazione_risorsa.php?c=RS-MSG#cronologia', $r->intestazione('Location'));
        $riga = $this->db->riga("SELECT * FROM prenotazioni_risorse_messaggi WHERE ruolo = 'prenotante'");
        self::assertSame(['Ugo Estraneo', 'Posso portare i campioni giovedì?', 'elenco.pdf'], [$riga['autore'], $riga['testo'], $riga['allegato_nome']]);
        self::assertStringStartsWith('uploads/richieste_risorse/', (string) $riga['allegato_file']);
        self::assertFileExists($this->radiceFile . '/' . $riga['allegato_file']);
        $destinatari = array_column($this->mailer->inviate, 'a');
        self::assertNotSame([], $destinatari, 'i gestori ricevono l\'email');
        self::assertNotContains('ugo@x.it', $destinatari, 'chi scrive non riceve la propria email');
        self::assertStringContainsString('Posso portare i campioni giovedì?', $this->mailer->inviate[0]['corpo']);
        self::assertStringContainsString('elenco.pdf', $this->mailer->inviate[0]['corpo']);

        // chi gestisce risponde a chi ha prenotato
        $this->mailer->inviate = [];
        $r = $this->paginaScheda(2, $c, 'POST', ['azione' => 'messaggio', 'testo' => 'Sì, giovedì mattina.']);
        self::assertSame(303, $r->codice());
        self::assertSame(['ugo@x.it'], array_column($this->mailer->inviate, 'a'), 'solo chi ha prenotato');
        self::assertSame('gestore', $this->db->valore("SELECT ruolo FROM prenotazioni_risorse_messaggi WHERE testo = 'Sì, giovedì mattina.'"));

        // la cronologia li mostra, con il collegamento al file
        $html = $this->paginaScheda(4, $c)->corpo();
        self::assertStringContainsString('Sì, giovedì mattina.', $html);
        self::assertStringContainsString('prenotazione_risorsa_allegato.php?id=' . $riga['id'], $html);
        self::assertStringContainsString('Scrivi a chi gestisce la risorsa', $html);
        self::assertStringContainsString('Scrivi a chi ha prenotato', $this->paginaScheda(2, $c)->corpo());
    }

    public function testMessaggiVuotiFileNonAmmessiEPrenotazioneChiusa(): void
    {
        $c = $this->scrivi(4, 'RS-MSG2');
        self::assertSame(422, $this->paginaScheda(4, $c, 'POST', ['azione' => 'messaggio', 'testo' => '   '])->codice());
        self::assertSame(422, $this->paginaScheda(4, $c, 'POST', ['azione' => 'messaggio', 'testo' => 'ciao'], ['allegato' => $this->file('virus.exe', 'MZ....')])->codice());
        self::assertSame(0, $this->messaggiDi($c));
        self::assertSame([], $this->mailer->inviate);

        // un altro conducente, un estraneo: non scrivono
        $this->db->esegui('UPDATE prenotazioni_risorse SET co_conducenti_json = ? WHERE codice = ?', [json_encode([['nome' => 'Maria Autista', 'persona_id' => null, 'email' => 'maria@x.it']]), $c]);
        $r = $this->paginaScheda(7, $c, 'POST', ['azione' => 'messaggio', 'testo' => 'Ciao']);
        self::assertSame(422, $r->codice());
        self::assertStringContainsString('puoi leggere questa scheda ma non scrivere', mb_strtolower($r->corpo()));
        self::assertSame(403, $this->paginaScheda(5, $c, 'POST', ['azione' => 'messaggio', 'testo' => 'Ciao'])->codice());
        self::assertStringNotContainsString('id="pr-messaggio"', $this->paginaScheda(7, $c)->corpo(), 'chi può solo leggere non ha la casella');
        self::assertSame(0, $this->messaggiDi($c));

        // finita o annullata: niente messaggi, nemmeno a mano
        $finita = $this->scrivi(4, 'RS-MSG3', 'confermata', '2026-12-01 10:00:00', '2026-12-01 11:00:00');
        $annullata = $this->scrivi(4, 'RS-MSG4', 'annullata');
        foreach ([$finita, $annullata] as $x) {
            self::assertSame(422, $this->paginaScheda(2, $x, 'POST', ['azione' => 'messaggio', 'testo' => 'Ancora una cosa'])->codice(), $x);
            self::assertStringNotContainsString('id="pr-messaggio"', $this->paginaScheda(2, $x)->corpo(), $x);
            self::assertSame(0, $this->messaggiDi($x), $x);
        }
    }

    public function testIlFileDiUnMessaggioLoScaricaSoloChiVedeLaScheda(): void
    {
        $c = $this->scrivi(4, 'RS-FILE');
        $this->paginaScheda(4, $c, 'POST', ['azione' => 'messaggio', 'testo' => 'Ecco l\'elenco'], ['allegato' => $this->file('elenco.pdf')]);
        $mid = (int) $this->db->valore("SELECT id FROM prenotazioni_risorse_messaggi WHERE allegato_file <> ''");
        $s = $this->c->get(ServizioMessaggiPrenotazione::class);

        foreach ([4 => 'chi ha prenotato', 2 => 'il gestore dell\'area', 1 => 'l\'amministratrice', 3 => 'il referente'] as $uid => $chi) {
            $f = $s->allegato($this->utente($uid), $mid);
            self::assertNotNull($f, $chi);
            self::assertFileExists($f[0]);
            self::assertSame('elenco.pdf', $f[1], 'si scarica col nome vero');
        }
        self::assertNull($s->allegato($this->utente(7), $mid), 'un\'estranea');
        self::assertNull($s->allegato($this->utente(5), $mid), 'il gestore di un\'altra area');
        self::assertNull($s->allegato(null, $mid), 'non collegato');
        self::assertNull($s->allegato($this->utente(2), 9999), 'un file che non c\'è');
        $senzaFile = (int) $this->db->valore("SELECT id FROM prenotazioni_risorse_messaggi WHERE allegato_file = '' LIMIT 1");
        $this->paginaScheda(4, $c, 'POST', ['azione' => 'messaggio', 'testo' => 'Solo testo']);
        $senzaFile = (int) $this->db->valore("SELECT id FROM prenotazioni_risorse_messaggi WHERE allegato_file = '' AND ruolo = 'prenotante'");
        self::assertNull($s->allegato($this->utente(2), $senzaFile), 'un messaggio senza file');

        // la pagina: file per chi vede, 404 identico per tutti gli altri, login per chi non è collegato
        $pagina = $this->c->get(\App\Portale\Pagine\PaginaAllegatoPrenotazioneRisorsa::class);
        $chiedi = function (?int $uid, int $id) use ($pagina) {
            unset($this->sessione->dati['utente_id']);
            if ($uid !== null) {
                $this->sessione->dati['utente_id'] = $uid;
            }

            return $pagina(\App\Http\Richiesta::finta('GET', '/prenotazione_risorsa_allegato.php', ['id' => (string) $id]));
        };
        self::assertSame(200, $chiedi(4, $mid)->codice());
        self::assertSame(404, $chiedi(7, $mid)->codice());
        self::assertSame($chiedi(7, $mid)->corpo(), $chiedi(7, 9999)->corpo(), 'un file negato e uno che non c\'è dicono la stessa cosa');
        self::assertSame(302, $chiedi(null, $mid)->codice());
        self::assertSame(404, $chiedi(4, 0)->codice());
    }

    // ───────────────────────────── La cronologia ─────────────────────────────

    public function testLeDecisioniScrivonoUnaRigaNellaCronologiaEIlRegistroNonServePiu(): void
    {
        $c = $this->scrivi(4, 'RS-CRON', 'da_approvare');
        $this->paginaScheda(2, $c, 'POST', ['azione' => 'rifiuta', 'motivo' => 'Strumento fermo']);
        $riga = $this->db->riga('SELECT * FROM prenotazioni_risorse_messaggi WHERE prenotazione_id = ?', [$this->prenotazioneDi($c)['id']]);
        self::assertSame('sistema', $riga['ruolo']);
        self::assertSame('Rifiutata da Gino Gestore. Motivo: «Strumento fermo».', $riga['testo']);

        // se si svuota il registro, la cronologia non cambia (e il registro non è più interrogato con LIKE)
        $prima = array_column($this->c->get(ServizioSchedaPrenotazione::class)->cronologia($this->c->get(ServizioSchedaPrenotazione::class)->perCodice($c) ?? []), 'testo');
        $this->db->esegui('DELETE FROM log_attivita');
        $dopo = array_column($this->c->get(ServizioSchedaPrenotazione::class)->cronologia($this->c->get(ServizioSchedaPrenotazione::class)->perCodice($c) ?? []), 'testo');
        self::assertSame($prima, $dopo);
        self::assertContains('Rifiutata da Gino Gestore. Motivo: «Strumento fermo».', $dopo);
    }
}
