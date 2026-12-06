<?php

declare(strict_types=1);

namespace Tests\Integration\Risorse;

use App\Risorse\AllegatiRichieste;
use App\Risorse\ServizioRichieste;

/**
 * ServizioRichieste (R4a) con database e posta finti: la richiesta si crea (campi personalizzati, allegato), il ciclo arriva fino a «chiusa», ogni regola
 * vietata dice di no (data stimata mancante, motivo mancante, annulla da in_lavorazione, ruolo sbagliato, estraneo), e le email partono giuste e a chi
 * devono (chi scrive non riceve la propria). Utenti: Maria (7) chiede; Rita (3) è referente del Microscopio, Gino (2) gestisce l'area, Ada (1) è
 * amministratore, Ugo (4) è estraneo.
 */
final class ServizioRichiesteTest extends RichiesteBase
{
    private const CAMPI = [['etichetta' => 'Tipo di analisi', 'tipo' => 'text', 'opzioni' => '', 'obbligatorio' => true, 'aiuto' => '']];

    private function servizio(): ServizioRichieste
    {
        return $this->c->get(ServizioRichieste::class);
    }

    /** @param array<string, mixed> $extra */
    private function modulo(array $extra = []): array
    {
        return $extra + ['titolo' => 'Analisi XRF di 6 campioni', 'numero_campioni' => '6', 'descrizione' => 'Rocce da analizzare', 'campo_c1' => 'XRF'];
    }

    /** Maria invia una richiesta valida al Microscopio e ne restituisce l'id. */
    private function invia(int $chi = self::MARIA, array $extra = [], array $allegati = []): int
    {
        $this->db->esegui('UPDATE risorse SET campi_json = ? WHERE id = ?', [json_encode(self::CAMPI, JSON_UNESCAPED_UNICODE), $this->ris['Microscopio']]);
        $esito = $this->servizio()->crea($this->riga('Microscopio'), $this->utente($chi), $this->modulo($extra), $allegati);
        self::assertSame([], $esito['errori']);
        self::assertNotNull($esito['codice']);

        return (int) $this->db->valore('SELECT id FROM richieste_risorse WHERE codice = ?', [$esito['codice']]);
    }

    private function stato(int $id): string
    {
        return (string) $this->db->valore('SELECT stato FROM richieste_risorse WHERE id = ?', [$id]);
    }

    private function messaggi(int $id): int
    {
        return (int) $this->db->valore('SELECT COUNT(*) FROM richieste_risorse_messaggi WHERE richiesta_id = ?', [$id]);
    }

    public function testSiCreaConCampiPersonalizzatiEAllegato(): void
    {
        $id = $this->invia(self::MARIA, [], [$this->file('campioni.pdf')]);

        $q = $this->db->riga('SELECT * FROM richieste_risorse WHERE id = ?', [$id]);
        self::assertMatchesRegularExpression('/^RQ-[0-9A-F]{8}$/', $q['codice']);
        self::assertSame(['inviata', 'Analisi XRF di 6 campioni', 6, 'Rocce da analizzare', 7, 'maria@x.it', $this->ris['Microscopio']],
            [$q['stato'], $q['titolo'], (int) $q['numero_campioni'], $q['descrizione'], (int) $q['utente_id'], $q['email'], (int) $q['risorsa_id']]);
        self::assertSame([['Tipo di analisi', 'XRF']], \App\Risorse\ServizioCampiRisorsa::coppie($q['valori_json']), 'le risposte ai campi della risorsa');

        $righe = $this->db->righe('SELECT * FROM richieste_risorse_messaggi WHERE richiesta_id = ? ORDER BY id', [$id]);
        self::assertCount(2, $righe, 'una riga automatica «Richiesta inviata» e una per il file');
        self::assertSame(['sistema', 'inviata'], [$righe[0]['ruolo'], $righe[0]['stato_nuovo']]);
        self::assertSame(['richiedente', 'campioni.pdf'], [$righe[1]['ruolo'], $righe[1]['allegato_nome']]);
        self::assertFileExists($this->radiceFile . '/' . $righe[1]['allegato_file']);
        self::assertStringStartsWith('uploads/richieste_risorse/', $righe[1]['allegato_file']);

        self::assertSame(['rita@x.it'], $this->destinatari(), 'la nuova richiesta va al referente');
        self::assertStringContainsString('Nuova richiesta: Microscopio', $this->mailer->inviate[0]['oggetto']);
        self::assertStringContainsString('Analisi XRF di 6 campioni', $this->mailer->inviate[0]['corpo']);
        self::assertStringContainsString('richiesta_risorsa.php?c=' . $q['codice'], $this->mailer->inviate[0]['corpo'], 'il collegamento alla scheda');
        self::assertStringContainsString('Tipo di analisi', $this->mailer->inviate[0]['corpo'], 'le risposte ai campi nell\'email');
    }

