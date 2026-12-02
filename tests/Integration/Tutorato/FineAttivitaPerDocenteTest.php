<?php

declare(strict_types=1);

namespace Tests\Integration\Tutorato;

use App\Core\Database;
use App\Firme\FirmeTutorato;
use App\Portale\DaFarePersona;
use App\Tutorato\ArchivioIncarichi;
use App\Tutorato\DocumentiIncarico;
use App\Tutorato\ServizioIncarichi;
use App\Tutorato\ServizioPagamenti;
use App\Tutorato\ServizioRegistroTutorato;

/**
 * T6: la fine attività per docente. Il tutor dichiara concluse le attività una volta; ogni docente conferma le ore dei SUOI insegnamenti e firma la SUA
 * dichiarazione; l'avviso «attività completate» parte solo quando hanno firmato tutti, con tutti i PDF.
 */
final class FineAttivitaPerDocenteTest extends TutoratoBase
{
    private const MARIA = 'maria.verdi@x.it';
    private const ANNA = 'anna.bianchi@x.it';
    private const TUTOR = 'luca@x.it';
    private const UFFICIO = 'admin@x.it';

    private function reg(): ServizioRegistroTutorato
    {
        return $this->servizio(ServizioRegistroTutorato::class);
    }

    /** @return array<string, string> */
    private function riga(array $v = []): array
    {
        return $v + ['insegnamento' => 'Chimica generale', 'corso_laurea' => 'Biologia', 'attivita' => 'Tutorato di Chimica', 'ore' => '10', 'periodo' => 'novembre', 'compenso' => '', 'data_inizio' => '', 'data_fine' => '',
            'docente_persona_id' => 'm.verdi', 'docente_titolo' => 'Prof.ssa', 'docente_nome' => '', 'docente_cognome' => '', 'docente_email' => '', 'docente_cf' => ''];
    }

    /** Una lettera firmata (registro aperto) con le righe date. */
    private function lettera_(array $righe): int
    {
        $this->operatori->operatori = [['id' => 1, 'email' => self::UFFICIO, 'compiti' => 'bandi']];
        $this->bando();
        [$id, $err] = $this->servizio(ServizioIncarichi::class)->salva($this->campi(['righe' => $righe]));
        $this->assertNull($err);
        $this->db->esegui("UPDATE tutorato_incarichi SET stato = 'firmata', fine_stato = '' WHERE id = ?", [$id]);
        $this->mailer->inviate = [];

        return $id;
    }

    /** Due insegnamenti di due docenti. @return array{0: int, 1: int, 2: int, 3: int, 4: int} id lettera, riga Chimica, riga Fisica, docente Maria, docente Anna */
    private function lettera2(): array
    {
        $id = $this->lettera_([$this->riga(), $this->riga(['insegnamento' => 'Fisica', 'corso_laurea' => 'Chimica', 'attivita' => 'Tutorato di Fisica', 'ore' => '6', 'docente_persona_id' => '', 'docente_titolo' => 'Prof.',
            'docente_nome' => 'Anna', 'docente_cognome' => 'Bianchi', 'docente_email' => self::ANNA, 'docente_cf' => 'bnchnn70a41d086x'])]);
        $l = $this->lettera($id);

        return [$id, (int) $l['insegnamenti'][0]['id'], (int) $l['insegnamenti'][1]['id'], (int) $l['docenti'][0]['id'], (int) $l['docenti'][1]['id']];
    }

    /** @return list<array<string, mixed>> */
    private function a(string $email): array
    {
        return array_values(array_filter($this->mailer->inviate, static fn (array $m): bool => strtolower($m['a']) === $email));
    }

    /** @return array<string, mixed> */
    private function docente(int $id, int $n): array
    {
        return $this->lettera($id)['docenti'][$n];
    }

    private function firma(int $id, int $docenteId): ?string
    {
        $l = $this->lettera($id);
        $dc = ServizioRegistroTutorato::docenteDellaFine($l, $docenteId);
        $this->assertNotNull($dc);
        $pdf = (string) file_get_contents((string) $this->servizio(ArchivioIncarichi::class)->fineCorrente($l, $dc));

        return $this->reg()->registraFirmaFine($id, $this->firmato($pdf), 'caricamento', $docenteId);
    }

