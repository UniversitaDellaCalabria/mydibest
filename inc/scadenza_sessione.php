<?php
// inc/scadenza_sessione.php - La sessione scade dopo 2 ore senza attività (regola in App\Auth\ScadenzaSessione). Caricata da config.php a ogni richiesta,
// subito dopo session_start e prima della guardia della simulazione. A questo punto l'autoload non c'è ancora: lo si carica qui, solo se serve.
// Alla scadenza: via l'identità, nuovo identificativo di sessione, cookie «uscito» (niente accesso automatico dal SSO) e uscita completa da esci.php?scaduta=1,
// che chiude anche la sessione SAML: altrimenti «Accedi» farebbe rientrare la persona di prima senza password. L'avviso lo mostra logout-success.php.
// Le richieste di soli dati (AJAX, controlli automatici, immagini) non possono fare l'uscita: ricevono 401 e in sessione resta il segno «da chiudere»,
// così la prima pagina aperta dopo passa comunque da esci.php.
// «Resta collegato su questo telefono» (App\Auth\Passkey): chi ha il gettone sul telefono perde l'identità come tutti, ma invece che a esci.php va a
// «Conferma che sei tu» (conferma_identita.php). Lì la passkey lo fa rientrare; «Accedi» passa prima da esci.php?scaduta=1, quindi l'uscita completa
// si fa prima che chiunque possa usare il login di Ateneo. La pagina di conferma stessa prosegue: senza identità, è lì per ridarla.
if (empty($_SESSION['utente_id']) && empty($_SESSION['scadenza_da_chiudere'])) {
    unset($_SESSION['ultima_attivita']); // un'ora rimasta da un accesso precedente non deve far scadere il prossimo
} else {
    require_once dirname(__DIR__) . '/src/bootstrap.php';
    $__ora = time();
    $__script = (string)($_SERVER['SCRIPT_NAME'] ?? '');
    if (basename($__script) === 'nucleo.php') { $__script = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH); } // le API dell'app: chi è lo dice l'indirizzo
    $__esito = \App\Auth\ScadenzaSessione::valuta($_SESSION, $__ora, $__script, (string)($_SERVER['REQUEST_METHOD'] ?? 'GET'), $_GET);
    if ($__esito === \App\Auth\ScadenzaSessione::ATTIVITA) {
        $_SESSION[\App\Auth\ScadenzaSessione::CHIAVE] = $__ora;
    } elseif ($__esito === \App\Auth\ScadenzaSessione::SCADUTA) {
        if (!empty($_SESSION['utente_id'])) {
            foreach (\App\Auth\ScadenzaSessione::chiaviDaTogliere() as $__k) { unset($_SESSION[$__k]); }
            session_regenerate_id(true);
            (new \App\Auth\CookieUscito())->imposta(true);
            $_SESSION[\App\Auth\ScadenzaSessione::DA_CHIUDERE] = true;
        }
        if (!\App\Auth\Passkey\RimandoConferma::eLaPagina((string)($_SERVER['SCRIPT_NAME'] ?? ''))
            && !\App\Auth\ScadenzaSessione::pubblicaAncheScaduta($__script, (string)($_SERVER['REQUEST_METHOD'] ?? 'GET'))) {
            if (\App\Auth\ScadenzaSessione::chiedeDati($_SERVER)) {
                http_response_code(401);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['ok' => false, 'errore' => 'Sessione scaduta: ricarica la pagina.'], JSON_UNESCAPED_UNICODE);
            } else {
                $__conferma = \App\Auth\Passkey\RimandoConferma::indirizzo($_SERVER, $_COOKIE, $_SESSION, \App\Core\Ambiente::corrente()->nomeCookieRicorda());
                header('Location: ' . ($__conferma ?? \App\Auth\ScadenzaSessione::indirizzoUscita((string)($_SERVER['SCRIPT_NAME'] ?? ''))), true, 302);
            }
            exit;
        }
    }
    unset($__ora, $__script, $__esito, $__k);
}
