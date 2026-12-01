<?php

declare(strict_types=1);

namespace Tests\Integration\ConvenzioniTesi;

use App\Anagrafi\ClientApiAteneo;
use App\ConvenzioniTesi\AvvioIterTesi;
use App\ConvenzioniTesi\Costanti;
use App\ConvenzioniTesi\ProtocollaConvenzioneTesiInTitulus;
use App\ConvenzioniTesi\ProtocollaDefinitivaTesiInTitulus;
use App\ConvenzioniTesi\SeguitoTesi;
use App\ConvenzioniTesi\ServizioConvenzioniTesi;
use App\Core\Container;
use App\Core\Database;
use App\Core\Orologio;
use App\Core\Sito;
use App\Infrastructure\Mail\Mailer;
use App\Infrastructure\Pdf\FirmePades;
use App\Infrastructure\Pdf\VerificaFirme;
use App\Infrastructure\Sicurezza\Cifratura;
use App\Protocollo\GiroIter;
use App\Protocollo\InvioProtocollo;
use RuntimeException;
use Tests\Doppi\AnagrafiClientApiFinto;
use Tests\Doppi\OrologioFisso;
use Tests\Integration\ConDirezione;
use Tests\Integration\DatabaseDiProva;
use Unical\Titulus\ClienteTitulus;
use Unical\Titulus\ConfigTitulus;
use Unical\Titulus\FabbricaClienteTitulus;
use Unical\Titulus\LettoreXmlTitulus;

require_once __DIR__ . '/IterConvenzioneTesiTest.php';   // MailerCheFallisce

/**
 * Le convenzioni di tesi con la regola «convenzione_tesi_definitivo» in azione «iter» (I5): un solo documento IN ARRIVO con repertorio e voce, avvio da solo
 * solo senza dubbi, riserva con la firma del Direttore nel portale, conclusione con il file all'azienda (allegato o link), respinto, e il giro di sempre
 * senza la regola. Titulus è un finto che non esce in rete; le firme PAdES sono vere, con un certificato di prova.
 */
final class IterApprovaFirmaTesiTest extends DatabaseDiProva
{
    use ConDirezione;

    private const NUMERO = '2026-UCALPRG-0000900';
    private const AZIENDA = 'info@biolab.it';
    private const REFERENTE = 'referente@biolab.example.it';
    private const POST = ['ragione_sociale' => 'BioLab Calabria S.r.l.', 'forma_giuridica' => 'S.r.l.', 'piva' => '01234567890', 'cf' => '01234567890', 'comune' => 'Rende', 'provincia' => 'cs',
        'indirizzo' => 'Via Pietro Bucci 12', 'pec' => 'BioLab@pec.example.it', 'rappr_titolo' => 'Dott.ssa', 'rappr_nome' => 'Maria Rossi', 'rappr_qualifica' => 'Amministratore Unico',
        'settore' => 'Biotecnologie', 'sito' => 'www.biolab.example.it', 'consenso_elenco' => '1', 'referente_nome' => 'Paolo Verdi', 'referente_email' => self::REFERENTE];

    private Container $c;
    private MailerCheFallisce $mailer;
    private object $titulus;
    private string $radice;

    /** @var array{0: mixed, 1: mixed}|null chiave e certificato di prova */
    private static ?array $firmatario = null;

    protected function tabelle(): array
    {
        $t = $this->tabelleUffici() + [
            'utenti' => 'CREATE TABLE utenti (id INT PRIMARY KEY, email VARCHAR(150) NULL, ruolo_id INT DEFAULT 5, codice_fiscale VARCHAR(16) NULL)',
            'impostazioni_sistema' => 'CREATE TABLE impostazioni_sistema (id INT PRIMARY KEY, ' . self::COLONNE_ASSENZA . ', tesi_direttore_titolo VARCHAR(20) NOT NULL DEFAULT \'Prof.\', tesi_direttore_nome VARCHAR(150) NOT NULL DEFAULT \'\', tesi_direttore_nato_a VARCHAR(100) NOT NULL DEFAULT \'\', tesi_direttore_nato_il DATE NULL)',
            'log_attivita' => 'CREATE TABLE log_attivita (id INT AUTO_INCREMENT PRIMARY KEY, utente_id INT DEFAULT NULL, azione VARCHAR(255) NOT NULL, dettagli_json TEXT DEFAULT NULL,
                indirizzo_ip VARCHAR(45) DEFAULT NULL, data_ora DATETIME DEFAULT CURRENT_TIMESTAMP)',
        ];
        foreach (['convenzioni_tesi', 'pratiche', 'pratiche_firme', 'titulus_config', 'titulus_regole', 'titulus_cc', 'titulus_invii', 'titulus_voci_indice', 'titulus_repertori'] as $nome) {
            $t[$nome] = self::tabellaVera($nome);
        }

