<?php
// richiesta_allegato.php - guscio: il file allegato a una richiesta (?id=N) è App\Portale\Pagine\PaginaAllegatoRichiestaRisorsa (rotta «richiesta_allegato»).
// La cartella uploads/richieste_risorse/ è chiusa al web: i file si scaricano solo da qui, dopo il controllo di chi li chiede.
require_once 'config.php';
require_once 'functions.php';
App\Http\Nucleo::serviFile(__FILE__);
