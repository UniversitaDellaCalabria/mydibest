<?php

declare(strict_types=1);

namespace Tests\Integration\Auth\Passkey;

use App\Auth\Csrf;
use App\Auth\Flash;
use App\Auth\ScadenzaSessione;
use App\Auth\UtenteRepository;
use App\Core\IndirizzoClient;
use App\Http\Richiesta;
use App\Http\Risposta;
use App\Portale\Pagine\PaginaConfermaIdentita;
use App\Portale\Pagine\PaginaTelefonoCollegato;

/** Le due pagine di «Resta collegato»: «Conferma che sei tu» (conferma_identita.php) e collega_telefono.php, senza browser. */
final class PaginePasskeyTest extends RientroBase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once RADICE_SITO . '/inc/csp.php';
    }

    private function ip(): IndirizzoClient
    {
        return new class () implements IndirizzoClient {
            public function ip(): ?string
            {
                return '10.0.0.7';
            }
        };
    }

    private function conferma(Richiesta $r): Risposta
    {
        return (new PaginaConfermaIdentita($this->telefoni, $this->servizio, $this->sessione, $this->cookie, $this->ip(), new Csrf($this->sessione)))($r);
    }

    private function collega(array $post): Risposta
    {
        $pagina = new PaginaTelefonoCollegato($this->servizio, $this->telefoni, new UtenteRepository($this->db), $this->sessione, new Flash($this->sessione), $this->ip());

        return $pagina(Richiesta::finta('POST', '/collega_telefono.php', [], $post));
    }

    /** @return array<string, mixed> */
    private static function json(Risposta $r): array
    {
        return (array) json_decode($r->corpo(), true);
    }

    private function apri(string $torna = '/mydibest/sos.php?id=4'): Risposta
    {
        return $this->conferma(Richiesta::finta('GET', '/conferma_identita.php', ['torna' => $torna]));
    }

    public function testConIlTelefonoCollegatoLaPaginaChiedeLaConferma(): void
    {
        $this->attiva();
        $this->sessioneFinita();

        $r = $this->apri();

        self::assertSame(200, $r->codice());
        self::assertStringContainsString('Conferma che sei tu', $r->corpo());
        self::assertStringContainsString('Ciao Anna.', $r->corpo());
        self::assertStringContainsString('value="/mydibest/sos.php?id=4"', $r->corpo());
        self::assertStringContainsString((string) $this->sessione->dati['csrf_token'], $r->corpo());
        self::assertStringNotContainsString('onclick', $r->corpo());
        self::assertDoesNotMatchRegularExpression('/<script(?![^>]*nonce=)/', $r->corpo());
    }

    public function testSenzaTelefonoCollegatoSiVaDoveSiVolevaAndare(): void
    {
        $r = $this->apri();

        self::assertSame('/mydibest/sos.php?id=4', $r->intestazione('Location'));
    }

    public function testDopoLaScadenzaSenzaGettoneBuonoSiFaLUscitaCompleta(): void
    {
        $this->sessione->dati[ScadenzaSessione::DA_CHIUDERE] = true;

        self::assertSame('esci.php?scaduta=1', $this->apri()->intestazione('Location'));
    }

    public function testDaEntratiSiTornaSubitoEIlRitornoFuoriSitoNonVale(): void
    {
        $this->sessione->dati['utente_id'] = 1;

        self::assertSame('/mydibest/sos.php?id=4', $this->apri()->intestazione('Location'));
        self::assertSame('area_personale.php', $this->apri('https://esempio.org/x')->intestazione('Location'));
        self::assertSame('area_personale.php', $this->apri('/mydibest/esci.php')->intestazione('Location'));
        self::assertSame('area_personale.php', $this->apri('/mydibest/conferma_identita.php?torna=a')->intestazione('Location'));
    }

    public function testOpzioniEVerificaFannoRientrareEDiconoDoveAndare(): void
    {
        $this->attiva();
        $this->sessioneFinita();

        $o = self::json($this->conferma(Richiesta::finta('POST', '/conferma_identita.php', [], ['azione' => 'opzioni'])));
        self::assertTrue($o['ok']);
        $r = self::json($this->conferma(Richiesta::finta('POST', '/conferma_identita.php', [], [
            'azione' => 'verifica', 'torna' => '/mydibest/sos.php?id=4', 'risposta' => json_encode($this->telefono->firma($o['opzioni']['challenge'])),
        ])));

        self::assertSame(['ok' => true, 'vai' => '/mydibest/sos.php?id=4'], $r);
        self::assertSame(1, $this->sessione->dati['utente_id']);
    }

    public function testAccediConLAteneoNonFaRiaprireSubitoLaConferma(): void
    {
        $this->attiva();
        $this->sessioneFinita();
        $ateneo = fn (): ?string => $this->conferma(Richiesta::finta('POST', '/conferma_identita.php', [], ['azione' => 'ateneo', 'torna' => '/mydibest/sos.php']))->intestazione('Location');

        self::assertSame('saml_login.php?redirect=%2Fmydibest%2Fsos.php', $ateneo());
        self::assertTrue($this->cookie->dopo);

        $this->sessione->dati[ScadenzaSessione::DA_CHIUDERE] = true;
        self::assertSame('esci.php?scaduta=1', $ateneo(), 'dopo la scadenza prima si esce anche dall\'Ateneo');
        self::assertNotSame('', $this->cookie->valore, 'il telefono resta collegato');
    }

    public function testAttivazioneDaCollegaTelefonoConIlModelloDetto(): void
    {
        $this->sessione->dati['utente_id'] = 1;

        $o = self::json($this->collega(['azione' => 'prepara']));
        $r = self::json($this->collega(['azione' => 'attiva', 'modello' => 'Pixel [8]', 'risposta' => json_encode($this->telefono->registra($o['opzioni']['challenge']))]));

        self::assertSame(['ok' => true], $r);
        self::assertSame('Pixel 8', $this->telefoni->elenco(1)[0]['modello']);
        self::assertSame('profilo.php#telefoni', $this->collega(['azione' => 'scollega_tutti'])->intestazione('Location'));
        self::assertSame(0, $this->quanti('sessioni_ricordate'));
    }

    public function testSenzaEssereEntratiOInVisioneNonSiCollegaNiente(): void
    {
        self::assertSame(401, $this->collega(['azione' => 'prepara'])->codice());

        $this->sessione->dati = ['utente_id' => 1, 'simula' => ['fino' => time() + 600]];
        self::assertSame(403, $this->collega(['azione' => 'prepara'])->codice());
        self::assertNull($this->db->valore('SELECT passkey_handle FROM utenti WHERE id = 1'));
        self::assertArrayNotHasKey('passkey_sfida', $this->sessione->dati);
    }
}
