<?php

declare(strict_types=1);

namespace Unical\USign;

/** Il risultato di raccogli(): lo stato del processo e, se è firmato, i file firmati. */
final class Raccolta
{
    /**
     * @param list<FileFirmato> $firmati vuoto se lo stato non è FIRMATO
     * @param list<FileProcesso> $file tutti i file del processo (solo se FIRMATO), anche quelli non firmati
     */
    public function __construct(
        public readonly StatoProcesso $stato,
        public readonly array $firmati = [],
        public readonly array $file = [],
    ) {
    }
}