    public function testSenzaTitoloCampioniValidiOCampoObbligatorioNonSiScriveNiente(): void
    {
        $this->db->esegui('UPDATE risorse SET campi_json = ? WHERE id = ?', [json_encode(self::CAMPI, JSON_UNESCAPED_UNICODE), $this->ris['Microscopio']]);
        $esito = $this->servizio()->crea($this->riga('Microscopio'), $this->utente(self::MARIA), ['titolo' => '  ', 'numero_campioni' => 'tanti', 'campo_c1' => ''], [$this->file()]);

        self::assertNull($esito['codice']);
        self::assertGreaterThanOrEqual(3, count($esito['errori']), 'tutti gli errori insieme: ' . implode(' | ', $esito['errori']));
        self::assertSame(0, (int) $this->db->valore('SELECT COUNT(*) FROM richieste_risorse'));
        self::assertSame([], glob($this->radiceFile . '/uploads/richieste_risorse/*') ?: [], 'e nessun file sul disco');
        self::assertSame([], $this->mailer->inviate);
        foreach (['0', '-3', '10000'] as $n) {
            $e = $this->servizio()->crea($this->riga('Microscopio'), $this->utente(self::MARIA), $this->modulo(['numero_campioni' => $n]));
            self::assertNull($e['codice'], "campioni = $n");
        }
    }

    public function testUnaRisorsaAOrarioONonAttivaNonRiceveRichieste(): void
    {
        $e = $this->servizio()->crea($this->riga('Laser'), $this->utente(self::MARIA), $this->modulo());
        self::assertSame(['Questa risorsa non riceve richieste.'], $e['errori']);

        $this->db->esegui('UPDATE risorse SET attiva = 0 WHERE id = ?', [$this->ris['Microscopio']]);
        $e = $this->servizio()->crea($this->riga('Microscopio'), $this->utente(self::MARIA), $this->modulo());
        self::assertSame(['Questa risorsa non riceve richieste.'], $e['errori']);
        self::assertSame(0, (int) $this->db->valore('SELECT COUNT(*) FROM richieste_risorse'));
    }

    public function testChiNonPuoPrenotareLaRisorsaNonPuoChiedere(): void
    {
        $this->db->esegui("UPDATE risorse SET accesso = 'docenti' WHERE id = ?", [$this->ris['Microscopio']]);

        $e = $this->servizio()->crea($this->riga('Microscopio'), $this->utente(self::MARIA), $this->modulo());

        self::assertSame(['Non sei abilitato a inviare richieste a questa risorsa.'], $e['errori']);
    }

    public function testUnLaboratorioARichiestaNonSiPrenotaAOrarioNeanchePerPostFattoAMano(): void
    {
        $lunedi = date('Y-m-d', (int) strtotime('monday next week')) . ' 10:00:00';   // la prima settimana prenotabile secondo l'orologio vero
        $esito = $this->c->get(\App\Risorse\ServizioRisorse::class)->prenota($this->riga('Microscopio'), $this->utente(self::MARIA), $lunedi, 1, 'prova');

        self::assertSame('Questa risorsa non si prenota a orario: invia una richiesta.', $esito['errore']);
        self::assertSame([], $esito['codici']);
        self::assertSame(0, (int) $this->db->valore('SELECT COUNT(*) FROM prenotazioni_risorse'));
        $laser = $this->c->get(\App\Risorse\ServizioRisorse::class)->prenota($this->riga('Laser'), $this->utente(self::MARIA), $lunedi, 1, 'prova');
        self::assertNull($laser['errore'], 'una risorsa a orario si prenota come sempre: ' . (string) $laser['errore']);
    }

