<?php

declare(strict_types=1);

namespace App\Firme;

use Unical\USign\ClienteUSign;
use Unical\USign\ConfigUSign;

/** Come si crea il cliente di U-Sign: quello vero parla in HTTPS, le prove automatiche registrano un doppio che non esce dal portale. */
interface FabbricaClienteUSign
{
    public function crea(ConfigUSign $config, #[\SensitiveParameter] string $password): ClienteUSign;
}
