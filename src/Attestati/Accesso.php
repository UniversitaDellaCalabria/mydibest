<?php

declare(strict_types=1);

namespace App\Attestati;

use App\Auth\UtenteRepository;
use App\Iscrizioni\AccessoPrenotazione;

/**
 * Chi può vedere attestati, elenco degli studenti e autorizzazione della scuola di una prenotazione (regola: App\Iscrizioni\AccessoPrenotazione).
 * Dalla sessione arriva solo l'id di chi è collegato: ruoli ed email si leggono dal database.
 */
final class Accesso
{
    public function __construct(
        private readonly UtenteRepository $utenti,
        private readonly AccessoPrenotazione $regola,
    ) {
    }

    /**
     * Amministratore, o chi gestisce gli iscritti dell'area o dell'attività di questa prenotazione.
     *
     * @param array<string, mixed> $p prenotazione (utente_id, email, evento_id, pagina_id)
     */
    public function eStaff(array $p, int $utenteId): bool
    {
        return $this->regola->staff($this->utenti->perId($utenteId), $p);
    }

    /**
     * Il titolare della prenotazione oppure il suo staff.
     *
     * @param array<string, mixed> $p prenotazione (utente_id, email, evento_id, pagina_id)
     */
    public function puoVedere(array $p, int $utenteId): bool
    {
        return $this->regola->puoVedere($this->utenti->perId($utenteId), $p);
    }
}