    public function testPresaInCaricoSenzaDataODataSbagliataDaErrore(): void
    {
        $id = $this->invia();
        $s = $this->servizio();

        foreach (['', 'domani', '2026-02-30', '2026-12-04', '2029-01-01'] as $data) {
            self::assertStringContainsString('data di consegna stimata', (string) $s->azione($this->utente(3), $id, 'prendi_in_carico', ['consegna' => $data]), "data «{$data}»");
        }
        self::assertSame('inviata', $this->stato($id));
        self::assertSame(1, $this->messaggi($id), 'solo «Richiesta inviata»');

        self::assertNull($s->azione($this->utente(3), $id, 'prendi_in_carico', ['consegna' => '2026-12-05', 'nota' => 'Portare i campioni polverizzati']), 'oggi va bene');
        $q = $this->db->riga('SELECT * FROM richieste_risorse WHERE id = ?', [$id]);
        self::assertSame(['presa_in_carico', '2026-12-05', 'Rita Referente'], [$q['stato'], $q['consegna_stimata'], $q['preso_da']]);
        $righe = $this->db->righe('SELECT ruolo, testo, stato_nuovo FROM richieste_risorse_messaggi WHERE richiesta_id = ? ORDER BY id', [$id]);
        self::assertCount(3, $righe, 'inviata, presa in carico, la nota di Rita');
        self::assertSame(['sistema', 'presa_in_carico'], [$righe[1]['ruolo'], $righe[1]['stato_nuovo']]);
        self::assertStringContainsString('Presa in carico da Rita Referente. Consegna stimata: 05/12/2026.', $righe[1]['testo']);
        self::assertSame(['referente', 'Portare i campioni polverizzati'], [$righe[2]['ruolo'], $righe[2]['testo']]);
    }

    public function testIlCicloCompletoFinoAChiusaEleEmail(): void
    {
        $id = $this->invia();
        $s = $this->servizio();
        $rita = $this->utente(3);

        self::assertNull($s->azione($rita, $id, 'prendi_in_carico', ['consegna' => '2026-12-20']));
        self::assertSame('presa_in_carico', $this->stato($id));
        self::assertNull($s->azione($rita, $id, 'inizia'));
        self::assertSame('in_lavorazione', $this->stato($id));
        self::assertNull($s->azione($rita, $id, 'pronta', ['nota' => 'Risultati nella cartella condivisa']));
        self::assertSame('pronta', $this->stato($id));
        self::assertNull($s->azione($this->utente(self::MARIA), $id, 'chiudi'), 'chiude anche chi ha chiesto');
        self::assertSame('chiusa', $this->stato($id));
        self::assertNotNull($this->db->valore('SELECT chiusa_il FROM richieste_risorse WHERE id = ?', [$id]));

        self::assertSame(1, $this->quante('rita@x.it', 'Nuova richiesta'), 'ai referenti: la richiesta nuova');
        self::assertSame(1, $this->quante('maria@x.it', 'Richiesta presa in carico'));
        self::assertSame(1, $this->quante('maria@x.it', 'In lavorazione'));
        self::assertSame(1, $this->quante('maria@x.it', 'Pronta'));
        self::assertCount(4, $this->mailer->inviate, 'la chiusura non manda email');
        $presa = array_values(array_filter($this->mailer->inviate, static fn (array $m): bool => str_contains($m['oggetto'], 'presa in carico')))[0];
        self::assertStringContainsString('20/12/2026', $presa['corpo'], 'l\'email di presa in carico dice la data stimata');
        $pronta = array_values(array_filter($this->mailer->inviate, static fn (array $m): bool => str_contains($m['oggetto'], 'Pronta')))[0];
        self::assertStringContainsString('Risultati nella cartella condivisa', $pronta['corpo'], 'e la nota');

        // da chiusa non si esce
        self::assertStringContainsString('non si può più cambiare', (string) $s->azione($rita, $id, 'inizia'));
        self::assertStringContainsString('non si possono aggiungere messaggi', (string) $s->messaggio($rita, $id, 'Ancora una cosa'));
    }

