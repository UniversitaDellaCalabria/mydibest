<?php

declare(strict_types=1);

namespace Tests\Integration\Portale;

use App\Assistenza\Push\ChiaviVapid;
use App\Assistenza\Push\ClienteHttp;
use App\Assistenza\Push\CurvaEc;
use App\Assistenza\Push\InvioPush;
use App\Assistenza\Push\ServizioPush;
use App\Assistenza\Push\SottoscrizioniRepository;
use App\Auth\UtenteRepository;
use App\Core\Ambiente;
use App\Core\App;
use App\Core\Config;
use App\Core\Sito;
use App\Email\DopoEmail;
use App\Email\InvioEmail;
use App\Email\ModelliEmail;
use App\Infrastructure\Mail\Mailer;
use App\Portale\NotificaDopoEmail;
use Tests\Doppi\MailerFinto;
use Tests\Doppi\OrologioFisso;
use Tests\Doppi\ServizioPushFinto;
use Tests\Integration\DatabaseDiProva;

// Windows (XAMPP): OpenSSL non trova openssl.cnf da solo e non crea le chiavi P-256. La variabile si legge all'avvio di PHP, per questo la classe
// gira in processi figli (che la ereditano), come RecapitiPushTest.
if (!getenv('OPENSSL_CONF') && DIRECTORY_SEPARATOR === '\\' && is_file('C:/xampp/php/extras/ssl/openssl.cnf')) {
    putenv('OPENSSL_CONF=C:/xampp/php/extras/ssl/openssl.cnf');
}

