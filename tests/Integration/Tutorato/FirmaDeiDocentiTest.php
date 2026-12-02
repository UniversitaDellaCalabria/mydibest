<?php

declare(strict_types=1);

namespace Tests\Integration\Tutorato;

use App\Firme\FirmeTutorato;
use App\Tutorato\ArchivioIncarichi;
use App\Tutorato\IncaricoRepository;
use App\Tutorato\PartiIncaricoRepository;
use App\Tutorato\ServizioIncarichi;
use App\Tutorato\ServizioRegistroTutorato;

/**
 * T4: una lettera con più docenti si firma uno dopo l'altro (ogni firma PAdES si aggiunge al file della firma prima). Il link e l'email vanno solo al docente
 * di turno; dopo l'ultimo la lettera fa quello che faceva con uno solo (Direttore nel portale); i link di una lettera di prima funzionano come sempre.
 */
final class FirmaDeiDocentiTest extends TutoratoBase
{
    private function srv(): ServizioIncarichi
    {
        return $this->servizio(ServizioIncarichi::class);
    }

    /** @return array<string, string> */
    private function riga(array $v = []): array
    {
        return $v + ['insegnamento' => 'Chimica generale', 'corso_laurea' => 'Biologia', 'attivita' => 'Tutorato di Chimica', 'ore' => '10', 'periodo' => 'novembre', 'compenso' => '', 'data_inizio' => '', 'data_fine' => '',
            'docente_persona_id' => 'm.verdi', 'docente_titolo' => 'Prof.ssa', 'docente_nome' => '', 'docente_cognome' => '', 'docente_email' => '', 'docente_cf' => ''];
    }

    /** @return array<string, string> il secondo docente, scritto a mano */
    private function secondoDocente(): array
    {
        return ['insegnamento' => 'Fisica', 'docente_persona_id' => '', 'docente_titolo' => 'Prof.', 'docente_nome' => 'Anna', 'docente_cognome' => 'Bianchi', 'docente_email' => 'anna.bianchi@x.it', 'docente_cf' => 'bnchnn70a41d086x'];
    }

    /** Una lettera confermata dallo studente, con i docenti indicati (righe del modulo); l'email dei docenti si azzera. */
    private function confermata(array $righe): int
    {
        $this->bando();
        [$id, $err] = $this->srv()->salva($this->campi(['righe' => $righe]));
        $this->assertNull($err);
        $this->assertNull($this->srv()->invia($id));
        $this->mailer->inviate = [];
        $this->assertNull($this->srv()->conferma($id, ['id' => 7, 'codice_fiscale' => 'rsslcu00a31d086x'], ['metodo' => 'spid', 'livello' => 2, 'idp' => 'https://idp.test', 'spid_code' => 'ABC123']));

        return $id;
    }

    private function pdf(int $id): string
    {
        return (string) file_get_contents((string) $this->servizio(ArchivioIncarichi::class)->pdfCorrente($this->lettera($id)));
    }

    /** @return list<array<string, mixed>> */
    private function a(string $email): array
    {
        return array_values(array_filter($this->mailer->inviate, static fn (array $m): bool => strtolower($m['a']) === $email));
    }

    private function tokenNellaMail(array $mail): string
    {
        $this->assertSame(1, preg_match('~/firma_incarico\.php\?t=([a-f0-9]{40})~', (string) $mail['corpo'], $m));

        return $m[1];
    }

    /** @return list<string> */
    private function eventiFirmaDocente(int $id): array
    {
        return array_values(array_map(static fn (array $e): string => (string) $e['testo'], array_filter($this->srv()->eventi($id), static fn (array $e): bool => $e['tipo'] === 'firma_docente')));
    }

