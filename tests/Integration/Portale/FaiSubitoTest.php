<?php

declare(strict_types=1);

namespace Tests\Integration\Portale;

use App\Portale\Area\FaiSubito;

require_once RADICE_SITO . '/inc/area/_fai_subito.php';

/** Le righe di «Fai subito» (App\Portale\Area\FaiSubito): massimo cinque, dalla più vecchia, solo quelle che la persona può decidere. */
final class FaiSubitoTest extends FaiSubitoBase
{
    private function righe(): FaiSubito
    {
        return $this->c->get(FaiSubito::class);
    }

    public function testIscrizioniMassimoCinqueDallaPiuVecchiaSoloDaApprovareENonArchiviate(): void
    {
        foreach ([601 => 7, 602 => 3, 603 => 5, 604 => 1, 605 => 6, 606 => 2, 607 => 4] as $id => $giorno) {
            $this->iscrizione($id, 100, 'da_approvare', 1, null, "2026-11-0$giorno 10:00:00", "Persona$giorno");
        }
        $this->iscrizione(608, 100, 'confermata', 1, null, '2026-10-01 10:00:00');
        $this->iscrizione(609, 120, 'da_approvare', 1, null, '2026-10-01 10:00:00');   // attività archiviata
        $this->iscrizione(610, 400, 'da_approvare', 1, null, '2026-10-01 10:00:00');   // altra area

        $r = $this->righe()->iscrizioni($this->utente(2), 3);
        self::assertSame([604, 606, 602, 607, 603], array_column($r, 'id'));
        self::assertSame('Persona1 Verdi', $r[0]['chi']);
        self::assertSame('Genetica', $r[0]['evento']);
        self::assertSame('Turno A · 15/01/2027 · 09:00–12:00', $r[0]['turno']);
    }

    public function testPostiLiberiSenzaQuestaRichiestaEConvenzioneMancante(): void
    {
        $this->iscrizione(701, 110, 'da_approvare', 2, null, '2026-11-01 10:00:00');
        $this->iscrizione(702, 110, 'confermata', 1);
        $this->iscrizione(703, 100, 'da_approvare', 3, 'no', '2026-11-02 10:00:00');
        $r = $this->righe()->iscrizioni($this->utente(1), 3);
        self::assertSame([[701, 2, 1, false], [703, 3, 30, true]], array_map(static fn (array $x): array => [$x['id'], $x['posti'], $x['liberi'], $x['manca_convenzione']], $r));

        $html = fai_subito_iscrizioni($r, 3, 'gettone');
        self::assertStringContainsString('Fai subito (2)', $html);
        self::assertStringContainsString('aria-label="Approva, Maria Verdi"', $html);
        self::assertStringContainsString('name="csrf_token" value="gettone"', $html);
        self::assertStringContainsString('I posti non bastano', $html);
        self::assertStringContainsString('manca la convenzione', $html);
        self::assertSame(1, substr_count($html, 'name="azione" value="approva_iscrizione"'), 'chi aspetta la convenzione non ha il pulsante');
        self::assertSame(2, substr_count($html, 'href="admin/iscritti.php?p_id=3&amp;f_cerca=OP-TEST70'));
        self::assertSame('', fai_subito_iscrizioni([], 3, 'gettone'), 'senza righe non compare niente');
    }

    public function testUnTurnoSenzaLimiteNonMostraUnNumero(): void
    {
        $this->db->esegui('UPDATE turni SET max_posti = 1000 WHERE id = 110');
        $this->iscrizione(710, 110, 'da_approvare', 2);
        $html = fai_subito_iscrizioni($this->righe()->iscrizioni($this->utente(1), 3), 3, 'gettone');
        self::assertStringContainsString('liberi: senza limite', $html);
        self::assertStringNotContainsString('I posti non bastano', $html);
    }

