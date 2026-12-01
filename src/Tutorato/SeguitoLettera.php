<?php

declare(strict_types=1);

namespace App\Tutorato;

use App\Protocollo\SeguitoIter;

/**
 * Cosa succede alla lettera di incarico quando l'iter «approva e firma» di Titulus non parte, finisce o è respinto (vedi App\Protocollo\SeguitoIter).
 * - riserva(): la lettera va al Direttore nel portale come sempre; dopo la sua firma il protocollo è quello normale (senzaIter).
 * - concluso(): la lettera diventa il file di Titulus, con numero e repertorio; poi tutto come dopo la protocollazione (registro al tutor, copia, avviso).
 * - respinto(): torna all'ufficio con il motivo; studente e docente non sono avvisati.
 * Chiamare due volte concluso() non registra due volte e non manda due volte le email.
 */
final class SeguitoLettera implements SeguitoIter
{
    public function __construct(private ServizioIncarichi $lettere, private ProtocollaLetteraInTitulus $protocolla, private NotificheIncarichi $notifiche)
    {
    }

    public function riserva(int $rifId, string $motivo): ?string
    {
        return $this->lettere->passaAlDirettore($rifId, $motivo, AvvioIterLettera::AUTORE);
    }

    public function concluso(int $rifId, array $numeri, string $percorsoFile): ?string
    {
        $contenuto = is_file($percorsoFile) ? (string) file_get_contents($percorsoFile) : '';
        if (!str_starts_with($contenuto, '%PDF-')) {
            return 'Il file firmato non si legge o non è un PDF.';
        }
        // autore del protocollo automatico: nell'iter per Uniticket l'ufficio riceve la email con i file per il ticket
        $errore = $this->lettere->concludiInTitulus($rifId, $contenuto, $numeri['protocollo'], $numeri['data'], $numeri['repertorio'], true, ProtocolloAutomaticoLettera::AUTORE);
        if ($errore === null) {
            $this->protocolla->programmaFile($rifId, $numeri['protocollo']);
        }

        return $errore;
    }

    public function respinto(int $rifId, string $nota): ?string
    {
        return $this->lettere->respintaInTitulus($rifId, $nota);
    }

    public function emailUfficio(int $rifId): array
    {
        $i = $this->lettere->incarico($rifId);

        return $i ? array_values(array_map('strval', $this->notifiche->emailOperatori($i))) : [];
    }
}
