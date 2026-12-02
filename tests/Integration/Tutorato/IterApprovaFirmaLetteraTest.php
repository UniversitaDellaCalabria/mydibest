<?php

declare(strict_types=1);

namespace Tests\Integration\Tutorato;

use App\Core\Orologio;
use App\Infrastructure\Pdf\FirmePades;
use App\Infrastructure\Pdf\VerificaFirme;
use App\Infrastructure\Sicurezza\Cifratura;
use App\Protocollo\GiroIter;
use App\Protocollo\InvioProtocollo;
use App\Tutorato\ArchivioIncarichi;
use App\Tutorato\AvvioIterLettera;
use App\Tutorato\BandoRepository;
use App\Tutorato\Costanti;
use App\Tutorato\DichiarazioneIndividuale;
use App\Tutorato\PacchettoTicket;
use App\Tutorato\ProtocollaLetteraInTitulus;
use App\Tutorato\ProtocolloAutomaticoLettera;
use App\Tutorato\SeguitoLettera;
use App\Tutorato\ServizioDichiarazione;
use App\Tutorato\ServizioIncarichi;
use App\Tutorato\ServizioRegistroTutorato;
use App\Tutorato\Vista\StatiIncarico;
use RuntimeException;
use Unical\Titulus\ClienteTitulus;
use Unical\Titulus\ConfigTitulus;
use Unical\Titulus\FabbricaClienteTitulus;
use Unical\Titulus\LettoreXmlTitulus;
use ZipArchive;

/**
 * Le lettere di tutorato con la regola «tutorato_lettera» in azione «iter» (I6): dopo la firma del docente un documento in partenza per il tutor con repertorio,
 * classificazione e voce; senza dichiarazione resta all'ufficio; riserva con la firma del Direttore nel portale; conclusione con il file di Titulus, registro
 * aperto e avvisi una volta sola; respinto; giro di sempre senza la regola; «Per il ticket». Titulus è un finto che non esce in rete; le firme PAdES sono vere.
 */
final class IterApprovaFirmaLetteraTest extends TutoratoBase
{
    private const NUMERO = '2026-UCALPRG-0000950';
    private const TUTOR = 'luca@x.it';

    private object $titulus;

    /** @var array{0: mixed, 1: mixed}|null chiave e certificato di prova */
    private static ?array $firmatario = null;

    protected function tabelle(): array
    {
        $t = parent::tabelle() + [
            'log_attivita' => 'CREATE TABLE log_attivita (id INT AUTO_INCREMENT PRIMARY KEY, utente_id INT DEFAULT NULL, azione VARCHAR(255) NOT NULL, dettagli_json TEXT DEFAULT NULL,
                indirizzo_ip VARCHAR(45) DEFAULT NULL, data_ora DATETIME DEFAULT CURRENT_TIMESTAMP)',
        ];
        foreach (['titulus_config', 'titulus_regole', 'titulus_cc', 'titulus_invii', 'titulus_voci_indice', 'titulus_repertori', 'protocollo_file'] as $nome) {
            $t[$nome] = self::tabellaVera($nome);
        }

        return $t;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->titulus = $this->titulusFinto();
        $cifratura = new Cifratura('una-frase-lunga-almeno-sedici');
        \App\Protocollo\Registrazione::registra($this->c);
        $this->c->istanza(Cifratura::class, $cifratura);
        $this->c->istanza(VerificaFirme::class, new FirmePades());
        $this->c->istanza(FabbricaClienteTitulus::class, $this->titulus);   // dopo la registrazione, che mette la fabbrica vera
        // la password di Titulus vuole la cifratura accesa, ma qui la dichiarazione online non si chiede (la SCAFIS di prova si mette a mano)
        $this->c->istanza(ServizioDichiarazione::class, new ServizioDichiarazione($this->db, new Cifratura(''), $this->c->get(DichiarazioneIndividuale::class), $this->c->get(Orologio::class)));

        $this->db->esegui("INSERT INTO titulus_config (id, attivo, url_ws, username, aoo, password_cifrata) VALUES (1, 1, 'https://titulus-unical.pp.cineca.it/titulus_ws/services/Titulus4?wsdl', 'portale', 'ABC', ?)", [$cifratura->cifra('segreta')]);
        $this->db->esegui("INSERT INTO titulus_voci_indice (id, voce) VALUES (1, 'CONTRATTI DI TUTORATO DI PROVA')");
        $this->db->esegui("INSERT INTO titulus_repertori (id, codice, nome) VALUES (1, 'RCDIBEST', 'Contratti di lavoro DiBEST')");
        $this->db->esegui("INSERT INTO titulus_regole (nome, applica_a, tipo_documento, azione, voce_indice_id, repertorio_id, uo, rpa_nome, rpa_matricola, cod_titolario)
            VALUES ('Lettere', 'tutorato_lettera', 'partenza', 'iter', 1, 1, '2014', 'Rossi Mario', '12345', '07/01')");
    }