    public function testDueDocentiFirmanoUnoDopoLAltroEPoiPassaAlDirettore(): void
    {
        $id = $this->confermata([$this->riga(), $this->riga($this->secondoDocente())]);

        // La conferma dello studente: link ed email SOLO al primo docente
        $this->assertSame(['maria.verdi@x.it'], array_column($this->mailer->inviate, 'a'));
        $l = $this->lettera($id);
        $this->assertSame('confermata', $l['stato']);
        [$d1, $d2] = $l['docenti'];
        $token1 = $this->tokenNellaMail($this->mailer->inviate[0]);
        $this->assertSame([$token1, $token1, null, null], [$d1['token_firma'], $l['token_docente'], $d2['token_firma'], $d1['firmata_il']], 'il link del docente 1 è anche nella colonna della lettera, il docente 2 non ne ha ancora');
        $this->assertSame($d1['id'], ServizioIncarichi::docenteDiTurno($l)['id']);
        $this->assertSame($id, (int) $this->srv()->incaricoPerToken('docente', $token1)['id']);

        // Firma del docente 1: la lettera resta «in firma dai docenti», l'email con il link nuovo va solo al docente 2
        $this->mailer->inviate = [];
        $dopo1 = $this->firmato($this->pdf($id));
        $this->assertNull($this->srv()->registraFirma($id, 'docente', $dopo1, 'caricamento'));
        $l = $this->lettera($id);
        $this->assertSame('confermata', $l['stato'], 'manca il docente 2');
        $this->assertNotNull($l['docenti'][0]['firmata_il']);
        $this->assertNull($l['docenti'][1]['firmata_il']);
        $this->assertSame(['anna.bianchi@x.it'], array_column($this->mailer->inviate, 'a'), 'né il Direttore né il docente 1');
        $token2 = $this->tokenNellaMail($this->mailer->inviate[0]);
        $this->assertNotSame($token1, $token2);
        $this->assertSame($token2, $l['docenti'][1]['token_firma']);
        $this->assertSame($token1, $l['token_docente'], 'la colonna segue il docente 1 (il riassunto)');
        $this->assertStringContainsString('Gentile Prof. Anna Bianchi', (string) $this->mailer->inviate[0]['corpo'], 'l\'email è per il docente 2, non per il primo');
        $this->assertSame($l['docenti'][1]['id'], ServizioIncarichi::docenteDiTurno($l)['id']);
        $this->assertSame($id, (int) $this->srv()->incaricoPerToken('docente', $token2)['id']);
        $this->assertSame($id, (int) $this->srv()->incaricoPerToken('docente', $token1)['id'], 'il link del docente 1 resta valido (la pagina dice «hai già firmato»)');
        $this->assertSame(['Firmata in PAdES dal docente 1 di 2 (caricamento)'], $this->eventiFirmaDocente($id));
        $this->assertSame('', (string) $l['firmata_docente_il'] ?? '', 'la lettera non è ancora firmata dal docente');

        // Il docente 2 firma il file scaricato prima della firma del docente 1 (senza la sua firma): il file è rifiutato come al solito («byte di prima»)
        $originale = $this->pdf($id);
        $vecchio = substr($originale, 0, (int) strpos($originale, "\n%%FIRMA")) . "\n%%FIRMA del docente 2 sul file senza la firma del docente 1\n";
        $this->assertStringStartsWith('Il PDF firmato non corrisponde alla lettera', (string) $this->srv()->registraFirma($id, 'docente', $vecchio));
        $this->assertSame('confermata', $this->lettera($id)['stato']);
        $this->assertSame([], $this->a('direttore@x.it'));

        // Firma del docente 2 sull'ultima versione: ora la lettera va al Direttore, che riceve i nomi di tutti i docenti
        $this->assertNull($this->srv()->registraFirma($id, 'docente', $this->firmato($originale), 'caricamento'));
        $l = $this->lettera($id);
        $this->assertSame('firmata_docente', $l['stato']);
        $this->assertNotNull($l['docenti'][1]['firmata_il']);
        $this->assertNotEmpty($l['firmata_docente_il']);
        $this->assertNotEmpty($l['token_direttore']);
        $direttore = $this->a('direttore@x.it');
        $this->assertCount(1, $direttore);
        $this->assertStringContainsString('Prof. Maria Verdi e Prof. Anna Bianchi', (string) $direttore[0]['corpo']);
        $this->assertSame(['Firmata in PAdES dal docente 1 di 2 (caricamento)', 'Firmata in PAdES dal docente 2 di 2 (caricamento)'], $this->eventiFirmaDocente($id));
        $this->assertSame('La lettera non è in attesa di questa firma.', $this->srv()->registraFirma($id, 'docente', $this->firmato($this->pdf($id))), 'un docente non firma due volte');
    }

