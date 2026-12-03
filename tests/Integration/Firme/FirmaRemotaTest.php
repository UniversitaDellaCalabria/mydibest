<?php

declare(strict_types=1);

namespace Tests\Integration\Firme;

use App\Core\Ambiente;
use App\Core\App;
use App\Didattica\VerbaleFirmato;
use App\Firme\DocumentoDaFirmare;
use App\Firme\FirmaRemota;
use Unical\USign\ClienteFintoUSign;
use Unical\USign\ClienteUSign;
use Unical\USign\ErroreUSign;
use Unical\USign\FileCaricato;
use Unical\USign\FileDaFirmare;
use Unical\USign\RichiestaProcesso;
use Unical\USign\StatoProcesso;
use Unical\USign\UtenteUSign;

/** Firma remota U-Sign dalla scrivania: il servizio (App\Firme\FirmaRemota). */
final class FirmaRemotaTest extends FirmaRemotaBase
{
    public function testSpentaSenzaConfigurazioneOInProvaConIlServerVero(): void
    {
        self::assertTrue($this->firma()->configurata());
        self::assertTrue($this->firma()->disponibile($this->utente()));
        self::assertFalse($this->firma()->disponibile($this->utente(2)), 'U-Sign non conosce l\'indirizzo');
        self::assertFalse($this->firma()->disponibile(['id' => 1, 'email' => 'seg@x.it', 'email_personalizzata' => 1]), 'un\'email non verificata non vale');
        $this->monta(new Ambiente(true));
        self::assertFalse($this->firma()->configurata(), 'in prova solo *.pp.cineca.it');
        file_put_contents($this->envFile, "USIGN_URL=https://unical.webfirma.pp.cineca.it/my-web-firma/\nUSIGN_UTENTE=a\nUSIGN_PASSWORD=b\n");
        $this->monta(new Ambiente(true));
        self::assertTrue($this->firma()->configurata());
        file_put_contents($this->envFile, "\n");
        $this->monta();
        self::assertFalse($this->firma()->configurata());
        self::assertSame(0, $this->firma()->aggiorna());
        // Senza righe nel .env valgono le variabili d'ambiente del processo (la password non va scritta in un file)
        try {
            putenv('USIGN_URL=https://firma.example.org/my-web-firma/');
            putenv('USIGN_UTENTE=applicativa');
            putenv('USIGN_PASSWORD=dalla-finestra');
            $this->monta();
            self::assertTrue($this->firma()->configurata());
        } finally {
            putenv('USIGN_URL');
            putenv('USIGN_UTENTE');
            putenv('USIGN_PASSWORD');
        }
        $this->monta();
        self::assertFalse($this->firma()->configurata());
    }

    public function testAvviaFirmaERegistra(): void
    {
        $sid = $this->verbale();
        $token = $this->avvia();
        $richiesta = $this->usign->processi[$token]['richiesta'];
        self::assertSame(['MyDiBEST — 1 documento da firmare', 'seg@x.it', 'Verbale · Consiglio di Biologia', 'MyDiBEST'], [$richiesta->nome, $richiesta->email, $richiesta->descrizione, $richiesta->mittente]);
        self::assertSame(['verbale_' . $sid . '_20261120.pdf'], array_values(array_map(static fn (FileDaFirmare $f): string => $f->nome, $this->usign->processi[$token]['file'])));
        self::assertSame([], $this->usign->notificati, 'l\'email la manda già U-Sign');
        self::assertSame(['verbale', (string) $sid, 'attesa'], [$this->file()['tipo'], (string) $this->file()['documento_id'], $this->file()['esito']]);
        self::assertSame(1, $this->quante('Firma con U-Sign avviata'));
        self::assertSame('Verbale · Consiglio di Biologia', $this->file()['titolo']);
        self::assertSame('Verbale · Consiglio di Biologia', $this->firma()->inAttesa(1)[0]['file'][0]['titolo']);

        self::assertSame(0, $this->firma()->aggiorna(), 'non ha ancora firmato');
        self::assertSame(['aperto', 'sent-to-user', 0], [$this->processo()['stato'], $this->processo()['stato_usign'], (int) $this->processo()['tentativi']]);

        $this->firmaSuUsign($token);
        self::assertSame(0, $this->firma()->aggiorna(2), 'i processi di un\'altra persona non si toccano');
        self::assertSame(1, $this->firma()->aggiorna(1));
        self::assertSame('coordinatore', $this->statoVerbale($sid));
        self::assertSame('firmato', $this->processo()['stato']);
        self::assertSame(['registrato', null], [$this->file()['esito'], $this->file()['percorso_copia']]);
        self::assertNotNull($this->file()['registrato_il']);
        self::assertSame(1, $this->quante('Firma registrata da U-Sign'));
        self::assertSame([], $this->firma()->inAttesa(1));
        self::assertSame('completed', $this->usign->processi[$token]['stato'], 'su U-Sign il processo resta');
    }