        return $t;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->allineaColonne();
        $this->radice = sys_get_temp_dir() . '/tesi_i5_' . bin2hex(random_bytes(4));
        mkdir($this->radice . '/modelli_documenti', 0755, true);
        copy(dirname(__DIR__, 3) . '/modelli_documenti/convenzione_tesi.docx', $this->radice . '/modelli_documenti/convenzione_tesi.docx');
        mkdir($this->radice . '/assets/modelli', 0755, true);
        copy(dirname(__DIR__, 3) . '/assets/modelli/logo_lettera_incarico.jpg', $this->radice . '/assets/modelli/logo_lettera_incarico.jpg');
        $this->mailer = new MailerCheFallisce();
        $this->titulus = $this->titulusFinto();
        $c = new Container();
        $c->istanza(Container::class, $c);
        $c->istanza(Database::class, $this->db);
        $c->istanza(Mailer::class, $this->mailer);
        $c->istanza(Orologio::class, new OrologioFisso('2026-10-19 09:00:00'));
        $c->istanza(Sito::class, new Sito($this->radice, 'https://portale.test/eventi'));
        $c->istanza(VerificaFirme::class, new FirmePades());
        $c->istanza(ClientApiAteneo::class, new AnagrafiClientApiFinto());
        $cifratura = new Cifratura('una-frase-lunga-almeno-sedici');
        $c->istanza(Cifratura::class, $cifratura);
        $c->istanza(\App\Core\IndirizzoClient::class, new class () implements \App\Core\IndirizzoClient {
            public function ip(): ?string
            {
                return null;
            }
        });
        \App\Protocollo\Registrazione::registra($c);
        \App\ConvenzioniTesi\Registrazione::registra($c);
        $c->istanza(FabbricaClienteTitulus::class, $this->titulus);   // dopo la registrazione, che mette la fabbrica vera
        $this->c = $c;
        $this->db->esegui('INSERT INTO impostazioni_sistema (id) VALUES (1)');
        $this->db->esegui("INSERT INTO utenti (id, email, ruolo_id) VALUES (1, 'admin@x.it', 1), (2, 'direttore@unical.it', 4)");
        $this->db->esegui("INSERT INTO uffici (nome, chiave) VALUES ('Ufficio convenzioni di tesi', 'convenzioni_tesi')");
        $this->db->esegui("INSERT INTO uffici_persone (ufficio_id, email, nominativo) VALUES (1, 'protocollo@unical.it', 'Anna Protocollo')");
        $this->impostaDirettore('Mario Bianchi', 'direttore@unical.it');
        $this->db->esegui("INSERT INTO titulus_config (id, attivo, url_ws, username, aoo, password_cifrata) VALUES (1, 1, 'https://titulus-unical.pp.cineca.it/titulus_ws/services/Titulus4?wsdl', 'portale', 'ABC', ?)", [$cifratura->cifra('segreta')]);
        $this->db->esegui("INSERT INTO titulus_voci_indice (id, voce) VALUES (1, 'CONVENZIONI TESI DI PROVA')");
        $this->db->esegui("INSERT INTO titulus_repertori (id, codice, nome) VALUES (1, 'ConvTSP', 'Convenzioni per stage e tirocini')");
        $this->db->esegui("INSERT INTO titulus_regole (nome, applica_a, tipo_documento, azione, voce_indice_id, repertorio_id, uo, rpa_nome, rpa_matricola, cod_titolario)
            VALUES ('Definitivo', 'convenzione_tesi_definitivo', 'arrivo', 'iter', 1, 1, '2014.2', 'Rossi Mario', '12345', '05/06')");
        $this->db->esegui("INSERT INTO titulus_regole (nome, applica_a, tipo_documento, uo, cod_titolario) VALUES ('Ingresso', 'convenzione_tesi', 'arrivo', '2014', '3/2')");
    }

