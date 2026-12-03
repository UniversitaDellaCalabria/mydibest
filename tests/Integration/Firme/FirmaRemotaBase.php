<?php

declare(strict_types=1);

namespace Tests\Integration\Firme;

use App\Core\Ambiente;
use App\Core\App;
use App\Core\Container;
use App\Core\Sito;
use App\Didattica\ConsiglioRepository;
use App\Didattica\SedutaRepository;
use App\Didattica\VerbaleFirmato;
use App\Email\InvioEmail;
use App\Firme\DocumentoDaFirmare;
use App\Firme\FabbricaClienteUSign;
use App\Firme\FirmaRemota;
use App\Firme\FirmaRemotaRepository;
use App\Firme\ScrivaniaFirme;
use App\Infrastructure\Mail\Mailer;
use App\Infrastructure\Pdf\VerificaFirme;
use App\Infrastructure\Storage\Upload;
use App\Sistema\FileEnv;
use App\Tutorato\VerificaPdfFirmato;
use Tests\Doppi\FirmeFinte;
use Tests\Doppi\MailerFinto;
use Tests\Integration\DatabaseDiProva;
use Unical\USign\ClienteFintoUSign;
use Unical\USign\ClienteUSign;
use Unical\USign\ConfigUSign;
use Unical\USign\FileDaFirmare;
use Unical\USign\UtenteUSign;

/**
 * Allestimento delle prove della firma remota U-Sign, con il cliente finto della libreria. Il documento è un verbale che aspetta la firma del segretario;
 * il contenitore è quello vero del portale (tutte le Registrazione dei moduli), con i doppi per email, firme PDF, .env e U-Sign.
 */
abstract class FirmaRemotaBase extends DatabaseDiProva
{
    protected const PDF = "%PDF-1.4\nverbale\n";

    protected Container $c;
    protected ClienteFintoUSign $usign;
    protected ClienteUSign $cliente;
    protected string $cartella;
    protected string $envFile;
    protected string $log;
    protected string $logPrima;

    protected function tabelle(): array
    {
        return [
            'utenti' => "CREATE TABLE utenti (id INT PRIMARY KEY, nome VARCHAR(100) DEFAULT '', cognome VARCHAR(100) DEFAULT '', email VARCHAR(150) DEFAULT '', email_personalizzata TINYINT NOT NULL DEFAULT 0, email_verificata_il DATETIME NULL, ruolo_id INT DEFAULT 5, ruoli_secondari VARCHAR(100) DEFAULT '', persona_id VARCHAR(80) DEFAULT NULL)",
            'didattica_sedute' => self::tabellaVera('didattica_sedute'),
            'didattica_consigli' => self::tabellaVera('didattica_consigli'),
            'didattica_consigli_persone' => self::tabellaVera('didattica_consigli_persone'),
            'log_attivita' => "CREATE TABLE log_attivita (id INT AUTO_INCREMENT PRIMARY KEY, utente_id INT NOT NULL, azione VARCHAR(255) NOT NULL, dettagli_json TEXT NULL, indirizzo_ip VARCHAR(45) DEFAULT '', creato_il DATETIME DEFAULT CURRENT_TIMESTAMP)",
            'firma_remota_processi' => self::tabellaVera('firma_remota_processi'),
            'firma_remota_file' => self::tabellaVera('firma_remota_file'),
            'firma_remota_utenti' => self::tabellaVera('firma_remota_utenti'),
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->allineaColonne();
        $this->cartella = 'cache/prove_firma_remota_' . bin2hex(random_bytes(4)) . '/';
        $this->envFile = (string) tempnam(sys_get_temp_dir(), 'env');
        file_put_contents($this->envFile, "USIGN_URL=https://firma.example.org/my-web-firma/\nUSIGN_UTENTE=applicativa\nUSIGN_PASSWORD=\"solo;per le prove\"\n");
        $this->log = (string) tempnam(sys_get_temp_dir(), 'log');
        $this->logPrima = (string) ini_get('error_log');
        ini_set('error_log', $this->log);
        $this->usign = new ClienteFintoUSign();
        $this->cliente = $this->usign;
        $this->usign->aggiungiUtente(new UtenteUSign('seg@x.it', statoCertificato: 'VALID'));
        $this->monta();
        $this->db->esegui("INSERT INTO utenti (id, nome, cognome, email) VALUES (1, 'Sara', 'Segretari', 'seg@x.it'), (2, 'Altro', 'Utente', 'altro@x.it')");
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->logPrima);
        @unlink($this->log);
        @unlink($this->envFile);
        $this->svuota(RADICE_SITO . '/' . rtrim($this->cartella, '/'));
    }

    private function svuota(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (array_diff((array) scandir($dir), ['.', '..']) as $f) {
            is_dir("$dir/$f") ? $this->svuota("$dir/$f") : @unlink("$dir/$f");
        }
        @rmdir($dir);
    }