    public function testRifiutoConIlMotivo(): void
    {
        $sid = $this->verbale();
        $token = $this->avvia();
        $this->usign->rifiuta($token, 'Manca un allegato');
        self::assertSame(1, $this->firma()->aggiorna());
        self::assertSame(['rifiutato', 'Manca un allegato'], [$this->processo()['stato'], $this->processo()['motivo_rifiuto']]);
        self::assertSame('segretario', $this->statoVerbale($sid));
        $attesa = $this->firma()->inAttesa(1);
        self::assertCount(1, $attesa);
        self::assertArrayNotHasKey('token', $attesa[0]);
        self::assertSame('Manca un allegato', $attesa[0]['motivo_rifiuto']);
        self::assertSame('verbale', $attesa[0]['file'][0]['tipo']);
        // un processo rifiutato non blocca il documento
        $this->avvia();
        self::assertNull($this->firma()->annulla((int) $attesa[0]['id'], $this->utente())['errore'], 'un rifiutato si può annullare');
    }

    public function testDocumentoGiaInUnProcessoAperto(): void
    {
        $this->verbale();
        $this->avvia();
        $esito = $this->firma()->avvia($this->utente(), $this->scrivania());
        self::assertNull($esito['link']);
        self::assertStringContainsString('è già in firma su U-Sign', (string) $esito['errore']);
        self::assertCount(1, $this->usign->processi);
        self::assertSame('Seleziona almeno un documento da firmare.', $this->firma()->avvia($this->utente(), [])['errore']);
    }

    public function testPdfBloccatoIlProcessoSiElimina(): void
    {
        $this->verbale();
        $this->cliente = new class ($this->usign) implements ClienteUSign {
            public function __construct(private ClienteFintoUSign $f)
            {
            }

            public function creaProcesso(RichiestaProcesso $richiesta): string
            {
                return $this->f->creaProcesso($richiesta);
            }

            public function caricaFile(string $token, FileDaFirmare $file): FileCaricato
            {
                return new FileCaricato($this->f->caricaFile($token, $file)->fileId, FileCaricato::PDF_BLOCCATO);
            }

            public function assegna(string $token): void
            {
                $this->f->assegna($token);
            }

            public function link(string $token): string
            {
                return $this->f->link($token);
            }

            public function stato(string $token): StatoProcesso
            {
                return $this->f->stato($token);
            }

            public function stati(array $token): array
            {
                return $this->f->stati($token);
            }

            public function file(string $token): array
            {
                return $this->f->file($token);
            }

            public function scarica(string $token, string $fileId): string
            {
                return $this->f->scarica($token, $fileId);
            }

            public function elimina(string $token): void
            {
                $this->f->elimina($token);
            }

            public function notifica(string $token): void
            {
                $this->f->notifica($token);
            }

            public function utente(string $email): ?UtenteUSign
            {
                return $this->f->utente($email);
            }
        };
        $esito = $this->firma()->avvia($this->utente(), $this->scrivania());
        self::assertNull($esito['link']);
        self::assertStringContainsString('«Verbale · Consiglio di Biologia»', (string) $esito['errore']);
        self::assertSame(['deleted'], array_values(array_column($this->usign->processi, 'stato')));
        self::assertSame(0, (int) $this->db->valore('SELECT COUNT(*) FROM firma_remota_processi'));
        self::assertSame(0, $this->quante('Firma con U-Sign avviata'));
    }

