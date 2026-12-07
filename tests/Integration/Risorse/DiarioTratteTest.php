<?php

declare(strict_types=1);

namespace Tests\Integration\Risorse;

use App\Http\Richiesta;
use App\Portale\Pagine\PaginaDiarioBordo;
use App\Portale\Pagine\PaginaGestisciRisorsa;
use App\Risorse\DiarioBordoRepository;
use App\Risorse\MigrazioneDiariInTratte;
use App\Risorse\ServizioDiarioBordo;

/**
 * Passo R5b: il diario di bordo a tratte (risorse_diario = testata, risorse_diario_tratte = spostamenti). Provato sul «Doblò» (mezzo «dal… al…» con il diario
 * acceso): i controlli dei km e della data, le somme della testata, chi può scrivere/cambiare/verificare, gli ultimi km noti (tratte e riconsegne insieme), la
 * migrazione dei diari di prima, l'indirizzo vecchio diario_bordo.php (302), il registro del mezzo e la scheda del viaggio con le azioni sulle tratte.
 * «Oggi» = sabato 05/12/2026. Persone: Ugo (4) prenota, Dario (6) è co-conducente, Maria (7) è estranea, Gino (2) gestisce l'area, Ada (1) è amministratrice.
 */
final class DiarioTratteTest extends MezzoPaginaBase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->db->esegui('UPDATE risorse SET diario_attivo = 1 WHERE id = ?', [$this->doblo]);
    }

    private function diario(): ServizioDiarioBordo
    {
        return $this->c->get(ServizioDiarioBordo::class);
    }

    private function repoDiario(): DiarioBordoRepository
    {
        return $this->c->get(DiarioBordoRepository::class);
    }

    /** Un viaggio di Ugo dal 04 al 06/12 (con Dario come altro conducente): ritorna la riga della prenotazione. @return array<string, mixed> */
    private function viaggio(string $codice = 'RS-TR1', string $inizio = '2026-12-04 09:00:00', string $fine = '2026-12-06 18:00:00', ?string $riconsegnata = null): array
    {
        $this->inserisci(4, $inizio, $fine, $codice, 'confermata', null, $riconsegnata);
        $this->db->esegui('UPDATE prenotazioni_risorse SET co_conducenti_json = ? WHERE codice = ?', ['[{"nome":"Dario Docente","persona_id":null,"email":"dario@x.it"}]', $codice]);

        return $this->prenotazioneDi($codice) + ['pagina_id' => self::AREA1];
    }

    /** @return array<string, string> i campi del modulo «Aggiungi una tratta» */
    private function campi(string $data, int $da, int $a, array $extra = []): array
    {
        return $extra + [
            't_data' => $data, 't_conducente' => 'Ugo Estraneo', 't_partenza_luogo' => 'Rende', 't_partenza_ora' => '08:30', 't_arrivo_luogo' => 'Cosenza', 't_arrivo_ora' => '09:15',
            't_km_iniziali' => (string) $da, 't_km_finali' => (string) $a, 't_litri' => '', 't_note' => '',
        ];
    }

    /** Scrive una tratta direttamente nel database (per preparare i casi). */
    private function tratta(array $p, string $data, ?string $partenza, ?string $arrivo, int $ki, int $kf, string $conducente = 'Ugo'): int
    {
        $t = $this->repoDiario()->assicuraTestata((int) $p['risorsa_id'], (int) $p['id'], 'Ugo');

        return $this->repoDiario()->inserisciTratta([
            'diario_id' => (int) $t['id'], 'prenotazione_id' => (int) $p['id'], 'risorsa_id' => (int) $p['risorsa_id'], 'data' => $data, 'conducente' => $conducente,
            'partenza_luogo' => 'A', 'partenza_ora' => $partenza, 'arrivo_luogo' => 'B', 'arrivo_ora' => $arrivo, 'km_iniziali' => $ki, 'km_finali' => $kf, 'litri' => null,
            'note' => '', 'inserita_da' => 'Ugo', 'inserita_da_id' => 4,
        ]);
    }

    private function nTratte(): int
    {
        return (int) $this->db->valore('SELECT COUNT(*) FROM risorse_diario_tratte');
    }

    // ───────────────────────────── Aggiungere una tratta ─────────────────────────────

    public function testUnaTrattaConKmGiustiSiSalvaELaTestataFaLeSomme(): void
    {
        $p = $this->viaggio();

        self::assertSame([null, null], $this->diario()->aggiungiTratta($p, $this->utente(4), $this->campi('2026-12-04', 7000, 7040, ['t_litri' => '3,5'])));
        self::assertSame([null, null], $this->diario()->aggiungiTratta($p, $this->utente(4), $this->campi('2026-12-06', 7040, 7100, ['t_litri' => '4'])));

        self::assertSame(2, $this->nTratte());
        $testata = $this->diario()->diarioDi((int) $p['id']);
        self::assertSame(100, (int) $testata['km_percorsi'], 'la somma dei km percorsi');
        self::assertSame(7000, (int) $testata['km_iniziali'], 'i km iniziali sono quelli della prima tratta');
        self::assertSame(7100, (int) $testata['km_finali'], 'i km finali sono quelli dell\'ultima');
        self::assertSame(7.5, (float) $testata['litri']);
        self::assertSame('2026-12-04', (string) $testata['data'], 'la data è quella della prima tratta');
        $prima = $this->diario()->tratte((int) $p['id'])[0];
        self::assertSame('08:30:00', $prima['partenza_ora']);
        self::assertSame(4, (int) $prima['inserita_da_id'], 'si sa chi l\'ha scritta');
    }

    public function testIKmFinaliInferioriAgliInizialiBloccanoETrattaNonSiSalva(): void
    {
        $p = $this->viaggio();

        [$errore, $avviso] = $this->diario()->aggiungiTratta($p, $this->utente(4), $this->campi('2026-12-04', 7050, 7040));

        self::assertStringContainsString('non possono essere inferiori', (string) $errore);
        self::assertNull($avviso);
        self::assertSame(0, $this->nTratte());
        self::assertNull($this->diario()->diarioDi((int) $p['id']), 'e non nasce nemmeno la testata');
    }

    public function testIKmInizialiSottoAgliUltimiNotiDannoUnAvvisoEIlSalvataggio(): void
    {
        $p = $this->viaggio();
        $this->diario()->aggiungiTratta($p, $this->utente(4), $this->campi('2026-12-04', 7000, 7040));

        [$errore, $avviso] = $this->diario()->aggiungiTratta($p, $this->utente(4), $this->campi('2026-12-05', 6900, 6950));

        self::assertNull($errore);
        self::assertStringContainsString('inferiori agli ultimi km noti del mezzo (7.040)', (string) $avviso);
        self::assertSame(2, $this->nTratte(), 'l\'avviso non blocca');
    }

    public function testLaDataDellaTrattaDeveStareDentroIlViaggioMaUnaRiconsegnaTardivaLoAllunga(): void
    {
        $p = $this->viaggio();

        [$errore] = $this->diario()->aggiungiTratta($p, $this->utente(4), $this->campi('2026-12-07', 7000, 7040));
        self::assertStringContainsString('è fuori dal viaggio', (string) $errore);
        self::assertStringContainsString('dal 04/12/2026 al 06/12/2026', (string) $errore);
        [$errore] = $this->diario()->aggiungiTratta($p, $this->utente(4), $this->campi('2026-12-03', 7000, 7040));
        self::assertStringContainsString('è fuori dal viaggio', (string) $errore);
        self::assertSame(0, $this->nTratte());

        $this->db->esegui("UPDATE prenotazioni_risorse SET riconsegnata_il = '2026-12-07 10:00:00' WHERE id = ?", [$p['id']]);
        $tardiva = $this->prenotazioneDi('RS-TR1') + ['pagina_id' => self::AREA1];
        self::assertSame([null, null], $this->diario()->aggiungiTratta($tardiva, $this->utente(4), $this->campi('2026-12-07', 7000, 7040)), 'riconsegnato il 07: il 07 è del viaggio');
        self::assertSame(1, $this->nTratte());
    }

    public function testLeAltreRegoleDelModuloDannoMessaggiChiari(): void
    {
        $p = $this->viaggio();
        $ok = $this->campi('2026-12-04', 7000, 7040);

        self::assertStringContainsString('Scrivi la data', (string) $this->diario()->aggiungiTratta($p, $this->utente(4), ['t_data' => 'ieri'] + $ok)[0]);
        self::assertStringContainsString('Scrivi chi guida', (string) $this->diario()->aggiungiTratta($p, $this->utente(4), ['t_conducente' => ''] + $ok)[0]);
        self::assertStringContainsString('luogo di partenza e quello di arrivo', (string) $this->diario()->aggiungiTratta($p, $this->utente(4), ['t_arrivo_luogo' => ''] + $ok)[0]);
        self::assertStringContainsString('08:30', (string) $this->diario()->aggiungiTratta($p, $this->utente(4), ['t_partenza_ora' => '8 e mezza'] + $ok)[0]);
        self::assertStringContainsString('numero intero', (string) $this->diario()->aggiungiTratta($p, $this->utente(4), ['t_km_finali' => '70x0'] + $ok)[0]);
        self::assertStringContainsString('Scrivi i km iniziali e i km finali', (string) $this->diario()->aggiungiTratta($p, $this->utente(4), ['t_km_iniziali' => ''] + $ok)[0]);
        self::assertStringContainsString('litri', (string) $this->diario()->aggiungiTratta($p, $this->utente(4), ['t_litri' => 'tanti'] + $ok)[0]);
        self::assertSame(0, $this->nTratte());
    }

    public function testLaPropostaHaOggiIlConducenteEIKmDellUltimaTratta(): void
    {
        $p = $this->viaggio();
        $vuota = $this->diario()->proposta($p, $this->utente(6));
        self::assertSame('2026-12-05', $vuota['data'], 'oggi, se è dentro il viaggio');
        self::assertSame('Dario Docente', $vuota['conducente'], 'chi scrive');
        self::assertSame('', $vuota['km_iniziali'], 'nessun km noto: niente da proporre');

        $this->tratta($p, '2026-12-04', '08:00:00', '09:00:00', 7000, 7040);

        self::assertSame('7040', $this->diario()->proposta($p, $this->utente(4))['km_iniziali']);
        $passato = $this->viaggio('RS-TR9', '2026-11-20 09:00:00', '2026-11-21 18:00:00');
        self::assertSame('2026-11-21', $this->diario()->proposta($passato, $this->utente(4))['data'], 'un viaggio finito: l\'ultimo giorno, il più vicino a oggi');
    }

    public function testIKmPropostiSonoQuelliDellUltimaTrattaDiQuestoViaggioPoiQuelliDelMezzo(): void
    {
        $a = $this->viaggio('RS-TR1');
        $b = $this->viaggio('RS-TR2', '2026-12-08 09:00:00', '2026-12-08 18:00:00');
        $this->tratta($a, '2026-12-04', '08:00:00', '09:00:00', 7000, 7040);
        $this->tratta($b, '2026-12-08', '08:00:00', '09:00:00', 7040, 7500);   // un altro viaggio, più recente: è l'ultimo noto del mezzo

        self::assertSame('7040', $this->diario()->proposta($a, $this->utente(4))['km_iniziali'], 'questo viaggio ha una tratta: si riparte dai suoi km finali, non da quelli dell\'altro viaggio');
        self::assertSame('7500', $this->diario()->proposta($b, $this->utente(4))['km_iniziali'], 'l\'altro viaggio riparte dalla sua tratta');

        $c = $this->viaggio('RS-TR3', '2026-12-05 09:00:00', '2026-12-05 18:00:00');
        self::assertSame('7500', $this->diario()->proposta($c, $this->utente(4))['km_iniziali'], 'un viaggio senza tratte: l\'ultimo valore noto del mezzo');
    }

    public function testIlDiarioDiPartenzaHaNellaTestataSoloLeSegnalazioni(): void
    {
        $risorsa = $this->c->get(\App\Risorse\RisorsaRepository::class)->perId($this->doblo);
        $risorsa['diario_json'] = null;

        $testata = array_map(static fn (array $c): string => (string) $c['etichetta'], $this->diario()->campiTestata($risorsa));
        self::assertSame(['Segnalazioni e osservazioni'], $testata, 'data, conducente, luoghi, ore, km e litri sono colonne della tratta');
        self::assertSame([], ServizioDiarioBordo::PREDEFINITO['ruoli']);
        // un diario già configurato dall'admin non si tocca
        $risorsa['diario_json'] = (string) json_encode(['campi' => [['etichetta' => 'Km iniziali', 'tipo' => 'number'], ['etichetta' => 'Scopo', 'tipo' => 'text']], 'ruoli' => ['km_iniziali' => 'Km iniziali']]);
        self::assertSame(['Scopo'], array_map(static fn (array $c): string => (string) $c['etichetta'], $this->diario()->campiTestata($risorsa)));
    }

    // ───────────────────────────── Chi può cosa ─────────────────────────────

    public function testScrivonoIlPrenotanteIlCoConducenteEChiGestisceMaNonUnEstraneo(): void
    {
        $p = $this->viaggio();

        [$errore] = $this->diario()->aggiungiTratta($p, $this->utente(7), $this->campi('2026-12-04', 7000, 7040));
        self::assertSame('Non puoi scrivere nel diario di questo viaggio.', $errore);
        self::assertSame('Non puoi scrivere nel diario di questo viaggio.', $this->diario()->aggiungiTratta($p, null, $this->campi('2026-12-04', 7000, 7040))[0], 'e nemmeno chi non è collegato');

        self::assertNull($this->diario()->aggiungiTratta($p, $this->utente(4), $this->campi('2026-12-04', 7000, 7040))[0], 'il prenotante');
        self::assertNull($this->diario()->aggiungiTratta($p, $this->utente(6), $this->campi('2026-12-05', 7040, 7060))[0], 'il co-conducente (email verificata)');
        self::assertNull($this->diario()->aggiungiTratta($p, $this->utente(2), $this->campi('2026-12-05', 7060, 7070))[0], 'il gestore dell\'area');
        self::assertNull($this->diario()->aggiungiTratta($p, $this->utente(1), $this->campi('2026-12-06', 7070, 7080))[0], 'l\'amministratrice');
        self::assertSame(4, $this->nTratte());
    }

    public function testUnaRisorsaSenzaDiarioNonAccettaTratte(): void
    {
        $this->db->esegui('UPDATE risorse SET diario_attivo = 0 WHERE id = ?', [$this->doblo]);
        $p = $this->viaggio();

        self::assertSame('Questa risorsa non ha il diario di bordo.', $this->diario()->aggiungiTratta($p, $this->utente(4), $this->campi('2026-12-04', 7000, 7040))[0]);
    }

    public function testChiHaScrittoUnaTrattaLaCambiaFinoAllaVerificaEChiGestisceSempre(): void
    {
        $p = $this->viaggio();
        $this->diario()->aggiungiTratta($p, $this->utente(4), $this->campi('2026-12-04', 7000, 7040));
        $tratta = (int) $this->diario()->tratte((int) $p['id'])[0]['id'];

        // un altro conducente non cambia la tratta di Ugo, Ugo sì
        self::assertSame('Puoi cambiare solo le tratte che hai scritto tu.', $this->diario()->modificaTratta($p, $this->utente(6), $tratta, $this->campi('2026-12-04', 7000, 7050))[0]);
        self::assertSame('Puoi cambiare solo le tratte che hai scritto tu.', $this->diario()->eliminaTratta($p, $this->utente(6), $tratta));
        self::assertSame('Non puoi cambiare il diario di questo viaggio.', $this->diario()->modificaTratta($p, $this->utente(7), $tratta, $this->campi('2026-12-04', 7000, 7050))[0]);
        self::assertNull($this->diario()->modificaTratta($p, $this->utente(4), $tratta, $this->campi('2026-12-04', 7000, 7055))[0]);
        self::assertSame(55, (int) $this->diario()->diarioDi((int) $p['id'])['km_percorsi'], 'la testata si rifà dopo la correzione');

        // Gino verifica: da qui Ugo non cambia più niente, Gino sì (e la verifica salta)
        self::assertNull($this->diario()->verifica($p, $this->utente(2)));
        self::assertTrue($this->diario()->verificato((int) $p['id']));
        self::assertStringContainsString('già stato verificato', (string) $this->diario()->modificaTratta($p, $this->utente(4), $tratta, $this->campi('2026-12-04', 7000, 7060))[0]);
        self::assertStringContainsString('già stato verificato', (string) $this->diario()->eliminaTratta($p, $this->utente(4), $tratta));
        self::assertStringContainsString('già stato verificato', (string) $this->diario()->aggiungiTratta($p, $this->utente(4), $this->campi('2026-12-05', 7055, 7080))[0], 'nemmeno una tratta nuova');
        self::assertSame(1, $this->nTratte());

        self::assertNull($this->diario()->modificaTratta($p, $this->utente(2), $tratta, $this->campi('2026-12-04', 7000, 7060))[0]);
        self::assertFalse($this->diario()->verificato((int) $p['id']), 'ogni modifica azzera la verifica');
        self::assertSame(60, (int) $this->diario()->diarioDi((int) $p['id'])['km_percorsi']);
    }

    public function testTogliereUnaTrattaRifaLeSommeEUnaTrattaDiUnAltroViaggioNonSiTocca(): void
    {
        $p = $this->viaggio();
        $altro = $this->viaggio('RS-TR2', '2026-12-06 09:00:00', '2026-12-06 18:00:00');
        $this->diario()->aggiungiTratta($p, $this->utente(4), $this->campi('2026-12-04', 7000, 7040));
        $this->diario()->aggiungiTratta($p, $this->utente(4), $this->campi('2026-12-05', 7040, 7100));
        $tratte = $this->diario()->tratte((int) $p['id']);

        self::assertSame('Questa tratta non c\'è più.', $this->diario()->eliminaTratta($altro, $this->utente(4), (int) $tratte[0]['id']), 'una tratta di un altro viaggio');
        self::assertNull($this->diario()->eliminaTratta($p, $this->utente(4), (int) $tratte[1]['id']));

        self::assertSame(1, $this->nTratte());
        $testata = $this->diario()->diarioDi((int) $p['id']);
        self::assertSame([40, 7040], [(int) $testata['km_percorsi'], (int) $testata['km_finali']]);
    }

    public function testVerificaSoloChiGestisceESoloConAlmenoUnaTratta(): void
    {
        $p = $this->viaggio();

        self::assertStringContainsString('Solo chi gestisce', (string) $this->diario()->verifica($p, $this->utente(4)));
        self::assertStringContainsString('nessuna tratta da verificare', (string) $this->diario()->verifica($p, $this->utente(2)));
        $this->diario()->aggiungiTratta($p, $this->utente(4), $this->campi('2026-12-04', 7000, 7040));
        self::assertStringContainsString('Solo chi gestisce', (string) $this->diario()->verifica($p, $this->utente(4)), 'nemmeno il prenotante verifica il proprio diario');
        self::assertNull($this->diario()->verifica($p, $this->utente(1)));
        self::assertSame('Ada Admin', $this->diario()->diarioDi((int) $p['id'])['verificato_da']);
    }

    // ───────────────────────────── Ultimi km noti ─────────────────────────────

    public function testGliUltimiKmSonoQuelliDellaTrattaPiuRecenteAnchePiuTratteNelloStessoGiornoEUnaRiconsegna(): void
    {
        $p = $this->viaggio();
        self::assertNull($this->diario()->ultimiKm($this->doblo), 'nessuna tratta, nessuna riconsegna');

        // inserite fuori ordine: conta il momento (data e ora di arrivo), non l'ordine di scrittura
        $this->tratta($p, '2026-12-05', '10:00:00', '11:00:00', 150, 200);
        $this->tratta($p, '2026-12-05', '08:00:00', '09:00:00', 100, 150);
        self::assertSame(200, $this->diario()->ultimiKm($this->doblo), 'la tratta delle 11:00, non l\'ultima scritta');

        // una riconsegna più recente dell'ultima tratta vale più della tratta (anche se i km sono diversi)
        $altro = $this->viaggio('RS-TR2', '2026-12-05 09:00:00', '2026-12-05 12:00:00');
        $this->db->esegui("UPDATE prenotazioni_risorse SET riconsegnata_il = '2026-12-05 12:30:00', km_riconsegna = 250 WHERE id = ?", [$altro['id']]);
        self::assertSame(250, $this->diario()->ultimiKm($this->doblo));

        // una riconsegna più vecchia non scavalca la tratta
        $vecchio = $this->viaggio('RS-TR3', '2026-12-04 09:00:00', '2026-12-04 10:00:00');
        $this->db->esegui("UPDATE prenotazioni_risorse SET riconsegnata_il = '2026-12-05 07:00:00', km_riconsegna = 999 WHERE id = ?", [$vecchio['id']]);
        self::assertSame(250, $this->diario()->ultimiKm($this->doblo), 'vale il momento, non il numero più alto');

        // si può lasciar fuori un viaggio (per controllare la sua riconsegna con gli altri) o una tratta (che si sta correggendo)
        self::assertSame(200, $this->diario()->ultimiKm($this->doblo, (int) $altro['id']));
        $ultima = (int) $this->db->valore("SELECT id FROM risorse_diario_tratte WHERE km_finali = 200");
        self::assertSame(250, $this->diario()->ultimiKm($this->doblo, null, $ultima), 'la riconsegna resta');
        self::assertSame(150, $this->diario()->ultimiKm($this->doblo, (int) $altro['id'], $ultima));
        self::assertNull($this->diario()->ultimiKm($this->doblo + 100), 'un altro mezzo non c\'entra');
    }

    // ───────────────────────────── Migrazione ─────────────────────────────

    public function testLaMigrazioneFaDiOgniDiarioDiPrimaLaPrimaTrattaUnaVoltaSola(): void
    {
        $a = $this->viaggio('RS-OLD1', '2026-11-10 09:00:00', '2026-11-10 18:00:00');
        $b = $this->viaggio('RS-OLD2', '2026-11-12 09:00:00', '2026-11-12 18:00:00');
        $c = $this->viaggio('RS-OLD3', '2026-11-14 09:00:00', '2026-11-14 18:00:00');
        $valori = json_encode([['etichetta' => 'Ora di partenza', 'valore' => '08:30'], ['etichetta' => 'Luogo di partenza', 'valore' => 'Rende'], ['etichetta' => 'Luogo di arrivo', 'valore' => 'Cosenza']], JSON_UNESCAPED_UNICODE);
        $this->db->esegui('INSERT INTO risorse_diario (risorsa_id, prenotazione_id, data, conducente, km_iniziali, km_finali, km_percorsi, litri, valori_json, compilato_da) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [$this->doblo, $a['id'], '2026-11-10', 'Ugo Estraneo', 5000, 5080, 80, 6.5, $valori, 'Ugo Estraneo']);
        $this->db->esegui('INSERT INTO risorse_diario (risorsa_id, prenotazione_id, km_iniziali, km_finali, compilato_da) VALUES (?, ?, ?, ?, ?)', [$this->doblo, $b['id'], 5080, 5100, 'Dario Docente']);   // senza data: vale il giorno del viaggio
        $this->db->esegui('INSERT INTO risorse_diario (risorsa_id, prenotazione_id, valori_json, compilato_da) VALUES (?, ?, ?, ?)', [$this->doblo, $c['id'], '[]', 'Ugo Estraneo']);   // niente data né km: non è un diario compilato

        self::assertSame(2, MigrazioneDiariInTratte::esegui($this->db));
        self::assertSame(2, $this->nTratte());
        $t = $this->diario()->tratte((int) $a['id']);
        self::assertCount(1, $t);
        self::assertSame(['2026-11-10', 'Ugo Estraneo', 5000, 5080, 6.5], [$t[0]['data'], $t[0]['conducente'], (int) $t[0]['km_iniziali'], (int) $t[0]['km_finali'], (float) $t[0]['litri']]);
        self::assertSame(['08:30:00', 'Rende', 'Cosenza'], [$t[0]['partenza_ora'], $t[0]['partenza_luogo'], $t[0]['arrivo_luogo']], 'ore e luoghi dalle risposte salvate');
        self::assertSame('2026-11-12', $this->diario()->tratte((int) $b['id'])[0]['data'], 'senza data vale il giorno del viaggio');
        self::assertSame([], $this->diario()->tratte((int) $c['id']));
        self::assertSame(80, (int) $this->diario()->diarioDi((int) $a['id'])['km_percorsi'], 'la testata resta la stessa riga di prima');

        self::assertSame(0, MigrazioneDiariInTratte::esegui($this->db), 'la seconda volta non fa niente');
        self::assertSame(2, $this->nTratte(), 'nessun doppione');
    }

    // ───────────────────────────── Indirizzo vecchio ─────────────────────────────

    public function testDiarioBordoPhpPortaAllaSchedaDelViaggioConLoStessoCodice(): void
    {
        $r = $this->c->get(PaginaDiarioBordo::class)(Richiesta::finta('GET', '/diario_bordo.php', ['c' => 'rs-tr1'], []));
        self::assertSame(302, $r->codice());
        self::assertSame('prenotazione_mezzo.php?c=RS-TR1', $r->intestazione('Location'));

        $r = $this->c->get(PaginaDiarioBordo::class)(Richiesta::finta('GET', '/diario_bordo.php', ['c' => '"><'], []));
        self::assertSame('area_personale.php', $r->intestazione('Location'), 'senza un codice valido si va all\'area personale');
        self::assertSame('area_personale.php', $this->c->get(PaginaDiarioBordo::class)(Richiesta::finta('GET', '/diario_bordo.php', [], []))->intestazione('Location'));

        self::assertStringContainsString('Nucleo::serviFile(__FILE__)', (string) file_get_contents(RADICE_SITO . '/pagine/diario_bordo.php'), 'il file è in pagine/ ed è un guscio');
        self::assertStringContainsString("'diario_bordo'", (string) file_get_contents(RADICE_SITO . '/src/Portale/Instradamento/Rotte.php'));
    }

    // ───────────────────────────── Promemoria ─────────────────────────────

    public function testUnViaggioConAlmenoUnaTrattaContaComeCompilato(): void
    {
        $p = $this->viaggio('RS-FIN1', '2026-11-20 09:00:00', '2026-11-21 18:00:00');

        self::assertSame(['RS-FIN1'], array_column($this->diario()->daCompilare($this->utente(4)), 'codice'));
        self::assertSame(['RS-FIN1'], array_column($this->diario()->mancanti($this->doblo), 'codice'));
        self::assertSame(['RS-FIN1'], array_column($this->repoDiario()->daRicordare(), 'codice'));

        $this->diario()->aggiungiTratta($p, $this->utente(4), $this->campi('2026-11-20', 7000, 7040));

        self::assertSame([], $this->diario()->daCompilare($this->utente(4)));
        self::assertSame([], $this->diario()->mancanti($this->doblo));
        self::assertSame([], $this->repoDiario()->daRicordare());
    }

    // ───────────────────────────── Registro del mezzo ─────────────────────────────

    public function testIlRegistroHaUnaRigaPerTrattaITotaliEUnaSolaTabellaPerLeEsportazioni(): void
    {
        $p = $this->viaggio();
        $this->diario()->aggiungiTratta($p, $this->utente(4), $this->campi('2026-12-04', 7000, 7040, ['t_litri' => '3,5']));
        $this->diario()->aggiungiTratta($p, $this->utente(6), $this->campi('2026-12-05', 7040, 7100, ['t_conducente' => 'Dario Docente']));
        $fuori = $this->viaggio('RS-NOV', '2026-11-10 09:00:00', '2026-11-10 18:00:00');
        $this->tratta($fuori, '2026-11-10', null, null, 6000, 6500);

        $reg = $this->diario()->registro($this->doblo, '2026-12-01', '2026-12-31');
        self::assertCount(2, $reg['righe'], 'il filtro è sulla data della tratta');
        self::assertSame(['viaggi' => 1, 'tratte' => 2, 'km' => 100, 'litri' => 3.5], $reg['totali']);
        self::assertSame(3, $this->diario()->registro($this->doblo)['totali']['tratte'], 'senza filtro, tutto');

        $csv = $this->diario()->tabellaRegistro($this->riga('Doblò'), '2026-12-01', '2026-12-31')->righeCsv();
        self::assertSame(['Data', 'Conducente', 'Partenza', 'Arrivo', 'Km iniziali', 'Km finali', 'Km percorsi', 'Litri', 'Note', 'Viaggio', 'Verificato'], array_slice($csv[0], 0, 11));
        self::assertCount(4, $csv, 'intestazione, due tratte, totale');
        self::assertSame(['04/12/2026', 'Ugo Estraneo', 'Rende 08:30', 'Cosenza 09:15', '7000', '7040', '40', '3.5'], array_slice($csv[1], 0, 8));
        self::assertSame('RS-TR1', $csv[1][9]);
        self::assertSame('No', $csv[1][10], 'non ancora verificato');
        self::assertSame(['Totale', '1 viaggio · 2 tratte'], array_slice($csv[3], 0, 2));
        self::assertSame(['100', '3.5'], array_slice($csv[3], 6, 2), 'km e litri in fondo');
    }

    public function testLaPaginaGestisciDaIlRegistroInCsvESoloAChiGestisce(): void
    {
        $p = $this->viaggio();
        $this->diario()->aggiungiTratta($p, $this->utente(4), $this->campi('2026-12-04', 7000, 7040));
        $csv = function (int $utente, array $query = []): \App\Http\Risposta {
            unset($this->sessione->dati['utente_id']);
            $this->sessione->dati['utente_id'] = $utente;

            return $this->c->get(PaginaGestisciRisorsa::class)(Richiesta::finta('GET', '/risorsa_gestisci.php', ['id' => $this->doblo, 'scarica' => 'csv'] + $query, []));
        };

        $r = $csv(2, ['rdal' => '2026-12-01', 'ral' => '2026-12-31']);
        self::assertSame(200, $r->codice());
        self::assertStringContainsString('RS-TR1', $r->corpo());
        self::assertStringContainsString('Cosenza 09:15', $r->corpo());
        self::assertStringContainsString('.csv', (string) $r->intestazione('Content-Disposition'));

        $fuori = $csv(2, ['rdal' => '2026-01-01', 'ral' => '2026-01-31']);
        self::assertStringNotContainsString('RS-TR1', $fuori->corpo(), 'un altro periodo, un altro registro');
        self::assertSame(403, $csv(4)->codice(), 'chi prenota ma non gestisce il mezzo non scarica il registro');
    }

    // ───────────────────────────── La scheda del viaggio ─────────────────────────────

    public function testLaSchedaDelViaggioPermetteDiAggiungereCorreggereETogliereLeTratte(): void
    {
        $p = $this->viaggio();
        $codice = (string) $p['codice'];

        $r = $this->pagina(4, $codice, 'POST', ['azione' => 'tratta_aggiungi'] + $this->campi('2026-12-04', 7000, 7040));
        self::assertSame(303, $r->codice(), 'tratta salvata: si torna alla scheda');
        self::assertSame(1, $this->nTratte());

        $scheda = $this->pagina(4, $codice)->corpo();
        self::assertStringContainsString('id="tratte"', $scheda);
        self::assertStringContainsString('Cosenza', $scheda);

        // un errore non salva e rimostra il modulo con quello che era scritto
        $err = $this->pagina(4, $codice, 'POST', ['azione' => 'tratta_aggiungi'] + $this->campi('2026-12-05', 7100, 7050));
        self::assertSame(422, $err->codice());
        self::assertStringContainsString('non possono essere inferiori', $err->corpo());
        self::assertSame(1, $this->nTratte());

        $id = (int) $this->diario()->tratte((int) $p['id'])[0]['id'];
        self::assertSame(303, $this->pagina(4, $codice, 'POST', ['azione' => 'tratta_modifica', 'tratta' => $id] + $this->campi('2026-12-04', 7000, 7045))->codice());
        self::assertSame(45, (int) $this->diario()->diarioDi((int) $p['id'])['km_percorsi']);

        self::assertStringContainsString('t_km_finali', $this->pagina(4, $codice)->corpo());
        self::assertSame(303, $this->pagina(4, $codice, 'POST', ['azione' => 'tratta_togli', 'tratta' => $id])->codice());
        self::assertSame(0, $this->nTratte());
    }

    public function testLaSchedaNonSiApreAUnEstraneoENonAccettaTratteDaLui(): void
    {
        $p = $this->viaggio();

        self::assertSame(403, $this->pagina(7, (string) $p['codice'])->codice());
        $r = $this->pagina(7, (string) $p['codice'], 'POST', ['azione' => 'tratta_aggiungi'] + $this->campi('2026-12-04', 7000, 7040));
        self::assertSame(403, $r->codice());
        self::assertSame(0, $this->nTratte());
    }
}
