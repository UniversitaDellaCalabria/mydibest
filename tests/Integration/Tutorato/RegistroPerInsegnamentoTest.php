<?php

declare(strict_types=1);

namespace Tests\Integration\Tutorato;

use App\Tutorato\ServizioIncarichi;
use App\Tutorato\ServizioRegistroTutorato;

/**
 * T5: il registro delle ore per insegnamento. Il tutor di una lettera con più insegnamenti dice a quale appartiene ogni attività (e ogni insegnamento ha le sue
 * ore); ogni docente vede e approva solo le righe dei suoi insegnamenti; il promemoria delle ore da approvare va a ogni docente per le sue.
 */
final class RegistroPerInsegnamentoTest extends TutoratoBase
{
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

    /** @return array<string, string> il secondo insegnamento, di un altro docente scritto a mano */
    private function rigaFisica(): array
    {
        return $this->riga(['insegnamento' => 'Fisica', 'corso_laurea' => 'Chimica', 'attivita' => 'Tutorato di Fisica', 'ore' => '6', 'docente_persona_id' => '', 'docente_titolo' => 'Prof.', 'docente_nome' => 'Anna',
            'docente_cognome' => 'Bianchi', 'docente_email' => 'anna.bianchi@x.it', 'docente_cf' => 'bnchnn70a41d086x']);
    }

    /** Una lettera firmata da tutti con due insegnamenti di due docenti (il registro è aperto); ritorna [id lettera, id riga Chimica, id riga Fisica]. */
    private function lettera2(): array
    {
        $this->bando();
        $s = $this->servizio(ServizioIncarichi::class);
        [$id, $err] = $s->salva($this->campi(['righe' => [$this->riga(), $this->rigaFisica()]]));
        $this->assertNull($err);
        $this->db->esegui("UPDATE tutorato_incarichi SET stato = 'firmata', fine_stato = '' WHERE id = ?", [$id]);
        $this->mailer->inviate = [];
        $l = $this->lettera($id);

        return [$id, (int) $l['insegnamenti'][0]['id'], (int) $l['insegnamenti'][1]['id']];
    }

    /** @return list<array<string, mixed>> */
    private function a(string $email): array
    {
        return array_values(array_filter($this->mailer->inviate, static fn (array $m): bool => strtolower($m['a']) === $email));
    }

    public function testIlTutorSceglieL_InsegnamentoEOgniUnoHaLeSueOre(): void
    {
        [$id, $chimica, $fisica] = $this->lettera2();
        $r = $this->reg();

        $this->assertSame("Scegli l'insegnamento.", $r->aggiungi($id, '2026-09-01', 2, 'x'));
        $this->assertSame("L'insegnamento scelto non è di questo incarico.", $r->aggiungi($id, '2026-09-01', 2, 'x', 999999));
        $this->assertNull($r->aggiungi($id, '2026-09-01', 4, 'Esercizi di chimica', $chimica));
        $this->assertNull($r->aggiungi($id, '2026-09-02', 6, 'Esercizi di fisica', $fisica));
        // Le ore sono dell'insegnamento: Fisica ha 6 ore (finite), Chimica ne ha ancora 6 anche se in tutto ne sono state segnate 10 su 16
        $this->assertSame('Con queste ore superi le 6 ore dell\'insegnamento «Fisica» (già segnate: 6).', $r->aggiungi($id, '2026-09-03', 0.5, 'Altro', $fisica));
        $this->assertNull($r->aggiungi($id, '2026-09-03', 6, 'Altra chimica', $chimica));
        $this->assertSame('Con queste ore superi le 10 ore dell\'insegnamento «Chimica generale» (già segnate: 10).', $r->aggiungi($id, '2026-09-04', 1, 'Troppe', $chimica));

        $righe = $r->righe($id);
        $this->assertSame([$chimica, $fisica, $chimica], array_map('intval', array_column($righe, 'insegnamento_riga_id')));
        $l = $this->lettera($id);
        $per = ServizioRegistroTutorato::orePerInsegnamento($l, $righe);
        $this->assertSame([[10.0, 10.0], [6.0, 6.0]], array_map(static fn (array $x): array => [$x['ore']['totale'], $x['previste']], $per));

        // «Ripeti l'ultima» resta sullo stesso insegnamento; correggere una riga senza dire l'insegnamento lo mantiene, dirlo la sposta
        $this->assertNull($r->modifica($id, (int) $righe[1]['id'], '2026-09-02', 5, 'Esercizi di fisica'));
        $this->assertSame($fisica, (int) $r->righe($id)[1]['insegnamento_riga_id']);
        $this->assertSame("Con queste ore superi le 10 ore dell'insegnamento «Chimica generale» (già segnate: 10).", $r->modifica($id, (int) $righe[1]['id'], '2026-09-02', 5, 'Sposto', $chimica), 'spostata su Chimica supererebbe le sue ore');
        $this->assertNull($r->modifica($id, (int) $righe[2]['id'], '2026-09-03', 1, 'Spostata', $fisica), 'Fisica ora ha 5 ore segnate su 6: 1 ora ci sta');
        $this->assertSame($fisica, (int) $r->righe($id)[2]['insegnamento_riga_id']);
    }

