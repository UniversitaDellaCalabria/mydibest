<?php
// Prova via HTTP (ambiente locale acceso): admin/nuova_area.php rifiuta uno slug uguale al nome di una pagina, anche quando la pagina
// sta in pagine/ (riordino della radice, R3b). Senza il controllo l'area «contatti» non si aprirebbe mai: /contatti va alla pagina.
sezione("Nuova area: slug uguale a una pagina");

$pag = $http('/mydibest/admin/nuova_area.php', null, $jar);
$tok = preg_match('/name="csrf_token" value="([^"]+)"/', $pag['corpo'], $mt) ? $mt[1] : '';
prova($tok !== '', "admin/nuova_area.php: il modulo ha il token CSRF");

foreach (['contatti' => 'pagine/contatti.php', 'area' => 'area.php nella radice'] as $slug => $dove) {
    $r = $http('/mydibest/admin/nuova_area.php', ['crea_area' => '1', 'csrf_token' => $tok, 'titolo' => 'Prova slug ' . $slug, 'slug' => $slug], $jar);
    prova($r['codice'] === 200 && str_contains($r['corpo'], 'coincide con un file o una cartella del sito'),
        "nuova_area con slug «{$slug}» ({$dove}): rifiutato", "se è rossa, l'area «Prova slug {$slug}» è stata creata nel database locale: va tolta a mano");
}
