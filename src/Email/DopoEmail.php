<?php

declare(strict_types=1);

namespace App\Email;

/** Quello che succede dopo un'email partita da InvioEmail (nel portale: la notifica sul telefono). InvioEmail non sa chi c'è dietro. */
interface DopoEmail
{
    /** @param string $link il link del pulsante dell'email ('' se non c'è) */
    public function dopo(string $a, string $chiave, string $oggetto, string $link): void;
}
