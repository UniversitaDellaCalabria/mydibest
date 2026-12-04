<?php

declare(strict_types=1);

namespace Tests\Integration\Portale;

use App\Auth\Abilitazioni\ServizioAbilitazioni;
use App\Auth\PermessiFabbrica;
use App\Auth\UtenteRepository;
use App\Core\App;
use App\Portale\Area\AreeGestite;
use App\Portale\IngressoPannello;
use Tests\Doppi\AuthSessioneInMemoria;
use Tests\Integration\Auth\ProfiliPannelloBase;

/**
 * Il link «Pannello Gestori» del menu del sito per chi è abilitato senza il gruppo «Gestori» (App\Portale\IngressoPannello).
 * Profili di ProfiliPannelloBase: 4 docente senza nulla, 5 solo un'attività, 11 modulo Didattica; nessuno dei tre è nel gruppo 2.
 */
final class IngressoPannelloTest extends ProfiliPannelloBase
{
    private AuthSessioneInMemoria $sessione;

    private function ingresso(): IngressoPannello
    {
        return new IngressoPannello(
            $this->sessione,
            App::get(UtenteRepository::class),
            App::get(ServizioAbilitazioni::class),
            App::get(AreeGestite::class),
            App::get(PermessiFabbrica::class),
        );
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->sessione = new AuthSessioneInMemoria();
    }

    public function testChiEAbilitatoSenzaGruppoLoVedeELoStudenteNo(): void
    {
        $this->assertTrue($this->ingresso()->aperto(11, 1000), 'modulo Didattica');
        $this->sessione->dati = [];
        $this->assertTrue($this->ingresso()->aperto(5, 1000), 'una sola attività');
        $this->sessione->dati = [];
        $this->utente('studente', 40);
        $this->assertFalse($this->ingresso()->aperto(40, 1000), 'studente');
        $this->sessione->dati = [];
        $this->assertFalse($this->ingresso()->aperto(999, 1000), 'account che non c\'è');
    }

    public function testUnAltroUtenteNellaStessaSessioneSiRicalcola(): void
    {
        $this->assertTrue($this->ingresso()->aperto(11, 1000));
        $this->assertFalse($this->ingresso()->aperto(4, 1001), 'con «Entra come» la sessione cambia persona');
        $this->assertTrue($this->ingresso()->aperto(11, 1002));
    }

    public function testLaRispostaRestaDieciMinuti(): void
    {
        $this->assertFalse($this->ingresso()->aperto(4, 1000));
        $this->ambito(4, 'modulo_forms');
        App::avvia(self::$conn); // via le memorie della richiesta di prima

        $this->assertFalse($this->ingresso()->aperto(4, 1000 + IngressoPannello::DURATA - 1), 'ancora la risposta in sessione');
        $this->assertTrue($this->ingresso()->aperto(4, 1000 + IngressoPannello::DURATA), 'scaduta: si ricalcola');
    }
}
