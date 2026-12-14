<?php

declare(strict_types=1);

namespace App\Pubblicazioni;

use App\Core\Esito;

/**
 * «Approva» e «Respingi» di chi approva una richiesta di pubblicazione, con le email e le notifiche che partono dopo: la stessa sequenza per la pagina
 * approva_pubblicazioni.php e per l'app. Le regole (chi può, quale passaggio, il motivo obbligatorio, il file Excel) stanno in ApprovazionePubblicazioni.
 */
final class DecisionePubblicazione
{
    public function __construct(
        private readonly ApprovazionePubblicazioni $approvazione,
        private readonly CorrezionePubblicazione $correzione,
        private readonly NotifichePubblicazioni $notifiche,
    ) {
    }

    /**
     * @param array<string, mixed> $utente la riga di utenti di chi decide
     * @param string $fase lo stato che la persona ha visto
     * @param string|null $versione per chi controlla e approva senza il modulo di correzione: l'impronta dei testi che ha letto (null = non si controlla)
     */
    public function esegui(int $id, array $utente, bool $respingi, string $motivo, string $fase, ?string $versione = null): Esito
    {
        $esito = match (true) {
            $respingi => $this->approvazione->respingi($id, $utente, $motivo, $fase),
            $versione !== null && $fase === CorrezionePubblicazione::FASE => $this->correzione->approvaVisto($id, $utente, $versione),
            default => $this->approvazione->approva($id, $utente, $fase),
        };
        if ($esito->riuscito) {
            $this->notifiche->richiestaDecisa($id, $utente, $fase);
        }

        return $esito;
    }
}
