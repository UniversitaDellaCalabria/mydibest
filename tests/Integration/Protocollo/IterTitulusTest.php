<?php

declare(strict_types=1);

namespace Tests\Integration\Protocollo;

use App\Core\Ambiente;
use App\Core\App;
use App\Core\Container;
use App\Core\IndirizzoClient;
use App\Email\InvioEmail;
use App\Email\ModelliEmail;
use App\Infrastructure\Audit\AuditLog;
use App\Infrastructure\Pdf\FirmePades;
use App\Infrastructure\Sicurezza\Cifratura;
use App\Protocollo\AvvioIter;
use App\Protocollo\AvvisiIter;
use App\Protocollo\GiroIter;
use App\Protocollo\InvioProtocollo;
use App\Protocollo\ProtocolloRepository;
use App\Protocollo\RichiestaProtocollo;
use App\Protocollo\SeguitiIter;
use App\Protocollo\SeguitoIter;
use App\Protocollo\ServizioProtocollo;
use App\Tutorato\VerificaPdfFirmato;
use RuntimeException;
use Tests\Doppi\MailerFinto;
use Tests\Integration\DatabaseDiProva;
use Unical\Titulus\AllegatoTitulus;
use Unical\Titulus\ClienteTitulus;
use Unical\Titulus\ConfigTitulus;
use Unical\Titulus\FabbricaClienteTitulus;
use Unical\Titulus\GeneratoreXml;
use Unical\Titulus\LettoreXmlTitulus;
use Unical\Titulus\RispostaPersaTitulus;

/** L'iter «approva e firma»: avvio con la riserva e giro dell'iter concluso, con un tipo di documento finto e un Titulus che non esce dal portale. */
final class IterTitulusTest extends DatabaseDiProva
{
    private const TIPO = 'tipo_finto';
    private const ID = 7;

    private object $cliente;
    private object $seguito;
    private MailerFinto $mailer;
    private ProtocolloRepository $registro;
    private ServizioProtocollo $servizio;
    private InvioProtocollo $invio;
    private AvvioIter $avvio;
    private GiroIter $giro;

    /** @var array{0: mixed, 1: mixed}|null chiave e certificato di prova */
    private static ?array $firmatario = null;