    // ---- avvio --------------------------------------------------------------------------------------------------------------------------------------------

    public function testLaFirmaDelDocenteMandaLaLetteraInPartenzaSenzaPassareDalDirettore(): void
    {
        [$id, $firmato] = $this->firmataDalDocente(Costanti::ITER_UNITICKET, true);

        $l = $this->lettera($id);
        $this->assertSame('in_titulus', $l['stato'], (string) $l['iter_motivo']);
        $this->assertNotEmpty($l['iter_il']);
        $this->assertEmpty($l['token_direttore']);
        $this->assertCount(1, $this->titulus->inviati);
        $xml = $this->titulus->inviati[0];
        $this->assertStringContainsString('tipo="partenza"', $xml);
        $this->assertStringContainsString('bozza="si"', $xml);
        $this->assertStringContainsString('CONTRATTI DI TUTORATO DI PROVA', $xml);
        $this->assertStringContainsString('<repertorio cod="RCDIBEST"', $xml);
        $this->assertStringContainsString('07/01', $xml);
        $this->assertStringContainsString('2014', $xml);
        $this->assertStringContainsString('Rossi', $xml);
        $this->assertCount(2, $this->titulus->allegati[0], 'la lettera e la dichiarazione individuale');
        $this->assertSame($firmato, $this->contenutoAllegato(0, 0));
        $this->assertStringStartsWith('SCAFIS_', $this->titulus->allegati[0][1]->nomeFile);
        $this->assertSame(0, $this->mailA('direttore@x.it'), 'il Direttore non firma nel portale');
        $this->assertSame('In firma in Titulus', Costanti::STATI_INCARICO[StatiIncarico::chiave($l)][0]);
        $this->assertContains('In firma in Titulus', array_column(StatiIncarico::passi($l), 0));

        // nel portale non c'è più niente da firmare né da sollecitare, non si annulla e non riparte una seconda volta
        $this->assertNotNull($this->s()->registraFirma($id, 'direttore', $this->firma($firmato, 'Direttore')));
        $this->assertNotNull($this->servizio(ServizioRegistroTutorato::class)->sollecitaFirma($id));
        $this->assertStringContainsString('Titulus', (string) $this->s()->annulla($id, '', 'Anna'));
        $this->assertFalse($this->avvio()->invia($id, 'Anna', 1)['inviata']);
        $this->assertNotNull($this->servizio(ProtocollaLetteraInTitulus::class)->protocolla($id, true, 'Anna', 1)['errore']);
        $this->assertCount(1, $this->titulus->inviati);
    }

