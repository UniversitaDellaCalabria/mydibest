<?php

declare(strict_types=1);

namespace Tests\Integration\Portale;

use App\Auth\Flash;
use App\Http\Richiesta;
use App\Http\Risposta;
use App\Portale\Pagine\PaginaAzioneRapida;

/** I pulsanti di «Fai subito» (azione_rapida.php) con Richiesta::finta(): permesso ricontrollato sulla riga, «già gestita», doppi invii. */
final class PaginaAzioneRapidaTest extends FaiSubitoBase
{
    /** @return array{0: Risposta, 1: array{msg: string, type: string}|null} risposta e messaggio lasciato per la pagina dopo */
    private function premi(?int $utente, string $azione, int|string $id, string $metodo = 'POST'): array
    {
        unset($this->sessione->dati['utente_id'], $this->sessione->dati['_flash']);
        if ($utente !== null) {
            $this->sessione->dati['utente_id'] = $utente;
        }
        $post = $metodo === 'POST' ? ['azione' => $azione, 'id' => (string) $id, 'csrf_token' => $this->csrf()->token()] : [];
        $r = $this->c->get(PaginaAzioneRapida::class)(Richiesta::finta($metodo, '/azione_rapida.php', [], $post));

        return [$r, $this->c->get(Flash::class)->prendi()];
    }

    private function statoIscrizione(int $id): string
    {
        return (string) $this->db->valore('SELECT stato FROM prenotazioni WHERE id = ?', [$id]);
    }

    private function statoRisorsa(int $id): string
    {
        return (string) $this->db->valore('SELECT stato FROM prenotazioni_risorse WHERE id = ?', [$id]);
    }

    /** @return array<string, mixed> */
    private function conversazione(int $id): array
    {
        return $this->db->riga('SELECT stato, operatore_id FROM assistenza_conversazioni WHERE id = ?', [$id]) ?? [];
    }

    private function messaggiDiSistema(int $id): int
    {
        return (int) $this->db->valore("SELECT COUNT(*) FROM assistenza_messaggi WHERE conversazione_id = ? AND da = 'sistema'", [$id]);
    }

    /** @param array{0: Risposta, 1: array{msg: string, type: string}|null} $x */
    private function assertMessaggio(array $x, string $messaggio, string $tipo): void
    {
        self::assertSame(303, $x[0]->codice());
        self::assertSame(PaginaAzioneRapida::RITORNO, $x[0]->intestazione('Location'));
        self::assertSame(['msg' => $messaggio, 'type' => $tipo], $x[1]);
    }

    public function testUnGetNonFaNienteEAzioneInventataOSenzaAccessoNo(): void
    {
        $this->iscrizione(501, 100);
        [$r] = $this->premi(2, 'approva_iscrizione', 501, 'GET');
        self::assertSame(303, $r->codice());
        self::assertSame('area_personale.php', $r->intestazione('Location'));

        foreach (['rifiuta_iscrizione', 'elimina', ''] as $azione) {
            $this->assertMessaggio($this->premi(1, $azione, 501), 'Azione non riconosciuta.', 'danger');
        }
        foreach ([0, -1, '501x'] as $id) {
            $this->assertMessaggio($this->premi(1, 'approva_iscrizione', $id), PaginaAzioneRapida::NON_TUA, 'danger');
        }
        [$r] = $this->premi(null, 'approva_iscrizione', 501);
        self::assertSame('saml_login.php?redirect=area_personale.php', $r->intestazione('Location'));

        self::assertSame('da_approvare', $this->statoIscrizione(501));
        self::assertSame([], $this->mailer->inviate);
    }

    public function testApprovaUnIscrizioneEDueInviiMandanoUnaSolaEmail(): void
    {
        $this->iscrizione(501, 100);
        $this->assertMessaggio($this->premi(2, 'approva_iscrizione', 501), '✅ Iscrizione di Maria Verdi approvata.', 'success');
        self::assertSame('confermata', $this->statoIscrizione(501));
        self::assertCount(1, $this->mailer->inviate);
        self::assertSame(1, (int) $this->db->valore("SELECT COUNT(*) FROM log_attivita WHERE azione = 'Iscrizione approvata' AND utente_id = 2"), 'nel registro come dal pannello');

        $this->assertMessaggio($this->premi(2, 'approva_iscrizione', 501), PaginaAzioneRapida::GIA_GESTITA, 'warning');
        self::assertCount(1, $this->mailer->inviate);
    }

