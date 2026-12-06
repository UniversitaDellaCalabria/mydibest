<?php

declare(strict_types=1);

namespace Tests\Integration\Risorse;

use App\Core\Sito;
use App\Infrastructure\Storage\Upload;
use App\Risorse\AllegatiRichieste;
use App\Risorse\ServizioMessaggiPrenotazione;
use App\Risorse\ServizioRisorse;

/**
 * R12: il modulo a orario dei laboratori chiede anche «Descrizione» (facoltativa) e fino a 5 file, con le stesse regole e la stessa cartella chiusa degli allegati delle richieste
 * (AllegatiRichieste); descrizione e file si vedono nella scheda (R9) e i file si scaricano solo da chi la vede. Aule e mezzi non hanno né l'una né gli altri.
 * «Oggi» = sabato 05/12/2026. Ugo (4) prenota, Maria (7) è un'estranea, Gino (2) gestisce l'area 1, Ada (1) è amministratrice, Rita (3) è referente del Microscopio,
 * Gea (5) gestisce l'area 2. Il Microscopio è un laboratorio a orario; l'Aula magna è un'aula (area 2).
 */
final class AllegatiPrenotazioneTest extends MezzoPaginaBase
{
    private string $radiceFile = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->radiceFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'allegati_pren_' . bin2hex(random_bytes(4));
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

    private function messaggi(): ServizioMessaggiPrenotazione
    {
        return $this->c->get(ServizioMessaggiPrenotazione::class);
    }

