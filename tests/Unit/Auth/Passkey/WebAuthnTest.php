<?php

declare(strict_types=1);

namespace Tests\Unit\Auth\Passkey;

use App\Assistenza\Push\CurvaEc;
use App\Auth\Passkey\PasskeyNonValida;
use App\Auth\Passkey\Sfida;
use App\Auth\Passkey\WebAuthn;
use PHPUnit\Framework\TestCase;
use Tests\Doppi\AuthSessioneInMemoria;
use Tests\Doppi\OrologioFisso;
use Tests\Doppi\TelefonoFinto;

/** Vettori veri: il telefono finto genera una coppia P-256, costruisce i byte a mano e firma; si controlla che passino e che ogni storpiatura fallisca. */
final class WebAuthnTest extends TestCase
{
    private const SFIDA = 'c2ZpZGEtZGktcHJvdmEtZGktMzItYnl0ZS1hbG1lbm8';

    private function server(): WebAuthn
    {
        return new WebAuthn('https://dibest2.unical.it', 'dibest2.unical.it');
    }

    /** @param array<string, mixed> $o */
    private function registra(TelefonoFinto $t, array $o = [], string $sfida = self::SFIDA): array
    {
        $r = $t->registra(self::SFIDA, $o);

        return $this->server()->registrazione(CurvaEc::b64uDecodifica($r['clientDataJSON']), CurvaEc::b64uDecodifica($r['attestationObject']), $sfida);
    }

    /** @param array<string, mixed> $o */
    private function firma(TelefonoFinto $t, array $o = [], string $sfida = self::SFIDA, int $salvato = 0, ?string $chiave = null): int
    {
        $r = $t->firma(self::SFIDA, $o);

        return $this->server()->asserzione(
            CurvaEc::b64uDecodifica($r['clientDataJSON']),
            CurvaEc::b64uDecodifica($r['authenticatorData']),
            CurvaEc::b64uDecodifica($r['signature']),
            $sfida,
            $chiave ?? $t->chiaveB64(),
            $salvato,
        );
    }

    private static function fallisce(callable $fn, string $messaggio): void
    {
        try {
            $fn();
        } catch (PasskeyNonValida $e) {
            self::assertStringContainsString($messaggio, $e->getMessage());

            return;
        }
        self::fail('Doveva rifiutare: ' . $messaggio);
    }

    /** Impronta e origine vere dell'app di prova, come lette dal clientDataJSON della WebView sul telefono (13/12/2026). */
    private const IMPRONTA = '0B:B1:1F:26:14:08:1D:C9:EE:7D:6E:EB:5E:3E:BC:D6:00:73:33:92:C7:D4:07:EF:D7:1B:74:BA:E4:8F:EA:48';
    private const ORIGINE_APP = 'android:apk-key-hash:C7EfJhQIHcnufW7rXj681gBzM5LH1Afv1xt0uuSP6kg';

    public function testLOrigineDellAppSiCalcolaDallImprontaDelCertificato(): void
    {
        self::assertSame([self::ORIGINE_APP], WebAuthn::originiDaImpronte(self::IMPRONTA));
        self::assertSame([self::ORIGINE_APP, self::ORIGINE_APP], WebAuthn::originiDaImpronte(' ' . strtolower(self::IMPRONTA) . ' , ' . str_replace(':', '', self::IMPRONTA)));
        self::assertSame([], WebAuthn::originiDaImpronte(''));
        self::assertSame([], WebAuthn::originiDaImpronte('0B:B1,non-una-impronta,' . str_repeat('zz', 32)));
    }

    public function testConLImprontaNelEnvPassaLaPasskeyFattaDallApp(): void
    {
        $server = WebAuthn::daIndirizzo('https://dibest2.unical.it/mydibest', self::IMPRONTA);
        $t = new TelefonoFinto();
        $r = $t->registra(self::SFIDA, ['origine' => self::ORIGINE_APP]);

        $esito = $server->registrazione(CurvaEc::b64uDecodifica($r['clientDataJSON']), CurvaEc::b64uDecodifica($r['attestationObject']), self::SFIDA);
        self::assertSame($t->chiaveB64(), $esito['chiave']);

        foreach (['https://dibest2.unical.it', self::ORIGINE_APP] as $origine) {
            $f = $t->firma(self::SFIDA, ['origine' => $origine]);
            self::assertSame(0, $server->asserzione(
                CurvaEc::b64uDecodifica($f['clientDataJSON']),
                CurvaEc::b64uDecodifica($f['authenticatorData']),
                CurvaEc::b64uDecodifica($f['signature']),
                self::SFIDA,
                $t->chiaveB64(),
                0,
            ), 'dal browser e dall\'app');
        }
    }

