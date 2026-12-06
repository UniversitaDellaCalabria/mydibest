<?php
// prenotazioni.php - guscio: la pagina «Prenotazioni» (le aree di aule, laboratori e parco auto, divise per tipo di risorsa, e i collegamenti personali) è
// App\Portale\Pagine\PaginaPrenotazioni (rotta «prenotazioni», src/Portale/Instradamento/Rotte.php). È un FILE: la cartella /prenotazioni/ di LibreBooking è un'altra cosa.
require_once 'config.php';
require_once 'functions.php';
App\Http\Nucleo::serviFile(__FILE__);
