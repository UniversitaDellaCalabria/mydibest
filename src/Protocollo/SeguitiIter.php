<?php

declare(strict_types=1);

namespace App\Protocollo;

use App\Core\Container;

/** Il seguito (SeguitoIter) di un tipo di documento, cercato nel contenitore per il rifTipo senza l'impronta del file. Un tipo senza seguito non ha l'iter automatico. */
final class SeguitiIter
{
    public function __construct(private Container $contenitore)
    {
    }

    public static function chiave(string $rifTipo): string
    {
        return 'seguito_iter.' . ProtocolloRepository::baseRif($rifTipo);
    }

    public function per(string $rifTipo): ?SeguitoIter
    {
        if ($rifTipo === '' || !$this->contenitore->has(self::chiave($rifTipo))) {
            return null;
        }
        $seguito = $this->contenitore->get(self::chiave($rifTipo));

        return $seguito instanceof SeguitoIter ? $seguito : null;
    }
}