    public function testConUnInsegnamentoSoloNienteDaScegliere(): void
    {
        $this->bando();
        $s = $this->servizio(ServizioIncarichi::class);
        [$id] = $s->salva($this->campi());
        $this->db->esegui("UPDATE tutorato_incarichi SET stato = 'firmata', fine_stato = '' WHERE id = ?", [$id]);
        $r = $this->reg();

        $this->assertNull($r->aggiungi($id, '2026-09-01', 2, 'x'), 'senza dire l\'insegnamento');
        $this->assertNull($r->aggiungi($id, '2026-09-02', 2, 'y', 123456), 'l\'insegnamento si ignora: è uno solo');
        $this->assertSame([null, null], array_column($r->righe($id), 'insegnamento_riga_id'), 'le righe di una lettera con un insegnamento solo restano senza insegnamento (= il primo)');
        $this->assertSame('Con queste ore superi le 10 ore dell\'incarico (già segnate: 4).', $r->aggiungi($id, '2026-09-03', 7, 'z'));
    }

    public function testOgniDocenteVedeEApprovaSoloLeSueRighe(): void
    {
        [$id, $chimica, $fisica] = $this->lettera2();
        $r = $this->reg();
        $r->aggiungi($id, '2026-09-01', 4, 'Esercizi di chimica', $chimica);
        $r->aggiungi($id, '2026-09-02', 3, 'Esercizi di fisica', $fisica);
        $r->aggiungi($id, '2026-09-03', 2, 'Ancora chimica', $chimica);
        [$c1, $f1, $c2] = array_map(static fn (array $x): int => (int) $x['id'], $r->righe($id));

        // Chi è docente: ognuno dei due, con il proprio docente; chi non c'entra, nessuna lettera
        $maria = $r->incarichiRegistro(['id' => 8, 'email' => 'maria.verdi@x.it', 'codice_fiscale' => '']);
        $anna = $r->incarichiRegistro(['id' => 9, 'email' => 'anna.bianchi@x.it', 'codice_fiscale' => '']);
        $annaPerCf = $r->incarichiRegistro(['id' => 10, 'email' => '', 'codice_fiscale' => 'BNCHNN70A41D086X']);
        $this->assertSame(['docente', 'docente', 'docente'], [$maria[0]['_ruolo'], $anna[0]['_ruolo'], $annaPerCf[0]['_ruolo']]);
        $this->assertNotSame($maria[0]['_docente_id'], $anna[0]['_docente_id']);
        $this->assertSame($anna[0]['_docente_id'], $annaPerCf[0]['_docente_id']);
        $this->assertSame([], $r->incarichiRegistro(['id' => 11, 'email' => 'nessuno@x.it', 'codice_fiscale' => 'ZZZZZZ00A00A000A']));
        $tutor = $r->incarichiRegistro(['id' => 7, 'codice_fiscale' => 'rsslcu00a31d086x']);
        $this->assertSame('tutor', $tutor[0]['_ruolo']);

        // Ognuno vede solo le sue righe; il tutor le vede tutte
        $id_di = static fn (array $righe): array => array_map(static fn (array $x): int => (int) $x['id'], $righe);
        $this->assertSame([$c1, $c2], $id_di($r->righePer($maria[0])));
        $this->assertSame([$f1], $id_di($r->righePer($anna[0])));
        $this->assertSame([$c1, $f1, $c2], $id_di($r->righePer($tutor[0])));
        $this->assertSame([6.0, 12.0], [ServizioRegistroTutorato::previste($anna[0], $anna[0]['_docente_id']), 12.0], 'previste di Anna: solo le ore di Fisica (6)');

        // Anna non può approvare né respingere una riga di Maria, nemmeno indicandola
        $this->assertSame(0, $r->decidi($id, 'approvata', [$c1], '', $anna[0]['_docente_id']));
        $this->assertSame(0, $r->decidi($id, 'respinta', [$c1, $c2], 'no', $anna[0]['_docente_id']));
        $this->assertSame(['inviata', 'inviata', 'inviata'], array_column($r->righe($id), 'stato'));
        // «Approva tutte» di Anna tocca solo Fisica
        $this->assertSame(1, $r->decidi($id, 'approvata', [], '', $anna[0]['_docente_id']));
        $this->assertSame(['inviata', 'approvata', 'inviata'], array_column($r->righe($id), 'stato'));
        // Maria respinge una sua riga e approva l'altra; la riga di Anna resta com'è
        $this->assertSame(1, $r->decidi($id, 'respinta', [$c2], 'nota', $maria[0]['_docente_id']));
        $this->assertSame(1, $r->decidi($id, 'approvata', [], '', $maria[0]['_docente_id']));
        $this->assertSame(['approvata', 'approvata', 'respinta'], array_column($r->righe($id), 'stato'));
        $this->assertSame('', $r->righe($id)[1]['nota_docente'], 'la nota di Maria non è finita sulla riga di Anna');
    }

