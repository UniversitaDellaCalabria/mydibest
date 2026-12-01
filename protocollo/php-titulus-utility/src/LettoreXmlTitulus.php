<?php

declare(strict_types=1);

namespace Unical\Titulus;

use RuntimeException;

/**
 * Le risposte di Titulus così come arrivano, in XML: serve a vedere tutto ciò che dice di un documento (infoRecord() ne tiene solo gli
 * attributi del primo nodo «doc»). Sono due letture e nient'altro: nulla si scrive e nulla si blocca.
 * È un'interfaccia a parte da ClienteTitulus: chi ha un suo cliente (per esempio finto) non è obbligato ad averle.
 */
interface LettoreXmlTitulus
{
    /**
     * La risposta di getRecordInfos.
     *
     * @throws RuntimeException se Titulus rifiuta o risponde senza dati
     */
    public function xmlRecord(string $id): string;

    /**
     * La risposta di loadDocument senza blocco (il documento intero).
     *
     * @throws RuntimeException se Titulus rifiuta o risponde senza dati
     */
    public function xmlDocumento(string $id): string;
}
