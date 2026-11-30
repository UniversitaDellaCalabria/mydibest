<?php

declare(strict_types=1);

namespace App\Firme;

use App\Core\Container;

/** Servizi del modulo Firme nel container (scoperta da App\Core\App). */
final class Registrazione
{
    public static function registra(Container $c): void
    {
        // Il cliente vero chiama U-Sign in HTTPS; le prove automatiche registrano un doppio che non esce dal portale
        $c->set(FabbricaClienteUSign::class, static fn (): FabbricaClienteUSign => new FabbricaClienteHttpUSign());
    }
}
