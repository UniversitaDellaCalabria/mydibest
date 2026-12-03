<?php

declare(strict_types=1);

namespace Tests\Integration\Firme;

use App\Firme\AzioniFirmaRemota;
use App\Firme\FirmaRemota;

/** I pulsanti e il riquadro della firma con U-Sign nella scrivania delle firme (App\Firme\AzioniFirmaRemota). */
final class AzioniFirmaRemotaTest extends FirmaRemotaBase
{
    private function azioni(): AzioniFirmaRemota
    {
        return new AzioniFirmaRemota($this->firma());
    }

    /**
     * @param array<string, mixed> $dati
     * @return array{tipo: string, messaggio: string, link: string}
     */
    private function premi(string $azione, array $dati = [], int $chi = 1): array
    {
        return $this->azioni()->esegui($azione, $dati, $this->utente($chi), $chi === 1 ? $this->scrivania() : []);
    }

    /** @return array<string, mixed> */
    private function riquadro(): array
    {
        return $this->azioni()->riquadro($this->utente(), $this->scrivania());
    }

    private function token(): string
    {
        return (string) array_key_last($this->usign->processi);
    }

    public function testAvvioDalleSpunteEDallaRiga(): void
    {
        $sid = $this->verbale();
        $altro = $this->verbale('Consiglio di Scienze');
        self::assertTrue($this->azioni()->puoAvviare($this->utente()));
        self::assertSame(['richieste' => [], 'inFirma' => [], 'aperte' => false, 'azioni' => true], $this->riquadro());
        self::assertSame('Seleziona almeno un documento da firmare.', $this->premi(AzioniFirmaRemota::AVVIA)['messaggio']);
        self::assertSame('Seleziona almeno un documento da firmare.', $this->premi(AzioniFirmaRemota::AVVIA, ['scelti' => ['verbale:999', 'x', ['verbale:1']]])['messaggio']);
        self::assertSame([], $this->usign->processi);

        // il pulsante della riga vale da solo, qualunque cosa sia spuntata
        $e = $this->premi(AzioniFirmaRemota::AVVIA, ['usign_riga' => 'verbale:' . $sid, 'scelti' => ['verbale:' . $altro]]);
        self::assertSame('success', $e['tipo']);
        self::assertStringStartsWith('Richiesta creata.', $e['messaggio']);
        self::assertStringStartsWith('https://', $e['link']);
        self::assertCount(1, $this->usign->processi[$this->token()]['file']);
        $r = $this->riquadro();
        self::assertSame(['verbale:' . $sid => true], $r['inFirma']);
        self::assertTrue($r['aperte']);
        self::assertSame(['aperto', 'Aspetta la tua firma su U-Sign', '', $e['link']], [$r['richieste'][0]['stato'], $r['richieste'][0]['testo'], $r['richieste'][0]['nota'], $r['richieste'][0]['link']]);
        self::assertSame([['titolo' => 'Verbale · Consiglio di Biologia', 'messaggio' => '', 'pagina' => '']], $r['richieste'][0]['documenti']);

        // con tutti spuntati, quello già in firma resta fuori
        $primo = $this->token();
        $due = $this->premi(AzioniFirmaRemota::AVVIA, ['scelti' => ['verbale:' . $sid, 'verbale:' . $altro]]);
        self::assertSame('success', $due['tipo']);
        self::assertStringContainsString('Un documento era già in firma', $due['messaggio']);
        self::assertCount(1, $this->usign->processi[$this->token()]['file']);
        $tre = $this->premi(AzioniFirmaRemota::AVVIA, ['scelti' => ['verbale:' . $sid]]);
        self::assertSame('warning', $tre['tipo']);
        self::assertStringContainsString('già in firma su U-Sign', $tre['messaggio']);
        self::assertCount(2, $this->usign->processi);

        // il token non esce in niente di quello che la pagina riceve
        $visto = (string) json_encode([$e, $due, $tre, $this->riquadro()]);
        self::assertStringNotContainsString($primo, $visto);
        self::assertStringNotContainsString($this->token(), $visto);
    }