    public function testRespingiVuoleIlMotivoEBastaUnReferente(): void
    {
        $id = $this->invia();
        $s = $this->servizio();

        self::assertStringContainsString('motivo', (string) $s->azione($this->utente(3), $id, 'respingi', ['motivo' => '   ']));
        self::assertSame('inviata', $this->stato($id));

        self::assertNull($s->azione($this->utente(2), $id, 'respingi', ['motivo' => 'Strumento fermo fino a settembre.']), 'anche il gestore dell\'area è referente');
        $q = $this->db->riga('SELECT * FROM richieste_risorse WHERE id = ?', [$id]);
        self::assertSame(['respinta', 'Strumento fermo fino a settembre.'], [$q['stato'], $q['motivo_rifiuto']]);
        self::assertNotNull($q['chiusa_il']);
        self::assertSame(1, $this->quante('maria@x.it', 'Richiesta respinta'));
        $m = array_values(array_filter($this->mailer->inviate, static fn (array $x): bool => str_contains($x['oggetto'], 'respinta')))[0];
        self::assertStringContainsString('Strumento fermo fino a settembre.', $m['corpo']);
    }

    public function testAnnullaDaInLavorazioneEVietatoDaInviataVaEAvvisaIReferenti(): void
    {
        $id = $this->invia();
        $s = $this->servizio();
        $maria = $this->utente(self::MARIA);
        self::assertNull($s->azione($this->utente(3), $id, 'prendi_in_carico', ['consegna' => '2026-12-20']));
        self::assertNull($s->azione($this->utente(3), $id, 'inizia'));

        self::assertStringContainsString('non è permessa', (string) $s->azione($maria, $id, 'annulla'));
        self::assertSame('in_lavorazione', $this->stato($id));

        $altra = $this->invia();
        $this->mailer->inviate = [];
        self::assertNull($s->azione($maria, $altra, 'annulla', ['nota' => 'Non mi servono più']));
        self::assertSame('annullata', $this->stato($altra));
        self::assertSame(['rita@x.it'], $this->destinatari(), 'i referenti sanno che è annullata');
        self::assertStringContainsString('Richiesta annullata', $this->mailer->inviate[0]['oggetto']);
        self::assertStringContainsString('Non mi servono più', $this->mailer->inviate[0]['corpo']);
    }

    public function testGliAltriRuoliENessunoNonPossonoFareLeAzioniDelReferente(): void
    {
        $id = $this->invia();
        $s = $this->servizio();

        self::assertStringContainsString('non è permessa', (string) $s->azione($this->utente(self::MARIA), $id, 'prendi_in_carico', ['consegna' => '2026-12-20']), 'chi ha chiesto non prende in carico');
        self::assertSame('Non puoi agire su questa richiesta.', $s->azione($this->utente(4), $id, 'prendi_in_carico', ['consegna' => '2026-12-20']), 'un estraneo non può nulla');
        self::assertSame('Non puoi agire su questa richiesta.', $s->azione($this->utente(4), $id, 'annulla'));
        self::assertSame('Non puoi agire su questa richiesta.', $s->azione($this->utente(5), $id, 'respingi', ['motivo' => 'x']), 'nemmeno il gestore di un\'altra area');
        self::assertSame('Richiesta non trovata.', $s->azione($this->utente(3), 9999, 'inizia'));
        self::assertSame('inviata', $this->stato($id));
        self::assertSame(1, $this->messaggi($id));
    }

    public function testSiAggiornaLaStimaEResteTraccia(): void
    {
        $id = $this->invia();
        $s = $this->servizio();
        $rita = $this->utente(3);
        self::assertStringContainsString('non è permessa', (string) $s->azione($rita, $id, 'aggiorna_stima', ['consegna' => '2026-12-30']), 'non da inviata');
        self::assertNull($s->azione($rita, $id, 'prendi_in_carico', ['consegna' => '2026-12-20']));
        $this->mailer->inviate = [];

        self::assertSame('La data stimata è già questa.', $s->azione($rita, $id, 'aggiorna_stima', ['consegna' => '2026-12-20']));
        self::assertNull($s->azione($rita, $id, 'aggiorna_stima', ['consegna' => '2027-01-15']));

        $q = $this->db->riga('SELECT stato, consegna_stimata FROM richieste_risorse WHERE id = ?', [$id]);
        self::assertSame(['presa_in_carico', '2027-01-15'], [$q['stato'], $q['consegna_stimata']], 'lo stato non cambia');
        $ultima = $this->db->riga('SELECT * FROM richieste_risorse_messaggi WHERE richiesta_id = ? ORDER BY id DESC LIMIT 1', [$id]);
        self::assertSame('sistema', $ultima['ruolo']);
        self::assertNull($ultima['stato_nuovo']);
        self::assertStringContainsString('Stima cambiata dal 20/12/2026 al 15/01/2027', $ultima['testo']);
        self::assertSame(['maria@x.it'], $this->destinatari());
        self::assertStringContainsString('20/12/2026', $this->mailer->inviate[0]['corpo']);
        self::assertStringContainsString('15/01/2027', $this->mailer->inviate[0]['corpo']);
    }

