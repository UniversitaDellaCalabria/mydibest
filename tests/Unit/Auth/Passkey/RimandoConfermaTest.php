<?php

declare(strict_types=1);

namespace Tests\Unit\Auth\Passkey;

use App\Auth\Passkey\Gettone;
use App\Auth\Passkey\RimandoConferma;
use App\Auth\Passkey\TelefoniCollegati;
use App\Auth\Passkey\WebAuthn;
use PHPUnit\Framework\TestCase;

/** Quando si va a «Conferma che sei tu» (regola pura), più due piccole regole: origine del sito e nome del telefono. */
final class RimandoConfermaTest extends TestCase
{
    private const COOKIE = 'portale_ricorda';

    /** @return array<string, string> */
    private static function server(string $script = '/mydibest/area_personale.php', string $uri = '/mydibest/area_personale.php'): array
    {
        return ['SCRIPT_NAME' => $script, 'REQUEST_URI' => $uri, 'HTTP_SEC_FETCH_MODE' => 'navigate', 'HTTP_SEC_FETCH_DEST' => 'document'];
    }

    public function testConIlGettoneESenzaSessioneSiVaAllaConfermaConLaPaginaVoluta(): void
    {
        $u = RimandoConferma::indirizzo(self::server(uri: '/mydibest/sos.php?id=4&x=a b'), [self::COOKIE => Gettone::nuovo()], [], self::COOKIE);

        self::assertSame('/mydibest/conferma_identita.php?torna=' . rawurlencode('/mydibest/sos.php?id=4&x=a b'), $u);
    }

    public function testAncheUnaPaginaPassataDalServiceWorkerSiRimanda(): void
    {
        $server = ['HTTP_SEC_FETCH_DEST' => 'empty'] + self::server();

        self::assertNotNull(RimandoConferma::indirizzo($server, [self::COOKIE => Gettone::nuovo()], [], self::COOKIE));
    }

    public function testDalPannelloSiRisaleAllaRadiceDelPortale(): void
    {
        $u = RimandoConferma::indirizzo(self::server('/mydibest/admin/eventi.php', '/mydibest/admin/eventi.php'), [self::COOKIE => Gettone::nuovo()], [], self::COOKIE);

        self::assertStringStartsWith('/mydibest/conferma_identita.php?torna=', (string) $u);
    }

    public function testNonSiVaNegliAltriCasi(): void
    {
        $c = [self::COOKIE => Gettone::nuovo()];
        $vai = static fn (array $server, array $cookie, array $sessione): ?string => RimandoConferma::indirizzo($server, $cookie, $sessione, self::COOKIE);

        self::assertNull($vai(self::server(), [], []), 'nessun gettone');
        self::assertNull($vai(self::server(), [self::COOKIE => 'abc'], []), 'gettone senza la forma');
        self::assertNull($vai(self::server(), $c + [self::COOKIE . '_dopo' => '1'], []), 'conferma chiusa da poco');
        self::assertNull($vai(self::server(), $c, ['utente_id' => 3]), 'già entrato');
        self::assertNull($vai(self::server(), $c, ['simula' => ['fino' => 1]]), 'in visione');
        foreach (['conferma_identita.php', 'saml_login.php', 'esci.php', 'logout-success.php'] as $pagina) {
            self::assertNull($vai(self::server('/mydibest/' . $pagina), $c, []), $pagina);
        }
        self::assertNull($vai(['HTTP_SEC_FETCH_MODE' => 'cors'] + self::server(), $c, []), 'una fetch');
        self::assertNull($vai(['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'] + self::server(), $c, []), 'AJAX');
        self::assertNull($vai(['HTTP_SEC_FETCH_DEST' => 'iframe'] + self::server(), $c, []), 'un riquadro');
        self::assertNull($vai([], $c, []), 'riga di comando');
    }

    public function testOrigineEHostDalIndirizzoDelPortale(): void
    {
        $a = static fn (string $url): array => [WebAuthn::daIndirizzo($url)->origine(), WebAuthn::daIndirizzo($url)->rpId()];

        self::assertSame(['https://dibest2.unical.it', 'dibest2.unical.it'], $a('https://dibest2.unical.it/mydibest'));
        self::assertSame(['https://dibest2.unical.it', 'dibest2.unical.it'], $a('https://DIBEST2.unical.it:443/mydibest'));
        self::assertSame(['http://localhost:8099', 'localhost'], $a('http://localhost:8099/mydibest'));
        self::assertSame(['https://dibest2.unical.it:8443', 'dibest2.unical.it'], $a('https://dibest2.unical.it:8443'));
    }

    public function testIlNomeDelTelefono(): void
    {
        self::assertSame('SM-F916B', TelefoniCollegati::modello('Mozilla/5.0 (Linux; Android 14; SM-F916B Build/UP1A) Chrome/130'));
        self::assertSame('Telefono o tablet Android', TelefoniCollegati::modello('Mozilla/5.0 (Linux; Android 10; K) Chrome/130'), 'Chrome nasconde il modello');
        self::assertSame('Pixel 8', TelefoniCollegati::modello('[Pixel 8] Mozilla/5.0 (Linux; Android 10; K) Chrome/130'), 'detto dal telefono');
        self::assertSame('iPhone', TelefoniCollegati::modello('Mozilla/5.0 (iPhone; CPU iPhone OS 17_0)'));
        self::assertSame('Computer Windows', TelefoniCollegati::modello('Mozilla/5.0 (Windows NT 10.0; Win64; x64)'));
        self::assertSame('Dispositivo', TelefoniCollegati::modello(''));
    }
}
