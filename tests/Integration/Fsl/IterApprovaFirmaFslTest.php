<?php

declare(strict_types=1);

namespace Tests\Integration\Fsl;

use App\Core\Sito;
use App\Fsl\AvvioIterFsl;
use App\Fsl\Azioni\AzioniIter;
use App\Fsl\ConvenzioneRepository;
use App\Fsl\ElencoScuoleFsl;
use App\Fsl\PassiConvenzione;
use App\Fsl\PecScuola;
use App\Fsl\ProtocollaDefinitivaFslInTitulus;
use App\Fsl\SchedaScuolaFsl;
use App\Fsl\SeguitoFsl;
use App\Portale\CoseDaFare;
use App\Fsl\ServizioConvenzioneFirmata;
use App\Fsl\ServizioDocumentiScuola;
use App\Fsl\ServizioFirmaDirettore;
use App\Http\Richiesta;
use App\Infrastructure\Pdf\FirmePades;
use App\Infrastructure\Pdf\VerificaFirme;
use App\Infrastructure\Sicurezza\Cifratura;
use App\Protocollo\GiroIter;
use App\Protocollo\InvioProtocollo;
use App\Sistema\FileEnv;
use RuntimeException;
use Tests\Doppi\MailerFinto;
use Unical\Titulus\ClienteTitulus;
use Unical\Titulus\ConfigTitulus;
use Unical\Titulus\FabbricaClienteTitulus;
use Unical\Titulus\LettoreXmlTitulus;

/**
 * Le convenzioni FSL con la regola «convenzione_fsl_definitivo» in azione «iter» (I4): un solo documento in partenza, riserva con la firma del Direttore
 * nel portale, conclusione (docenti, area personale), PEC alla scuola nelle tre strade, respinto, e il giro di sempre senza la regola.
 * Titulus è un finto che non esce in rete; le firme PAdES sono vere, con un certificato di prova.
 */
final class IterApprovaFirmaFslTest extends FslBase
{
    private const NUMERO = '2026-UCALPRG-0000900';

    private string $radiceProva;
    private object $titulus;
    private MailerFinto $pecMailer;

    /** @var array{0: mixed, 1: mixed}|null chiave e certificato di prova */
    private static ?array $firmatario = null;

