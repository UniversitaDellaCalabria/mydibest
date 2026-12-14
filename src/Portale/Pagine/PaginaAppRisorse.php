<?php

declare(strict_types=1);

namespace App\Portale\Pagine;

use App\Auth\Sessione;
use App\Auth\UtenteRepository;
use App\Http\Pagina;
use App\Http\Richiesta;
use App\Http\Risposta;
use App\Portale\RisorsePerApp;

/** API dell'app Android: GET api/app/v1/risorse → {ok, gruppi}: le aree e le risorse che la persona può prenotare (App\Portale\RisorsePerApp). */
final class PaginaAppRisorse implements Pagina
{
    public function __construct(
        private readonly Sessione $sessione,
        private readonly UtenteRepository $utenti,
        private readonly RisorsePerApp $risorse,
    ) {
    }

    public function __invoke(Richiesta $r): Risposta
    {
        if ($r->metodo() !== 'GET') {
            return Risposta::json(['ok' => false, 'errore' => 'Azione non valida.'], 405);
        }
        $id = (int) $this->sessione->leggi('utente_id');
        $utente = $id > 0 ? $this->utenti->perId($id) : null;
        if (!$utente) {
            return Risposta::json(['ok' => false, 'errore' => 'Non sei collegato.'], 401);
        }

        return Risposta::json(['ok' => true, 'gruppi' => $this->risorse->gruppi($utente)]);
    }
}
