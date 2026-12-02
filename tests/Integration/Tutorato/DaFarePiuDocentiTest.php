<?php

declare(strict_types=1);

namespace Tests\Integration\Tutorato;

use App\Core\Database;
use App\Portale\ApprovazioniDocente;
use App\Portale\DaFarePersona;
use App\Tutorato\ArchivioIncarichi;
use App\Tutorato\ServizioIncarichi;
use App\Tutorato\ServizioRegistroTutorato;

/**
 * T8: dove si cerca UNA persona si guardano i docenti della lettera, non solo il primo. La firma sta nel «Cosa devo fare» del docente di turno; la tessera e
 * «Le mie approvazioni» contano solo le sue righe e la sua fine attività; il promemoria al tutor continua sugli insegnamenti ancora aperti.
 */
final class DaFarePiuDocentiTest extends TutoratoBase
{
    private const MARIA = 'maria.verdi@x.it';
    private const ANNA = 'anna.bianchi@x.it';
    private const TUTOR = 'luca@x.it';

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

    /** Una lettera in bozza con Chimica (Maria) e Fisica (Anna). */
    private function lettera2(): int
    {
        $this->operatori->operatori = [['id' => 1, 'email' => 'admin@x.it', 'compiti' => 'bandi']];
        $this->bando();
        [$id, $err] = $this->servizio(ServizioIncarichi::class)->salva($this->campi(['righe' => [$this->riga(), $this->riga(['insegnamento' => 'Fisica', 'corso_laurea' => 'Chimica',
            'attivita' => 'Tutorato di Fisica', 'ore' => '6', 'docente_persona_id' => '', 'docente_titolo' => 'Prof.', 'docente_nome' => 'Anna', 'docente_cognome' => 'Bianchi', 'docente_email' => self::ANNA,
            'docente_cf' => 'bnchnn70a41d086x'])]]));
        $this->assertNull($err);

        return $id;
    }

    /** La stessa lettera con il registro aperto. @return array{0: int, 1: int, 2: int, 3: int, 4: int} id lettera, riga Chimica, riga Fisica, docente Maria, docente Anna */
    private function aperta(): array
    {
        $id = $this->lettera2();
        $this->db->esegui("UPDATE tutorato_incarichi SET stato = 'firmata', fine_stato = '', firmata_direttore_il = '2026-09-01 10:00:00' WHERE id = ?", [$id]);
        $this->mailer->inviate = [];
        $l = $this->lettera($id);

        return [$id, (int) $l['insegnamenti'][0]['id'], (int) $l['insegnamenti'][1]['id'], (int) $l['docenti'][0]['id'], (int) $l['docenti'][1]['id']];
    }

    /** Un gruppo di «Cosa devo fare» (tutoratoLettere, tutoratoRegistri). @return array<string, mixed> */
    private function daFare(string $fonte, string $email): array
    {
        $classe = new \ReflectionClass(DaFarePersona::class);
        $da = $classe->newInstanceWithoutConstructor();
        $classe->getProperty('db')->setValue($da, $this->c->get(Database::class));
        $classe->getProperty('parti')->setValue($da, $this->c->get(\App\Tutorato\PartiIncaricoRepository::class));

        return $classe->getMethod($fonte)->invoke($da, $email);
    }

    /** Il numero della tessera «registro» (e di «Le mie approvazioni») per un docente. */
    private function daControllare(string $email): int
    {
        $utente = ['id' => 8, 'email' => $email, 'codice_fiscale' => ''];
        $tessera = count(array_filter($this->reg()->incarichiRegistro($utente), [$this->reg(), 'daControllare']));

        // Le altre fonti di «Le mie approvazioni» qui non ci sono: contano zero e scrivono nel log, che si manda in un file a parte
        $classe = new \ReflectionClass(ApprovazioniDocente::class);
        $approvazioni = $classe->newInstanceWithoutConstructor();
        $classe->getProperty('registri')->setValue($approvazioni, $this->reg());
        $prima = (string) ini_set('error_log', $this->envFile);
        try {
            $this->assertSame($tessera, $approvazioni->perUtente($utente)['registri']);
        } finally {
            ini_set('error_log', $prima);
        }

        return $tessera;
    }

    public function testLaFirmaDellaLetteraStaNelDaFareSoloDelDocenteDiTurno(): void
    {
        $srv = $this->servizio(ServizioIncarichi::class);
        $id = $this->lettera2();
        $this->assertNull($srv->invia($id));
        $this->assertNull($srv->conferma($id, ['id' => 7, 'codice_fiscale' => 'rsslcu00a31d086x'], ['metodo' => 'spid', 'livello' => 2, 'idp' => 'https://idp.test', 'spid_code' => 'ABC123']));

        $maria = $this->daFare('tutoratoLettere', self::MARIA);
        $this->assertSame(1, $maria['n']);
        $this->assertSame('firma_incarico.php?t=' . $this->lettera($id)['docenti'][0]['token_firma'], $maria['righe'][0]['link']);
        $this->assertSame(0, $this->daFare('tutoratoLettere', self::ANNA)['n'], 'non è ancora il suo turno');

        $pdf = (string) file_get_contents((string) $this->servizio(ArchivioIncarichi::class)->pdfCorrente($this->lettera($id)));
        $this->assertNull($srv->registraFirma($id, 'docente', $this->firmato($pdf), 'caricamento'));
        $this->assertSame('confermata', $this->lettera($id)['stato']);

        $this->assertSame(0, $this->daFare('tutoratoLettere', self::MARIA)['n'], 'ha già firmato');
        $anna = $this->daFare('tutoratoLettere', self::ANNA);
        $this->assertSame(1, $anna['n']);
        $this->assertSame('firma_incarico.php?t=' . $this->lettera($id)['docenti'][1]['token_firma'], $anna['righe'][0]['link']);
    }

