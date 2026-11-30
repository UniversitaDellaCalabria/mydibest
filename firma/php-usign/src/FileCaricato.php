<?php

declare(strict_types=1);

namespace Unical\USign;

/** Il risultato di un caricamento. L'avviso non è un errore, ma il file potrebbe non essere firmabile. */
final class FileCaricato
{
    /** Una firma precedente impedisce altre firme PAdES */
    public const PDF_BLOCCATO = 'PDF_LOCKED';

    /** PDF protetto da password */
    public const PDF_CIFRATO = 'PDF_ENCRYPTED';

    public function __construct(
        public readonly string $fileId,
        public readonly ?string $avviso = null,
    ) {
    }
}