    public function testAperturaEAggiorna(): void
    {
        $sid = $this->verbale();
        self::assertNull($this->azioni()->apertura($this->utente()), 'niente di aperto');
        $this->premi(AzioniFirmaRemota::AVVIA, ['usign_riga' => 'verbale:' . $sid]);
        $id = (int) $this->processo()['id'];
        self::assertNull($this->azioni()->apertura($this->utente()), 'non ha ancora firmato');
        self::assertStringContainsString('non risulta ancora completata', $this->premi(AzioniFirmaRemota::AGGIORNA, ['processo' => (string) $id])['messaggio']);
        $this->usign->guasta('stato');
        self::assertSame('warning', $this->premi(AzioniFirmaRemota::AGGIORNA, ['processo' => (string) $id])['tipo']);
        self::assertSame('L\'ultimo controllo non è riuscito: il portale riprova da solo.', $this->riquadro()['richieste'][0]['nota']);

        $this->firmaSuUsign($this->token());
        self::assertSame(['tipo' => 'success', 'messaggio' => '1 documento firmato e registrato.', 'link' => ''], $this->premi(AzioniFirmaRemota::AGGIORNA, ['processo' => (string) $id]));
        self::assertSame('coordinatore', $this->statoVerbale($sid));
        self::assertSame([], $this->riquadro()['richieste']);
    }

    public function testAllAperturaSiRegistra(): void
    {
        $sid = $this->verbale();
        $altro = $this->verbale('Consiglio di Scienze');
        $this->premi(AzioniFirmaRemota::AVVIA, ['scelti' => ['verbale:' . $sid, 'verbale:' . $altro]]);
        $this->firmaSuUsign($this->token());
        self::assertSame('2 documenti firmati e registrati.', $this->azioni()->apertura($this->utente()));
        self::assertNull($this->azioni()->apertura($this->utente()));
    }

    public function testHoFirmatoControllaQuellaRichiestaAncheSeNonETraLePiuFerme(): void
    {
        $sid = [];
        $token = [];
        for ($i = 0; $i <= AzioniFirmaRemota::PER_VOLTA; $i++) {
            $sid[$i] = $this->verbale('Consiglio ' . $i);
            $this->premi(AzioniFirmaRemota::AVVIA, ['usign_riga' => 'verbale:' . $sid[$i]]);
            $token[$i] = $this->token();
        }
        // l'ultima è quella controllata più di recente: con le 5 più ferme resterebbe fuori
        $id = (int) $this->processo()['id'];
        $this->db->esegui('UPDATE firma_remota_processi SET aggiornato_il = NOW() - INTERVAL 1 HOUR WHERE id <> ?', [$id]);
        $this->firmaSuUsign($token[AzioniFirmaRemota::PER_VOLTA]);
        $this->firmaSuUsign($token[0]);
        self::assertSame('1 documento firmato e registrato.', $this->premi(AzioniFirmaRemota::AGGIORNA, ['processo' => (string) $id])['messaggio']);
        self::assertSame('coordinatore', $this->statoVerbale($sid[AzioniFirmaRemota::PER_VOLTA]));
        self::assertSame('segretario', $this->statoVerbale($sid[0]), 'le altre richieste non si controllano');
    }

    public function testAvvisoQuandoUSignNonRispondeDaTempo(): void
    {
        $sid = $this->verbale();
        $this->premi(AzioniFirmaRemota::AVVIA, ['usign_riga' => 'verbale:' . $sid]);
        $this->db->esegui('UPDATE firma_remota_processi SET tentativi = ?', [FirmaRemota::TENTATIVI_AVVISO - 1]);
        self::assertSame('', $this->riquadro()['richieste'][0]['nota']);
        $this->usign->guasta('stato');
        $this->firma()->aggiorna();
        $r = $this->riquadro();
        self::assertSame(['aperto', 'Aspetta la tua firma su U-Sign', true], [$r['richieste'][0]['stato'], $r['richieste'][0]['testo'], $r['aperte']]);
        self::assertSame(
            'Da tempo il portale non riesce a controllare questa richiesta. Se hai già firmato, la firma verrà registrata appena il controllo riesce; altrimenti puoi annullare la richiesta (se non riesce, scrivi all\'assistenza).',
            $r['richieste'][0]['nota']
        );
        self::assertSame(['verbale:' . $sid => true], $r['inFirma']);
    }

