<?php

declare(strict_types=1);

namespace Tests\Unit\Assistenza;

use App\Assistenza\Push\ChiaviVapid;
use App\Assistenza\Push\CredenzialiFcm;
use App\Assistenza\Push\CurvaEc;
use App\Assistenza\Push\GettoneGoogle;
use App\Assistenza\Push\InvioFcm;
use App\Assistenza\Push\InvioPush;
use App\Assistenza\Push\ServizioPush;
use App\Core\Ambiente;
use App\Core\Config;
use PHPUnit\Framework\TestCase;
use Tests\Doppi\GoogleFinto;
use Tests\Doppi\OrologioFisso;

/** Le notifiche al telefono con Firebase: credenziali, gettone di Google (JWT RS256), messaggio, errori. */
final class InvioFcmTest extends TestCase
{
    private const RECAPITO = 'fcm:dQw4w9WgXcQ:APA91bH0123456789_abcdefghij-ABCDEFGHIJ';
    private const ORA = '2026-12-13 10:00:00';

    private string $cartella;
    private string $registro;
    private string $registroPrima;
    private GoogleFinto $google;
    private string $file;

    protected function setUp(): void
    {
        $this->cartella = str_replace('\\', '/', sys_get_temp_dir()) . '/fcm_prova_' . bin2hex(random_bytes(4));
        mkdir($this->cartella);
        $this->registro = $this->cartella . '/errori.log';
        $this->registroPrima = (string) ini_set('error_log', $this->registro);
        $this->google = new GoogleFinto();
        $this->file = $this->google->credenziali($this->cartella);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->registroPrima);
        foreach ((array) glob($this->cartella . '/*') as $f) {
            unlink((string) $f);
        }
        rmdir($this->cartella);
    }

    private function credenziali(?string $file = null, ?string $radice = null): CredenzialiFcm
    {
        return new CredenzialiFcm(new Config(['FCM_CREDENZIALI' => $file ?? $this->file]), $radice);
    }

    private function gettone(string $quando = self::ORA, ?CredenzialiFcm $c = null): GettoneGoogle
    {
        return new GettoneGoogle($c ?? $this->credenziali(), $this->google, new OrologioFisso($quando), $this->cartella);
    }

    private function fcm(?CredenzialiFcm $c = null): InvioFcm
    {
        $c ??= $this->credenziali();

        return new InvioFcm($c, $this->gettone(self::ORA, $c), $this->google);
    }

    private function registro(): string
    {
        return is_file($this->registro) ? (string) file_get_contents($this->registro) : '';
    }

    public function testSenzaCredenzialiFirebaseESpento(): void
    {
        $c = new CredenzialiFcm(new Config([]));
        self::assertFalse($c->disponibili());
        $r = $this->fcm($c)->invia(self::RECAPITO, '{}', 60, 'high', 'sos');

        self::assertFalse($r['ok']);
        self::assertFalse($r['scaduta']);
        self::assertTrue($r['nostro'] ?? false, 'il recapito del telefono non va toccato');
        self::assertSame([], $this->google->richieste);
        self::assertSame('', $this->registro(), 'non impostato non è un errore');
    }

    public function testFileSbagliatoODentroIlSitoNonSiUsa(): void
    {
        file_put_contents($this->cartella . '/rotto.json', '{"project_id":"x","client_email":"a@b","private_key":"SEGRETO-DA-NON-SCRIVERE"}');

        self::assertFalse($this->credenziali($this->cartella . '/non-ce.json')->disponibili());
        self::assertFalse($this->credenziali($this->cartella . '/rotto.json')->disponibili());
        self::assertFalse($this->credenziali($this->file, $this->cartella)->disponibili(), 'dentro la cartella del sito');
        self::assertStringContainsString('dentro la cartella del sito', $this->registro());
        self::assertStringNotContainsString('SEGRETO', $this->registro());
        self::assertStringNotContainsString('PRIVATE KEY', $this->registro());
    }

    public function testIlGettoneSiChiedeConUnJwtFirmato(): void
    {
        self::assertSame('gettone-1', $this->gettone()->gettone());

        $r = $this->google->richieste[0];
        self::assertSame('https://oauth2.googleapis.com/token', $r['url']);
        self::assertContains('Content-Type: application/x-www-form-urlencoded', $r['intestazioni']);
        parse_str($r['corpo'], $campi);
        self::assertSame('urn:ietf:params:oauth:grant-type:jwt-bearer', $campi['grant_type']);
        [$testa, $corpo, $firma] = explode('.', (string) $campi['assertion']);
        self::assertSame(['alg' => 'RS256', 'typ' => 'JWT'], json_decode(CurvaEc::b64uDecodifica($testa), true));
        $ora = (new \DateTimeImmutable(self::ORA))->getTimestamp();
        self::assertSame([
            'iss' => 'portale@mydibest-prova.iam.gserviceaccount.com', 'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
            'aud' => 'https://oauth2.googleapis.com/token', 'iat' => $ora, 'exp' => $ora + 3600,
        ], json_decode(CurvaEc::b64uDecodifica($corpo), true));
        self::assertSame(1, openssl_verify("$testa.$corpo", CurvaEc::b64uDecodifica($firma), $this->google->pubblica, OPENSSL_ALGO_SHA256));
    }

    public function testIlGettoneRestaPerCinquantaMinuti(): void
    {
        $primo = $this->gettone();
        self::assertSame('gettone-1', $primo->gettone());
        self::assertSame('gettone-1', $primo->gettone());
        self::assertSame('gettone-1', $this->gettone('2026-12-13 10:49:00')->gettone(), 'un altro processo lo legge dal file');
        self::assertSame(1, $this->google->gettoniChiesti());

        self::assertSame('gettone-2', $this->gettone('2026-12-13 10:51:00')->gettone(), 'scaduto: se ne chiede un altro');
        self::assertSame(2, $this->google->gettoniChiesti());
    }

    public function testGoogleRifiutaEAllUltimoNonSiInsiste(): void
    {
        $this->google->rispostaGettone = ['codice' => 400, 'corpo' => '{"error":"invalid_grant","error_description":"dettagli"}'];
        $g = $this->gettone();

        self::assertNull($g->gettone());
        self::assertNull($g->gettone());
        self::assertSame(1, $this->google->gettoniChiesti(), 'non si aspetta di nuovo per ogni destinatario');
        self::assertStringContainsString('HTTP 400 invalid_grant', $this->registro());
        self::assertStringNotContainsString('dettagli', $this->registro());
    }

    public function testIlMessaggioDiUnSos(): void
    {
        $json = (string) json_encode(['titolo' => 'SOS aula B4', 'corpo' => 'Il proiettore non va', 'url' => 'https://x.it/mydibest/sos.php?id=3', 'tag' => 'sos-3']);

        $r = $this->fcm()->invia(self::RECAPITO, $json, 900, 'high', 'sos');

        self::assertTrue($r['ok']);
        $m = $this->google->messaggi()[0];
        self::assertSame('https://fcm.googleapis.com/v1/projects/mydibest-prova/messages:send', $m['indirizzo']);
        self::assertSame('gettone-1', $m['gettone']);
        self::assertSame(substr(self::RECAPITO, 4), $m['token']);
        self::assertSame(['titolo' => 'SOS aula B4', 'testo' => 'Il proiettore non va', 'link' => 'https://x.it/mydibest/sos.php?id=3', 'tag' => 'sos-3', 'categoria' => 'sos'], $m['data']);
        self::assertSame(['priority' => 'HIGH', 'ttl' => '900s'], $m['android']);
        self::assertArrayNotHasKey('notification', $m, 'solo dati: la notifica la costruisce l\'app');
    }

    public function testUnAvvisoNormaleELAssistenza(): void
    {
        $fcm = $this->fcm();
        $fcm->invia(self::RECAPITO, '{"titolo":"Evento","corpo":"Novità","url":"https://x.it","tag":"e"}', 86400, 'normal', 'eventi');
        $fcm->invia(self::RECAPITO, '{"titolo":"Risposta"}', 3600, 'normal', 'assistenza');

        [$avviso, $assistenza] = $this->google->messaggi();
        self::assertSame(['priority' => 'NORMAL', 'ttl' => '86400s'], $avviso['android']);
        self::assertSame('eventi', $avviso['data']['categoria']);
        self::assertSame('HIGH', $assistenza['android']['priority']);
        self::assertSame(1, $this->google->gettoniChiesti());
    }

    public function testRecapitoSparitoOGuastoNostro(): void
    {
        $this->google->risposte = [
            GoogleFinto::errore(404, 'NOT_FOUND', 'UNREGISTERED'),
            GoogleFinto::errore(400, 'INVALID_ARGUMENT'),
            GoogleFinto::errore(403, 'PERMISSION_DENIED'),
            GoogleFinto::errore(403, 'PERMISSION_DENIED', 'SENDER_ID_MISMATCH'),
            ['codice' => 404, 'corpo' => '<html>Not Found</html>'],
            ['codice' => 0, 'corpo' => 'timeout'],
        ];
        $fcm = $this->fcm();
        $esiti = [];
        for ($i = 0; $i < 6; ++$i) {
            $r = $fcm->invia(self::RECAPITO, '{}', 60, 'normal', 'eventi');
            $esiti[] = [$r['ok'], $r['scaduta'], $r['nostro'] ?? false];
        }

        self::assertSame([
            [false, true, false],  // l'app è stata tolta
            [false, false, false], // si conta tra gli errori
            [false, false, true],  // API spenta o permessi: colpa del portale
            [false, false, false], // token di un altro progetto
            [false, false, false], // un 404 che non viene da Firebase non cancella niente
            [false, false, false],
        ], $esiti);
    }

    public function testGettoneRifiutatoSeNeChiedeUnoNuovo(): void
    {
        $this->google->risposte = [GoogleFinto::errore(401, 'UNAUTHENTICATED')];

        $r = $this->fcm()->invia(self::RECAPITO, '{}', 60, 'normal', 'eventi');

        self::assertTrue($r['ok']);
        self::assertSame(['gettone-1', 'gettone-2'], array_column($this->google->messaggi(), 'gettone'));
    }

    public function testInvioPushMandaIRecapitiDelTelefonoAFirebase(): void
    {
        $vapid = new ChiaviVapid(new Config([]), new OrologioFisso());
        $invio = new InvioPush($vapid, $this->google, new Ambiente(false), $this->fcm());
        $recapito = ['endpoint' => self::RECAPITO, 'p256dh' => '', 'auth' => ''];

        self::assertTrue($invio->fcmAttivo());
        self::assertTrue($invio->invia($recapito, '{"titolo":"Ciao"}', 60, 'normal', 'eventi')['ok']);
        self::assertCount(1, $this->google->messaggi());

        $prova = new InvioPush($vapid, $this->google, new Ambiente(true), $this->fcm());
        self::assertFalse($prova->invia($recapito, '{"titolo":"Ciao"}')['ok']);
        self::assertCount(1, $this->google->messaggi(), 'dalla copia di prova non parte nulla');
    }

    public function testLaFormaDelRecapito(): void
    {
        self::assertSame(['endpoint' => self::RECAPITO, 'p256dh' => '', 'auth' => ''], ServizioPush::sottoscrizioneValida(['endpoint' => self::RECAPITO]));
        foreach (['fcm:', 'fcm:corto', 'fcm:' . str_repeat('a', 901), 'fcm:' . str_repeat('a', 40) . '/../x', 'fcm:' . str_repeat('a', 20) . ' ' . str_repeat('a', 20), self::RECAPITO . "\n", 'FCM:' . str_repeat('a', 40)] as $no) {
            self::assertNull(ServizioPush::sottoscrizioneValida(['endpoint' => $no]), $no);
        }
    }
}
