<?php

declare(strict_types=1);

namespace Tests\Integration\Risorse;

use App\Risorse\PermessiRisorsa;
use App\Risorse\Vista\Calendario;

/**
 * La vista a calendario del passo R3: settimana condensata (una prenotazione, una chiusura intera, una a ore, una su più giorni, il nome nascosto a chi
 * non gestisce la risorsa), chi vede i nomi per risorsa (PermessiRisorsa::vedeNomi), le ore libere cliccabili, il menu delle aree.
 * Settimana di lunedì 14/12/2026 (aperto 09-13 e 14-18, slot da un'ora); «oggi» = 05/12/2026.
 */
final class CalendarioCondensataTest extends GestisciRisorsaBase
{
    private const LUN = '2026-12-14';

    private function vista(): Calendario
    {
        return $this->c->get(Calendario::class);
    }

    private function permessi(): PermessiRisorsa
    {
        return $this->c->get(PermessiRisorsa::class);
    }

    private function prenota(string $risorsa, string $inizio, string $fine, string $stato = 'confermata', string $codice = 'RS-1', string $cognome = 'Estraneo', string $nome = 'Ugo', int $utente = 4): void
    {
        $this->db->esegui(
            "INSERT INTO prenotazioni_risorse (risorsa_id, utente_id, nome, cognome, email, inizio, fine, motivo, stato, codice) VALUES (?, ?, ?, ?, 'x@x.it', ?, ?, 'Misure', ?, ?)",
            [$this->ris[$risorsa], $utente, $nome, $cognome, $inizio, $fine, $stato, $codice]
        );
    }

    private function chiudi(string $risorsa, string $dal, string $al, ?string $dalle, ?string $alle, string $motivo): void
    {
        $this->db->esegui('INSERT INTO risorse_chiusure (pagina_id, risorsa_id, dal, al, motivo, dalle, alle) VALUES (1, ?, ?, ?, ?, ?, ?)', [$this->ris[$risorsa], $dal, $al, $motivo, $dalle, $alle]);
    }

    /**
     * @param array<string, mixed> $extra
     * @param list<string> $nomi le risorse mostrate
     */
    private function condensata(array $extra = [], array $nomi = ['Microscopio', 'Laser']): string
    {
        return $this->vista()->html(array_map(fn (string $n): array => $this->riga($n), $nomi), $extra + [
            'vista' => 'condensata', 'data' => self::LUN, 'uid' => 0,
            'url' => static fn (array $c): string => '?' . http_build_query($c), 'url_risorsa' => static fn (int $id, string $d): string => "?r=$id&d=$d",
        ]);
    }

    public function testLaSettimanaCondensataHaUnaRigaPerRisorsaESetteGiorni(): void
    {
        $html = $this->condensata();

        self::assertSame(1, substr_count($html, 'cal-ris-cond-tab '), 'una sola tabella');
        self::assertSame(8, substr_count($html, '<th scope="col"'), 'la colonna delle risorse e i sette giorni');
        self::assertSame(2, substr_count($html, '<th scope="row"'), 'una riga per risorsa');
        self::assertStringContainsString('Lun 14/12', $html);
        self::assertStringContainsString('Dom 20/12', $html);
        self::assertStringContainsString('14/12/2026 – 20/12/2026', $html, 'il titolo del periodo è la settimana');
        self::assertStringContainsString('aria-current="true">Condensata', $html, 'la vista scelta è segnata');
        self::assertStringContainsString('cal-ris-cond-scroll', $html, 'su telefono scorre la tabella, non la pagina');
        self::assertSame(14, substr_count($html, 'cal-ris-cond-cella'), 'sette celle per due risorse');
        self::assertSame(4, substr_count($html, 'cal-ris-cond-nonaperta'), 'sabato e domenica non sono aperti');
    }

