<?php

declare(strict_types=1);

namespace Tests\Integration\Portale;

use App\Auth\Csrf;
use App\Auth\Sessione;
use App\Core\Container;
use App\Core\Database;
use App\Core\Orologio;
use App\Http\Avvisi;
use App\Http\ControlloAccesso;
use App\Http\Nucleo;
use App\Http\Richiesta;
use App\Http\Risposta;
use App\Http\Rotta;
use App\Portale\Instradamento\Rotte;
use App\Portale\Pagine\PaginaAppChiSono;
use Tests\Doppi\AuthSessioneInMemoria;
use Tests\Doppi\OrologioFisso;
use Tests\Integration\DatabaseDiProva;

/** API dell'app Android «chi sono» (GET api/app/v1/chi-sono): nome, ruoli, numeri per la barra e token per le azioni. */
final class PaginaAppChiSonoTest extends DatabaseDiProva
{
    private const ORA = '2026-12-13 10:00:00';

    private AuthSessioneInMemoria $sessione;
    private Container $c;

    protected function tabelle(): array
    {
        return [
            'utenti' => "CREATE TABLE utenti (id INT PRIMARY KEY, nome VARCHAR(80) DEFAULT '', cognome VARCHAR(80) DEFAULT '', email VARCHAR(150) DEFAULT '', ruolo_id INT DEFAULT 5, ruoli_secondari VARCHAR(100) DEFAULT '')",
            'ruoli' => 'CREATE TABLE ruoli (id INT PRIMARY KEY, nome VARCHAR(100))',
            'avvisi_ricevuti' => self::tabellaVera('avvisi_ricevuti'),
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->esegui("INSERT INTO ruoli (id, nome) VALUES (2, 'Gestore Prenotazioni'), (3, 'Studenti')");
        $this->db->esegui("INSERT INTO utenti (id, nome, cognome, email, ruolo_id, ruoli_secondari) VALUES (7, 'Ada', 'Verdi', 'ada@unical.it', 3, '2')");

        $this->sessione = new AuthSessioneInMemoria();
        $this->c = new Container();
        $this->c->istanza(Container::class, $this->c);
        \App\Auth\Registrazione::registra($this->c);
        // dopo registra(): set() butta via le istanze messe prima
        $this->c->istanza(Database::class, $this->db);
        $this->c->istanza(Sessione::class, $this->sessione);
        $this->c->istanza(Orologio::class, new OrologioFisso(self::ORA));
    }

    private function chiedi(string $metodo = 'GET'): Risposta
    {
        return ($this->c->get(PaginaAppChiSono::class))(Richiesta::finta($metodo, '/mydibest/api/app/v1/chi-sono'));
    }

    /** Il numero «Da fare» già calcolato dalle pagine e tenuto in sessione (App\Portale\ContatoreDaFare): l'API mostra lo stesso. */
    private function entrata(int $daFare = 4): void
    {
        $this->sessione->scrivi('utente_id', 7);
        $this->sessione->scrivi('da_fare_contatore', ['utente' => 7, 'ora' => (new OrologioFisso(self::ORA))->adesso()->getTimestamp() - 10, 'n' => $daFare]);
    }

    /** @return array<string, mixed> */
    private static function dati(Risposta $r): array
    {
        return json_decode($r->corpo(), true, 8, JSON_THROW_ON_ERROR);
    }

    public function testSenzaAccessoRisponde401ESenzaDati(): void
    {
        $r = $this->chiedi();

        self::assertSame(401, $r->codice());
        self::assertStringStartsWith('application/json', (string) $r->intestazione('content-type'));
        self::assertSame(['ok' => false, 'errore' => 'Non sei collegato.'], self::dati($r));
    }

    public function testUnAccountCancellatoNonEPiuCollegato(): void
    {
        $this->sessione->scrivi('utente_id', 999);

        self::assertSame(401, $this->chiedi()->codice());
    }

    public function testDiceNomeRuoliNumeriEToken(): void
    {
        $this->entrata(4);
        $this->db->esegui("INSERT INTO avvisi_ricevuti (utente_id, titolo, creato_il, letto_il) VALUES (7, 'a', NOW(), NULL), (7, 'b', NOW(), NULL), (7, 'c', NOW(), NOW()), (8, 'd', NOW(), NULL)");

        $r = $this->chiedi();
        $d = self::dati($r);

        self::assertSame(200, $r->codice());
        self::assertTrue($d['ok']);
        self::assertSame('Ada Verdi', $d['nome']);
        self::assertEqualsCanonicalizing(['studenti', 'gestore prenotazioni'], $d['ruoli']);
        self::assertSame(4, $d['da_fare']);
        self::assertSame(2, $d['notifiche_non_lette'], 'solo le proprie e non lette');
        self::assertSame($this->sessione->leggi('csrf_token'), $d['csrf']);
        self::assertNotSame('', $d['csrf']);
    }

    public function testSoloLettura(): void
    {
        $this->entrata();

        self::assertSame(405, $this->chiedi('DELETE')->codice());
    }

    public function testIlNucleoLaTrovaAllIndirizzoConLaVersioneEFermaIPostSenzaToken(): void
    {
        $richiesta = Richiesta::finta('POST', '/mydibest/api/app/v1/chi-sono', cartella: '/mydibest');
        $rotta = Nucleo::rottaDi(Rotte::elenco(), $richiesta);
        self::assertSame(PaginaAppChiSono::class, $rotta?->pagina);

        $this->entrata();
        $nucleo = new Nucleo($this->c, Rotte::elenco(), new class implements ControlloAccesso {
            public function verifica(Rotta $rotta, Richiesta $richiesta): bool|Risposta
            {
                return true;
            }
        }, $this->c->get(Csrf::class), new class implements Avvisi {
            public function html(): string
            {
                return '';
            }
        }, RADICE_SITO);

        self::assertSame(403, $nucleo->servi($richiesta)->codice());
    }
}