    public function testRifiutoEdErroreNelRiquadro(): void
    {
        $sid = $this->verbale();
        $this->premi(AzioniFirmaRemota::AVVIA, ['usign_riga' => 'verbale:' . $sid]);
        $this->usign->rifiuta($this->token(), 'Manca un allegato');
        self::assertNull($this->azioni()->apertura($this->utente()));
        $r = $this->riquadro();
        self::assertSame(['rifiutato', 'Hai rifiutato: Manca un allegato', false], [$r['richieste'][0]['stato'], $r['richieste'][0]['testo'], $r['aperte']]);
        self::assertSame([], $r['inFirma']);
        self::assertSame('Richiesta di firma annullata.', $this->premi(AzioniFirmaRemota::ANNULLA, ['processo' => (string) $r['richieste'][0]['id']])['messaggio']);
        self::assertSame([], $this->riquadro()['richieste']);

        // un PDF tornato senza la firma in più: il messaggio del modulo e il link alla pagina del documento
        $this->premi(AzioniFirmaRemota::AVVIA, ['usign_riga' => 'verbale:' . $sid]);
        $this->usign->firma($this->token());
        self::assertNull($this->azioni()->apertura($this->utente()), 'chiuso ma niente di registrato');
        $r = $this->riquadro();
        self::assertSame('problema', $r['richieste'][0]['stato']);
        self::assertNotSame('', $r['richieste'][0]['documenti'][0]['messaggio']);
        self::assertStringStartsWith('firma_verbale.php?t=', $r['richieste'][0]['documenti'][0]['pagina']);
    }

    public function testAnnullaSoloLeProprieEAzioniNonValide(): void
    {
        $sid = $this->verbale();
        $this->premi(AzioniFirmaRemota::AVVIA, ['usign_riga' => 'verbale:' . $sid]);
        $id = (string) $this->processo()['id'];
        self::assertSame(['tipo' => 'warning', 'messaggio' => 'Richiesta di firma non trovata.', 'link' => ''], $this->premi(AzioniFirmaRemota::ANNULLA, ['processo' => $id], 2));
        self::assertSame('warning', $this->premi(AzioniFirmaRemota::ANNULLA, ['processo' => [$id]])['tipo']);
        self::assertSame('Azione non riconosciuta.', $this->premi('usign_altro', ['processo' => $id])['messaggio']);
        self::assertSame('Azione non riconosciuta.', $this->azioni()->esegui(AzioniFirmaRemota::ANNULLA, ['processo' => $id], [], [])['messaggio']);
        // l'aggiornamento chiesto da un altro è negato e non tocca la richiesta di questo
        $this->firmaSuUsign($this->token());
        self::assertSame(['tipo' => 'warning', 'messaggio' => 'Richiesta di firma non trovata.', 'link' => ''], $this->premi(AzioniFirmaRemota::AGGIORNA, ['processo' => $id], 2));
        self::assertSame(['aperto', 'segretario'], [$this->processo()['stato'], $this->statoVerbale($sid)]);
        // annulla di una richiesta già firmata: si registra
        $e = $this->premi(AzioniFirmaRemota::ANNULLA, ['processo' => $id]);
        self::assertSame('success', $e['tipo']);
        self::assertStringContainsString('la richiesta non si annulla', $e['messaggio']);
        self::assertSame('coordinatore', $this->statoVerbale($sid));
    }

