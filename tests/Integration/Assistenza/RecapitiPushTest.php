<?php

declare(strict_types=1);

namespace Tests\Integration\Assistenza;

use App\Assistenza\Push\ChiaviVapid;
use App\Assistenza\Push\CurvaEc;
use App\Assistenza\Push\InvioPush;
use App\Assistenza\Push\ServizioPush;
use App\Assistenza\Push\SottoscrizioniRepository;
use App\Core\Ambiente;
use App\Core\Config;
use App\Core\Schema\Definizioni;
use App\Core\Schema\Migrazioni;
use Tests\Doppi\OrologioFisso;
use Tests\Doppi\ServizioPushFinto;
use Tests\Integration\DatabaseDiProva;

// Windows (XAMPP): OpenSSL non trova openssl.cnf da solo e non crea le chiavi P-256. La variabile si legge all'avvio di PHP, per questo la classe
// gira in processi figli (che la ereditano): il comando delle prove resta quello di sempre.
if (!getenv('OPENSSL_CONF') && DIRECTORY_SEPARATOR === '\\' && is_file('C:/xampp/php/extras/ssl/openssl.cnf')) {
    putenv('OPENSSL_CONF=C:/xampp/php/extras/ssl/openssl.cnf');
}

/**
 * I recapiti push con MariaDB: un dispositivo con più ruoli, recapito scaduto, cambio di persona, tag, urgenza e durata, e la migrazione dell'indice (v172).
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class RecapitiPushTest extends DatabaseDiProva
{
    private const P = SottoscrizioniRepository::PERSONA;
    private const O = SottoscrizioniRepository::OPERATORE;
    private const U = SottoscrizioniRepository::UTENTE;

    private SottoscrizioniRepository $repo;
    private ServizioPush $push;
    private ServizioPushFinto $http;

    protected function tabelle(): array
    {
        return ['push_sottoscrizioni' => self::tabellaVera('push_sottoscrizioni'), 'push_preferenze' => self::tabellaVera('push_preferenze')];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo = new SottoscrizioniRepository($this->db);
        $this->http = new ServizioPushFinto();
        $k = CurvaEc::genera();
        $orologio = new OrologioFisso('2026-12-12 10:00:00');
        $vapid = new ChiaviVapid(new Config(['PUSH_VAPID_PUBLIC' => CurvaEc::b64uCodifica($k['pubblica']), 'PUSH_VAPID_PRIVATE' => CurvaEc::b64uCodifica($k['privata'])]), $orologio);
        $this->push = new ServizioPush(new InvioPush($vapid, $this->http, new Ambiente(false)), $this->repo, $vapid, $orologio);
    }

    /** @return list<string> «ruolo:utente» di quel browser, in ordine di ruolo */
    private function ruoli(string $endpoint): array
    {
        return array_map(
            static fn (array $r): string => $r['ruolo'] . ':' . $r['utente_id'],
            $this->db->righe('SELECT ruolo, utente_id FROM push_sottoscrizioni WHERE endpoint_hash = ? ORDER BY ruolo', [SottoscrizioniRepository::impronta($endpoint)])
        );
    }

    public function testLoStessoDispositivoTieneDueRuoli(): void
    {
        $d = $this->http->dispositivo('telefono');
        self::assertNull($this->push->iscriviOperatore(7, $d, 'Chrome'));
        self::assertNull($this->push->iscriviPersona(7, $d, 'Chrome'));
        self::assertNull($this->push->iscriviPersona(7, $d, 'Chrome di nuovo'), 'stesso ruolo: si aggiorna, niente doppioni');

        self::assertSame(['operatore:7', 'persona:7'], $this->ruoli($d['endpoint']));
        self::assertTrue($this->push->iscrittoOperatore($d['endpoint'], 7));
        self::assertTrue($this->push->iscrittoPersona($d['endpoint'], 7));
        self::assertSame(1, $this->push->avvisaPersona(7, 'Titolo', 'Corpo', 'https://u/'));
        self::assertSame(1, $this->push->prova(7, 'https://u/'), 'le notifiche da operatore partono ancora');
    }

    public function testDisiscrivereToglieSoloIlRuoloChiesto(): void
    {
        $d = $this->http->dispositivo('telefono');
        $this->push->iscriviOperatore(7, $d, 'Chrome');
        $this->push->iscriviPersona(7, $d, 'Chrome');

        $this->push->disiscrivi($d['endpoint'], self::P, 8);
        self::assertSame(['operatore:7', 'persona:7'], $this->ruoli($d['endpoint']), 'il recapito di un altro non si tocca');

        $this->push->disiscrivi($d['endpoint'], self::P, 7);
        self::assertSame(['operatore:7'], $this->ruoli($d['endpoint']));
        self::assertTrue($this->push->inUso($d['endpoint']), 'il browser non va disiscritto: serve ancora');

        $this->push->disiscrivi($d['endpoint'], self::O, 7);
        self::assertSame([], $this->ruoli($d['endpoint']));
        self::assertFalse($this->push->inUso($d['endpoint']));
    }

    public function testLaChatDiChiChiedeAiutoNonToccaGliAltriRuoli(): void
    {
        $d = $this->http->dispositivo('telefono');
        $conv = ['id' => '501', 'utente_id' => '7'];
        $this->push->iscriviPersona(7, $d, 'Chrome');
        self::assertNull($this->push->iscriviUtente($conv, $d, 'Chrome'));

        self::assertSame(['persona:7', 'utente:7'], $this->ruoli($d['endpoint']));
        self::assertTrue($this->push->iscrittoUtente($conv, $d['endpoint']));

        $this->push->disiscriviUtente($conv, $d['endpoint']);
        self::assertSame(['persona:7'], $this->ruoli($d['endpoint']));
    }

    public function testIlRecapitoScadutoSpariscePerTuttiIRuoli(): void
    {
        $d = $this->http->dispositivo('vecchio');
        $altro = $this->http->dispositivo('computer');
        $this->push->iscriviOperatore(7, $d, 'Chrome');
        $this->push->iscriviPersona(7, $d, 'Chrome');
        $this->push->iscriviOperatore(7, $altro, 'Edge');

        $this->http->risposta = 410;
        self::assertSame(0, $this->push->avvisaPersona(7, 'Titolo', 'Corpo', 'https://u/'));

        self::assertSame([], $this->ruoli($d['endpoint']), 'anche il ruolo operatore dello stesso browser');
        self::assertSame(['operatore:7'], $this->ruoli($altro['endpoint']), "l'altro dispositivo resta");
    }

    public function testUnErrorePasseggeroSiContaSoloSulRuoloUsato(): void
    {
        $d = $this->http->dispositivo('telefono');
        $this->push->iscriviOperatore(7, $d, 'Chrome');
        $this->push->iscriviPersona(7, $d, 'Chrome');

        $this->http->risposta = 503;
        for ($i = 0; $i < SottoscrizioniRepository::MAX_ERRORI; $i++) {
            $this->push->avvisaPersona(7, 'Titolo', 'Corpo', 'https://u/');
        }

        self::assertSame(['operatore:7'], $this->ruoli($d['endpoint']));
    }

    public function testSenzaIndicazioniLAvvisoEDaFareNormaleEDuraUnOra(): void
    {
        $this->push->iscriviPersona(7, $this->http->dispositivo('telefono'), 'Chrome');

        self::assertSame(1, $this->push->avvisaPersona(7, 'Titolo', 'Corpo', 'https://u/'));

        [$n] = $this->http->notifiche();
        self::assertSame(['normal', 3600, 'da-fare'], [$n['urgenza'], $n['ttl'], $n['tag']]);
        self::assertSame(['Titolo', 'Corpo', 'https://u/'], [$n['titolo'], $n['corpo'], $n['url']]);
    }

    public function testTagUrgenzaEDurataSonoQuelliChiesti(): void
    {
        $this->push->iscriviPersona(7, $this->http->dispositivo('telefono'), 'Chrome');

        self::assertSame(1, $this->push->avvisaPersona(7, 'Titolo', 'Corpo', 'https://u/', 'evento-12', 'high', 600, 'eventi'));

        [$n] = $this->http->notifiche();
        self::assertSame(['high', 600, 'evento-12'], [$n['urgenza'], $n['ttl'], $n['tag']]);
    }

    public function testQuandoEntraUnAltroIlRecapitoNonRestaAQuelloDiPrima(): void
    {
        $d = $this->http->dispositivo('tablet');
        $computer = $this->http->dispositivo('computer');
        $this->push->iscriviPersona(7, $computer, 'Edge');
        $conv = ['id' => '501', 'utente_id' => '7'];
        $this->push->iscriviOperatore(7, $d, 'Chrome');
        $this->push->iscriviPersona(7, $d, 'Chrome');
        $this->push->iscriviUtente($conv, $d, 'Chrome');

        $this->push->entraPersona($d['endpoint'], 7);
        self::assertSame(['operatore:7', 'persona:7', 'utente:7'], $this->ruoli($d['endpoint']), 'rientra la stessa persona: resta tutto');

        $this->push->entraPersona($d['endpoint'], 8);
        self::assertSame(['utente:7'], $this->ruoli($d['endpoint']), 'entra un altro: via persona e operatore, la chat resta');
        self::assertSame(['persona:7'], $this->ruoli($computer['endpoint']), 'il cambio riguarda solo quel browser');
        self::assertSame(1, $this->push->avvisaPersona(7, 'Titolo', 'Corpo', 'https://u/'));
        self::assertSame([$computer['endpoint']], array_column($this->http->notifiche(), 'endpoint'));
    }

    public function testChiSiIscriveTogliePersonaEOperatoreDiChiCeraPrima(): void
    {
        $d = $this->http->dispositivo('tablet');
        $this->push->iscriviOperatore(7, $d, 'Chrome');
        $this->push->iscriviPersona(8, $d, 'Chrome');
        self::assertSame(['persona:8'], $this->ruoli($d['endpoint']));

        $this->push->iscriviOperatore(9, $d, 'Chrome');
        self::assertSame(['operatore:9'], $this->ruoli($d['endpoint']));
    }

    public function testLaMigrazioneCambiaLIndiceSenzaPerdereRighe(): void
    {
        // La tabella com'era fino alla v171: l'impronta da sola era la chiave
        self::$conn->query('DROP TABLE push_sottoscrizioni');
        $vecchia = str_replace('UNIQUE KEY uq_endpoint_ruolo (endpoint_hash, ruolo)', 'UNIQUE KEY uq_endpoint (endpoint_hash)', Definizioni::tabelle()['push_sottoscrizioni'], $n);
        self::assertSame(1, $n);
        self::assertTrue((bool) self::$conn->query($vecchia));
        $a = $this->http->dispositivo('a');
        $b = $this->http->dispositivo('b');
        $this->repo->salva(['endpoint' => $a['endpoint']] + $a['keys'], self::O, 7, null, 'Chrome', '2026-11-01 09:00:00');
        $this->repo->salva(['endpoint' => $b['endpoint']] + $b['keys'], self::U, null, 501, 'Edge', '2026-11-02 09:00:00');
        $prima = $this->db->righe('SELECT * FROM push_sottoscrizioni ORDER BY id');

        $migra = new \ReflectionMethod(Migrazioni::class, 'correggiIndici');
        $migrazioni = new Migrazioni($this->db, sys_get_temp_dir());
        self::assertTrue($migra->invoke($migrazioni));
        self::assertTrue($migra->invoke($migrazioni), 'rilanciata non fa niente');

        self::assertSame($prima, $this->db->righe('SELECT * FROM push_sottoscrizioni ORDER BY id'));
        $indici = array_values(array_unique(array_column($this->db->righe('SHOW INDEX FROM push_sottoscrizioni'), 'Key_name')));
        self::assertContains('uq_endpoint_ruolo', $indici);
        self::assertNotContains('uq_endpoint', $indici);

        $this->repo->salva(['endpoint' => $a['endpoint']] + $a['keys'], self::P, 7, null, 'Chrome', '2026-12-12 09:00:00');
        self::assertSame(['operatore:7', 'persona:7'], $this->ruoli($a['endpoint']));
    }
}