    public function testConDueDocentiLIterParteSoloDopoLUltimaFirma(): void
    {
        $this->bando();
        $this->db->esegui("UPDATE tutorato_bandi SET direttore_cf = ''");
        $this->servizio(BandoRepository::class)->impostaIter(1, Costanti::ITER_UNITICKET);
        $riga = ['insegnamento' => 'Chimica generale', 'corso_laurea' => 'Biologia', 'attivita' => 'Tutorato', 'ore' => '10', 'periodo' => 'novembre', 'compenso' => '', 'data_inizio' => '', 'data_fine' => '',
            'docente_persona_id' => 'm.verdi', 'docente_titolo' => 'Prof.ssa', 'docente_nome' => '', 'docente_cognome' => '', 'docente_email' => '', 'docente_cf' => ''];
        [$id, $err] = $this->s()->salva($this->campi(['righe' => [$riga, ['insegnamento' => 'Fisica', 'docente_persona_id' => '', 'docente_nome' => 'Anna', 'docente_cognome' => 'Bianchi', 'docente_email' => 'anna.bianchi@x.it'] + $riga]]));
        $this->assertNull($err);
        $this->s()->presaServizio($id, 'Operatore');
        $this->s()->invia($id);
        $this->assertNull($this->s()->conferma($id, ['id' => 7, 'codice_fiscale' => 'rsslcu00a31d086x'], ['metodo' => 'spid', 'livello' => 2, 'idp' => 'https://idp.test', 'spid_code' => 'ABC123']));
        $file = $this->cartella . 'scafis_prova.pdf';
        file_put_contents(dirname(__DIR__, 3) . '/' . $file, '%PDF-1.4 dichiarazione di prova');
        $this->db->esegui('UPDATE tutorato_incarichi SET scafis_pdf = ? WHERE id = ?', [$file, $id]);
        $archivio = $this->servizio(ArchivioIncarichi::class);

        // Il docente 1 firma: la lettera aspetta il docente 2, niente va a Titulus e il Direttore non c'entra
        $this->mailer->inviate = [];
        $this->assertNull($this->s()->registraFirma($id, 'docente', $this->firma((string) file_get_contents((string) $archivio->pdfCorrente($this->lettera($id))), 'Docente 1')));
        $l = $this->lettera($id);
        $this->assertSame('confermata', $l['stato']);
        $this->assertCount(0, $this->titulus->inviati);
        $this->assertSame(['anna.bianchi@x.it'], array_column($this->mailer->inviate, 'a'));
        $this->assertSame(0, $this->mailA('direttore@x.it'));

        // Il docente 2 firma sopra la firma del docente 1: ora parte l'iter con il file che le ha tutte e due
        $secondo = $this->firma((string) file_get_contents((string) $archivio->pdfCorrente($l)), 'Docente 2');
        $this->assertNull($this->s()->registraFirma($id, 'docente', $secondo));
        $l = $this->lettera($id);
        $this->assertSame('in_titulus', $l['stato'], (string) $l['iter_motivo']);
        $this->assertEmpty($l['token_direttore']);
        $this->assertCount(1, $this->titulus->inviati);
        $this->assertSame($secondo, $this->contenutoAllegato(0, 0), 'a Titulus va il file con le firme di tutti i docenti');
        $this->assertSame(0, $this->mailA('direttore@x.it'), 'il Direttore firma in Titulus');
    }

    public function testAncheNellIterNelPortaleLaDichiarazioneVaConLaLettera(): void
    {
        $this->conCifratura();
        [$id] = $this->firmataDalDocente(Costanti::ITER_PORTALE, null);

        $l = $this->lettera($id);
        $this->assertSame('in_titulus', $l['stato'], (string) $l['iter_motivo']);
        $this->assertNotEmpty($l['scafis_pdf'], 'il file nasce alla conferma anche senza Uniticket');
        $this->assertCount(2, $this->titulus->allegati[0]);
        $this->assertStringStartsWith('SCAFIS_', $this->titulus->allegati[0][1]->nomeFile);
        $this->assertSame(file_get_contents((string) $this->servizio(ArchivioIncarichi::class)->scafisCorrente($l)), $this->contenutoAllegato(0, 1));
    }

    public function testLetteraConfermataSenzaIlFileLoCreaAllInvio(): void
    {
        $this->conCifratura();
        [$id] = $this->firmataDalDocente(Costanti::ITER_PORTALE, null, fn (int $id) => $this->db->esegui('UPDATE tutorato_incarichi SET scafis_pdf = NULL WHERE id = ?', [$id]));

        $l = $this->lettera($id);
        $this->assertSame('in_titulus', $l['stato'], (string) $l['iter_motivo']);
        $this->assertNotEmpty($l['scafis_pdf']);
        $this->assertSame(1, (int) $this->db->valore("SELECT COUNT(*) FROM tutorato_eventi WHERE incarico_id = ? AND tipo = 'scafis' AND testo LIKE '%creata all%invio%'", [$id]));
        $this->assertCount(2, $this->titulus->allegati[0]);
        $this->assertStringContainsString('ABC123', (new \App\Infrastructure\Pdf\TestoPdf())->estrai($this->contenutoAllegato(0, 1)), 'con i dati dell\'identità digitale della conferma');
    }

    public function testSenzaDichiarazioneConCifraturaRestaAllUfficioCheLaPuoInviare(): void
    {
        $this->conCifratura();
        [$id] = $this->firmataDalDocente(Costanti::ITER_PORTALE, null, function (int $id): void {
            $this->db->esegui('UPDATE tutorato_incarichi SET scafis_pdf = NULL WHERE id = ?', [$id]);
            $this->db->esegui('DELETE FROM tutorato_dichiarazioni WHERE incarico_id = ?', [$id]);
        });

        $l = $this->lettera($id);
        $this->assertSame('firmata_docente', $l['stato']);
        $this->assertSame('da_inviare', StatiIncarico::chiave($l));
        $this->assertStringContainsString('SCAFIS', (string) $l['iter_motivo']);
        $this->assertCount(0, $this->titulus->inviati);
        $this->assertSame(0, $this->mailA('direttore@x.it'));
        $this->assertSame(1, $this->mailA('admin@x.it'), 'l\'ufficio lo sa');

        $r = $this->avvio()->invia($id, 'Anna', 1);

        $this->assertSame('success', $r['tono'], $r['messaggio']);
        $this->assertSame('in_titulus', $this->lettera($id)['stato']);
        $this->assertSame('', (string) $this->lettera($id)['iter_motivo']);
        $this->assertCount(1, $this->titulus->allegati[0], 'va quello che c\'è');
    }

