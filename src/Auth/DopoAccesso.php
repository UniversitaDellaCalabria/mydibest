<?php

declare(strict_types=1);

namespace App\Auth;

/** Quello che succede quando una persona entra nel portale (App\Auth\Saml\AccessoSso): oggi, se su questo telefono era collegata un'altra, la si scollega. */
interface DopoAccesso
{
    public function entrata(int $utenteId): void;
}