    public function testUnaPrenotazioneSiVedeConIlNomeSoloAChiGestisceLaRisorsa(): void
    {
        $this->prenota('Microscopio', self::LUN . ' 09:00:00', self::LUN . ' 11:00:00', 'confermata', 'A');
        $this->prenota('Laser', self::LUN . ' 15:00:00', self::LUN . ' 16:00:00', 'confermata', 'B');

        $estraneo = $this->condensata(['vede_nomi' => $this->permessi()->vedeNomi($this->utente(4))]);
        self::assertStringContainsString('09:00–11:00 Prenotato', $estraneo);
        self::assertStringContainsString('15:00–16:00 Prenotato', $estraneo);
        self::assertStringNotContainsString('Estraneo', $estraneo, 'il nome non si vede a chi non gestisce');

        // Rita è referente solo del Microscopio: i nomi su quella riga, «Prenotato» sull'altra
        $referente = $this->condensata(['vede_nomi' => $this->permessi()->vedeNomi($this->utente(3))]);
        self::assertStringContainsString('09:00–11:00 Estraneo', $referente);
        self::assertStringContainsString('15:00–16:00 Prenotato', $referente);
        self::assertSame(1, substr_count($referente, 'Estraneo</span>'), 'un solo nome visibile');

        // Gino gestisce l'area delle due risorse e Ada è amministratore: vedono tutto
        foreach ([2, 1] as $chi) {
            $gestore = $this->condensata(['vede_nomi' => $this->permessi()->vedeNomi($this->utente($chi))]);
            self::assertStringContainsString('09:00–11:00 Estraneo', $gestore);
            self::assertStringContainsString('15:00–16:00 Estraneo', $gestore);
        }

        // Senza la funzione (nessuno collegato) nessun nome
        self::assertStringNotContainsString('Estraneo', $this->condensata());
        self::assertStringNotContainsString('Estraneo', $this->condensata(['vede_nomi' => $this->permessi()->vedeNomi(null)]));
    }

    public function testLeProprieEIlSospesoSiRiconoscono(): void
    {
        $this->prenota('Microscopio', self::LUN . ' 09:00:00', self::LUN . ' 10:00:00', 'confermata', 'A', 'Estraneo', 'Ugo', 4);
        $this->prenota('Microscopio', self::LUN . ' 10:00:00', self::LUN . ' 11:00:00', 'da_approvare', 'B', 'Docente', 'Dario', 6);

        $html = $this->condensata(['uid' => 4]);

        self::assertStringContainsString('09:00–10:00 La tua prenotazione', $html);
        self::assertStringContainsString('10:00–11:00 In sospeso', $html);
        self::assertStringContainsString('background:#16a34a', $html, 'la propria col verde della legenda');
        self::assertStringContainsString('background:#f97316', $html, 'quella in sospeso in arancione');
    }

    public function testLeChiusureColoranoLaCella(): void
    {
        $this->chiudi('Laser', self::LUN, self::LUN, null, null, 'Ferie');
        $this->chiudi('Microscopio', self::LUN, self::LUN, '11:00:00', '13:00:00', 'Taratura');

        $html = $this->condensata();

        self::assertSame(1, substr_count($html, 'cal-ris-cond-chiusa'), 'rossa solo la cella del laser, a giorno intero');
        self::assertStringContainsString('<span class="cal-ris-cond-motivo">Ferie</span>', $html);
        self::assertSame(1, substr_count($html, 'cal-ris-cond-strisce'), 'a strisce solo la cella del microscopio, chiuso solo alcune ore');
        self::assertStringContainsString('Taratura (dalle 11:00 alle 13:00)', $html);
    }

    public function testUnaPrenotazioneDiPiuGiorniCompareSuOgniGiornoToccato(): void
    {
        $this->prenota('Laser', self::LUN . ' 16:00:00', '2026-12-16 10:00:00', 'confermata', 'LUNGA');

        $html = $this->condensata([], ['Laser']);

        self::assertStringContainsString('16:00–24:00 Prenotato', $html, 'il primo giorno dall\'inizio a mezzanotte');
        self::assertStringContainsString('tutto il giorno Prenotato', $html, 'il giorno in mezzo');
        self::assertStringContainsString('00:00–10:00 Prenotato', $html, 'l\'ultimo giorno fino alla fine');
        self::assertSame(3, substr_count($html, 'class="cal-ris-pren"'), 'tre giorni, tre etichette');
    }