    public function testSenzaCifraturaLaLetteraParteSenzaDichiarazione(): void
    {
        [$id] = $this->firmataDalDocente(Costanti::ITER_UNITICKET, false);

        $this->assertSame('in_titulus', $this->lettera($id)['stato'], (string) $this->lettera($id)['iter_motivo']);
        $this->assertCount(1, $this->titulus->allegati[0]);
    }

    // ---- riserva ------------------------------------------------------------------------------------------------------------------------------------------

    public function testAvvioRifiutatoVaAlDirettoreEPoiProtocolloNormaleSenzaVoce(): void
    {
        $this->titulus->errore = new RuntimeException('voce di indice non valida (prova)');
        [$id] = $this->firmataDalDocente(Costanti::ITER_PORTALE, true);

        $l = $this->lettera($id);
        $this->assertSame('firmata_docente', $l['stato'], (string) $l['iter_motivo']);
        $this->assertNotEmpty($l['token_direttore']);
        $this->assertStringContainsString('voce di indice non valida', (string) $l['iter_riserva']);
        $this->assertSame(1, $this->mailA('direttore@x.it'));
        $this->assertSame('firmata_docente', StatiIncarico::chiave($l));

        $this->titulus->errore = null;
        $pdf = (string) file_get_contents((string) $this->servizio(ArchivioIncarichi::class)->pdfCorrente($l));
        $this->assertNull($this->s()->registraFirma($id, 'direttore', $this->firma($pdf, 'Direttore')));
        $this->assertNull($this->servizio(ProtocolloAutomaticoLettera::class)->dopoFirma($id));

        $this->assertSame('protocollata', $this->lettera($id)['stato']);
        $this->assertCount(1, $this->titulus->inviati, 'l\'unico invio accettato è quello normale');
        $xml = $this->titulus->inviati[0];
        $this->assertStringContainsString('tipo="partenza"', $xml);
        $this->assertStringContainsString('<repertorio cod="RCDIBEST"', $xml);
        $this->assertStringContainsString('07/01', $xml);
        $this->assertStringNotContainsString('bozza="si"', $xml);
        $this->assertStringNotContainsString('CONTRATTI DI TUTORATO DI PROVA', $xml);
        $this->assertCount(2, $this->titulus->allegati[0], 'anche il protocollo normale porta la dichiarazione, iter nel portale compreso');
        $this->assertStringStartsWith('SCAFIS_', $this->titulus->allegati[0][1]->nomeFile);
    }

    // ---- conclusione --------------------------------------------------------------------------------------------------------------------------------------

    public function testConclusaConIlFileDiTitulusRegistroApertoEAvvisiUnaVoltaSola(): void
    {
        [$id, $firmato] = $this->firmataDalDocente(Costanti::ITER_UNITICKET, true);
        $daTitulus = $this->firma($firmato, 'Direttore');
        $this->titulusRisponde($daTitulus);
        $this->mailer->inviate = [];

        $r = $this->servizio(GiroIter::class)->controlla(ProtocollaLetteraInTitulus::RIF, $id);

        $this->assertSame('concluso', $r['esito'], $r['messaggio']);
        $l = $this->lettera($id);
        $this->assertSame('protocollata', $l['stato']);
        $this->assertSame(self::NUMERO, $l['protocollo']);
        $this->assertSame('34/2026', $l['repertorio']);
        $this->assertNotEmpty($l['firmata_direttore_il']);
        $this->assertSame($daTitulus, file_get_contents((string) $this->servizio(ArchivioIncarichi::class)->pdfCorrente($l)));
        $this->assertSame('Firmata e repertoriata', StatiIncarico::passi($l)[4][0]);

        $tutor = $this->ricevute(self::TUTOR);
        $this->assertNotEmpty($tutor);
        $this->assertStringContainsString('/registro_tutorato.php?id=' . $id, implode(' ', array_column($tutor, 'corpo')), 'il registro è aperto');
        $this->assertSame(1, $this->mailA('admin@x.it'), 'nell\'iter per Uniticket l\'ufficio ha i file per il ticket');
        $this->assertSame(0, $this->mailA('direttore@x.it'));

        // una seconda chiamata non registra di nuovo e non rimanda niente
        $prima = count($this->mailer->inviate);
        $this->assertNull($this->concluso($id, $daTitulus));
        $this->assertCount($prima, $this->mailer->inviate);
        $this->assertSame(1, (int) $this->db->valore("SELECT COUNT(*) FROM tutorato_eventi WHERE incarico_id = ? AND tipo = 'firma_direttore'", [$id]));
    }

