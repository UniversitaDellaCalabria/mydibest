<?php

declare(strict_types=1);

namespace App\Portale;

use App\Auth\Abilitazioni\ServizioAbilitazioni;
use App\Auth\Permessi;
use App\Auth\PermessiFabbrica;
use App\Auth\Sessione;
use App\Auth\UtenteRepository;
use App\Portale\Area\AreeGestite;

/**
 * Chi ha qualcosa da gestire nel pannello (App\Auth\Permessi::haSezioni()) vede il link «Pannello Gestori» nel menu del sito, anche senza il gruppo
 * «Gestori». La testata è in ogni pagina: la risposta si calcola una volta ogni pochi minuti per sessione (e per persona: con «Entra come» la sessione
 * cambia utente). Le aree si leggono come in App\Portale\Pannello\ContestoPannello.
 */
final class IngressoPannello
{
    /** Secondi per cui la risposta in sessione resta valida. */
    public const DURATA = 600;

    private const CHIAVE = 'ingresso_pannello';

    public function __construct(
        private Sessione $sessione,
        private UtenteRepository $utenti,
        private ServizioAbilitazioni $abilitazioni,
        private AreeGestite $areeGestite,
        private PermessiFabbrica $fabbrica,
    ) {
    }

    public function aperto(int $utenteId, int $ora): bool
    {
        if ($utenteId <= 0) {
            return false;
        }
        $c = $this->sessione->leggi(self::CHIAVE);
        if (is_array($c) && ($c['utente'] ?? 0) === $utenteId && $ora - (int) ($c['ora'] ?? 0) < self::DURATA && $ora >= (int) ($c['ora'] ?? 0)) {
            return (bool) $c['si'];
        }
        try {
            $si = $this->calcola($utenteId);
        } catch (\Throwable $e) {
            error_log('Link «Pannello Gestori»: ' . $e->getMessage());
            $si = false;
        }
        $this->sessione->scrivi(self::CHIAVE, ['utente' => $utenteId, 'ora' => $ora, 'si' => $si]);

        return $si;
    }

    private function calcola(int $utenteId): bool
    {
        $utente = $this->utenti->perId($utenteId);
        if ($utente === null) {
            return false;
        }
        $amministratore = Permessi::eAmministratoreDa($utente);
        $areeAmbito = $amministratore ? [] : $this->abilitazioni->areeDaAmbiti($utenteId);
        $disponibili = $this->areeGestite->perUtente($utenteId, $amministratore, array_map('intval', $areeAmbito));

        // l'area aperta non serve: haSezioni() guarda i permessi sui moduli e l'elenco delle aree
        return $this->fabbrica->per($utente, null, $disponibili)->haSezioni();
    }
}
