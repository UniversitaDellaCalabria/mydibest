<?php

declare(strict_types=1);

namespace Tests\Integration\Risorse;

use App\Auth\Flash;
use App\Http\ControlloAccesso;
use App\Http\Nucleo;
use App\Http\Richiesta;
use App\Http\Risposta;
use App\Http\Rotta;
use App\Portale\Instradamento\Rotte;
use App\Portale\Pagine\PaginaAppDisponibilita;
use App\Portale\Pagine\PaginaAppPrenotazioniRisorse;
use App\Portale\Pagine\PaginaAppRisorse;

/**
 * API dell'app per prenotare una risorsa (api/app/v1/risorse…), con MariaDB. Sulla base di «Gestisci la risorsa» (oggi sabato 05/12/2026; area 1
 * «Laboratori» con Microscopio e Laser, area 2 «Aule» con l'Aula magna; orari lun-ven 9-13 e 14-18) più un'area 3 NASCOSTA di Gino, con una sala.
 * Ugo (4) è un estraneo, Dario (6) un altro utente.
 */
final class ApiAppRisorseTest extends GestisciRisorsaBase
{
    private const UGO = 4;
    private const DARIO = 6;
    private const GINO = 2;
    private const LUNEDI = '2026-12-07';

    protected function tabelle(): array
    {
        return parent::tabelle() + [
            'prenotazioni_risorse_attesa' => self::tabellaVera('prenotazioni_risorse_attesa'),
            'rate_limit_attempts' => self::tabellaVera('rate_limit_attempts'),
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->allineaColonne();
        $this->db->esegui("ALTER TABLE pagine_eventi ADD COLUMN visibile TINYINT NOT NULL DEFAULT 1, ADD COLUMN sottotitolo VARCHAR(255) DEFAULT '', ADD COLUMN ordine INT DEFAULT 0");
        $this->db->esegui("INSERT INTO pagine_eventi (id, slug, titolo, gestore_utente_id, visibile) VALUES (3, 'riservate', 'Riservate', ?, 0)", [self::GINO]);
        $this->ris['Sala riservata'] = $this->risorsa(3, 'Sala riservata', 'aula');
        // «le mie prenotazioni» guarda l'orologio del database (NOW()): lo si ferma allo stesso momento di quello del portale
        self::$conn->query("SET timestamp = UNIX_TIMESTAMP('2026-12-05 09:00:00')");
    }

    /** @param array<string, mixed> $query @param array<string, mixed> $post */
    private function chiedi(string $pagina, ?int $utente, string $metodo = 'GET', array $query = [], array $post = []): Risposta
    {
        unset($this->sessione->dati['utente_id']);
        if ($utente !== null) {
            $this->sessione->scrivi('utente_id', $utente);
        }

        return ($this->c->get($pagina))(Richiesta::finta($metodo, '/mydibest/api/app/v1/risorse', $query, $post));
    }

    /** @return array<string, mixed> */
    private static function dati(Risposta $r): array
    {
        return json_decode($r->corpo(), true, 16, JSON_THROW_ON_ERROR);
    }

    /** @return array<string, array<string, mixed>> nome => risorsa, di tutti i gruppi */
    private function elenco(int $utente): array
    {
        $out = [];
        foreach (self::dati($this->chiedi(PaginaAppRisorse::class, $utente))['gruppi'] as $g) {
            foreach ($g['aree'] as $a) {
                $out += array_column($a['risorse'], null, 'nome');
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function prenota(int $utente, string $risorsa, string $inizio, int $nSlot = 1, string $motivo = 'Analisi'): array
    {
        return self::dati($this->chiedi(PaginaAppPrenotazioniRisorse::class, $utente, 'POST', [], ['azione' => 'prenota', 'risorsa' => (string) $this->ris[$risorsa], 'inizio' => $inizio, 'n_slot' => (string) $nSlot, 'motivo' => $motivo]));
    }

    public function testSenzaAccesso401(): void
    {
        foreach ([PaginaAppRisorse::class, PaginaAppDisponibilita::class, PaginaAppPrenotazioniRisorse::class] as $pagina) {
            self::assertSame(401, $this->chiedi($pagina, null)->codice(), $pagina);
            self::assertSame(401, $this->chiedi($pagina, 999)->codice(), 'un account cancellato non è collegato');
        }
        self::assertSame(401, $this->chiedi(PaginaAppPrenotazioniRisorse::class, null, 'POST', [], ['azione' => 'annulla', 'id' => '1'])->codice());
    }

    public function testElencoSoloQuelloCheSiPuoPrenotare(): void
    {
        $this->db->esegui('UPDATE risorse SET attiva = 0 WHERE id = ?', [$this->ris['Laser']]);
        $this->db->esegui("UPDATE risorse SET accesso = 'docenti' WHERE id = ?", [$this->ris['Aula magna']]);

        self::assertSame(['Microscopio'], array_keys($this->elenco(self::UGO)), 'niente spente, niente riservate ai docenti, niente aree nascoste');
        self::assertEqualsCanonicalizing(['Microscopio', 'Sala riservata'], array_keys($this->elenco(self::GINO)), 'chi gestisce l\'area nascosta la vede');

        $m = $this->elenco(self::UGO)['Microscopio'];
        self::assertSame([true, '', 'Titolo', 4, [1, 2, 3, 4, 5], '2026-12-05', 'laboratori.php?risorsa=' . $this->ris['Microscopio']],
            [$m['nativa'], $m['perche_sito'], $m['etichetta_motivo'], $m['max_slot'], $m['giorni'], $m['dal'], $m['link']]);
    }

    public function testQuelloCheChiedeAltroSiPrenotaDalSito(): void
    {
        $this->db->esegui("UPDATE risorse SET modalita = 'periodo' WHERE id = ?", [$this->ris['Microscopio']]);
        $this->db->esegui("UPDATE risorse SET campi_json = ? WHERE id = ?", [json_encode([['nome' => 'campioni', 'etichetta' => 'Campioni', 'tipo' => 'text']]), $this->ris['Laser']]);
        $this->db->esegui('UPDATE risorse SET diario_attivo = 1 WHERE id = ?', [$this->ris['Aula magna']]);

        $e = $this->elenco(self::UGO);
        self::assertSame([false, false, false], array_column([$e['Microscopio'], $e['Laser'], $e['Aula magna']], 'nativa'));

        $r = $this->chiedi(PaginaAppPrenotazioniRisorse::class, self::UGO, 'POST', [], ['azione' => 'prenota', 'risorsa' => (string) $this->ris['Laser'], 'inizio' => self::LUNEDI . ' 09:00:00', 'n_slot' => '1', 'motivo' => 'x']);
        self::assertSame(400, $r->codice(), 'anche un POST fatto a mano');
        self::assertSame(0, (int) $this->db->valore('SELECT COUNT(*) FROM prenotazioni_risorse'));
    }

    public function testGliOrariDelGiornoSenzaINomi(): void
    {
        self::assertTrue($this->prenota(self::DARIO, 'Microscopio', self::LUNEDI . ' 10:00:00')['ok']);

        $r = $this->chiedi(PaginaAppDisponibilita::class, self::UGO, 'GET', ['risorsa' => (string) $this->ris['Microscopio'], 'giorno' => self::LUNEDI]);
        $d = self::dati($r);

        self::assertSame(['09:00' => 'libero', '10:00' => 'occupato', '11:00' => 'libero'], array_slice(array_column($d['slot'], 'stato', 'dalle'), 0, 3));
        self::assertSame(['inizio', 'dalle', 'alle', 'stato', 'fascia'], array_keys($d['slot'][0]));
        self::assertStringNotContainsString('Dario', $r->corpo());
        self::assertSame(400, $this->chiedi(PaginaAppDisponibilita::class, self::UGO, 'GET', ['risorsa' => (string) $this->ris['Microscopio'], 'giorno' => '2026-13-01'])->codice());
        self::assertSame(404, $this->chiedi(PaginaAppDisponibilita::class, self::UGO, 'GET', ['risorsa' => (string) $this->ris['Sala riservata'], 'giorno' => self::LUNEDI])->codice(), 'area nascosta');
    }

    public function testPrenotaConLeStesseRegoleEmailEApprovazioni(): void
    {
        $this->db->esegui("UPDATE risorse SET email_notifiche = 'resp@x.it' WHERE id = ?", [$this->ris['Microscopio']]);

        $d = $this->prenota(self::UGO, 'Microscopio', self::LUNEDI . ' 09:00:00', 2);

        self::assertSame(['ok' => true, 'messaggio' => "Prenotazione confermata. Ti abbiamo inviato un'email di riepilogo."], $d);
        $p = $this->db->riga('SELECT * FROM prenotazioni_risorse');
        self::assertSame([self::UGO, '2026-12-07 09:00:00', '2026-12-07 11:00:00', 'confermata', 'Analisi'], [(int) $p['utente_id'], $p['inizio'], $p['fine'], $p['stato'], $p['motivo']]);
        self::assertContains('ugo@x.it', array_column($this->mailer->inviate, 'a'), 'il riepilogo a chi prenota');
        self::assertContains('resp@x.it', array_column($this->mailer->inviate, 'a'), 'e l\'avviso ai gestori');

        $this->db->esegui('UPDATE risorse SET approvazione = 1 WHERE id = ?', [$this->ris['Laser']]);
        self::assertStringContainsString('quando sarà approvata', $this->prenota(self::UGO, 'Laser', self::LUNEDI . ' 09:00:00')['messaggio']);
        self::assertSame('da_approvare', $this->db->valore('SELECT stato FROM prenotazioni_risorse WHERE risorsa_id = ?', [$this->ris['Laser']]));
    }

    public function testGliErroriSonoQuelliDelPortale(): void
    {
        self::assertTrue($this->prenota(self::DARIO, 'Microscopio', self::LUNEDI . ' 09:00:00')['ok']);

        self::assertSame(['ok' => false, 'errore' => 'Lo slot scelto non è più disponibile (già prenotato): scegline un altro.'], $this->prenota(self::UGO, 'Microscopio', self::LUNEDI . ' 09:00:00'));
        self::assertSame('Indica il titolo della prenotazione.', $this->prenota(self::UGO, 'Microscopio', self::LUNEDI . ' 11:00:00', 1, ' ')['errore']);
        self::assertSame('Indica il motivo della prenotazione.', $this->prenota(self::UGO, 'Aula magna', self::LUNEDI . ' 11:00:00', 1, '')['errore']);
        self::assertSame(404, $this->chiedi(PaginaAppPrenotazioniRisorse::class, self::UGO, 'POST', [], ['azione' => 'prenota', 'risorsa' => (string) $this->ris['Sala riservata'], 'inizio' => self::LUNEDI . ' 09:00:00', 'motivo' => 'x'])->codice());
        self::assertSame(1, (int) $this->db->valore('SELECT COUNT(*) FROM prenotazioni_risorse'));
    }

    public function testSoloLeProprieESiAnnullanoSoloLeProprie(): void
    {
        $this->prenota(self::UGO, 'Microscopio', self::LUNEDI . ' 09:00:00');
        $this->prenota(self::DARIO, 'Microscopio', self::LUNEDI . ' 10:00:00');
        [$mia, $altrui] = array_map('intval', array_column($this->db->righe('SELECT id FROM prenotazioni_risorse ORDER BY id'), 'id'));

        $elenco = self::dati($this->chiedi(PaginaAppPrenotazioniRisorse::class, self::UGO))['prenotazioni'];
        self::assertSame([$mia], array_column($elenco, 'id'));
        self::assertSame(['Microscopio', 'Laboratori', 'Confermata', true], [$elenco[0]['risorsa'], $elenco[0]['area'], $elenco[0]['stato'], $elenco[0]['annullabile']]);

        $annulla = fn (int $id): array => self::dati($this->chiedi(PaginaAppPrenotazioniRisorse::class, self::UGO, 'POST', [], ['azione' => 'annulla', 'id' => (string) $id]));
        self::assertFalse($annulla($altrui)['ok']);
        self::assertSame(['ok' => true, 'messaggio' => 'Prenotazione annullata.'], $annulla($mia));
        self::assertSame('Non è stato possibile annullare la prenotazione.', $annulla($mia)['errore'], 'già annullata');
        self::assertSame(['annullata', 'confermata'], array_column($this->db->righe('SELECT stato FROM prenotazioni_risorse ORDER BY id'), 'stato'));
    }

    public function testSoloLeFutureOInCorso(): void
    {
        // un mezzo finito e non riconsegnato sta nelle «cose da fare», non in questo elenco
        $this->db->esegui("UPDATE risorse SET ritiro_riconsegna = 1 WHERE id = ?", [$this->ris['Microscopio']]);
        $this->db->esegui("INSERT INTO prenotazioni_risorse (risorsa_id, utente_id, inizio, fine, stato, codice) VALUES (?, ?, '2026-12-01 08:00:00', '2026-12-02 12:00:00', 'confermata', 'FINITA')", [$this->ris['Microscopio'], self::UGO]);

        self::assertSame([], self::dati($this->chiedi(PaginaAppPrenotazioniRisorse::class, self::UGO))['prenotazioni']);
    }

    public function testUnaPrenotazioneGiaCominciataNonSiAnnulla(): void
    {
        $this->db->esegui("INSERT INTO prenotazioni_risorse (risorsa_id, utente_id, inizio, fine, stato, codice) VALUES (?, ?, '2026-12-05 08:00:00', '2026-12-05 12:00:00', 'confermata', 'IERI')", [$this->ris['Microscopio'], self::UGO]);
        $id = (int) $this->db->valore('SELECT id FROM prenotazioni_risorse');

        self::assertFalse(self::dati($this->chiedi(PaginaAppPrenotazioniRisorse::class, self::UGO, 'POST', [], ['azione' => 'annulla', 'id' => (string) $id]))['ok']);
        self::assertSame('confermata', $this->db->valore('SELECT stato FROM prenotazioni_risorse'));
    }

    public function testSenzaTokenIlNucleoRifiuta(): void
    {
        $this->sessione->scrivi('utente_id', self::UGO);
        // il controllo dell'accesso alle pagine qui non c'entra: conta che il Nucleo, con la tabella delle rotte vera, chieda il token
        $passa = new class () implements ControlloAccesso {
            public function verifica(Rotta $rotta, Richiesta $richiesta): bool|Risposta
            {
                return true;
            }
        };
        $nucleo = new Nucleo($this->c, Rotte::elenco(), $passa, $this->csrf(), $this->c->get(Flash::class), RADICE_SITO);
        $post = ['azione' => 'prenota', 'risorsa' => (string) $this->ris['Microscopio'], 'inizio' => self::LUNEDI . ' 09:00:00', 'n_slot' => '1', 'motivo' => 'x'];
        $manda = fn (array $p): Risposta => $nucleo->servi(Richiesta::finta('POST', '/mydibest/api/app/v1/risorse/prenotazioni', [], $p, '/mydibest'));

        self::assertSame(403, $manda($post)->codice());
        self::assertSame(403, $manda($post + ['csrf_token' => 'sbagliato'])->codice());
        self::assertSame(0, (int) $this->db->valore('SELECT COUNT(*) FROM prenotazioni_risorse'));

        self::assertSame(200, $manda($post + ['csrf_token' => (string) $this->csrf()->token()])->codice());
        self::assertSame(1, (int) $this->db->valore('SELECT COUNT(*) FROM prenotazioni_risorse'));
    }
}