    public function testUnaPrenotazioneAnnullataOFuoriSettimanaNonCompare(): void
    {
        $this->prenota('Laser', self::LUN . ' 09:00:00', self::LUN . ' 10:00:00', 'annullata', 'A');
        $this->prenota('Laser', '2026-12-21 09:00:00', '2026-12-21 10:00:00', 'confermata', 'B');

        self::assertStringNotContainsString('cal-ris-pren"', $this->condensata([], ['Laser']));
    }

    public function testLaPrenotazioneHaUnCollegamentoSoloDoveSiVedonoINomi(): void
    {
        $this->prenota('Microscopio', self::LUN . ' 09:00:00', self::LUN . ' 11:00:00', 'confermata', 'AB-1');
        $this->prenota('Laser', self::LUN . ' 09:00:00', self::LUN . ' 11:00:00', 'confermata', 'CD-2');
        $opzioni = [
            'vede_nomi' => $this->permessi()->vedeNomi($this->utente(3)),
            'url_prenotazione' => static fn (array $p, array $r): string => 'scheda.php?c=' . $p['codice'],
        ];

        $html = $this->condensata($opzioni);

        self::assertStringContainsString('<a class="cal-ris-pren" href="scheda.php?c=AB-1"', $html, 'Rita gestisce il microscopio');
        self::assertStringNotContainsString('CD-2', $html, 'ma non il laser: lì niente collegamento');

        $griglia = $this->vista()->html([$this->riga('Microscopio'), $this->riga('Laser')], ['vista' => 'giorno', 'data' => self::LUN] + $opzioni
            + ['uid' => 0, 'url' => static fn (array $c): string => '?x', 'url_risorsa' => static fn (int $id, string $d): string => "?r=$id"]);
        self::assertStringContainsString('<a class="cal-ris-blocco cal-ris-pren-link" href="scheda.php?c=AB-1"', $griglia, 'anche nella griglia del giorno');
        self::assertStringNotContainsString('CD-2', $griglia);
    }

    public function testLeOreLiberePortanoAllaPrenotazioneDiQuellOra(): void
    {
        $this->prenota('Microscopio', self::LUN . ' 09:00:00', self::LUN . ' 10:00:00', 'confermata', 'A');
        $chiamate = [];
        $opzioni = [
            'vista' => 'giorno', 'data' => self::LUN, 'uid' => 4,
            'url' => static fn (array $c): string => '?x', 'url_risorsa' => static fn (int $id, string $d): string => "?r=$id",
            'url_slot' => static function (array $r, string $inizio) use (&$chiamate): ?string {
                $chiamate[] = $r['nome'] . ' ' . $inizio;

                return 'prenota.php?risorsa=' . $r['id'] . '&slot=' . urlencode($inizio);
            },
        ];

        $html = $this->vista()->html([$this->riga('Microscopio')], $opzioni);

        self::assertSame(7, substr_count($html, 'class="cal-ris-cella"'), 'otto slot, uno è occupato');
        self::assertStringContainsString('href="prenota.php?risorsa=' . $this->ris['Microscopio'] . '&amp;slot=2026-12-14+10%3A00%3A00"', $html, 'lo slot delle 10 porta alla prenotazione di quell\'ora');
        self::assertStringNotContainsString('slot=2026-12-14+09%3A00%3A00', $html, 'l\'ora occupata non è un collegamento');
        self::assertStringContainsString('Prenota alle 10:00–11:00', $html);
        self::assertNotContains('Microscopio 2026-12-14 09:00:00', $chiamate);

        // Chi non può prenotare (la funzione risponde null): nessuna cella è un collegamento
        $nessuno = $this->vista()->html([$this->riga('Microscopio')], ['url_slot' => static fn (array $r, string $i): ?string => null] + $opzioni);
        self::assertStringNotContainsString('cal-ris-cella"', $nessuno);
        // E senza la funzione, come prima
        unset($opzioni['url_slot']);
        self::assertStringNotContainsString('cal-ris-cella"', $this->vista()->html([$this->riga('Microscopio')], $opzioni));
    }