    public function testLaFirmaDelDocenteDiTurnoSiAggiungeAlFileDellaFirmaPrima(): void
    {
        $id = $this->confermata([$this->riga(), $this->riga($this->secondoDocente())]);
        $this->assertNull($this->srv()->registraFirma($id, 'docente', $this->firmato($this->pdf($id))));
        $this->assertSame(1, substr_count($this->pdf($id), '%%FIRMA'));
        $this->assertNull($this->srv()->registraFirma($id, 'docente', $this->firmato($this->pdf($id))));
        $this->assertSame(2, substr_count($this->pdf($id), '%%FIRMA'), 'il file finale ha le firme di tutti e due');
    }

    public function testIlSollecitoVaSoloAlDocenteDiTurno(): void
    {
        $id = $this->confermata([$this->riga(), $this->riga($this->secondoDocente())]);
        $registro = $this->servizio(ServizioRegistroTutorato::class);

        $this->mailer->inviate = [];
        $this->assertNull($registro->sollecitaFirma($id, 'Anna'));
        $this->assertSame(['maria.verdi@x.it'], array_column($this->mailer->inviate, 'a'));

        $this->assertNull($this->srv()->registraFirma($id, 'docente', $this->firmato($this->pdf($id))));
        $this->assertSame(0, (int) $this->lettera($id)['solleciti']);
        $this->assertNull($this->lettera($id)['sollecito_il'], 'dopo la firma il conteggio dei solleciti riparte per il docente dopo');
        $this->mailer->inviate = [];
        $this->assertNull($registro->sollecitaFirma($id, 'Anna'));
        $this->assertSame(['anna.bianchi@x.it'], array_column($this->mailer->inviate, 'a'));
        $token2 = $this->lettera($id)['docenti'][1]['token_firma'];
        $this->assertStringContainsString('/firma_incarico.php?t=' . $token2, (string) $this->mailer->inviate[0]['corpo']);
        $this->assertStringContainsString('Gentile', (string) $this->mailer->inviate[0]['corpo']);
    }

    public function testLaScrivaniaDelleFirmeMostraLaLetteraSoloAlDocenteDiTurno(): void
    {
        $id = $this->confermata([$this->riga(), $this->riga($this->secondoDocente())]);
        $firme = $this->servizio(FirmeTutorato::class);
        $maria = ['id' => 11, 'persona_id' => 'm.verdi'];
        $anna = ['id' => 12, 'codice_fiscale' => 'BNCHNN70A41D086X'];
        $token1 = $this->lettera($id)['token_docente'];

        $docMaria = $firme->documenti($maria);
        $this->assertCount(1, $docMaria);
        $this->assertSame('firma_incarico.php?t=' . $token1, $docMaria[0]->linkFirma);
        $this->assertSame('tutorato', $docMaria[0]->tipo);
        $this->assertSame($id, $docMaria[0]->id);
        $this->assertStringContainsString('docente 1 di 2', $docMaria[0]->dettaglio);
        $this->assertSame([], $firme->documenti($anna), 'il docente 2 la vede quando tocca a lui');

        $this->assertNull($this->srv()->registraFirma($id, 'docente', $this->firmato($this->pdf($id))));
        $this->assertSame([], $firme->documenti($maria), 'il docente 1 ha firmato');
        $docAnna = $firme->documenti($anna);
        $this->assertCount(1, $docAnna);
        $this->assertSame('firma_incarico.php?t=' . $this->lettera($id)['docenti'][1]['token_firma'], $docAnna[0]->linkFirma);
        $this->assertStringContainsString('docente 2 di 2', $docAnna[0]->dettaglio);
        // La stessa persona non è l'altro docente: il link del docente 2 non vale per Maria
        $this->assertFalse($this->srv()->firmatario($this->lettera($id), 'docente', $maria, $this->lettera($id)['docenti'][1]));
        $this->assertTrue($this->srv()->firmatario($this->lettera($id), 'docente', $anna, $this->lettera($id)['docenti'][1]));
    }

