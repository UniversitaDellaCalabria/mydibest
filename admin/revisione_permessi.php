<?php
// revisione_permessi.php - guscio: Sistema › Revisione dei permessi è App\Portale\Pagine\PaginaRevisionePermessi (rotta «admin/revisione_permessi»,
// src/Portale/Instradamento/Rotte.php). L'accesso lo decide il Nucleo PRIMA della pagina (PermessiPagine: solo amministratori).
require_once '../config.php';
require_once '../functions.php';
App\Http\Nucleo::serviFile(__FILE__);