    public function testIscrizioneSenzaPermessoOInesistenteStessoMessaggio(): void
    {
        $this->iscrizione(501, 100);   // attività 10 dell'area 3
        $this->iscrizione(505, 400);   // area 4
        foreach ([[4, 501, 'un estraneo'], [5, 501, 'il gestore di un\'altra area'], [6, 501, 'chi gestisce solo un\'altra attività della stessa area'],
            [2, 505, 'un\'iscrizione di un\'altra area'], [2, 999, 'un\'iscrizione che non c\'è'], [4, 999, 'un estraneo su una che non c\'è']] as [$utente, $id, $chi]) {
            $this->assertMessaggio($this->premi($utente, 'approva_iscrizione', $id), PaginaAzioneRapida::NON_TUA, 'danger');
        }
        self::assertSame(['da_approvare', 'da_approvare'], [$this->statoIscrizione(501), $this->statoIscrizione(505)]);
        self::assertSame([], $this->mailer->inviate);
    }

    public function testChiGestisceUnaSolaAttivitaApprovaLeSueEGliAmministratoriTutte(): void
    {
        $this->iscrizione(502, 110);
        $this->iscrizione(505, 400);
        $this->assertMessaggio($this->premi(6, 'approva_iscrizione', 502), '✅ Iscrizione di Maria Verdi approvata.', 'success');
        $this->assertMessaggio($this->premi(1, 'approva_iscrizione', 505), '✅ Iscrizione di Maria Verdi approvata.', 'success');
        self::assertSame(['confermata', 'confermata'], [$this->statoIscrizione(502), $this->statoIscrizione(505)]);
    }

    public function testConvenzioneMancanteEAttivitaArchiviataRimandanoAllaPaginaCompleta(): void
    {
        $this->iscrizione(503, 100, 'da_approvare', 1, 'no');
        $this->iscrizione(506, 120);
        [$r, $f] = $this->premi(2, 'approva_iscrizione', 503);
        self::assertSame(303, $r->codice());
        self::assertSame('admin/iscritti.php?p_id=3&f_cerca=OP-TEST503', $r->intestazione('Location'));
        self::assertSame('warning', $f['type']);
        self::assertStringContainsString('convenzione', $f['msg']);

        [$r, $f] = $this->premi(2, 'approva_iscrizione', 506);
        self::assertSame('admin/iscritti.php?p_id=3&f_cerca=OP-TEST506&archivio=1', $r->intestazione('Location'));
        self::assertStringContainsString('archivio', $f['msg']);

        self::assertSame(['da_approvare', 'da_approvare'], [$this->statoIscrizione(503), $this->statoIscrizione(506)]);
        self::assertSame('no', (string) $this->db->valore('SELECT convenzione FROM prenotazioni WHERE id = 503'));
        self::assertSame([], $this->mailer->inviate);
    }

    public function testApprovaUnaPrenotazioneDiUnaRisorsaSoloQuellaDataEUnaVolta(): void
    {
        $a = $this->risorsaDaApprovare('RS-A', 'Microscopio', '2026-12-04 15:30:00', 'SERIE1');
        $b = $this->risorsaDaApprovare('RS-B', 'Microscopio', '2026-12-04 15:30:00', 'SERIE1', '2026-12-16 10:00:00');
        $this->assertMessaggio($this->premi(2, 'approva_risorsa', $a), '✅ Prenotazione di Ugo Estraneo approvata.', 'success');
        self::assertSame(['confermata', 'da_approvare'], [$this->statoRisorsa($a), $this->statoRisorsa($b)], 'il resto della serie resta da approvare');
        self::assertCount(1, $this->mailer->inviate);

        $this->assertMessaggio($this->premi(2, 'approva_risorsa', $a), PaginaAzioneRapida::GIA_GESTITA, 'warning');
        self::assertCount(1, $this->mailer->inviate);
    }