    /** Un file come lo darebbe $_FILES. @return array<string, mixed> */
    private function file(string $nome = 'campioni.pdf', ?string $contenuto = null): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'ap');
        file_put_contents($tmp, $contenuto ?? "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");

        return ['name' => $nome, 'type' => 'application/pdf', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => (int) filesize($tmp)];
    }

    /** I file che stanno davvero nella cartella chiusa. @return list<string> */
    private function suDisco(): array
    {
        $dir = $this->radiceFile . '/' . AllegatiRichieste::CARTELLA;

        return is_dir($dir) ? array_values(array_filter(scandir($dir) ?: [], static fn (string $f): bool => !str_starts_with($f, '.') && $f !== 'README.txt')) : [];
    }

    /** Prenota il Microscopio (mercoledì 09/12/2026 alle 10, un'ora) come Ugo. @param array<string, mixed> $extra @return array{codici: list<string>, saltate: array<string, string>, errore: ?string, stato: string, serie: ?string} */
    private function prenotaMicroscopio(array $extra = [], ?string $ripetiFino = null): array
    {
        return $this->servizio()->prenota($this->riga('Microscopio'), $this->utente(4), '2026-12-09 10:00:00', 1, 'Analisi dei campioni', $ripetiFino, $extra);
    }

    // ───────────────────────────── File ammessi e non ammessi ─────────────────────────────

    public function testIFileAmmessiPassanoQuelliNonAmmessiTroppiOSuUnaRisorsaSenzaCampoNo(): void
    {
        $lab = $this->riga('Microscopio');
        $aula = $this->riga('Aula magna');
        $m = $this->messaggi();

        self::assertSame([], $m->erroriAllegatiCreazione($lab, []), 'nessun file: va bene');
        self::assertSame([], $m->erroriAllegatiCreazione($aula, []), 'nessun file su un\'aula: va bene lo stesso');
        self::assertSame([], $m->erroriAllegatiCreazione($lab, [$this->file('a.pdf'), $this->file('b.pdf'), $this->file('c.pdf'), $this->file('d.pdf'), $this->file('e.pdf')]), 'cinque file: il massimo');

        $sei = array_map(fn (string $n): array => $this->file($n), ['a.pdf', 'b.pdf', 'c.pdf', 'd.pdf', 'e.pdf', 'f.pdf']);
        $errori = $m->erroriAllegatiCreazione($lab, $sei);
        self::assertCount(1, $errori);
        self::assertStringContainsString('al massimo 5 file alla prenotazione', $errori[0]);

        $errori = $m->erroriAllegatiCreazione($lab, [$this->file('virus.exe', 'MZ....'), $this->file('ok.pdf'), $this->file('falso.pdf', 'questo non è un pdf')]);
        self::assertCount(2, $errori, 'ogni file che non va ha il suo motivo');
        self::assertStringContainsString('«virus.exe»: sono ammessi solo file', $errori[0]);
        self::assertStringContainsString('«falso.pdf»', $errori[1], 'l\'estensione deve andare d\'accordo con il contenuto');

        $enorme = $this->file('enorme.pdf');
        $enorme['size'] = AllegatiRichieste::MAX_BYTE + 1;
        self::assertStringContainsString('troppo grande', $m->erroriAllegatiCreazione($lab, [$enorme])[0]);

        self::assertSame(['Questa risorsa non accetta file allegati alla prenotazione.'], $m->erroriAllegatiCreazione($aula, [$this->file()]), 'un\'aula non ha il campo: nemmeno con un POST a mano');
        self::assertSame(['Questa risorsa non accetta file allegati alla prenotazione.'], $m->erroriAllegatiCreazione($this->riga('Doblò'), [$this->file()]), 'un mezzo nemmeno');
        $aRichiesta = ['tipo' => 'laboratorio', 'modalita' => 'richiesta'] + $lab;
        self::assertFalse(ServizioRisorse::chiedeDescrizioneEAllegati($aRichiesta), 'il laboratorio a campioni ha già i suoi file, nella richiesta');
        self::assertTrue(ServizioRisorse::chiedeDescrizioneEAllegati($lab));
    }

    public function testLeRegoleSonoQuelleDelleRichiesteElElencoSalvaTuttiONiente(): void
    {
        $allegati = $this->c->get(AllegatiRichieste::class);
        // la stessa funzione serve alle richieste e alle prenotazioni
        self::assertSame([], AllegatiRichieste::erroriElenco([$this->file()], 'alla richiesta'));
        self::assertStringContainsString('file alla richiesta', AllegatiRichieste::erroriElenco(array_fill(0, 6, $this->file()), 'alla richiesta')[0]);

        [$salvati, $errore] = $allegati->salvaTutti([$this->file('uno.pdf'), $this->file('due.pdf')]);
        self::assertNull($errore);
        self::assertSame(['uno.pdf', 'due.pdf'], array_column($salvati, 1));
        self::assertCount(2, $this->suDisco());
        foreach ($salvati as [$percorso]) {
            self::assertStringStartsWith('uploads/richieste_risorse/', $percorso);
            self::assertNotNull($allegati->percorsoAssoluto($percorso));
        }

        // il secondo non si può salvare (un file che non c'è più): si toglie anche il primo
        foreach ($salvati as [$percorso]) {
            $allegati->elimina($percorso);
        }
        self::assertSame([], $this->suDisco());
        $guasto = $this->file('due.pdf');
        unlink($guasto['tmp_name']);
        [$salvati, $errore] = $allegati->salvaTutti([$this->file('uno.pdf'), $guasto]);
        self::assertSame([], $salvati);
        self::assertStringContainsString('«due.pdf»', (string) $errore);
        self::assertSame([], $this->suDisco(), 'o tutti o nessuno');
    }

    // ───────────────────────────── Descrizione ─────────────────────────────

    public function testLaDescrizioneSiSalvaPulitaSoloPerIlLaboratorio(): void
    {
        $e = $this->prenotaMicroscopio(['descrizione' => "  <b>Misure</b> al SEM\nsul secondo gruppo  "]);
        self::assertNull($e['errore']);
        self::assertSame("Misure al SEM\nsul secondo gruppo", $this->prenotazioneDi($e['codici'][0])['descrizione']);

        $senza = $this->servizio()->prenota($this->riga('Microscopio'), $this->utente(4), '2026-12-10 10:00:00', 1, 'Altro');
        self::assertNull($senza['errore']);
        self::assertNull($this->prenotazioneDi($senza['codici'][0])['descrizione'], 'senza descrizione resta vuota');

        $lunga = $this->servizio()->prenota($this->riga('Microscopio'), $this->utente(4), '2026-12-11 10:00:00', 1, 'Lunga', null, ['descrizione' => str_repeat('x', 6000)]);
        self::assertSame(5000, mb_strlen((string) $this->prenotazioneDi($lunga['codici'][0])['descrizione']), 'al massimo 5000 caratteri');

        $aula = $this->servizio()->prenota($this->riga('Aula magna'), $this->utente(4), '2026-12-09 10:00:00', 1, 'Lezione', null, ['descrizione' => 'Non deve restare']);
        self::assertNull($aula['errore'], (string) $aula['errore']);
        self::assertNull($this->prenotazioneDi($aula['codici'][0])['descrizione'], 'un\'aula non ha la descrizione, nemmeno con un POST a mano');
    }

    // ───────────────────────────── File dopo la prenotazione ─────────────────────────────

    public function testIFileDiUnaSerieStannoInOgniPrenotazioneConUnSoloFileSuDisco(): void
    {
        $this->db->esegui('UPDATE risorse SET ripetizione = 1 WHERE id = ?', [$this->ris['Microscopio']]);
        $e = $this->prenotaMicroscopio(['descrizione' => 'Tre settimane di misure'], '2026-12-23');
        self::assertNull($e['errore']);
        self::assertCount(3, $e['codici']);

        $errore = $this->messaggi()->allegaAllaCreazione($this->riga('Microscopio'), $this->utente(4), $e['codici'], [$this->file('elenco.pdf'), $this->file('schema.pdf')]);
        self::assertNull($errore);
        self::assertCount(2, $this->suDisco(), 'due file sul disco, non sei');

        foreach ($e['codici'] as $codice) {
            $righe = $this->db->righe("SELECT * FROM prenotazioni_risorse_messaggi WHERE prenotazione_id = ? ORDER BY id", [$this->prenotazioneDi($codice)['id']]);
            self::assertCount(2, $righe, $codice);
            self::assertSame(['prenotante', 'prenotante'], array_column($righe, 'ruolo'));
            self::assertSame(['elenco.pdf', 'schema.pdf'], array_column($righe, 'allegato_nome'));
            self::assertSame(['Ugo Estraneo'], array_values(array_unique(array_column($righe, 'autore'))));
            self::assertSame(['', ''], array_column($righe, 'testo'));
            foreach ($righe as $riga) {
                self::assertStringStartsWith('uploads/richieste_risorse/', (string) $riga['allegato_file']);
                self::assertFileExists($this->radiceFile . '/' . $riga['allegato_file']);
            }
        }
    }

    public function testConUnFileSbagliatoNonSiSalvaNienteENonSiScriveNiente(): void
    {
        $e = $this->prenotaMicroscopio();
        $errore = $this->messaggi()->allegaAllaCreazione($this->riga('Microscopio'), $this->utente(4), $e['codici'], [$this->file('ok.pdf'), $this->file('virus.exe', 'MZ....')]);
        self::assertStringContainsString('«virus.exe»', (string) $errore);
        self::assertSame([], $this->suDisco());
        self::assertSame(0, (int) $this->db->valore('SELECT COUNT(*) FROM prenotazioni_risorse_messaggi'));

        // un aula non accetta file, anche se arrivano a questa funzione
        $aula = $this->servizio()->prenota($this->riga('Aula magna'), $this->utente(4), '2026-12-09 10:00:00', 1, 'Lezione');
        $errore = $this->messaggi()->allegaAllaCreazione($this->riga('Aula magna'), $this->utente(4), $aula['codici'], [$this->file()]);
        self::assertSame('Questa risorsa non accetta file allegati alla prenotazione.', $errore);
        self::assertSame([], $this->suDisco());

        // senza file non succede niente
        self::assertNull($this->messaggi()->allegaAllaCreazione($this->riga('Microscopio'), $this->utente(4), $e['codici'], []));
        self::assertSame(0, (int) $this->db->valore('SELECT COUNT(*) FROM prenotazioni_risorse_messaggi'));
    }

    public function testNonSiAllegaAUnaPrenotazioneDiUnAltro(): void
    {
        $e = $this->prenotaMicroscopio();
        // Maria non è chi ha prenotato: il codice di Ugo non prende i suoi file
        self::assertNull($this->messaggi()->allegaAllaCreazione($this->riga('Microscopio'), $this->utente(7), $e['codici'], [$this->file()]));
        self::assertSame(0, (int) $this->db->valore('SELECT COUNT(*) FROM prenotazioni_risorse_messaggi'), 'nessuna riga sulla prenotazione di un altro');
    }

    // ───────────────────────────── Scheda e scarico ─────────────────────────────

    public function testLaSchedaMostraDescrizioneEFileEIlFileLoScaricaSoloChiVedeLaScheda(): void
    {
        $e = $this->prenotaMicroscopio(['descrizione' => "Misure di <i>rugosità</i>\nsu quattro campioni"]);
        $codice = $e['codici'][0];
        self::assertNull($this->messaggi()->allegaAllaCreazione($this->riga('Microscopio'), $this->utente(4), [$codice], [$this->file('elenco.pdf')]));
        $mid = (int) $this->db->valore("SELECT id FROM prenotazioni_risorse_messaggi WHERE allegato_file <> ''");

        foreach ([4 => 'chi ha prenotato', 2 => 'il gestore dell\'area', 1 => 'l\'amministratrice', 3 => 'la referente'] as $uid => $chi) {
            $r = $this->paginaScheda($uid, $codice);
            self::assertSame(200, $r->codice(), $chi);
            $html = $r->corpo();
            self::assertStringContainsString('id="pr-descrizione"', $html, $chi);
            self::assertStringContainsString('Misure di rugosità', $html, $chi . ': il testo senza tag');
            self::assertStringNotContainsString('<i>rugosità', $html, $chi);
            self::assertStringContainsString('su quattro campioni', $html, $chi);
            self::assertStringContainsString('prenotazione_risorsa_allegato.php?id=' . $mid, $html, $chi);
            self::assertStringContainsString('elenco.pdf', $html, $chi);

            $file = $this->messaggi()->allegato($this->utente($uid), $mid);
            self::assertNotNull($file, "$chi scarica");
            self::assertSame('elenco.pdf', $file[1]);
            self::assertFileExists($file[0]);
        }
        foreach ([7 => 'un\'estranea', 5 => 'il gestore di un\'altra area'] as $uid => $chi) {
            self::assertSame(403, $this->paginaScheda($uid, $codice)->codice(), "$chi non vede la scheda");
            self::assertNull($this->messaggi()->allegato($this->utente($uid), $mid), "$chi non scarica");
        }
        self::assertNull($this->messaggi()->allegato(null, $mid), 'non collegato');
        self::assertNull($this->messaggi()->allegato($this->utente(4), $mid + 100), 'un file che non c\'è');
    }

    public function testUnaPrenotazioneSenzaDescrizioneNonHaLaRiga(): void
    {
        $e = $this->prenotaMicroscopio();
        $html = $this->paginaScheda(4, $e['codici'][0])->corpo();
        self::assertStringNotContainsString('id="pr-descrizione"', $html);
        self::assertStringNotContainsString('Descrizione', $html);
    }
}