    public function testSenzaConfigurazioneSiVedonoSoloLeRichieste(): void
    {
        $sid = $this->verbale();
        $this->premi(AzioniFirmaRemota::AVVIA, ['usign_riga' => 'verbale:' . $sid]);
        file_put_contents($this->envFile, "\n");
        $this->monta();
        self::assertFalse($this->azioni()->puoAvviare($this->utente()));
        $r = $this->riquadro();
        self::assertFalse($r['azioni']);
        self::assertCount(1, $r['richieste']);
        self::assertNull($this->azioni()->apertura($this->utente()));
        self::assertSame('warning', $this->premi(AzioniFirmaRemota::AGGIORNA)['tipo']);
        self::assertSame('warning', $this->premi(AzioniFirmaRemota::ANNULLA, ['processo' => (string) $this->processo()['id']])['tipo']);
    }

    // ---- «Firma qui» (dentro il portale) ----

    public function testInterruttoreSpentoNienteDiNuovo(): void
    {
        $sid = $this->verbale();
        self::assertFalse($this->azioni()->puoFirmareQui($this->utente()));
        $e = $this->premi(AzioniFirmaRemota::QUI, ['usign_qui_riga' => 'verbale:' . $sid]);
        self::assertSame(['tipo' => 'warning', 'messaggio' => 'La firma qui non è disponibile in questo momento.', 'link' => ''], $e);
        self::assertSame([], $this->usign->processi);

        // una richiesta qui rimasta aperta dopo aver spento: si può solo annullare
        $this->accendiQui();
        $this->premi(AzioniFirmaRemota::QUI, ['usign_qui_riga' => 'verbale:' . $sid]);
        $id = (string) $this->processo()['id'];
        file_put_contents($this->envFile, "USIGN_URL=https://firma.example.org/my-web-firma/\nUSIGN_UTENTE=a\nUSIGN_PASSWORD=b\n");
        $this->monta();
        $r = $this->riquadro()['richieste'][0];
        self::assertSame([true, false, ''], [$r['qui'], $r['continua'], $r['link']]);
        self::assertSame('warning', $this->premi(AzioniFirmaRemota::QUI_RIPRENDI, ['processo' => $id])['tipo']);
        self::assertSame('Richiesta di firma annullata.', $this->premi(AzioniFirmaRemota::ANNULLA, ['processo' => $id])['messaggio']);
    }

    public function testFirmaQuiApreLaSchermataERiprendeLaStessa(): void
    {
        $this->accendiQui();
        $sid = $this->verbale();
        self::assertTrue($this->azioni()->puoFirmareQui($this->utente()));
        self::assertSame('Seleziona almeno un documento da firmare.', $this->premi(AzioniFirmaRemota::QUI)['messaggio']);

        $e = $this->premi(AzioniFirmaRemota::QUI, ['usign_qui_riga' => 'verbale:' . $sid]);
        self::assertSame(['info', ''], [$e['tipo'], $e['messaggio']]);
        $id = (int) $this->processo()['id'];
        self::assertSame([
            'processo' => $id, 'token' => $this->token(), 'titoli' => ['Verbale · Consiglio di Biologia'], 'chiavi' => ['verbale:' . $sid],
            'base' => 'https://firma.example.org/my-web-firma', 'origine' => 'https://firma.example.org',
        ], $e['schermata']);

        $r = $this->riquadro();
        self::assertSame(['verbale:' . $sid => true], $r['inFirma']);
        self::assertFalse($r['aperte'], 'la pagina non si ricarica da sé: non si aspetta niente dal sito di U-Sign');
        self::assertSame(['aperto', 'La firma qui nel portale non è ancora completata', true, true, ''], [$r['richieste'][0]['stato'], $r['richieste'][0]['testo'], $r['richieste'][0]['qui'], $r['richieste'][0]['continua'], $r['richieste'][0]['link']]);
        self::assertStringNotContainsString($this->token(), (string) json_encode($r));

        // di nuovo sugli stessi documenti, o «Continua la firma»: lo stesso processo
        self::assertSame($e['schermata'], $this->premi(AzioniFirmaRemota::QUI, ['scelti' => ['verbale:' . $sid]])['schermata']);
        self::assertSame($e['schermata'], $this->premi(AzioniFirmaRemota::QUI_RIPRENDI, ['processo' => (string) $id])['schermata']);
        self::assertCount(1, $this->usign->processi);

        // con un documento nuovo accanto: processo nuovo solo per quello
        $altro = $this->verbale('Consiglio di Scienze');
        $due = $this->premi(AzioniFirmaRemota::QUI, ['scelti' => ['verbale:' . $sid, 'verbale:' . $altro]]);
        self::assertSame('Un documento era già in firma e non è in questa richiesta.', $due['messaggio']);
        self::assertSame(['verbale:' . $altro], $due['schermata']['chiavi']);
        self::assertCount(2, $this->usign->processi);

        // la richiesta di un altro non si riprende
        $x = $this->premi(AzioniFirmaRemota::QUI_RIPRENDI, ['processo' => (string) $id], 2);
        self::assertSame('warning', $x['tipo']);
        self::assertArrayNotHasKey('schermata', $x);
    }

