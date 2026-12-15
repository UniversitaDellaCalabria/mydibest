<?php

declare(strict_types=1);

namespace App\Pubblicazioni;

use App\Core\Database;

/**
 * Migrazione v179: il passaggio del primo approvatore non c'è più. Le richieste ferme lì («da_approvare») vanno al passaggio dopo: a chi controlla, se qualcuno che controlla ha un
 * account collegato, altrimenti al Direttore (la stessa regola di ApprovazionePubblicazioni::statoDopo). Non parte nessuna email: compaiono tra quelle «Da approvare» di chi deve farle.
 * Le persone della lista restano con le loro voci e diventano «Informati all'invio» senza toccare il database. Ripetibile: nessuno scrive più «da_approvare».
 */
final class MigrazionePrimiApprovatori
{
    /** @return int le richieste spostate */
    public static function esegui(Database $db): int
    {
        return max(0, $db->esegui(
            "UPDATE pubblicazioni SET stato = IF(EXISTS (SELECT 1 FROM pubblicazioni_persone p JOIN utenti u ON u.persona_id = p.persona_id WHERE p.ruolo = 'revisore'), 'da_rivedere', 'da_decidere')
             WHERE stato = 'da_approvare'"
        ));
    }
}
