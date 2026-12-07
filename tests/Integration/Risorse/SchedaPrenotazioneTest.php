<?php

declare(strict_types=1);

namespace Tests\Integration\Risorse;

use App\Risorse\ServizioSchedaPrenotazione;

/**
 * La scheda di una prenotazione a orario (R9, prenotazione_risorsa.php): chi la vede e chi no, che cosa mostra (motivo, campioni, servizi, risposte, cronologia),
 * Approva / Rifiuta (motivo obbligatorio) / Annulla solo da lì e solo a chi spetta (anche con un POST fatto a mano), la serie, il rimando dei mezzi, i pulsanti Approva e
 * Rifiuta nella scheda dei mezzi, le email con il link alla scheda e il motivo del rifiuto, e il fatto che negli elenchi non c'è più niente che approvi.
 * «Oggi» = sabato 05/12/2026, ore 09:00. Persone: Ugo (4) prenota, Maria (7) è un'estranea, Gino (2) gestisce l'area 1, Ada (1) è amministratrice, Rita (3) è referente
 * del Microscopio SENZA il permesso di approvare, Gea (5) gestisce l'area 2.
 */
final class SchedaPrenotazioneTest extends MezzoPaginaBase
{
    /** Una prenotazione del Microscopio (area 1) scritta nel database: ritorna il codice. */
    private function scrivi(int $utente, string $codice, string $stato = 'da_approvare', string $inizio = '2026-12-09 10:00:00', string $fine = '2026-12-09 11:00:00', ?string $serie = null, string $risorsa = 'Microscopio'): string
    {
        $u = $this->utente($utente);
        $this->db->esegui(
            'INSERT INTO prenotazioni_risorse (risorsa_id, utente_id, nome, cognome, email, inizio, fine, motivo, stato, codice, serie, creata_il) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$this->ris[$risorsa], $utente, $u['nome'], $u['cognome'], strtolower((string) $u['email']), $inizio, $fine, 'Analisi dei campioni', $stato, $codice, $serie, '2026-12-04 15:30:00']
        );

        return $codice;
    }

    private function stato(string $codice): string
    {
        return (string) $this->prenotazioneDi($codice)['stato'];
    }

    /** @return list<array{a: string, oggetto: string, corpo: string, colore: ?string, allegati: array<int, mixed>}> */
    private function email(string $a): array
    {
        return array_values(array_filter($this->mailer->inviate, static fn (array $m): bool => $m['a'] === $a));
    }

    // ───────────────────────────── Chi la vede ─────────────────────────────

    public function testLaVedonoChiHaPrenotatoEChiGestisceGliAltriTrovanoLoStesso403(): void
    {
        $c = $this->scrivi(4, 'RS-SCHEDA');
        foreach ([4 => 'chi ha prenotato', 2 => 'il gestore dell\'area', 1 => 'l\'amministratrice', 3 => 'il referente'] as $uid => $chi) {
            self::assertSame(200, $this->paginaScheda($uid, $c)->codice(), $chi);
        }
        foreach ([7 => 'un\'estranea', 5 => 'il gestore di un\'altra area'] as $uid => $chi) {
            self::assertSame(403, $this->paginaScheda($uid, $c)->codice(), $chi);
        }
        $nonCollegato = $this->paginaScheda(null, $c);
        self::assertSame(302, $nonCollegato->codice());
        self::assertStringContainsString('saml_login.php?redirect=', (string) $nonCollegato->intestazione('Location'));
        $nessuna = $this->paginaScheda(7, 'RS-NONCISONO');
        self::assertSame(403, $nessuna->codice());
        self::assertSame($this->paginaScheda(7, $c)->corpo(), $nessuna->corpo(), 'un codice che non c\'è e uno che non si può vedere dicono la stessa cosa');
    }

    public function testUnAltroConducenteConEmailVerificataLaVedeMaNonDecide(): void
    {
        $c = $this->scrivi(4, 'RS-CONDUC');
        $this->db->esegui('UPDATE prenotazioni_risorse SET co_conducenti_json = ? WHERE codice = ?', [json_encode([['nome' => 'Maria Autista', 'persona_id' => null, 'email' => 'maria@x.it']]), $c]);

        $r = $this->paginaScheda(7, $c);
        self::assertSame(200, $r->codice());
        self::assertStringContainsString('Sei uno dei conducenti', $r->corpo());
        self::assertStringNotContainsString('name="azione"', $r->corpo(), 'niente pulsanti');
        self::assertSame(422, $this->paginaScheda(7, $c, 'POST', ['azione' => 'approva'])->codice());
        self::assertSame('da_approvare', $this->stato($c));
    }

