<?php

declare(strict_types=1);

namespace App\Portale\Pagine;

use App\Http\Pagina;
use App\Http\Richiesta;
use App\Http\Risposta;

/**
 * L'indirizzo VECCHIO del diario di bordo (diario_bordo.php?c=CODICE): è nelle email già inviate e nei collegamenti salvati, quindi non muore. Il diario ora si scrive
 * nella scheda del viaggio (prenotazione_mezzo.php, PaginaMezzo): qui c'è solo il rimando (302) con lo stesso codice. Non decide l'accesso e non legge il database:
 * chi non è collegato, o non può vedere il viaggio, lo trova nella pagina nuova (login o 403). Senza un codice valido si va all'area personale.
 */
final class PaginaDiarioBordo implements Pagina
{
    public function __invoke(Richiesta $r): Risposta
    {
        $codice = preg_replace('/[^A-Z0-9-]/', '', strtoupper((string) $r->query('c', '')));

        return Risposta::vai($codice !== '' ? PaginaMezzo::url($codice) : 'area_personale.php', 302);
    }
}