    public function testUnAltraAppONessunaImprontaNonPassano(): void
    {
        $t = new TelefonoFinto();
        $altra = 'android:apk-key-hash:' . CurvaEc::b64uCodifica(hash('sha256', 'un altro certificato', true));

        self::fallisce(fn () => $this->registra($t, ['origine' => self::ORIGINE_APP]), 'Origine sbagliata'); // senza impronta nel .env
        $server = WebAuthn::daIndirizzo('https://dibest2.unical.it/mydibest', self::IMPRONTA);
        foreach ([$altra, 'https://altro.example.org', 'android:apk-key-hash:'] as $origine) {
            $r = $t->registra(self::SFIDA, ['origine' => $origine]);
            self::fallisce(fn () => $server->registrazione(CurvaEc::b64uDecodifica($r['clientDataJSON']), CurvaEc::b64uDecodifica($r['attestationObject']), self::SFIDA), 'Origine sbagliata');
        }
    }

    public function testLaRegistrazioneDaIdentificativoEChiavePubblica(): void
    {
        $t = new TelefonoFinto();

        $esito = $this->registra($t);

        self::assertSame(['credenziale' => $t->credenzialeB64(), 'chiave' => $t->chiaveB64(), 'contatore' => 0], $esito);
    }

    public function testLaRegistrazioneRifiutaOgniStorpiatura(): void
    {
        $t = new TelefonoFinto();

        self::fallisce(fn () => $this->registra($t, ['tipo' => 'webauthn.get']), 'Tipo di operazione');
        self::fallisce(fn () => $this->registra($t, [], 'un-altra-sfida'), 'Sfida diversa');
        self::fallisce(fn () => $this->registra($t, [], ''), 'Sfida diversa');
        self::fallisce(fn () => $this->registra($t, ['origine' => 'https://dibest2.unical.it.esempio.org']), 'Origine sbagliata');
        self::fallisce(fn () => $this->registra($t, ['origine' => 'http://dibest2.unical.it']), 'Origine sbagliata');
        self::fallisce(fn () => $this->registra($t, ['crossOrigin' => true]), 'altro sito');
        self::fallisce(fn () => $this->registra($t, ['rpId' => 'esempio.org']), 'rpIdHash');
        self::fallisce(fn () => $this->registra($t, ['flag' => TelefonoFinto::PRESENTE | TelefonoFinto::CON_CREDENZIALE]), 'flag UV');
        self::fallisce(fn () => $this->registra($t, ['flag' => TelefonoFinto::VERIFICATA | TelefonoFinto::CON_CREDENZIALE]), 'flag UP');
        self::fallisce(fn () => $this->registra($t, ['flag' => TelefonoFinto::PRESENTE | TelefonoFinto::VERIFICATA]), 'flag AT');
        self::fallisce(fn () => $this->registra($t, ['credenziale' => str_repeat('a', 513)]), 'Identificativo');
    }

    public function testSoloChiaviEs256CheStannoSullaCurva(): void
    {
        $t = new TelefonoFinto();
        $b = ['bytes' => str_repeat("\x01", 32)];

        self::fallisce(fn () => $this->registra($t, ['cose' => [1 => 3, 3 => -257, -1 => 1, -2 => $b, -3 => $b]]), 'ES256');
        self::fallisce(fn () => $this->registra($t, ['cose' => [1 => 2, 3 => -35, -1 => 2, -2 => $b, -3 => $b]]), 'ES256');
        self::fallisce(fn () => $this->registra($t, ['cose' => [1 => 2, 3 => -7, -1 => 1, -2 => ['bytes' => 'corta'], -3 => $b]]), 'Coordinate');
        self::fallisce(fn () => $this->registra($t, ['cose' => [1 => 2, 3 => -7, -1 => 1, -2 => $b, -3 => $b]]), 'curva');
    }

