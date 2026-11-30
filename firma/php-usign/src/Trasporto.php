<?php

declare(strict_types=1);

namespace Unical\USign;

/**
 * La chiamata HTTP, senza sapere nulla di U-Sign: nelle prove si sostituisce con TrasportoFinto.
 * Non segue i redirect (le intestazioni contengono le credenziali).
 */
interface Trasporto
{
    /**
     * @param list<string> $intestazioni righe «Nome: valore»
     * @param string|array<string, string|\CURLStringFile>|null $corpo stringa (corpo così com'è), array (multipart) o niente
     * @throws ErroreUSign se il servizio non si raggiunge
     */
    public function richiesta(
        string $metodo,
        #[\SensitiveParameter] string $url,
        #[\SensitiveParameter] array $intestazioni = [],
        string|array|null $corpo = null,
    ): RispostaHttp;
}