    protected function tabelle(): array
    {
        $titulus = [];
        // convenzioni_messaggi: vuota a ogni prova (un messaggio lasciato da un'altra prova cambierebbe «cosa da fare»)
        foreach (['titulus_config', 'titulus_regole', 'titulus_cc', 'titulus_invii', 'titulus_voci_indice', 'titulus_repertori', 'convenzioni_messaggi'] as $t) {
            $titulus[$t] = self::tabellaVera($t);
        }

        return parent::tabelle() + $titulus + [
            'log_attivita' => 'CREATE TABLE log_attivita (id INT AUTO_INCREMENT PRIMARY KEY, utente_id INT DEFAULT NULL, azione VARCHAR(255) NOT NULL, dettagli_json TEXT DEFAULT NULL,
                indirizzo_ip VARCHAR(45) DEFAULT NULL, data_ora DATETIME DEFAULT CURRENT_TIMESTAMP)',
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->radiceProva = sys_get_temp_dir() . '/fsl_i4_' . bin2hex(random_bytes(4));
        mkdir($this->radiceProva . '/uploads/convenzioni', 0755, true);
        mkdir($this->radiceProva . '/uploads/convenzioni_compilate/firmate', 0755, true);
        $this->c->istanza(Sito::class, new Sito($this->radiceProva, 'https://portale.test/eventi'));
        $this->c->istanza(VerificaFirme::class, new FirmePades());
        \App\Protocollo\Registrazione::registra($this->c);
        $this->c->istanza(\App\Core\IndirizzoClient::class, new class () implements \App\Core\IndirizzoClient {
            public function ip(): ?string
            {
                return null;
            }
        });
        $this->titulus = $this->titulusFinto();
        $this->c->istanza(FabbricaClienteTitulus::class, $this->titulus);
        $cifratura = new Cifratura('una-frase-lunga-almeno-sedici');
        $this->c->istanza(Cifratura::class, $cifratura);
        $this->pecMailer = new MailerFinto();
        $this->env('');
        $pec = $this->pecMailer;
        $this->c->set(PecScuola::class, static fn (\App\Core\Container $c): PecScuola => new PecScuola(
            $c->get(\App\Core\Database::class), $c->get(\App\Anagrafi\ServizioScuole::class), $c->get(\App\Fsl\ConvenzioneCompilataRepository::class),
            $c->get(ServizioConvenzioneFirmata::class), $c->get(FileEnv::class), $c->get(\App\Email\InvioEmail::class), static fn (array $server): MailerFinto => $pec
        ));
        $this->db->esegui("INSERT INTO utenti (id, email, ruolo_id) VALUES (1, 'admin@x.it', 1)");
        $this->db->esegui("INSERT INTO titulus_config (id, attivo, url_ws, username, aoo, password_cifrata) VALUES (1, 1, 'https://titulus-unical.pp.cineca.it/titulus_ws/services/Titulus4?wsdl', 'portale', 'ABC', ?)", [$cifratura->cifra('segreta')]);
        $this->db->esegui("INSERT INTO titulus_voci_indice (id, voce) VALUES (1, 'CONVENZIONI DI PROVA')");
        $this->db->esegui("INSERT INTO titulus_regole (nome, applica_a, tipo_documento, azione, voce_indice_id, uo, rpa_nome, rpa_matricola, cod_titolario, fascicolo_numero)
            VALUES ('Definitivo', 'convenzione_fsl_definitivo', 'partenza', 'iter', 1, '2014', 'Rossi Mario', '12345', '3/2', '2026-UCALPRG-3/2.1')");
        $this->db->esegui("UPDATE scuole SET pec = 'csis00001a@pec.istruzione.it' WHERE codice = 'CSPS00001A'");
        $this->impostaDirettore('Prof. Mario Bianchi', 'direttore@unical.it');
    }

    protected function tearDown(): void
    {
        $this->rimuovi($this->radiceProva);
    }

    // ---- invio -------------------------------------------------------------------------------------------------------------------------------------------

    public function testInvioConLaRegolaIterUnSoloDocumentoInPartenza(): void
    {
        $id = $this->caricata();

        $r = $this->servizio(AvvioIterFsl::class)->invia($id, 'admin@x.it', 1);

        $this->assertSame('success', $r['tono'], $r['messaggio']);
        $this->assertCount(1, $this->titulus->inviati);
        $xml = $this->titulus->inviati[0];
        $this->assertStringContainsString('tipo="partenza"', $xml);
        $this->assertStringContainsString('bozza="si"', $xml);
        $this->assertStringContainsString('CONVENZIONI DI PROVA', $xml);
        $this->assertStringContainsString('csis00001a@pec.istruzione.it', $xml);
        $this->assertCount(1, $this->titulus->fascicoli);
        $this->assertStringContainsString('2026-UCALPRG-3/2.1', $this->titulus->fascicoli[0]);
        $cc = $this->cc($id);
        $this->assertSame('in_titulus', $cc['stato_iter']);
        $this->assertNotEmpty($cc['iter_il']);
        $this->assertSame('', (string) $cc['protocollo_ingresso'], 'nessun protocollo in entrata');
        $this->assertSame(1, (int) $this->db->valore('SELECT COUNT(*) FROM titulus_invii'));
        // lo stesso riferimento con cui la scheda e il numero a mano ritrovano il documento
        $this->assertSame($this->servizio(ServizioConvenzioneFirmata::class)->rifIter($cc), (string) $this->db->valore('SELECT rif_tipo FROM titulus_invii'));
        $this->assertSame('In firma in Titulus', $this->cosaDaFare());
        // un secondo clic non manda un secondo documento
        $this->assertSame('danger', $this->servizio(AvvioIterFsl::class)->invia($id, 'admin@x.it', 1)['tono']);
        $this->assertCount(1, $this->titulus->inviati);
    }

    public function testSenzaPecNonParteELaCosaDaFareEScriverla(): void
    {
        $this->db->esegui("UPDATE scuole SET pec = 'non-un-indirizzo' WHERE codice = 'CSPS00001A'");
        $id = $this->caricata();

        $r = $this->servizio(AvvioIterFsl::class)->invia($id, 'admin@x.it', 1);

        $this->assertSame('danger', $r['tono']);
        $this->assertStringContainsString('PEC', $r['messaggio']);
        $this->assertCount(0, $this->titulus->inviati);
        $this->assertSame('caricata_scuola', $this->cc($id)['stato_iter']);
        $this->assertSame('Scrivi la PEC della scuola', $this->cosaDaFare());

        // l'ufficio la scrive dalla scheda: vale per l'istituto e le sue sedi, e a quel punto l'invio parte
        $es = $this->azione('pec_scuola', ['pec_scuola' => '1', 'pec' => ' Galilei@PEC.istruzione.it '], 'CSIS00001A');
        $this->assertSame('success', $es['tono'], $es['messaggio']);
        $this->assertSame('galilei@pec.istruzione.it', $this->db->valore("SELECT pec FROM scuole WHERE codice = 'CSPS00001A'"));
        $this->assertSame('success', $this->azione('cv_iter', ['cv_iter' => (string) $id], 'CSIS00001A')['tono']);
        $this->assertCount(1, $this->titulus->inviati);
    }

    public function testConLaRegolaIterNonSiProtocollaInEntrata(): void
    {
        $id = $this->caricata();

        $es = $this->azione('cv_titulus', ['cv_titulus' => (string) $id], 'CSIS00001A');

        $this->assertSame('danger', $es['tono']);
        $this->assertCount(0, $this->titulus->inviati);
    }

    // ---- prima il protocollo in entrata, poi la bozza (regola «convenzione_fsl» dedicata) ----------------------------------------------------------------

    public function testConLaRegolaInEntrataPrimaLEntrataNelFascicoloPoiLaBozza(): void
    {
        $this->regolaEntrata();
        $id = $this->caricata();

        $r = $this->servizio(AvvioIterFsl::class)->invia($id, 'admin@x.it', 1);

        $this->assertSame('success', $r['tono'], $r['messaggio']);
        $this->assertStringContainsString('Protocollata in entrata con il numero 2026-UCALPRG-0000901', $r['messaggio']);
        $this->assertCount(2, $this->titulus->inviati);
        [$entrata, $bozza] = $this->titulus->inviati;
        $this->assertStringContainsString('tipo="arrivo"', $entrata);
        $this->assertStringNotContainsString('bozza="si"', $entrata);
        $this->assertStringNotContainsString('CONVENZIONI DI PROVA', $entrata, 'l\'entrata non è un iter');
        $this->assertStringContainsString('tipo="partenza"', $bozza);
        $this->assertStringContainsString('bozza="si"', $bozza);
        // tutte e due nello stesso fascicolo
        $this->assertCount(2, $this->titulus->fascicoli);
        foreach ($this->titulus->fascicoli as $f) {
            $this->assertStringContainsString('2026-UCALPRG-3/2.1', $f);
        }
        $cc = $this->cc($id);
        $this->assertSame('in_titulus', $cc['stato_iter']);
        $this->assertSame('2026-UCALPRG-0000901', (string) $cc['protocollo_ingresso']);
        $this->assertSame(0, $this->emailA('direttore@unical.it'), 'il Direttore firma in Titulus, non nel portale');
        $this->assertSame('In firma in Titulus', $this->cosaDaFare());
        // un secondo clic non manda niente
        $this->assertSame('danger', $this->servizio(AvvioIterFsl::class)->invia($id, 'admin@x.it', 1)['tono']);
        $this->assertCount(2, $this->titulus->inviati);
    }

    public function testDueClicPrimaInvioAlProtocolloSoloEntrataPoiLaFirmaDelDirettore(): void
    {
        $this->regolaEntrata();
        $id = $this->caricata();

        // primo clic: «Invia al protocollo» = solo il protocollo in entrata, nel fascicolo
        $es = $this->azione('cv_titulus', ['cv_titulus' => (string) $id], 'CSIS00001A');

        $this->assertSame('success', $es['tono'], $es['messaggio']);
        $this->assertStringContainsString('Protocollata in entrata con il numero 2026-UCALPRG-0000901', $es['messaggio']);
        $this->assertStringContainsString('Invia alla firma del Direttore', $es['messaggio']);
        $this->assertCount(1, $this->titulus->inviati);
        $this->assertStringContainsString('tipo="arrivo"', $this->titulus->inviati[0]);
        $cc = $this->cc($id);
        $this->assertSame('in_carico', $cc['stato_iter']);
        $this->assertSame('2026-UCALPRG-0000901', (string) $cc['protocollo_ingresso']);
        $this->assertSame(0, $this->emailA('direttore@unical.it'), 'il Direttore firma in Titulus, non nel portale');
        $this->assertSame('Da mandare alla firma del Direttore', $this->cosaDaFare());
        // ripremere «Invia al protocollo» non protocolla una seconda volta
        $this->assertSame('danger', $this->azione('cv_titulus', ['cv_titulus' => (string) $id], 'CSIS00001A')['tono']);
        $this->assertCount(1, $this->titulus->inviati);

        // secondo clic: «Invia alla firma del Direttore» = la bozza in partenza con l'iter, nello stesso fascicolo
        $es = $this->azione('cv_iter', ['cv_iter' => (string) $id], 'CSIS00001A');

        $this->assertSame('success', $es['tono'], $es['messaggio']);
        $this->assertCount(2, $this->titulus->inviati);
        $this->assertStringContainsString('tipo="partenza"', $this->titulus->inviati[1]);
        $this->assertStringContainsString('bozza="si"', $this->titulus->inviati[1]);
        foreach ($this->titulus->fascicoli as $f) {
            $this->assertStringContainsString('2026-UCALPRG-3/2.1', $f);
        }
        $this->assertSame('in_titulus', $this->cc($id)['stato_iter']);
    }

    public function testSenzaRegolaInEntrataDedicataLaGeneraleNonBasta(): void
    {
        $this->db->esegui("INSERT INTO titulus_regole (nome, applica_a, tipo_documento, azione, uo, rpa_nome, rpa_matricola, cod_titolario) VALUES ('Generale', 'generale', 'arrivo', 'protocolla', '2014', 'Rossi Mario', '12345', '3/2')");
        $id = $this->caricata();

        $this->assertSame('success', $this->servizio(AvvioIterFsl::class)->invia($id, 'admin@x.it', 1)['tono']);

        $this->assertCount(1, $this->titulus->inviati, 'solo la bozza, come prima');
        $this->assertSame('', (string) $this->cc($id)['protocollo_ingresso']);
    }

    public function testIterRifiutatoDopoLEntrataVaAlDirettoreConIlProtocolloInEntrata(): void
    {
        $this->regolaEntrata();
        $id = $this->caricata();
        $this->titulus->erroreBozza = new RuntimeException('voce di indice non valida (prova)');

        $r = $this->servizio(AvvioIterFsl::class)->invia($id, 'admin@x.it', 1);

        $this->assertSame('warning', $r['tono'], $r['messaggio']);
        $this->assertStringContainsString('Protocollata in entrata', $r['messaggio']);
        $cc = $this->cc($id);
        $this->assertSame('da_firmare', $cc['stato_iter']);
        $this->assertSame('2026-UCALPRG-0000901', (string) $cc['protocollo_ingresso']);
        $this->assertSame(1, $this->emailA('direttore@unical.it'));
        $this->assertCount(1, $this->titulus->inviati, 'solo l\'entrata è stata accettata');
    }

    public function testRespintaDopoLEntrataTornaProtocollataInEntrataESiRimandaSenzaUnaSecondaEntrata(): void
    {
        $this->regolaEntrata();
        [$id] = $this->inFirma();

        $es = $this->azione('cv_respinto', ['cv_respinto' => $id . ':iter', 'motivo_respinto' => 'manca la delibera'], 'CSIS00001A');

        $this->assertSame('success', $es['tono'], $es['messaggio']);
        $cc = $this->cc($id);
        $this->assertSame('in_carico', $cc['stato_iter']);
        $this->assertSame('2026-UCALPRG-0000901', (string) $cc['protocollo_ingresso']);
        $this->assertStringContainsString('manca la delibera', (string) $cc['iter_respinto']);
        $this->assertSame('Da mandare alla firma del Direttore', $this->cosaDaFare());
        $scheda = $this->servizio(SchedaScuolaFsl::class)->scheda('CSIS00001A', 2026, false);
        $this->assertSame('Invia alla firma del Direttore', $scheda['azione']['testo'] ?? null, json_encode($scheda['azione'] ?? null));
        $this->assertSame(0, $this->emailA('direttore@unical.it'));

        $this->assertSame('success', $this->azione('cv_iter', ['cv_iter' => (string) $id], 'CSIS00001A')['tono']);
        $this->assertCount(3, $this->titulus->inviati, 'entrata, bozza respinta, bozza nuova');
        $this->assertStringContainsString('bozza="si"', $this->titulus->inviati[2]);
        $this->assertSame('in_titulus', $this->cc($id)['stato_iter']);
    }

    public function testNumeroInEntrataAManoPoiSoloLaBozza(): void
    {
        $this->regolaEntrata();
        $id = $this->caricata();

        $es = $this->azione('cv_prendi', ['cv_prendi' => (string) $id, 'prot_ingresso' => '2026-UCALPRG-0000555', 'prot_ingresso_data' => '2026-10-06'], 'CSIS00001A');

        $this->assertSame('success', $es['tono'], $es['messaggio']);
        $this->assertStringContainsString('Invia alla firma del Direttore', $es['messaggio']);
        $this->assertSame('in_carico', $this->cc($id)['stato_iter']);
        $this->assertSame(0, $this->emailA('direttore@unical.it'));
        $this->assertSame('Da mandare alla firma del Direttore', $this->cosaDaFare());

        $this->assertSame('success', $this->servizio(AvvioIterFsl::class)->invia($id, 'admin@x.it', 1)['tono']);
        $this->assertCount(1, $this->titulus->inviati, 'l\'entrata c\'era già: parte solo la bozza');
        $this->assertStringContainsString('bozza="si"', $this->titulus->inviati[0]);
    }

    // ---- riserva -----------------------------------------------------------------------------------------------------------------------------------------

    public function testAvvioRifiutatoVaAlDirettoreEDopoLaFirmaProtocolloNormale(): void
    {
        $id = $this->caricata();
        $this->titulus->errore = new RuntimeException('voce di indice non valida (prova)');

        $r = $this->servizio(AvvioIterFsl::class)->invia($id, 'admin@x.it', 1);

        $this->assertSame('warning', $r['tono'], $r['messaggio']);
        $cc = $this->cc($id);
        $this->assertSame('da_firmare', $cc['stato_iter'], $r['messaggio']);
        $this->assertStringContainsString('voce di indice non valida', (string) $cc['iter_riserva']);
        $this->assertSame(1, $this->emailA('direttore@unical.it'));

        // il Direttore firma nel portale: il protocollo è quello normale (anche con l'interruttore dell'automatico spento), senza voce d'indice né bozza
        $this->titulus->errore = null;
        $scuola = (string) file_get_contents($this->radiceProva . '/' . $cc['file_firmato']);
        $firmato = $this->firma($scuola, 'Direttore');
        $this->titulus->contenuto = $firmato;
        $this->assertNull($this->servizio(ServizioFirmaDirettore::class)->caricaFirmato($cc, $firmato));

        $cc = $this->cc($id);
        $this->assertSame('protocollata', $cc['stato_iter'], (string) ($cc['protocollo_errore'] ?? '') . ' ' . $cc['avviso_firma']);
        $this->assertCount(1, $this->titulus->inviati, 'l\'unico invio accettato è quello normale');
        $this->assertStringNotContainsString('bozza="si"', $this->titulus->inviati[0]);
        $this->assertStringNotContainsString('CONVENZIONI DI PROVA', $this->titulus->inviati[0]);
        $this->assertSame(1, $this->emailA('verdi@unical.it'));
        $this->assertSame('da_mandare', $cc['pec_stato']);
    }

    // ---- conclusione -------------------------------------------------------------------------------------------------------------------------------------

    public function testConclusaValidaOriginaleDocentiAvvisatiUnaVoltaEAreaPersonale(): void
    {
        [$id, $firmato] = $this->inFirma();
        $this->titulus->numero = self::NUMERO;
        $this->titulus->contenuto = $firmato;

        $r = $this->servizio(GiroIter::class)->controlla(ProtocollaDefinitivaFslInTitulus::RIF, $id);

        $this->assertSame('concluso', $r['esito'], $r['messaggio']);
        $cc = $this->cc($id);
        $this->assertSame('protocollata', $cc['stato_iter']);
        $this->assertStringContainsString(self::NUMERO, (string) $cc['protocollo']);
        $this->assertSame('ok', $cc['originale_stato']);
        $this->assertSame($firmato, file_get_contents($this->radiceProva . '/' . $cc['file_originale']));
        $this->assertSame($firmato, file_get_contents($this->radiceProva . '/' . $cc['file_protocollato']));
        $this->assertSame(1, (int) $cc['protocollato_da_titulus']);
        $registro = $this->riga('convenzioni_scuole', (int) $cc['convenzione_id']);
        $this->assertSame('2026-10-10', $registro['data_stipula']);
        $this->assertSame($firmato, file_get_contents($this->radiceProva . '/' . $registro['file_convenzione']));
        $this->assertNotEmpty($registro['file_allegato']);
        $this->assertSame(1, $this->emailA('verdi@unical.it'));

        // il seguito richiamato una seconda volta non registra di nuovo e non rimanda niente
        $tmp = tempnam(sys_get_temp_dir(), 'i4');
        file_put_contents($tmp, $firmato);
        $prima = count($this->mailer->inviate);
        $numeri = ['protocollo' => self::NUMERO, 'repertorio' => '', 'data' => '2026-10-05', 'avviso' => '', 'nrecord' => '900', 'url' => '', 'invio_id' => 1, 'utente_id' => 1];
        $this->assertNull($this->servizio(SeguitoFsl::class)->concluso($id, $numeri, $tmp));
        unlink($tmp);
        $this->assertCount($prima, $this->mailer->inviate);
        $this->assertSame(1, (int) $this->db->valore('SELECT COUNT(*) FROM convenzioni_scuole'));

        // area personale del docente: la convenzione e l'Allegato A; un estraneo niente
        $mie = $this->servizio(ConvenzioneRepository::class)->delDocente('Verdi@unical.it');
        $this->assertSame([(int) $cc['convenzione_id']], array_map(static fn (array $x): int => (int) $x['id'], $mie));
        $documenti = $this->servizio(ServizioDocumentiScuola::class);
        foreach (['file_convenzione', 'file_allegato'] as $colonna) {
            $this->assertNotNull($documenti->fileConvenzione(0, 'verdi@unical.it', 'CSPS00001A', (int) $cc['convenzione_id'], $colonna), $colonna);
            $this->assertNull($documenti->fileConvenzione(0, 'estraneo@unical.it', 'CSPS00001A', (int) $cc['convenzione_id'], $colonna), $colonna);
        }
        $this->assertSame([], $this->servizio(ConvenzioneRepository::class)->delDocente('estraneo@unical.it'));
        $this->assertSame([], $this->servizio(ConvenzioneRepository::class)->delDocente(''));
    }

    public function testFileDaControllareLUfficioLoConfermaAMano(): void
    {
        [$id, $firmato] = $this->inFirma();
        $this->titulus->numero = self::NUMERO;
        $this->titulus->contenuto = "%PDF-1.7\nun altro file\n%%EOF\n";

        $r = $this->servizio(GiroIter::class)->controlla(ProtocollaDefinitivaFslInTitulus::RIF, $id);

        $this->assertSame('da_controllare', $r['esito'], $r['messaggio']);
        $this->assertSame('in_titulus', $this->cc($id)['stato_iter']);
        $this->assertSame('Controlla in Titulus il documento firmato', $this->cosaDaFare());
        $this->assertCount(1, $this->servizio(GiroIter::class)->daControllare());

        $this->assertNull($this->servizio(GiroIter::class)->confermaAMano(ProtocollaDefinitivaFslInTitulus::RIF, $id, $this->temporaneo($firmato), 1));
        $this->assertSame('protocollata', $this->cc($id)['stato_iter']);
        // la scheda non lo presenta come ripreso e controllato dal portale
        $this->assertSame('a_mano', $this->cc($id)['originale_stato']);
        $this->assertSame(0, (int) $this->cc($id)['protocollato_da_titulus']);
        $this->assertSame(1, $this->emailA('verdi@unical.it'));
    }

    // ---- PEC ---------------------------------------------------------------------------------------------------------------------------------------------

    public function testPecSpeditaDaTitulus(): void
    {
        $this->env("PEC_DA_TITULUS=1\n");

        $cc = $this->concludi();

        $this->assertSame('titulus', $cc['pec_stato']);
        $this->assertCount(0, $this->pecMailer->inviate);
    }

    public function testPecSpeditaDalPortaleConIFileAllegatiUnaVolta(): void
    {
        $this->env("PEC_SMTP_HOST=smtp.pec.test\nPEC_SMTP_PORTA=465\nPEC_SMTP_UTENTE=ufficio@pec.test\nPEC_SMTP_PASSWORD=segreta\nPEC_SMTP_MITTENTE=ufficio@pec.test\n");

        $cc = $this->concludi();

        $this->assertSame('inviata', $cc['pec_stato'], (string) $cc['pec_nota']);
        $this->assertSame('csis00001a@pec.istruzione.it', $cc['pec_indirizzo']);
        $this->assertCount(1, $this->pecMailer->inviate);
        $this->assertCount(2, $this->pecMailer->inviate[0]['allegati']);
        $this->servizio(PecScuola::class)->spedisci((int) $cc['id']);
        $this->assertCount(1, $this->pecMailer->inviate);
    }

    public function testPecAManoRestaLaCosaDaFareFinoAllaSegnalazione(): void
    {
        $this->env("PEC_SMTP_HOST=smtp.pec.test\n");   // chiavi a metà: non si spedisce niente

        $cc = $this->concludi();

        $this->assertSame('da_mandare', $cc['pec_stato']);
        $this->assertCount(0, $this->pecMailer->inviate);
        $this->assertStringContainsString('Manda la PEC alla scuola', $this->cosaDaFare());
        $es = $this->azione('cv_pec_mandata', ['cv_pec_mandata' => (string) $cc['id']], 'CSIS00001A');
        $this->assertSame('success', $es['tono'], $es['messaggio']);
        $this->assertSame('mandata', $this->cc((int) $cc['id'])['pec_stato']);
        $this->assertStringNotContainsString('PEC', $this->cosaDaFare());
    }

    // ---- respinto ----------------------------------------------------------------------------------------------------------------------------------------

    public function testRespintaTornaAllUfficioConIlMotivoELaScuolaNonEAvvisata(): void
    {
        [$id] = $this->inFirma();
        $primaScuola = $this->emailA('scuola@x.it');

        $es = $this->azione('cv_respinto', ['cv_respinto' => $id . ':iter', 'motivo_respinto' => 'manca la delibera'], 'CSIS00001A');

        $this->assertSame('success', $es['tono'], $es['messaggio']);
        $cc = $this->cc($id);
        $this->assertSame('caricata_scuola', $cc['stato_iter']);
        $this->assertStringContainsString('manca la delibera', (string) $cc['iter_respinto']);
        $this->assertSame($primaScuola, $this->emailA('scuola@x.it'), 'alla scuola niente');
        $this->assertSame(0, $this->emailA('verdi@unical.it'));
        // si può rimandare
        $this->assertSame('success', $this->servizio(AvvioIterFsl::class)->invia($id, 'admin@x.it', 1)['tono']);
    }

    // ---- ritocchi di I5 -----------------------------------------------------------------------------------------------------------------------------------

    public function testBarraDeiPassiInFirmaInTitulus(): void
    {
        $this->assertSame('In firma in Titulus', PassiConvenzione::passi('in_titulus')[2]['titolo']);
        $this->assertSame('Dal Direttore per la firma', PassiConvenzione::passi('da_firmare')[2]['titolo']);
        $this->assertSame(2, PassiConvenzione::corrente('in_titulus', true));
    }

    public function testPecFermaInInvioDaPiuDiUnQuartoDOraDiventaCosaDaFare(): void
    {
        $id = (int) $this->concludi()['id'];
        $daMandare = $this->servizio(CoseDaFare::class);
        // un invio appena partito non è ancora una cosa da fare
        $this->db->esegui("UPDATE convenzioni_compilate SET pec_stato = 'invio', pec_il = '2026-10-05 11:50:00' WHERE id = ?", [$id]);
        $this->assertSame(0, $daMandare->pecScuoleDaMandare());
        $this->assertStringNotContainsString('PEC', $this->cosaDaFare());

        // il processo è caduto: dopo MINUTI_INVIO si manda a mano, come «da_mandare»
        $this->db->esegui("UPDATE convenzioni_compilate SET pec_il = '2026-10-05 11:40:00' WHERE id = ?", [$id]);
        $this->assertSame(1, $daMandare->pecScuoleDaMandare());
        $this->assertStringContainsString('Manda la PEC alla scuola', $this->cosaDaFare());
        $scheda = $this->servizio(SchedaScuolaFsl::class)->scheda('CSIS00001A', 2026, false);
        $this->assertSame('da_mandare', $scheda['registrate'][0]['pec_stato']);
        $this->assertStringContainsString('si è interrotto', $scheda['registrate'][0]['pec_nota']);
        $this->assertSame('success', $this->azione('cv_pec_mandata', ['cv_pec_mandata' => (string) $id], 'CSIS00001A')['tono']);
        $this->assertSame(0, $daMandare->pecScuoleDaMandare());
    }

    public function testCodiceFiscaleDellaScuolaPresoDallAnagrafeSeNeiDatiManca(): void
    {
        $id = $this->caricata();
        $this->db->esegui('UPDATE convenzioni_compilate SET dati_json = ? WHERE id = ?', ['{"scuola":{"denominazione":"Liceo Galilei","codice":"CSPS00001A"}}', $id]);

        // l'anagrafe di oggi non ha la colonna: ci si ferma come prima
        $r = $this->servizio(AvvioIterFsl::class)->invia($id, 'admin@x.it', 1);
        $this->assertSame('danger', $r['tono']);
        $this->assertStringContainsString('codice fiscale', $r['messaggio']);
        $this->assertCount(0, $this->titulus->inviati);

        $this->db->comando("ALTER TABLE scuole ADD COLUMN codice_fiscale VARCHAR(20) NOT NULL DEFAULT ''");
        $this->db->esegui("UPDATE scuole SET codice_fiscale = '80009990001' WHERE codice = 'CSPS00001A'");
        $r = $this->servizio(AvvioIterFsl::class)->invia($id, 'admin@x.it', 1);

        $this->assertSame('success', $r['tono'], $r['messaggio']);
        $this->assertStringContainsString('80009990001', $this->titulus->inviati[0]);
    }

    // ---- senza la regola in azione «iter» ----------------------------------------------------------------------------------------------------------------

    public function testSenzaRegolaIterTuttoComePrima(): void
    {
        $this->db->esegui("UPDATE titulus_regole SET azione = ''");
        $id = $this->caricata();

        $this->assertFalse($this->servizio(AvvioIterFsl::class)->attivo());
        $this->assertSame('danger', $this->servizio(AvvioIterFsl::class)->invia($id, 'admin@x.it', 1)['tono']);
        $this->assertCount(0, $this->titulus->inviati);
        $this->assertSame('Da prendere in carico', $this->cosaDaFare());
        $this->assertNull($this->servizio(ServizioConvenzioneFirmata::class)->protocolloIngresso($id, '12', '2026-10-05', 'admin@x.it')['errore']);
        $this->assertSame('da_firmare', $this->cc($id)['stato_iter'], 'come sempre: protocollo in entrata e subito al Direttore');
        $this->assertSame('', (string) $this->cc($id)['pec_stato']);
    }

    // ---- aiuti -------------------------------------------------------------------------------------------------------------------------------------------

    /** La regola dedicata al protocollo in entrata: in arrivo, protocolla subito, stesso fascicolo, senza repertorio. */
    private function regolaEntrata(): void
    {
        $this->db->esegui("INSERT INTO titulus_regole (nome, applica_a, tipo_documento, azione, uo, rpa_nome, rpa_matricola, cod_titolario, fascicolo_numero)
            VALUES ('Entrata', 'convenzione_fsl', 'arrivo', 'protocolla', '2014', 'Rossi Mario', '12345', '3/2', '2026-UCALPRG-3/2.1')");
    }

    private function env(string $righe): void
    {
        $percorso = $this->radiceProva . '/prova.env';
        file_put_contents($percorso, $righe);
        $this->c->istanza(FileEnv::class, new FileEnv($percorso));
    }

    /** Una convenzione che la scuola ha caricato firmata, con le date e il docente salvati dall'ufficio. */
    private function caricata(): int
    {
        $firmata = $this->firma("%PDF-1.7\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n", 'Dirigente');
        file_put_contents($this->radiceProva . '/uploads/convenzioni_compilate/firmate/scuola.pdf', $firmata);
        file_put_contents($this->radiceProva . '/uploads/convenzioni_compilate/firmate/all.pdf', "%PDF-1.7\nAllegato A\n%%EOF\n");
        $campi = [
            'token' => 'tok' . bin2hex(random_bytes(3)), 'scuola_codice' => 'CSPS00001A', 'email' => 'scuola@x.it',
            'dati_json' => '{"scuola":{"denominazione":"Liceo Galilei","codice":"CSPS00001A","cf":"80001230789","indirizzo":"Via Roma 1","comune":"Cosenza"}}',
            'stato_iter' => 'caricata_scuola', 'file_firmato' => 'uploads/convenzioni_compilate/firmate/scuola.pdf', 'firmata_il' => '2026-10-05 10:00:00',
            'file_allegato_scuola' => 'uploads/convenzioni_compilate/firmate/all.pdf', 'valida_dal' => '2026-10-10', 'valida_al' => '2027-10-09',
            'docenti_json' => '[{"nome":"Prof. Verdi","email":"verdi@unical.it"}]',
        ];

        return $this->db->inserisci('INSERT INTO convenzioni_compilate (' . implode(',', array_keys($campi)) . ') VALUES (' . implode(',', array_fill(0, count($campi), '?')) . ')', array_values($campi));
    }

    /** @return array{0: int, 1: string} [compilazione mandata in firma, il file come lo restituirà Titulus con la firma del Direttore] */
    private function inFirma(): array
    {
        $id = $this->caricata();
        $r = $this->servizio(AvvioIterFsl::class)->invia($id, 'admin@x.it', 1);
        $this->assertSame('success', $r['tono'], $r['messaggio']);

        return [$id, $this->firma((string) file_get_contents($this->radiceProva . '/uploads/convenzioni_compilate/firmate/scuola.pdf'), 'Direttore')];
    }

    /** @return array<string, mixed> la riga della compilazione conclusa dall'iter */
    private function concludi(): array
    {
        [$id, $firmato] = $this->inFirma();
        $this->titulus->numero = self::NUMERO;
        $this->titulus->contenuto = $firmato;
        $r = $this->servizio(GiroIter::class)->controlla(ProtocollaDefinitivaFslInTitulus::RIF, $id);
        $this->assertSame('concluso', $r['esito'], $r['messaggio']);

        return $this->cc($id);
    }

    private function temporaneo(string $contenuto): string
    {
        $p = $this->radiceProva . '/confermato.pdf';
        file_put_contents($p, $contenuto);

        return $p;
    }

    /** La «prossima cosa da fare» dell'unica scuola dell'elenco. */
    private function cosaDaFare(): string
    {
        $righe = $this->servizio(ElencoScuoleFsl::class)->righe(2026);

        return (string) ($righe[0]['cosa'] ?? '');
    }

    /** @param array<string, string> $post */
    private function azione(string $azione, array $post, string $istituto): array
    {
        return $this->servizio(AzioniIter::class)->esegui(Richiesta::finta('POST', 'fsl_scuole', [], $post), $azione, $istituto, ['id' => 1, 'email' => 'admin@x.it', 'nome' => 'Admin']);
    }

    private function emailA(string $a): int
    {
        return count(array_filter($this->mailer->inviate, static fn (array $m): bool => $m['a'] === $a));
    }

    private function cc(int $id): array
    {
        return $this->riga('convenzioni_compilate', $id) ?? [];
    }

    private function rimuovi(string $d): void
    {
        foreach (glob($d . '/{,.}*', GLOB_BRACE) ?: [] as $f) {
            if (basename($f) === '.' || basename($f) === '..') {
                continue;
            }
            is_dir($f) ? $this->rimuovi($f) : @unlink($f);
        }
        @rmdir($d);
    }

    /** Titulus che non esce dal portale: tiene l'XML dei documenti accettati; il numero dell'iter arriva quando lo decide la prova. */
    private function titulusFinto(): object
    {
        return new class () implements ClienteTitulus, FabbricaClienteTitulus, LettoreXmlTitulus {
            /** @var list<string> */
            public array $inviati = [];
            /** @var list<string> */
            public array $fascicoli = [];
            public ?\Throwable $errore = null;
            /** solo per le bozze dell'iter: l'entrata passa */
            public ?\Throwable $erroreBozza = null;
            public string $numero = '';
            public string $contenuto = '';

            public function crea(ConfigTitulus $config, string $password): ClienteTitulus
            {
                return $this;
            }

            public function salvaDocumento(string $xmlDocumento, array $allegati, bool $inviaEmail): array
            {
                if ($this->errore !== null) {
                    throw $this->errore;
                }
                if ($this->erroreBozza !== null && str_contains($xmlDocumento, 'bozza="si"')) {
                    throw $this->erroreBozza;
                }
                $this->inviati[] = $xmlDocumento;

                return ['nrecord' => '900', 'num_prot' => str_contains($xmlDocumento, 'bozza="si"') ? '' : '2026-UCALPRG-0000901', 'url' => ''];
            }

            public function fascicola(string $xmlFascicolo, string $matricolaRpa): void
            {
                $this->fascicoli[] = $xmlFascicolo;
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
                return [['titolo' => 'convenzione.pdf', 'fileId' => 'f1', 'principale' => true, 'sha256' => hash('sha256', $this->contenuto)]];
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
                return '<Response/>';
            }

            public function xmlDocumento(string $id): string
            {
                return '<Response/>';
            }
        };
    }

    /** Aggiunge in coda una firma PAdES vera (certificato di prova). */
    private function firma(string $pdf, string $nome): string
    {
        $dir = sys_get_temp_dir() . '/i4f_' . bin2hex(random_bytes(4));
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
