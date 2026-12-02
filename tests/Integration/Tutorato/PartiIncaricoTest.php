<?php

declare(strict_types=1);

namespace Tests\Integration\Tutorato;

use App\Core\Schema\Migrazioni;
use App\Tutorato\IncaricoRepository;
use App\Tutorato\PartiIncaricoRepository;
use App\Tutorato\ServizioIncarichi;

/** v156: docenti e righe della tabella della lettera (tutorato_docenti, tutorato_insegnamenti), dati di prima e riassunto nelle colonne. */
final class PartiIncaricoTest extends TutoratoBase
{
    private const TOKEN_DOCENTE = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const TOKEN_FINE = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private function parti(): PartiIncaricoRepository
    {
        return $this->servizio(PartiIncaricoRepository::class);
    }

    private function incarichi(): IncaricoRepository
    {
        return $this->servizio(IncaricoRepository::class);
    }

    /** Una lettera «di prima»: tutto nelle colonne di tutorato_incarichi, niente righe nelle tabelle nuove. */
    private function letteraDiPrima(): int
    {
        $this->bando();

        return $this->db->inserisci(
            "INSERT INTO tutorato_incarichi (bando_id, codice, stato, cognome, nome, codice_fiscale, email, attivita, ore, periodo, compenso,
                docente_persona_id, docente_titolo, docente_nome, docente_cognome, docente_email, docente_cf, token_docente, firmata_docente_il,
                insegnamento_id, insegnamento_codice, insegnamento_docente, corso_laurea, ambito, data_inizio, data_fine,
                fine_stato, token_fine, fine_richiesta_il, ore_approvate, solleciti, sollecito_il, promemoria_docente_il)
             VALUES (1, 'TU-PRIMA01', 'protocollata', 'Rossi', 'Luca', 'RSSLCU00A31D086X', 'luca@x.it', 'Tutorato di Chimica', 20, 'novembre-febbraio', 400.50,
                'm.verdi', 'Prof.ssa', 'Maria', 'Verdi', 'maria.verdi@x.it', 'VRDMRA70A41D086X', ?, '2026-09-10 10:00:00',
                77, 'CH01', 'Chimica generale', 'Biologia', 'CHIM/03', '2026-11-01', '2027-02-28',
                'da_firmare', ?, '2026-10-01 09:00:00', 18.5, 2, '2026-10-03 08:00:00', '2026-10-02 08:00:00')",
            [self::TOKEN_DOCENTE, self::TOKEN_FINE]
        );
    }

    /**
     * @param array<string, string> $docente
     * @return array<string, mixed>
     */
    private function riga(string $insegnamento, string $ore, string $compenso, array $docente, string $periodo = 'novembre'): array
    {
        return ['insegnamento' => $insegnamento, 'corso_laurea' => 'Biologia', 'insegnamento_codice' => '', 'insegnamento_id' => null, 'ambito' => '',
                'attivita' => "Tutorato di $insegnamento", 'ore' => $ore, 'periodo' => $periodo, 'compenso' => $compenso, 'data_inizio' => null, 'data_fine' => null,
                'docente' => $docente];
    }

    public function testLaVersioneDelloSchemaComprendeLa156(): void
    {
        $this->assertGreaterThanOrEqual(156, Migrazioni::VERSIONE);
    }

    public function testUnaLetteraDiPrimaHaUnDocenteEUnaRigaConGliStessiLink(): void
    {
        $id = $this->letteraDiPrima();
        $this->assertSame([], $this->parti()->docenti($id), 'prima della migrazione la lettera non ha righe nelle tabelle nuove');

        $this->assertTrue($this->parti()->copiaDalleColonne());
        $this->assertTrue($this->parti()->copiaDalleColonne(), 'rilanciata non dà errori');

        $docenti = $this->parti()->docenti($id);
        $righe = $this->parti()->insegnamenti($id);
        $this->assertCount(1, $docenti, 'la migrazione rilanciata non duplica il docente');
        $this->assertCount(1, $righe, 'la migrazione rilanciata non duplica la riga');
        $d = $docenti[0];
        $this->assertSame(['1', 'm.verdi', 'Prof.ssa', 'Maria', 'Verdi', 'maria.verdi@x.it', 'VRDMRA70A41D086X'], [$d['ordine'], $d['persona_id'], $d['titolo'], $d['nome'], $d['cognome'], $d['email'], $d['cf']]);
        $this->assertSame([self::TOKEN_DOCENTE, '2026-09-10 10:00:00'], [$d['token_firma'], $d['firmata_il']], 'link e firma della lettera');
        $this->assertSame(['da_firmare', self::TOKEN_FINE, '2026-10-01 09:00:00', '18.5'], [$d['fine_stato'], $d['token_fine'], $d['fine_richiesta_il'], $d['ore_approvate']], 'fine attività');
        $this->assertSame(['2', '2026-10-03 08:00:00', '2026-10-02 08:00:00'], [$d['solleciti'], $d['sollecito_il'], $d['promemoria_il']], 'solleciti e promemoria');
        $r = $righe[0];
        $this->assertSame([$d['id'], '77', 'CH01', 'Chimica generale', 'Biologia', 'CHIM/03', 'Tutorato di Chimica', '20.0', 'novembre-febbraio', '400.50', '2026-11-01', '2027-02-28'],
            [$r['docente_id'], $r['insegnamento_id'], $r['insegnamento_codice'], $r['insegnamento'], $r['corso_laurea'], $r['ambito'], $r['attivita'], $r['ore'], $r['periodo'], $r['compenso'], $r['data_inizio'], $r['data_fine']]);

        // I link già spediti continuano a portare alla lettera, e la lettera porta con sé docenti e righe
        $this->assertSame($id, $this->incarichi()->idPerToken('docente', self::TOKEN_DOCENTE));
        $this->assertSame($id, $this->incarichi()->idPerToken('fine', self::TOKEN_FINE));
        $i = $this->incarichi()->perId($id);
        $this->assertSame($docenti, $i['docenti']);
        $this->assertSame($righe, $i['insegnamenti']);
        $this->assertSame('Verdi', $i['docente_cognome'], 'le colonne di prima restano');
    }

    public function testUnaLetteraNuovaHaUnaRigaFattaDalleColonneEIlRiassuntoNonCambia(): void
    {
        $this->bando();
        $srv = $this->servizio(ServizioIncarichi::class);
        [$id, $err] = $srv->salva($this->campi());
        $this->assertNull($err);
        $prima = $this->lettera($id);
        $this->assertCount(1, $prima['docenti']);
        $this->assertCount(1, $prima['insegnamenti']);
        $this->assertSame(['Maria', 'Verdi', 'maria.verdi@x.it', 'm.verdi'], [$prima['docenti'][0]['nome'], $prima['docenti'][0]['cognome'], $prima['docenti'][0]['email'], $prima['docenti'][0]['persona_id']]);
        $this->assertSame(["Tutorato di Chimica\nseconda riga", '10.0', '1200.50', 'dal 01/11 al 28/02'], [$prima['insegnamenti'][0]['attivita'], $prima['insegnamenti'][0]['ore'], $prima['insegnamenti'][0]['compenso'], $prima['insegnamenti'][0]['periodo']]);
        foreach (['attivita', 'ore', 'compenso', 'periodo', 'docente_nome', 'docente_cognome', 'docente_email', 'docente_persona_id'] as $k) {
            $this->assertSame($this->campiDb($id)[$k], $prima[$k], "$k: con una riga il riassunto è la riga stessa");
        }

        // Salvata di nuovo: ancora una riga e un docente
        $this->assertNull($srv->salva(['id' => $id, 'ore' => '12'] + $this->campi())[1]);
        $dopo = $this->lettera($id);
        $this->assertCount(1, $dopo['docenti']);
        $this->assertCount(1, $dopo['insegnamenti']);
        $this->assertSame(['12.0', '12.0'], [$dopo['ore'], $dopo['insegnamenti'][0]['ore']]);

        // Annullata: i link dei docenti non valgono più
        $this->db->esegui('UPDATE tutorato_docenti SET token_firma = ? WHERE incarico_id = ?', [self::TOKEN_DOCENTE, $id]);
        $this->assertSame($id, $this->incarichi()->idPerToken('docente', self::TOKEN_DOCENTE));
        $this->incarichi()->annulla($id);
        $this->assertSame(0, $this->incarichi()->idPerToken('docente', self::TOKEN_DOCENTE));
    }

    public function testSostituisciConDueRigheEDueDocentiScriveIlRiassunto(): void
    {
        $this->bando();
        [$id] = $this->servizio(ServizioIncarichi::class)->salva($this->campi());
        $verdi = ['persona_id' => 'm.verdi', 'titolo' => 'Prof.ssa', 'nome' => 'Maria', 'cognome' => 'Verdi', 'email' => 'maria.verdi@x.it', 'cf' => ''];
        $neri = ['persona_id' => '', 'titolo' => 'Dott.', 'nome' => 'Dario', 'cognome' => 'Neri', 'email' => 'dario.neri@x.it', 'cf' => 'NRIDRA80A01D086X'];

        $this->assertTrue($this->parti()->sostituisci($id, [$this->riga('Chimica', '10', '201.61', $verdi), $this->riga('Fisica', '6.5', '131.05', $neri, 'marzo')]));

        $i = $this->lettera($id);
        $this->assertCount(2, $i['docenti']);
        $this->assertCount(2, $i['insegnamenti']);
        $this->assertSame(['1', 'Verdi', '2', 'Neri'], [$i['docenti'][0]['ordine'], $i['docenti'][0]['cognome'], $i['docenti'][1]['ordine'], $i['docenti'][1]['cognome']]);
        $this->assertSame([$i['docenti'][0]['id'], $i['docenti'][1]['id']], [$i['insegnamenti'][0]['docente_id'], $i['insegnamenti'][1]['docente_id']], 'ogni riga ha il suo docente');
        // Riassunto: docente 1, prima riga, somme
        $this->assertSame(['m.verdi', 'Prof.ssa', 'Maria', 'Verdi', 'maria.verdi@x.it'], [$i['docente_persona_id'], $i['docente_titolo'], $i['docente_nome'], $i['docente_cognome'], $i['docente_email']]);
        $this->assertSame(['Chimica', 'Biologia'], [$i['insegnamento_docente'], $i['corso_laurea']]);
        $this->assertSame(['16.5', '332.66'], [$i['ore'], $i['compenso']], 'ore e compenso sono le somme');
        $this->assertSame("Tutorato di Chimica\nTutorato di Fisica", $i['attivita']);
        $this->assertSame('novembre; marzo', $i['periodo']);

        // Due righe dello stesso docente: un docente solo
        $this->assertTrue($this->parti()->sostituisci($id, [$this->riga('Chimica', '10', '200', $verdi), $this->riga('Biochimica', '4', '80', $verdi)]));
        $i = $this->lettera($id);
        $this->assertCount(1, $i['docenti']);
        $this->assertCount(2, $i['insegnamenti']);
        $this->assertSame(['14.0', '280.00', 'novembre'], [$i['ore'], $i['compenso'], $i['periodo']]);

        // Fuori dalla bozza (o senza righe) non si riscrive niente
        $this->assertFalse($this->parti()->sostituisci($id, []));
        $this->db->esegui("UPDATE tutorato_incarichi SET stato = 'inviata' WHERE id = ?", [$id]);
        $this->assertFalse($this->parti()->sostituisci($id, [$this->riga('Chimica', '10', '200', $neri)]));
        $this->assertSame('Verdi', $this->lettera($id)['docenti'][0]['cognome']);
    }

    public function testIlLinkDelSecondoDocenteTrovaLaLettera(): void
    {
        $this->bando();
        [$id] = $this->servizio(ServizioIncarichi::class)->salva($this->campi());
        $verdi = ['persona_id' => 'm.verdi', 'titolo' => 'Prof.ssa', 'nome' => 'Maria', 'cognome' => 'Verdi', 'email' => 'maria.verdi@x.it', 'cf' => ''];
        $neri = ['persona_id' => '', 'titolo' => 'Dott.', 'nome' => 'Dario', 'cognome' => 'Neri', 'email' => 'dario.neri@x.it', 'cf' => ''];
        $this->assertTrue($this->parti()->sostituisci($id, [$this->riga('Chimica', '10', '200', $verdi), $this->riga('Fisica', '5', '100', $neri)]));
        $secondo = $this->lettera($id)['docenti'][1];
        $this->db->esegui('UPDATE tutorato_docenti SET token_firma = ?, token_fine = ? WHERE id = ?', [self::TOKEN_DOCENTE, self::TOKEN_FINE, (int) $secondo['id']]);

        $this->assertSame($id, $this->incarichi()->idPerToken('docente', self::TOKEN_DOCENTE));
        $this->assertSame($id, $this->incarichi()->idPerToken('fine', self::TOKEN_FINE));
        $this->assertSame('Neri', $this->parti()->docentePerToken('firma', self::TOKEN_DOCENTE)['cognome'] ?? null);
        $this->assertSame(0, $this->incarichi()->idPerToken('docente', str_repeat('c', 40)));

        $this->parti()->segnaFirmato((int) $secondo['id']);
        $this->assertNotNull($this->lettera($id)['docenti'][1]['firmata_il']);
        $this->assertNull($this->lettera($id)['docenti'][0]['firmata_il']);
    }

    /** @return array<string, string|null> le colonne della lettera come le legge il database (senza le liste) */
    private function campiDb(int $id): array
    {
        return array_map(static fn ($v) => $v === null ? null : (string) $v, (array) $this->db->riga('SELECT * FROM tutorato_incarichi WHERE id = ?', [$id]));
    }
}