    public function testUnMessaggioVaAllAltraParteEChiScriveNonRiceveLaPropriaEmail(): void
    {
        $id = $this->invia();
        $s = $this->servizio();
        $this->mailer->inviate = [];

        self::assertNull($s->messaggio($this->utente(self::MARIA), $id, 'Posso portarli giovedì?'));
        self::assertSame(['rita@x.it'], $this->destinatari(), 'chi ha chiesto scrive: ai referenti');
        self::assertStringContainsString('Posso portarli giovedì?', $this->mailer->inviate[0]['corpo']);

        $this->mailer->inviate = [];
        self::assertNull($s->messaggio($this->utente(3), $id, 'Sì, giovedì mattina.', [$this->file('modulo.pdf')]));
        self::assertSame(['maria@x.it'], $this->destinatari(), 'il referente scrive: a chi ha chiesto, non a se stesso');
        self::assertStringContainsString('modulo.pdf', $this->mailer->inviate[0]['corpo']);
        $riga = $this->db->riga("SELECT * FROM richieste_risorse_messaggi WHERE richiesta_id = ? AND allegato_nome = 'modulo.pdf'", [$id]);
        self::assertSame('referente', $riga['ruolo']);

        self::assertSame('Scrivi un messaggio o allega un file.', $s->messaggio($this->utente(3), $id, '   '));
        self::assertSame('In un messaggio puoi allegare un solo file.', $s->messaggio($this->utente(3), $id, 'due', [$this->file('a.pdf'), $this->file('b.pdf')]));
        self::assertSame('Non puoi scrivere su questa richiesta.', $s->messaggio($this->utente(4), $id, 'Ciao'));
    }

    public function testNonSiRiceveLaPropriaEmailNeanchePerLeAzioni(): void
    {
        // Rita è referente e chiede anche lei: la richiesta nuova non va a lei, e la presa in carico fatta da lei non le scrive
        $id = $this->invia(3);
        self::assertSame([], $this->destinatari(), 'l\'unica referente è chi ha chiesto');
        self::assertNull($this->servizio()->azione($this->utente(3), $id, 'prendi_in_carico', ['consegna' => '2026-12-20']));
        self::assertSame([], $this->destinatari(), 'chi agisce è anche chi ha chiesto: nessuna email a se stessa');
        self::assertSame('presa_in_carico', $this->stato($id));
    }

    public function testFileNonAmmessiONonVeriSiRifiutano(): void
    {
        $this->db->esegui('UPDATE risorse SET campi_json = NULL WHERE id = ?', [$this->ris['Microscopio']]);
        $s = $this->servizio();
        $maria = $this->utente(self::MARIA);

        $e = $s->crea($this->riga('Microscopio'), $maria, $this->modulo(), [$this->file('virus.exe', 'MZ....')]);
        self::assertNull($e['codice']);
        self::assertStringContainsString('sono ammessi solo file', implode(' ', $e['errori']));
        $e = $s->crea($this->riga('Microscopio'), $maria, $this->modulo(), [$this->file('finto.pdf', 'questo non è un pdf, è solo testo')]);
        self::assertNull($e['codice'], 'un testo rinominato .pdf non passa');
        $e = $s->crea($this->riga('Microscopio'), $maria, $this->modulo(), [$this->file('immagine.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>')]);
        self::assertNull($e['codice'], 'mai SVG');
        $sei = array_map(fn (int $i): array => $this->file("c$i.pdf"), range(1, AllegatiRichieste::MAX_ALLA_CREAZIONE + 1));
        $e = $s->crea($this->riga('Microscopio'), $maria, $this->modulo(), $sei);
        self::assertNull($e['codice'], 'al massimo 5 file');
        self::assertSame(0, (int) $this->db->valore('SELECT COUNT(*) FROM richieste_risorse'));

        $csv = $s->crea($this->riga('Microscopio'), $maria, $this->modulo(), [$this->file('campioni.csv', "id;sito\n1;Sila\n2;Pollino\n")]);
        self::assertNotNull($csv['codice'], 'un csv va bene: ' . implode(' ', $csv['errori']));
    }