    public function testFileDaControllareLUfficioCaricaIlDocumento(): void
    {
        [$id, $firmato] = $this->firmataDalDocente(Costanti::ITER_PORTALE, false);
        $this->titulusRisponde($firmato);   // il file di Titulus non ha la firma del Direttore
        $giro = $this->servizio(GiroIter::class);

        $this->assertSame('da_controllare', $giro->controlla(ProtocollaLetteraInTitulus::RIF, $id)['esito']);
        $this->assertSame('in_titulus', $this->lettera($id)['stato']);
        $this->assertCount(1, $giro->daControllare());

        $daCaricare = $this->firma($firmato, 'Direttore');
        $tmp = (string) tempnam(sys_get_temp_dir(), 'i6');
        file_put_contents($tmp, $daCaricare);
        $errore = $giro->confermaAMano(ProtocollaLetteraInTitulus::RIF, $id, $tmp, 1);
        unlink($tmp);

        $this->assertNull($errore);
        $this->assertSame('protocollata', $this->lettera($id)['stato']);
        $this->assertSame([], $giro->daControllare());
    }

    public function testNumeroAManoVuoleIlPdfFirmatoInTitulus(): void
    {
        [$id, $firmato] = $this->firmataDalDocente(Costanti::ITER_PORTALE, false);
        $p = $this->servizio(ProtocollaLetteraInTitulus::class);

        $this->assertStringContainsString('PDF', (string) $p->protocolloAMano($id, '123', '2026-10-05', true, 'Anna'));
        $this->assertSame('in_titulus', $this->lettera($id)['stato']);

        $this->assertNull($p->protocolloAMano($id, '123', '2026-10-05', true, 'Anna', $this->firma($firmato, 'Direttore')));
        $this->assertSame('protocollata', $this->lettera($id)['stato']);
        $this->assertSame('123', $this->lettera($id)['protocollo']);
    }

    // ---- respinto -----------------------------------------------------------------------------------------------------------------------------------------

    public function testRespintaTornaAllUfficioSenzaAvvisareStudenteEDocente(): void
    {
        [$id] = $this->firmataDalDocente(Costanti::ITER_PORTALE, false);
        $this->mailer->inviate = [];

        $this->assertNull($this->servizio(InvioProtocollo::class)->respinto(ProtocollaLetteraInTitulus::RIF, $id, 'manca il timbro', 1));

        $l = $this->lettera($id);
        $this->assertSame('firmata_docente', $l['stato']);
        $this->assertSame('manca il timbro', $l['iter_respinto']);
        $this->assertEmpty($l['iter_il']);
        $this->assertEmpty($l['token_direttore']);
        $this->assertSame(0, $this->mailA(self::TUTOR));
        $this->assertSame(0, $this->mailA('maria.verdi@x.it'));
        $this->assertContains('admin@x.it', $this->servizio(SeguitoLettera::class)->emailUfficio($id));

        $this->assertSame('success', $this->avvio()->invia($id, 'Anna', 1)['tono']);
        $this->assertSame('', (string) $this->lettera($id)['iter_respinto']);
        $this->assertCount(2, $this->titulus->inviati);
    }

    // ---- giro invariato -----------------------------------------------------------------------------------------------------------------------------------

    public function testSenzaRegolaIterTuttoComePrima(): void
    {
        $this->db->esegui("UPDATE titulus_regole SET azione = 'protocolla'");

        [$id] = $this->firmataDalDocente(Costanti::ITER_PORTALE, false);

        $l = $this->lettera($id);
        $this->assertSame('firmata_docente', $l['stato']);
        $this->assertNotEmpty($l['token_direttore']);
        $this->assertEmpty($l['iter_il']);
        $this->assertSame('', (string) $l['iter_motivo']);
        $this->assertSame(1, $this->mailA('direttore@x.it'));
        $this->assertCount(0, $this->titulus->inviati);
        $this->assertFalse($this->avvio()->invia($id, 'Anna', 1)['inviata']);
    }

