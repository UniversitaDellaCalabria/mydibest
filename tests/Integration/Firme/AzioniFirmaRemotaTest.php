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
}
