<?php

declare(strict_types=1);

namespace Unical\USign;

/** Un processo creato con i file caricati: assegnato a chi deve firmare (avvia) oppure no, con il link vuoto (prepara). */
final class ProcessoAvviato
{
    /**
     * @param list<string> $fileIds nello stesso ordine dei file consegnati ad avvia()
     * @param array<string, string> $avvisi fileId => PDF_LOCKED o PDF_ENCRYPTED, solo per i file che hanno un avviso
     */
    public function __construct(
        #[\SensitiveParameter] public readonly string $token,
        public readonly string $link,
        public readonly array $fileIds,
        public readonly array $avvisi = [],
    ) {
    }
}