    /** «Cosa devo fare» del docente: il dettaglio delle righe dei registri del tutorato. */
    private function daFare(string $email): string
    {
        $classe = new \ReflectionClass(DaFarePersona::class);
        $da = $classe->newInstanceWithoutConstructor();
        $classe->getProperty('db')->setValue($da, $this->c->get(Database::class));
        $classe->getProperty('parti')->setValue($da, $this->c->get(\App\Tutorato\PartiIncaricoRepository::class));
        $g = $classe->getMethod('tutoratoRegistri')->invoke($da, $email);

        return implode(' | ', array_column($g['righe'], 'dettaglio'));
    }

    public function testOgniDocenteConfermaEFirmaLaSuaEIAvvisiPartonoSoloAllaFine(): void
    {
        [$id, $chimica, $fisica, $maria, $anna] = $this->lettera2();
        $r = $this->reg();
        $this->assertNull($r->aggiungi($id, '2026-09-01', 4, 'Esercizi di chimica', $chimica));
        $this->assertNull($r->aggiungi($id, '2026-09-02', 3, 'Esercizi di fisica', $fisica));
        $this->mailer->inviate = [];

        // Il tutor dichiara concluse le attività una volta sola: lo sanno tutti e due i docenti, ognuno con le sue ore
        $this->assertNull($r->richiediFine($id));
        $this->assertCount(1, $this->a(self::MARIA));
        $this->assertCount(1, $this->a(self::ANNA));
        $this->assertSame(['richiesta', 'richiesta'], array_column($this->lettera($id)['docenti'], 'fine_stato'));
        $this->assertSame('richiesta', $this->lettera($id)['fine_stato']);
        $this->assertNotNull($r->richiediFine($id), 'non si dichiara due volte');

        // Conferma: senza dire quale docente no; si guardano solo le ore dei SUOI insegnamenti
        [, $err] = $r->confermaFine($id);
        $this->assertSame('Scegli di quale docente della lettera preparare la dichiarazione.', $err);
        [, $err] = $r->confermaFine($id, 'Maria', $maria);
        $this->assertSame('Ci sono ancora 4 ore da approvare o respingere.', $err, 'le 4 di Chimica, non le 7 di tutta la lettera');
        $this->assertSame(1, $r->decidi($id, 'approvata', [], '', $maria));
        [$tokMaria, $err] = $r->confermaFine($id, 'Maria', $maria);
        $this->assertNull($err, 'le ore di Anna ancora da approvare non fermano Maria');

        $l = $this->lettera($id);
        $this->assertSame(['da_firmare', 'richiesta'], array_column($l['docenti'], 'fine_stato'), 'si prepara SOLO la sua dichiarazione');
        $this->assertSame('da_firmare', $l['fine_stato']);
        $this->assertSame(4.0, (float) $l['ore_approvate']);
        $this->assertSame($tokMaria, $l['docenti'][0]['token_fine']);
        $this->assertNull($l['docenti'][1]['fine_pdf']);
        $this->assertSame($id, (int) $this->servizio(ServizioIncarichi::class)->incaricoPerToken('fine', (string) $tokMaria)['id']);
        $this->assertSame($maria, (int) ServizioIncarichi::docenteDelLink($l, (string) $tokMaria, 'token_fine')['id']);

        $dati = $this->servizio(DocumentiIncarico::class)->datiFine($l, null, $l['docenti'][0]);
        $this->assertStringContainsString('Maria Verdi', $dati['DOCENTE']);
        $this->assertSame(['Chimica generale', 'Biologia', '4'], [$dati['INSEGNAMENTO'], $dati['CORSO'], $dati['ORE']]);

        // Il registro: chiuso per l'insegnamento di Maria, ancora aperto per quello di Anna
        $this->assertTrue(ServizioRegistroTutorato::aperto($l));
        $this->assertStringContainsString('il suo registro è chiuso', (string) $r->aggiungi($id, '2026-09-03', 1, 'Tardi', $chimica));
        $this->assertNull($r->aggiungi($id, '2026-09-03', 2, 'Altra fisica', $fisica));
        $this->assertSame('La fine delle attività non si può confermare ora.', $r->confermaFine($id, 'Maria', $maria)[1]);

        // «Cosa devo fare» e scrivania delle firme: a ognuno la sua
        $this->assertStringContainsString('dichiarazione di fine attività da firmare', $this->daFare(self::MARIA));
        $this->assertStringContainsString('conferma', $this->daFare(self::ANNA));
        $firme = $this->servizio(FirmeTutorato::class);
        $docMaria = $firme->documenti(['id' => 11, 'persona_id' => 'm.verdi']);
        $this->assertCount(1, $docMaria);
        $this->assertSame('firma_incarico.php?t=' . $tokMaria, $docMaria[0]->linkFirma);
        $this->assertSame([], $firme->documenti(['id' => 12, 'codice_fiscale' => 'BNCHNN70A41D086X']));

        // Maria firma: manca Anna, quindi la lettera resta «da firmare» e non parte nessun avviso
        $this->mailer->inviate = [];
        $this->assertNull($this->firma($id, $maria));
        $l = $this->lettera($id);
        $this->assertSame(['firmata', 'richiesta'], array_column($l['docenti'], 'fine_stato'));
        $this->assertSame('da_firmare', $l['fine_stato']);
        $this->assertNull($l['fine_firmata_il']);
        $this->assertSame([], $this->a(self::UFFICIO));
        $this->assertSame([], $this->a(self::TUTOR));
        $voci = array_column($this->servizio(ServizioPagamenti::class)->documenti($l), 'disponibile', 'chiave');
        $this->assertSame([true, false], [$voci['fine'], $voci['fine_2']]);

        // Anna approva, conferma e firma: ora la lettera è «firmata», con la somma delle ore, e partono gli avvisi
        $r->decidi($id, 'approvata', [], '', $anna);
        $this->assertNull($r->confermaFine($id, 'Anna', $anna)[1]);
        $dati = $this->servizio(DocumentiIncarico::class)->datiFine($this->lettera($id), null, $this->docente($id, 1));
        $this->assertSame(['Fisica', 'Chimica', '5'], [$dati['INSEGNAMENTO'], $dati['CORSO'], $dati['ORE']]);
        $this->mailer->inviate = [];
        $this->assertNull($this->firma($id, $anna));
        $l = $this->lettera($id);
        $this->assertSame('firmata', $l['fine_stato']);
        $this->assertSame(9.0, (float) $l['ore_approvate']);
        $this->assertNotNull($l['fine_firmata_il']);
        $this->assertCount(1, $this->a(self::UFFICIO));
        $this->assertCount(2, $this->a(self::UFFICIO)[0]['allegati'], 'una dichiarazione per docente');
        $this->assertCount(1, $this->a(self::TUTOR));
        $this->assertSame('La dichiarazione non è in attesa di firma.', $this->firma($id, $anna), 'non si firma due volte');

        // L'ufficio scarica tutte le dichiarazioni
        $pag = $this->servizio(ServizioPagamenti::class);
        $primo = $pag->documento($l, 'fine', null);
        $secondo = $pag->documento($l, 'fine_2', null);
        $this->assertNotNull($primo);
        $this->assertNotNull($secondo);
        $this->assertNotSame($primo['percorso'], $secondo['percorso']);

        // Il referente ne rimanda una sola: deve dire quale; l'altra resta firmata
        $this->mailer->inviate = [];
        $this->assertStringContainsString('scegli', (string) $pag->rimandaAlDocente($id, 'Le ore non tornano', 'Referente'));
        $this->assertNull($pag->rimandaAlDocente($id, 'Le ore non tornano', 'Referente', $anna));
        $l = $this->lettera($id);
        $this->assertSame(['firmata', 'richiesta'], array_column($l['docenti'], 'fine_stato'));
        $this->assertSame('da_firmare', $l['fine_stato']);
        $this->assertSame([self::ANNA], array_column($this->mailer->inviate, 'a'));
        $this->assertNull($r->confermaFine($id, 'Anna', $anna)[1]);
        $this->assertNull($this->firma($id, $anna));
        $this->assertSame('firmata', $this->lettera($id)['fine_stato']);
        $this->assertCount(1, $this->a(self::UFFICIO));
    }

