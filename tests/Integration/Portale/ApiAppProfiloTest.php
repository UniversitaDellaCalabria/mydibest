<?php

declare(strict_types=1);

namespace Tests\Integration\Portale;

use App\Assistenza\Push\ServizioPush;
use App\Assistenza\Push\SottoscrizioniRepository;
use App\Auth\Csrf;
use App\Auth\Passkey\CookieRientro;
use App\Auth\Passkey\Gettone;
use App\Auth\Passkey\TelefoniCollegati;
use App\Auth\Saml\CollegamentoAnagrafe;
use App\Auth\Sessione;
use App\Auth\SimulazioneAccesso;
use App\Core\Ambiente;
use App\Anagrafi\ClientApiAteneo;
use App\Assistenza\Push\ClienteHttp;
use App\Core\Config;
use App\Core\Container;
use App\Core\Database;
use App\Core\IndirizzoClient;
use App\Core\Orologio;
use App\Core\Schema\Definizioni;
use App\Core\Sito;
use App\Http\ControlloAccesso;
use App\Http\Nucleo;
use App\Http\Richiesta;
use App\Http\Risposta;
use App\Http\Rotta;
use App\Portale\Instradamento\Rotte;
use App\Portale\Pagine\PaginaAppProfilo;
use Tests\Doppi\AnagrafiClientApiFinto;
use Tests\Doppi\AuthSessioneInMemoria;
use Tests\Doppi\ClientFinto;
use Tests\Doppi\CookieRientroFinto;
use Tests\Doppi\OrologioFisso;
use Tests\Doppi\ServizioPushFinto;
use Tests\Integration\DatabaseDiProva;

/**
 * API dell'app per la schermata «Profilo» (api/app/v1/profilo), con MariaDB: 1 è l'amministratore (e operatore dell'assistenza), 2 una persona qualunque.
 */
final class ApiAppProfiloTest extends DatabaseDiProva
{
    private Container $c;
    private AuthSessioneInMemoria $sessione;
    private CookieRientroFinto $cookie;