    public function testPrenotazioneNonSiRegistraDueVolte(): void
    {
        $sid = $this->verbale();
        $this->firmaSuUsign($this->avvia());
        // un altro giro lo ha preso adesso: questo lo salta
        $this->db->esegui("UPDATE firma_remota_processi SET stato = 'in_raccolta', aggiornato_il = NOW()");
        self::assertSame(0, $this->firma()->aggiorna());
        self::assertSame('segretario', $this->statoVerbale($sid));
        // fermo da più di un quarto d'ora: il giro si era interrotto, si riprende
        $this->db->esegui('UPDATE firma_remota_processi SET aggiornato_il = NOW() - INTERVAL 16 MINUTE');
        self::assertSame(1, $this->firma()->aggiorna());
        self::assertSame(0, $this->firma()->aggiorna());
        self::assertSame('coordinatore', $this->statoVerbale($sid));
        self::assertSame(1, $this->quante('Firma registrata da U-Sign'));
    }

    public function testDocumentoNonPiuInAttesaScartatoConLaCopia(): void
    {
        $sid = $this->verbale();
        $token = $this->avvia();
        // nel frattempo il segretario carica a mano il PDF firmato: tocca al coordinatore
        self::assertNull($this->c->get(VerbaleFirmato::class)->registraFirma($sid, self::PDF . "%%FIRMA\n"));
        $this->firmaSuUsign($token);
        self::assertSame(1, $this->firma()->aggiorna());
        self::assertSame('firmato', $this->processo()['stato']);
        $f = $this->file();
        self::assertSame('scartato', $f['esito']);
        self::assertSame($this->cartella . 'copie/' . $this->processo()['id'] . '/verbale_' . $sid . '_20261120.pdf', $f['percorso_copia']);
        self::assertSame(self::PDF . "%%FIRMA\n", file_get_contents(RADICE_SITO . '/' . $f['percorso_copia']));
        self::assertStringContainsString('Require all denied', (string) file_get_contents(RADICE_SITO . '/' . $this->cartella . 'copie/.htaccess'));
        self::assertSame('coordinatore', $this->statoVerbale($sid));
        self::assertSame(0, $this->quante('Firma registrata da U-Sign'));
        // in vista per 14 giorni dalla chiusura; la copia per l'ufficio resta
        $this->db->esegui('UPDATE firma_remota_processi SET chiuso_il = NOW() - INTERVAL 13 DAY');
        self::assertCount(1, $this->firma()->inAttesa(1));
        $this->db->esegui('UPDATE firma_remota_processi SET chiuso_il = NOW() - INTERVAL 15 DAY');
        self::assertSame([], $this->firma()->inAttesa(1));
        self::assertFileExists(RADICE_SITO . '/' . $f['percorso_copia']);
    }

    public function testAnnullaDiUnProcessoGiaFirmatoLoRegistra(): void
    {
        $sid = $this->verbale();
        $token = $this->avvia();
        $this->firmaSuUsign($token);
        $esito = $this->firma()->annulla((int) $this->processo()['id'], $this->utente());
        self::assertNull($esito['errore']);
        self::assertStringContainsString('la richiesta non si annulla', (string) $esito['messaggio']);
        self::assertSame(['firmato', 'registrato'], [$this->processo()['stato'], $this->file()['esito']]);
        self::assertSame('coordinatore', $this->statoVerbale($sid));
        self::assertSame('completed', $this->usign->processi[$token]['stato'], 'su U-Sign non si cancella');
        self::assertSame(0, $this->quante('Firma con U-Sign annullata'));
        self::assertSame(1, $this->quante('Firma registrata da U-Sign'));
        self::assertSame(1, $this->firma()->registrati(1));
    }