    public function testIlFileSiScaricaSoloSeSiVedeLaRichiesta(): void
    {
        $id = $this->invia(self::MARIA, [], [$this->file('campioni.pdf')]);
        $mid = (int) $this->db->valore("SELECT id FROM richieste_risorse_messaggi WHERE richiesta_id = ? AND allegato_file <> ''", [$id]);
        $s = $this->servizio();

        foreach ([self::MARIA, 3, 2, 1] as $chi) {
            $f = $s->allegato($this->utente($chi), $mid);
            self::assertNotNull($f, "utente $chi");
            self::assertFileExists($f[0]);
            self::assertSame('campioni.pdf', $f[1], 'si scarica col nome vero');
        }
        self::assertNull($s->allegato($this->utente(4), $mid), 'un estraneo');
        self::assertNull($s->allegato($this->utente(5), $mid), 'il gestore di un\'altra area');
        self::assertNull($s->allegato(null, $mid), 'non collegato');
        self::assertNull($s->allegato($this->utente(3), 9999), 'un file che non c\'è');
        $messaggioSenzaFile = (int) $this->db->valore("SELECT id FROM richieste_risorse_messaggi WHERE richiesta_id = ? AND allegato_file = ''", [$id]);
        self::assertNull($s->allegato($this->utente(3), $messaggioSenzaFile));
    }

    public function testGliElenchiDelleRichieste(): void
    {
        $a = $this->invia();
        $b = $this->invia();
        $this->invia(3);
        self::assertNull($this->servizio()->azione($this->utente(3), $a, 'respingi', ['motivo' => 'No']));

        self::assertCount(2, $this->servizio()->dellUtente(self::MARIA));
        self::assertCount(3, $this->servizio()->dellaRisorsa($this->ris['Microscopio']));
        self::assertCount(1, $this->servizio()->dellaRisorsa($this->ris['Microscopio'], 'respinta'));
        self::assertSame(['inviata' => 2, 'respinta' => 1], $this->servizio()->conteggi($this->ris['Microscopio']));
        self::assertSame($b, (int) $this->servizio()->dellUtente(self::MARIA)[0]['id'], 'le più recenti prima');
        self::assertNull($this->servizio()->perCodice('RQ-NONESISTE'));
    }

    public function testIRuoliDiChiGuarda(): void
    {
        $id = $this->invia();
        $q = $this->servizio()->perId($id);
        $s = $this->servizio();

        self::assertSame(['richiedente'], $s->ruoli($this->utente(self::MARIA), $q));
        self::assertSame(['referente'], $s->ruoli($this->utente(3), $q));
        self::assertSame(['referente'], $s->ruoli($this->utente(2), $q));
        self::assertSame(['referente'], $s->ruoli($this->utente(1), $q));
        self::assertSame([], $s->ruoli($this->utente(4), $q));
        self::assertSame([], $s->ruoli($this->utente(5), $q));
        self::assertSame([], $s->ruoli(null, $q));
        self::assertTrue($s->puoVedere($this->utente(3), $q));
        self::assertFalse($s->puoVedere($this->utente(4), $q));
    }

    // ───────────────────────────── R4b: elenchi, conteggi e «Le mie richieste» ─────────────────────────────

    private function inserisci(string $codice, string $stato, string $creata, int $utente = self::MARIA, string $risorsa = 'Microscopio'): void
    {
        $this->db->esegui(
            "INSERT INTO richieste_risorse (risorsa_id, utente_id, nome, cognome, email, codice, titolo, numero_campioni, stato, creata_il, aggiornata_il)
             VALUES (?, ?, 'Maria', 'Richiedente', 'maria@x.it', ?, ?, 2, ?, ?, ?)",
            [$this->ris[$risorsa], $utente, $codice, 'Titolo ' . $codice, $stato, $creata, $creata]
        );
    }

