<?php
// prenotazione_risorsa.php - guscio: la scheda di una prenotazione a orario (chi, quando, servizi, risposte, cronologia; qui si approva, si rifiuta e si annulla) è
// App\Portale\Pagine\PaginaPrenotazioneRisorsa (rotta «prenotazione_risorsa», src/Portale/Instradamento/Rotte.php). Ci arriva chi è collegato; chi può vederla e che cosa può
// farne lo decide il servizio (App\Risorse\ServizioSchedaPrenotazione). Un mezzo «dal… al…» rimanda alla scheda del viaggio, prenotazione_mezzo.php.
require_once 'config.php';
require_once 'functions.php';
App\Http\Nucleo::serviFile(__FILE__);
