<?php

declare(strict_types=1);

namespace Tests\Integration\Risorse;

use App\Http\Richiesta;
use App\Http\Risposta;
use App\Http\Vista;
use App\Portale\Pagine\PaginaRichiestaRisorsa;
use App\Risorse\ServizioRichieste;
use App\Risorse\ServizioServiziRisorsa;

/**
 * R10, laboratori a campioni: chi gestisce la risorsa cambia servizi, quantità, numero di campioni e consegna stimata di una richiesta in ogni stato non finito, con una nota e un'email
 * a chi ha chiesto con il prima e il dopo; chi ha chiesto non modifica; una richiesta finita non si tocca. Servizio e pagina (modelli VERI in una radice temporanea con testate finte).
 * «Oggi» = 05/12/2026, ore 09:00. Maria (7) chiede, Rita (3) è referente del Microscopio (a richiesta), Gino (2) gestisce l'area, Ada (1) è amministratrice, Ugo (4) è un estraneo.
 */
final class ModificaRichiestaTest extends RichiesteBase
{
    private const MODELLI = ['viste/pubblico/richiesta_risorsa_scheda.php', 'viste/pubblico/_servizi_scelta.php'];

    private string $radiceVista = '';
    private ?string $radicePrima = null;
    /** @var array<string, array{0: string, 1: string}> */
    private array $layoutPrima = [];
    private int $xrf = 0;
    private int $dif = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->radiceVista = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'modifica_richiesta_' . bin2hex(random_bytes(4));
        mkdir($this->radiceVista . '/viste/pubblico', 0777, true);
        foreach (self::MODELLI as $m) {
            copy(RADICE_SITO . '/' . $m, $this->radiceVista . '/' . $m);
        }
        file_put_contents($this->radiceVista . '/header.php', '<?php echo "<html><title>" . htmlspecialchars($page_cfg[\'titolo\'] ?? \'\') . "</title><body>"; ?>');
        file_put_contents($this->radiceVista . '/footer.php', '</body></html>');
        $this->radicePrima = Vista::usaRadice($this->radiceVista);
        $this->layoutPrima = Vista::layout(['sito' => ['header.php', 'footer.php'], 'pannello' => ['header.php', 'footer.php']]);

