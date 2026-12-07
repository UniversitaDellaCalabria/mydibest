<?php
// prenotazione_mezzo.php - guscio: la scheda di una prenotazione di un mezzo «dal… al…» (ritiro e riconsegna) è App\Portale\Pagine\PaginaMezzo
// (rotta «prenotazione_mezzo», src/Portale/Instradamento/Rotte.php). Ci arriva chi è collegato; chi può operare lo decide la pagina (App\Risorse\ServizioMezzo).
require_once 'config.php';
require_once 'functions.php';
App\Http\Nucleo::serviFile(__FILE__);
