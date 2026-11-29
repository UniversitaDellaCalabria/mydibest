<?php

declare(strict_types=1);

namespace Tests\Integration\Attestati;

use App\Attestati\Accesso;
use App\Core\App;
use Tests\Integration\Auth\ProfiliPannelloBase;

/**
 * Chi può vedere attestati, elenco degli studenti e autorizzazione di una prenotazione (Attestati\Accesso e Iscrizioni\AccessoPrenotazione).
 * Profili del pannello: «gestore_area» (ruolo 2) gestisce l'area 10; qui l'utente 31 (ruolo 2) gestisce l'area 12; «attivita» gestisce la sola 100.
 */
final class AccessoTest extends ProfiliPannelloBase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->db->esegui('ALTER TABLE utenti ADD email_personalizzata TINYINT DEFAULT 0, ADD email_verificata_il DATETIME NULL');
        $this->utente('gestore_b', 31, 2);
        $this->db->esegui('UPDATE pagine_eventi SET gestore_utente_id = 31 WHERE id = 12');
        $this->utente('titolare', 30);
        $this->utente('gestore_senza_aree', 32, 3, '3,2');
        $this->db->esegui("INSERT INTO utenti (id, email, ruolo_id, email_personalizzata) VALUES (33, 'scritta@prova.it', 5, 1)");
        $this->db->esegui("INSERT INTO utenti (id, email, ruolo_id) VALUES (34, 'Scritta@Prova.it', 5)");
        App::avvia(self::$conn);
    }

    /** @return array<string, mixed> una prenotazione come la danno le pagine */
    private static function prenotazione(int $area, int $evento, ?int $utente = 30, string $email = 'u30@prova.it'): array
    {
        return ['utente_id' => $utente === null ? null : (string) $utente, 'email' => $email, 'evento_id' => (string) $evento, 'pagina_id' => (string) $area];
    }

    private function accesso(): Accesso
    {
        return App::get(Accesso::class);
    }

    public function testIlGestoreVedeSoloLeSueAree(): void
    {
        $a = self::prenotazione(10, 101);
        $b = self::prenotazione(12, 200);

        self::assertTrue($this->accesso()->puoVedere($a, 3), 'gestore di A, prenotazione di A');
        self::assertTrue($this->accesso()->eStaff($a, 3));
        self::assertFalse($this->accesso()->puoVedere($b, 3), 'gestore di A, prenotazione di B');
        self::assertFalse($this->accesso()->eStaff($b, 3));
        self::assertTrue($this->accesso()->puoVedere($b, 31), 'gestore di B');
        self::assertFalse($this->accesso()->puoVedere($a, 31));
        self::assertFalse($this->accesso()->puoVedere($a, 32), 'il ruolo 2 senza aree non apre niente');
        self::assertFalse($this->accesso()->puoVedere($b, 32));
    }

    public function testChiGestisceUnaSolaAttivita(): void
    {
        self::assertTrue($this->accesso()->eStaff(self::prenotazione(10, 100), 5));
        self::assertFalse($this->accesso()->puoVedere(self::prenotazione(10, 101), 5), 'l\'attività 101 non è fra le sue');
    }

    public function testGliAmministratoriVedonoTutto(): void
    {
        foreach (['admin' => 1, 'admin_secondario' => 2] as $profilo => $uid) {
            foreach ([self::prenotazione(10, 100), self::prenotazione(12, 200), self::prenotazione(0, 0)] as $p) {
                self::assertTrue($this->accesso()->eStaff($p, $uid), $profilo);
                self::assertTrue($this->accesso()->puoVedere($p, $uid), $profilo);
            }
        }
    }

    public function testIlTitolareVedeLaSuaMaNonEStaff(): void
    {
        $p = self::prenotazione(12, 200);
        self::assertTrue($this->accesso()->puoVedere($p, 30), 'per id');
        self::assertFalse($this->accesso()->eStaff($p, 30));

        $perEmail = self::prenotazione(12, 200, null, 'scritta@prova.it');
        self::assertTrue($this->accesso()->puoVedere($perEmail, 34), 'per email verificata');
        self::assertFalse($this->accesso()->puoVedere($perEmail, 33), 'email scritta a mano e non confermata');
    }

    public function testChiNonCEntraNonVede(): void
    {
        $p = self::prenotazione(10, 100);
        self::assertFalse($this->accesso()->puoVedere($p, 4), 'un altro docente');
        self::assertFalse($this->accesso()->puoVedere($p, 0), 'non collegato');
        self::assertFalse($this->accesso()->puoVedere($p, 999), 'account che non c\'è più');
        self::assertFalse($this->accesso()->puoVedere(self::prenotazione(0, 0), 3), 'senza area: solo gli amministratori');
    }

    public function testChiPerdeIlRuoloNonAspettaIlProssimoAccesso(): void
    {
        $p = self::prenotazione(12, 200);
        self::assertTrue($this->accesso()->eStaff($p, 1));

        $this->db->esegui('UPDATE utenti SET ruolo_id = 3 WHERE id = 1');
        App::avvia(self::$conn);

        self::assertFalse($this->accesso()->eStaff($p, 1));
    }
}