    protected function tabelle(): array
    {
        return [
            'titulus_config' => self::tabellaVera('titulus_config'),
            'titulus_regole' => self::tabellaVera('titulus_regole'),
            'titulus_cc' => self::tabellaVera('titulus_cc'),
            'titulus_invii' => self::tabellaVera('titulus_invii'),
            'titulus_voci_indice' => self::tabellaVera('titulus_voci_indice'),
            'titulus_repertori' => self::tabellaVera('titulus_repertori'),
            'log_attivita' => 'CREATE TABLE log_attivita (id INT AUTO_INCREMENT PRIMARY KEY, utente_id INT DEFAULT NULL, azione VARCHAR(255) NOT NULL, dettagli_json TEXT DEFAULT NULL,
                indirizzo_ip VARCHAR(45) DEFAULT NULL, data_ora DATETIME DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->allineaColonne();
        $this->cliente = new class () implements ClienteTitulus, LettoreXmlTitulus {
            public ?\Throwable $erroreInvio = null;
            public ?\Throwable $erroreLettura = null;
            /** @var list<string> */
            public array $inviati = [];
            /** @var list<string> */
            public array $fascicoli = [];
            public string $numProt = '';
            public string $xmlRecord = '<Response/>';
            public string $xmlDocumento = '<Response/>';
            public string $contenuto = '';
            public string $titolo = 'documento.pdf';
            public int $letture = 0;

            public function salvaDocumento(string $xmlDocumento, array $allegati, bool $inviaEmail): array
            {
                if ($this->erroreInvio !== null) {
                    throw $this->erroreInvio;
                }
                $this->inviati[] = $xmlDocumento;
                $bozza = str_contains($xmlDocumento, 'bozza="si"');

                return ['nrecord' => '900', 'num_prot' => $bozza ? '' : '2026-UCALPRG-0000901', 'url' => ''];
            }

            public function fascicola(string $xmlFascicolo, string $matricolaRpa): void
            {
                $this->fascicoli[] = $xmlFascicolo;
            }

            public function infoRecord(string $nrecord): array
            {
                ++$this->letture;
                if ($this->erroreLettura !== null) {
                    throw $this->erroreLettura;
                }

                return ['num_prot' => $this->numProt];
            }

            public function urlDocumento(string $id): ?string
            {
                return 'https://titulus-unical.pp.cineca.it/titulus/doc?id=900';
            }

            public function fileDelDocumento(string $id): array
            {
                return [['titolo' => $this->titolo, 'fileId' => 'f1']];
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
                return $this->xmlRecord;
            }

            public function xmlDocumento(string $id): string
            {
                return $this->xmlDocumento;
            }
        };
        $fabbrica = new class ($this->cliente) implements FabbricaClienteTitulus {
            public function __construct(private ClienteTitulus $c)
            {
            }

            public function crea(ConfigTitulus $config, string $password): ClienteTitulus
            {
                return $this->c;
            }
        };
        $this->seguito = new class () implements SeguitoIter {
            /** @var list<array{int, string}> */
            public array $riserve = [];
            /** @var list<array{id: int, numeri: array<string, mixed>, file: string, percorso: string}> */
            public array $conclusi = [];
            /** @var list<array{int, string}> */
            public array $respinti = [];
            public ?string $erroreRiserva = null;
            public ?string $erroreConcluso = null;

            public function riserva(int $rifId, string $motivo): ?string
            {
                $this->riserve[] = [$rifId, $motivo];

                return $this->erroreRiserva;
            }

            public function concluso(int $rifId, array $numeri, string $percorsoFile): ?string
            {
                $this->conclusi[] = ['id' => $rifId, 'numeri' => $numeri, 'file' => (string) file_get_contents($percorsoFile), 'percorso' => $percorsoFile];

                return $this->erroreConcluso;
            }

            public function respinto(int $rifId, string $nota): ?string
            {
                $this->respinti[] = [$rifId, $nota];

                return null;
            }

            public function emailUfficio(int $rifId): array
            {
                return ['ufficio@esempio.test'];
            }
        };

        $cifratura = new Cifratura('una-frase-lunga-almeno-sedici');
        $this->db->esegui('INSERT INTO titulus_config (id, attivo, url_ws, username, aoo, password_cifrata) VALUES (1, 1, ?, ?, ?, ?)',
            ['https://titulus-unical.pp.cineca.it/titulus_ws/services/Titulus4?wsdl', 'portale', 'ABC', $cifratura->cifra('segreta')]);
        $this->db->esegui("INSERT INTO titulus_voci_indice (id, voce) VALUES (1, 'CONVENZIONI DI PROVA')");
        $this->db->esegui("INSERT INTO titulus_repertori (id, codice) VALUES (1, 'CONVENZ')");
        $this->db->esegui("INSERT INTO titulus_regole (nome, applica_a, tipo_documento, azione, voce_indice_id, repertorio_id, uo, rpa_nome, rpa_matricola, cod_titolario, fascicolo_numero)
            VALUES ('Iter di prova', 'generale', 'arrivo', 'iter', 1, 1, '2014', 'Rossi Mario', '12345', '3/2', '2026-UCALPRG-3/2.1')");

        $contenitore = new Container();
        $contenitore->set(SeguitiIter::chiave(self::TIPO), fn (): SeguitoIter => $this->seguito);
        $seguiti = new SeguitiIter($contenitore);
        $this->mailer = new MailerFinto();
        $richiedente = new class () implements IndirizzoClient {
            public function ip(): ?string
            {
                return null;
            }
        };
        $avvisi = new AvvisiIter(new InvioEmail($this->mailer, new ModelliEmail($this->db)), new AuditLog($this->db), $richiedente);
        $this->registro = new ProtocolloRepository($this->db);
        $this->servizio = new ServizioProtocollo($this->registro, $cifratura, $fabbrica, new GeneratoreXml(), new Ambiente());
        $this->invio = new InvioProtocollo($this->servizio, $this->registro, $seguiti);
        $this->avvio = new AvvioIter($this->invio, $this->registro, $seguiti, $avvisi);
        $this->giro = new GiroIter($this->registro, $this->servizio, $seguiti, $avvisi, new VerificaPdfFirmato(new FirmePades()), new FirmePades());
    }

    // ---- avvio -------------------------------------------------------------------------------------------------------------------------------------------

    public function testAvvioRiuscitoRestaInApprovazione(): void
    {
        $r = $this->avvio->avvia(self::TIPO, self::ID, $this->richiesta());

        $this->assertSame('in_approvazione', $r['esito'], $r['messaggio']);
        $this->assertStringContainsString('bozza="si"', $this->cliente->inviati[0]);
        $this->assertStringContainsString('<voce_indice>CONVENZIONI DI PROVA</voce_indice>', $this->cliente->inviati[0]);
        $this->assertSame('in_approvazione', $this->invio->stato(self::TIPO, self::ID)['stato']);
        $riga = $this->rigaIter();
        $this->assertSame(['900', 'iter', hash('sha256', $this->inviatoPdf()), strlen($this->inviatoPdf())], [$riga['nrecord'], $riga['azione'], $riga['file_impronta'], (int) $riga['file_byte']]);
        $this->assertSame([], $this->seguito->riserve);
        $this->assertSame([], $this->mailer->inviate);
        $this->assertSame(1, $this->righeRegistro('Documento in approvazione in Titulus'));

        // un secondo avvio non rimanda il documento
        $this->assertSame('in_approvazione', $this->avvio->avvia(self::TIPO, self::ID, $this->richiesta())['esito']);
        $this->assertCount(1, $this->cliente->inviati);
    }

    public function testAvvioRifiutatoPassaAllaRiservaUnaVolta(): void
    {
        $this->cliente->erroreInvio = new RuntimeException('Voce di indice senza iter collegato.');

        $r = $this->avvio->avvia(self::TIPO, self::ID, $this->richiesta());

        $this->assertSame('riserva', $r['esito'], $r['messaggio']);
        $this->assertCount(1, $this->seguito->riserve);
        $this->assertSame([self::ID, 'Voce di indice senza iter collegato.'], $this->seguito->riserve[0]);
        $this->assertCount(1, $this->mailer->inviate);
        $this->assertSame('ufficio@esempio.test', $this->mailer->inviate[0]['a']);
        $this->assertStringContainsString('Voce di indice senza iter collegato.', $this->mailer->inviate[0]['corpo']);
        $this->assertSame(1, $this->righeRegistro('Iter rifiutato da Titulus: Voce di indice senza iter collegato., passa alla firma del Direttore nel portale'));
        $this->assertSame('libero', $this->invio->stato(self::TIPO, self::ID)['stato']);
    }

    public function testRiservaNonRiuscitaNonLanciaEccezioni(): void
    {
        $this->cliente->erroreInvio = new RuntimeException('Rifiutato.');
        $this->seguito->erroreRiserva = 'Manca il Direttore.';

        $r = $this->avvio->avvia(self::TIPO, self::ID, $this->richiesta());

        $this->assertSame('riserva_fallita', $r['esito']);
        $this->assertStringContainsString('Manca il Direttore.', $this->mailer->inviate[0]['corpo']);
    }

    public function testAvvioIncertoNonFaLaRiserva(): void
    {
        $this->cliente->erroreInvio = new RispostaPersaTitulus('La risposta non è arrivata.');

        $r = $this->avvio->avvia(self::TIPO, self::ID, $this->richiesta());

        $this->assertSame('incerto', $r['esito'], $r['messaggio']);
        $this->assertSame([], $this->seguito->riserve);
        $this->assertSame([], $this->mailer->inviate);
        $this->assertSame(1, $this->righeRegistro('Iter in Titulus: esito incerto, da controllare in Titulus'));
        $this->assertSame('incerto', $this->invio->stato(self::TIPO, self::ID)['stato']);
    }

    public function testRegolaSenzaIterOTipoSenzaSeguitoNonInvianoNiente(): void
    {
        $this->assertSame('fermo', $this->avvio->avvia('altro_tipo', self::ID, $this->richiesta('altro_tipo'))['esito']);
        $this->db->esegui("UPDATE titulus_regole SET azione = 'protocolla'");
        $this->assertSame('non_iter', $this->avvio->avvia(self::TIPO, self::ID, $this->richiesta())['esito']);
        $this->assertSame([], $this->cliente->inviati);
    }

    public function testDopoLaRiservaIlProtocolloENormale(): void
    {
        $this->cliente->erroreInvio = new RuntimeException('Rifiutato.');
        $this->avvio->avvia(self::TIPO, self::ID, $this->richiesta());
        $this->cliente->erroreInvio = null;

        $n = $this->invio->numero($this->richiesta(self::TIPO, true));

        $this->assertNull($n['errore']);
        $this->assertSame('2026-UCALPRG-0000901', $n['numero']);
        $xml = $this->cliente->inviati[0];
        $this->assertStringContainsString('bozza="no"', $xml);
        $this->assertStringNotContainsString('voce_indice', $xml);
        $this->assertStringContainsString('<repertorio cod="CONVENZ"', $xml);
        $this->assertStringContainsString('3/2', $xml);
        $this->assertStringContainsString('2014', $xml);
        $this->assertStringContainsString('Rossi Mario', $xml);
        $this->assertStringContainsString('2026-UCALPRG-3/2.1', $xml . implode('', $this->cliente->fascicoli));
        $this->assertSame('protocolla', $this->db->valore("SELECT azione FROM titulus_invii WHERE esito = 'ok'"));
        // la regola resta com'è
        $this->assertSame('iter', $this->db->valore('SELECT azione FROM titulus_regole'));
        $this->assertFalse($this->avvio->conIter($this->richiesta(self::TIPO, true)));
    }

    // ---- giro --------------------------------------------------------------------------------------------------------------------------------------------

    public function testSenzaNumeroEAncoraInCorso(): void
    {
        $this->avvia();

        $this->assertSame(['concluso' => 0, 'da_controllare' => 0, 'in_corso' => 1, 'errore' => 0], $this->giro->giro());
        $riga = $this->rigaIter();
        $this->assertSame(['', 0, ''], [$riga['iter_stato'], (int) $riga['iter_tentativi'], $riga['num_prot']]);
        $this->assertSame([], $this->seguito->conclusi);
        $this->assertSame('in_corso', $this->giro->situazione(self::TIPO, self::ID)['stato']);
        $this->assertStringContainsString('1 in approvazione', $this->giro->cron());
    }

    public function testConclusoConUnaFirmaInPiuUnaVoltaSola(): void
    {
        $this->avvia();
        $this->conclusoInTitulus($this->firma($this->inviatoPdf(), 'Il Direttore'));
        $this->cliente->xmlDocumento = '<Response><doc nrecord="900"><repertorio cod="CONVENZ" numero="12/2026"/></doc></Response>';

        $primo = $this->giro->giro();
        $secondo = $this->giro->giro();

        $this->assertSame(1, $primo['concluso']);
        $this->assertSame(0, array_sum($secondo));
        $this->assertCount(1, $this->seguito->conclusi);
        $c = $this->seguito->conclusi[0];
        $this->assertSame([self::ID, '2026-UCALPRG-0000900', '12/2026', date('Y-m-d'), '900'],
            [$c['id'], $c['numeri']['protocollo'], $c['numeri']['repertorio'], $c['numeri']['data'], $c['numeri']['nrecord']]);
        $this->assertSame($this->cliente->contenuto, $c['file']);
        $this->assertFileDoesNotExist($c['percorso']);
        $riga = $this->rigaIter();
        $this->assertSame(['concluso', '2026-UCALPRG-0000900', '12/2026'], [$riga['iter_stato'], $riga['num_prot'], $riga['num_rep']]);
        $this->assertSame('protocollato', $this->invio->stato(self::TIPO, self::ID)['stato']);
        $this->assertNull($this->giro->situazione(self::TIPO, self::ID));
        $this->assertSame('saltato', $this->giro->controlla(self::TIPO, self::ID)['esito']);
    }

    public function testUnaFirmaInPiuSopraQuellaDellaScuola(): void
    {
        $firmatoDallaScuola = $this->firma("%PDF-1.7\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n", 'La Preside');
        $this->avvia($firmatoDallaScuola);
        $this->conclusoInTitulus($this->firma($firmatoDallaScuola, 'Il Direttore'));

        $r = $this->giro->controlla(self::TIPO, self::ID);

        $this->assertSame('concluso', $r['esito'], $r['messaggio']);
        $this->assertSame('', $this->seguito->conclusi[0]['numeri']['repertorio'], 'senza repertorio non è un errore');
    }

    public function testRepertorioDallXml(): void
    {
        $this->assertSame('12/2026', GiroIter::repertorioDaXml('<doc><repertorio cod="CONVENZ" numero="12/2026"/></doc>'));
        $this->assertSame('34', GiroIter::repertorioDaXml('<Response><doc><repertorio cod="CONVENZ" numero="34">Convenzioni</repertorio></doc></Response>'));
        $this->assertSame('56/2026', GiroIter::repertorioDaXml('<doc><repertorio cod="CONVENZ">56/2026</repertorio></doc>'));
        $this->assertSame('78', GiroIter::repertorioDaXml('<doc><repertorio><numero>78</numero></repertorio></doc>'));
        $this->assertSame('', GiroIter::repertorioDaXml('<doc><repertorio cod="CONVENZ"/></doc>'));
        $this->assertSame('', GiroIter::repertorioDaXml('<doc/>'));
        $this->assertSame('', GiroIter::repertorioDaXml('non è XML <<'));
        $this->assertSame('', GiroIter::repertorioDaXml('<!DOCTYPE doc [<!ENTITY a "1">]><doc><repertorio numero="&a;"/></doc>'));
        $this->assertSame('', GiroIter::repertorioDaXml(''));
    }

    public function testRepertorioDallaRispostaDelRecord(): void
    {
        $this->avvia();
        $this->conclusoInTitulus($this->firma($this->inviatoPdf(), 'Il Direttore'));
        $this->cliente->xmlRecord = '<Response><repertorio cod="CONVENZ">99/2026</repertorio></Response>';

        $this->giro->giro();

        $this->assertSame('99/2026', $this->seguito->conclusi[0]['numeri']['repertorio']);
    }

    /** @return array<string, array{string}> */
    public static function filSbagliati(): array
    {
        return ['p7m' => ['p7m'], 'senza firma in più' => ['uguale'], 'riscritto' => ['riscritto'], 'due firme' => ['due'], 'firma non integra' => ['rotta']];
    }

    /** @dataProvider filSbagliati */
    public function testFileCheNonTornaRestaDaControllare(string $caso): void
    {
        $this->avvia();
        $inviato = $this->inviatoPdf();
        $this->conclusoInTitulus(match ($caso) {
            'p7m' => "\x30\x82\x01\x00 busta p7m",
            'uguale' => $inviato,
            'riscritto' => $this->firma(str_replace('/Catalog', '/Catalogo', $inviato), 'Il Direttore'),
            'due' => $this->firma($this->firma($inviato, 'Il Direttore'), 'Un altro'),
            'rotta' => $this->firma($inviato, 'Il Direttore', false),
        });

        $esito = $this->giro->giro();
        $this->giro->giro();

        $this->assertSame(1, $esito['da_controllare'], (string) $this->rigaIter()['iter_errore']);
        $this->assertSame([], $this->seguito->conclusi);
        $riga = $this->rigaIter();
        $this->assertSame('da_controllare', $riga['iter_stato']);
        $this->assertNotSame('', $riga['iter_errore']);
        $this->assertSame(1, $this->cliente->letture, 'una riga da controllare non si rilegge da sola');
        $this->assertCount(1, $this->mailer->inviate);
        $this->assertSame('da_controllare', $this->giro->situazione(self::TIPO, self::ID)['stato']);
        $this->assertCount(1, $this->giro->daControllare());

        // «Controlla adesso» rilegge, senza un secondo avviso
        $this->assertSame('da_controllare', $this->giro->controlla(self::TIPO, self::ID)['esito']);
        $this->assertCount(1, $this->mailer->inviate);
    }

    public function testLUfficioConfermaIlFileGiusto(): void
    {
        $this->avvia();
        $file = (string) tempnam(sys_get_temp_dir(), 'prova');
        try {
            file_put_contents($file, $this->firma($this->inviatoPdf(), 'Il Direttore'));
            $this->assertStringContainsString('non ha ancora dato il numero', (string) $this->giro->confermaAMano(self::TIPO, self::ID, $file, 3));
            $this->conclusoInTitulus('busta p7m');
            $this->giro->giro();

            $this->assertNull($this->giro->confermaAMano(self::TIPO, self::ID, $file, 3));
        } finally {
            unlink($file);
        }
        $this->assertCount(1, $this->seguito->conclusi);
        $this->assertSame('2026-UCALPRG-0000900', $this->seguito->conclusi[0]['numeri']['protocollo']);
        $this->assertSame('concluso', $this->rigaIter()['iter_stato']);
        $this->assertSame([], $this->giro->daControllare());
    }

    public function testRespintoChiamaIlSeguitoColMotivo(): void
    {
        $this->avvia();

        $this->assertNull($this->invio->respinto(self::TIPO, self::ID, 'Manca un allegato', 3));

        $this->assertSame([[self::ID, 'Manca un allegato']], $this->seguito->respinti);
        $this->assertSame(0, array_sum($this->giro->giro()));
        $this->assertSame([], $this->giro->daControllare());
    }

    public function testNumeroScrittoAManoChiudeLIter(): void
    {
        $this->avvia();

        $this->invio->aMano(self::TIPO, self::ID, '2026-UCALPRG-0000777', static fn (): array => ['errore' => null]);

        $this->assertNull($this->giro->situazione(self::TIPO, self::ID));
        $this->assertSame(0, array_sum($this->giro->giro()));
        $this->assertSame([], $this->seguito->conclusi);
    }

    public function testErroreContaITentativi(): void
    {
        $this->avvia();
        $this->cliente->erroreLettura = new RuntimeException('Servizio non disponibile.');

        $this->assertSame(1, $this->giro->giro()['errore']);
        $this->assertSame(1, $this->giro->giro()['errore']);

        $riga = $this->rigaIter();
        $this->assertSame([2, ''], [(int) $riga['iter_tentativi'], $riga['iter_stato']]);
        $this->assertStringContainsString('Servizio non disponibile.', $riga['iter_errore']);
    }

    public function testSeguitoNonRiuscitoSiRiprova(): void
    {
        $this->avvia();
        $this->conclusoInTitulus($this->firma($this->inviatoPdf(), 'Il Direttore'));
        $this->seguito->erroreConcluso = 'Archivio pieno.';
        $this->assertSame(1, $this->giro->giro()['errore']);
        $this->assertSame(['', 'Archivio pieno.'], [$this->rigaIter()['iter_stato'], $this->rigaIter()['iter_errore']]);

        $this->seguito->erroreConcluso = null;

        $this->assertSame(1, $this->giro->giro()['concluso']);
        $this->assertCount(2, $this->seguito->conclusi);
    }

    public function testRigaPrenotataDaUnAltroSiSaltaPoiTornaLibera(): void
    {
        $this->avvia();
        $this->db->esegui("UPDATE titulus_invii SET iter_stato = 'preso', iter_preso_il = NOW()");
        $this->assertSame(0, array_sum($this->giro->giro()));
        $this->assertSame(0, $this->cliente->letture);

        $this->db->esegui('UPDATE titulus_invii SET iter_preso_il = NOW() - INTERVAL 20 MINUTE');

        $this->assertSame(1, $this->giro->giro()['in_corso']);
    }

    public function testDopoTreGiorniEUnaCosaDaFare(): void
    {
        $this->avvia();
        $this->assertSame([], $this->giro->daControllare());

        $this->db->esegui('UPDATE titulus_invii SET creato_il = NOW() - INTERVAL 4 DAY');

        $da = $this->giro->daControllare();
        $this->assertCount(1, $da);
        $this->assertSame([self::TIPO, self::ID], [$da[0]['rif_tipo'], $da[0]['rif_id']]);
    }

    public function testUnTipoSenzaSeguitoSiIgnora(): void
    {
        $this->db->esegui("INSERT INTO titulus_invii (rif_tipo, rif_id, oggetto, azione, esito, nrecord, creato_il) VALUES ('altro_tipo', 1, 'Prova', 'iter', 'ok', '800', NOW() - INTERVAL 9 DAY)");
        $this->cliente->numProt = '2026-UCALPRG-0000800';

        $this->assertSame(0, array_sum($this->giro->giro()));
        $this->assertSame([], $this->giro->daControllare());
        $this->assertNull($this->giro->situazione('altro_tipo', 1));
        $this->assertSame('saltato', $this->giro->controlla('altro_tipo', 1)['esito']);
        $this->assertSame('', $this->giro->cron());
        $this->assertSame(0, $this->cliente->letture);
    }

    public function testIServiziSiCostruisconoDalContenitoreDelPortale(): void
    {
        $c = App::per(self::$conn);

        $this->assertInstanceOf(AvvioIter::class, $c->get(AvvioIter::class));
        $this->assertInstanceOf(GiroIter::class, $c->get(GiroIter::class));
    }

    public function testRiquadroControllaAdesso(): void
    {
        require_once RADICE_SITO . '/tests/Support/csrf_finto.php';
        require_once RADICE_SITO . '/inc/parziali/protocollo_stato.php';
        // il giro di prova al posto di quello del portale: da qui non si chiama mai il Titulus vero
        App::per(self::$conn)->istanza(GiroIter::class, $this->giro);
        $disegna = function (): string {
            ob_start();
            protocollo_iter_riquadro(self::$conn, self::TIPO, self::ID, 'prot_controlla', '7', ['dove' => 'scheda']);

            return (string) ob_get_clean();
        };
        $this->assertSame('', $disegna(), 'senza iter non c\'è niente');

        $this->avvia();
        $html = $disegna();
        $this->assertStringContainsString('data-protocollo-iter="in_corso"', $html);
        $this->assertStringContainsString('name="prot_controlla" value="7"', $html);
        $this->assertStringContainsString('name="dove" value="scheda"', $html);
        $this->assertStringContainsString('csrf_token', $html);
        $this->assertSame('info', protocollo_iter_azione(self::$conn, self::TIPO, self::ID)[1]);

        $this->conclusoInTitulus('busta p7m');
        $this->assertSame('warning', protocollo_iter_azione(self::$conn, self::TIPO, self::ID)[1]);
        $this->assertStringContainsString('Da controllare in Titulus.', $disegna());

        $this->conclusoInTitulus($this->firma($this->inviatoPdf(), 'Il Direttore'));
        $this->assertSame('success', protocollo_iter_azione(self::$conn, self::TIPO, self::ID)[1]);
        $this->assertSame('', $disegna());
    }

    // ---- aiuti -------------------------------------------------------------------------------------------------------------------------------------------

    private function richiesta(string $tipo = self::TIPO, bool $senzaIter = false, ?string $pdf = null): RichiestaProtocollo
    {
        return new RichiestaProtocollo('generale', 'Convenzione di prova con il Liceo Fermi', AllegatoTitulus::crea('documento.pdf', $pdf ?? $this->inviatoPdf()),
            esterno: ['nome' => 'Liceo Fermi'], rifTipo: $tipo, rifId: self::ID, senzaIter: $senzaIter);
    }

    private string $inviato = "%PDF-1.7\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n";

    private function inviatoPdf(): string
    {
        return $this->inviato;
    }

    private function avvia(?string $pdf = null): void
    {
        $this->inviato = $pdf ?? $this->inviato;
        $r = $this->avvio->avvia(self::TIPO, self::ID, $this->richiesta());
        $this->assertSame('in_approvazione', $r['esito'], $r['messaggio']);
    }

    private function conclusoInTitulus(string $file): void
    {
        $this->cliente->numProt = '2026-UCALPRG-0000900';
        $this->cliente->contenuto = $file;
    }

    /** @return array<string, mixed> */
    private function rigaIter(): array
    {
        return (array) $this->db->riga("SELECT * FROM titulus_invii WHERE azione = 'iter' AND esito = 'ok'");
    }

    private function righeRegistro(string $azione): int
    {
        return (int) $this->db->valore('SELECT COUNT(*) FROM log_attivita WHERE azione = ?', [$azione]);
    }

    /** Aggiunge in coda una firma PAdES vera (certificato di prova); con $integra = false la firma è fatta su altri byte. */
    private function firma(string $pdf, string $nome, bool $integra = true): string
    {
        $dir = sys_get_temp_dir() . '/iter_' . bin2hex(random_bytes(4));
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
            $prima = (int) strpos($pdf, '/Contents <', $inizio) + 10;   // posizione del «<»
            $dopo = $prima + $cifre + 2;
            $pdf = substr($pdf, 0, $inizio) . strtr(substr($pdf, $inizio), ['AAAAAAAAAA' => sprintf('%-10d', $prima), 'BBBBBBBBBB' => sprintf('%-10d', $dopo), 'CCCCCCCCCC' => sprintf('%-10d', strlen($pdf) - $dopo)]);
            file_put_contents("$dir/d", $integra ? substr($pdf, 0, $prima) . substr($pdf, $dopo) : 'altri byte');
            $this->assertTrue(openssl_cms_sign("$dir/d", "$dir/f", $certificato, $chiave, [], OPENSSL_CMS_BINARY | OPENSSL_CMS_DETACHED, OPENSSL_ENCODING_DER));
            $esa = bin2hex((string) file_get_contents("$dir/f"));

            return substr_replace($pdf, $esa, $prima + 1, strlen($esa));
        } finally {
            array_map('unlink', glob("$dir/*") ?: []);
            rmdir($dir);
        }
    }
}
