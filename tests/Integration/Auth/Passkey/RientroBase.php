<?php

declare(strict_types=1);

namespace Tests\Integration\Auth\Passkey;

use App\Auth\LimiteRichieste;
use App\Auth\LogAccessiRepository;
use App\Auth\Passkey\PasskeyRepository;
use App\Auth\Passkey\ServizioPasskey;
use App\Auth\Passkey\SessioniRicordateRepository;
use App\Auth\Passkey\Sfida;
use App\Auth\Passkey\TelefoniCollegati;
use App\Auth\Passkey\WebAuthn;
use App\Auth\RateLimitRepository;
use App\Auth\RuoloRepository;
use App\Auth\Saml\AccessoSso;
use App\Auth\Saml\CollegamentoAnagrafe;
use App\Auth\UtenteRepository;
use App\Core\IndirizzoClient;
use Tests\Doppi\AuthSessioneInMemoria;
use Tests\Doppi\CookieRientroFinto;
use Tests\Doppi\OrologioFisso;
use Tests\Doppi\TelefonoFinto;
use Tests\Integration\DatabaseDiProva;

/**
 * La base delle prove di «Resta collegato»: database vero, servizi veri (anche l'accesso, App\Auth\Saml\AccessoSso), un telefono che firma davvero
 * (Tests\Doppi\TelefonoFinto), sessione e cookie in memoria, orologio fisso che ogni prova può spostare con servizi().
 */
abstract class RientroBase extends DatabaseDiProva
{
    protected const IP = '10.0.0.7';
    protected const AGENTE = 'Mozilla/5.0 (Linux; Android 14; SM-F916B) AppleWebKit/537.36 Chrome/130.0 Mobile Safari/537.36';

    protected AuthSessioneInMemoria $sessione;
    protected CookieRientroFinto $cookie;
    protected TelefonoFinto $telefono;
    protected ServizioPasskey $servizio;
    protected TelefoniCollegati $telefoni;
    protected AccessoSso $sso;
    protected int $usciti = 0;
    /** Il registro degli errori della prova (i rifiuti ci finiscono con il motivo). */
    protected string $registro = '';
    private string $registroPrima = '';

    protected function tabelle(): array
    {
        return [
            'utenti' => "CREATE TABLE utenti (id INT AUTO_INCREMENT PRIMARY KEY, codice_fiscale VARCHAR(20) DEFAULT '', nome VARCHAR(80) DEFAULT '', cognome VARCHAR(80) DEFAULT '',
                email VARCHAR(150) NULL, ruolo_id INT DEFAULT 5, ruoli_secondari VARCHAR(100) DEFAULT '', email_personalizzata TINYINT DEFAULT 0, email_verificata_il DATETIME NULL,
                ultimo_accesso DATETIME NULL, persona_id VARCHAR(80) NULL)",
            'ruoli' => 'CREATE TABLE ruoli (id INT PRIMARY KEY, nome VARCHAR(50))',
            'personale_ateneo' => 'CREATE TABLE personale_ateneo (id VARCHAR(80) PRIMARY KEY, attivo TINYINT NOT NULL DEFAULT 1)',
            'passkey' => self::tabellaVera('passkey'),
            'sessioni_ricordate' => self::tabellaVera('sessioni_ricordate'),
            'log_accessi' => self::tabellaVera('log_accessi'),
            'rate_limit_attempts' => self::tabellaVera('rate_limit_attempts'),
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->allineaColonne();
        $this->db->esegui("INSERT INTO utenti (id, codice_fiscale, nome, cognome, email, ruolo_id, ruoli_secondari, persona_id) VALUES
            (1, 'RSSNNA80A41H501U', 'Anna', 'Rossi', 'anna@unical.it', 4, '1,6', 'anna.rossi'), (2, 'BNCBRN80A01H501X', 'Bruno', 'Bianchi', 'bruno@unical.it', 5, '', NULL)");
        $this->db->esegui("INSERT INTO personale_ateneo (id, attivo) VALUES ('anna.rossi', 1)");

        $this->sessione = new AuthSessioneInMemoria();
        $this->cookie = new CookieRientroFinto();
        $this->telefono = new TelefonoFinto();
        $this->usciti = 0;
        $this->servizi('2026-12-12 10:00:00');
        $this->registro = (string) tempnam(sys_get_temp_dir(), 'passkey_log');
        $this->registroPrima = (string) ini_set('error_log', $this->registro);
    }

    protected function tearDown(): void
    {
        if ($this->registro !== '') {
            ini_set('error_log', $this->registroPrima);
            unlink($this->registro);
        }
        parent::tearDown();
    }

    /** Ricostruisce i servizi con l'orologio a quell'ora (sessione, cookie e telefono restano). */
    protected function servizi(string $ora): void
    {
        $orologio = new OrologioFisso($ora);
        $utenti = new UtenteRepository($this->db);
        $limite = new LimiteRichieste(new RateLimitRepository($this->db));
        $ip = new class (self::IP) implements IndirizzoClient {
            public function __construct(private string $ip)
            {
            }

            public function ip(): ?string
            {
                return $this->ip;
            }
        };
        $passkey = new PasskeyRepository($this->db);
        $this->telefoni = new TelefoniCollegati(new SessioniRicordateRepository($this->db), $passkey, $utenti, $this->cookie, $this->sessione, $orologio, $limite, $ip);
        $anagrafe = new class () implements CollegamentoAnagrafe {
            public function collega(int $utenteId, string $emailSso): ?string
            {
                return null;
            }
        };
        $this->sso = new AccessoSso($utenti, new RuoloRepository($this->db), new LogAccessiRepository($this->db), $anagrafe, $this->sessione, $this->telefoni);
        $this->servizio = new ServizioPasskey(
            new WebAuthn('https://dibest2.unical.it', 'dibest2.unical.it'),
            new Sfida($this->sessione, $orologio),
            $passkey,
            $this->telefoni,
            $this->sso,
            $limite,
            $orologio,
        );
    }

    /** @return array<string, mixed> */
    protected function utente(int $id): array
    {
        return (new UtenteRepository($this->db))->perId($id);
    }

    /** La persona entrata attiva «Resta collegato» come fa la pagina: opzioni, create() del telefono, risposta al server. */
    protected function attiva(int $utenteId = 1, ?TelefonoFinto $telefono = null): ?string
    {
        $telefono ??= $this->telefono;
        $opzioni = $this->servizio->opzioniCreazione($this->utente($utenteId));

        return $this->servizio->attiva($this->utente($utenteId), $telefono->registra($opzioni['challenge']), self::IP, self::AGENTE);
    }

    /**
     * Il rientro come lo fa la pagina di conferma: opzioni, get() del telefono, firma al server.
     *
     * @param array<string, mixed> $o storpiature del telefono finto
     */
    protected function rientra(array $o = [], ?TelefonoFinto $telefono = null): ?string
    {
        $opzioni = $this->servizio->opzioniRientro();
        $risposta = ($telefono ?? $this->telefono)->firma((string) ($opzioni['challenge'] ?? 'nessuna-sfida'), $o);

        return $this->servizio->rientra($risposta, self::IP, self::AGENTE, function (): void {
            ++$this->usciti;
        });
    }

    /** La sessione è finita (2 ore senza attività, o il browser chiuso): restano il cookie del telefono e il database. */
    protected function sessioneFinita(): void
    {
        $this->sessione->dati = [];
    }

    protected function quanti(string $tabella): int
    {
        return (int) $this->db->valore("SELECT COUNT(*) FROM `$tabella`");
    }
}
