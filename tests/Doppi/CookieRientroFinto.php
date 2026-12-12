<?php

declare(strict_types=1);

namespace Tests\Doppi;

use App\Auth\Passkey\CookieRientro;

/** I cookie di «Resta collegato» nelle prove: stanno in proprietà, con la scadenza scritta. */
final class CookieRientroFinto implements CookieRientro
{
    public string $valore = '';
    public int $scade = 0;
    public bool $dopo = false;

    public function gettone(): string
    {
        return $this->valore;
    }

    public function scriviGettone(string $gettone, int $scade): void
    {
        $this->valore = $gettone;
        $this->scade = $scade;
    }

    public function togliGettone(): void
    {
        $this->valore = '';
        $this->scade = 0;
    }

    public function rimandato(): bool
    {
        return $this->dopo;
    }

    public function rimanda(): void
    {
        $this->dopo = true;
    }

    public function togliRimando(): void
    {
        $this->dopo = false;
    }
}