    protected function tearDown(): void
    {
        $this->rimuovi($this->radice);
    }

    // ---- caricamento e avvio ------------------------------------------------------------------------------------------------------------------------------

    public function testCaricamentoSenzaDubbiParteUnSoloDocumentoInArrivo(): void
    {
        [$id] = $this->caricata();

        $r = $this->riga($id);
        $this->assertSame(Costanti::IN_TITULUS, $r['stato'], (string) $r['protocollo_errore']);
        $this->assertNotEmpty($r['iter_il']);
        $this->assertSame('', (string) $r['protocollo_ingresso'], 'nessun protocollo in entrata');
        $this->assertCount(1, $this->titulus->inviati);
        $xml = $this->titulus->inviati[0];
        $this->assertStringContainsString('tipo="arrivo"', $xml);
        $this->assertStringContainsString('bozza="si"', $xml);
        $this->assertStringContainsString('CONVENZIONI TESI DI PROVA', $xml);
        $this->assertStringContainsString('<repertorio cod="ConvTSP"', $xml);
        $this->assertStringContainsString('05/06', $xml);
        $this->assertStringContainsString('2014.2', $xml);
        $this->assertStringContainsString('BioLab Calabria S.r.l.', $xml);
        $this->assertStringContainsString('biolab@pec.example.it', strtolower($xml));
        $this->assertSame(1, (int) $this->db->valore('SELECT COUNT(*) FROM titulus_invii'));
        $this->assertSame($this->s()->rifIter($r), (string) $this->db->valore('SELECT rif_tipo FROM titulus_invii'));
        $this->assertFalse(ServizioConvenzioniTesi::caricabile($r), 'l\'azienda non sostituisce più il file');
        $this->assertSame(0, $this->mailA('direttore@unical.it'));

        // un secondo avvio non manda un secondo documento; il protocollo in entrata è rifiutato
        $this->assertFalse($this->avvio()->invia($id, 'Anna', 1)['inviata']);
        $this->assertNotNull($this->c->get(ProtocollaConvenzioneTesiInTitulus::class)->protocolla($id, 'Anna', 1)['errore']);
        $this->assertCount(1, $this->titulus->inviati);
    }

    public function testSenzaDatePartePerContoEAllaRegistrazioneLePropone(): void
    {
        // primo caricamento, l'ufficio non ha messo le date: parte lo stesso
        [$id, $caricato] = $this->caricata(self::AZIENDA, false);
        $r = $this->riga($id);
        $this->assertSame(Costanti::IN_TITULUS, $r['stato'], (string) $r['protocollo_errore']);
        $this->assertCount(1, $this->titulus->inviati);
        $this->assertEmpty($r['valida_dal']);

        $this->assertNull($this->concluso($id, $this->firma($caricato, 'Direttore')));

        $r = $this->riga($id);
        $this->assertSame(Costanti::PROTOCOLLATA, $r['stato']);
        $this->assertSame(['2026-10-19', '2031-10-18'], [$r['valida_dal'], $r['valida_al']], 'dalla data del protocollo, 5 anni meno un giorno');
    }

    public function testLeDateMesseDallUfficioRestanoEQuelleVuoteSiPropongonoDallaData(): void
    {
        $this->assertSame(['2026-11-01', '2027-10-31'], Costanti::validita('2026-11-01', '2027-10-31', '2026-10-19'));
        $this->assertSame(['2026-10-19', '2031-10-18'], Costanti::validita('', null, '2026-10-19'));
        $this->assertSame(['2026-11-01', '2031-10-31'], Costanti::validita('2026-11-01', '', '2026-10-19'));
        $this->assertSame(['2026-10-19', '2027-01-01'], Costanti::validita(null, '2027-01-01', '2026-10-19'));
    }

