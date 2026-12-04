<?php
// gestori.php - guscio: Persone e permessi › Chi gestisce cosa è App\Portale\Pagine\PaginaGestori (rotta «admin/gestori»,
// src/Portale/Instradamento/Rotte.php). L'accesso lo decide il Nucleo PRIMA della pagina (PermessiPagine: solo amministratori).
require_once '../config.php';
require_once '../functions.php';
App\Http\Nucleo::serviFile(__FILE__);