    public function testInvioSollecitiEPromemoriaSonoPerDocente(): void
    {
        [$id, $chimica, $fisica, $maria, $anna] = $this->lettera2();
        $r = $this->reg();
        $r->aggiungi($id, '2026-09-01', 4, 'Esercizi di chimica', $chimica);
        $r->aggiungi($id, '2026-09-02', 3, 'Esercizi di fisica', $fisica);
        $r->richiediFine($id);

        // Dopo 3 giorni senza conferma il promemoria va a tutti e due
        $this->db->esegui('UPDATE tutorato_docenti SET fine_richiesta_il = NOW() - INTERVAL 4 DAY WHERE incarico_id = ?', [$id]);
        $this->mailer->inviate = [];
        $r->promemoria();
        $this->assertCount(1, $this->a(self::MARIA));
        $this->assertCount(1, $this->a(self::ANNA));

        $r->decidi($id, 'approvata', [], '', $maria);
        $r->decidi($id, 'approvata', [], '', $anna);
        $this->assertSame('Scegli a quale docente della lettera mandare la dichiarazione.', $r->inviaFineAlDocente($id, 'Rita'));
        $this->mailer->inviate = [];
        $this->assertNull($r->inviaFineAlDocente($id, 'Rita', $anna));
        $this->assertSame([self::ANNA], array_column($this->mailer->inviate, 'a'));
        $this->assertSame(['richiesta', 'da_firmare'], array_column($this->lettera($id)['docenti'], 'fine_stato'));

        // Sollecito: solo a chi deve firmare, contato sul docente
        $this->mailer->inviate = [];
        $this->assertNull($r->sollecitaFirma($id, 'Rita'));
        $this->assertSame([self::ANNA], array_column($this->mailer->inviate, 'a'));
        $this->assertStringContainsString('/firma_incarico.php?t=' . $this->docente($id, 1)['token_fine'], (string) $this->mailer->inviate[0]['corpo']);
        $this->assertNotNull($this->docente($id, 1)['sollecito_il']);
        $this->assertNull($this->docente($id, 0)['sollecito_il']);
        $this->assertStringContainsString('24 ore', (string) $r->sollecitaFirma($id, 'Rita'));
        // Più dichiarazioni in attesa: senza dire di chi è, il PDF caricato non si registra
        $this->assertNull($r->inviaFineAlDocente($id, 'Rita', $maria));
        $this->assertStringContainsString('di quale docente', (string) $r->registraFirmaFine($id, '%PDF'));
    }

