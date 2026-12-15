<?php

declare(strict_types=1);

namespace App\SosAule;

use App\Assistenza\Push\ServizioPush;

/**
 * Chi interviene in aula (referente, riserva, studente in servizio oggi) e non ha nessun dispositivo iscritto alle notifiche: gli SOS gli arrivano solo
 * per email. inc/push_invito.php glielo dice in evidenza, nell'area personale e nella Home da telefono. A servizio spento, o senza chiavi push, mai.
 */
final class InvitoNotificheSos
{
    public function __construct(private readonly ImpostazioniSos $impostazioni, private readonly CodaInterventi $coda, private readonly ServizioPush $push)
    {
    }

    /** @param array<string, mixed>|null $utente la riga di utenti */
    public function serve(?array $utente): bool
    {
        return $utente !== null && $this->impostazioni->aperto() && $this->push->attivo() && $this->coda->ammesso($utente) && !$this->push->haDispositivo((int) $utente['id']);
    }
}