    protected function tabelle(): array
    {
        $t = Definizioni::tabelle();
        $sos = array_filter($t, static fn (string $nome): bool => str_starts_with($nome, 'sos_'), ARRAY_FILTER_USE_KEY);

        return $sos + [
            'utenti' => "CREATE TABLE utenti (id INT PRIMARY KEY, codice_fiscale VARCHAR(20) DEFAULT '', nome VARCHAR(80) DEFAULT '', cognome VARCHAR(80) DEFAULT '', email VARCHAR(150) NULL,
                ruolo_id INT DEFAULT 5, ruoli_secondari VARCHAR(100) DEFAULT '', matricola_studente VARCHAR(30) DEFAULT '', matricola_dipendente VARCHAR(30) DEFAULT '',
                email_personalizzata TINYINT DEFAULT 0, email_verificata_il DATETIME NULL, persona_id VARCHAR(80) NULL)",
            'ruoli' => 'CREATE TABLE ruoli (id INT PRIMARY KEY, nome VARCHAR(50))',
            'personale_ateneo' => $t['personale_ateneo'],
            'personale_modifiche' => $t['personale_modifiche'],
            'passkey' => $t['passkey'],
            'sessioni_ricordate' => $t['sessioni_ricordate'],
            'push_sottoscrizioni' => $t['push_sottoscrizioni'],
            'push_preferenze' => $t['push_preferenze'],
            'uffici' => $t['uffici'],
            'uffici_persone' => $t['uffici_persone'],
            'rate_limit_attempts' => $t['rate_limit_attempts'],
            'configurazione_portale' => "CREATE TABLE configurazione_portale (id INT PRIMARY KEY, url_accessibilita VARCHAR(500) DEFAULT '')",
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->allineaColonne();
        $this->db->esegui("INSERT INTO utenti (id, nome, cognome, email, ruolo_id, ruoli_secondari, matricola_dipendente) VALUES
            (1, 'Anna', 'Admin', 'anna@unical.it', 1, '', '012345'), (2, 'Bruno', 'Bianchi', 'bruno@unical.it', 5, '3', '')");
        $this->db->esegui("INSERT INTO configurazione_portale (id, url_accessibilita) VALUES (1, 'https://form.agid.gov.it/view/prova')");

        $this->sessione = new AuthSessioneInMemoria();
        $this->cookie = new CookieRientroFinto();
        $c = new Container();
        $c->istanza(Container::class, $c);
        $c->istanza(Database::class, $this->db);
        $c->istanza(Sessione::class, $this->sessione);
        $c->istanza(Orologio::class, new OrologioFisso('2026-12-14 10:00:00'));
        $c->istanza(IndirizzoClient::class, new ClientFinto());
        $c->istanza(Sito::class, new Sito(dirname(__DIR__, 3), 'https://portale.test/eventi'));
        $c->istanza(CookieRientro::class, $this->cookie);
        // chiavi finte della lunghezza giusta: le notifiche risultano attive, qui non parte niente
        $c->istanza(Config::class, new Config(['PUSH_VAPID_PUBLIC' => rtrim(strtr(base64_encode(str_repeat('p', 65)), '+/', '-_'), '='), 'PUSH_VAPID_PRIVATE' => rtrim(strtr(base64_encode(str_repeat('s', 32)), '+/', '-_'), '=')]));
        $c->istanza(ClienteHttp::class, new ServizioPushFinto());
        $c->istanza(Ambiente::class, new Ambiente(false));
        $c->istanza(CollegamentoAnagrafe::class, new class () implements CollegamentoAnagrafe {
            public function collega(int $utenteId, string $emailSso): ?string
            {
                return null;
            }
        });
        $c->istanza(ClientApiAteneo::class, new AnagrafiClientApiFinto());
        $this->c = $c;
    }

    /** @return array{0: int, 1: array<string, mixed>} codice e corpo */
    private function chiama(?int $utente, string $metodo = 'GET', array $post = []): array
    {
        $this->sessione->dati = $utente === null ? [] : ['utente_id' => $utente] + array_diff_key($this->sessione->dati, ['utente_id' => 1]);
        $r = $this->c->get(PaginaAppProfilo::class)(Richiesta::finta($metodo, '/api/app/v1/profilo', [], $post));

        return [$r->codice(), (array) json_decode($r->corpo(), true)];
    }

    private function push(): ServizioPush
    {
        return $this->c->get(ServizioPush::class);
    }

    /** Un telefono collegato di quella persona, con la sua passkey. Ritorna l'id del collegamento. */
    private function telefono(int $utente, string $modello, string $gettone = ''): int
    {
        $this->db->esegui("INSERT INTO passkey (utente_id, credential_id, chiave_pubblica, creata_il) VALUES (?, ?, 'x', '2026-12-01 09:00:00')", [$utente, $modello . $utente]);
        $passkey = (int) $this->db->valore('SELECT MAX(id) FROM passkey');
        $this->db->esegui("INSERT INTO sessioni_ricordate (utente_id, impronta, passkey_id, creata_il, scade_il, agente) VALUES (?, ?, ?, '2026-12-01 09:00:00', '2027-12-01 09:00:00', ?)",
            [$utente, Gettone::impronta($gettone !== '' ? $gettone : $modello), $passkey, '[' . $modello . '] Mozilla/5.0']);

        return (int) $this->db->valore('SELECT MAX(id) FROM sessioni_ricordate');
    }

    public function testChiNonECollegatoRiceve401(): void
    {
        foreach ([['GET', []], ['POST', ['azione' => 'categoria', 'categoria' => 'eventi', 'attiva' => '0']], ['POST', ['azione' => 'scollega', 'id' => '1']]] as [$metodo, $post]) {
            [$codice, $j] = $this->chiama(null, $metodo, $post);
            self::assertSame(401, $codice);
            self::assertFalse($j['ok']);
        }
        self::assertSame([], $this->push()->categorieSpente(2));
    }

    public function testOgnunoVedeSoloIProprioDati(): void
    {
        $this->telefono(1, 'Telefono di Anna');
        $gettone = Gettone::nuovo();
        $this->cookie->valore = $gettone;
        $this->telefono(2, 'Fold di Bruno', $gettone);
        $this->telefono(2, 'Tablet di Bruno');

        [$codice, $j] = $this->chiama(2);

        self::assertSame(200, $codice, (string) json_encode($j));
        self::assertSame('Bruno Bianchi', $j['nome']);
        $dati = array_column($j['dati'], 'valore', 'etichetta');
        self::assertStringStartsWith('bruno@unical.it', $dati['Email']);
        self::assertSame('Esterno, Studente', $dati['Ruolo']);
        self::assertArrayNotHasKey('Matricola dipendente', $dati);
        self::assertStringNotContainsString('Anna', (string) json_encode($j));
        $questo = array_column($j['telefoni'], 'questo', 'modello');
        self::assertEquals(['Fold di Bruno' => true, 'Tablet di Bruno' => false], $questo);
        self::assertSame(['Informativa privacy', 'Dichiarazione di accessibilità', 'Assistenza'], array_column($j['pagine'], 'testo'));
        self::assertNull($j['notifiche']['chat'], 'non è un operatore');
        self::assertNotContains('sistema', array_column($j['notifiche']['categorie'], 'chiave'), '«Sistema» si propone solo agli amministratori');

        $admin = $this->chiama(1)[1];
        self::assertContains('sistema', array_column($admin['notifiche']['categorie'], 'chiave'));
        self::assertSame('012345', array_column($admin['dati'], 'valore', 'etichetta')['Matricola dipendente']);
    }

    public function testLeCategorieSiSalvanoComeSulPortale(): void
    {
        self::assertSame(200, $this->chiama(2, 'POST', ['azione' => 'categoria', 'categoria' => 'pubblicazioni', 'attiva' => '0'])[0]);
        self::assertSame(['pubblicazioni'], $this->push()->categorieSpente(2), 'le stesse scelte che legge il portale');
        self::assertSame([], $this->push()->categorieSpente(1), 'solo le proprie');
        self::assertFalse(array_column($this->chiama(2)[1]['notifiche']['categorie'], 'accesa', 'chiave')['pubblicazioni']);

        // una scelta fatta dal sito si vede nell'app
        $this->push()->scegliCategoria(2, 'pubblicazioni', true);
        self::assertTrue(array_column($this->chiama(2)[1]['notifiche']['categorie'], 'accesa', 'chiave')['pubblicazioni']);

        self::assertSame(400, $this->chiama(2, 'POST', ['azione' => 'categoria', 'categoria' => 'sos', 'attiva' => '0'])[0], '«SOS aule» non si spegne');
        self::assertSame(400, $this->chiama(2, 'POST', ['azione' => 'boh'])[0]);
    }

    public function testSilenziaESoloLeMieSonoDegliOperatori(): void
    {
        self::assertSame(403, $this->chiama(2, 'POST', ['azione' => 'operatore', 'solo_mie' => '1'])[0]);
        self::assertFalse($this->chiama(1)[1]['notifiche']['chat']['attive'], 'senza un dispositivo iscritto alle chat');
        $this->db->esegui("INSERT INTO push_sottoscrizioni (endpoint_hash, endpoint, ruolo, utente_id, creato_il) VALUES (?, 'fcm:x', ?, 1, '2026-12-01 09:00:00')",
            [SottoscrizioniRepository::impronta('fcm:x'), SottoscrizioniRepository::OPERATORE]);

        self::assertSame(200, $this->chiama(1, 'POST', ['azione' => 'operatore', 'silenzia' => '60'])[0]);
        self::assertSame(['silenzia_fino' => '2026-12-14 11:00:00', 'solo_mie' => false], $this->push()->leggiPreferenze(1));
        self::assertSame(200, $this->chiama(1, 'POST', ['azione' => 'operatore', 'solo_mie' => '1'])[0]);
        self::assertSame(['silenzia_fino' => '2026-12-14 11:00:00', 'solo_mie' => true], $this->push()->leggiPreferenze(1), '«solo le mie» non toglie il silenzio');
        $chat = $this->chiama(1)[1]['notifiche']['chat'];
        self::assertSame(['attive' => true, 'silenzia_fino' => '11:00 del 14/12', 'solo_mie' => true], $chat);
        self::assertSame(200, $this->chiama(1, 'POST', ['azione' => 'operatore', 'silenzia' => '0'])[0]);
        self::assertSame(['silenzia_fino' => null, 'solo_mie' => true], $this->push()->leggiPreferenze(1));
    }

    public function testSiScollegaSoloUnProprioTelefono(): void
    {
        $diAnna = $this->telefono(1, 'Telefono di Anna');
        $mio = $this->telefono(2, 'Fold di Bruno');

        [$codice, $j] = $this->chiama(2, 'POST', ['azione' => 'scollega', 'id' => (string) $diAnna]);
        self::assertSame(404, $codice);
        self::assertFalse($j['ok']);
        self::assertSame(2, (int) $this->db->valore('SELECT COUNT(*) FROM sessioni_ricordate'));

        self::assertSame(200, $this->chiama(2, 'POST', ['azione' => 'scollega', 'id' => (string) $mio])[0]);
        self::assertSame([$diAnna], array_map('intval', array_column($this->db->righe('SELECT id FROM sessioni_ricordate'), 'id')));
    }

    public function testInVisioneNienteTelefoniNeNotifiche(): void
    {
        $this->telefono(2, 'Fold di Bruno');
        $this->sessione->dati = [SimulazioneAccesso::CHIAVE => ['admin' => 1]];

        $j = $this->chiama(2)[1];

        self::assertSame([], $j['telefoni']);
        self::assertNull($j['notifiche']);
        self::assertTrue($this->c->get(TelefoniCollegati::class)->inSimulazione());
    }

    public function testSenzaTokenIlNucleoRifiuta(): void
    {
        $this->sessione->dati = ['utente_id' => 2];
        $passa = new class () implements ControlloAccesso {
            public function verifica(Rotta $rotta, Richiesta $richiesta): bool|Risposta
            {
                return true;
            }
        };
        $csrf = $this->c->get(Csrf::class);
        $nucleo = new Nucleo($this->c, Rotte::elenco(), $passa, $csrf, $this->c->get(\App\Auth\Flash::class), RADICE_SITO);
        $manda = static fn (array $p): Risposta => $nucleo->servi(Richiesta::finta('POST', '/mydibest/api/app/v1/profilo', [], $p, '/mydibest'));
        $post = ['azione' => 'categoria', 'categoria' => 'eventi', 'attiva' => '0'];

        self::assertSame(403, $manda($post)->codice());
        self::assertSame(403, $manda($post + ['csrf_token' => 'sbagliato'])->codice());
        self::assertSame([], $this->push()->categorieSpente(2));
        self::assertSame(200, $manda($post + ['csrf_token' => (string) $csrf->token()])->codice());
        self::assertSame(['eventi'], $this->push()->categorieSpente(2));
    }
}