    public function testTesseraEApprovazioniContanoSoloLeRigheELaFineDelDocente(): void
    {
        [$id, $chimica, $fisica, $maria] = $this->aperta();
        $r = $this->reg();

        // Una riga di Fisica: riguarda solo Anna
        $this->assertNull($r->aggiungi($id, '2026-09-02', 3, 'Esercizi di fisica', $fisica));
        $this->assertSame(0, $this->daControllare(self::MARIA));
        $this->assertSame(1, $this->daControllare(self::ANNA));
        $this->assertSame(0, $this->daFare('tutoratoRegistri', self::MARIA)['n']);
        $this->assertStringEndsWith(': 1 attività da approvare', $this->daFare('tutoratoRegistri', self::ANNA)['righe'][0]['dettaglio']);

        // Fine dichiarata: Maria approva e conferma. La sua parte è fatta, quella di Anna no (anche se la lettera ora dice «da firmare»)
        $this->assertNull($r->aggiungi($id, '2026-09-01', 4, 'Esercizi di chimica', $chimica));
        $this->assertNull($r->richiediFine($id));
        $this->db->esegui("UPDATE tutorato_docenti SET fine_richiesta_il = '2026-09-01 10:00:00' WHERE incarico_id = ?", [$id]);
        $r->decidi($id, 'approvata', [], '', $maria);
        $this->assertNull($r->confermaFine($id, 'Maria', $maria)[1]);
        $this->assertSame('da_firmare', $this->lettera($id)['fine_stato']);
        $this->assertSame(0, $this->daControllare(self::MARIA));
        $this->assertSame(1, $this->daControllare(self::ANNA));
        $this->assertStringEndsWith(': dichiarazione di fine attività da firmare', $this->daFare('tutoratoRegistri', self::MARIA)['righe'][0]['dettaglio']);
        $this->assertStringContainsString('conferma', $this->daFare('tutoratoRegistri', self::ANNA)['righe'][0]['dettaglio']);

        // Il sollecito della firma conta da quando è pronta la SUA dichiarazione, non dall'ultima modifica della lettera
        $this->assertStringStartsWith('2026-10-05', (string) $this->lettera($id)['docenti'][0]['fine_richiesta_il']);
        $this->db->esegui("UPDATE tutorato_docenti SET fine_richiesta_il = '2026-09-10 10:00:00' WHERE id = ?", [$maria]);
        $this->db->esegui("UPDATE tutorato_incarichi SET aggiornata_il = '2026-10-05 11:00:00', promemoria_tutor_il = '2026-10-05 11:00:00' WHERE id = ?", [$id]);
        $this->mailer->inviate = [];
        $r->promemoria();
        $solleciti = array_values(array_filter($this->mailer->inviate, static fn (array $m): bool => str_contains((string) $m['oggetto'], 'Sollecito')));
        $this->assertSame([self::MARIA], array_map(static fn (array $m): string => strtolower($m['a']), $solleciti));
        $this->assertStringContainsString('10/09/2026', (string) $solleciti[0]['corpo']);
    }

    public function testIlPromemoriaAlTutorContinuaSugliInsegnamentiAncoraAperti(): void
    {
        [$id, $chimica, , $maria] = $this->aperta();
        $r = $this->reg();
        // Chimica ha attività di pochi giorni fa ed è già confermata da Maria; su Fisica non c'è niente
        $this->assertNull($r->aggiungi($id, '2026-10-02', 4, 'Esercizi di chimica', $chimica));
        $r->decidi($id, 'approvata', [], '', $maria);
        $this->assertNull($r->confermaFine($id, 'Maria', $maria)[1]);
        $this->mailer->inviate = [];

        $r->promemoria();

        $alTutor = array_values(array_filter($this->mailer->inviate, static fn (array $m): bool => strtolower($m['a']) === self::TUTOR));
        $this->assertCount(1, $alTutor, 'il registro fermo di Fisica si segnala anche se Maria ha già confermato');
        $this->assertStringContainsString('non segni attività nel registro', (string) $alTutor[0]['corpo']);
        $this->assertStringContainsString('Ore segnate: 0 su 6', (string) $alTutor[0]['corpo'], 'ore del solo insegnamento ancora aperto');
    }
}
