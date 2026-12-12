<?php

declare(strict_types=1);

namespace App\Auth\Passkey;

use App\Assistenza\Push\CurvaEc;

/**
 * Il gettone di «Resta collegato su questo telefono»: 32 byte a caso, scritti in base64url (43 caratteri) nel cookie del telefono.
 * Nel database ci va solo l'impronta SHA-256: chi legge il database non ha un gettone da usare.
 */
final class Gettone
{
    public static function nuovo(): string
    {
        return CurvaEc::b64uCodifica(random_bytes(32));
    }

    /** true se il testo ha la forma di un gettone: un cookie scritto a mano con altro non arriva al database. */
    public static function ben_formato(string $gettone): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{43}$/D', $gettone) === 1;
    }

    public static function impronta(string $gettone): string
    {
        return hash('sha256', $gettone);
    }
}
