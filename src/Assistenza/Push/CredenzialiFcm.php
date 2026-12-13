<?php

declare(strict_types=1);

namespace App\Assistenza\Push;

use App\Core\Config;

/**
 * Le credenziali Firebase del portale: il file JSON dell'account di servizio (con la chiave privata), indicato da FCM_CREDENZIALI nel .env e tenuto FUORI
 * dalla cartella web. Senza, FCM è spento e le altre notifiche vanno come sempre. Il contenuto del file non si scrive mai nei log: solo cosa non va.
 */
final class CredenzialiFcm
{
    /** @var array{progetto: string, email: string, chiave: string}|null */
    private ?array $lette = null;
    private bool $provato = false;

    public function __construct(private Config $config, private ?string $radiceSito = null)
    {
    }

    public function disponibili(): bool
    {
        return $this->leggi() !== null;
    }

    /** @return array{progetto: string, email: string, chiave: string}|null */
    public function leggi(): ?array
    {
        if ($this->provato) {
            return $this->lette;
        }
        $this->provato = true;
        $file = trim($this->config->testo('FCM_CREDENZIALI'));
        if ($file === '') {
            return null;
        }
        if (!is_file($file) || !is_readable($file)) {
            return $this->rifiuta('il file indicato non esiste o non si legge');
        }
        if ($this->nellaCartellaWeb($file)) {
            return $this->rifiuta('il file è dentro la cartella del sito: spostalo fuori');
        }
        $dati = json_decode((string) file_get_contents($file), true);
        $progetto = is_array($dati) ? (string) ($dati['project_id'] ?? '') : '';
        $email = is_array($dati) ? (string) ($dati['client_email'] ?? '') : '';
        $chiave = is_array($dati) ? (string) ($dati['private_key'] ?? '') : '';
        // il nome del progetto finisce nell'indirizzo a cui si spedisce
        if (!preg_match('/^[a-z0-9-]{4,60}$/', $progetto) || !str_contains($email, '@') || $chiave === '' || openssl_pkey_get_private($chiave) === false) {
            return $this->rifiuta('non è il file di un account di servizio (project_id, client_email, private_key)');
        }

        return $this->lette = ['progetto' => $progetto, 'email' => $email, 'chiave' => $chiave];
    }

    private function nellaCartellaWeb(string $file): bool
    {
        $vero = str_replace('\\', '/', (string) realpath($file));
        foreach ([$this->radiceSito ?? dirname(__DIR__, 3), (string) ($_SERVER['DOCUMENT_ROOT'] ?? '')] as $cartella) {
            $c = $cartella !== '' ? realpath($cartella) : false;
            if ($c !== false && str_starts_with($vero, rtrim(str_replace('\\', '/', $c), '/') . '/')) {
                return true;
            }
        }

        return false;
    }

    private function rifiuta(string $perche): ?array
    {
        error_log("[Push][FCM] FCM_CREDENZIALI: $perche. Le notifiche Firebase sono spente.");

        return null;
    }
}
