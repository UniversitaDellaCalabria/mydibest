<?php
// uso.php - guscio: Sistema › Uso del portale è App\Portale\Pagine\PaginaUso (rotta «admin/uso», src/Portale/Instradamento/Rotte.php).
// L'accesso lo decide il Nucleo PRIMA della pagina (PermessiPagine: solo amministratori).
require_once '../config.php';
require_once '../functions.php';
App\Http\Nucleo::serviFile(__FILE__);
