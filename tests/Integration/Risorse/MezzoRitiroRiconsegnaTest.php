<?php

declare(strict_types=1);

namespace Tests\Integration\Risorse;

use App\Auth\Flash;
use App\Http\ControlloAccesso;
use App\Http\Nucleo;
use App\Http\Richiesta;
use App\Http\Risposta;
use App\Http\Rotta;
use App\Http\Vista;
use App\Portale\Instradamento\Rotte;
use App\Portale\Pagine\PaginaMezzo;
use App\Risorse\DiarioBordoRepository;
use App\Risorse\PermessiRisorsa;
use App\Risorse\PromemoriaPrenotazioni;
use App\Risorse\ServizioDiarioBordo;
use App\Risorse\ServizioMezzo;
use Tests\Doppi\OrologioFisso;

/**
 * Ritiro e riconsegna di un mezzo prenotato «dal… al…» (R5a): chi può farli (chi ha prenotato, un altro conducente, chi gestisce; estranei e non collegati no, anche
 * con un POST a mano), da quando (1 ora prima dell'inizio), la riconsegna anticipata che accorcia la fine e libera il mezzo, i km inferiori (avviso, non blocco),
 * il punto in cui è la prenotazione, la lista «da riconsegnare» e l'email al giorno del cron; la pagina prenotazione_mezzo.php con Richiesta::finta()
 * (token preteso dal Nucleo). «Oggi» = sabato 05/12/2026, ore 09:00.
 */
final class MezzoRitiroRiconsegnaTest extends MezzoPaginaBase
{
    /** Il servizio con l'orologio a un'ora scelta (per provare gli arrotondamenti). */
    private function mezzoAlle(string $adesso): ServizioMezzo
    {
        return new ServizioMezzo($this->repo(), new DiarioBordoRepository($this->db), $this->c->get(PermessiRisorsa::class), new OrologioFisso($adesso), $this->c->get(ServizioDiarioBordo::class));
    }

    // ───────────────────────────── Il ritiro ─────────────────────────────

    public function testIlRitiroSiSegnaDaUnOraPrimaDellInizio(): void
    {
        $presto = $this->inserisci(4, '2026-12-05 11:00:00', '2026-12-06 18:00:00', 'RS-PRESTO');
        $ok = $this->inserisci(4, '2026-12-05 09:30:00', '2026-12-06 18:00:00', 'RS-OK');

        self::assertSame('Il ritiro si segna da 1 ora prima dell\'inizio della prenotazione.', $this->mezzo()->ritira($this->utente(4), $presto));
        self::assertNull($this->prenotazioneDi($presto)['ritirata_il']);
        self::assertNull($this->mezzo()->ritira($this->utente(4), $ok));
        self::assertSame('2026-12-05 09:00:00', $this->prenotazioneDi($ok)['ritirata_il']);
        self::assertSame('Il ritiro è già stato segnato.', $this->mezzo()->ritira($this->utente(4), $ok), 'una volta sola');
    }

    public function testUnaRichiestaDaApprovareNonSiRitiraFinoAlleApprovazione(): void
    {
        $c = $this->inserisci(4, '2026-12-05 09:30:00', '2026-12-06 18:00:00', 'RS-ATT', 'da_approvare');

        self::assertSame('La prenotazione deve prima essere approvata.', $this->mezzo()->ritira($this->utente(4), $c));
        self::assertSame('La prenotazione deve prima essere approvata.', $this->mezzo()->riconsegna($this->utente(4), $c, '1000')[0]);
    }

    public function testEstraneiENonCollegatiSonoRifiutatiAncheConUnPostAMano(): void
    {
        $c = $this->inserisci(4, '2026-12-05 09:30:00', '2026-12-06 18:00:00', 'RS-UGO');

        foreach ([$this->utente(6), $this->utente(7), $this->utente(3), null] as $chi) {
            self::assertSame('Questa prenotazione non è tua.', $this->mezzo()->ritira($chi, $c));
            self::assertSame(['Questa prenotazione non è tua.', null], $this->mezzo()->riconsegna($chi, $c, '1000'));
        }
        self::assertNull($this->prenotazioneDi($c)['ritirata_il']);
        self::assertNull($this->prenotazioneDi($c)['riconsegnata_il']);
        self::assertSame('Questa prenotazione non è tua.', $this->mezzo()->ritira($this->utente(4), 'RS-NONCE'), 'un codice che non c\'è');
    }

