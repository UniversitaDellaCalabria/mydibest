<?php

declare(strict_types=1);

namespace Unical\USign;

/** Un file firmato scaricato da U-Sign. */
final class FileFirmato
{
    public function __construct(
        public readonly string $fileId,
        public readonly string $nome,
        public readonly string $dati,
    ) {
    }
}
