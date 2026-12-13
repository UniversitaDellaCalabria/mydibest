<?php

declare(strict_types=1);

namespace Tests\Integration\Assistenza;

use App\Assistenza\Push\ChiaviVapid;
use App\Assistenza\Push\CredenzialiFcm;
use App\Assistenza\Push\CurvaEc;
use App\Assistenza\Push\GettoneGoogle;
use App\Assistenza\Push\InvioFcm;
use App\Assistenza\Push\InvioPush;
use App\Assistenza\Push\ServizioPush;
use App\Assistenza\Push\SottoscrizioniRepository;
use App\Core\Ambiente;
use App\Core\Config;
use Tests\Doppi\GoogleFinto;
use Tests\Doppi\OrologioFisso;
use Tests\Doppi\ServizioPushFinto;
use Tests\Integration\DatabaseDiProva;

// Windows (XAMPP): OpenSSL non trova openssl.cnf da solo e non crea le chiavi P-256 (vedi RecapitiPushTest)
if (!getenv('OPENSSL_CONF') && DIRECTORY_SEPARATOR === '\\' && is_file('C:/xampp/php/extras/ssl/openssl.cnf')) {
    putenv('OPENSSL_CONF=C:/xampp/php/extras/ssl/openssl.cnf');
}

/**
 * Il telefono con l'app («fcm:<token>») accanto ai browser, con MariaDB: stessa tabella, stesse categorie, recapito sparito cancellato.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class RecapitiFcmTest extends DatabaseDiProva
{
    private const TELEFONO = 'fcm:dQw4w9WgXcQ:APA91bH0123456789_abcdefghij-ABCDEFGHIJ';

    private SottoscrizioniRepository $repo;
    private ServizioPushFinto $browser;
    private GoogleFinto $google;
    private string $cartella;

    protected function tabelle(): array
    {
        return ['push_sottoscrizioni' => self::tabellaVera('push_sottoscrizioni'), 'push_preferenze' => self::tabellaVera('push_preferenze')];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo = new SottoscrizioniRepository($this->db);
        $this->browser = new ServizioPushFinto();
        $this->google = new GoogleFinto($this->browser);
        $this->cartella = str_replace('\\', '/', sys_get_temp_dir()) . '/fcm_prova_' . bin2hex(random_bytes(4));
        mkdir($this->cartella);
        $this->google->credenziali($this->cartella);
    }

    protected function tearDown(): void
    {
        foreach ((array) glob($this->cartella . '/*') as $f) {
            unlink((string) $f);
        }
        rmdir($this->cartella);
        parent::tearDown();
    }

    private function servizio(bool $conFirebase = true): ServizioPush
    {
        $orologio = new OrologioFisso('2026-12-13 10:00:00');
        $k = CurvaEc::genera();
        $vapid = new ChiaviVapid(new Config(['PUSH_VAPID_PUBLIC' => CurvaEc::b64uCodifica($k['pubblica']), 'PUSH_VAPID_PRIVATE' => CurvaEc::b64uCodifica($k['privata'])]), $orologio);
        $credenziali = new CredenzialiFcm(new Config($conFirebase ? ['FCM_CREDENZIALI' => $this->cartella . '/account-servizio.json'] : []));
        $fcm = new InvioFcm($credenziali, new GettoneGoogle($credenziali, $this->google, $orologio, $this->cartella), $this->google);

        return new ServizioPush(new InvioPush($vapid, $this->google, new Ambiente(false), $fcm), $this->repo, $vapid, $orologio);
    }

    /** @return list<array<string, string|null>> */
    private function righe(): array
    {
        return $this->db->righe('SELECT ruolo, utente_id, endpoint, p256dh, auth, errori, ultimo_invio_il FROM push_sottoscrizioni ORDER BY id');
    }

    public function testIlTelefonoSiIscriveSenzaChiaviERiceveConIlBrowser(): void
    {
        $push = $this->servizio();
        self::assertNull($push->iscriviPersona(7, ['endpoint' => self::TELEFONO], 'MyDiBESTApp/2.0 (Android)'));
        self::assertNull($push->iscriviPersona(7, $this->browser->dispositivo('pc'), 'Firefox'));
        self::assertSame(['', ''], [$this->righe()[0]['p256dh'], $this->righe()[0]['auth']]);
        self::assertTrue($push->iscrittoPersona(self::TELEFONO, 7));

        self::assertSame(2, $push->avvisaPersona(7, 'SOS aula B4', 'Serve aiuto', 'https://x.it/sos', 'sos-3', 'high', 900, 'sos'));

        $m = $this->google->messaggi()[0];
        self::assertSame(substr(self::TELEFONO, 4), $m['token']);
        self::assertSame('sos', $m['data']['categoria']);
        self::assertSame('Serve aiuto', $m['data']['testo']);
        self::assertSame(['priority' => 'HIGH', 'ttl' => '900s'], $m['android']);
        self::assertSame('SOS aula B4', $this->browser->notifiche()[0]['titolo'], 'il browser riceve come sempre');
        self::assertArrayNotHasKey('categoria', $this->browser->notifiche()[0]);
    }

    public function testLaCategoriaSpentaValeAncheSulTelefono(): void
    {
        $push = $this->servizio();
        $push->iscriviPersona(7, ['endpoint' => self::TELEFONO], 'app');
        self::assertNull($push->scegliCategoria(7, 'eventi', false));

        self::assertSame(0, $push->avvisaPersona(7, 'Evento', 'Novità', 'https://x.it', categoria: 'eventi'));
        self::assertSame([], $this->google->messaggi());
    }

    public function testLAppToltaSiCancella(): void
    {
        $push = $this->servizio();
        $push->iscriviPersona(7, ['endpoint' => self::TELEFONO], 'app');
        $push->iscriviOperatore(7, ['endpoint' => self::TELEFONO], 'app');
        $this->google->risposte = [GoogleFinto::errore(404, 'NOT_FOUND', 'UNREGISTERED')];

        self::assertSame(0, $push->avvisaPersona(7, 'Ciao', 'x', 'https://x.it'));
        self::assertSame([], $this->righe(), 'via con tutti i suoi ruoli');
    }

    public function testSenzaFirebaseNonSiIscriveEIlRecapitoGiaSalvatoResta(): void
    {
        self::assertSame('Le notifiche sul telefono non sono ancora attive sul server.', $this->servizio(false)->iscriviPersona(7, ['endpoint' => self::TELEFONO], 'app'));
        self::assertSame([], $this->righe());

        $this->servizio()->iscriviPersona(7, ['endpoint' => self::TELEFONO], 'app');
        $spento = $this->servizio(false);
        $spento->iscriviPersona(7, $this->browser->dispositivo('pc'), 'Firefox');
        for ($i = 0; $i < SottoscrizioniRepository::MAX_ERRORI + 1; ++$i) {
            self::assertSame(1, $spento->avvisaPersona(7, 'Ciao', 'x', 'https://x.it'), 'il browser va come prima');
        }

        self::assertSame(self::TELEFONO, $this->righe()[0]['endpoint']);
        self::assertSame('0', (string) $this->righe()[0]['errori']);
        self::assertSame([], $this->google->richieste);
    }

    public function testIlTokenCambiatoSpostaLeIscrizioniSoloDiChiLoChiede(): void
    {
        $nuovo = 'fcm:' . str_repeat('n', 140);
        $push = $this->servizio();
        $push->iscriviPersona(7, ['endpoint' => self::TELEFONO], 'app');
        $push->iscriviOperatore(7, ['endpoint' => self::TELEFONO], 'app');
        $push->iscriviOperatore(7, ['endpoint' => $nuovo], 'app'); // il ruolo «operatore» è già sul token nuovo

        $push->rinnova(8, self::TELEFONO, 'fcm:' . str_repeat('x', 140));
        $push->rinnova(7, self::TELEFONO, 'https://altro.example.org/12345678');
        self::assertCount(3, $this->righe(), 'un altro utente o un recapito che non è del telefono non cambiano niente');

        $push->rinnova(7, self::TELEFONO, $nuovo);
        $dopo = array_map(static fn (array $r): string => $r['ruolo'] . ' ' . $r['endpoint'], $this->righe());
        sort($dopo);
        self::assertSame(["operatore $nuovo", "persona $nuovo"], $dopo);
        self::assertTrue($push->iscrittoPersona($nuovo, 7));
    }

    public function testIscrittoConLAppPerdeSoloIlSuoWebPushDiAndroidPerQuelRuolo(): void
    {
        $chrome = 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Mobile Safari/537.36';
        $tablet = 'Mozilla/5.0 (Linux; Android 13; SM-X700) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36';
        $pc = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36';
        $iphone = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1';
        $app = 'Mozilla/5.0 (Linux; Android 17; wv) AppleWebKit/537.36 MyDiBESTApp/2.0 (Android)';
        $push = $this->servizio();
        foreach (['twa' => $chrome, 'tablet' => $tablet, 'pc' => $pc, 'iphone' => $iphone] as $nome => $agente) {
            $push->iscriviPersona(7, $this->browser->dispositivo($nome), $agente);
        }
        $push->iscriviOperatore(7, $this->browser->dispositivo('twa'), $chrome);
        $push->iscriviPersona(8, $this->browser->dispositivo('collega'), $chrome);
        $restano = function (): array {
            $r = array_map(
                static fn (array $r): string => $r['utente_id'] . ' ' . $r['ruolo'] . ' ' . (str_starts_with($r['endpoint'], 'fcm:') ? 'app' : (str_contains($r['agente'], 'Android') ? 'android' : 'altro')),
                $this->db->righe('SELECT utente_id, ruolo, endpoint, agente FROM push_sottoscrizioni')
            );
            sort($r);

            return $r;
        };

        self::assertNull($push->iscriviPersona(7, ['endpoint' => self::TELEFONO], $app));
        self::assertSame(['7 operatore android', '7 persona altro', '7 persona altro', '7 persona app', '8 persona android'], $restano(), 'computer, iPhone, altro ruolo e altre persone restano');

        self::assertNull($push->iscriviOperatore(7, ['endpoint' => self::TELEFONO], $app));
        self::assertSame(['7 operatore app', '7 persona altro', '7 persona altro', '7 persona app', '8 persona android'], $restano());

        $push->iscriviPersona(7, $this->browser->dispositivo('twa'), $chrome); // di nuovo «Attiva» in Chrome: resta finché non ripassa dall'app
        self::assertContains('7 persona android', $restano());
        $push->rinnova(7, self::TELEFONO, 'fcm:' . str_repeat('n', 140));
        self::assertSame(['7 operatore app', '7 persona altro', '7 persona altro', '7 persona app', '8 persona android'], $restano());
    }

    public function testLeScelteDellOperatorePassanoDalBrowserDelTelefonoAllApp(): void
    {
        $chrome = 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Mobile Safari/537.36';
        $push = $this->servizio();
        $push->iscriviOperatore(7, $this->browser->dispositivo('twa'), $chrome);
        $push->preferenze(7, 60, true);
        $push->iscriviOperatore(7, $this->browser->dispositivo('tablet'), $chrome); // aggiunto dopo, senza scelte: non cancella quelle dell'altro
        $scelte = ['silenzia_fino' => '2026-12-13 11:00:00', 'solo_mie' => true];

        self::assertNull($push->iscriviOperatore(7, ['endpoint' => self::TELEFONO], 'app'));

        self::assertCount(1, $this->righe());
        self::assertSame($scelte, $push->leggiPreferenze(7));

        // l'iscrizione dell'app ha già le sue: un browser Android con scelte diverse non le sovrascrive
        $push->iscriviOperatore(7, $this->browser->dispositivo('twa'), $chrome);
        $this->db->esegui("UPDATE push_sottoscrizioni SET silenzia_fino = '2026-12-14 09:00:00', solo_mie = 0 WHERE endpoint NOT LIKE 'fcm:%'");
        $push->iscriviOperatore(7, ['endpoint' => self::TELEFONO], 'app');

        self::assertCount(1, $this->righe());
        self::assertSame($scelte, $push->leggiPreferenze(7));
    }

    public function testUnTelefonoCheNonRispondeSiContaComeIBrowser(): void
    {
        $push = $this->servizio();
        $push->iscriviPersona(7, ['endpoint' => self::TELEFONO], 'app');
        $this->google->risposte = [GoogleFinto::errore(400, 'INVALID_ARGUMENT')];

        $push->avvisaPersona(7, 'Ciao', 'x', 'https://x.it');

        self::assertSame('1', (string) $this->righe()[0]['errori']);
    }
}