    public function testLaSchedaMostraTuttoQuelloCheServe(): void
    {
        $c = $this->scrivi(4, 'RS-DATI');
        $id = (int) $this->prenotazioneDi($c)['id'];
        $this->db->esegui('UPDATE prenotazioni_risorse SET numero_campioni = 12, risposte_json = ? WHERE id = ?', [json_encode([['etichetta' => 'Progetto', 'valore' => 'Acque di falda <b>2026</b>']]), $id]);
        $this->db->esegui("INSERT INTO risorse_servizi_scelti (prenotazione_id, servizio_id, nome, quantita, giorni_stimati) VALUES (?, NULL, 'Analisi XRF', 12, 7)", [$id]);

        $r = $this->paginaScheda(2, $c);
        $html = $r->corpo();
        self::assertSame(200, $r->codice());
        foreach (['Microscopio', 'Analisi dei campioni', 'Ugo Estraneo', 'ugo@x.it', 'Da approvare', 'Analisi XRF', '×12', 'circa 7 giorni lavorativi', 'fino a 7 giorni lavorativi', 'Prenotazione inviata da Ugo Estraneo'] as $atteso) {
            self::assertStringContainsString($atteso, $html, $atteso);
        }
        self::assertMatchesRegularExpression('/id="pr-campioni">12</', $html);
        self::assertStringContainsString('Acque di falda &lt;b&gt;2026&lt;/b&gt;', $html, 'le risposte escono escapate');
        self::assertStringNotContainsString('<b>2026</b>', $html);
        // chi ha prenotato vede la sua scheda ma non la propria email scritta come dato di contatto
        self::assertStringNotContainsString('(ugo@x.it)', $this->paginaScheda(4, $c)->corpo());
    }

    // ───────────────────────────── Si decide solo dalla scheda ─────────────────────────────

    public function testApprovaDallaSchedaAvvisaChiHaPrenotatoERestaNellaCronologia(): void
    {
        $c = $this->scrivi(4, 'RS-APPR');
        $r = $this->paginaScheda(2, $c, 'POST', ['azione' => 'approva', 'motivo' => 'Portare il camice']);
        self::assertSame(303, $r->codice());
        self::assertSame('prenotazione_risorsa.php?c=RS-APPR', $r->intestazione('Location'));
        self::assertSame('confermata', $this->stato($c));
        self::assertSame('Portare il camice', $this->prenotazioneDi($c)['nota_gestore'],'la nota dell\'approvazione, se c\'è, resta');
        $mail = $this->email('ugo@x.it');
        self::assertCount(1, $mail);
        self::assertSame('Prenotazione approvata: Microscopio', $mail[0]['oggetto']);

        $html = $this->paginaScheda(2, $c)->corpo();
        self::assertStringContainsString('Approvata da Gino Gestore', $html, 'la cronologia legge la riga scritta nella tabella dei messaggi');
        self::assertStringContainsString('Confermata', $html);
        self::assertSame(1, (int) $this->db->valore("SELECT COUNT(*) FROM log_attivita WHERE azione = 'Prenotazione risorsa: approvata' AND dettagli_json LIKE '%RS-APPR%'"));
    }

    public function testChiHaPrenotatoNonPuoApprovareNeRifiutareNemmenoConUnPostAMano(): void
    {
        $c = $this->scrivi(4, 'RS-DABE');
        foreach (['approva', 'rifiuta'] as $azione) {
            $r = $this->paginaScheda(4, $c, 'POST', ['azione' => $azione, 'motivo' => 'Voglio così']);
            self::assertSame(422, $r->codice(), $azione);
        }
        self::assertSame('da_approvare', $this->stato($c));
        self::assertSame([], $this->email('ugo@x.it'));
        // un estraneo non arriva nemmeno al servizio
        self::assertSame(403, $this->paginaScheda(7, $c, 'POST', ['azione' => 'approva'])->codice());
        self::assertSame('Questa prenotazione non è tua.', $this->c->get(ServizioSchedaPrenotazione::class)->esegui($this->utente(7), $c, 'approva')[0]);
        self::assertSame('da_approvare', $this->stato($c));
    }

