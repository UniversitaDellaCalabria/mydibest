<?php

declare(strict_types=1);

namespace Tests\Integration\Auth\Passkey;

use App\Auth\Passkey\Gettone;
use App\Auth\Passkey\PasskeyRepository;
use App\Auth\Passkey\SessioniRicordateRepository;
use App\Core\Schema\Definizioni;
use Tests\Integration\DatabaseDiProva;

/** Le tabelle di «Resta collegato» come sono nello schema vero (v174) e le due letture e scritture che le riguardano. */
final class ArchivioPasskeyTest extends DatabaseDiProva
{
    protected function tabelle(): array
    {
        return [
            'utenti' => 'CREATE TABLE utenti (id INT AUTO_INCREMENT PRIMARY KEY)',
            'passkey' => self::tabellaVera('passkey'),
            'sessioni_ricordate' => self::tabellaVera('sessioni_ricordate'),
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->allineaColonne(); // passkey_handle su utenti, come la mette la migrazione
        $this->db->esegui('INSERT INTO utenti (id) VALUES (1), (2)');
    }

    public function testIlNumeroDellaPersonaNasceUnaVoltaENonELIdDelDatabase(): void
    {
        $r = new PasskeyRepository($this->db);

        $primo = $r->handle(1);

        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $primo);
        self::assertSame($primo, $r->handle(1), 'resta lo stesso');
        self::assertNotSame($primo, $r->handle(2));
    }

    public function testLIdentificativoDistingueMaiuscoleEMinuscoleENonSiRegistraDueVolte(): void
    {
        $r = new PasskeyRepository($this->db);

        self::assertGreaterThan(0, $r->crea(1, 'AbC123', 'chiave', 0, 'telefono', '2026-12-12 10:00:00'));
        self::assertSame(0, $r->crea(2, 'AbC123', 'altra', 0, 'telefono', '2026-12-12 10:00:00'), 'di un altro non si ruba');
        self::assertGreaterThan(0, $r->crea(1, 'abc123', 'chiave', 0, 'telefono', '2026-12-12 10:00:00'), 'è un identificativo diverso');
        self::assertNull($r->perCredenziale('ABC123'));
        self::assertCount(2, $r->diUtente(1));
        $r->eliminaDiUtente(1);
        self::assertSame([], $r->diUtente(1));
    }

    public function testRinnovareInvalidaIlVecchioELasciaLaScadenza(): void
    {
        $s = new SessioniRicordateRepository($this->db);
        $vecchio = Gettone::impronta(Gettone::nuovo());
        $nuovo = Gettone::impronta(Gettone::nuovo());
        $id = $s->crea(1, $vecchio, 7, '2026-12-12 10:00:00', '2027-12-12 10:00:00', 'telefono');

        self::assertTrue($s->rinnova($id, $vecchio, $nuovo, '2027-01-01 09:00:00'));

        self::assertNull($s->perImpronta($vecchio));
        self::assertSame('2027-12-12 10:00:00', $s->perImpronta($nuovo)['scade_il']);
        self::assertSame('2027-01-01 09:00:00', $s->perImpronta($nuovo)['ultimo_uso_il']);
        self::assertFalse($s->rinnova($id, $vecchio, Gettone::impronta(Gettone::nuovo()), '2027-01-02 09:00:00'), 'il vecchio non si usa due volte');
    }

    public function testITelefoniScadutiNonSiElencanoESiTolgono(): void
    {
        $s = new SessioniRicordateRepository($this->db);
        $s->crea(1, str_repeat('a', 64), 1, '2025-01-01 10:00:00', '2026-01-01 10:00:00', 'vecchio');
        $s->crea(1, str_repeat('b', 64), 2, '2026-12-01 10:00:00', '2027-12-01 10:00:00', 'nuovo');
        $s->crea(2, str_repeat('c', 64), 3, '2026-12-01 10:00:00', '2027-12-01 10:00:00', 'di un altro');

        self::assertSame(['nuovo'], array_column($s->diUtente(1, '2026-12-12 10:00:00'), 'agente'));

        $s->eliminaScadute(1, '2026-12-12 10:00:00');
        self::assertSame(2, (int) $this->db->valore('SELECT COUNT(*) FROM sessioni_ricordate'));
    }

    public function testLeModificheAiDatabaseDiPrimaSonoScritte(): void
    {
        self::assertArrayHasKey('passkey_handle', Definizioni::colonne()['utenti']);
        $tipo = array_values(array_filter(Definizioni::tipi(), static fn (array $t): bool => $t[0] === 'log_accessi' && $t[1] === 'tipo'));
        self::assertCount(1, $tipo);
        self::assertTrue($tipo[0][2]('varchar(20)'));
        self::assertFalse($tipo[0][2]('varchar(40)'));
        // l'ALTER gira davvero su una tabella com'era
        $this->db->comando('DROP TABLE IF EXISTS log_accessi');
        $this->db->comando("CREATE TABLE log_accessi (id INT AUTO_INCREMENT PRIMARY KEY, tipo VARCHAR(20) DEFAULT 'sso')");
        self::assertNotFalse($this->db->comando('ALTER TABLE log_accessi ' . $tipo[0][3]));
        $this->db->esegui('INSERT INTO log_accessi (tipo) VALUES (?)', ["rientro dall'app con passkey"]);
        self::assertSame("rientro dall'app con passkey", $this->db->valore('SELECT tipo FROM log_accessi'));
        $this->db->comando('DROP TABLE log_accessi');
    }
}