    public function testRegolaTornataNonIterLUfficioMandaAlDirettore(): void
    {
        [$id] = $this->firmataDalDocente(Costanti::ITER_UNITICKET, false);
        $this->db->esegui("UPDATE titulus_regole SET azione = 'protocolla'");
        $this->mailer->inviate = [];

        $this->assertFalse($this->avvio()->invia($id, 'Anna', 1)['inviata']);
        $this->assertNull($this->s()->passaAlDirettore($id, '', 'Anna'));
        $this->assertSame(1, $this->mailA('direttore@x.it'));
        $this->assertNotEmpty($this->lettera($id)['token_direttore']);
        $this->assertNotNull($this->s()->passaAlDirettore($id, '', 'Anna'), 'una volta sola');
    }

    // ---- per il ticket ------------------------------------------------------------------------------------------------------------------------------------

    public function testPerIlTicketDaLetteraRepertoriataEDichiarazione(): void
    {
        if (!class_exists(ZipArchive::class)) {
            $this->markTestSkipped('ZipArchive non disponibile');
        }
        [$id, $firmato] = $this->firmataDalDocente(Costanti::ITER_UNITICKET, true);
        $pacchetto = $this->servizio(PacchettoTicket::class);
        $this->assertNotNull($pacchetto->zip([$id], true, null)['errore'], 'non ancora repertoriata');

        $this->titulusRisponde($this->firma($firmato, 'Direttore'));
        $this->assertSame('concluso', $this->servizio(GiroIter::class)->controlla(ProtocollaLetteraInTitulus::RIF, $id)['esito']);

        $negato = $pacchetto->zip([$id], false, ['id' => 2, 'email' => 'altro@x.it']);
        $this->assertNotNull($negato['errore']);
        $this->assertSame('', $negato['percorso']);
        $this->assertSame(0, (int) $this->db->valore("SELECT COUNT(*) FROM tutorato_accessi_dati WHERE azione = 'ticket'"));

        $r = $pacchetto->zip([$id], true, ['id' => 1, 'email' => 'admin@x.it']);

        $this->assertNull($r['errore']);
        $this->assertSame('Ticket_Rossi_Luca.zip', $r['nome']);
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($r['percorso']));
        $this->assertSame(2, $zip->numFiles);
        $this->assertSame(['Rossi_Luca_lettera_rep_34-2026.pdf', 'Rossi_Luca_dichiarazione.pdf'], [$zip->getNameIndex(0), $zip->getNameIndex(1)]);
        $l = $this->lettera($id);
        $archivio = $this->servizio(ArchivioIncarichi::class);
        $this->assertSame(file_get_contents((string) ($archivio->segnatoCorrente($l) ?? $archivio->pdfCorrente($l))), $zip->getFromIndex(0));
        $this->assertSame('%PDF-1.4 dichiarazione di prova', $zip->getFromIndex(1));
        $zip->close();
        unlink($r['percorso']);
        $this->assertSame(1, (int) $this->db->valore("SELECT COUNT(*) FROM tutorato_accessi_dati WHERE azione = 'ticket'"), 'l\'apertura della dichiarazione si registra');

        // più lettere insieme: una seconda dello stesso tutor, con lo stesso nome di file, prende davanti il codice della lettera
        [$altra, $errore] = $this->s()->salva($this->campi());
        $this->assertNull($errore);
        $this->db->esegui("UPDATE tutorato_incarichi SET stato = 'protocollata', repertorio = '34/2026', file_pdf = ?, scafis_pdf = NULL WHERE id = ?", [$l['file_pdf'], $altra]);

        $due = $pacchetto->zip([$id, (int) $altra, (int) $altra, 999999], true, ['id' => 1, 'email' => 'admin@x.it']);