    public function testUnaLetteraDiPrimaConIlLinkVecchioFirmaComeSempre(): void
    {
        $id = $this->confermata([$this->riga()]);
        $token = $this->lettera($id)['token_docente'];
        // Come prima della v156: la lettera ha solo le colonne, i docenti e le righe si copiano dalla migrazione, con lo stesso link
        $this->db->esegui('DELETE FROM tutorato_docenti WHERE incarico_id = ?', [$id]);
        $this->db->esegui('DELETE FROM tutorato_insegnamenti WHERE incarico_id = ?', [$id]);
        $this->assertTrue($this->servizio(PartiIncaricoRepository::class)->copiaDalleColonne());
        $l = $this->lettera($id);
        $this->assertCount(1, $l['docenti']);
        $this->assertSame($token, $l['docenti'][0]['token_firma']);
        $this->assertSame($id, $this->servizio(IncaricoRepository::class)->idPerToken('docente', $token));
        $this->assertSame($l['docenti'][0]['id'], ServizioIncarichi::docenteDelLink($l, $token)['id']);
        $this->assertNull(ServizioIncarichi::docenteDelLink($l, str_repeat('0', 40)));
        $this->assertTrue($this->srv()->firmatario($l, 'docente', ['id' => 1, 'persona_id' => 'm.verdi'], ServizioIncarichi::docenteDelLink($l, $token)));

        $this->mailer->inviate = [];
        $this->assertNull($this->srv()->registraFirma($id, 'docente', $this->firmato($this->pdf($id)), 'caricamento'));
        $l = $this->lettera($id);
        $this->assertSame('firmata_docente', $l['stato']);
        $this->assertNotNull($l['docenti'][0]['firmata_il']);
        $this->assertSame(['direttore@x.it'], array_column($this->mailer->inviate, 'a'));
        $this->assertStringContainsString('Prof. Maria Verdi', (string) $this->mailer->inviate[0]['corpo']);
        $this->assertSame(['Firmata in PAdES dal docente (caricamento)'], $this->eventiFirmaDocente($id), 'con un docente il testo è quello di sempre');
    }

    public function testUnaLetteraSenzaRigheNeiDocentiUsaLeColonne(): void
    {
        // Le lettere inserite a mano (prove, dati non ancora copiati): il docente è quello delle colonne, con il suo link
        $i = ['id' => 5, 'stato' => 'confermata', 'confermata_il' => '2026-10-01 10:00:00', 'docente_persona_id' => 'm.verdi', 'docente_titolo' => 'Prof.ssa', 'docente_nome' => 'Maria', 'docente_cognome' => 'Verdi',
            'docente_email' => 'maria@x.it', 'docente_cf' => '', 'token_docente' => str_repeat('a', 40), 'firmata_docente_il' => null];
        $turno = ServizioIncarichi::docenteDiTurno($i);
        $this->assertSame([str_repeat('a', 40), 'maria@x.it', '2026-10-01 10:00:00'], [$turno['token_firma'], $turno['email'], $turno['attesa_dal']]);
        $this->assertNull(ServizioIncarichi::docenteDiTurno(['firmata_docente_il' => '2026-10-02 10:00:00'] + $i), 'ha già firmato');
    }
}
