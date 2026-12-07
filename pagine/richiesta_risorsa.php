<?php
// richiesta_risorsa.php - guscio: il modulo (?risorsa=N) e la scheda (?c=CODICE) delle richieste ai laboratori a campioni sono App\Portale\Pagine\PaginaRichiestaRisorsa
// (rotta «richiesta_risorsa», src/Portale/Instradamento/Rotte.php). Ci arriva chi è collegato; chi può vedere cosa lo decide la pagina (App\Risorse\ServizioRichieste).
require_once 'config.php';
require_once 'functions.php';
App\Http\Nucleo::serviFile(__FILE__);