    public function testFirmaEseguitaNelRiquadroSiRegistra(): void
    {
        $this->accendiQui();
        $sid = $this->verbale();
        $altro = $this->verbale('Consiglio di Scienze');
        $this->premi(AzioniFirmaRemota::QUI, ['scelti' => ['verbale:' . $sid, 'verbale:' . $altro]]);
        $id = (string) $this->processo()['id'];

        $prima = $this->premi(AzioniFirmaRemota::QUI_FATTO, ['processo' => $id]);
        self::assertSame(['tipo' => 'info', 'messaggio' => 'La firma non risulta ancora: riprova tra qualche secondo.', 'link' => '', 'controlla' => (int) $id], $prima);
        self::assertSame(['tipo' => 'warning', 'messaggio' => 'Richiesta di firma non trovata.', 'link' => ''], $this->premi(AzioniFirmaRemota::QUI_FATTO, ['processo' => $id], 2));

        $this->firmaSuUsign($this->token());
        $dopo = $this->premi(AzioniFirmaRemota::QUI_FATTO, ['processo' => $id]);
        self::assertSame(['tipo' => 'success', 'messaggio' => '2 documenti firmati e registrati.', 'link' => ''], $dopo);
        self::assertSame(['coordinatore', 'coordinatore'], [$this->statoVerbale($sid), $this->statoVerbale($altro)]);
        // un secondo invio dice la stessa cosa
        self::assertSame($dopo, $this->premi(AzioniFirmaRemota::QUI_FATTO, ['processo' => $id]));
    }

    public function testRipresaDopoAverGiaFirmatoERegistrazioneFallita(): void
    {
        $this->accendiQui();
        $sid = $this->verbale();
        $this->premi(AzioniFirmaRemota::QUI, ['usign_qui_riga' => 'verbale:' . $sid]);
        $this->firmaSuUsign($this->token());
        $e = $this->premi(AzioniFirmaRemota::QUI_RIPRENDI, ['processo' => (string) $this->processo()['id']]);
        self::assertSame('1 documento firmato e registrato.', $e['messaggio']);
        self::assertArrayNotHasKey('schermata', $e);

        // un PDF tornato senza la firma in più non si registra
        $altro = $this->verbale('Consiglio di Scienze');
        $this->premi(AzioniFirmaRemota::QUI, ['usign_qui_riga' => 'verbale:' . $altro]);
        $this->usign->firma($this->token());
        $e = $this->premi(AzioniFirmaRemota::QUI_FATTO, ['processo' => (string) $this->processo()['id']]);
        self::assertSame(['warning', 'Non tutti i documenti firmati sono stati registrati: controlla il riquadro delle richieste.'], [$e['tipo'], $e['messaggio']]);
        self::assertSame('segretario', $this->statoVerbale($altro));
    }

