<?php
// diario_bordo.php - guscio: l'indirizzo vecchio del diario di bordo (nelle email già inviate) porta con un 302 alla scheda del viaggio, prenotazione_mezzo.php
// (App\Portale\Pagine\PaginaDiarioBordo, rotta «diario_bordo» in src/Portale/Instradamento/Rotte.php). Il diario si scrive lì, a tratte.
require_once 'config.php';
require_once 'functions.php';
App\Http\Nucleo::serviFile(__FILE__);