    public function testNonSiPuoPrenotareSulleOreChiuse(): void
    {
        $this->chiudi('Microscopio', self::LUN, self::LUN, '11:00:00', '13:00:00', 'Taratura');

        $html = $this->vista()->html([$this->riga('Microscopio')], [
            'vista' => 'giorno', 'data' => self::LUN, 'uid' => 4, 'url' => static fn (array $c): string => '?x', 'url_risorsa' => static fn (int $id, string $d): string => "?r=$id",
            'url_slot' => static fn (array $r, string $i): string => 'p.php?s=' . $i,
        ]);

        self::assertSame(6, substr_count($html, 'class="cal-ris-cella"'), 'otto slot meno i due chiusi');
        self::assertStringNotContainsString('s=2026-12-14 11:00:00', $html);
    }

    public function testIlMenuDelleAreeCompareSoloSeCeNeSonoPiuDiUna(): void
    {
        $due = [['titolo' => 'Laboratori a ore', 'url' => 'laboratori.php?vista=condensata', 'corrente' => true], ['titolo' => 'Aule', 'url' => 'aule.php?vista=condensata', 'corrente' => false]];

        $con = $this->condensata(['aree' => $due]);
        self::assertStringContainsString('<label class="form-label small fw-bold mb-0" for="calRisArea">Calendario</label>', $con);
        self::assertStringContainsString('<option value="laboratori.php?vista=condensata" selected>Laboratori a ore</option>', $con);
        self::assertStringContainsString('<option value="aule.php?vista=condensata">Aule</option>', $con);
        self::assertStringContainsString('data-vai="__V__"', $con, 'cambia pagina con lo script di sempre (data-vai), niente onchange');

        self::assertStringNotContainsString('calRisArea', $this->condensata(['aree' => [$due[0]]]), 'con una sola area non c\'è il menu');
        self::assertStringNotContainsString('calRisArea', $this->condensata());
    }

    public function testSuTelefonoScorreLaTabellaNonLaPagina(): void
    {
        if (!function_exists('csp_nonce')) {
            require_once RADICE_SITO . '/inc/csp.php';
        }
        $css = $this->vista()->css();

        self::assertMatchesRegularExpression('/\.cal-ris-cond-scroll \{[^}]*overflow-x:auto/', $css, 'la tabella scorre dentro il suo riquadro');
        // le scritte nascoste sono posizionate in modo assoluto: senza questo riquadro «relativo» uscirebbero dalla tabella e allargherebbero la pagina
        self::assertMatchesRegularExpression('/\.cal-ris-cond-scroll \{[^}]*position:relative/', $css);
        self::assertStringContainsString('<script nonce="', $css);
    }

    public function testSenzaFiltriENelleAltreViste(): void
    {
        self::assertStringContainsString('calRisTipo', $this->condensata());
        self::assertStringNotContainsString('calRisTipo', $this->condensata(['senza_filtri' => true]), 'la pagina «Gestisci» ha una sola risorsa: niente filtri');

        $mese = $this->condensata(['vista' => 'mese']);
        self::assertStringContainsString('Dicembre 2026', $mese);
        self::assertStringNotContainsString('cal-ris-cond-tab ', $mese);
        $sett = $this->condensata(['vista' => 'settimana']);
        self::assertSame(7, substr_count($sett, 'cal-ris-giorno mb-3'));
        self::assertStringContainsString('aria-current="true">Condensata', $this->condensata());
        self::assertStringContainsString('vista=condensata', $sett, 'il pulsante Condensata c\'è in tutte le viste');
    }