    public function testRisorsaSenzaPermessoOInesistenteStessoMessaggioEReferenteSoloSeAbilitato(): void
    {
        $a = $this->risorsaDaApprovare('RS-A');
        foreach ([[4, $a], [5, $a], [3, $a], [2, 999], [4, 999]] as [$utente, $id]) {
            $this->assertMessaggio($this->premi($utente, 'approva_risorsa', $id), PaginaAzioneRapida::NON_TUA, 'danger');
        }
        self::assertSame('da_approvare', $this->statoRisorsa($a));
        self::assertSame([], $this->mailer->inviate);

        $this->db->esegui('UPDATE risorse_responsabili SET puo_approvare = 1');
        $this->assertMessaggio($this->premi(3, 'approva_risorsa', $a), '✅ Prenotazione di Ugo Estraneo approvata.', 'success');
        self::assertSame('confermata', $this->statoRisorsa($a));
    }

    public function testPrendoUnaChatUnaVoltaSola(): void
    {
        $this->chat(1);
        [$r] = $this->premi(2, 'prendi_chat', 1);
        self::assertSame(303, $r->codice());
        self::assertSame('admin/assistenza.php?vista=mie&c=1', $r->intestazione('Location'));
        self::assertSame(['stato' => 'assegnata', 'operatore_id' => 2], array_map(static fn ($v) => is_numeric($v) ? (int) $v : $v, $this->conversazione(1)));
        self::assertSame('Ti risponde Gino Gestore.', (string) $this->db->valore("SELECT testo FROM assistenza_messaggi WHERE conversazione_id = 1 AND da = 'sistema'"));

        [$r] = $this->premi(2, 'prendi_chat', 1);
        self::assertSame('admin/assistenza.php?vista=mie&c=1', $r->intestazione('Location'), 'il secondo invio apre la stessa chat');
        self::assertSame(1, $this->messaggiDiSistema(1));
    }

    public function testUnaChatGiaPresaDaUnCollegaRestaAlCollega(): void
    {
        $this->chat(1);
        $this->chat(3, 'assegnata', null, 6);
        $this->chat(4, 'chiusa');
        $this->premi(6, 'prendi_chat', 1);
        foreach ([1, 3, 4] as $id) {
            $this->assertMessaggio($this->premi(2, 'prendi_chat', $id), PaginaAzioneRapida::GIA_GESTITA, 'warning');
        }
        self::assertSame(6, (int) $this->conversazione(1)['operatore_id']);
        self::assertSame(6, (int) $this->conversazione(3)['operatore_id']);
        self::assertSame('chiusa', $this->conversazione(4)['stato']);
        self::assertSame(1, $this->messaggiDiSistema(1), 'solo il messaggio di chi l\'ha presa');
        self::assertSame(0, $this->messaggiDiSistema(3));
        self::assertSame([], $this->mailer->inviate);
    }

    public function testChatDiUnAltroUfficioOSenzaEssereOperatoreStessoMessaggioDiUnaInesistente(): void
    {
        $this->chat(1);            // Assistenza
        $this->chat(2, 'nuova', 2);   // Tirocini
        foreach ([[2, 2], [5, 1], [4, 1], [2, 999], [4, 999]] as [$utente, $id]) {
            $this->assertMessaggio($this->premi($utente, 'prendi_chat', $id), PaginaAzioneRapida::NON_TUA, 'danger');
        }
        self::assertSame(['nuova', 'nuova'], [$this->conversazione(1)['stato'], $this->conversazione(2)['stato']]);

        [$r] = $this->premi(5, 'prendi_chat', 2);
        self::assertSame('admin/assistenza.php?vista=mie&c=2', $r->intestazione('Location'));
        [$r] = $this->premi(1, 'prendi_chat', 1);
        self::assertSame('admin/assistenza.php?vista=mie&c=1', $r->intestazione('Location'), 'l\'amministratrice vede tutte le chat');
    }
}