    public function testFonteGuastaIlFileRestaInAttesaESiRiprova(): void
    {
        $sid = $this->verbale();
        $this->firmaSuUsign($this->avvia());
        // la query della fonte fallisce: nel portale (mysqli_report spento) la scrivania risulterebbe soltanto vuota
        self::$conn->query('RENAME TABLE didattica_sedute TO didattica_sedute_via');
        try {
            self::assertSame(0, $this->firma()->aggiorna());
        } finally {
            self::$conn->query('RENAME TABLE didattica_sedute_via TO didattica_sedute');
        }
        self::assertSame(['aperto', 1], [$this->processo()['stato'], (int) $this->processo()['tentativi']]);
        self::assertStringContainsString('didattica_sedute', (string) $this->processo()['ultimo_errore']);
        self::assertSame(['attesa', null], [$this->file()['esito'], $this->file()['percorso_copia']]);
        self::assertSame(MYSQLI_REPORT_OFF, (new \mysqli_driver())->report_mode, 'gli errori del database tornano silenziosi');
        // la fonte è tornata
        self::assertSame(1, $this->firma()->aggiorna());
        self::assertSame(['firmato', 'registrato'], [$this->processo()['stato'], $this->file()['esito']]);
        self::assertSame('coordinatore', $this->statoVerbale($sid));
    }

    public function testProcessoSparitoSiChiude(): void
    {
        $this->verbale();
        $token = $this->avvia();
        unset($this->usign->processi[$token]);
        self::assertSame(1, $this->firma()->aggiorna());
        self::assertSame(['chiuso', 'attesa'], [$this->processo()['stato'], $this->file()['esito']]);
        self::assertNotSame('', $this->processo()['ultimo_errore']);
        self::assertNotNull($this->processo()['chiuso_il']);
        self::assertStringNotContainsString($token, (string) $this->processo()['ultimo_errore']);
        self::assertSame(0, $this->firma()->aggiorna());
    }

    public function testDopoNovantaseiTentativiRestaApertaESiControllaAncora(): void
    {
        $sid = $this->verbale();
        $token = $this->avvia();
        $id = (int) $this->processo()['id'];
        // i controlli chiesti dalla persona (apertura della pagina, «Ho firmato, aggiorna») non si contano
        $this->usign->guasta('stato');
        self::assertSame(0, $this->firma()->aggiorna(1));
        $this->usign->guasta('stato');
        self::assertTrue($this->firma()->aggiornaUno($id, 1));
        self::assertSame(['aperto', 0], [$this->processo()['stato'], (int) $this->processo()['tentativi']]);
        self::assertNotSame('', $this->processo()['ultimo_errore']);
        // quelli del cron sì, e al novantaseiesimo non ci si arrende
        for ($i = 0; $i < FirmaRemota::TENTATIVI_AVVISO; $i++) {
            $this->usign->guasta('stato');
            self::assertSame(0, $this->firma()->aggiorna());
        }
        self::assertSame(['aperto', 96, null], [$this->processo()['stato'], (int) $this->processo()['tentativi'], $this->processo()['chiuso_il']]);
        self::assertStringContainsString('è già in firma su U-Sign', (string) $this->firma()->avvia($this->utente(), $this->scrivania())['errore']);
        // U-Sign torna: la firma si registra
        $this->firmaSuUsign($token);
        self::assertSame(1, $this->firma()->aggiorna());
        self::assertSame('coordinatore', $this->statoVerbale($sid));
    }

