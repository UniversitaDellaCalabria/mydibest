<?php

declare(strict_types=1);

namespace App\Iscrizioni;

use App\Auth\Permessi;
use App\Auth\PermessiFabbrica;
use App\Auth\UtenteRepository;
use App\Portale\AreeRepository;

/**
 * «Questa persona può vedere questa prenotazione»: è la regola unica di allegati, attestati e ricevute. Il titolare (il suo account, o la sua email
 * VERIFICATA) oppure lo staff di QUELLA prenotazione: gli amministratori e chi gestisce gli iscritti della sua area o della sua attività, con le
 * stesse regole del pannello. Il ruolo «gestore» da solo non basta, e tutto si legge dal database, non dalla sessione.
 *
 * L'utente è la riga di utenti (null = non collegato). La prenotazione porta utente_id, email, evento_id e pagina_id (l'area dell'attività).
 */
final class AccessoPrenotazione
{
    public function __construct(
        private readonly PermessiFabbrica $permessi,
        private readonly AreeRepository $aree,
    ) {
    }

    /**
     * @param array<string, mixed>|null $utente
     * @param array<string, mixed>      $p
     */
    public function puoVedere(?array $utente, array $p): bool
    {
        return $this->titolare($utente, $p) || $this->staff($utente, $p);
    }

    /**
     * @param array<string, mixed>|null $utente
     * @param array<string, mixed>      $p
     */
    public function titolare(?array $utente, array $p): bool
    {
        if ($utente === null) {
            return false;
        }
        $email = UtenteRepository::emailVerificata($utente);

        return (int) ($p['utente_id'] ?? 0) === (int) $utente['id']
            || ($email !== null && strtolower(trim((string) ($p['email'] ?? ''))) === $email);
    }

    /**
     * @param array<string, mixed>|null $utente
     * @param array<string, mixed>      $p
     */
    public function staff(?array $utente, array $p): bool
    {
        if ($utente === null) {
            return false;
        }
        if (Permessi::eAmministratoreDa($utente)) {
            return true;
        }
        $areaId = (int) ($p['pagina_id'] ?? 0);
        $area = $areaId > 0 ? $this->aree->perId($areaId) : null;
        if ($area === null) {
            return false;
        }
        $permessi = $this->permessi->per($utente, $area);

        return $permessi->gestisceIscritti()
            && ($permessi->gestoreArea() || in_array((int) ($p['evento_id'] ?? 0), array_map('intval', $permessi->attivitaPermesse()), true));
    }
}