    public function testChiGestisceUnaSolaAttivitaVedeSoloQuelleEGliAltriNiente(): void
    {
        $this->iscrizione(501, 100);
        $this->iscrizione(502, 110);
        self::assertSame([502], array_column($this->righe()->iscrizioni($this->utente(6), 3), 'id'));
        self::assertSame([501, 502], array_column($this->righe()->iscrizioni($this->utente(2), 3), 'id'));
        foreach ([4, 5] as $uid) {
            self::assertSame([], $this->righe()->iscrizioni($this->utente($uid), 3), "utente $uid");
        }
        self::assertSame([], $this->righe()->iscrizioni(null, 3));
        self::assertSame([], $this->righe()->iscrizioni($this->utente(6), 4));
    }

    public function testRisorseDellAreaOSoloDiCuiSiEReferenteAbilitato(): void
    {
        foreach (range(1, 6) as $i) {
            $this->risorsaDaApprovare("RS-$i", $i % 2 ? 'Microscopio' : 'Laser', "2026-12-0{$i} 10:00:00", $i === 1 ? 'SERIE1' : null);
        }
        $this->risorsaDaApprovare('RS-PASSATA', 'Microscopio', '2026-11-01 10:00:00', null, '2026-11-02 10:00:00');
        $this->risorsaDaApprovare('RS-AULA', 'Aula magna');

        $r = $this->righe()->risorse($this->utente(2), 1);
        self::assertSame(['RS-1', 'RS-2', 'RS-3', 'RS-4', 'RS-5'], array_column($r, 'codice'));
        self::assertSame(['Microscopio', '09/12/2026 · 10:00–11:00', 'Analisi dei campioni', true], [$r[0]['risorsa'], $r[0]['quando'], $r[0]['motivo'], $r[0]['serie']]);
        self::assertStringContainsString('approva solo questa data', fai_subito_risorse($r, 'gettone'));

        self::assertSame([], $this->righe()->risorse($this->utente(3), 1), 'il referente senza il permesso di approvare');
        self::assertSame([], $this->righe()->risorse($this->utente(5), 1), 'il gestore di un\'altra area');
        $this->db->esegui('UPDATE risorse_responsabili SET puo_approvare = 1');
        self::assertSame(['RS-1', 'RS-3', 'RS-5'], array_column($this->righe()->risorse($this->utente(3), 1), 'codice'), 'solo il Microscopio');
    }

    public function testChatDelMioUfficioDaPrendereDallaPiuVecchiaConLInizioDelMessaggio(): void
    {
        $lungo = 'Buongiorno, ' . str_repeat('non riesco a prenotare il laboratorio ', 8);
        $this->chat(1, 'nuova', null, 0, $lungo, '2026-12-05 08:00:00');
        $this->chat(2, 'nuova', 2, 0, 'Tirocinio', '2026-12-01 08:00:00');
        $this->chat(3, 'assegnata', null, 6);
        foreach (range(4, 8) as $id) {
            $this->chat($id, 'nuova', null, 0, "Domanda $id", "2026-12-0" . ($id - 3) . ' 10:00:00');
        }

        $r = $this->righe()->chat($this->utente(2));
        self::assertSame([4, 5, 6, 7, 1], array_column($r, 'id'), 'al massimo cinque, da chi aspetta di più, senza quelle di un altro ufficio');
        self::assertSame('da 3 giorni', $r[0]['attesa']);
        self::assertSame('da 1 ora', $r[4]['attesa']);
        self::assertSame(120, mb_strlen($r[4]['inizio']));
        self::assertStringEndsWith('…', $r[4]['inizio']);
        self::assertSame([2], array_column($this->righe()->chat($this->utente(5)), 'id'), 'l\'ufficio Tirocini vede la sua');
        self::assertSame([], $this->righe()->chat($this->utente(4)), 'chi non è operatore');
        self::assertStringContainsString('aria-label="Prendo io, Luca Neri"', fai_subito_chat($r, 'gettone'));
    }

    public function testSeUnaTabellaMancaNonSuccedeNiente(): void
    {
        $this->iscrizione(501, 100);
        foreach (['prenotazioni', 'prenotazioni_risorse', 'assistenza_conversazioni'] as $tabella) {
            self::$conn->query("DROP TABLE `$tabella`");
        }
        self::assertSame([], $this->righe()->iscrizioni($this->utente(2), 3));
        self::assertSame([], $this->righe()->risorse($this->utente(2), 1));
        self::assertSame([], $this->righe()->chat($this->utente(2)));
    }
}