    public function testPossonoOperareChiHaPrenotatoIlConducenteIndicatoEChiGestisce(): void
    {
        $uno = $this->inserisci(4, '2026-12-05 09:30:00', '2026-12-06 18:00:00', 'RS-UNO');
        $due = $this->inserisci(4, '2026-12-05 09:30:00', '2026-12-06 18:00:00', 'RS-DUE');
        $tre = $this->inserisci(4, '2026-12-05 09:30:00', '2026-12-06 18:00:00', 'RS-TRE');
        $this->db->esegui('UPDATE prenotazioni_risorse SET co_conducenti_json = ? WHERE codice = ?', ['[{"nome":"Maria Autista","persona_id":null,"email":"maria@x.it"}]', $due]);

        self::assertNull($this->mezzo()->ritira($this->utente(4), $uno), 'chi ha prenotato');
        self::assertNull($this->mezzo()->ritira($this->utente(7), $due), 'l\'altro conducente (email verificata)');
        self::assertSame('Questa prenotazione non è tua.', $this->mezzo()->ritira($this->utente(6), $due), 'un altro ancora no');
        self::assertNull($this->mezzo()->ritira($this->utente(2), $tre), 'chi gestisce l\'area');
        // un'email scelta a mano e mai confermata non vale
        $this->db->esegui('UPDATE utenti SET email_personalizzata = 1, email_verificata_il = NULL WHERE id = 7');
        $quattro = $this->inserisci(4, '2026-12-05 09:30:00', '2026-12-06 18:00:00', 'RS-QUATTRO');
        $this->db->esegui('UPDATE prenotazioni_risorse SET co_conducenti_json = ? WHERE codice = ?', ['[{"nome":"Maria Autista","persona_id":null,"email":"maria@x.it"}]', $quattro]);
        self::assertSame('Questa prenotazione non è tua.', $this->mezzo()->ritira($this->utente(7), $quattro));
    }

    // ───────────────────────────── La riconsegna ─────────────────────────────

    public function testUnaRiconsegnaAnticipataAccorciaLaFineEIlMezzoTornaLibero(): void
    {
        $c = $this->inserisci(4, '2026-12-04 08:00:00', '2026-12-08 18:00:00', 'RS-LUNGA', 'confermata', '2026-12-04 08:05:00');
        self::assertNotNull($this->prenota(6, '2026-12-06 09:00', '2026-12-06 12:00')['errore'], 'prima della riconsegna il mezzo è preso fino all\'8');

        [$errore, $avviso] = $this->mezzo()->riconsegna($this->utente(4), $c, '12000');

        self::assertNull($errore);
        self::assertStringContainsString('prima della fine prenotata', (string) $avviso);
        $p = $this->prenotazioneDi($c);
        self::assertSame('2026-12-05 09:30:00', $p['fine'], 'ore 09:00 esatte: la fine è lo slot dopo');
        self::assertSame('2026-12-08 18:00:00', $p['fine_originale'], 'la fine di prima resta');
        self::assertSame('2026-12-05 09:00:00', $p['riconsegnata_il']);
        self::assertSame(12000, (int) $p['km_riconsegna']);
        self::assertNull($this->prenota(6, '2026-12-05 10:00', '2026-12-06 12:00')['errore'], 'ora è libero');
    }

    public function testLaFineAnticipataArrotondaAlloSlotSuccessivo(): void
    {
        $uno = $this->inserisci(4, '2026-12-04 08:00:00', '2026-12-08 18:00:00', 'RS-A', 'confermata', '2026-12-04 08:05:00');
        $due = $this->inserisci(6, '2026-12-09 08:00:00', '2026-12-12 18:00:00', 'RS-B', 'confermata', '2026-12-09 08:05:00');

        $this->mezzoAlle('2026-12-05 09:10:00')->riconsegna($this->utente(4), $uno, '100');
        $this->mezzoAlle('2026-12-09 10:31:00')->riconsegna($this->utente(6), $due, '200');

        self::assertSame('2026-12-05 09:30:00', $this->prenotazioneDi($uno)['fine']);
        self::assertSame('2026-12-09 11:00:00', $this->prenotazioneDi($due)['fine']);
    }