    public function testLeMieRichiesteHannoPrimaLeAperteEPoiLeConcluseLePiuRecentiPrima(): void
    {
        $this->inserisci('RQ-MIE00001', 'chiusa', '2026-11-30 10:00:00');
        $this->inserisci('RQ-MIE00002', 'inviata', '2026-11-10 10:00:00');
        $this->inserisci('RQ-MIE00003', 'pronta', '2026-11-20 10:00:00');
        $this->inserisci('RQ-MIE00004', 'respinta', '2026-12-01 10:00:00');
        $this->inserisci('RQ-MIE00005', 'inviata', '2026-12-02 10:00:00', 4);   // di Ugo

        $codici = array_column($this->servizio()->leMie(self::MARIA), 'codice');

        self::assertSame(['RQ-MIE00003', 'RQ-MIE00002', 'RQ-MIE00004', 'RQ-MIE00001'], $codici, 'le aperte (le più recenti prima) e poi le concluse; mai quelle degli altri');
        self::assertSame([], $this->servizio()->leMie(6), 'chi non ha chiesto nulla');
    }

    public function testIFiltriDellaRisorsaContanoEMostranoLeRichiesteGiuste(): void
    {
        $this->inserisci('RQ-GRP00001', 'inviata', '2026-11-01 10:00:00');
        $this->inserisci('RQ-GRP00002', 'inviata', '2026-11-02 10:00:00');
        $this->inserisci('RQ-GRP00003', 'presa_in_carico', '2026-11-03 10:00:00');
        $this->inserisci('RQ-GRP00004', 'pronta', '2026-11-04 10:00:00');
        $this->inserisci('RQ-GRP00005', 'chiusa', '2026-11-05 10:00:00');
        $this->inserisci('RQ-GRP00006', 'annullata', '2026-11-06 10:00:00');
        $this->inserisci('RQ-GRP00007', 'inviata', '2026-11-07 10:00:00', self::MARIA, 'Laser');
        $m = $this->ris['Microscopio'];

        $n = array_column($this->servizio()->gruppiConConteggi($m), 'n', 'chiave');

        self::assertSame(['aperte' => 4, 'inviate' => 2, 'in_carico' => 1, 'in_lavorazione' => 0, 'pronte' => 1, 'chiuse' => 2, 'tutte' => 6], $n, 'il Laser non conta');
        self::assertSame(['RQ-GRP00004', 'RQ-GRP00003', 'RQ-GRP00002', 'RQ-GRP00001'], array_column($this->servizio()->dellaRisorsaNelGruppo($m, 'aperte'), 'codice'));
        self::assertSame(['RQ-GRP00002', 'RQ-GRP00001'], array_column($this->servizio()->dellaRisorsaNelGruppo($m, 'inviate'), 'codice'));
        self::assertSame(['RQ-GRP00006', 'RQ-GRP00005'], array_column($this->servizio()->dellaRisorsaNelGruppo($m, 'chiuse'), 'codice'));
        self::assertCount(6, $this->servizio()->dellaRisorsaNelGruppo($m, 'tutte'));
        self::assertSame(array_column($this->servizio()->dellaRisorsaNelGruppo($m, 'aperte'), 'codice'), array_column($this->servizio()->dellaRisorsaNelGruppo($m, 'boh'), 'codice'), 'un filtro sconosciuto vale «aperte»');
    }

    public function testIlRiepilogoDelleRisorseDiceComeSiPrenotaEQuanteRichiesteAspettano(): void
    {
        $this->inserisci('RQ-RIE00001', 'inviata', '2026-11-01 10:00:00');
        $this->inserisci('RQ-RIE00002', 'inviata', '2026-11-02 10:00:00');
        $this->inserisci('RQ-RIE00003', 'presa_in_carico', '2026-11-03 10:00:00');
        $this->inserisci('RQ-RIE00004', 'inviata', '2026-11-04 10:00:00', self::MARIA, 'Laser');

        $r = $this->servizio()->riepilogoRisorse([$this->ris['Microscopio'], $this->ris['Laser'], $this->ris['Aula magna']]);

        self::assertSame(['modalita' => 'richiesta', 'da_prendere' => 2], $r[$this->ris['Microscopio']], 'solo quelle «inviate» aspettano di essere prese in carico');
        self::assertSame(['modalita' => 'orario', 'da_prendere' => 0], $r[$this->ris['Laser']], 'una richiesta rimasta su una risorsa tornata a orario non fa comparire il badge');
        self::assertSame(['modalita' => 'orario', 'da_prendere' => 0], $r[$this->ris['Aula magna']]);
        self::assertSame([], $this->servizio()->riepilogoRisorse([]));
    }
}