    public function testLaBarraDeiPassiDopoLIterNonParlaDiFirmaDelDirettoreNelPortale(): void
    {
        [$id, $caricato] = $this->caricata();
        $inFirma = Costanti::passi($this->riga($id));
        $this->assertSame([Costanti::PASSO_IN_TITULUS, Costanti::PASSO_REPERTORIATA], [$inFirma[2], $inFirma[3]]);

        $this->assertNull($this->concluso($id, $this->firma($caricato, 'Direttore')));
        $dopo = implode(' | ', Costanti::passi($this->riga($id)));
        $this->assertStringContainsString('Firmata e repertoriata', $dopo);
        $this->assertStringNotContainsString('Dal Direttore per la firma', $dopo);
        $this->assertStringNotContainsString('protocollo in uscita', $dopo);

        // con la riserva (il Direttore firma nel portale) restano le parole di sempre
        $this->assertSame(Costanti::PASSI, Costanti::passi(['stato' => Costanti::DA_FIRMARE, 'iter_il' => '2026-10-19 09:00:00', 'iter_riserva' => 'rifiutata']));
        $this->assertSame(Costanti::PASSI, Costanti::passi(['stato' => Costanti::CARICATA]));
    }

    public function testControlliInDubbioRestaAllUfficio(): void
    {
        // un file che non è quello dato dal portale (firmato un altro PDF): resta all'ufficio anche con le date
        $altro = $this->avvia('altra@ente.it', ['piva' => '09876543210', 'cf' => '09876543210', 'ragione_sociale' => 'Altro Ente'] + self::POST);
        $this->date($altro);
        $this->assertNotNull($this->s()->pdf($this->riga($altro)));
        $d = new \App\Infrastructure\Pdf\Documento();
        $d->paragrafo('Un altro testo');
        $this->assertNull($this->s()->carica($this->riga($altro), $this->firma($d->pdf(), 'Azienda')));
        $this->assertSame(Costanti::CARICATA, $this->riga($altro)['stato']);
        $this->assertStringStartsWith('Non è andata al protocollo da sola:', (string) $this->riga($altro)['protocollo_errore']);

        // un file senza firma non si carica nemmeno
        $nuovo = $this->avvia('terza@ente.it', ['piva' => '11111111111', 'cf' => '11111111111', 'ragione_sociale' => 'Terzo Ente'] + self::POST);
        $this->assertNotNull($this->s()->carica($this->riga($nuovo), (string) $this->s()->pdf($this->riga($nuovo))));
        $this->assertCount(0, $this->titulus->inviati);
    }

    // ---- riserva ------------------------------------------------------------------------------------------------------------------------------------------

    public function testAvvioRifiutatoVaAlDirettoreEPoiProtocolloNormaleSenzaVoce(): void
    {
        $this->titulus->errore = new RuntimeException('voce di indice non valida (prova)');
        [$id] = $this->caricata();

        $r = $this->riga($id);
        $this->assertSame(Costanti::DA_FIRMARE, $r['stato'], (string) $r['protocollo_errore']);
        $this->assertStringContainsString('voce di indice non valida', (string) $r['iter_riserva']);
        $this->assertSame(1, $this->mailA('direttore@unical.it'));
        $this->assertSame('', (string) $r['protocollo_ingresso']);

        // il Direttore firma nel portale: protocollo normale (anche con l'interruttore dell'automatico spento), senza bozza né voce d'indice
        $this->titulus->errore = null;
        $firmato = $this->firma((string) file_get_contents($this->radice . '/' . $r['file_firmato']), 'Direttore');
        $this->titulus->contenuto = $firmato;
        $this->assertNull($this->s()->caricaFirmatoDirettore($r, $firmato));

        $r = $this->riga($id);
        $this->assertSame(Costanti::PROTOCOLLATA, $r['stato'], (string) $r['protocollo_errore'] . ' ' . $r['avviso_firma']);
        $this->assertCount(1, $this->titulus->inviati, 'l\'unico invio accettato è quello normale');
        $xml = $this->titulus->inviati[0];
        $this->assertStringContainsString('tipo="arrivo"', $xml);
        $this->assertStringContainsString('<repertorio cod="ConvTSP"', $xml);
        $this->assertStringContainsString('05/06', $xml);
        $this->assertStringNotContainsString('bozza="si"', $xml);
        $this->assertStringNotContainsString('CONVENZIONI TESI DI PROVA', $xml);
        $this->assertSame(1, $this->mailA(self::REFERENTE), 'è passata dall\'iter: l\'azienda riceve il file');
        $this->assertSame(2, $this->mailA(self::AZIENDA), 'all\'email della convenzione solo l\'invito e la ricevuta del caricamento');
    }