    public function testUnaRiconsegnaDopoLaFineNonCambiaLaFine(): void
    {
        $c = $this->inserisci(4, '2026-12-03 08:00:00', '2026-12-04 18:00:00', 'RS-TARDI', 'confermata', '2026-12-03 08:05:00');

        [$errore, $avviso] = $this->mezzo()->riconsegna($this->utente(4), $c, '500');

        self::assertNull($errore);
        self::assertNull($avviso, 'niente da dire: km buoni e riconsegna dopo la fine');
        $p = $this->prenotazioneDi($c);
        self::assertSame('2026-12-04 18:00:00', $p['fine']);
        self::assertNull($p['fine_originale']);
        self::assertSame('2026-12-05 09:00:00', $p['riconsegnata_il']);
    }

    public function testSeIlRitiroNonEraStatoSegnatoSiConsideraAvvenutoAllInizio(): void
    {
        $c = $this->inserisci(4, '2026-12-03 08:00:00', '2026-12-04 18:00:00', 'RS-SENZA');

        $this->mezzo()->riconsegna($this->utente(4), $c, '500');

        self::assertSame('2026-12-03 08:00:00', $this->prenotazioneDi($c)['ritirata_il']);
    }

    public function testKmInferioriAgliUltimiNotiDannoUnAvvisoNonUnBlocco(): void
    {
        $this->inserisci(6, '2026-11-20 08:00:00', '2026-11-21 18:00:00', 'RS-VECCHIA', 'confermata', '2026-11-20 08:00:00', '2026-11-21 17:00:00', 5000);
        $altra = $this->inserisci(6, '2026-11-25 08:00:00', '2026-11-25 18:00:00', 'RS-DIARIO');
        $this->db->esegui('INSERT INTO risorse_diario (risorsa_id, prenotazione_id, data, km_iniziali, km_finali) VALUES (?, ?, ?, 5100, 5200)', [$this->doblo, $this->prenotazioneDi($altra)['id'], '2026-11-25']);
        $this->db->esegui('INSERT INTO risorse_diario_tratte (diario_id, prenotazione_id, risorsa_id, data, conducente, km_iniziali, km_finali) VALUES (?, ?, ?, ?, ?, 5100, 5200)', [(int) $this->db->valore('SELECT MAX(id) FROM risorse_diario'), $this->prenotazioneDi($altra)['id'], $this->doblo, '2026-11-25', 'Dario']);   // dal v165 i km del diario stanno nelle tratte
        $c = $this->inserisci(4, '2026-12-03 08:00:00', '2026-12-04 18:00:00', 'RS-KM', 'confermata', '2026-12-03 08:05:00');

        self::assertSame(5200, $this->mezzo()->ultimiKm($this->prenotazioneDi($c)), 'il più alto tra l\'ultima riconsegna e il diario');
        [$errore, $avviso] = $this->mezzo()->riconsegna($this->utente(4), $c, '4000');

        self::assertNull($errore, 'non blocca');
        self::assertStringContainsString('sono inferiori agli ultimi km noti del mezzo (5.200)', (string) $avviso);
        self::assertSame(4000, (int) $this->prenotazioneDi($c)['km_riconsegna'], 'la riconsegna è registrata lo stesso');
    }

