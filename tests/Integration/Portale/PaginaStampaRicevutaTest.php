<?php

declare(strict_types=1);

namespace Tests\Integration\Portale;

use App\Auth\LimiteRichieste;
use App\Auth\UtenteRepository;
use App\Core\App;
use App\Core\IndirizzoClient;
use App\Core\Sito;
use App\Http\Richiesta;
use App\Http\Risposta;
use App\Iscrizioni\AccessoPrenotazione;
use App\Iscrizioni\PrenotazioneRepository;
use App\Portale\Instradamento\SincronizzaAccesso;
use App\Portale\Pagine\PaginaStampaRicevuta;
use Tests\Doppi\AuthSessioneInMemoria;
use Tests\Integration\Auth\ProfiliPannelloBase;

/**
 * stampa_ricevuta.php: chi vede una ricevuta per numero (?id=) e il limite ai codici sbagliati. L'area A è la 10 (gestita da 3, ruolo 2),
 * l'area B è la 12; la prenotazione 1 è di A, la 2 di B, tutte e due del titolare 30. Con il codice giusto la ricevuta si apre a chiunque.
 */
final class PaginaStampaRicevutaTest extends ProfiliPannelloBase
{
    private const NEGATO = 'Accesso non autorizzato a questa ricevuta.';

    private AuthSessioneInMemoria $sessione;

    protected function tabelle(): array
    {
        return parent::tabelle() + [
            'turni' => 'CREATE TABLE turni (id INT PRIMARY KEY, evento_id INT, nome_turno VARCHAR(80) DEFAULT \'\', data_turno DATE NULL, orario_inizio TIME NULL, orario_fine TIME NULL)',
            'prenotazioni' => "CREATE TABLE prenotazioni (id INT PRIMARY KEY, turno_id INT, utente_id INT NULL, codice_prenotazione VARCHAR(50), nome VARCHAR(80) DEFAULT '', cognome VARCHAR(80) DEFAULT '',
                email VARCHAR(150) DEFAULT '', matricola VARCHAR(50) DEFAULT '', stato VARCHAR(20) DEFAULT 'confermata', num_posti INT DEFAULT 1, dati_custom_json TEXT NULL)",
            'configurazione_portale' => "CREATE TABLE configurazione_portale (id INT PRIMARY KEY, logo_path VARCHAR(200) DEFAULT '', nome_portale VARCHAR(150) DEFAULT '', sottotitolo_portale VARCHAR(200) DEFAULT '')",
            'rate_limit_attempts' => self::tabellaVera('rate_limit_attempts'),
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->esegui("ALTER TABLE utenti ADD email_personalizzata TINYINT DEFAULT 0, ADD email_verificata_il DATETIME NULL,
            ADD matricola VARCHAR(50) DEFAULT '', ADD matricola_studente VARCHAR(50) DEFAULT '', ADD matricola_dipendente VARCHAR(50) DEFAULT ''");
        $this->db->esegui("ALTER TABLE eventi ADD luogo VARCHAR(150) DEFAULT '', ADD richiede_prenotazione TINYINT DEFAULT 1");
        $this->db->esegui("ALTER TABLE pagine_eventi ADD colore_primario VARCHAR(20) DEFAULT ''");
        $this->db->esegui('INSERT INTO configurazione_portale (id) VALUES (1)');
        $this->db->esegui("INSERT INTO eventi (id, pagina_id, titolo) VALUES (200, 12, 'Evento di B')");
        $this->db->esegui('INSERT INTO turni (id, evento_id) VALUES (1, 100), (2, 200)');
        $this->utente('titolare', 30);
        $this->db->esegui("INSERT INTO prenotazioni (id, turno_id, utente_id, codice_prenotazione, email) VALUES (1, 1, 30, 'COD-AREA-A', 'u30@prova.it'), (2, 2, 30, 'COD-AREA-B', 'u30@prova.it')");
        $this->sessione = new AuthSessioneInMemoria();
    }

    /** @param array<string, string|int> $query */
    private function apri(?int $utente, array $query, array $sessione = []): Risposta
    {
        App::avvia(self::$conn); // nessuna memoria dei permessi della richiesta di prima
        $this->sessione->dati = ($utente === null ? [] : ['utente_id' => $utente]) + $sessione;
        $pagina = new PaginaStampaRicevuta(
            App::get(PrenotazioneRepository::class),
            App::get(LimiteRichieste::class),
            $this->sessione,
            App::get(IndirizzoClient::class),
            new Sito(RADICE_SITO, 'https://portale.test/mydibest'),
            App::get(SincronizzaAccesso::class),
            App::get(UtenteRepository::class),
            App::get(AccessoPrenotazione::class),
        );

        return $pagina(Richiesta::finta('GET', '/stampa_ricevuta.php', $query));
    }

    private function vede(Risposta $r, string $codice): bool
    {
        return $r->codice() === 200 && str_contains($r->corpo(), $codice);
    }

    public function testIlGestoreVedeSoloLeRicevuteDelleSueAree(): void
    {
        self::assertTrue($this->vede($this->apri(3, ['id' => 1]), 'COD-AREA-A'), 'area A');
        self::assertSame(self::NEGATO, $this->apri(3, ['id' => 2])->corpo(), 'area B');
        // il ruolo scritto in sessione non conta
        self::assertSame(self::NEGATO, $this->apri(4, ['id' => 1], ['utente_ruolo_id' => 2, 'utente_ruoli_secondari' => '1,2'])->corpo());
    }

    public function testAmministratoreETitolareVedono(): void
    {
        foreach ([1, 2, 30] as $uid) {
            self::assertTrue($this->vede($this->apri($uid, ['id' => 1]), 'COD-AREA-A'), "utente $uid");
            self::assertTrue($this->vede($this->apri($uid, ['id' => 2]), 'COD-AREA-B'), "utente $uid");
        }
        self::assertSame(self::NEGATO, $this->apri(null, ['id' => 1])->corpo(), 'senza accesso e senza codice');
    }

    public function testConIlCodiceGiustoSiApreAChiunque(): void
    {
        self::assertTrue($this->vede($this->apri(null, ['code' => 'COD-AREA-B']), 'COD-AREA-B'));
        self::assertTrue($this->vede($this->apri(3, ['code' => 'COD-AREA-B']), 'COD-AREA-B'));
    }

    public function testIlLimiteDeiCodiciSbagliatiValePerTuttiTrannedGliAmministratori(): void
    {
        for ($i = 0; $i < 20; $i++) {
            self::assertSame(200, $this->apri(3, ['code' => "SBAGLIATO-$i"])->codice());
        }
        self::assertSame(429, $this->apri(3, ['code' => 'COD-AREA-A'])->codice(), 'anche il gestore');
        self::assertSame(429, $this->apri(null, ['code' => 'COD-AREA-A'])->codice());
        self::assertSame(200, $this->apri(1, ['code' => 'COD-AREA-A'])->codice(), 'l\'amministratore no');
    }

    public function testAncheICodiciProvatiSuUnNumeroDiRicevutaContano(): void
    {
        for ($i = 0; $i < 20; $i++) {
            self::assertSame(self::NEGATO, $this->apri(null, ['id' => 1, 'code' => "SBAGLIATO-$i"])->corpo());
        }
        self::assertSame(429, $this->apri(null, ['id' => 1, 'code' => 'COD-AREA-A'])->codice());
    }
}
