<?php

declare(strict_types=1);

namespace Tests\Integration\Pubblicazioni;

use App\Core\Database;
use App\Core\Schema\Definizioni;
use App\Core\Schema\Migrazioni;
use App\Pubblicazioni\ImpostazioniPubblicazioni;
use mysqli;
use PHPUnit\Framework\TestCase;

/**
 * Schema v171, su un database tutto suo (usa e getta, con le sole tabelle delle approvazioni): le colonne nuove arrivano insieme alle conversioni dei dati, UNA volta sola.
 * - pubblicazioni_persone: «approvatore» → «direttore» e «inoltro» → «revisore» (in un solo UPDATE, senza scambi a catena) quando si aggiunge «destinatari»;
 * - pubblicazioni: «da_approvare» → «da_decidere» e «da_inoltrare» → «ricevuta» quando si aggiunge «primo_da»;
 * - lanciata di nuovo, la migrazione non cambia niente: un «approvatore» o una richiesta «da_approvare» di dopo non si riconvertono.
 */
final class MigrazioneTreApprovazioniTest extends TestCase
{
    private const DB = 'eventi_prova_migrazione_v171';

    private static ?mysqli $conn = null;
    private Database $db;

    public static function setUpBeforeClass(): void
    {
        mysqli_report(MYSQLI_REPORT_OFF);
        $conn = @new mysqli(getenv('PROVE_DB_HOST') ?: '127.0.0.1', getenv('PROVE_DB_USER') ?: 'root', (string) (getenv('PROVE_DB_PASS') ?: ''));
        self::$conn = $conn->connect_error ? null : $conn;
    }

    protected function setUp(): void
    {
        if (self::$conn === null) {
            self::markTestSkipped('Database di prova non raggiungibile');
        }
        self::$conn->query('DROP DATABASE IF EXISTS `' . self::DB . '`');
        self::$conn->query('CREATE DATABASE `' . self::DB . '` CHARACTER SET utf8mb4');
        self::$conn->select_db(self::DB);
        self::$conn->set_charset('utf8mb4');
        $this->db = Database::per(self::$conn);
    }

    protected function tearDown(): void
    {
        if (self::$conn !== null) {
            self::$conn->query('DROP DATABASE IF EXISTS `' . self::DB . '`');
        }
    }

    /**
     * Un giro della migrazione per queste due tabelle: le stesse definizioni di Definizioni::colonne() e lo stesso ciclo di Migrazioni::aggiungiColonne (la colonna c'è già: niente;
     * manca: ALTER e, solo allora, il suo UPDATE). Migrazioni::aggiorna() intera non si può lanciare qui: parte da uno schema di base (turni, eventi…) che questo database usa e getta non ha.
     */
    private function migra(): bool
    {
        foreach (Definizioni::tabelle() as $nome => $ddl) {
            if (in_array($nome, ['pubblicazioni', 'pubblicazioni_persone'], true) && !self::$conn->query($ddl)) {
                return false;
            }
        }
        foreach (Definizioni::colonne() as $tabella => $colonne) {
            if (!in_array($tabella, ['pubblicazioni', 'pubblicazioni_persone'], true)) {
                continue;
            }
            foreach ($colonne as $colonna => $def) {
                [$alter, $dopo] = is_array($def) ? $def : [$def, null];
                $chk = self::$conn->query("SHOW COLUMNS FROM `$tabella` LIKE '$colonna'");
                if (!$chk) {
                    return false;
                }
                if ($chk->num_rows > 0) {
                    continue;
                }
                if (!self::$conn->query("ALTER TABLE `$tabella` $alter")) {
                    return false;
                }
                if ($dopo !== null) {
                    self::$conn->query($dopo);
                }
            }
        }

        return true;
    }

    /** Riporta le due tabelle com'erano alla v170: senza le colonne nuove, con i ruoli e gli stati di allora. */
    private function tornaAllaV170(): void
    {
        foreach (['destinatari' => 'pubblicazioni_persone', 'primo_da' => 'pubblicazioni', 'primo_il' => 'pubblicazioni', 'rivista_da' => 'pubblicazioni', 'rivista_il' => 'pubblicazioni'] as $colonna => $tabella) {
            $this->assertTrue((bool) self::$conn->query("ALTER TABLE `$tabella` DROP COLUMN `$colonna`"), "$tabella.$colonna");
        }
        $this->db->esegui("INSERT INTO pubblicazioni_persone (ruolo, persona_id, nominativo) VALUES ('approvatore', 'P-1', 'Dario Direttore'), ('inoltro', 'P-2', 'Rita Inoltra'), ('inoltro', 'P-3', 'Ivo Inoltra'), ('ufficio', 'P-4', 'Ugo Ufficio'), ('conoscenza', 'P-5', 'Carla Conosce')");
        $this->db->esegui("INSERT INTO pubblicazioni (utente_id, richiedente, titolo, stato) VALUES (1, 'D', 'In attesa', 'da_approvare'), (1, 'D', 'Da inoltrare', 'da_inoltrare'), (1, 'D', 'Approvata', 'ricevuta'), (1, 'D', 'Lavorata', 'lavorazione'), (1, 'D', 'Respinta', 'respinta'), (1, 'D', 'Altra attesa', 'da_approvare')");
    }

    /** @return array<string, string> titolo => stato */
    private function stati(): array
    {
        return array_column($this->db->righe('SELECT titolo, stato FROM pubblicazioni ORDER BY id'), 'stato', 'titolo');
    }