/**
 * N3, con MariaDB: un'email a una persona con account diventa anche una notifica (il punto unico dopo InvioEmail).
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class NotificaDopoEmailTest extends DatabaseDiProva
{
    private const DATI = ['nome' => 'Maria', 'evento' => 'Notte dei ricercatori'];

    private SottoscrizioniRepository $repo;
    private ServizioPush $push;
    private ServizioPushFinto $http;
    private MailerFinto $mailer;
    private InvioEmail $invio;
    /** @var array{endpoint: string, keys: array{p256dh: string, auth: string}} */
    private array $telefono;

    protected function tabelle(): array
    {
        return [
            'push_sottoscrizioni' => self::tabellaVera('push_sottoscrizioni'),
            'push_preferenze' => self::tabellaVera('push_preferenze'),
            // senza chiave unica sull'email: serve il caso di due account con lo stesso indirizzo
            'utenti' => 'CREATE TABLE utenti (id INT PRIMARY KEY, email VARCHAR(150), email_personalizzata TINYINT(1) NOT NULL DEFAULT 0, email_verificata_il DATETIME DEFAULT NULL)',
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->esegui("INSERT INTO utenti (id, email) VALUES (7, 'maria.verdi@unical.it'), (8, 'senza.telefono@unical.it')");
        $this->repo = new SottoscrizioniRepository($this->db);
        $this->http = new ServizioPushFinto();
        $this->push = $this->servizioPush($this->http);
        $this->mailer = new MailerFinto();
        $this->invio = $this->invio($this->mailer, $this->punto($this->push));
        $this->telefono = $this->http->dispositivo('telefono');
        self::assertNull($this->push->iscriviPersona(7, $this->telefono, 'Chrome'));
    }

    private function servizioPush(ClienteHttp $http): ServizioPush
    {
        $k = CurvaEc::genera();
        $orologio = new OrologioFisso('2026-12-12 10:00:00');
        $vapid = new ChiaviVapid(new Config(['PUSH_VAPID_PUBLIC' => CurvaEc::b64uCodifica($k['pubblica']), 'PUSH_VAPID_PRIVATE' => CurvaEc::b64uCodifica($k['privata'])]), $orologio);

        return new ServizioPush(new InvioPush($vapid, $http, new Ambiente(false)), $this->repo, $vapid, $orologio);
    }

    private function punto(ServizioPush $push): NotificaDopoEmail
    {
        return new NotificaDopoEmail($push, new UtenteRepository($this->db), new Sito(dirname(__DIR__, 3), 'https://portale.test/mydibest'));
    }

    private function invio(Mailer $mailer, DopoEmail $dopo): InvioEmail
    {
        return new InvioEmail($mailer, new ModelliEmail($this->db), $dopo);
    }

    private function approvata(string $a = 'maria.verdi@unical.it', string $link = 'https://portale.test/mydibest/ricevuta.php?c=1'): bool
    {
        return $this->invio->invia($a, 'evento_approvata', self::DATI + ['turno' => ''], $link);
    }

    public function testUnEmailAChiHaUnAccountArrivaAncheSulTelefono(): void
    {
        self::assertTrue($this->approvata('Maria.Verdi@unical.it'));

        $n = $this->http->notifiche();
        self::assertCount(1, $n);
        self::assertSame($this->mailer->inviate[0]['oggetto'], $n[0]['titolo']);
        self::assertSame('Novità su un tuo evento: tocca per aprire.', $n[0]['corpo']);
        self::assertSame('https://portale.test/mydibest/ricevuta.php?c=1', $n[0]['url']);
        self::assertSame('eventi-evento_approvata-' . substr(sha1('https://portale.test/mydibest/ricevuta.php?c=1'), 0, 8), $n[0]['tag']);
        self::assertSame(86400, $n[0]['ttl']);
        self::assertSame([5], $this->http->attese, 'il servizio push si aspetta al massimo 5 secondi');
    }

    public function testDueCoseDiverseSonoDueNotifiche(): void
    {
        self::assertTrue($this->approvata(link: 'https://portale.test/mydibest/ricevuta.php?c=1'));
        self::assertTrue($this->approvata(link: 'https://portale.test/mydibest/ricevuta.php?c=2'));
        self::assertTrue($this->approvata(link: 'https://portale.test/mydibest/ricevuta.php?c=1'));

        [$a, $b, $c] = array_column($this->http->notifiche(), 'tag');
        self::assertNotSame($a, $b);
        self::assertSame($a, $c, 'la stessa cosa di nuovo sostituisce la sua');
    }

    public function testSeLOggettoHaUnNomeSulTelefonoSiVedeLaCategoria(): void
    {
        self::assertTrue($this->invio->invia('maria.verdi@unical.it', 'pratica_nuova_ufficio', ['modulo' => 'Tirocinio', 'studente_cn' => 'Rossi Mario']));

        self::assertStringContainsString('Rossi Mario', $this->mailer->inviate[0]['oggetto']);
        [$n] = $this->http->notifiche();
        self::assertSame('MyDiBEST · Pratiche, convenzioni e firme', $n['titolo']);
        self::assertStringNotContainsString('Rossi', $n['titolo'] . $n['corpo']);
    }

    public function testSenzaLinkSiApreLAreaPersonale(): void
    {
        self::assertTrue($this->approvata(link: ''));
        self::assertTrue($this->invio->inviaHtml('maria.verdi@unical.it', 'evento_promemoria', ['{NOME}' => 'Maria']));

        $n = $this->http->notifiche();
        self::assertSame(['https://portale.test/mydibest/area_personale.php', 'https://portale.test/mydibest/area_personale.php'], array_column($n, 'url'));
        $area = substr(sha1('https://portale.test/mydibest/area_personale.php'), 0, 8);
        self::assertSame(["eventi-evento_approvata-$area", "eventi-evento_promemoria-$area"], array_column($n, 'tag'));
    }

    public function testSenzaAccountOSenzaDispositivoParteSoloLEmail(): void
    {
        self::assertTrue($this->approvata('sconosciuto@example.org'));
        self::assertTrue($this->approvata('senza.telefono@unical.it'));

        self::assertCount(2, $this->mailer->inviate);
        self::assertSame([], $this->http->notifiche());
    }

    public function testPiuAccountConLaStessaEmailNienteNotifica(): void
    {
        $this->db->esegui("INSERT INTO utenti (id, email) VALUES (9, 'maria.verdi@unical.it')");

        self::assertTrue($this->approvata());
        self::assertSame([], $this->http->notifiche());
    }

    public function testEmailScrittaAManoEMaiConfermataNienteNotifica(): void
    {
        $this->db->esegui('UPDATE utenti SET email_personalizzata = 1 WHERE id = 7');
        self::assertTrue($this->approvata());
        self::assertSame([], $this->http->notifiche());

        $this->db->esegui("UPDATE utenti SET email_verificata_il = '2026-12-01 09:00:00' WHERE id = 7");
        self::assertTrue($this->approvata());
        self::assertCount(1, $this->http->notifiche());
    }

    public function testCategoriaSpentaNienteNotificaLeAltreSi(): void
    {
        $this->db->esegui("INSERT INTO push_preferenze (utente_id, categoria, attiva) VALUES (7, 'eventi', 0), (7, 'sos', 0), (8, 'pratiche', 0), (7, 'pubblicazioni', 1)");

        self::assertTrue($this->approvata());
        self::assertSame([], $this->http->notifiche());

        self::assertTrue($this->invio->invia('maria.verdi@unical.it', 'fsl_attiva', []));
        self::assertTrue($this->invio->invia('maria.verdi@unical.it', 'pubblicazioni_approvata', []));
        // SOS non si spegne: nemmeno con una riga nelle preferenze
        self::assertTrue($this->invio->invia('maria.verdi@unical.it', 'sos_chiusa', []));
        self::assertSame(['pratiche-fsl_attiva', 'pubblicazioni-pubblicazioni_approvata', 'sos-sos_chiusa'],
            array_map(static fn (string $t): string => substr($t, 0, -9), array_column($this->http->notifiche(), 'tag')));
    }

    public function testModelliEsclusiEQuelliCheAvvisanoDaSe(): void
    {
        foreach (['profilo_codice_email', 'profilo_email_cambiata', 'avvisi_conferma_iscrizione', 'sos_nuova', 'assistenza_utente_risposta'] as $chiave) {
            self::assertTrue($this->invio->invia('maria.verdi@unical.it', $chiave, []), $chiave);
        }

        self::assertCount(5, $this->mailer->inviate);
        self::assertSame([], $this->http->notifiche());
    }

    public function testEmailNonPartitaNienteNotifica(): void
    {
        $rotto = new class implements Mailer {
            public function invia(string $a, string $oggetto, string $corpoHtml, ?string $colore = null, array $allegati = []): bool
            {
                return false;
            }

            public function ultimoErrore(): string
            {
                return 'server giù';
            }
        };
        $invio = $this->invio($rotto, $this->punto($this->push));

        self::assertFalse($invio->invia('maria.verdi@unical.it', 'evento_approvata', self::DATI));
        self::assertFalse($invio->inviaHtml('maria.verdi@unical.it', 'evento_promemoria', []));
        self::assertSame([], $this->http->notifiche());
    }

    public function testSeLaNotificaSiRompeLEmailRisultaInviata(): void
    {
        $guasto = new class implements ClienteHttp {
            public int $chiamate = 0;

            public function post(string $url, array $intestazioni, string $corpo, int $secondi = 10): array
            {
                $this->chiamate++;
                throw new \RuntimeException('servizio push irraggiungibile');
            }
        };
        // il servizio push irraggiungibile lo assorbe InvioPush
        $invio = $this->invio($this->mailer, $this->punto($this->servizioPush($guasto)));
        self::assertTrue($invio->invia('maria.verdi@unical.it', 'evento_approvata', self::DATI));
        self::assertSame(1, $guasto->chiamate);

        // tutto il resto (database, codice) si ferma in InvioEmail e resta scritto nel log
        $rotto = new class implements DopoEmail {
            public function dopo(string $a, string $chiave, string $oggetto, string $link): void
            {
                throw new \Error('punto unico rotto');
            }
        };
        $registro = ini_set('error_log', $file = (string) tempnam(sys_get_temp_dir(), 'log'));
        try {
            $invio = $this->invio($this->mailer, $rotto);
            self::assertTrue($invio->invia('maria.verdi@unical.it', 'evento_approvata', self::DATI));
            self::assertTrue($invio->inviaHtml('maria.verdi@unical.it', 'evento_promemoria', []));
            self::assertStringContainsString('punto unico rotto', (string) file_get_contents($file));
        } finally {
            ini_set('error_log', (string) $registro);
            unlink($file);
        }
    }

    public function testNelPortaleIlContenitoreCollegaIlPuntoUnico(): void
    {
        $c = App::per(self::$conn);
        self::assertInstanceOf(NotificaDopoEmail::class, $c->get(DopoEmail::class));
        $dopo = new \ReflectionProperty(InvioEmail::class, 'dopo');
        $dopo->setAccessible(true);
        self::assertSame($c->get(DopoEmail::class), $dopo->getValue($c->get(InvioEmail::class)));
    }

    public function testIlPromemoriaDaFareHaIlSuoSegnoDelGiorno(): void
    {
        self::assertTrue($this->approvata());
        self::assertFalse($this->push->promemoriaFattoOggi(7), 'una notifica da un\'email non conta come promemoria del giorno');

        $this->push->segnaPromemoria(7);
        self::assertTrue($this->push->promemoriaFattoOggi(7));
        self::assertFalse($this->push->promemoriaFattoOggi(8));
    }
}