    // ---- conclusione --------------------------------------------------------------------------------------------------------------------------------------

    public function testConclusaProtocollataConIlFileAllaziendaUnaVoltaSola(): void
    {
        [$id, $caricato] = $this->caricata();
        $firmato = $this->firma($caricato, 'Direttore');
        $this->titulus->numero = self::NUMERO;
        $this->titulus->contenuto = $firmato;
        $this->titulus->record = '<Response><doc nrecord="900"><repertorio cod="ConvTSP" numero="12/2026"/></doc></Response>';
        $this->mailer->inviate = [];

        $r = $this->c->get(GiroIter::class)->controlla(ProtocollaDefinitivaTesiInTitulus::RIF, $id);

        $this->assertSame('concluso', $r['esito'], $r['messaggio']);
        $riga = $this->riga($id);
        $this->assertSame(Costanti::PROTOCOLLATA, $riga['stato']);
        $this->assertStringContainsString(self::NUMERO, (string) $riga['protocollo']);
        $this->assertSame('12/2026', $riga['repertorio']);
        $this->assertSame(['2026-10-25', '2031-10-24'], [$riga['valida_dal'], $riga['valida_al']]);
        $this->assertSame($firmato, file_get_contents($this->radice . '/' . $riga['file_definitivo']));
        $this->assertSame($firmato, file_get_contents($this->radice . '/' . $riga['file_originale']));
        $this->assertSame('ok', $riga['originale_stato']);
        $this->assertSame('titulus', $riga['protocollato_origine']);
        $this->assertNotEmpty($riga['azienda_avvisata_il']);

        $mail = $this->ricevute(self::REFERENTE);
        $this->assertCount(1, $mail);
        $this->assertStringContainsString(self::NUMERO, $mail[0]['corpo']);
        $this->assertStringContainsString('12/2026', $mail[0]['corpo']);
        $this->assertCount(1, $mail[0]['allegati']);
        $this->assertSame($firmato, file_get_contents($mail[0]['allegati'][0]['path']));
        $this->assertSame(0, $this->mailA(self::AZIENDA), 'un\'email sola, al referente');

        // richiamato una seconda volta non registra di nuovo e non rimanda niente
        $prima = count($this->mailer->inviate);
        $this->assertNull($this->concluso($id, $firmato));
        $this->s()->avvisaStipula($id);
        $this->assertCount($prima, $this->mailer->inviate);
        $this->assertSame($riga['protocollo'], $this->riga($id)['protocollo']);
    }

    public function testSopraOttoMegaNienteAllegatoMaIlLinkAllaPagina(): void
    {
        [$id, $caricato] = $this->caricata();
        $grande = $this->firma($caricato, 'Direttore') . "\n%" . str_repeat('x', ServizioConvenzioniTesi::MAX_ALLEGATO_EMAIL) . "\n";
        $this->assertLessThanOrEqual(Costanti::MAX_FILE, strlen($grande));
        $this->mailer->inviate = [];

        $this->assertNull($this->concluso($id, $grande));

        $mail = $this->ricevute(self::REFERENTE);
        $this->assertCount(1, $mail);
        $this->assertSame([], $mail[0]['allegati']);
        $this->assertStringContainsString('convenzione_tesi.php?', $mail[0]['corpo']);
        $this->assertStringContainsString((string) $this->riga($id)['token'], $mail[0]['corpo']);
    }

    public function testEmailNonPartitaSiRiprovaUnaVolta(): void
    {
        [$id, $caricato] = $this->caricata();
        $this->mailer->inviate = [];
        $this->mailer->nonConsegnare = [self::REFERENTE];

        $this->assertNull($this->concluso($id, $this->firma($caricato, 'Direttore')));
        $this->assertEmpty($this->riga($id)['azienda_avvisata_il']);

        $this->mailer->nonConsegnare = [];
        $this->mailer->inviate = [];
        $this->s()->avvisaStipula($id);
        $this->s()->avvisaStipula($id);
        $this->assertSame(1, $this->mailA(self::REFERENTE));
    }