    /** @return array<string, string> persona_id => ruolo */
    private function ruoli(): array
    {
        return array_column($this->db->righe('SELECT persona_id, ruolo FROM pubblicazioni_persone ORDER BY id'), 'ruolo', 'persona_id');
    }

    public function testLeRigheDiPrimaDiventanoQuelleNuoveUnaVoltaSola(): void
    {
        $this->assertTrue($this->migra(), 'schema nuovo, tutto da zero');
        $this->tornaAllaV170();

        $this->assertTrue($this->migra(), 'primo caricamento della v171');
        $this->assertSame(['P-1' => 'direttore', 'P-2' => 'revisore', 'P-3' => 'revisore', 'P-4' => 'ufficio', 'P-5' => 'conoscenza'], $this->ruoli(), 'chi approvava è il Direttore, chi inoltrava controlla');
        $this->assertSame(
            ['In attesa' => 'da_decidere', 'Da inoltrare' => 'ricevuta', 'Approvata' => 'ricevuta', 'Lavorata' => 'lavorazione', 'Respinta' => 'respinta', 'Altra attesa' => 'da_decidere'],
            $this->stati(),
            'in attesa di chi approvava → in attesa del Direttore; da inoltrare → approvata; gli altri non si toccano'
        );
        $this->assertSame('', $this->db->valore("SELECT destinatari FROM pubblicazioni_persone WHERE persona_id = 'P-1'"), 'il Direttore non ha voci');
        $this->assertNull($this->db->valore('SELECT primo_da FROM pubblicazioni LIMIT 1'));
    }

    public function testLanciataDiNuovoNonCambiaNienteEUnApprovatoreNuovoRestaApprovatore(): void
    {
        $this->assertTrue($this->migra());
        $this->tornaAllaV170();
        $this->assertTrue($this->migra());
        $prima = [$this->ruoli(), $this->stati()];

        // dopo la migrazione: un primo approvatore con le sue voci e una richiesta in attesa del primo approvatore
        $this->db->esegui("INSERT INTO pubblicazioni_persone (ruolo, persona_id, nominativo, destinatari) VALUES ('approvatore', 'P-9', 'Nuovo Primo', 'per_pta')");
        $this->db->esegui("INSERT INTO pubblicazioni (utente_id, richiedente, titolo, stato) VALUES (1, 'D', 'Nuova', 'da_approvare')");

        $this->assertTrue($this->migra(), 'secondo giro');
        $this->assertTrue($this->migra(), 'terzo giro');
        $this->assertSame($prima[0] + ['P-9' => 'approvatore'], $this->ruoli(), 'il vecchio non cambia e il nuovo approvatore NON diventa direttore');
        $this->assertSame($prima[1] + ['Nuova' => 'da_approvare'], $this->stati(), 'la richiesta nuova non diventa «da_decidere»');
        $this->assertSame('per_pta', $this->db->valore("SELECT destinatari FROM pubblicazioni_persone WHERE persona_id = 'P-9'"));
    }

    public function testNuovoDatabaseHaGiaLeColonneENonConvertePiuNiente(): void
    {
        $this->assertTrue($this->migra());
        foreach (['destinatari' => 'pubblicazioni_persone', 'primo_da' => 'pubblicazioni', 'primo_il' => 'pubblicazioni', 'rivista_da' => 'pubblicazioni', 'rivista_il' => 'pubblicazioni'] as $colonna => $tabella) {
            $r = self::$conn->query("SHOW COLUMNS FROM `$tabella` LIKE '$colonna'");
            $this->assertSame(1, $r->num_rows, "$tabella.$colonna");
        }
        $this->assertGreaterThanOrEqual(171, Migrazioni::VERSIONE);
    }

    public function testLaFraseVecchiaDelleNoteOperativeDiventaQuellaNuovaSoloSeCeUguale(): void
    {
        $this->assertTrue((bool) self::$conn->query('CREATE TABLE impostazioni_sistema (id INT PRIMARY KEY, pubblicazioni_note_operative TEXT)'));
        $prima = ImpostazioniPubblicazioni::NOTA_COMPILAZIONE_PRIMA;
        $nuova = ImpostazioniPubblicazioni::NOTA_COMPILAZIONE;
        $this->db->esegui('INSERT INTO impostazioni_sistema (id, pubblicazioni_note_operative) VALUES (1, ?), (2, ?), (3, NULL)', ["Premessa dell'ufficio. $prima Grazie.", 'Un testo scritto tutto dall\'amministratore.']);
        $update = Definizioni::colonne()['pubblicazioni']['rivista_da'][1];

        $this->assertTrue((bool) self::$conn->query($update), 'la migrazione lo lancia una volta, quando aggiunge rivista_da');
        $testi = array_column($this->db->righe('SELECT id, pubblicazioni_note_operative FROM impostazioni_sistema ORDER BY id'), 'pubblicazioni_note_operative', 'id');
        $this->assertSame("Premessa dell'ufficio. $nuova Grazie.", $testi[1], 'solo la frase cambia, il resto del testo resta');
        $this->assertStringNotContainsString('non saranno modificate', $testi[1]);
        $this->assertSame('Un testo scritto tutto dall\'amministratore.', $testi[2], 'un testo riscritto non si tocca');
        $this->assertNull($testi[3]);
    }
}