    public function testIlPromemoriaDelleOreVaAOgniDocentePerLeSue(): void
    {
        [$id, $chimica, $fisica] = $this->lettera2();
        $r = $this->reg();
        $r->aggiungi($id, '2026-09-01', 4, 'Esercizi di chimica', $chimica);
        $r->aggiungi($id, '2026-09-02', 3, 'Esercizi di fisica', $fisica);
        [$c1, $f1] = array_map(static fn (array $x): int => (int) $x['id'], $r->righe($id));
        $this->mailer->inviate = [];

        // Nessuna riga da più di 7 giorni: nessun promemoria
        $r->promemoria();
        $this->assertSame([], array_merge($this->a('maria.verdi@x.it'), $this->a('anna.bianchi@x.it')));

        // Solo la riga di Maria è vecchia: il promemoria va a lei e non ad Anna
        $this->db->esegui('UPDATE tutorato_registro SET creata_il = NOW() - INTERVAL 8 DAY WHERE id = ?', [$c1]);
        $r->promemoria();
        $this->assertCount(1, $this->a('maria.verdi@x.it'));
        $this->assertSame([], $this->a('anna.bianchi@x.it'));
        $this->assertNotNull($this->db->valore('SELECT promemoria_il FROM tutorato_docenti WHERE incarico_id = ? AND ordine = 1', [$id]));
        $this->assertNull($this->db->valore('SELECT promemoria_il FROM tutorato_docenti WHERE incarico_id = ? AND ordine = 2', [$id]));

        // Ora è vecchia anche quella di Anna: il promemoria va a lei, e Maria non ne riceve un secondo (uno ogni 7 giorni)
        $this->db->esegui('UPDATE tutorato_registro SET creata_il = NOW() - INTERVAL 8 DAY WHERE id = ?', [$f1]);
        $this->mailer->inviate = [];
        $r->promemoria();
        $this->assertSame([], $this->a('maria.verdi@x.it'));
        $this->assertCount(1, $this->a('anna.bianchi@x.it'));
        $this->assertStringContainsString('registro_tutorato.php?id=' . $id, (string) $this->a('anna.bianchi@x.it')[0]['corpo']);
    }
}