    public function testFileDiTitulusDaControllareLUfficioCaricaIlDocumento(): void
    {
        [$id, $caricato] = $this->caricata();
        $this->titulus->numero = self::NUMERO;
        $this->titulus->contenuto = $caricato;   // il file di Titulus non ha la firma del Direttore
        $giro = $this->c->get(GiroIter::class);

        $this->assertSame('da_controllare', $giro->controlla(ProtocollaDefinitivaTesiInTitulus::RIF, $id)['esito']);
        $this->assertSame(Costanti::IN_TITULUS, $this->riga($id)['stato']);
        $this->assertCount(1, $giro->daControllare());

        $firmato = $this->firma($caricato, 'Direttore');
        $tmp = (string) tempnam(sys_get_temp_dir(), 'i5');
        file_put_contents($tmp, $firmato);
        $errore = $giro->confermaAMano(ProtocollaDefinitivaTesiInTitulus::RIF, $id, $tmp, 1);
        unlink($tmp);

        $this->assertNull($errore);
        $r = $this->riga($id);
        $this->assertSame(Costanti::PROTOCOLLATA, $r['stato']);
        $this->assertSame('a_mano', $r['originale_stato']);
        $this->assertSame('mano', $r['protocollato_origine']);
        $this->assertSame([], $giro->daControllare());
    }

    // ---- respinto -----------------------------------------------------------------------------------------------------------------------------------------

    public function testRespintoTornaAllUfficioELAziendaNonEAvvisata(): void
    {
        [$id] = $this->caricata();
        $this->mailer->inviate = [];

        // la strada del pulsante «Respinto» del pannello: si chiude l'invio nel registro e la convenzione segue
        $this->assertNull($this->c->get(InvioProtocollo::class)->respinto($this->s()->rifIter($this->riga($id)), $id, 'manca il timbro', 1));

        $r = $this->riga($id);
        $this->assertSame(Costanti::CARICATA, $r['stato']);
        $this->assertSame('manca il timbro', $r['iter_respinto']);
        $this->assertEmpty($r['iter_il']);
        $this->assertSame(0, $this->mailA(self::AZIENDA));
        $this->assertSame(0, $this->mailA(self::REFERENTE));
        $this->assertContains('protocollo@unical.it', $this->c->get(SeguitoTesi::class)->emailUfficio($id));

        // l'ufficio può rimandare lo stesso file: nasce un documento nuovo
        $es = $this->avvio()->invia($id, 'Anna', 1);
        $this->assertSame('success', $es['tono'], $es['messaggio']);
        $this->assertSame(Costanti::IN_TITULUS, $this->riga($id)['stato']);
        $this->assertSame('', (string) $this->riga($id)['iter_respinto']);
        $this->assertCount(2, $this->titulus->inviati);
    }

    // ---- giro invariato -----------------------------------------------------------------------------------------------------------------------------------

    public function testLeModificheAgliArticoliSeguonoIlGiroDiSempre(): void
    {
        $id = $this->avvia(self::AZIENDA, self::POST + ['art' => [8 => 'Testo diverso proposto dall\'azienda.']]);
        $this->assertSame(Costanti::MODIFICHE, $this->riga($id)['stato']);
        $this->assertNull($this->s()->pdf($this->riga($id)));
        $this->assertNotNull($this->s()->carica($this->riga($id), $this->firma("%PDF-1.4\n", 'Azienda')));

        $this->assertNull($this->s()->rispondiModifiche($this->riga($id), [8 => ['azione' => 'accetta']]));

        $this->assertSame(Costanti::COMPILATA, $this->riga($id)['stato'], 'torna all\'azienda che firma');
        $this->assertCount(0, $this->titulus->inviati);
        $this->date($id);
        $this->assertNull($this->s()->carica($this->riga($id), $this->firma((string) $this->s()->pdf($this->riga($id)), 'Azienda')));
        $this->assertSame(Costanti::IN_TITULUS, $this->riga($id)['stato'], (string) $this->riga($id)['protocollo_errore']);
        $this->assertCount(1, $this->titulus->inviati);
    }

