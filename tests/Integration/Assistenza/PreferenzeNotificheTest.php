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
use App\Portale\CategorieAvvisi;
use Tests\Doppi\OrologioFisso;
use Tests\Doppi\ServizioPushFinto;
use Tests\Integration\DatabaseDiProva;

// Windows (XAMPP): OpenSSL non trova openssl.cnf da solo e non crea le chiavi P-256. La variabile si legge all'avvio di PHP, per questo la classe
// gira in processi figli (che la ereditano), come RecapitiPushTest.
if (!getenv('OPENSSL_CONF') && DIRECTORY_SEPARATOR === '\\' && is_file('C:/xampp/php/extras/ssl/openssl.cnf')) {
    putenv('OPENSSL_CONF=C:/xampp/php/extras/ssl/openssl.cnf');
}

/**
 * N4, con MariaDB: le scelte «quali notifiche ricevere» del profilo (push_preferenze), valide per la persona su tutti i suoi dispositivi.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class PreferenzeNotificheTest extends DatabaseDiProva
{
    private ServizioPush $push;
    private ServizioPushFinto $http;

    protected function tabelle(): array
    {
        return ['push_sottoscrizioni' => self::tabellaVera('push_sottoscrizioni'), 'push_preferenze' => self::tabellaVera('push_preferenze')];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->http = new ServizioPushFinto();
        $k = CurvaEc::genera();
        $orologio = new OrologioFisso('2026-12-12 10:00:00');
        $vapid = new ChiaviVapid(new Config(['PUSH_VAPID_PUBLIC' => CurvaEc::b64uCodifica($k['pubblica']), 'PUSH_VAPID_PRIVATE' => CurvaEc::b64uCodifica($k['privata'])]), $orologio);
        $this->push = new ServizioPush(new InvioPush($vapid, $this->http, new Ambiente(false)), new SottoscrizioniRepository($this->db), $vapid, $orologio);
        self::assertNull($this->push->iscriviPersona(7, $this->http->dispositivo('telefono'), 'Chrome'));
    }

    /** @return list<string> «utente:categoria:attiva» */
    private function righe(): array
    {
        return array_map(static fn (array $r): string => $r['utente_id'] . ':' . $r['categoria'] . ':' . $r['attiva'],
            $this->db->righe('SELECT * FROM push_preferenze ORDER BY utente_id, categoria'));
    }

    private function avvisa(string $categoria): int
    {
        return $this->push->avvisaPersona(7, 'Titolo', 'Corpo', 'https://u/', categoria: $categoria);
    }

    public function testUnaCategoriaSpentaNonArrivaERiaccesaTorna(): void
    {
        self::assertSame([], $this->push->categorieSpente(7), 'senza righe è tutto acceso');

        self::assertNull($this->push->scegliCategoria(7, CategorieAvvisi::EVENTI, false));
        self::assertSame(['eventi'], $this->push->categorieSpente(7));
        self::assertSame(0, $this->avvisa(CategorieAvvisi::EVENTI));
        self::assertSame(1, $this->avvisa(CategorieAvvisi::PRATICHE), 'le altre arrivano');

        self::assertNull($this->push->scegliCategoria(7, CategorieAvvisi::EVENTI, true));
        self::assertSame(['7:eventi:1'], $this->righe(), 'una riga sola per persona e categoria');
        self::assertSame([], $this->push->categorieSpente(7));
        self::assertSame(1, $this->avvisa(CategorieAvvisi::EVENTI));
    }

    public function testSosAssistenzaProvaENomiInventatiNonSiSpengono(): void
    {
        foreach (['sos', 'assistenza', CategorieAvvisi::PROVA, 'inventata', ''] as $categoria) {
            self::assertNotNull($this->push->scegliCategoria(7, $categoria, false), $categoria);
        }
        self::assertSame([], $this->righe());
    }

    public function testLaSceltaDiUnaPersonaNonToccaLeAltre(): void
    {
        self::assertNull($this->push->scegliCategoria(8, CategorieAvvisi::EVENTI, false));
        self::assertNotNull($this->push->scegliCategoria(0, CategorieAvvisi::PRATICHE, false), 'senza una persona non si salva niente');

        self::assertSame(['8:eventi:0'], $this->righe());
        self::assertSame([], $this->push->categorieSpente(7));
        self::assertSame(1, $this->avvisa(CategorieAvvisi::EVENTI));
    }

    public function testLaProvaArrivaAncheConTuttoSpento(): void
    {
        foreach (array_keys(CategorieAvvisi::CATEGORIE) as $categoria) {
            $this->push->scegliCategoria(7, $categoria, false);
        }

        self::assertSame(0, $this->avvisa(CategorieAvvisi::DA_FARE));
        self::assertSame(1, $this->avvisa(CategorieAvvisi::PROVA));
    }

    public function testHaDispositivoGuardaIlRuolo(): void
    {
        self::assertTrue($this->push->haDispositivo(7));
        self::assertFalse($this->push->haDispositivo(7, SottoscrizioniRepository::OPERATORE), 'gli avvisi personali non portano le chat');
        self::assertFalse($this->push->haDispositivo(8));
        $this->push->iscriviOperatore(7, $this->http->dispositivo('computer'), 'Edge');
        self::assertTrue($this->push->haDispositivo(7, SottoscrizioniRepository::OPERATORE));
    }
}
