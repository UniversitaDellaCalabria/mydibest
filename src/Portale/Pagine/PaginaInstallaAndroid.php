<?php

declare(strict_types=1);

namespace App\Portale\Pagine;

use App\Http\Pagina;
use App\Http\Richiesta;
use App\Http\Risposta;
use App\Http\Vista;

/**
 * «Usa MyDiBEST sul tuo Android» (installa_android.php): la guida per scaricare e installare l'APK dell'app e attivare le notifiche
 * (la sorella di PaginaInstallaIphone). L'APK sta tra i «Releases» del repository pubblico dell'app (github.com/UniversitaDellaCalabria/mydibest-android).
 * Quando esce una versione nuova si cambia solo VERSIONE, APK e DIMENSIONE qui sotto; quando l'app sarà su Google Play si cambia il primo riquadro del modello.
 * Pagina pubblica; i dati arrivano al modello viste/pubblico/installa_android.php.
 */
final class PaginaInstallaAndroid implements Pagina
{
    private const VERSIONE = '2.1';
    private const APK = 'https://github.com/UniversitaDellaCalabria/mydibest-android/releases/download/b-2.1/MyDiBEST-2.1.apk';
    private const DIMENSIONE = '9 MB';
    private const ELENCO_VERSIONI = 'https://github.com/UniversitaDellaCalabria/mydibest-android/releases';

    public function __invoke(Richiesta $r): Risposta
    {
        return Risposta::html(Vista::pagina(
            'Usa MyDiBEST sul tuo Android',
            Vista::rendi('pubblico/installa_android', [
                'versione' => self::VERSIONE,
                'apk' => self::APK,
                'dimensione' => self::DIMENSIONE,
                'elenco_versioni' => self::ELENCO_VERSIONI,
            ]),
            ['descrizione' => 'Come scaricare e installare l\'app MyDiBEST sul telefono Android e ricevere le notifiche.']
        ));
    }
}