    public function testRipresaVicinoAllaScadenza(): void
    {
        $this->accendiQui();
        $sid = $this->verbale();
        $altro = $this->verbale('Consiglio di Scienze');
        $prima = $this->premi(AzioniFirmaRemota::QUI, ['scelti' => ['verbale:' . $sid, 'verbale:' . $altro]])['schermata'];
        $id = (string) $prima['processo'];

        $this->invecchia(5);
        self::assertSame($prima, $this->premi(AzioniFirmaRemota::QUI_RIPRENDI, ['processo' => $id])['schermata']);
        self::assertCount(1, $this->usign->processi);

        $this->invecchia(25);
        $e = $this->premi(AzioniFirmaRemota::QUI_RIPRENDI, ['processo' => $id]);
        self::assertSame(['info', 'La richiesta di prima era scaduta: ne ho preparata una nuova.'], [$e['tipo'], $e['messaggio']]);
        self::assertSame('deleted', $this->usign->processi[$prima['token']]['stato']);
        self::assertSame('annullato', $this->db->valore('SELECT stato FROM firma_remota_processi WHERE id = ?', [(int) $id]));
        $nuova = $e['schermata'];
        self::assertNotSame($prima['token'], $nuova['token']);
        self::assertSame([(int) $this->processo()['id'], $this->token(), $prima['chiavi']], [$nuova['processo'], $nuova['token'], $nuova['chiavi']]);
        self::assertSame(['qui', 'aperto'], [$this->processo()['modo'], $this->processo()['stato']]);

        // lo stesso da «Firma qui» sui documenti già in firma; se intanto aveva firmato si registra e basta
        $this->invecchia(25);
        $this->firmaSuUsign($this->token());
        $e = $this->premi(AzioniFirmaRemota::QUI, ['scelti' => $prima['chiavi']]);
        self::assertSame('2 documenti firmati e registrati.', $e['messaggio']);
        self::assertArrayNotHasKey('schermata', $e);
        self::assertCount(2, $this->usign->processi);
        self::assertSame(['coordinatore', 'coordinatore'], [$this->statoVerbale($sid), $this->statoVerbale($altro)]);
    }

    public function testDallaSchermataQuiSiPassaAlSitoDiUSign(): void
    {
        $this->accendiQui();
        $sid = $this->verbale();
        $this->premi(AzioniFirmaRemota::QUI, ['usign_qui_riga' => 'verbale:' . $sid]);
        $vecchio = $this->token();
        $id = (string) $this->processo()['id'];

        $e = $this->premi(AzioniFirmaRemota::AVVIA, ['lascia' => $id, 'scelti' => ['verbale:' . $sid]]);
        self::assertSame('success', $e['tipo']);
        self::assertStringStartsWith('https://', $e['link']);
        self::assertSame('deleted', $this->usign->processi[$vecchio]['stato']);
        self::assertSame(['pagina', 'sent-to-user'], [$this->processo()['modo'], $this->usign->processi[$this->token()]['stato']]);

        // «lascia» non annulla le richieste sul sito di U-Sign
        $nuovo = (string) $this->processo()['id'];
        self::assertSame('warning', $this->premi(AzioniFirmaRemota::AVVIA, ['lascia' => $nuovo, 'scelti' => ['verbale:' . $sid]])['tipo']);
        self::assertSame('aperto', $this->processo()['stato']);

        // se intanto aveva firmato nel riquadro si registra e basta
        $altro = $this->verbale('Consiglio di Scienze');
        $this->premi(AzioniFirmaRemota::QUI, ['usign_qui_riga' => 'verbale:' . $altro]);
        $this->firmaSuUsign($this->token());
        $quanti = count($this->usign->processi);
        $e = $this->premi(AzioniFirmaRemota::AVVIA, ['lascia' => (string) $this->processo()['id'], 'scelti' => ['verbale:' . $altro]]);
        self::assertStringStartsWith('Avevi già firmato', $e['messaggio']);
        self::assertSame(['coordinatore', $quanti], [$this->statoVerbale($altro), count($this->usign->processi)]);
    }

