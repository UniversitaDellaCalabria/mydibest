<?php

declare(strict_types=1);

namespace App\Auth\Passkey;

use App\Core\Ambiente;

/**
 * I cookie veri di «Resta collegato»: HttpOnly, Secure (tranne in locale, dove si lavora in http), SameSite=Lax, con il percorso del portale.
 * Nella copia di prova hanno un nome loro, come la sessione e il cookie «uscito».
 */
final class CookieRientroNativo implements CookieRientro
{
    private const RIMANDO_SECONDI = 1800;

    public function __construct(private string $percorso = '/', private bool $sicuro = true)
    {
    }

    public function gettone(): string
    {
        $v = $_COOKIE[Ambiente::corrente()->nomeCookieRicorda()] ?? '';

        return is_string($v) ? $v : '';
    }

    public function scriviGettone(string $gettone, int $scade): void
    {
        $this->scrivi(Ambiente::corrente()->nomeCookieRicorda(), $gettone, $scade);
    }

    public function togliGettone(): void
    {
        $this->scrivi(Ambiente::corrente()->nomeCookieRicorda(), '', time() - 3600);
    }

    public function rimandato(): bool
    {
        return !empty($_COOKIE[Ambiente::corrente()->nomeCookieRicorda() . '_dopo']);
    }

    public function rimanda(): void
    {
        $this->scrivi(Ambiente::corrente()->nomeCookieRicorda() . '_dopo', '1', time() + self::RIMANDO_SECONDI);
    }

    public function togliRimando(): void
    {
        if ($this->rimandato()) {
            $this->scrivi(Ambiente::corrente()->nomeCookieRicorda() . '_dopo', '', time() - 3600);
        }
    }

    private function scrivi(string $nome, string $valore, int $scade): void
    {
        if (!headers_sent()) {
            setcookie($nome, $valore, ['expires' => $scade, 'path' => $this->percorso, 'secure' => $this->sicuro, 'httponly' => true, 'samesite' => 'Lax']);
        }
        // Il resto di questa richiesta vede già il valore nuovo
        if ($valore === '') {
            unset($_COOKIE[$nome]);
        } else {
            $_COOKIE[$nome] = $valore;
        }
    }
}