    public function testPermessiRisorsaDiceChiVedeINomi(): void
    {
        $micro = $this->riga('Microscopio');
        $laser = $this->riga('Laser');
        $aula = $this->riga('Aula magna');

        $rita = $this->permessi()->vedeNomi($this->utente(3));
        self::assertTrue($rita($micro), 'il referente');
        self::assertFalse($rita($laser), 'ma solo della sua risorsa');
        self::assertFalse($rita($aula));

        $gino = $this->permessi()->vedeNomi($this->utente(2));
        self::assertTrue($gino($micro) && $gino($laser), 'il gestore dell\'area vede tutta l\'area');
        self::assertFalse($gino($aula), 'non quella di un\'altra area');

        $ada = $this->permessi()->vedeNomi($this->utente(1));
        self::assertTrue($ada($micro) && $ada($laser) && $ada($aula), 'l\'amministratore vede tutto');

        $ugo = $this->permessi()->vedeNomi($this->utente(4));
        self::assertFalse($ugo($micro) || $ugo($laser) || $ugo($aula), 'un estraneo non vede nessun nome');
        $nessuno = $this->permessi()->vedeNomi(null);
        self::assertFalse($nessuno($micro));
    }

    public function testGestisceLAreaDistingueIlGestoreDalSoloReferente(): void
    {
        $micro = $this->riga('Microscopio');

        self::assertTrue($this->permessi()->gestisceLArea($this->utente(2), $micro), 'il gestore dell\'area');
        self::assertTrue($this->permessi()->gestisceLArea($this->utente(1), $micro), 'l\'amministratore');
        self::assertFalse($this->permessi()->gestisceLArea($this->utente(3), $micro), 'il referente gestisce la risorsa, non l\'area');
        self::assertFalse($this->permessi()->gestisceLArea($this->utente(4), $micro));
        self::assertFalse($this->permessi()->gestisceLArea(null, $micro));
    }

    public function testElencoDelleAreeVisibili(): void
    {
        $this->db->esegui('ALTER TABLE pagine_eventi ADD COLUMN visibile TINYINT NOT NULL DEFAULT 1');
        $this->db->esegui("UPDATE pagine_eventi SET titolo = 'Laboratori' WHERE id = 1");

        $repo = $this->c->get(\App\Risorse\RisorsaRepository::class);
        self::assertSame(['Aule', 'Laboratori'], array_column($repo->areeCalendarioVisibili(), 'titolo'), 'in ordine di titolo');

        $this->db->esegui('UPDATE pagine_eventi SET visibile = 0 WHERE id = 2');
        self::assertSame(['Laboratori'], array_column($repo->areeCalendarioVisibili(), 'titolo'), 'una nascosta non compare');

        $this->db->esegui('UPDATE risorse SET attiva = 0 WHERE pagina_id = 1');
        self::assertSame([], $repo->areeCalendarioVisibili(), 'senza risorse prenotabili l\'area non compare');
    }

    // ───────────────────────────── Laboratori a campioni (R4b): le consegne stimate ─────────────────────────────

    /** Il Microscopio lavora su richiesta; ne inserisce una (di Ugo, utente 4: nome «Maria», cognome «rossi») con la consegna stimata. */
    private function richiesta(string $stato = 'presa_in_carico', ?string $consegna = '2026-12-16', int $campioni = 12, int $utente = 4, string $codice = 'RQ-AAAA1111', string $risorsa = 'Microscopio'): void
    {
        $this->db->esegui("UPDATE risorse SET modalita = 'richiesta' WHERE id = ?", [$this->ris['Microscopio']]);
        $this->db->esegui(
            "INSERT INTO richieste_risorse (risorsa_id, utente_id, nome, cognome, email, codice, titolo, numero_campioni, stato, consegna_stimata, creata_il, aggiornata_il)
             VALUES (?, ?, 'Maria', 'rossi', 'maria@x.it', ?, 'Acque di falda', ?, ?, ?, '2026-12-05 09:00:00', '2026-12-05 09:00:00')",
            [$this->ris[$risorsa], $utente, $codice, $campioni, $stato, $consegna]
        );
    }

