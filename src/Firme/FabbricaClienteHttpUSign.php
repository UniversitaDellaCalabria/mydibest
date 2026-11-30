<?php

declare(strict_types=1);

namespace App\Firme;

use Unical\USign\ClienteHttpUSign;
use Unical\USign\ClienteUSign;
use Unical\USign\ConfigUSign;

/** Il cliente vero, dell'API REST di U-Sign (libreria firma/php-usign). */
final class FabbricaClienteHttpUSign implements FabbricaClienteUSign
{
    public function crea(ConfigUSign $config, #[\SensitiveParameter] string $password): ClienteUSign
    {
        return new ClienteHttpUSign($config, $password);
    }
}