    public function testIlRifiutoChiedeIlMotivoEIlMotivoVaNellEmail(): void
    {
        $c = $this->scrivi(4, 'RS-RIF');
        $senza = $this->paginaScheda(2, $c, 'POST', ['azione' => 'rifiuta', 'motivo' => '   ']);
        self::assertSame(422, $senza->codice());
        self::assertStringContainsString('Scrivi il motivo del rifiuto', $senza->corpo());
        self::assertSame('da_approvare', $this->stato($c));
        self::assertSame([], $this->email('ugo@x.it'));

        $r = $this->paginaScheda(2, $c, 'POST', ['azione' => 'rifiuta', 'motivo' => 'Strumento fermo fino a gennaio']);
        self::assertSame(303, $r->codice());
        self::assertSame('rifiutata', $this->stato($c));
        self::assertSame('Strumento fermo fino a gennaio', $this->prenotazioneDi($c)['nota_gestore']);
        $mail = $this->email('ugo@x.it');
        self::assertCount(1, $mail);
        self::assertStringContainsString('Strumento fermo fino a gennaio', $mail[0]['corpo']);
        self::assertStringContainsString('Rifiutata da Gino Gestore', $this->paginaScheda(2, $c)->corpo());
        self::assertStringContainsString('Motivo: «Strumento fermo fino a gennaio»', $this->paginaScheda(2, $c)->corpo());
        // già decisa: non si rifiuta due volte
        self::assertSame(422, $this->paginaScheda(2, $c, 'POST', ['azione' => 'rifiuta', 'motivo' => 'Ancora'])->codice());
    }

    public function testChiHaPrenotatoAnnullaFinoAlInizioEIGestoriNeSonoAvvisati(): void
    {
        $c = $this->scrivi(4, 'RS-ANNU', 'confermata');
        $r = $this->paginaScheda(4, $c, 'POST', ['azione' => 'annulla']);
        self::assertSame(303, $r->codice());
        self::assertSame('annullata', $this->stato($c));
        self::assertStringContainsString('Annullata da Ugo Estraneo', $this->paginaScheda(4, $c)->corpo());
        self::assertNotSame([], $this->email('gestore@x.it') + $this->email('rita@x.it') + $this->email('admin@x.it'), 'chi gestisce la risorsa riceve l\'avviso');

        // a prenotazione cominciata (oggi alle 09:00: è già l'ora) chi ha prenotato non annulla più
        $in_corso = $this->scrivi(4, 'RS-INCORSO', 'confermata', '2026-12-05 08:00:00', '2026-12-05 12:00:00');
        self::assertStringNotContainsString('value="annulla"', $this->paginaScheda(4, $in_corso)->corpo(), 'niente pulsante Annulla (resta la casella dei messaggi)');
        self::assertSame(422, $this->paginaScheda(4, $in_corso, 'POST', ['azione' => 'annulla'])->codice());
        self::assertSame('confermata', $this->stato($in_corso));
        // …ma chi gestisce sì, con una nota che arriva nell'email
        self::assertSame(303, $this->paginaScheda(2, $in_corso, 'POST', ['azione' => 'annulla', 'motivo' => 'Guasto'])->codice());
        self::assertSame('annullata', $this->stato($in_corso));
        self::assertStringContainsString('Guasto', $this->email('ugo@x.it')[0]['corpo']);
        // una prenotazione finita non si tocca da nessuno
        $finita = $this->scrivi(4, 'RS-FINITA', 'confermata', '2026-12-01 10:00:00', '2026-12-01 11:00:00');
        self::assertSame(422, $this->paginaScheda(1, $finita, 'POST', ['azione' => 'annulla'])->codice());
    }

    public function testIlReferenteSenzaPermessoVedeLaSchedaMaNonDecideConPermessoSi(): void
    {
        $c = $this->scrivi(4, 'RS-RITA');
        $r = $this->paginaScheda(3, $c);
        self::assertSame(200, $r->codice());
        self::assertStringContainsString('la fa un altro responsabile', $r->corpo());
        foreach (['approva', 'rifiuta', 'annulla'] as $azione) {
            self::assertStringNotContainsString('value="' . $azione . '"', $r->corpo(), "niente pulsante $azione");
        }
        self::assertSame(422, $this->paginaScheda(3, $c, 'POST', ['azione' => 'approva'])->codice());
        self::assertSame('da_approvare', $this->stato($c));

        $this->db->esegui('UPDATE risorse_responsabili SET puo_approvare = 1 WHERE email = ?', ['rita@x.it']);
        self::assertStringContainsString('value="approva"', $this->paginaScheda(3, $c)->corpo());
        self::assertSame(303, $this->paginaScheda(3, $c, 'POST', ['azione' => 'approva'])->codice());
        self::assertSame('confermata', $this->stato($c));
    }