    /** @param array<string, mixed> $extra */
    private function vistaConConsegne(string $vista, array $extra = [], array $nomi = ['Microscopio', 'Laser'], string $data = self::LUN): string
    {
        return $this->vista()->html(array_map(fn (string $n): array => $this->riga($n), $nomi), $extra + [
            'vista' => $vista, 'data' => $data, 'uid' => 0,
            'url' => static fn (array $c): string => '?' . http_build_query($c), 'url_risorsa' => static fn (int $id, string $d): string => "?r=$id&d=$d",
            'url_richiesta' => static fn (array $q, array $r): string => 'richiesta_risorsa.php?c=' . urlencode((string) $q['codice']),
        ]);
    }

    public function testNellaCondensataUnaRichiestaInCaricoCompareSullaDataStimataConIlNomeSoloAChiGestisce(): void
    {
        $this->richiesta();

        // Rita è referente del Microscopio: nome, numero di campioni e collegamento alla scheda; solo il 16/12, una volta
        $referente = $this->vistaConConsegne('condensata', ['uid' => 3, 'vede_nomi' => $this->permessi()->vedeNomi($this->utente(3))]);
        self::assertStringContainsString('Consegna · Rossi · 12 campioni', $referente);
        self::assertSame(1, substr_count($referente, 'cal-ris-consegna'), 'una sola etichetta: solo sulla data stimata');
        self::assertStringContainsString('href="richiesta_risorsa.php?c=RQ-AAAA1111"', $referente);
        self::assertStringContainsString('background:#0369a1', $referente, 'col colore dello stato «presa in carico»');
        self::assertStringContainsString('Acque di falda', $referente, 'il titolo nel tooltip, per chi gestisce');

        // Gea non gestisce questa risorsa: «Consegna prevista», niente nome, niente collegamento, niente titolo
        $altri = $this->vistaConConsegne('condensata', ['uid' => 5, 'vede_nomi' => $this->permessi()->vedeNomi($this->utente(5))]);
        self::assertStringContainsString('Consegna prevista', $altri);
        self::assertStringNotContainsString('Rossi', $altri);
        self::assertStringNotContainsString('12 campioni', $altri);
        self::assertStringNotContainsString('Acque di falda', $altri);
        self::assertStringNotContainsString('richiesta_risorsa.php', $altri, 'chi non può vedere la scheda non ha il collegamento');

        // Chi ha fatto la richiesta (Ugo) ha il collegamento alla sua scheda ma non il nome degli altri
        $suo = $this->vistaConConsegne('condensata', ['uid' => 4, 'vede_nomi' => $this->permessi()->vedeNomi($this->utente(4))]);
        self::assertStringContainsString('Consegna prevista', $suo);
        self::assertStringContainsString('href="richiesta_risorsa.php?c=RQ-AAAA1111"', $suo);

        // Il laboratorio a campioni non è «chiuso» perché senza orari; l'altra riga sì (sabato e domenica)
        self::assertSame(2, substr_count($referente, 'cal-ris-cond-nonaperta'), 'solo il Laser ha il fine settimana chiuso');
    }

    public function testSoloLeRichiesteConUnaConsegnaDaOnorareCompaiono(): void
    {
        $this->richiesta('inviata', null, 3, 4, 'RQ-INVIATA1');          // da prendere in carico: nessuna data
        $this->richiesta('chiusa', '2026-12-16', 3, 4, 'RQ-CHIUSA01');
        $this->richiesta('respinta', '2026-12-16', 3, 4, 'RQ-RESPINT1');
        $this->richiesta('in_lavorazione', '2026-12-30', 3, 4, 'RQ-FUORI001');   // fuori dalla settimana
        $this->richiesta('pronta', '2026-12-18', 2, 4, 'RQ-PRONTA01');
        $this->richiesta('in_lavorazione', '2026-12-18', 1, 4, 'RQ-LAVORA01');

        $html = $this->vistaConConsegne('condensata', ['vede_nomi' => static fn (array $r): bool => true]);

        self::assertSame(2, substr_count($html, 'cal-ris-consegna'), 'la pronta e quella in lavorazione del 18/12');
        self::assertStringContainsString('Consegna · Rossi · 2 campioni', $html);
        self::assertStringContainsString('Consegna · Rossi · 1 campione<', $html, 'un campione al singolare');
        self::assertStringContainsString('background:#15803d', $html, 'la pronta in verde');
        self::assertStringContainsString('background:#1d4ed8', $html, 'quella in lavorazione in blu');
    }

