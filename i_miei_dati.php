<?php
// i_miei_dati.php - guscio: la pagina «I miei dati» (accesso ai propri dati, art. 15 GDPR) è App\Portale\Pagine\PaginaIMieiDati (rotta «i_miei_dati», src/Portale/Instradamento/Rotte.php).
require_once 'config.php';
require_once 'functions.php';
App\Http\Nucleo::serviFile(__FILE__);
