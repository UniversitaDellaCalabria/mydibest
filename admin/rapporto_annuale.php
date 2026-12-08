<?php
// rapporto_annuale.php - guscio: Sistema › Rapporto annuale è App\Portale\Pagine\PaginaRapportoAnnuale (rotta «admin/rapporto_annuale»,
// src/Portale/Instradamento/Rotte.php). L'accesso lo decide il Nucleo PRIMA della pagina (PermessiPagine: solo amministratori).
require_once '../config.php';
require_once '../functions.php';
App\Http\Nucleo::serviFile(__FILE__);