    public function testSenzaRegolaIterTuttoComePrima(): void
    {
        $this->db->esegui("UPDATE titulus_regole SET azione = 'protocolla' WHERE applica_a = 'convenzione_tesi_definitivo'");

        [$id] = $this->caricata();

        $r = $this->riga($id);
        $this->assertSame(Costanti::CARICATA, $r['stato']);
        $this->assertSame('', (string) $r['protocollo_errore']);
        $this->assertEmpty($r['iter_il']);
        $this->assertCount(0, $this->titulus->inviati);
        $this->assertSame([], glob($this->radice . '/' . Costanti::DIR_FIRMATE . 'da_firmare_*') ?: [], 'senza iter il PDF consegnato non si conserva');
        $this->assertFalse($this->avvio()->invia($id, 'Anna', 1)['inviata']);

        $es = $this->s()->protocolloIngresso($id, '1234', '2026-10-20', 'Anna');
        $this->assertNull($es['errore']);
        $this->assertNull($es['direttore']);
        $this->assertSame(Costanti::DA_FIRMARE, $this->riga($id)['stato']);
    }

    // ---- attrezzi -----------------------------------------------------------------------------------------------------------------------------------------

    private function s(): ServizioConvenzioniTesi
    {
        return $this->c->get(ServizioConvenzioniTesi::class);
    }

    private function avvio(): AvvioIterTesi
    {
        return $this->c->get(AvvioIterTesi::class);
    }

    /** @return array<string, string|null> */
    private function riga(int $id): array
    {
        return $this->s()->perId($id) ?? [];
    }

    /** @param array<string, mixed> $post */
    private function avvia(string $email, array $post): int
    {
        [$e, $id] = $this->s()->avvia($email, 'BioLab', Costanti::ORIGINE_INVITO, 'Anna');
        $this->assertNull($e);
        $this->assertSame([], $this->s()->salvaDati($this->riga($id), $post));

        return $id;
    }

    /** La validità già decisa dall'ufficio (come resta dopo un rifiuto). */
    private function date(int $id): void
    {
        $this->db->esegui("UPDATE convenzioni_tesi SET valida_dal = '2026-10-25', valida_al = '2031-10-24' WHERE id = ?", [$id]);
    }

    /**
     * L'azienda compila, scarica il PDF dal portale, lo firma e lo carica.
     *
     * @return array{0: int, 1: string} id e file caricato
     */
    private function caricata(string $email = self::AZIENDA, bool $date = true): array
    {
        $id = $this->avvia($email, self::POST);
        if ($date) {
            $this->date($id);
        }
        $pdf = $this->s()->pdf($this->riga($id));
        $this->assertNotNull($pdf);
        $firmato = $this->firma($pdf, 'Azienda');
        $this->assertNull($this->s()->carica($this->riga($id), $firmato));

        return [$id, $firmato];
    }

    private function concluso(int $id, string $pdf): ?string
    {
        $tmp = (string) tempnam(sys_get_temp_dir(), 'i5');
        file_put_contents($tmp, $pdf);
        try {
            return $this->c->get(SeguitoTesi::class)->concluso($id, ['protocollo' => self::NUMERO, 'repertorio' => '12/2026', 'data' => '2026-10-19', 'avviso' => '', 'nrecord' => '900', 'url' => '', 'invio_id' => 1, 'utente_id' => 1], $tmp);
        } finally {
            unlink($tmp);
        }
    }

    private function mailA(string $a): int
    {
        return count($this->ricevute($a));
    }

    /** @return list<array<string, mixed>> */
    private function ricevute(string $a): array
    {
        return array_values(array_filter($this->mailer->inviate, static fn (array $m): bool => $m['a'] === $a));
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

    private function titulusFinto(): object
    {
        return new class () implements ClienteTitulus, FabbricaClienteTitulus, LettoreXmlTitulus {
            /** @var list<string> */
            public array $inviati = [];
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

                return ['nrecord' => '900', 'num_prot' => str_contains($xmlDocumento, 'bozza="si"') ? '' : '2026-UCALPRG-0000901', 'url' => ''];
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
        $dir = sys_get_temp_dir() . '/i5f_' . bin2hex(random_bytes(4));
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