    public function testUnDocenteSenzaOreApprovateNonConferma(): void
    {
        [$id, $chimica, , , $anna] = $this->lettera2();
        $this->reg()->aggiungi($id, '2026-09-01', 4, 'Esercizi di chimica', $chimica);

        $this->assertSame('Nel registro non ci sono ore approvate.', $this->reg()->confermaFine($id, 'Anna', $anna)[1]);
        $this->assertSame('', $this->lettera($id)['fine_stato']);
    }

    public function testConUnDocenteSoloTuttoComePrima(): void
    {
        $id = $this->lettera_([$this->riga()]);
        $r = $this->reg();
        $r->aggiungi($id, '2026-09-01', 4, 'Esercizi di chimica');
        $r->decidi($id, 'approvata');

        [$tok, $err] = $r->confermaFine($id, 'Maria');
        $this->assertNull($err);
        $l = $this->lettera($id);
        $this->assertSame(['da_firmare', $tok, 'da_firmare'], [$l['fine_stato'], $l['token_fine'], $l['docenti'][0]['fine_stato']]);
        $this->assertSame($l['fine_pdf'], $l['docenti'][0]['fine_pdf']);

        $this->mailer->inviate = [];
        $pdf = (string) file_get_contents((string) $this->servizio(ArchivioIncarichi::class)->fineCorrente($l));
        $this->assertNull($r->registraFirmaFine($id, $this->firmato($pdf)));
        $this->assertSame('firmata', $this->lettera($id)['fine_stato']);
        $this->assertCount(1, $this->a(self::UFFICIO)[0]['allegati']);
        $this->assertCount(1, $this->a(self::TUTOR));
        $voci = array_column($this->servizio(ServizioPagamenti::class)->documenti($this->lettera($id)), 'disponibile', 'chiave');
        $this->assertTrue($voci['fine']);
        $this->assertArrayNotHasKey('fine_2', $voci);
    }
}