    public function testAlleRiconsegnaSiProponganoIKmFinaliDellUltimaTrattaEUnaDifferenzaDaAvviso(): void
    {
        $c = $this->inserisci(4, '2026-12-03 08:00:00', '2026-12-04 18:00:00', 'RS-TRATTE', 'confermata', '2026-12-03 08:05:00');
        $p = $this->prenotazioneDi($c);
        self::assertNull($this->mezzo()->kmProposti($p), 'senza tratte non si propone niente');
        $this->db->esegui('INSERT INTO risorse_diario (risorsa_id, prenotazione_id) VALUES (?, ?)', [$this->doblo, $p['id']]);
        $diario = (int) $this->db->valore('SELECT MAX(id) FROM risorse_diario');
        foreach ([['2026-12-03', '08:30:00', '10:00:00', 7000, 7050], ['2026-12-04', '09:00:00', '12:00:00', 7050, 7120]] as [$data, $da, $a, $ki, $kf]) {
            $this->db->esegui('INSERT INTO risorse_diario_tratte (diario_id, prenotazione_id, risorsa_id, data, conducente, partenza_ora, arrivo_ora, km_iniziali, km_finali) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)', [$diario, $p['id'], $this->doblo, $data, 'Ugo', $da, $a, $ki, $kf]);
        }
        self::assertSame(7120, $this->mezzo()->kmProposti($p), 'i km finali dell\'ultima tratta del viaggio');
        $scheda = $this->pagina(4, $c)->corpo();
        self::assertStringContainsString('value="7120"', $scheda, 'il campo dei km alla riconsegna è precompilato');
        self::assertStringContainsString('ultima tratta del diario: 7.120', $scheda);

        [$errore, $avviso] = $this->mezzo()->riconsegna($this->utente(4), $c, '7200');
        self::assertNull($errore, 'la differenza non blocca');
        self::assertStringContainsString('non tornano con l\'ultima tratta del diario (7.120)', (string) $avviso);
        self::assertSame(7200, (int) $this->prenotazioneDi($c)['km_riconsegna']);

        $d = $this->inserisci(4, '2026-12-05 08:00:00', '2026-12-06 18:00:00', 'RS-GIUSTA', 'confermata', '2026-12-05 08:05:00');
        $this->db->esegui('INSERT INTO risorse_diario (risorsa_id, prenotazione_id) VALUES (?, ?)', [$this->doblo, $this->prenotazioneDi($d)['id']]);
        $this->db->esegui('INSERT INTO risorse_diario_tratte (diario_id, prenotazione_id, risorsa_id, data, conducente, km_iniziali, km_finali) VALUES (?, ?, ?, ?, ?, ?, ?)', [(int) $this->db->valore('SELECT MAX(id) FROM risorse_diario'), $this->prenotazioneDi($d)['id'], $this->doblo, '2026-12-05', 'Ugo', 7200, 7300]);
        [$errore, $avviso] = $this->mezzo()->riconsegna($this->utente(4), $d, '7300');
        self::assertNull($errore);
        self::assertStringNotContainsString('km', (string) $avviso, 'km uguali all\'ultima tratta e non inferiori agli ultimi noti degli altri viaggi: nessun avviso sui km');
        self::assertStringContainsString('torna libero dalle 09:30 del 05/12/2026.', (string) $avviso, 'la data dell\'avviso di fine anticipata si legge bene (prima usciva «05Europe/BerlinSaturday»)');
    }

    public function testKmBuoniNonDannoAvvisi(): void
    {
        $this->inserisci(6, '2026-11-20 08:00:00', '2026-11-21 18:00:00', 'RS-VECCHIA', 'confermata', '2026-11-20 08:00:00', '2026-11-21 17:00:00', 5000);
        $c = $this->inserisci(4, '2026-12-03 08:00:00', '2026-12-04 18:00:00', 'RS-KM2', 'confermata', '2026-12-03 08:05:00');

        self::assertSame([null, null], $this->mezzo()->riconsegna($this->utente(4), $c, '5000'), 'uguali agli ultimi km: va bene');
    }

    public function testIKmDevonoEssereUnNumeroIntero(): void
    {
        $c = $this->inserisci(4, '2026-12-03 08:00:00', '2026-12-04 18:00:00', 'RS-NUM', 'confermata', '2026-12-03 08:05:00');

        foreach (['', '  ', 'abc', '12,5', '-3', '12345678', '1e3'] as $km) {
            self::assertSame('Scrivi i km che leggi sul contachilometri (un numero intero).', $this->mezzo()->riconsegna($this->utente(4), $c, $km)[0], "«{$km}»");
        }
        self::assertNull($this->prenotazioneDi($c)['riconsegnata_il']);
    }