        $servizi = $this->c->get(ServizioServiziRisorsa::class);
        self::assertSame([], $servizi->salvaDaModulo($this->riga('Microscopio'), [
            'sv_id' => ['0', '0'], 'sv_nome' => ['Analisi XRF', 'Diffrazione'], 'sv_descr' => ['', ''], 'sv_max' => ['20', ''], 'sv_giorni' => ['10', '3'], 'sv_attivo' => ['1', '1'],
        ]));
        $this->xrf = (int) $this->db->valore("SELECT id FROM risorse_servizi WHERE nome = 'Analisi XRF'");
        $this->dif = (int) $this->db->valore("SELECT id FROM risorse_servizi WHERE nome = 'Diffrazione'");
    }

    protected function tearDown(): void
    {
        Vista::usaRadice($this->radicePrima);
        Vista::layout($this->layoutPrima ?: ['sito' => ['header.php', 'footer.php'], 'pannello' => ['header.php', 'footer.php']]);
        self::togliCartella($this->radiceVista);
        parent::tearDown();
    }

    private function servizio(): ServizioRichieste
    {
        return $this->c->get(ServizioRichieste::class);
    }

    /** Maria invia una richiesta (6 campioni, 6 × XRF) e se ne ha l'id. */
    private function invia(): int
    {
        $esito = $this->servizio()->crea($this->riga('Microscopio'), $this->utente(self::MARIA), [
            'titolo' => 'Analisi XRF di 6 campioni', 'numero_campioni' => '6', 'descrizione' => 'Rocce', 'sv_scelto' => [$this->xrf => '1'], 'sv_qta' => [$this->xrf => '6'],
        ]);
        self::assertSame([], $esito['errori']);
        $this->mailer->inviate = [];

        return (int) $this->db->valore('SELECT id FROM richieste_risorse WHERE codice = ?', [$esito['codice']]);
    }

    /** @return array<string, mixed> */
    private function q(int $id): array
    {
        return $this->db->riga('SELECT * FROM richieste_risorse WHERE id = ?', [$id]) ?? [];
    }

    /** Il modulo di modifica: 8 × XRF e 2 × Diffrazione, 10 campioni, consegna il 22/12/2026. @param array<string, mixed> $extra */
    private function modulo(array $extra = []): array
    {
        return $extra + ['azione' => 'modifica', 'sv_scelto' => [$this->xrf => '1', $this->dif => '1'], 'sv_qta' => [$this->xrf => '8', $this->dif => '2'], 'numero_campioni' => '10', 'consegna' => '2026-12-22', 'nota' => 'Aggiunta la diffrazione'];
    }

    private function messaggi(int $id): int
    {
        return (int) $this->db->valore('SELECT COUNT(*) FROM richieste_risorse_messaggi WHERE richiesta_id = ?', [$id]);
    }

    private function scheda(int $utenteId, string $codice, string $metodo = 'GET', array $post = []): Risposta
    {
        unset($this->sessione->dati['utente_id']);
        if ($utenteId > 0) {
            $this->sessione->dati['utente_id'] = $utenteId;
        }
        $post += $metodo === 'POST' ? ['csrf_token' => $this->csrf()->token(), 'c' => $codice] : [];

        return $this->c->get(PaginaRichiestaRisorsa::class)(Richiesta::finta($metodo, '/richiesta_risorsa.php', ['c' => $codice], $post));
    }

    public function testIlReferenteModificaServiziCampioniEConsegnaSenzaCambiareStatoEChiHaChiestoRiceveIlPrimaEDopo(): void
    {
        $id = $this->invia();
        $esito = $this->servizio()->modifica($this->utente(3), $id, $this->modulo());
        self::assertSame([], $esito);

        $q = $this->q($id);
        self::assertSame(['inviata', 10, '2026-12-22'], [$q['stato'], (int) $q['numero_campioni'], $q['consegna_stimata']], 'lo stato non cambia');
        $scelte = $this->db->righe('SELECT servizio_id, quantita FROM risorse_servizi_scelti WHERE richiesta_id = ? ORDER BY servizio_id', [$id]);
        self::assertSame([[$this->xrf, 8], [$this->dif, 2]], array_map(static fn (array $r): array => [(int) $r['servizio_id'], (int) $r['quantita']], $scelte));

        self::assertSame(['maria@x.it'], $this->destinatari(), 'solo chi ha chiesto');
        $mail = $this->mailer->inviate[0];
        self::assertSame('Richiesta modificata: Microscopio', $mail['oggetto']);
        foreach (['Analisi XRF di 6 campioni', 'Analisi XRF ×6', 'Analisi XRF ×8', 'Diffrazione ×2', '<s>6</s> → <strong>10</strong>', '22/12/2026', 'Aggiunta la diffrazione', 'richiesta_risorsa.php?c=' . $q['codice']] as $atteso) {
            self::assertStringContainsString($atteso, $mail['corpo'], $atteso);
        }

        $righe = $this->db->righe('SELECT ruolo, stato_nuovo, testo FROM richieste_risorse_messaggi WHERE richiesta_id = ? ORDER BY id', [$id]);
        self::assertSame(['sistema', 'sistema', 'referente'], array_column($righe, 'ruolo'), 'inviata, modificata, nota');
        self::assertStringContainsString('Modificata da Rita Referente', $righe[1]['testo']);
        self::assertNull($righe[1]['stato_nuovo']);
        self::assertSame('Aggiunta la diffrazione', $righe[2]['testo']);
    }

    public function testGestoreDellAreaEAmministratriceModificanoMariaEUgoNo(): void
    {
        $id = $this->invia();
        foreach ([2 => 'il gestore dell\'area', 1 => 'l\'amministratrice'] as $uid => $chi) {
            self::assertSame([], $this->servizio()->modifica($this->utente($uid), $id, $this->modulo(['numero_campioni' => (string) (10 + $uid)])), $chi);
        }
        foreach ([self::MARIA => 'chi ha chiesto', 4 => 'un estraneo', 5 => 'il gestore di un\'altra area'] as $uid => $chi) {
            $e = $this->servizio()->modifica($this->utente($uid), $id, $this->modulo(['numero_campioni' => '99']));
            self::assertSame(['La richiesta la modifica solo chi gestisce la risorsa. Se l\'hai fatta tu puoi scrivere un messaggio o annullarla.'], $e, $chi);
        }
        self::assertSame(11, (int) $this->q($id)['numero_campioni'], 'l\'ultima modifica buona è dell\'amministratrice');
        self::assertFalse($this->servizio()->puoModificare($this->utente(self::MARIA), $this->q($id)));
        self::assertTrue($this->servizio()->puoModificare($this->utente(3), $this->q($id)));
        self::assertSame(['Richiesta non trovata.'], $this->servizio()->modifica($this->utente(3), 9999, $this->modulo()));
    }

    public function testSiModificaInOgniStatoNonFinitoEMaiInQuelliFiniti(): void
    {
        $id = $this->invia();
        self::assertNull($this->servizio()->azione($this->utente(3), $id, 'prendi_in_carico', ['consegna' => '2026-12-20']));
        self::assertSame([], $this->servizio()->modifica($this->utente(3), $id, $this->modulo(['consegna' => ''])), 'presa in carico');
        self::assertSame('2026-12-20', $this->q($id)['consegna_stimata'], 'consegna vuota = non si tocca');
        self::assertSame(10, (int) $this->q($id)['numero_campioni']);

        self::assertNull($this->servizio()->azione($this->utente(3), $id, 'inizia'));
        self::assertSame([], $this->servizio()->modifica($this->utente(3), $id, $this->modulo(['numero_campioni' => '12'])), 'in lavorazione');
        self::assertSame(12, (int) $this->q($id)['numero_campioni']);

        $altra = $this->invia();
        self::assertNull($this->servizio()->azione($this->utente(self::MARIA), $altra, 'annulla'));
        $respinta = $this->invia();
        self::assertNull($this->servizio()->azione($this->utente(3), $respinta, 'respingi', ['motivo' => 'No']));
        foreach ([$altra, $respinta] as $x) {
            $e = $this->servizio()->modifica($this->utente(3), $x, $this->modulo());
            self::assertStringContainsString('non si può più modificare', $e[0], 'stato ' . $this->q($x)['stato']);
            self::assertSame(6, (int) $this->q($x)['numero_campioni']);
            self::assertFalse($this->servizio()->puoModificare($this->utente(3), $this->q($x)));
        }
    }

    public function testErroriNonScrivonoNienteENienteDaCambiareNeppure(): void
    {
        $id = $this->invia();
        $prima = $this->q($id);
        $messaggiPrima = $this->messaggi($id);
        $casi = [
            'nessun servizio' => [['sv_scelto' => [], 'sv_qta' => []], 'almeno un servizio'],
            'oltre il massimo' => [['sv_qta' => [$this->xrf => '99', $this->dif => '2']], 'al massimo'],
            'campioni non validi' => [['numero_campioni' => 'tanti'], 'quanti campioni'],
            'consegna nel passato' => [['consegna' => '2026-12-01'], 'dev\'essere una data'],
            'consegna oltre due anni' => [['consegna' => '2030-01-01'], 'dev\'essere una data'],
            'consegna non è una data' => [['consegna' => '31/12/2026'], 'dev\'essere una data'],
        ];
        foreach ($casi as $nome => [$extra, $testo]) {
            $e = $this->servizio()->modifica($this->utente(3), $id, $extra + $this->modulo());
            self::assertNotSame([], $e, $nome);
            self::assertStringContainsString($testo, mb_strtolower(implode(' ', $e)), $nome);
            self::assertSame($prima, $this->q($id), "$nome: niente cambia");
        }
        self::assertSame(1, (int) $this->db->valore('SELECT COUNT(*) FROM risorse_servizi_scelti WHERE richiesta_id = ?', [$id]));
        self::assertSame($messaggiPrima, $this->messaggi($id));
        self::assertSame([], $this->mailer->inviate);

        // gli stessi valori di prima: niente da cambiare
        $e = $this->servizio()->modifica($this->utente(3), $id, ['sv_scelto' => [$this->xrf => '1'], 'sv_qta' => [$this->xrf => '6'], 'numero_campioni' => '6']);
        self::assertStringContainsString('Non hai cambiato niente', $e[0]);
        self::assertSame($messaggiPrima, $this->messaggi($id));
    }

    public function testChiModificaEAncheChiHaChiestoNonRiceveLaPropriaEmail(): void
    {
        // Rita è referente e chiede anche lei: la modifica fatta da lei non le scrive
        $esito = $this->servizio()->crea($this->riga('Microscopio'), $this->utente(3), ['titolo' => 'Prova mia', 'numero_campioni' => '3', 'sv_scelto' => [$this->xrf => '1'], 'sv_qta' => [$this->xrf => '3']]);
        $id = (int) $this->db->valore('SELECT id FROM richieste_risorse WHERE codice = ?', [$esito['codice']]);
        $this->mailer->inviate = [];
        self::assertSame([], $this->servizio()->modifica($this->utente(3), $id, $this->modulo(['numero_campioni' => '4', 'sv_qta' => [$this->xrf => '4', $this->dif => '1']])));
        self::assertSame([], $this->destinatari());
        self::assertSame(4, (int) $this->q($id)['numero_campioni']);
    }

    // ───────────────────────────── La scheda ─────────────────────────────

    public function testLaSchedaHaIlModuloSoloPerChiGestisceEBastaChePassiDalNucleoConIlToken(): void
    {
        $id = $this->invia();
        $codice = (string) $this->q($id)['codice'];

        $html = $this->scheda(3, $codice)->corpo();
        self::assertStringContainsString('id="rq-modulo-modifica"', $html);
        self::assertMatchesRegularExpression('/name="sv_qta\[' . $this->xrf . '\]"[^>]*value="6"/', $html, 'i valori di adesso');
        self::assertMatchesRegularExpression('/name="numero_campioni"[^>]*value="6"/', $html);
        self::assertStringContainsString('id="rq-modulo-modifica"', $this->scheda(2, $codice)->corpo());
        self::assertStringNotContainsString('id="rq-modulo-modifica"', $this->scheda(self::MARIA, $codice)->corpo(), 'chi ha chiesto non vede il modulo');
        self::assertSame(403, $this->scheda(4, $codice)->codice(), 'un estraneo non vede nemmeno la scheda');

        // POST a mano di chi ha chiesto: rifiutato, niente cambia
        $r = $this->scheda(self::MARIA, $codice, 'POST', $this->modulo());
        self::assertSame(422, $r->codice());
        self::assertSame(6, (int) $this->q($id)['numero_campioni']);
        self::assertSame(403, $this->scheda(4, $codice, 'POST', $this->modulo())->codice());
    }

    public function testDallaSchedaSiModificaEUnErroreRiapreIlModuloConQuelloCheEraScritto(): void
    {
        $id = $this->invia();
        $codice = (string) $this->q($id)['codice'];

        $errore = $this->scheda(3, $codice, 'POST', $this->modulo(['numero_campioni' => 'tanti', 'nota' => 'Una nota da non perdere']));
        self::assertSame(422, $errore->codice());
        self::assertStringContainsString('La richiesta non è stata modificata', $errore->corpo());
        self::assertStringContainsString('Una nota da non perdere', $errore->corpo(), 'la nota resta nel modulo');
        self::assertStringContainsString('value="tanti"', $errore->corpo());
        self::assertStringContainsString('<details class="card border-0 shadow-sm" open>', $errore->corpo(), 'il modulo si riapre da solo');
        self::assertSame(6, (int) $this->q($id)['numero_campioni']);

        $ok = $this->scheda(3, $codice, 'POST', $this->modulo());
        self::assertSame(303, $ok->codice());
        self::assertSame('richiesta_risorsa.php?c=' . $codice, $ok->intestazione('Location'));
        self::assertSame(10, (int) $this->q($id)['numero_campioni']);
        self::assertSame(1, (int) $this->db->valore("SELECT COUNT(*) FROM log_attivita WHERE azione = 'Richiesta a una risorsa: modificata' AND utente_id = 3"), 'resta nel registro');
        $html = $this->scheda(3, $codice)->corpo();
        self::assertStringContainsString('Modificata da Rita Referente', $html);
        self::assertStringContainsString('Diffrazione', $html);
    }
}
