<?php
// inc/rientro_app.php - «Resta collegato su questo telefono»: nessuno è entrato ma il telefono ha il suo gettone → la pagina «Conferma che sei tu»
// (conferma_identita.php), che chiede la passkey e poi porta dove la persona voleva andare (per esempio alla pagina di una notifica).
// Caricata da config.php dopo inc/scadenza_sessione.php. Senza il cookie non fa niente; non tocca il database: che il gettone valga lo controlla
// la pagina (la regola sta in App\Auth\Passkey\RimandoConferma). Solo quando si apre una pagina: un invio di modulo non si rimanda.
if (empty($_SESSION['utente_id']) && ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && !empty($_COOKIE[\App\Core\Ambiente::corrente()->nomeCookieRicorda()])) {
    require_once dirname(__DIR__) . '/src/bootstrap.php';
    $__conferma = \App\Auth\Passkey\RimandoConferma::indirizzo($_SERVER, $_COOKIE, $_SESSION, \App\Core\Ambiente::corrente()->nomeCookieRicorda());
    if ($__conferma !== null) {
        header('Location: ' . $__conferma, true, 302);
        exit;
    }
    unset($__conferma);
}
