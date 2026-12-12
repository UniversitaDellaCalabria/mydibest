<?php

declare(strict_types=1);

namespace App\Auth\Passkey;

use RuntimeException;

/** La risposta del telefono non supera un controllo. Il messaggio è per il registro degli errori (dice quale controllo), non per la persona. */
final class PasskeyNonValida extends RuntimeException
{
}