    public function testUnaSolaRiconsegna(): void
    {
        $c = $this->inserisci(4, '2026-12-03 08:00:00', '2026-12-04 18:00:00', 'RS-DUEVOLTE', 'confermata', '2026-12-03 08:05:00');

        self::assertNull($this->mezzo()->riconsegna($this->utente(4), $c, '500')[0]);
        self::assertSame(['Il mezzo è già stato riconsegnato.', null], $this->mezzo()->riconsegna($this->utente(4), $c, '900'));
        self::assertSame(500, (int) $this->prenotazioneDi($c)['km_riconsegna'], 'la seconda non cambia i km');
    }

    public function testUnaPrenotazioneNonDiUnMezzoNonHaRitiroNeRiconsegna(): void
    {
        $this->db->esegui(
            "INSERT INTO prenotazioni_risorse (risorsa_id, utente_id, nome, cognome, email, inizio, fine, motivo, stato, codice) VALUES (?, 4, 'Ugo', 'Estraneo', 'ugo@x.it', '2026-12-05 09:30:00', '2026-12-05 10:30:00', 'x', 'confermata', 'RS-LASER')",
            [$this->ris['Laser']]
        );

        self::assertSame('Questa prenotazione non è tua.', $this->mezzo()->ritira($this->utente(4), 'RS-LASER'), 'non si scopre nemmeno che esiste');
    }

    // ───────────────────────────── A che punto è ─────────────────────────────

    public function testIlPuntoDellaPrenotazione(): void
    {
        $p = static fn (string $stato, string $ini, string $fine, ?string $rit = null, ?string $ric = null): array => ['stato' => $stato, 'inizio' => $ini, 'fine' => $fine, 'ritirata_il' => $rit, 'riconsegnata_il' => $ric];

        self::assertSame('in_approvazione', $this->mezzo()->punto($p('da_approvare', '2026-12-06 09:00:00', '2026-12-07 09:00:00')));
        self::assertSame('annullata', $this->mezzo()->punto($p('annullata', '2026-12-06 09:00:00', '2026-12-07 09:00:00')));
        self::assertSame('annullata', $this->mezzo()->punto($p('rifiutata', '2026-12-06 09:00:00', '2026-12-07 09:00:00')));
        self::assertSame('da_ritirare', $this->mezzo()->punto($p('confermata', '2026-12-06 09:00:00', '2026-12-07 09:00:00')));
        self::assertSame('in_corso', $this->mezzo()->punto($p('confermata', '2026-12-05 08:00:00', '2026-12-07 09:00:00', '2026-12-05 08:10:00')));
        self::assertSame('in_corso', $this->mezzo()->punto($p('confermata', '2026-12-04 08:00:00', '2026-12-05 08:00:00', '2026-12-04 08:10:00')), 'finita da meno di 2 ore: ancora in corso');
        self::assertSame('da_riconsegnare', $this->mezzo()->punto($p('confermata', '2026-12-04 08:00:00', '2026-12-05 06:59:00', '2026-12-04 08:10:00')), 'finita da più di 2 ore');
        self::assertSame('riconsegnata', $this->mezzo()->punto($p('confermata', '2026-12-04 08:00:00', '2026-12-05 06:59:00', '2026-12-04 08:10:00', '2026-12-05 08:00:00')));
    }

    // ───────────────────────────── Da riconsegnare e cron ─────────────────────────────

    private function scaduta(int $utente, string $codice, string $fineSql, string $stato = 'confermata', ?string $riconsegnata = null): void
    {
        $u = $this->utente($utente);
        $this->db->esegui(
            "INSERT INTO prenotazioni_risorse (risorsa_id, utente_id, nome, cognome, email, inizio, fine, motivo, stato, codice, riconsegnata_il) VALUES (?, ?, ?, ?, ?, $fineSql - INTERVAL 2 DAY, $fineSql, 'm', ?, ?, ?)",
            [$this->doblo, $utente, $u['nome'], $u['cognome'], strtolower((string) $u['email']), $stato, $codice, $riconsegnata]
        );
    }

