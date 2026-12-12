<?php

declare(strict_types=1);

namespace App\Auth\Passkey;

/**
 * I due cookie di «Resta collegato»: il gettone del telefono (12 mesi) e il «non chiedermelo adesso» (mezz'ora), che tiene il portale dal
 * rimandare alla pagina di conferma chi l'ha appena chiusa. Nel sito è CookieRientroNativo, nei test un doppio in memoria.
 */
interface CookieRientro
{
    /** Il gettone mandato dal telefono; '' se non c'è. */
    public function gettone(): string;

    public function scriviGettone(string $gettone, int $scade): void;

    public function togliGettone(): void;

    /** La persona ha chiuso la conferma da poco: non la si ripropone. */
    public function rimandato(): bool;

    public function rimanda(): void;

    public function togliRimando(): void;
}
