<?php

declare(strict_types=1);

namespace Tests\Integration\Portale;

use App\Auth\UtenteRepository;
use App\Core\App;
use App\Core\Sito;
use App\Http\Richiesta;
use App\Http\Risposta;
use App\Iscrizioni\AccessoPrenotazione;
use App\Iscrizioni\Allegati;
use App\Iscrizioni\PrenotazioneRepository;
use App\Portale\Instradamento\SincronizzaAccesso;
use App\Portale\Pagine\PaginaAllegatoPrenotazione;
use Tests\Doppi\AuthSessioneInMemoria;
use Tests\Integration\Auth\ProfiliPannelloBase;

/**
 * allegato_prenotazione.php: chi può aprire il file caricato in un modulo di prenotazione. Usa i profili del pannello (area 10, attività 100
 * e 101; il profilo «attivita» gestisce solo la 100) e una cartella degli allegati in una radice temporanea.
 */
final class PaginaAllegatoPrenotazioneTest extends ProfiliPannelloBase
{
    private const FILE = '0123456789abcdef0123456789abcdef.pdf';
    private const VECCHIO = 'allegato_1788445879_1394.pdf';

    private string $radice = '';
    private AuthSessioneInMemoria $sessione;

    protected function tabelle(): array
    {
        return parent::tabelle() + [
            'turni' => 'CREATE TABLE turni (id INT PRIMARY KEY, evento_id INT)',
            'prenotazioni' => "CREATE TABLE prenotazioni (id INT AUTO_INCREMENT PRIMARY KEY, turno_id INT, utente_id INT NULL, email VARCHAR(150) DEFAULT '', dati_custom_json TEXT NULL)",
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->esegui('ALTER TABLE utenti ADD email_personalizzata TINYINT DEFAULT 0, ADD email_verificata_il DATETIME NULL');
        // 30 = titolare; 31 = ha scritto a mano l'email del titolare e non l'ha confermata; 32 = stessa email, verificata dal login
        $this->utente('titolare', 30);
        $this->db->esegui("INSERT INTO utenti (id, email, ruolo_id, email_personalizzata) VALUES (31, 'ospite@prova.it', 5, 1)");
        $this->db->esegui("INSERT INTO utenti (id, email, ruolo_id) VALUES (32, 'Ospite@Prova.it', 5)");
        $this->db->esegui('INSERT INTO turni (id, evento_id) VALUES (1, 100), (2, 101)');
        // come le salva il portale: nel JSON le barre sono «\/» e più file stanno nella stessa voce
        $this->prenotazione(1, 30, 'u30@prova.it', ['classe' => '1A', 'file_1' => Allegati::CARTELLA . self::FILE . ', ' . Allegati::CARTELLA . self::VECCHIO]);
        $this->prenotazione(2, null, 'ospite@prova.it', ['file_1' => Allegati::CARTELLA . 'ospite.docx']);

        $this->radice = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'allegati_' . bin2hex(random_bytes(4));
        mkdir($this->radice . '/' . Allegati::CARTELLA, 0777, true);
        foreach ([self::FILE, self::VECCHIO, 'ospite.docx', 'orfano.pdf'] as $f) {
            file_put_contents($this->radice . '/' . Allegati::CARTELLA . $f, 'contenuto di prova');
        }
        $this->sessione = new AuthSessioneInMemoria();
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->radice . '/' . Allegati::CARTELLA . '*') ?: []);
        foreach ([$this->radice . '/' . Allegati::CARTELLA, $this->radice . '/uploads', $this->radice] as $cartella) {
            @rmdir($cartella);
        }
        parent::tearDown();
    }

    /** @param array<string, string> $dati */
    private function prenotazione(int $turno, ?int $utente, string $email, array $dati): void
    {
        $this->db->esegui('INSERT INTO prenotazioni (turno_id, utente_id, email, dati_custom_json) VALUES (?, ?, ?, ?)', [$turno, $utente, $email, (string) json_encode($dati)]);
    }

    private function apri(?int $utente, string $nome = self::FILE): Risposta
    {
        App::avvia(self::$conn); // nessuna memoria dei permessi della richiesta di prima
        $this->sessione->dati = $utente === null ? [] : ['utente_id' => $utente];
        $pagina = new PaginaAllegatoPrenotazione(
            App::get(PrenotazioneRepository::class),
            App::get(UtenteRepository::class),
            App::get(AccessoPrenotazione::class),
            $this->sessione,
            new Sito($this->radice, 'https://portale.test/mydibest'),
            App::get(SincronizzaAccesso::class),
        );

        return $pagina(Richiesta::finta('GET', '/allegato_prenotazione.php', ['f' => $nome]));
    }

    public function testSenzaAccessoSiVaAlLoginEPoiSiTornaQui(): void
    {
        $r = $this->apri(null);

        self::assertSame(302, $r->codice());
        self::assertSame('saml_login.php?redirect=' . urlencode('allegato_prenotazione.php?f=' . self::FILE), $r->intestazione('Location'));
    }

    public function testIlTitolareApreIlFile(): void
    {
        $r = $this->apri(30);

        self::assertSame(200, $r->codice());
        self::assertSame('application/pdf', $r->intestazione('Content-Type'));
        self::assertSame('inline; filename="' . self::FILE . '"', $r->intestazione('Content-Disposition'));
        self::assertSame('nosniff', $r->intestazione('X-Content-Type-Options'));
        self::assertSame(realpath($this->radice . '/' . Allegati::CARTELLA . self::FILE), $r->percorsoFile());
        self::assertSame(200, $this->apri(30, self::VECCHIO)->codice(), 'anche i file con il nome vecchio, e il secondo di una voce');
    }

    public function testContaSoloLEmailVerificata(): void
    {
        self::assertSame(404, $this->apri(31, 'ospite.docx')->codice(), 'email scritta a mano e non confermata');
        $r = $this->apri(32, 'ospite.docx');
        self::assertSame(200, $r->codice());
        self::assertStringStartsWith('attachment;', (string) $r->intestazione('Content-Disposition'), 'un documento Word si scarica');
    }

    public function testAmministratoriEGestoriDegliIscrittiAprono(): void
    {
        foreach (['admin' => 1, 'admin_secondario' => 2, 'gestore_area' => 3, 'attivita' => 5, 'perimetro_eventi' => 6] as $profilo => $uid) {
            self::assertSame(200, $this->apri($uid)->codice(), $profilo);
        }
        // l'attività 101 non è fra le sue
        self::assertSame(404, $this->apri(5, 'ospite.docx')->codice());
        self::assertSame(200, $this->apri(3, 'ospite.docx')->codice());
    }

    public function testAGliAltriIlFileNonEsiste(): void
    {
        foreach (['docente' => 4, 'perimetro_progetti' => 7, 'modulo_didattica' => 11, 'modulo_forms' => 19] as $profilo => $uid) {
            $r = $this->apri($uid);
            self::assertSame([404, 'File non trovato.'], [$r->codice(), $r->corpo()], $profilo);
        }
        self::assertSame(404, $this->apri(1, 'orfano.pdf')->codice(), 'un file che nessuna prenotazione nomina');
        self::assertSame(404, $this->apri(30, 'abcdef.pdf')->codice(), 'un pezzo del nome non basta');
    }

    public function testINomiNonValidiSonoRifiutati(): void
    {
        foreach (['../' . self::FILE, '..', 'a..pdf', 'sotto/' . self::FILE, 'a b.pdf', self::FILE . "\n", ''] as $nome) {
            self::assertSame(404, $this->apri(1, $nome)->codice(), var_export($nome, true));
            self::assertSame(404, $this->apri(null, $nome)->codice(), 'niente rimando al login per un nome che non può esistere');
        }
    }
}
