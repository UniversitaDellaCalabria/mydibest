<?php

declare(strict_types=1);

namespace Tests\Unit\Auth;

use App\Auth\ScadenzaSessione;
use App\Auth\SimulazioneAccesso;
use PHPUnit\Framework\TestCase;

final class ScadenzaSessioneTest extends TestCase
{
    private const ORA = 1_800_000_000;

    /** @return array<string, mixed> */
    private function entrato(int $secondiFa): array
    {
        return ['utente_id' => 7, ScadenzaSessione::CHIAVE => self::ORA - $secondiFa];
    }

    public function testDueOreEUnSecondoScade(): void
    {
        self::assertSame(ScadenzaSessione::SCADUTA, ScadenzaSessione::valuta($this->entrato(7201), self::ORA, '/mydibest/area_personale.php'));
    }

    public function testUnOraECinquantanoveNonScade(): void
    {
        self::assertSame(ScadenzaSessione::ATTIVITA, ScadenzaSessione::valuta($this->entrato(7140), self::ORA, '/mydibest/area_personale.php'));
        self::assertSame(ScadenzaSessione::ATTIVITA, ScadenzaSessione::valuta($this->entrato(7200), self::ORA, 'area_personale.php'));
    }

    public function testSenzaAccessoNonSiFaNiente(): void
    {
        self::assertSame(ScadenzaSessione::NIENTE, ScadenzaSessione::valuta([ScadenzaSessione::CHIAVE => 1], self::ORA, 'index.php'));
    }

    public function testAppenaEntratoSiSegnaLOra(): void
    {
        self::assertSame(ScadenzaSessione::ATTIVITA, ScadenzaSessione::valuta(['utente_id' => 7], self::ORA, 'index.php'));
    }

    /** @return array<string, array{string, string, array<string, string>, bool}> script, metodo, parametri, è un controllo automatico */
    public static function richieste(): array
    {
        return [
            'badge dei messaggi' => ['/mydibest/admin/api_unread.php', 'GET', ['p_id' => '3'], true],
            'segnalazioni CSP' => ['/mydibest/csp_report.php', 'POST', [], true],
            'chat, lettura' => ['/mydibest/assistenza_ajax.php', 'GET', ['azione' => 'stato'], true],
            'chat, invio' => ['/mydibest/assistenza_ajax.php', 'POST', [], false],
            'chat operatori, lettura' => ['/mydibest/admin/assistenza_ajax.php', 'GET', [], true],
            'notifiche, lettura' => ['/mydibest/admin/push_ajax.php', 'GET', [], true],
            'notifiche, iscrizione' => ['/mydibest/push_persona_ajax.php', 'POST', [], false],
            'scanner, contatore' => ['/mydibest/admin/scanner.php', 'GET', ['ajax' => 'stato'], true],
            'scanner, pagina' => ['/mydibest/admin/scanner.php', 'GET', [], false],
            'scanner, check-in' => ['/mydibest/admin/scanner.php', 'POST', [], false],
            'SOS, parte che si aggiorna' => ['/mydibest/sos.php', 'GET', ['frammento' => '1'], true],
            'SOS, pagina' => ['/mydibest/sos.php', 'GET', [], false],
            'coda SOS che si aggiorna' => ['/mydibest/sos_interventi.php', 'GET', ['frammento' => '1'], true],
            'app Android, numeri sulla barra' => ['/mydibest/api/app/v1/chi-sono', 'GET', [], true],
        ];
    }

    /**
     * @dataProvider richieste
     * @param array<string, string> $query
     */
    public function testIControlliAutomaticiNonAggiornanoLOra(string $script, string $metodo, array $query, bool $automatica): void
    {
        $atteso = $automatica ? ScadenzaSessione::NIENTE : ScadenzaSessione::ATTIVITA;
        self::assertSame($atteso, ScadenzaSessione::valuta($this->entrato(60), self::ORA, $script, $metodo, $query));
        // ma dopo 2 ore anche un controllo automatico trova la sessione scaduta
        self::assertSame(ScadenzaSessione::SCADUTA, ScadenzaSessione::valuta($this->entrato(7201), self::ORA, $script, $metodo, $query));
    }

    public function testFinchéNonSiEPassatiDallUscitaRestaScaduta(): void
    {
        self::assertSame(ScadenzaSessione::SCADUTA, ScadenzaSessione::valuta([ScadenzaSessione::DA_CHIUDERE => true], self::ORA, 'saml_login.php'));
    }

    /** @return array<string, array{array<string, string>, bool}> intestazioni, vuole dati */
    public static function intestazioni(): array
    {
        return [
            'pagina aperta' => [['HTTP_ACCEPT' => 'text/html,*/*', 'HTTP_SEC_FETCH_MODE' => 'navigate'], false],
            'browser senza Sec-Fetch' => [['HTTP_ACCEPT' => 'text/html'], false],
            'pagina aperta dalla WebView dell\'app' => [['HTTP_ACCEPT' => 'text/html,*/*', 'HTTP_SEC_FETCH_MODE' => 'navigate', 'HTTP_X_REQUESTED_WITH' => 'it.unical.dibest.mydibest'], false],
            'fetch dentro l\'app' => [['HTTP_ACCEPT' => '*/*', 'HTTP_SEC_FETCH_MODE' => 'same-origin', 'HTTP_X_REQUESTED_WITH' => 'it.unical.dibest.mydibest'], true],
            'AJAX dichiarato' => [['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'], true],
            'chiede JSON' => [['HTTP_ACCEPT' => 'application/json'], true],
            'fetch senza altro (badge dei messaggi)' => [['HTTP_ACCEPT' => '*/*', 'HTTP_SEC_FETCH_MODE' => 'cors'], true],
            'immagine' => [['HTTP_ACCEPT' => 'image/*', 'HTTP_SEC_FETCH_MODE' => 'no-cors'], true],
        ];
    }

    /**
     * @dataProvider intestazioni
     * @param array<string, string> $server
     */
    public function testRiconosceLeRichiesteDiSoliDati(array $server, bool $dati): void
    {
        self::assertSame($dati, ScadenzaSessione::chiedeDati($server));
    }

    public function testLUscitaStaNellaRadiceDelPortaleAncheDalPannello(): void
    {
        self::assertSame('/mydibest/esci.php?scaduta=1', ScadenzaSessione::indirizzoUscita('/mydibest/area_personale.php'));
        self::assertSame('/mydibest/esci.php?scaduta=1', ScadenzaSessione::indirizzoUscita('/mydibest/admin/iscritti.php'));
        self::assertSame('/esci.php?scaduta=1', ScadenzaSessione::indirizzoUscita('/admin/iscritti.php'));
        self::assertSame('/esci.php?scaduta=1', ScadenzaSessione::indirizzoUscita('/index.php'));
    }

    public function testAllaScadenzaSiTolgonoIdentitaESimulazione(): void
    {
        $chiavi = ScadenzaSessione::chiaviDaTogliere();
        foreach ([...SimulazioneAccesso::CHIAVI_IDENTITA, 'simula', 'accesso_sso_loggato', ScadenzaSessione::CHIAVE] as $k) {
            self::assertContains($k, $chiavi);
        }
        self::assertNotContains('csrf_token', $chiavi);
    }
}