    public function testTuttaLaSerieSiDecideInUnaVoltaSola(): void
    {
        foreach ([1 => '2999-03-01', 2 => '2999-03-08', 3 => '2999-03-15'] as $n => $giorno) {
            $this->scrivi(4, "RS-SER$n", 'da_approvare', "$giorno 10:00:00", "$giorno 11:00:00", 'SERIE001');
        }
        $html = $this->paginaScheda(2, 'RS-SER1')->corpo();
        self::assertStringContainsString('Vale per tutta la serie (ci sono altre 2 prenotazioni ancora aperte)', $html);
        self::assertStringNotContainsString('Vale per tutta la serie', $this->paginaScheda(4, 'RS-SER1')->corpo(), 'chi ha prenotato annulla solo la sua');

        self::assertSame(303, $this->paginaScheda(2, 'RS-SER1', 'POST', ['azione' => 'approva', 'tutta_serie' => '1'])->codice());
        foreach (['RS-SER1', 'RS-SER2', 'RS-SER3'] as $c) {
            self::assertSame('confermata', $this->stato($c), $c);
        }
        // senza la casella, solo quella
        $this->scrivi(4, 'RS-SOLA1', 'da_approvare', '2999-04-01 10:00:00', '2999-04-01 11:00:00', 'SERIE002');
        $this->scrivi(4, 'RS-SOLA2', 'da_approvare', '2999-04-08 10:00:00', '2999-04-08 11:00:00', 'SERIE002');
        $this->paginaScheda(2, 'RS-SOLA1', 'POST', ['azione' => 'rifiuta', 'motivo' => 'No']);
        self::assertSame('rifiutata', $this->stato('RS-SOLA1'));
        self::assertSame('da_approvare', $this->stato('RS-SOLA2'));
    }

    // ───────────────────────────── I mezzi ─────────────────────────────

    public function testUnMezzoRimandaAllaSchedaDelViaggioSoloAChiLoPuoVedere(): void
    {
        $c = $this->inserisci(4, '2026-12-09 09:00:00', '2026-12-10 18:00:00', 'RS-MEZZO');
        $r = $this->paginaScheda(4, $c);
        self::assertSame(302, $r->codice());
        self::assertSame('prenotazione_mezzo.php?c=RS-MEZZO', $r->intestazione('Location'));
        self::assertSame(302, $this->paginaScheda(2, $c)->codice());
        // un estraneo non scopre che esiste: 403 come per ogni altro codice
        self::assertSame(403, $this->paginaScheda(7, $c)->codice());
    }

    public function testNellaSchedaDelMezzoChiGestisceApprovaERifiutaChiHaPrenotatoNo(): void
    {
        $c = $this->inserisci(4, '2026-12-09 09:00:00', '2026-12-10 18:00:00', 'RS-MZ1', 'da_approvare');
        $ugo = $this->pagina(4, $c)->corpo();
        self::assertStringNotContainsString('value="approva"', $ugo);
        self::assertStringContainsString('value="annulla"', $ugo, 'chi ha prenotato annulla, finché il mezzo non è ritirato');
        $gino = $this->pagina(2, $c)->corpo();
        self::assertStringContainsString('value="approva"', $gino);
        self::assertStringContainsString('value="rifiuta"', $gino);

        self::assertSame(422, $this->pagina(4, $c, 'POST', ['azione' => 'approva'])->codice(), 'un POST a mano di chi ha prenotato');
        self::assertSame('da_approvare', $this->stato($c));
        $senza = $this->pagina(2, $c, 'POST', ['azione' => 'rifiuta', 'motivo' => '']);
        self::assertSame(422, $senza->codice());
        self::assertStringContainsString('Scrivi il motivo del rifiuto', $senza->corpo());
        self::assertSame(303, $this->pagina(2, $c, 'POST', ['azione' => 'approva'])->codice());
        self::assertSame('confermata', $this->stato($c));
        self::assertSame('Prenotazione approvata: Doblò', $this->email('ugo@x.it')[0]['oggetto']);

        $d = $this->inserisci(4, '2026-12-11 09:00:00', '2026-12-12 18:00:00', 'RS-MZ2', 'da_approvare');
        self::assertSame(303, $this->pagina(1, $d, 'POST', ['azione' => 'rifiuta', 'motivo' => 'Il Doblò è in officina'])->codice());
        self::assertSame('rifiutata', $this->stato($d));
        self::assertStringContainsString('Il Doblò è in officina', $this->email('ugo@x.it')[1]['corpo']);
        self::assertStringContainsString('Il Doblò è in officina', $this->pagina(4, $d)->corpo(), 'la nota si legge anche nella scheda del viaggio');
    }