    // ---- le pagine del link email (lettera, verbale, pratica) ----

    /** @return array{chiave: string, sito: bool, qui: bool, inFirma: bool, quiAperta: int, quiPuo: bool} */
    private function perPagina(string $link): array
    {
        return $this->azioni()->perPagina($this->utente(), $this->scrivania(), $link);
    }

    public function testStatoPerLaPagina(): void
    {
        $sid = $this->verbale();
        $link = $this->scrivania()[0]->linkFirma;
        $niente = ['chiave' => '', 'sito' => false, 'qui' => false, 'inFirma' => false, 'quiAperta' => 0, 'quiPuo' => false];
        $stato = static fn (bool $sito, bool $qui, bool $inFirma, int $quiAperta = 0, bool $quiPuo = false): array => ['chiave' => 'verbale:' . $sid, 'sito' => $sito, 'qui' => $qui, 'inFirma' => $inFirma, 'quiAperta' => $quiAperta, 'quiPuo' => $quiPuo];

        self::assertSame($stato(true, false, false), $this->perPagina($link), 'interruttore spento: solo il sito di U-Sign');
        self::assertSame($niente, $this->perPagina('firma_verbale.php?t=altro'));
        self::assertSame($niente, $this->azioni()->perPagina($this->utente(2), [], $link));

        $this->premi(AzioniFirmaRemota::AVVIA, ['usign_riga' => 'verbale:' . $sid]);
        self::assertSame($stato(false, false, true), $this->perPagina($link), 'in firma sul sito di U-Sign');
        $this->premi(AzioniFirmaRemota::ANNULLA, ['processo' => (string) $this->processo()['id']]);

        $this->accendiQui();
        self::assertSame($stato(true, true, false, 0, true), $this->perPagina($link));
        $this->premi(AzioniFirmaRemota::QUI, ['usign_qui_riga' => 'verbale:' . $sid]);
        self::assertSame($stato(false, false, true, (int) $this->processo()['id'], true), $this->perPagina($link));
    }

    public function testInterruttoreSpentoAFirmaIniziataSoloAnnulla(): void
    {
        require_once RADICE_SITO . '/inc/ui.php';
        require_once RADICE_SITO . '/inc/firma_usign_pagina.php';
        $this->accendiQui();
        $sid = $this->verbale();
        $link = $this->scrivania()[0]->linkFirma;
        $this->premi(AzioniFirmaRemota::QUI, ['usign_qui_riga' => 'verbale:' . $sid]);
        $accesa = firma_usign_pagina($this->perPagina($link), 'questo verbale', $link);
        self::assertStringContainsString('value="usign_qui_riprendi"', $accesa);

        file_put_contents($this->envFile, "USIGN_URL=https://firma.example.org/my-web-firma/\nUSIGN_UTENTE=a\nUSIGN_PASSWORD=b\n");
        $this->monta();
        $stato = $this->perPagina($link);
        self::assertSame([(int) $this->processo()['id'], false], [$stato['quiAperta'], $stato['quiPuo']]);
        $spenta = firma_usign_pagina($stato, 'questo verbale', $link);
        self::assertStringContainsString('La firma qui non è disponibile in questo momento: annulla la richiesta e firma in un altro modo.', $spenta);
        self::assertStringContainsString('value="usign_annulla"', $spenta);
        self::assertStringNotContainsString('usign_qui_riprendi', $spenta);
    }

