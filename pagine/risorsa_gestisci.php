<?php
// risorsa_gestisci.php - guscio: «Gestisci la risorsa» è App\Portale\Pagine\PaginaGestisciRisorsa (rotta «risorsa_gestisci», src/Portale/Instradamento/Rotte.php).
// Non sta nel pannello: ci entra chi gestisce la risorsa (amministratore, gestore dell'area, referente: App\Risorse\PermessiRisorsa).
require_once 'config.php';
require_once 'functions.php';
App\Http\Nucleo::serviFile(__FILE__);