    protected function monta(?Ambiente $ambiente = null): void
    {
        $c = App::avvia(self::$conn);
        $c->istanza(Mailer::class, new MailerFinto());
        $c->istanza(Sito::class, new Sito(RADICE_SITO, 'https://portale.test/eventi'));
        $c->istanza(FileEnv::class, new FileEnv($this->envFile));
        $c->istanza(VerificaFirme::class, new FirmeFinte());
        $c->istanza(Ambiente::class, $ambiente ?? new Ambiente());
        $c->istanza(VerbaleFirmato::class, new VerbaleFirmato($this->db, $c->get(SedutaRepository::class), $c->get(ConsiglioRepository::class), $c->get(InvioEmail::class), $c->get(Sito::class), $c->get(FileEnv::class), $c->get(VerificaPdfFirmato::class), $this->cartella . 'verbali/'));
        $cliente = fn (): ClienteUSign => $this->cliente;
        $c->istanza(FabbricaClienteUSign::class, new class ($cliente) implements FabbricaClienteUSign {
            public function __construct(private \Closure $cliente)
            {
            }

            public function crea(ConfigUSign $config, string $password): ClienteUSign
            {
                return ($this->cliente)();
            }
        });
        // come lo costruisce il cron: tutto il grafo vero si risolve da solo (poi le copie vanno in una cartella di prova)
        self::assertInstanceOf(FirmaRemota::class, $c->get(FirmaRemota::class));
        $c->istanza(FirmaRemota::class, new FirmaRemota(
            $c->get(FirmaRemotaRepository::class),
            $c->get(FabbricaClienteUSign::class),
            $c->get(FileEnv::class),
            $c->get(Ambiente::class),
            $c->get(ScrivaniaFirme::class),
            $c->get(\App\Auth\UtenteRepository::class),
            $c->get(\App\Infrastructure\Audit\AuditLog::class),
            $c->get(\App\Core\IndirizzoClient::class),
            new Upload(),
            $c->get(Sito::class),
            $this->cartella . 'copie/',
        ));
        $this->c = $c;
    }

    /** Accende «Firma qui» nel .env di prova. */
    protected function accendiQui(): void
    {
        file_put_contents($this->envFile, "USIGN_FIRMA_QUI=1\n", FILE_APPEND);
        $this->monta();
    }

    /** Come se le richieste di firma fossero state create $minuti minuti fa. */
    protected function invecchia(int $minuti): void
    {
        $this->db->esegui('UPDATE firma_remota_processi SET creato_il = NOW() - INTERVAL ? MINUTE', [$minuti]);
    }

    protected function firma(): FirmaRemota
    {
        return $this->c->get(FirmaRemota::class);
    }

    /** @return array<string, mixed> */
    protected function utente(int $id = 1): array
    {
        return (array) $this->db->riga('SELECT * FROM utenti WHERE id = ?', [$id]);
    }

    protected function verbale(string $organo = 'Consiglio di Biologia'): int
    {
        $sid = $this->db->inserisci("INSERT INTO didattica_sedute (organo, data) VALUES (?, '2026-11-20')", [$organo]);
        self::assertNull($this->c->get(VerbaleFirmato::class)->inviaAllaFirma($sid, self::PDF, 'seg@x.it', 'coo@x.it'));

        return $sid;
    }

    /** @return list<DocumentoDaFirmare> */
    protected function scrivania(): array
    {
        return $this->c->get(ScrivaniaFirme::class)->documenti($this->utente());
    }

    protected function avvia(): string
    {
        $esito = $this->firma()->avvia($this->utente(), $this->scrivania());
        self::assertNull($esito['errore']);
        self::assertStringStartsWith('https://', (string) $esito['link']);

        return (string) array_key_last($this->usign->processi);
    }

    /** La persona firma su U-Sign: il PDF caricato torna con una firma in più. */
    protected function firmaSuUsign(string $token): void
    {
        foreach ($this->usign->processi[$token]['file'] as $id => $f) {
            $this->usign->processi[$token]['file'][$id] = new FileDaFirmare($f->nome, $f->dati . "%%FIRMA\n");
        }
        $this->usign->firma($token);
    }

    /** @return array<string, mixed> */
    protected function processo(): array
    {
        return (array) $this->db->riga('SELECT * FROM firma_remota_processi ORDER BY id DESC LIMIT 1');
    }

    /** @return array<string, mixed> */
    protected function file(): array
    {
        return (array) $this->db->riga('SELECT * FROM firma_remota_file ORDER BY id DESC LIMIT 1');
    }

    protected function statoVerbale(int $sid): string
    {
        return (string) $this->db->valore('SELECT verbale_stato FROM didattica_sedute WHERE id = ?', [$sid]);
    }

    protected function quante(string $azione): int
    {
        return (int) $this->db->valore('SELECT COUNT(*) FROM log_attivita WHERE azione = ?', [$azione]);
    }
}