    public function testTornaSoloAlleTrePagine(): void
    {
        foreach (['firma_incarico.php?t=' . str_repeat('a1', 20), 'firma_verbale.php?t=0f9c', 'firma_pratica.php?t=ABC9'] as $buono) {
            self::assertSame($buono, AzioniFirmaRemota::tornaValido($buono));
        }
        $cattivi = ['', 'https://example.org/firma_verbale.php?t=a', '//x', '//x/firma_verbale.php?t=a', '/firma_verbale.php?t=a', 'admin/firma_verbale.php?t=a',
            'firme.php', 'firme.php?t=a', 'firma_convenzione.php?t=a', 'firma_verbale.php', 'firma_verbale.php?t=', 'firma_verbale.php?t=a&x=1', 'firma_verbale.php?t=a#x',
            'firma_verbale.php?t=%2F', "firma_verbale.php?t=a\n", "firma_verbale.php?t=a\r\nLocation: https://example.org", "\nfirma_verbale.php?t=a"];
        foreach ($cattivi as $no) {
            self::assertNull(AzioniFirmaRemota::tornaValido($no), $no);
        }
    }

    /** Il giro che parte dalla pagina del verbale: la registrazione passa dalla closure dei verbali. */
    public function testFirmaQuiDallaPaginaDelVerbale(): void
    {
        $this->accendiQui();
        $sid = $this->verbale();
        $link = $this->scrivania()[0]->linkFirma;
        self::assertSame($link, AzioniFirmaRemota::tornaValido($link), 'il link vero di un verbale passa');
        $this->premi(AzioniFirmaRemota::QUI, ['usign_qui_riga' => $this->perPagina($link)['chiave'], 'torna' => $link]);
        $this->firmaSuUsign($this->token());

        $e = $this->premi(AzioniFirmaRemota::QUI_FATTO, ['processo' => (string) $this->processo()['id'], 'torna' => $link]);
        self::assertSame(['tipo' => 'success', 'messaggio' => '1 documento firmato e registrato.', 'link' => ''], $e);
        self::assertSame('coordinatore', $this->statoVerbale($sid));
        self::assertSame('', $this->perPagina($link)['chiave'], 'non aspetta più la firma di questa persona');
    }

    public function testLaSchermataHaIlTokenSoloNelBloccoDati(): void
    {
        require_once RADICE_SITO . '/inc/ui.php';
        require_once RADICE_SITO . '/inc/firma_qui_vista.php';
        $this->accendiQui();
        $sid = $this->verbale();
        $s = $this->premi(AzioniFirmaRemota::QUI, ['usign_qui_riga' => 'verbale:' . $sid])['schermata'];
        $s['titoli'] = ['Verbale </script><b>"x"</b>'];
        $html = firma_qui_vista($s, 'firme.php', '');

        self::assertSame(1, substr_count($html, $s['token']));
        self::assertSame(1, preg_match('#<script type="application/json" id="firma-qui-dati">(.*?)</script>#s', $html, $m));
        self::assertSame(['token' => $s['token'], 'base' => $s['base']], json_decode($m[1], true));
        self::assertStringNotContainsString('<b>', $html);
        $nostro = strpos($html, 'assets/js/firma-qui.js');
        $sdk = strpos($html, '<script src="https://firma.example.org/my-web-firma/sdk/api-client-lib.js"></script>');
        self::assertTrue($nostro !== false && $sdk !== false && $nostro < $sdk, 'prima i segnaposto, poi l\'SDK');
        self::assertStringContainsString('<div id="firma-qui-riquadro"></div>', $html);
        foreach (['usign_qui_fatto', 'usign_qui_riprendi', 'usign_annulla', 'usign_avvia'] as $azione) {
            self::assertStringContainsString('name="azione" value="' . $azione . '"', $html);
        }
        self::assertStringNotContainsString('style=', $html);
        self::assertDoesNotMatchRegularExpression('/\son[a-z]+=/', $html);

        $js = (string) file_get_contents(RADICE_SITO . '/assets/js/firma-qui.js');
        $codice = (string) preg_replace(['#/\*.*?\*/#s', '#^\s*//.*$#m'], '', $js);
        foreach (["'message'", 'onmessage', 'console.', 'fetch(', 'XMLHttpRequest', 'sendBeacon', 'SDK.init', 'iframeStyle'] as $vietato) {
            self::assertStringNotContainsString($vietato, $codice);
        }
    }
}
