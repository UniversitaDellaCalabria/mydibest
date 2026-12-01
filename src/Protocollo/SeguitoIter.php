<?php

declare(strict_types=1);

namespace App\Protocollo;

/**
 * Cosa succede al documento del portale quando l'iter «approva e firma» di Titulus finisce o non parte. Un tipo di documento (FSL, tesi, tutorato) la
 * implementa e la registra nel contenitore per il suo rifTipo, senza l'impronta del file:
 *
 *   $c->set(SeguitiIter::chiave('tutorato_lettera'), static fn (Container $c): SeguitoIter => $c->get(SeguitoLettera::class));
 *
 * I metodi restituiscono null se è andato tutto bene, altrimenti il motivo scritto per l'ufficio. concluso() deve reggere di essere richiamato: se non
 * riesce (o il processo muore) il giro successivo ci riprova.
 */
interface SeguitoIter
{
    /** Titulus non ha avviato l'iter: il documento passa al giro di prima (firma del Direttore nel portale). Il protocollo dopo la firma si chiede con senzaIter. */
    public function riserva(int $rifId, string $motivo): ?string;

    /**
     * Il Direttore ha firmato in Titulus (o l'ufficio ha caricato a mano il file giusto).
     *
     * @param array{protocollo: string, repertorio: string, data: string, avviso: string, nrecord: string, url: string, invio_id: int, utente_id: int|null, a_mano?: bool} $numeri a_mano: il file lo ha caricato e confermato l'ufficio
     * @param string $percorsoFile il PDF firmato; dopo il ritorno il file può essere cancellato: va copiato
     */
    public function concluso(int $rifId, array $numeri, string $percorsoFile): ?string;

    /** L'ufficio ha dichiarato che in Titulus il documento è stato respinto. */
    public function respinto(int $rifId, string $nota): ?string;

    /**
     * Gli indirizzi dell'ufficio che segue quel documento: ricevono gli avvisi (iter non partito, file da controllare).
     *
     * @return list<string>
     */
    public function emailUfficio(int $rifId): array;
}
