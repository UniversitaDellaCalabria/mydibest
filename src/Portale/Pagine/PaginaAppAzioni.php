<?php

declare(strict_types=1);

namespace App\Portale\Pagine;

use App\Auth\ScadenzaSessione;
use App\Auth\Sessione;
use App\Auth\UtenteRepository;
use App\Http\Pagina;
use App\Http\Richiesta;
use App\Http\Risposta;
use App\Portale\AzioniRapide;

/**
 * API dell'app Android: GET api/app/v1/azioni[?sono=studente|personale|scuola|azienda] → {ok, collegato, nome, scaduta, scelte, sono, azioni, accedi}.
 * I pulsanti «Cosa vuoi fare?» della Home (App\Portale\AzioniRapide). PUBBLICA: risponde anche a chi non è entrato e a sessione scaduta
 * (inc/scadenza_sessione.php toglie l'identità e la lascia passare: qui chi è scaduto è uno che non è entrato).
 */
final class PaginaAppAzioni implements Pagina
{
    public function __construct(
        private readonly Sessione $sessione,
        private readonly UtenteRepository $utenti,
        private readonly AzioniRapide $azioni,
    ) {
    }

    public function __invoke(Richiesta $r): Risposta
    {
        if ($r->metodo() !== 'GET') {
            return Risposta::json(['ok' => false, 'errore' => 'Metodo non ammesso.'], 405);
        }
        $uid = (int) $this->sessione->leggi('utente_id');
        $utente = $uid > 0 ? $this->utenti->perId($uid) : null;
        $sono = (string) $r->query('sono', '');
        if ($utente !== null || !AzioniRapide::sceltaValida($sono)) {
            $sono = '';
        }

        return Risposta::json([
            'ok' => true,
            'collegato' => $utente !== null,
            'nome' => $utente !== null ? trim((string) ($utente['nome'] ?? '')) : '',
            'scaduta' => $utente === null && (bool) $this->sessione->leggi(ScadenzaSessione::DA_CHIUDERE),
            'scelte' => $utente === null ? AzioniRapide::scelte() : [],
            'sono' => $sono,
            'azioni' => $this->azioni->per($utente, $sono),
            // l'area personale chiede l'accesso (o la conferma, a chi ha «Resta collegato»)
            'accedi' => 'area_personale.php',
        ]);
    }
}
