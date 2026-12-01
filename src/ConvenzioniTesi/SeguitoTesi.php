<?php

declare(strict_types=1);

namespace App\ConvenzioniTesi;

use App\Protocollo\SeguitoIter;

/**
 * Cosa succede alla convenzione di tesi quando l'iter «approva e firma» di Titulus non parte, finisce o è respinto (vedi App\Protocollo\SeguitoIter).
 * - riserva(): presa in carico (senza protocollo in entrata) e mandata al Direttore nel portale; dopo la sua firma il protocollo è quello normale (senzaIter).
 * - concluso(): stipulata con il file di Titulus, il numero e il repertorio; l'azienda riceve il file, studenti e relatori il solito avviso.
 * - respinto(): torna all'ufficio con il motivo; l'azienda non è avvisata.
 * Chiamare due volte concluso() non registra due volte e non manda due volte le email.
 */
final class SeguitoTesi implements SeguitoIter
{
    public function __construct(private ServizioConvenzioniTesi $servizio)
    {
    }

    public function riserva(int $rifId, string $motivo): ?string
    {
        return $this->servizio->riservaDaTitulus($rifId, $motivo);
    }

    public function concluso(int $rifId, array $numeri, string $percorsoFile): ?string
    {
        $contenuto = is_file($percorsoFile) ? (string) file_get_contents($percorsoFile) : '';
        if (!str_starts_with($contenuto, '%PDF-')) {
            return 'Il file firmato non si legge o non è un PDF.';
        }
        $errore = $this->servizio->concludiDaTitulus($rifId, $numeri, $contenuto);
        if ($errore === null) {
            $this->servizio->avvisaStipula($rifId);   // ripassa su ciò che non è partito; chi è già avvisato non riceve niente
        }

        return $errore;
    }

    public function respinto(int $rifId, string $nota): ?string
    {
        return $this->servizio->respintaInTitulus($rifId, $nota);
    }

    public function emailUfficio(int $rifId): array
    {
        return $this->servizio->emailUfficio();
    }
}