    public function testUnEstraneoNonDecideNellaSchedaDelMezzo(): void
    {
        $c = $this->inserisci(4, '2026-12-09 09:00:00', '2026-12-10 18:00:00', 'RS-MZ3', 'da_approvare');
        self::assertSame(403, $this->pagina(7, $c, 'POST', ['azione' => 'approva'])->codice());
        self::assertSame(403, $this->pagina(5, $c, 'POST', ['azione' => 'approva'])->codice(), 'il gestore di un\'altra area');
        self::assertSame('da_approvare', $this->stato($c));
    }

    // ───────────────────────────── Email, elenchi, «Cose da fare» ─────────────────────────────

    public function testLEmailDaApprovarePortaAllaSchedaPerTuttiIDestinatari(): void
    {
        $this->db->esegui('UPDATE risorse_responsabili SET puo_approvare = 1 WHERE email = ?', ['rita@x.it']);
        $this->db->esegui("UPDATE risorse SET approvazione = 1, email_notifiche = 'laboratorio@x.it' WHERE id = ?", [$this->ris['Microscopio']]);
        $c = $this->scrivi(4, 'RS-MAIL');
        $p = $this->repo()->prenotazione($c);
        $this->c->get(\App\Risorse\NotificheRisorse::class)->notificaGestori($p, 'nuova', 1);

        self::assertNotSame([], $this->email('rita@x.it'), 'il referente');
        self::assertNotSame([], $this->email('laboratorio@x.it'), 'l\'indirizzo della risorsa');
        foreach ([$this->email('rita@x.it')[0], $this->email('laboratorio@x.it')[0]] as $m) {
            self::assertStringContainsString('https://portale.test/eventi/prenotazione_risorsa.php?c=RS-MAIL', $m['corpo']);
            self::assertStringNotContainsString('risorse_responsabile.php', $m['corpo']);
            self::assertStringNotContainsString('admin/prenotazioni_risorse.php', $m['corpo']);
        }
    }

    public function testNegliElenchiNonCEPiuNienteCheApprovi(): void
    {
        $radice = dirname(__DIR__, 3);
        $pannello = (string) file_get_contents($radice . '/admin/prenotazioni_risorse.php');
        $mie = (string) file_get_contents($radice . '/pagine/risorse_responsabile.php');
        foreach (['azione_pren', 'cambia_stato_prenotazione_risorsa', 'name="decidi"', 'value="approva"', 'value="rifiuta"'] as $vietato) {
            self::assertStringNotContainsString($vietato, $pannello, "admin/prenotazioni_risorse.php: $vietato");
            self::assertStringNotContainsString($vietato, $mie, "risorse_responsabile.php: $vietato");
        }
        self::assertStringNotContainsString("\$_POST['decidi']", $mie);
        self::assertStringContainsString('prenotazione_risorsa.php?c=', $pannello);
        self::assertStringContainsString('prenotazione_risorsa.php?c=', $mie);
        self::assertStringNotContainsString('function decidi', (string) file_get_contents($radice . '/src/Risorse/ServizioResponsabiliRisorse.php'), 'una strada in meno per approvare senza la scheda');
    }

    public function testLaCronologiaVieneDallaTabellaDeiMessaggiSoloPerQuellaPrenotazione(): void
    {
        $a = $this->scrivi(4, 'RS-CRO1');
        $b = $this->scrivi(4, 'RS-CRO2');
        $this->paginaScheda(2, $a, 'POST', ['azione' => 'approva']);
        $servizio = $this->c->get(ServizioSchedaPrenotazione::class);
        // una riga di registro che parla di un'altra azione sulla stessa prenotazione NON entra più nella cronologia (prima la trovava con LIKE sul codice)
        $this->db->esegui("INSERT INTO log_attivita (utente_id, azione, dettagli_json) VALUES (2, 'Prenotazione risorsa: rifiutata', ?)", ['{"Codice":"RS-CRO1","Motivo":"solo nel registro"}']);
        self::assertSame(1, (int) $this->db->valore('SELECT COUNT(*) FROM prenotazioni_risorse_messaggi WHERE prenotazione_id = ?', [$servizio->perCodice($a)['id']]), 'una riga automatica per l\'approvazione');

        $testi = array_column($servizio->cronologia($servizio->perCodice($a) ?? []), 'testo');
        self::assertCount(2, $testi, 'inviata + approvata');
        self::assertSame('Prenotazione inviata da Ugo Estraneo.', $testi[0]);
        self::assertSame('Approvata da Gino Gestore.', $testi[1]);
        self::assertCount(1, $servizio->cronologia($servizio->perCodice($b) ?? []), 'l\'altra ha solo l\'invio');
    }

