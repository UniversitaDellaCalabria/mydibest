<?php

declare(strict_types=1);

namespace App\Portale\Pagine;

use App\Http\Pagina;
use App\Http\Richiesta;
use App\Http\Risposta;
use App\Http\Vista;

/**
 * «Usa MyDiBEST sul tuo iPhone» (installa_iphone.php): la guida per mettere il portale nella schermata Home di un iPhone, dove si comporta
 * come un'app e, da iOS 16.4, può ricevere le notifiche. Non c'è un'app nell'App Store: la strada è la web app installabile (manifest.json + sw.js).
 * Pagina pubblica, senza dati: i passi sono scritti nel modello viste/pubblico/installa_iphone.php, che riconosce da sé il telefono e se la
 * pagina è già aperta dall'icona.
 */
final class PaginaInstallaIphone implements Pagina
{
    public function __invoke(Richiesta $r): Risposta
    {
        return Risposta::html(Vista::pagina(
            'Usa MyDiBEST sul tuo iPhone',
            Vista::rendi('pubblico/installa_iphone'),
            ['descrizione' => 'Come aggiungere MyDiBEST alla schermata Home dell\'iPhone e ricevere le notifiche.']
        ));
    }
}