    public function testLaListaDaRiconsegnare(): void
    {
        $this->scaduta(4, 'RS-D1', 'NOW() - INTERVAL 5 HOUR');                                        // sì
        $this->scaduta(6, 'RS-D2', 'NOW() - INTERVAL 3 DAY');                                          // sì
        $this->scaduta(4, 'RS-D3', 'NOW() - INTERVAL 1 HOUR');                                        // finita da meno di 2 ore: no
        $this->scaduta(4, 'RS-D4', 'NOW() - INTERVAL 40 DAY');                                        // troppo vecchia: no
        $this->scaduta(4, 'RS-D5', 'NOW() - INTERVAL 5 HOUR', 'confermata', '2026-12-05 08:00:00');    // già riconsegnata: no
        $this->scaduta(4, 'RS-D6', 'NOW() - INTERVAL 5 HOUR', 'da_approvare');                         // mai approvata: no
        $this->scaduta(4, 'RS-D7', 'NOW() - INTERVAL 5 HOUR', 'annullata');                            // annullata: no
        $this->db->esegui("INSERT INTO prenotazioni_risorse (risorsa_id, utente_id, nome, cognome, email, inizio, fine, motivo, stato, codice) VALUES (?, 4, 'Ugo', 'Estraneo', 'ugo@x.it', NOW() - INTERVAL 2 DAY, NOW() - INTERVAL 5 HOUR, 'm', 'confermata', 'RS-LASER')", [$this->ris['Laser']]);   // un laboratorio a orario: no

        $tutte = array_column($this->repo()->daRiconsegnare(), 'codice');
        sort($tutte);

        self::assertSame(['RS-D1', 'RS-D2'], $tutte);
        self::assertSame(['RS-D1'], array_column($this->repo()->daRiconsegnare(4), 'codice'), 'solo quelle di Ugo');
        self::assertSame([], $this->repo()->daRiconsegnare(7));
        self::assertSame(['RS-D2', 'RS-D1'], array_column($this->repo()->daRiconsegnare(null, null, $this->doblo), 'codice'), 'per mezzo, la più vecchia per prima');
        self::assertSame('Doblò', $this->repo()->daRiconsegnare(4)[0]['risorsa_nome']);
    }

    public function testIlCronMandaUnaEmailAlGiornoAChiNonHaRiconsegnato(): void
    {
        $this->scaduta(4, 'RS-C1', 'NOW() - INTERVAL 5 HOUR');
        $cron = $this->c->get(PromemoriaPrenotazioni::class);

        $cron->inviaPromemoria();
        self::assertSame(1, $this->quanteA('ugo@x.it', 'Hai riconsegnato il mezzo? Doblò'), 'la prima volta parte');
        $cron->inviaPromemoria();
        self::assertSame(1, $this->quanteA('ugo@x.it', 'Hai riconsegnato il mezzo'), 'nello stesso giorno non se ne manda un\'altra');

        $this->db->esegui("UPDATE prenotazioni_risorse SET riconsegna_avviso_il = CURDATE() - INTERVAL 1 DAY WHERE codice = 'RS-C1'");
        $cron->inviaPromemoria();
        self::assertSame(2, $this->quanteA('ugo@x.it', 'Hai riconsegnato il mezzo'), 'il giorno dopo ne parte un\'altra');
        self::assertStringContainsString('prenotazione_mezzo.php?c=RS-C1', json_encode($this->mailer->inviate[0], JSON_UNESCAPED_SLASHES) ?: '', 'il link porta alla scheda del mezzo');

        $this->db->esegui("UPDATE prenotazioni_risorse SET riconsegnata_il = NOW(), riconsegna_avviso_il = NULL WHERE codice = 'RS-C1'");
        $cron->inviaPromemoria();
        self::assertSame(2, $this->quanteA('ugo@x.it', 'Hai riconsegnato il mezzo'), 'riconsegnato: basta email');
    }

    private function quanteA(string $a, string $oggetto): int
    {
        return count(array_filter($this->mailer->inviate, static fn (array $m): bool => $m['a'] === $a && str_contains($m['oggetto'], $oggetto)));
    }

    // ───────────────────────────── La pagina ─────────────────────────────


