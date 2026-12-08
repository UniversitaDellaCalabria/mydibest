<?php

declare(strict_types=1);

namespace Tests\Unit\Sistema;

use App\Core\Sito;
use App\Sistema\SaluteSito;
use App\Sistema\SegnalazioniCsp;
use App\Sistema\StatoCron;
use PHPUnit\Framework\TestCase;

/** Controllo di salute in Sistema (S15): i semafori con dati finti, l'annotazione dei cron e la versione caricata. Senza rete né database. */
final class SaluteSitoTest extends TestCase
{
    private const ADESSO = 1795000000; // un momento fisso

    private string $cartella;

    protected function setUp(): void
    {
        $this->cartella = sys_get_temp_dir() . '/salute_' . bin2hex(random_bytes(4));
        mkdir($this->cartella . '/cache', 0755, true);
        mkdir($this->cartella . '/inc', 0755, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->cartella . '/{cache,inc}/*', GLOB_BRACE) ?: [] as $f) {
            is_file($f) && unlink($f);
        }
        is_dir($this->cartella . '/cache') && rmdir($this->cartella . '/cache');
        is_dir($this->cartella . '/inc') && rmdir($this->cartella . '/inc');
        is_dir($this->cartella) && rmdir($this->cartella);
    }

    /** @return array<string, mixed> dati di una giornata «tutto a posto» */
    private function dati(string $modo = 'normale'): array
    {
        $a = self::ADESSO;

        return [
            'modo' => $modo,
            'cron' => ['cron_background' => $a - 600, 'cron_sos' => $a - 600, 'cron_attestati' => null, 'cron_reminders' => $a - 600, 'cron_backup' => $a - 8 * 3600],
            'spazio' => ['portale' => 40.0, 'uploads' => 40.0],
            'backup' => ['ultimo_ok' => $a - 8 * 3600, 'ultimo_giro_ok' => true],
            'certificato' => ['scade' => $a + 80 * 86400],
            'email' => ['ultima_ok' => $a - 300, 'errori24' => 0, 'tot24' => 20],
            'cartelle_private' => [],
            'htaccess' => ['diversi' => [], 'mancanti' => []],
            'antivirus' => ['configurato' => true, 'risponde' => true],
            'csp' => ['totale' => 0, 'regole' => []],
            'revisione_permessi' => ['ultima' => $a - 30 * 86400],
        ];
    }

    /** @param array<string, mixed> $d */
    private function semafori(array $d): array
    {
        return array_column(SaluteSito::valuta($d, self::ADESSO), 'semaforo', 'chiave');
    }

    public function testTuttoAPostoEIlProcessoDegliAttestatiNonProgrammatoEGrigio(): void
    {
        $s = $this->semafori($this->dati());
        $this->assertSame(
            ['cron_background', 'cron_attestati', 'cron_sos', 'cron_reminders', 'cron_backup', 'spazio_portale', 'spazio_uploads', 'backup', 'certificato', 'email', 'cartelle_private', 'htaccess', 'antivirus', 'csp', 'revisione_permessi'],
            array_keys($s)
        );
        foreach ($s as $chiave => $sem) {
            $this->assertSame($chiave === 'cron_attestati' ? 'grigio' : 'verde', $sem, $chiave);
        }
        $det = array_column(SaluteSito::valuta($this->dati(), self::ADESSO), 'dettaglio', 'chiave');
        $this->assertStringContainsString('non programmato', $det['cron_attestati']);
    }

    public function testIProcessiFermiDiventanoGialliEPoiRossi(): void
    {
        $d = $this->dati();
        $d['cron']['cron_background'] = self::ADESSO - 3 * 3600;
        $this->assertSame('giallo', $this->semafori($d)['cron_background']);
        $d['cron']['cron_background'] = self::ADESSO - 7 * 3600;
        $this->assertSame('rosso', $this->semafori($d)['cron_background']);
        $d['cron']['cron_background'] = null; // mai girato
        $s = $this->semafori($d);
        $this->assertSame('rosso', $s['cron_background']);
        $this->assertStringContainsString('mai girato', array_column(SaluteSito::valuta($d, self::ADESSO), 'dettaglio', 'chiave')['cron_background']);
        $d['cron']['cron_backup'] = self::ADESSO - 30 * 3600;
        $this->assertSame('giallo', $this->semafori($d)['cron_backup']);
        $d['cron']['cron_backup'] = self::ADESSO - 60 * 3600;
        $this->assertSame('rosso', $this->semafori($d)['cron_backup']);
    }

    public function testGliAttestatiNonSonoMaiRossi(): void
    {
        $d = $this->dati();
        $d['cron']['cron_attestati'] = self::ADESSO - 3600;
        $this->assertSame('verde', $this->semafori($d)['cron_attestati']);
        $d['cron']['cron_attestati'] = self::ADESSO - 40 * 86400;
        $this->assertSame('grigio', $this->semafori($d)['cron_attestati'], 'fermo da settimane: non è programmato, non è un guasto');
    }

    public function testSpazioSuDisco(): void
    {
        $this->assertSame('verde', SaluteSito::esitoSpazio(5.0)[0]);
        $this->assertSame('giallo', SaluteSito::esitoSpazio(2.5)[0]);
        $this->assertSame('rosso', SaluteSito::esitoSpazio(0.4)[0]);
        $this->assertStringContainsString('meno di 1 GB', SaluteSito::esitoSpazio(0.4)[1]);
        $this->assertSame('grigio', SaluteSito::esitoSpazio(null)[0]);
        $d = $this->dati();
        $d['spazio'] = ['portale' => 40.0, 'uploads' => 0.5];
        $s = $this->semafori($d);
        $this->assertSame(['verde', 'rosso'], [$s['spazio_portale'], $s['spazio_uploads']]);
    }

    public function testUltimoBackupRiuscito(): void
    {
        $a = self::ADESSO;
        $this->assertSame('verde', SaluteSito::esitoBackup($a - 10 * 3600, true, $a)[0]);
        $this->assertSame('giallo', SaluteSito::esitoBackup($a - 48 * 3600, true, $a)[0]);
        $this->assertSame('rosso', SaluteSito::esitoBackup($a - 4 * 86400, true, $a)[0]);
        $this->assertSame('rosso', SaluteSito::esitoBackup(null, null, $a)[0], 'nessun backup riuscito');
        [$sem, $testo] = SaluteSito::esitoBackup($a - 10 * 3600, false, $a);
        $this->assertSame('giallo', $sem, "l'ultimo tentativo è andato male anche se un backup recente c'è");
        $this->assertStringContainsString('problemi', $testo);
    }

    public function testCertificatoHttps(): void
    {
        $a = self::ADESSO;
        $this->assertSame('verde', SaluteSito::esitoCertificato($a + 45 * 86400, $a)[0]);
        $this->assertSame('giallo', SaluteSito::esitoCertificato($a + 20 * 86400, $a)[0], 'avviso sotto i 30 giorni');
        $this->assertSame('rosso', SaluteSito::esitoCertificato($a + 3 * 86400, $a)[0]);
        [$sem, $testo] = SaluteSito::esitoCertificato($a - 86400, $a);
        $this->assertSame('rosso', $sem);
        $this->assertStringContainsString('già scaduto', $testo);
        $this->assertSame('grigio', SaluteSito::esitoCertificato(null, $a)[0], 'non raggiungibile: grigio, mai rosso');
    }

    public function testEmail(): void
    {
        $a = self::ADESSO;
        $this->assertSame('verde', SaluteSito::esitoEmail(['ultima_ok' => $a - 60, 'errori24' => 0, 'tot24' => 30], $a)[0]);
        $this->assertSame('giallo', SaluteSito::esitoEmail(['ultima_ok' => $a - 60, 'errori24' => 2, 'tot24' => 30], $a)[0]);
        $this->assertSame('rosso', SaluteSito::esitoEmail(['ultima_ok' => $a - 60, 'errori24' => 12, 'tot24' => 30], $a)[0]);
        $this->assertSame('rosso', SaluteSito::esitoEmail(['ultima_ok' => null, 'errori24' => 5, 'tot24' => 5], $a)[0]);
        $this->assertSame('grigio', SaluteSito::esitoEmail(['ultima_ok' => null, 'errori24' => 0, 'tot24' => 0], $a)[0], 'registro vuoto');
        $this->assertStringContainsString('2026', SaluteSito::esitoEmail(['ultima_ok' => date('Y-m-d H:i:s', $a - 60), 'errori24' => 0, 'tot24' => 1], $a)[1], 'la data può arrivare come testo del database');
    }

    public function testCopiaDiProvaELocaleNonDannoMaiRossoSuiProcessi(): void
    {
        $d = $this->dati('prova');
        $d['cron'] = ['cron_background' => null, 'cron_attestati' => null, 'cron_reminders' => null, 'cron_backup' => null];
        $d['backup'] = ['ultimo_ok' => null, 'ultimo_giro_ok' => null];
        foreach (['prova', 'locale'] as $modo) {
            $d['modo'] = $modo;
            $r = SaluteSito::valuta($d, self::ADESSO);
            foreach (['cron_background', 'cron_attestati', 'cron_reminders', 'cron_backup', 'backup'] as $chiave) {
                $riga = array_column($r, null, 'chiave')[$chiave];
                $this->assertSame('grigio', $riga['semaforo'], "$modo / $chiave");
            }
            $this->assertStringContainsString($modo === 'prova' ? 'copia di prova' : 'ambiente locale', array_column($r, 'dettaglio', 'chiave')['cron_background']);
            $this->assertSame('verde', array_column($r, 'semaforo', 'chiave')['spazio_portale'], 'lo spazio si controlla comunque');
        }
        // gli stessi dati nel sito vero sarebbero rossi
        $d['modo'] = 'normale';
        $s = $this->semafori($d);
        $this->assertSame(['rosso', 'grigio', 'rosso', 'rosso', 'rosso'], [$s['cron_background'], $s['cron_attestati'], $s['cron_reminders'], $s['cron_backup'], $s['backup']]);
    }

    public function testAnnotazioneDeiCron(): void
    {
        $cron = new StatoCron(new Sito($this->cartella, 'https://esempio.test', true));
        $this->assertNull($cron->ultima('cron_background'), 'mai girato');
        $cron->registra('cron_background', 1700000000);
        $cron->registra('cron_reminders', 1700000500);
        $this->assertSame(1700000000, $cron->ultima('cron_background'));
        $this->assertSame(1700000500, $cron->ultima('cron_reminders'));
        $this->assertNull($cron->ultima('cron_attestati'));
        // un processo già in funzione prima di questa annotazione: vale la data del suo file di blocco
        touch($this->cartella . '/cache/cron_attestati.lock', 1700001000);
        $this->assertSame(1700001000, $cron->ultima('cron_attestati'));
        is_file($this->cartella . '/cache/cron_attestati.lock') && unlink($this->cartella . '/cache/cron_attestati.lock');
    }

    public function testVersioneCaricata(): void
    {
        $this->assertNull(SaluteSito::versioneCaricata($this->cartella), 'copia locale: il file non c\'è');
        file_put_contents($this->cartella . '/inc/versione_portale.txt', "commit=d80ede2\ndata=21/11/2026 22:10\nramo=main\n");
        $this->assertSame(['commit' => 'd80ede2', 'data' => '21/11/2026 22:10', 'ramo' => 'main'], SaluteSito::versioneCaricata($this->cartella));
        file_put_contents($this->cartella . '/inc/versione_portale.txt', "rotto\n");
        $this->assertNull(SaluteSito::versioneCaricata($this->cartella));
    }

    public function testCartelleDeiFilePrivati(): void
    {
        $u = $this->cartella . '/uploads';
        mkdir("$u/verbali", 0755, true);
        mkdir("$u/sos", 0755, true);
        mkdir("$u/forms", 0755, true);
        mkdir("$u/allegati_prenotazioni", 0755, true);
        file_put_contents("$u/verbali/.htaccess", "# Verbali\nRequire all denied\n");
        file_put_contents("$u/forms/.htaccess", "# Require all denied\n"); // solo un commento: non protegge
        file_put_contents("$u/allegati_prenotazioni/.htaccess", "Require all denied\n"); // chiusa, ma i link già spediti morirebbero
        $this->assertSame(['allegati_prenotazioni', 'sos', 'forms'], SaluteSito::cartelleSenzaProtezione($u));
        file_put_contents("$u/allegati_prenotazioni/.htaccess", \App\Iscrizioni\Allegati::HTACCESS);
        file_put_contents("$u/sos/.htaccess", "Require all denied\n");
        file_put_contents("$u/forms/.htaccess", "Require all denied\n");
        $this->assertSame([], SaluteSito::cartelleSenzaProtezione($u), 'le cartelle che non ci sono non contano');
        foreach (['verbali', 'sos', 'forms', 'allegati_prenotazioni'] as $c) {
            unlink("$u/$c/.htaccess");
            rmdir("$u/$c");
        }
        rmdir($u);

        $d = $this->dati();
        $d['cartelle_private'] = ['forms', 'sos'];
        $this->assertSame('rosso', $this->semafori($d)['cartelle_private']);
        $this->assertStringContainsString('uploads/forms, uploads/sos', SaluteSito::esitoCartelle($d['cartelle_private'])[1]);
    }

    public function testHtaccessCopiatiAManoConfrontatiConIlPacchetto(): void
    {
        $r = $this->cartella;
        $this->assertNull(SaluteSito::htaccessDiversi($r), 'senza il file delle impronte (copia locale) non si controlla');
        $this->assertSame('grigio', SaluteSito::esitoHtaccess(null)[0]);

        mkdir("$r/uploads", 0755, true);
        file_put_contents("$r/.htaccess", "RewriteEngine On\n");
        file_put_contents("$r/uploads/.htaccess", "Require all denied\n");
        $attesi = hash('sha256', "RewriteEngine On\n") . "  .htaccess\n" . hash('sha256', "Require all denied\n") . "  uploads/.htaccess\n"
            . hash('sha256', 'x') . "  ../fuori/.htaccess\nriga rovinata\n";
        file_put_contents("$r/" . SaluteSito::FILE_HTACCESS_ATTESI, $attesi);
        $this->assertSame(['diversi' => [], 'mancanti' => []], SaluteSito::htaccessDiversi($r), 'righe rovinate e percorsi con «..» si ignorano');
        $this->assertSame('verde', SaluteSito::esitoHtaccess(SaluteSito::htaccessDiversi($r))[0]);

        file_put_contents("$r/.htaccess", "RewriteEngine On\n# cambiato a mano\n");
        $h = SaluteSito::htaccessDiversi($r);
        $this->assertSame(['diversi' => ['.htaccess'], 'mancanti' => []], $h);
        $this->assertSame('giallo', SaluteSito::esitoHtaccess($h)[0]);

        unlink("$r/uploads/.htaccess");
        rmdir("$r/uploads");
        $h = SaluteSito::htaccessDiversi($r);
        $this->assertSame(['uploads/.htaccess'], $h['mancanti']);
        [$sem, $testo] = SaluteSito::esitoHtaccess($h);
        $this->assertSame('rosso', $sem);
        $this->assertStringContainsString('uploads/.htaccess', $testo);
        unlink("$r/.htaccess");
    }

    public function testRevisioneDeiPermessiGiallaDopo182GiorniOSeMaiFatta(): void
    {
        $d = $this->dati();
        foreach ([[null, 'giallo'], [self::ADESSO - 182 * 86400, 'giallo'], [self::ADESSO - 100 * 86400, 'verde']] as [$ultima, $atteso]) {
            $d['revisione_permessi'] = ['ultima' => $ultima];
            $this->assertSame($atteso, $this->semafori($d)['revisione_permessi']);
        }
        $this->assertStringContainsString('Revisione dei permessi da fare', SaluteSito::esitoRevisione(['ultima' => null], self::ADESSO)[1]);
        $this->assertSame('grigio', SaluteSito::esitoRevisione(null, self::ADESSO)[0]);
    }

    public function testAntivirusVerdeGialloSeNonImpostatoRossoSeNonRisponde(): void
    {
        $d = $this->dati();
        foreach ([[true, true, 'verde'], [false, false, 'giallo'], [true, false, 'rosso']] as [$configurato, $risponde, $atteso]) {
            $d['antivirus'] = ['configurato' => $configurato, 'risponde' => $risponde];
            $this->assertSame($atteso, $this->semafori($d)['antivirus']);
        }
        $this->assertSame('grigio', SaluteSito::esitoAntivirus(null)[0]);
    }

    public function testConteggioDelleSegnalazioniCspDaUnFileDiEsempio(): void
    {
        $a = self::ADESSO;
        $sito = new Sito($this->cartella, 'https://esempio.test', true);
        $csp = new SegnalazioniCsp($sito);
        $this->assertSame(['totale' => 0, 'regole' => []], $csp->riepilogo($a), 'file che non c\'è ancora');

        $voce = static fn (string $regola, string $pagina): array => ['regola' => $regola, 'bloccato' => 'inline', 'pagina' => $pagina, 'file' => '', 'riga' => 1];
        $csp->aggiungi($voce('img-src', '/vecchia.php'), $a - 90000); // più vecchia di 24 ore: non conta
        foreach (['/a.php', '/b.php', '/b.php'] as $p) {
            $csp->aggiungi($voce('script-src-elem', $p), $a - 100);
        }
        foreach (['img-src', 'img-src', 'font-src', 'style-src', 'connect-src', 'frame-src'] as $regola) {
            $csp->aggiungi($voce($regola, '/c.php'), $a - 50);
        }
        file_put_contents($this->cartella . '/' . SegnalazioniCsp::FILE, "riga rovinata\n", FILE_APPEND);

        $r = $csp->riepilogo($a);
        $this->assertSame(9, $r['totale']);
        $this->assertCount(5, $r['regole'], 'solo le cinque più violate');
        $this->assertSame(['regola' => 'script-src-elem', 'quante' => 3, 'pagina' => '/b.php'], $r['regole'][0]);
        $this->assertSame(['img-src', 2], [$r['regole'][1]['regola'], $r['regole'][1]['quante']]);

        [$sem, $testo] = SaluteSito::esitoSegnalazioni($r);
        $this->assertSame('verde', $sem);
        $this->assertStringContainsString('script-src-elem (3, pagina /b.php)', $testo);
        $this->assertSame('verde', SaluteSito::esitoSegnalazioni(['totale' => 20, 'regole' => []])[0]);
        $this->assertSame('giallo', SaluteSito::esitoSegnalazioni(['totale' => 21, 'regole' => []])[0]);

        for ($i = 0; $i < SegnalazioniCsp::MAX_RIGHE; ++$i) {
            file_put_contents($this->cartella . '/' . SegnalazioniCsp::FILE, "{\"t\":1}\n", FILE_APPEND);
        }
        $csp->aggiungi($voce('img-src', '/ultima.php'), $a);
        $righe = file($this->cartella . '/' . SegnalazioniCsp::FILE, FILE_IGNORE_NEW_LINES);
        $this->assertCount(SegnalazioniCsp::MAX_RIGHE, $righe, 'le più vecchie si tolgono');
        $this->assertStringContainsString('/ultima.php', (string) end($righe));
    }

    public function testCertificatoDiUnSitoSenzaHttpsNonSiCerca(): void
    {
        $this->assertNull(SaluteSito::leggiCertificato('http://127.0.0.1:8080'));
        $this->assertNull(SaluteSito::leggiCertificato('non un indirizzo'));
    }
}