    public function testUnControlloRiuscitoAzzeraIlConto(): void
    {
        $this->verbale();
        $this->avvia();
        $this->db->esegui('UPDATE firma_remota_processi SET tentativi = 50');
        self::assertSame(0, $this->firma()->aggiorna());
        self::assertSame(0, (int) $this->processo()['tentativi']);
    }

    public function testAggiornaUnoSoloQuellaRichiestaESoloSePropria(): void
    {
        $sid = $this->verbale();
        $primo = $this->avvia();
        $id = (int) $this->processo()['id'];
        $altro = $this->verbale('Consiglio di Scienze');
        self::assertNull($this->firma()->avvia($this->utente(), array_values(array_filter($this->scrivania(), static fn (DocumentoDaFirmare $d): bool => $d->id === $altro)))['errore']);
        $secondo = (string) array_key_last($this->usign->processi);
        $this->firmaSuUsign($primo);
        $this->firmaSuUsign($secondo);

        self::assertFalse($this->firma()->aggiornaUno($id, 2), 'di un\'altra persona');
        self::assertFalse($this->firma()->aggiornaUno($id + 100, 1));
        self::assertSame('segretario', $this->statoVerbale($sid));
        self::assertTrue($this->firma()->aggiornaUno($id, 1));
        self::assertSame(['coordinatore', 'segretario'], [$this->statoVerbale($sid), $this->statoVerbale($altro)]);
        // già chiusa: non si tocca di nuovo
        self::assertTrue($this->firma()->aggiornaUno($id, 1));
        self::assertSame(1, $this->quante('Firma registrata da U-Sign'));
    }

    public function testTettoDeiSessantaMegabyte(): void
    {
        $file = [];
        $documenti = [];
        foreach ([1, 2, 3] as $n) {
            $file[$n] = (string) tempnam(sys_get_temp_dir(), 'pdf');
            $h = fopen($file[$n], 'r+');
            ftruncate($h, 21 * 1024 * 1024);
            fclose($h);
            $documenti[] = new DocumentoDaFirmare('verbale', $n, 'Verbale ' . $n, '', 0, 'firma_verbale.php?t=x', $file[$n], 'verbale_' . $n . '.pdf', static fn (string $pdf): ?string => null);
        }
        try {
            $esito = $this->firma()->avvia($this->utente(), $documenti);
        } finally {
            array_map('unlink', $file);
        }
        self::assertNull($esito['link']);
        self::assertStringContainsString('superano insieme i 60 MB', (string) $esito['errore']);
        self::assertSame([], $this->usign->processi);
    }

    public function testAnnullaSoloIlProprietario(): void
    {
        $this->verbale();
        $token = $this->avvia();
        $id = (int) $this->processo()['id'];
        self::assertSame('Richiesta di firma non trovata.', $this->firma()->annulla($id, $this->utente(2))['errore']);
        self::assertSame(['aperto', 'sent-to-user'], [$this->processo()['stato'], $this->usign->processi[$token]['stato']]);
        $this->usign->guasta('elimina');
        self::assertNotNull($this->firma()->annulla($id, $this->utente())['errore']);
        self::assertSame('aperto', $this->processo()['stato'], 'U-Sign non ha annullato: resta com\'era');
        // U-Sign non lo conosce più: va bene lo stesso
        $this->usign->guasta('elimina', ErroreUSign::daRisposta(500, 'Unable to get process', 'process not found', [$token]));
        self::assertNull($this->firma()->annulla($id, $this->utente())['errore']);
        self::assertSame('annullato', $this->processo()['stato']);
        self::assertSame(1, $this->quante('Firma con U-Sign annullata'));
        self::assertNotNull($this->firma()->annulla($id, $this->utente())['errore'], 'già annullata');
    }