    public function testLaVedonoChiHaPrenotatoEChiGestisceGliAltriHannoLo403(): void
    {
        $c = $this->inserisci(4, '2026-12-05 09:30:00', '2026-12-06 18:00:00', 'RS-PAG');
        $laser = 'RS-LASER2';
        $this->db->esegui("INSERT INTO prenotazioni_risorse (risorsa_id, utente_id, nome, cognome, email, inizio, fine, motivo, stato, codice) VALUES (?, 4, 'Ugo', 'Estraneo', 'ugo@x.it', '2026-12-05 09:30:00', '2026-12-05 10:30:00', 'x', 'confermata', ?)", [$this->ris['Laser'], $laser]);

        $suo = $this->pagina(4, $c);
        self::assertSame(200, $suo->codice());
        self::assertStringContainsString('Ho ritirato il mezzo', $suo->corpo());
        self::assertStringContainsString('Ho riconsegnato il mezzo', $suo->corpo());
        self::assertStringContainsString('name="csrf_token"', $suo->corpo());
        self::assertSame(200, $this->pagina(2, $c)->codice(), 'chi gestisce l\'area');
        self::assertSame(200, $this->pagina(1, $c)->codice(), 'l\'amministratrice');
        self::assertSame(403, $this->pagina(6, $c)->codice(), 'un estraneo');
        self::assertSame(403, $this->pagina(3, $c)->codice(), 'il referente di un altro laboratorio');
        self::assertSame(403, $this->pagina(4, 'RS-NONCE')->codice(), 'un codice che non c\'è');
        self::assertSame(403, $this->pagina(4, $laser)->codice(), 'la prenotazione di una risorsa a orario non è di un mezzo');
        $fuori = $this->pagina(null, $c);
        self::assertSame(302, $fuori->codice(), 'non collegato: al login');
        self::assertStringContainsString('saml_login.php?redirect=', (string) $fuori->intestazione('Location'));
    }

    public function testLaPaginaDiceAChePuntoESiAggiornaDopoIlRitiro(): void
    {
        $c = $this->inserisci(4, '2026-12-05 09:30:00', '2026-12-06 18:00:00', 'RS-GIRO');

        self::assertStringContainsString('Da ritirare', $this->pagina(4, $c)->corpo());
        $r = $this->pagina(4, $c, 'POST', ['azione' => 'ritira']);
        self::assertSame(303, $r->codice());
        self::assertSame('prenotazione_mezzo.php?c=RS-GIRO', $r->intestazione('Location'));
        self::assertSame('2026-12-05 09:00:00', $this->prenotazioneDi($c)['ritirata_il']);
        self::assertSame(1, (int) $this->db->valore("SELECT COUNT(*) FROM log_attivita WHERE azione = 'Mezzo: ritiro segnato' AND utente_id = 4"), 'resta nel registro');
        $dopo = $this->pagina(4, $c);
        self::assertStringContainsString('In corso: il mezzo è con te', $dopo->corpo());
        self::assertStringNotContainsString('Ho ritirato il mezzo', $dopo->corpo(), 'non si ritira due volte');
    }

    public function testUnMezzoRitiratoNonSiAnnullaPiuNemmenoDaChiGestisce(): void
    {
        $c = $this->inserisci(4, '2026-12-05 09:30:00', '2026-12-06 18:00:00', 'RS-NOANN');

        self::assertStringContainsString('Annulla la prenotazione', $this->pagina(2, $c)->corpo(), 'prima del ritiro chi gestisce può annullare');
        self::assertNull($this->mezzo()->ritira($this->utente(4), $c));
        self::assertStringNotContainsString('Annulla la prenotazione', $this->pagina(2, $c)->corpo(), 'dopo il ritiro no');
        $this->pagina(2, $c, 'POST', ['azione' => 'annulla', 'motivo' => 'prova']);
        self::assertSame('confermata', $this->prenotazioneDi($c)['stato'], 'nemmeno con un POST a mano');
    }