    public function testUnAttestazioneRottaSiRifiuta(): void
    {
        $t = new TelefonoFinto();
        $r = $t->registra(self::SFIDA);
        $cliente = CurvaEc::b64uDecodifica($r['clientDataJSON']);
        $intera = CurvaEc::b64uDecodifica($r['attestationObject']);

        self::fallisce(fn () => $this->server()->registrazione($cliente, substr($intera, 0, -10), self::SFIDA), 'CBOR');
        self::fallisce(fn () => $this->server()->registrazione($cliente, TelefonoFinto::cbor(['fmt' => 'none']), self::SFIDA), 'authData');
        self::fallisce(fn () => $this->server()->registrazione('{', $intera, self::SFIDA), 'clientDataJSON');
    }

    public function testUnaFirmaVeraPassa(): void
    {
        self::assertSame(0, $this->firma(new TelefonoFinto()));
    }

    public function testLaFirmaRifiutaOgniStorpiatura(): void
    {
        $t = new TelefonoFinto();

        self::fallisce(fn () => $this->firma($t, ['tipo' => 'webauthn.create']), 'Tipo di operazione');
        self::fallisce(fn () => $this->firma($t, [], 'un-altra-sfida'), 'Sfida diversa');
        self::fallisce(fn () => $this->firma($t, ['origine' => 'https://esempio.org']), 'Origine sbagliata');
        self::fallisce(fn () => $this->firma($t, ['rpId' => 'esempio.org']), 'rpIdHash');
        self::fallisce(fn () => $this->firma($t, ['flag' => TelefonoFinto::PRESENTE]), 'flag UV');
        self::fallisce(fn () => $this->firma($t, ['flag' => TelefonoFinto::VERIFICATA]), 'flag UP');
        self::fallisce(fn () => $this->firma($t, ['rompiFirma' => true]), 'Firma non valida');
        self::fallisce(fn () => $this->firma($t, ['privata' => TelefonoFinto::coppia()['privata']]), 'Firma non valida');
        self::fallisce(fn () => $this->firma($t, [], self::SFIDA, 0, (new TelefonoFinto())->chiaveB64()), 'Firma non valida');
        self::fallisce(fn () => $this->firma($t, [], self::SFIDA, 0, 'non-una-chiave'), 'Firma non valida');
    }

    public function testIlContatoreDeveSalire(): void
    {
        $t = new TelefonoFinto();

        self::assertSame(8, $this->firma($t, ['contatore' => 8], self::SFIDA, 7));
        self::fallisce(fn () => $this->firma($t, ['contatore' => 7], self::SFIDA, 7), 'Contatore non salito');
        self::fallisce(fn () => $this->firma($t, ['contatore' => 3], self::SFIDA, 7), 'Contatore non salito');
        self::fallisce(fn () => $this->firma($t, ['contatore' => 0], self::SFIDA, 7), 'Contatore non salito');
        self::assertSame(1, $this->firma($t, ['contatore' => 1], self::SFIDA, 0), 'un telefono che comincia a contare');
    }

    public function testLaSfidaValeUnaVoltaPerCinqueMinutiEPerUnoScopo(): void
    {
        $sessione = new AuthSessioneInMemoria();
        $ora = static fn (string $q): Sfida => new Sfida($sessione, new OrologioFisso($q));

        $sfida = $ora('2026-12-12 10:00:00')->nuova('entra');
        self::assertSame(32, strlen(CurvaEc::b64uDecodifica($sfida)));
        self::assertSame($sfida, $ora('2026-12-12 10:05:00')->consuma('entra'));
        self::assertSame('', $ora('2026-12-12 10:05:00')->consuma('entra'), 'una volta sola');

        $ora('2026-12-12 10:00:00')->nuova('entra');
        self::assertSame('', $ora('2026-12-12 10:05:01')->consuma('entra'), 'scaduta');

        $ora('2026-12-12 10:00:00')->nuova('registra');
        self::assertSame('', $ora('2026-12-12 10:00:01')->consuma('entra'), 'per un altro scopo');
        self::assertSame('', $ora('2026-12-12 10:00:02')->consuma('registra'), 'e intanto è stata buttata');
    }
}