        $this->assertSame([null, 2, 'Ticket_2_lettere.zip'], [$due['errore'], $due['lettere'], $due['nome']]);
        $this->assertTrue($zip->open($due['percorso']));
        $this->assertSame(3, $zip->numFiles);
        $this->assertSame($this->lettera((int) $altra)['codice'] . '_Rossi_Luca_lettera_rep_34-2026.pdf', $zip->getNameIndex(2));
        $zip->close();
        unlink($due['percorso']);
    }

    // ---- attrezzi -----------------------------------------------------------------------------------------------------------------------------------------

    private function s(): ServizioIncarichi
    {
        return $this->servizio(ServizioIncarichi::class);
    }

    private function avvio(): AvvioIterLettera
    {
        return $this->servizio(AvvioIterLettera::class);
    }

    /** La cifratura è configurata: la dichiarazione individuale si chiede e si compila (va chiamata prima di tutto il resto). */
    private function conCifratura(): void
    {
        $this->c->istanza(ServizioDichiarazione::class, new ServizioDichiarazione($this->db, new Cifratura('una-frase-lunga-almeno-sedici'), $this->c->get(DichiarazioneIndividuale::class), $this->c->get(Orologio::class)));
    }

    /**
     * Lettera preparata, accettata dallo studente e firmata dal docente. Le email di prima si dimenticano.
     *
     * @param bool|null $conScafis true: un file di prova; false: nessun file; null: quello fatto alla conferma (dopo conCifratura())
     * @param (\Closure(int): mixed)|null $dopoConferma ritocca la lettera prima della firma del docente
     * @return array{0: int, 1: string} id e PDF firmato dal docente
     */
    private function firmataDalDocente(string $iter, ?bool $conScafis, ?\Closure $dopoConferma = null): array
    {
        $this->bando();
        $this->db->esegui("UPDATE tutorato_bandi SET direttore_cf = ''");
        $this->servizio(BandoRepository::class)->impostaIter(1, $iter);
        [$id] = $this->s()->salva($this->campi());
        if ($iter === Costanti::ITER_UNITICKET) {
            $this->s()->presaServizio($id, 'Operatore');
        }
        $this->s()->invia($id);
        $dichiarazione = $this->servizio(ServizioDichiarazione::class);
        if ($dichiarazione->richiesta()) {
            $p2 = ['telefono' => '347 1234567', 'email' => 'luca@x.it', 'residenza_invariata' => '1', 'non_dipendente' => '1', 'irpef' => '23', 'iban' => 'IT60X0542811101000000123456', 'banca' => 'Banca di prova'];
            $this->assertSame([], $dichiarazione->salvaPasso($id, 2, $p2, $this->lettera($id))[0]);
            $this->assertSame([], $dichiarazione->salvaPasso($id, 3, ['inps' => 'gs35', 'imponibile' => '', 'inail' => ['didattica']], $this->lettera($id))[0]);
        }
        $this->assertNull($this->s()->conferma($id, ['id' => 7, 'codice_fiscale' => 'rsslcu00a31d086x'], ['metodo' => 'spid', 'livello' => 2, 'idp' => 'https://idp.test', 'spid_code' => 'ABC123']));
        if ($conScafis) {
            $file = $this->cartella . 'scafis_prova.pdf';
            file_put_contents(dirname(__DIR__, 3) . '/' . $file, '%PDF-1.4 dichiarazione di prova');
            $this->db->esegui('UPDATE tutorato_incarichi SET scafis_pdf = ? WHERE id = ?', [$file, $id]);
        } elseif ($conScafis === false) {
            $this->db->esegui('UPDATE tutorato_incarichi SET scafis_pdf = NULL WHERE id = ?', [$id]);
        }
        if ($dopoConferma !== null) {
            $dopoConferma($id);
        }
        $pdf =(string) file_get_contents((string) $this->servizio(ArchivioIncarichi::class)->pdfCorrente($this->lettera($id)));
        $firmato = $this->firma($pdf, 'Docente');
        $this->mailer->inviate = [];
        $this->assertNull($this->s()->registraFirma($id, 'docente', $firmato));

        return [$id, $firmato];
    }

    private function titulusRisponde(string $file): void
    {
        $this->titulus->numero = self::NUMERO;
        $this->titulus->contenuto = $file;
        $this->titulus->record = '<Response><doc nrecord="950"><repertorio cod="RCDIBEST" numero="34/2026"/></doc></Response>';
    }

    private function concluso(int $id, string $pdf): ?string
    {
        $tmp = (string) tempnam(sys_get_temp_dir(), 'i6');
        file_put_contents($tmp, $pdf);
        try {
            return $this->servizio(SeguitoLettera::class)->concluso($id, ['protocollo' => self::NUMERO, 'repertorio' => '34/2026', 'data' => '2026-10-05', 'avviso' => '', 'nrecord' => '950', 'url' => '', 'invio_id' => 1, 'utente_id' => 1], $tmp);
        } finally {
            unlink($tmp);
        }
    }

    private function contenutoAllegato(int $invio, int $n): string
    {
        $a = $this->titulus->allegati[$invio][$n];

        return $a->contenuto;
    }

    private function mailA(string $a): int
    {
        return count($this->ricevute($a));
    }

    /** @return list<array<string, mixed>> */
    private function ricevute(string $a): array
    {
        return array_values(array_filter($this->mailer->inviate, static fn (array $m): bool => strtolower($m['a']) === $a));
    }

    private function titulusFinto(): object
    {
        return new class () implements ClienteTitulus, FabbricaClienteTitulus, LettoreXmlTitulus {
            /** @var list<string> */
            public array $inviati = [];
            /** @var list<list<object>> */
            public array $allegati = [];
            public ?\Throwable $errore = null;
            public string $numero = '';
            public string $contenuto = '';
            public string $record = '<Response/>';

            public function crea(ConfigTitulus $config, string $password): ClienteTitulus
            {
                return $this;
            }

            public function salvaDocumento(string $xmlDocumento, array $allegati, bool $inviaEmail): array
            {
                if ($this->errore !== null) {
                    throw $this->errore;
                }
                $this->inviati[] = $xmlDocumento;
                $this->allegati[] = array_values($allegati);

                return ['nrecord' => '950', 'num_prot' => str_contains($xmlDocumento, 'bozza="si"') ? '' : '2026-UCALPRG-0000951', 'url' => ''];
            }

            public function fascicola(string $xmlFascicolo, string $matricolaRpa): void
            {
            }

            public function infoRecord(string $nrecord): array
            {
                return ['num_prot' => $this->numero];
            }

            public function urlDocumento(string $id): ?string
            {
                return null;
            }

            public function fileDelDocumento(string $id): array
            {
                return [['titolo' => 'lettera.pdf', 'fileId' => 'f1', 'principale' => true, 'sha256' => hash('sha256', $this->contenuto)]];
            }

            public function scaricaFile(string $fileId): string
            {
                return $this->contenuto;
            }

            public function prova(): string
            {
                return 'ok';
            }

            public function xmlRecord(string $id): string
            {
                return $this->record;
            }

            public function xmlDocumento(string $id): string
            {
                return $this->record;
            }
        };
    }

    /** Aggiunge in coda una firma PAdES vera (certificato di prova). */
    private function firma(string $pdf, string $nome): string
    {
        $dir = sys_get_temp_dir() . '/i6f_' . bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            if (self::$firmatario === null) {
                file_put_contents("$dir/o.cnf", "[req]\ndistinguished_name=dn\n[dn]\n");
                $conf = ['config' => "$dir/o.cnf", 'private_key_bits' => 2048, 'digest_alg' => 'sha256'];
                $chiave = openssl_pkey_new($conf);
                $csr = openssl_csr_new(['commonName' => 'Firmatario di prova'], $chiave, $conf);
                self::$firmatario = [$chiave, openssl_csr_sign($csr, null, $chiave, 2, $conf)];
            }
            [$chiave, $certificato] = self::$firmatario;
            $cifre = 19000;
            $inizio = strlen($pdf);
            $pdf .= "\n9 0 obj\n<< /Type /Sig /Filter /Adobe.PPKLite /SubFilter /ETSI.CAdES.detached /Contents <" . str_repeat('0', $cifre)
                . "> /ByteRange [0 AAAAAAAAAA BBBBBBBBBB CCCCCCCCCC] /Name ($nome) >>\nendobj\nxref\n%%EOF\n";
            $prima = (int) strpos($pdf, '/Contents <', $inizio) + 10;
            $dopo = $prima + $cifre + 2;
            $pdf = substr($pdf, 0, $inizio) . strtr(substr($pdf, $inizio), ['AAAAAAAAAA' => sprintf('%-10d', $prima), 'BBBBBBBBBB' => sprintf('%-10d', $dopo), 'CCCCCCCCCC' => sprintf('%-10d', strlen($pdf) - $dopo)]);
            file_put_contents("$dir/d", substr($pdf, 0, $prima) . substr($pdf, $dopo));
            $this->assertTrue(openssl_cms_sign("$dir/d", "$dir/f", $certificato, $chiave, [], OPENSSL_CMS_BINARY | OPENSSL_CMS_DETACHED, OPENSSL_ENCODING_DER));
            $esa = bin2hex((string) file_get_contents("$dir/f"));

            return substr_replace($pdf, $esa, $prima + 1, strlen($esa));
        } finally {
            array_map('unlink', glob("$dir/*") ?: []);
            rmdir($dir);
        }
    }
}