    // ───────────────────────────── R13: l'ordine della scheda ─────────────────────────────

    /** Un'espressione che trova i pezzi nell'ordine dato (ognuno dopo il precedente). @param list<string> $pezzi */
    private static function inOrdine(array $pezzi): string
    {
        return '~' . implode('.*', array_map(static fn (string $p): string => preg_quote($p, '~'), $pezzi)) . '~s';
    }

    public function testLaSchedaHaPrimaLaPrenotazionePoiCosaPuoiFarePoiIMessaggiInFondo(): void
    {
        $c = $this->scrivi(4, 'RS-ORDINE');

        $gino = $this->paginaScheda(2, $c)->corpo();
        self::assertMatchesRegularExpression(self::inOrdine(['id="pr-dati">La prenotazione', 'id="pr-stato"', 'Prenotata da', 'id="titolo-azioni">Cosa puoi fare', 'id="modifica"',
            'value="approva"', 'value="rifiuta"', 'value="annulla"', 'id="messaggi"', 'id="prTesto"']), $gino, 'stato e dati, poi Modifica, Approva, Rifiuta, Annulla, poi i messaggi');
        self::assertStringNotContainsString('A che punto siamo', $gino, 'lo stato sta in cima alla prenotazione, non in una scheda a sé');
        self::assertMatchesRegularExpression('~<details class="card border-0 shadow-sm">~', $gino, 'il modulo di modifica parte chiuso');
        self::assertSame(1, substr_count($gino, 'id="messaggi"'));
        self::assertLessThan(strpos($gino, 'id="messaggi"'), strrpos($gino, '<section'), 'dopo i messaggi non c\'è un\'altra sezione');
        self::assertMatchesRegularExpression('~<script nonce="[^"]+">\s*\(function \(\) \{\s*function vai\(\) \{ var t = document.getElementById\(\'prTesto\'\); if \(t && location.hash === \'#messaggi\'\)~', $gino,
            'con …#messaggi il cursore va nella casella (script col nonce)');

        $ugo = $this->paginaScheda(4, $c)->corpo();
        self::assertMatchesRegularExpression(self::inOrdine(['id="pr-dati">La prenotazione', 'Prenotata da', 'id="titolo-azioni">Cosa puoi fare', 'value="annulla"', 'id="messaggi"']), $ugo);
        self::assertStringNotContainsString('id="modifica"', $ugo, 'chi ha prenotato vede solo Annulla');
        self::assertStringNotContainsString('value="approva"', $ugo);

        // un messaggio riporta alla sezione dei messaggi
        self::assertSame('prenotazione_risorsa.php?c=RS-ORDINE#messaggi', $this->paginaScheda(4, $c, 'POST', ['azione' => 'messaggio', 'testo' => 'Ci vediamo lì'])->intestazione('Location'));
    }

    public function testNellaSchedaDelMezzoCosaPuoiFareVieneDopoIDatiEIMessaggiInFondo(): void
    {
        $c = $this->inserisci(4, '2026-12-09 09:00:00', '2026-12-10 18:00:00', 'RS-MZORD', 'da_approvare');
        $this->db->esegui('UPDATE prenotazioni_risorse SET nota_gestore = ? WHERE codice = ?', ['Chiavi in portineria', $c]);

        $gino = $this->pagina(2, $c)->corpo();
        self::assertMatchesRegularExpression(self::inOrdine(['id="mz-punto">La prenotazione', 'Chiavi in portineria', 'Prenotata da', 'id="titolo-azioni">Cosa puoi fare', 'id="modifica"',
            'value="approva"', 'value="rifiuta"', 'value="annulla"', 'id="messaggi"']), $gino, 'nota in cima, dati, poi Modifica, Approva, Rifiuta, Annulla, poi i messaggi');
        self::assertStringNotContainsString('A che punto siamo', $gino);
        self::assertLessThan(strpos($gino, 'id="messaggi"'), strrpos($gino, '<section'), 'i messaggi sono l\'ultima sezione, anche dopo ritiro e diario');
    }
}