    public function testLaRiconsegnaDallaPaginaConKmEdErrori(): void
    {
        $c = $this->inserisci(4, '2026-12-03 08:00:00', '2026-12-04 18:00:00', 'RS-GIRO2', 'confermata', '2026-12-03 08:05:00');

        $male = $this->pagina(4, $c, 'POST', ['azione' => 'riconsegna', 'km' => 'molti']);
        self::assertSame(422, $male->codice());
        self::assertStringContainsString('Scrivi i km che leggi sul contachilometri', $male->corpo());
        self::assertStringContainsString('value="molti"', $male->corpo(), 'il modulo riporta quello che era scritto');
        self::assertNull($this->prenotazioneDi($c)['riconsegnata_il']);

        $bene = $this->pagina(4, $c, 'POST', ['azione' => 'riconsegna', 'km' => '4321']);
        self::assertSame(303, $bene->codice());
        self::assertSame(4321, (int) $this->prenotazioneDi($c)['km_riconsegna']);
        self::assertStringContainsString('Riconsegna segnata', $this->c->get(Flash::class)->html());
        self::assertStringContainsString('Riconsegnato', $this->pagina(4, $c)->corpo());
        self::assertSame(422, $this->pagina(4, $c, 'POST', ['azione' => 'qualcosa'])->codice(), 'un\'azione che non c\'è');
    }

    public function testUnEstraneoNonRitiraNeRiconsegnaConUnPostAMano(): void
    {
        $c = $this->inserisci(4, '2026-12-05 09:30:00', '2026-12-06 18:00:00', 'RS-POST');

        self::assertSame(403, $this->pagina(6, $c, 'POST', ['azione' => 'ritira'])->codice());
        self::assertSame(403, $this->pagina(6, $c, 'POST', ['azione' => 'riconsegna', 'km' => '10'])->codice());
        self::assertNull($this->prenotazioneDi($c)['ritirata_il']);
        self::assertNull($this->prenotazioneDi($c)['riconsegnata_il']);
    }

    public function testIlNucleoPretendeIlTokenPrimaDiCostruireLaPagina(): void
    {
        $rotta = array_values(array_filter(Rotte::elenco(), static fn (Rotta $x): bool => $x->percorso === 'prenotazione_mezzo'));
        self::assertCount(1, $rotta, 'la rotta c\'è nella tabella');
        $sempreSi = new class implements ControlloAccesso {
            public function verifica(Rotta $rotta, Richiesta $richiesta): bool|Risposta
            {
                return true;   // l'accesso lo decide la pagina: qui si prova il token
            }
        };
        $nucleo = new Nucleo($this->c, $rotta, $sempreSi, $this->csrf(), $this->c->get(Flash::class), RADICE_SITO);
        $c = $this->inserisci(4, '2026-12-05 09:30:00', '2026-12-06 18:00:00', 'RS-NUC');
        $this->sessione->dati = ['utente_id' => 4];

        $guscio = $nucleo->trovaPerFile(RADICE_SITO . '/pagine/prenotazione_mezzo.php');   // la strada del guscio: Nucleo::serviFile(__FILE__)
        self::assertNotNull($guscio, 'il guscio pagine/prenotazione_mezzo.php ha la sua rotta');
        $senza = $nucleo->serviRotta($guscio, Richiesta::finta('POST', '/prenotazione_mezzo.php', ['c' => $c], ['azione' => 'ritira', 'c' => $c]));
        $sbagliato = $nucleo->serviRotta($guscio, Richiesta::finta('POST', '/prenotazione_mezzo.php', ['c' => $c], ['azione' => 'ritira', 'c' => $c, 'csrf_token' => 'sbagliato']));
        self::assertSame(403, $senza->codice());
        self::assertSame(403, $sbagliato->codice());
        self::assertNull($this->prenotazioneDi($c)['ritirata_il'], 'senza il token giusto non cambia niente');

        $buono = $nucleo->serviRotta($guscio, Richiesta::finta('POST', '/prenotazione_mezzo.php', ['c' => $c], ['azione' => 'ritira', 'c' => $c, 'csrf_token' => $this->csrf()->token()]));
        self::assertSame(303, $buono->codice());
        self::assertNotNull($this->prenotazioneDi($c)['ritirata_il']);
    }

    public function testLaRottaHaUnGuscio(): void
    {
        self::assertContains('prenotazione_mezzo', array_map(static fn (Rotta $x): string => $x->percorso, Rotte::elenco()));
        self::assertStringContainsString('Nucleo::serviFile', (string) file_get_contents(RADICE_SITO . '/pagine/prenotazione_mezzo.php'));
    }
}