    public function testUnLaboratorioACampioniNonHaCellePrenotabiliNeInGiornoNeInSettimana(): void
    {
        $this->richiesta();
        $senzaOre = ['url_slot' => static fn (array $r, string $inizio): string => 'laboratori.php?slot=' . urlencode($inizio), 'vede_nomi' => static fn (array $r): bool => true];

        // Il Microscopio (a richiesta) da solo: nessuna cella da prenotare, «Su richiesta» al posto delle ore e la consegna nel suo giorno
        $solo = $this->vistaConConsegne('settimana', $senzaOre, ['Microscopio']);
        self::assertStringNotContainsString('cal-ris-cella', $solo, 'nessuna ora libera da cliccare');
        self::assertStringNotContainsString('cal-ris-linea', $solo, 'né la linea delle ore');
        self::assertSame(7, substr_count($solo, 'Su richiesta'), 'una riga per ognuno dei sette giorni');
        self::assertStringNotContainsString('09:00</span>', $solo, 'nessuna intestazione delle ore se tutte le risorse sono a richiesta');
        self::assertSame(1, substr_count($solo, 'cal-ris-consegna'));
        self::assertStringContainsString('Consegna · Rossi · 12 campioni', $solo);

        // Con un laboratorio a orario accanto: le celle libere ci sono solo sulla sua riga
        $misto = $this->vistaConConsegne('giorno', $senzaOre, ['Microscopio', 'Laser'], self::LUN);
        self::assertStringContainsString('cal-ris-cella', $misto, 'il Laser a orario resta prenotabile');
        self::assertStringNotContainsString('Microscopio: Prenota', $misto);
        self::assertSame(1, substr_count($misto, 'Su richiesta'), 'nel giorno una sola riga «Su richiesta»');
        self::assertSame(0, substr_count($misto, 'cal-ris-consegna'), 'il 14/12 non c\'è nessuna consegna');

        $giornoConsegna = $this->vistaConConsegne('giorno', $senzaOre, ['Microscopio'], '2026-12-16');
        self::assertStringContainsString('Consegna · Rossi · 12 campioni', $giornoConsegna);
    }

    public function testNelMeseLaConsegnaStaNellaCellaDelGiorno(): void
    {
        $this->richiesta();

        $referente = $this->vistaConConsegne('mese', ['uid' => 3, 'vede_nomi' => $this->permessi()->vedeNomi($this->utente(3))], ['Microscopio'], '2026-12-01');
        self::assertStringContainsString('Consegna · Rossi · 12 campioni', $referente);
        self::assertStringContainsString('href="richiesta_risorsa.php?c=RQ-AAAA1111"', $referente);

        $altri = $this->vistaConConsegne('mese', ['uid' => 5, 'vede_nomi' => $this->permessi()->vedeNomi($this->utente(5))], ['Microscopio'], '2026-12-01');
        self::assertStringContainsString('Consegna prevista', $altri);
        self::assertStringNotContainsString('Rossi', $altri);

        // un altro mese: niente
        $gennaio = $this->vistaConConsegne('mese', ['vede_nomi' => static fn (array $r): bool => true], ['Microscopio'], '2027-01-10');
        self::assertStringNotContainsString('cal-ris-consegna', $gennaio);
    }

    public function testSenzaIlRepositoryDelleRichiesteLaVistaVecchiaFunzionaComeSempre(): void
    {
        $this->richiesta();
        $vecchia = new Calendario($this->c->get(\App\Risorse\RisorsaRepository::class), $this->c->get(\App\Core\Orologio::class));
        $html = $vecchia->html([$this->riga('Microscopio')], ['vista' => 'condensata', 'data' => self::LUN, 'uid' => 0, 'url' => static fn (array $c): string => '?', 'url_risorsa' => static fn (int $id, string $d): string => '?']);

        self::assertStringNotContainsString('cal-ris-consegna', $html);
        self::assertStringContainsString('cal-ris-cond-tab', $html);
    }
}