    public function testIlTokenNonFinisceNelRegistroNeiLogENegliErrori(): void
    {
        $sid = $this->verbale();
        $token = $this->avvia();
        $this->usign->guasta('stato', new ErroreUSign('Guasto sul processo ' . $token, 500));
        self::assertSame(0, $this->firma()->aggiorna(), 'nessuna eccezione');
        self::assertSame(['aperto', 1], [$this->processo()['stato'], (int) $this->processo()['tentativi']]);
        self::assertStringStartsWith('Guasto sul processo fint…', (string) $this->processo()['ultimo_errore']);
        // un PDF senza la firma in più: errore del modulo, con la copia
        $this->usign->firma($token);
        self::assertSame(1, $this->firma()->aggiorna());
        self::assertSame('errore', $this->file()['esito']);
        self::assertNotSame('', (string) $this->file()['messaggio']);
        self::assertFileExists(RADICE_SITO . '/' . $this->file()['percorso_copia']);
        self::assertSame('segretario', $this->statoVerbale($sid));
        $attesa = $this->firma()->inAttesa(1);
        self::assertCount(1, $attesa, 'resta in vista per il file in errore');
        self::assertSame('', $attesa[0]['ultimo_errore']);

        $registro = (string) json_encode($this->db->righe('SELECT * FROM log_attivita'), JSON_UNESCAPED_UNICODE);
        self::assertStringContainsString('Firma con U-Sign avviata', $registro);
        self::assertStringNotContainsString($token, $registro);
        $log = (string) file_get_contents($this->log);
        self::assertStringContainsString('[FirmaRemota] processo', $log);
        self::assertStringNotContainsString($token, $log);
    }

    // ---- «Firma qui» (dentro il portale) ----

    public function testFirmaQuiSpentaFinoAllInterruttore(): void
    {
        $this->verbale();
        self::assertFalse($this->firma()->quiAccesa());
        self::assertFalse($this->firma()->quiDisponibile($this->utente()));
        self::assertSame('La firma qui non è disponibile per il tuo account.', $this->firma()->avvia($this->utente(), $this->scrivania(), true)['errore']);
        self::assertSame([], $this->usign->processi);
        $this->accendiQui();
        self::assertTrue($this->firma()->quiAccesa());
        self::assertTrue($this->firma()->quiDisponibile($this->utente()));
        self::assertFalse($this->firma()->quiDisponibile($this->utente(2)), 'senza certificato per U-Sign');
        self::assertSame(['base' => 'https://firma.example.org/my-web-firma', 'origine' => 'https://firma.example.org'], $this->firma()->indirizzoSdk());
        file_put_contents($this->envFile, "USIGN_FIRMA_QUI=1\n");
        $this->monta();
        self::assertFalse($this->firma()->quiAccesa(), 'senza la firma con U-Sign l\'interruttore non vale');
        self::assertNull($this->firma()->indirizzoSdk());
    }

    public function testAvviaQuiSincronoSenzaAssegnareERegistra(): void
    {
        $this->accendiQui();
        $sid = $this->verbale();
        // se il portale li chiamasse, l'avvio fallirebbe
        $this->usign->guasta('assegna');
        $this->usign->guasta('link');
        $r = $this->firma()->avvia($this->utente(), $this->scrivania(), true);
        self::assertNull($r['errore']);
        self::assertSame('', $r['link']);
        $token = (string) $r['token'];
        self::assertFalse($this->usign->processi[$token]['richiesta']->asincrono);
        self::assertSame('upload', $this->usign->processi[$token]['stato'], 'non assegnato');
        self::assertSame([(int) $this->processo()['id'], 'qui', ''], [$r['processoId'], $this->processo()['modo'], $this->processo()['link']]);
        self::assertSame([], $this->usign->notificati);

        self::assertSame(0, $this->firma()->aggiorna(), 'non ha ancora firmato');
        self::assertSame('aperto', $this->processo()['stato']);
        $this->firmaSuUsign($token);
        self::assertSame(1, $this->firma()->aggiorna(1));
        self::assertSame(['firmato', 'coordinatore', 'registrato'], [$this->processo()['stato'], $this->statoVerbale($sid), $this->file()['esito']]);

        $registro = json_encode($this->db->righe('SELECT * FROM log_attivita')) . file_get_contents($this->log);
        self::assertStringNotContainsString($token, $registro);
    }

