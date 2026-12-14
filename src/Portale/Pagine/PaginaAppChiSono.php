<?php

declare(strict_types=1);

namespace App\Portale\Pagine;

use App\Auth\Csrf;
use App\Auth\GruppiUtente;
use App\Auth\Sessione;
use App\Auth\UtenteRepository;
use App\Core\Orologio;
use App\Http\Pagina;
use App\Http\Richiesta;
use App\Http\Risposta;
use App\Portale\AvvisiRicevuti;
use App\Portale\ContatoreDaFare;

/**
 * API dell'app Android: «chi sono» (GET api/app/v1/chi-sono, JSON). La chiama l'app, non il browser, con i cookie della sua WebView: vale la
 * stessa sessione delle pagine, quindi le stesse persone e gli stessi permessi. Senza accesso risponde 401: l'app non sa chi è e non mostra numeri.
 * È una lettura che l'app fa da sola: non conta come attività della sessione (App\Auth\ScadenzaSessione).
 * `csrf` serve alle azioni delle schermate native: come per ogni rotta, un POST senza quel token lo ferma il Nucleo.
 */
final class PaginaAppChiSono implements Pagina
{
    public function __construct(
        private readonly Sessione $sessione,
        private readonly UtenteRepository $utenti,
        private readonly GruppiUtente $gruppi,
        private readonly ContatoreDaFare $daFare,
        private readonly Csrf $csrf,
        private readonly Orologio $orologio,
        private readonly AvvisiRicevuti $avvisi,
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

        return Risposta::json([
            'ok' => true,
            'nome' => trim((string) ($utente['nome'] ?? '') . ' ' . (string) ($utente['cognome'] ?? '')),
            'ruoli' => $this->gruppi->nomi($utente),
            'da_fare' => $this->daFare->numero($id, $this->orologio->adesso()->getTimestamp()),
            'notifiche_non_lette' => $this->avvisi->nonLetti($id),
            'csrf' => (string) $this->csrf->token(),
        ]);
    }
}
