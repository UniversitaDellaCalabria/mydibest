<?php

declare(strict_types=1);

namespace App\Assistenza\Push;

use App\Core\Orologio;
use Throwable;

/**
 * Il gettone OAuth con cui il portale parla a Firebase: un JWT firmato RS256 con la chiave dell'account di servizio si scambia con Google per un gettone
 * che vale un'ora. Si tiene 50 minuti in un file della cartella temporanea (fuori dal sito, leggibile solo da chi l'ha scritto).
 */
final class GettoneGoogle
{
    public const INDIRIZZO = 'https://oauth2.googleapis.com/token';
    private const AMBITO = 'https://www.googleapis.com/auth/firebase.messaging';
    private const SECONDI = 3000;

    /** @var array{gettone: string, scade: int}|null */
    private ?array $memoria = null;
    private bool $fallito = false; // una richiesta fallita non si ritenta per ogni destinatario dello stesso avviso

    public function __construct(private CredenzialiFcm $credenziali, private ClienteHttp $http, private Orologio $orologio, private ?string $cartella = null)
    {
    }

    public function gettone(): ?string
    {
        $c = $this->credenziali->leggi();
        if ($c === null) {
            return null;
        }
        $ora = $this->orologio->adesso()->getTimestamp();
        $this->memoria ??= $this->dalFile($c);
        if ($this->memoria !== null && $this->memoria['scade'] > $ora && $this->memoria['scade'] <= $ora + self::SECONDI) {
            return $this->memoria['gettone'];
        }
        if ($this->fallito) {
            return null;
        }
        $nuovo = $this->chiedi($c, $ora);
        if ($nuovo === null) {
            $this->fallito = true;

            return null;
        }
        $this->memoria = $nuovo;
        $this->nelFile($c, $nuovo);

        return $nuovo['gettone'];
    }

    /** Firebase ha rifiutato il gettone: al prossimo giro se ne chiede uno nuovo. */
    public function dimentica(): void
    {
        $this->memoria = null;
        $c = $this->credenziali->leggi();
        if ($c !== null && is_file($this->file($c))) {
            @unlink($this->file($c));
        }
    }

    /**
     * @param array{progetto: string, email: string, chiave: string} $c
     * @return array{gettone: string, scade: int}|null
     */
    private function chiedi(array $c, int $ora): ?array
    {
        try {
            $dati = CurvaEc::b64uCodifica((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT'])) . '.' . CurvaEc::b64uCodifica((string) json_encode(
                ['iss' => $c['email'], 'scope' => self::AMBITO, 'aud' => self::INDIRIZZO, 'iat' => $ora, 'exp' => $ora + 3600],
                JSON_UNESCAPED_SLASHES
            ));
            if (!openssl_sign($dati, $firma, $c['chiave'], OPENSSL_ALGO_SHA256)) {
                error_log('[Push][FCM] gettone non ottenuto: firma non riuscita');

                return null;
            }
            $r = $this->http->post(
                self::INDIRIZZO,
                ['Content-Type: application/x-www-form-urlencoded'],
                http_build_query(['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $dati . '.' . CurvaEc::b64uCodifica($firma)], '', '&'),
                InvioPush::ATTESA
            );
        } catch (Throwable $e) {
            error_log('[Push][FCM] gettone non ottenuto: ' . get_class($e));

            return null;
        }
        $risposta = json_decode($r['corpo'], true);
        $gettone = $r['codice'] === 200 && is_array($risposta) ? (string) ($risposta['access_token'] ?? '') : '';
        if ($gettone === '' || preg_match('/\s/', $gettone)) {
            // nel log solo il codice e il nome dell'errore di Google (es. invalid_grant), mai la risposta intera
            $errore = is_array($risposta) && is_string($risposta['error'] ?? null) ? preg_replace('/[^a-z_]/', '', $risposta['error']) : '';
            error_log('[Push][FCM] gettone non ottenuto: HTTP ' . $r['codice'] . ($errore !== '' ? " $errore" : ''));

            return null;
        }

        return ['gettone' => $gettone, 'scade' => $ora + max(0, min(self::SECONDI, (int) ($risposta['expires_in'] ?? 3600) - 60))];
    }

    /** @param array{progetto: string, email: string, chiave: string} $c */
    private function file(array $c): string
    {
        // l'utente di sistema nel nome: il cron e il server web non leggono l'uno il file dell'altro
        $chi = function_exists('posix_geteuid') ? posix_geteuid() : 0;

        return ($this->cartella ?? sys_get_temp_dir()) . '/mydibest_fcm_' . substr(hash('sha256', $c['email'] . $c['chiave']), 0, 24) . "_$chi.json";
    }

    /**
     * @param array{progetto: string, email: string, chiave: string} $c
     * @return array{gettone: string, scade: int}|null
     */
    private function dalFile(array $c): ?array
    {
        $file = $this->file($c);
        $d = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;

        return is_array($d) && is_string($d['gettone'] ?? null) && is_int($d['scade'] ?? null) ? ['gettone' => $d['gettone'], 'scade' => $d['scade']] : null;
    }

    /**
     * @param array{progetto: string, email: string, chiave: string} $c
     * @param array{gettone: string, scade: int} $dati
     */
    private function nelFile(array $c, array $dati): void
    {
        $tmp = @tempnam($this->cartella ?? sys_get_temp_dir(), 'fcm'); // nasce leggibile solo da noi
        if ($tmp === false) {
            return;
        }
        if (@file_put_contents($tmp, (string) json_encode($dati)) === false || !@rename($tmp, $this->file($c))) {
            @unlink($tmp);
        }
    }
}