    public function testIlTokenSoloAlProprietarioESoloSeAperto(): void
    {
        $this->accendiQui();
        $this->usign->aggiungiUtente(new UtenteUSign('altro@x.it', statoCertificato: 'VALID'));
        $this->verbale();
        $r = $this->firma()->avvia($this->utente(), $this->scrivania(), true);
        $id = (int) $r['processoId'];
        self::assertSame($r['token'], $this->firma()->perFirmareQui($id, $this->utente()));
        self::assertNull($this->firma()->perFirmareQui($id, $this->utente(2)), 'di un altro');
        self::assertNull($this->firma()->perFirmareQui($id + 1, $this->utente()), 'che non c\'è');
        self::assertNull($this->firma()->richiesta($id, 2));
        self::assertSame('qui', $this->firma()->richiesta($id, 1)['modo'] ?? '');
        self::assertNull($this->firma()->annulla($id, $this->utente())['errore']);
        self::assertNull($this->firma()->perFirmareQui($id, $this->utente()), 'annullata');

        // un processo sul sito di U-Sign non dà mai il token
        $this->avvia();
        self::assertSame('pagina', $this->processo()['modo']);
        self::assertNull($this->firma()->perFirmareQui((int) $this->processo()['id'], $this->utente()));
    }

    public function testUnaFirmaQuiLasciataAMetaSiEliminaDopoMezzOra(): void
    {
        $this->accendiQui();
        $sid = $this->verbale();
        $token = (string) $this->firma()->avvia($this->utente(), $this->scrivania(), true)['token'];
        $this->invecchia(FirmaRemota::MINUTI_QUI - 1);
        self::assertSame(0, $this->firma()->aggiorna());
        self::assertSame('aperto', $this->processo()['stato']);

        $this->invecchia(FirmaRemota::MINUTI_QUI + 1);
        $this->usign->guasta('elimina');
        self::assertSame(0, $this->firma()->aggiorna(), 'U-Sign non cancella: si riprova');
        self::assertSame('aperto', $this->processo()['stato']);
        self::assertSame(1, $this->firma()->aggiorna(1));
        self::assertSame(['annullato', 'deleted'], [$this->processo()['stato'], $this->usign->processi[$token]['stato']]);
        self::assertSame([], $this->firma()->inAttesa(1));
        self::assertSame('segretario', $this->statoVerbale($sid), 'il documento resta da firmare');
        self::assertSame(1, $this->quante('Firma con U-Sign annullata'));
        self::assertNull($this->firma()->avvia($this->utente(), $this->scrivania(), true)['errore'], 'e si può rifare');
    }

    public function testScadutaMaFirmataSiRegistraEQuelleSulSitoNonScadono(): void
    {
        $this->accendiQui();
        $sid = $this->verbale();
        $token = (string) $this->firma()->avvia($this->utente(), $this->scrivania(), true)['token'];
        $this->firmaSuUsign($token);
        $this->invecchia(120);
        self::assertSame(1, $this->firma()->aggiorna());
        self::assertSame(['firmato', 'coordinatore'], [$this->processo()['stato'], $this->statoVerbale($sid)]);

        $altro = $this->verbale('Consiglio di Scienze');
        $this->firma()->avvia($this->utente(), $this->scrivania());
        $this->invecchia(120);
        self::assertSame(0, $this->firma()->aggiorna());
        self::assertSame(['aperto', 'pagina', 'segretario'], [$this->processo()['stato'], $this->processo()['modo'], $this->statoVerbale($altro)]);
    }
}
