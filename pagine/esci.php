<?php
require_once dirname(__DIR__) . '/inc/ambiente.php'; // ambiente di prova: nome della sessione e del cookie «uscito»
if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax']);
    session_start();
}

// 0. Da ora niente accesso automatico dalla sessione SSO di Ateneo (che può sopravvivere al logout
//    e alla chiusura del browser): si rientra solo con "Accedi" (saml_login.php cancella il cookie).
//    Stesso nome e parametri di imposta_cookie_uscito() in functions.php.
setcookie(COOKIE_USCITO, '1', ['expires' => time() + 30 * 86400, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax']);

// Uscita per inattività (inc/scadenza_sessione.php): dall'indirizzo si prende solo un sì/no, che logout-success.php trasforma nell'avviso
$pagina_uscita = 'logout-success.php' . (($_GET['scaduta'] ?? null) === '1' ? '?scaduta=1' : '');

// «Esci» scollega anche questo telefono (gettone di «Resta collegato»). Non nell'uscita per inattività, né durante «Entra come…»
$gettone_telefono = $_COOKIE[\App\Core\Ambiente::corrente()->nomeCookieRicorda()] ?? '';
if (($_GET['scaduta'] ?? null) !== '1' && empty($_SESSION['simula']) && is_string($gettone_telefono) && $gettone_telefono !== '') {
    require_once dirname(__DIR__) . '/src/bootstrap.php';
    \App\Auth\Passkey\UscitaTelefono::scollega(new \App\Sistema\FileEnv(FILE_ENV), dirname(__DIR__), $gettone_telefono, !AMBIENTE_LOCALE);
}

// 1. Svuota i dati applicativi dalla sessione e distruggi subito la sessione PHP.
//    SimpleSAML usa la propria sessione (cookie "SimpleSAML"), separata da PHPSESSID,
//    quindi distruggere qui la sessione PHP non impedisce il flusso SLO.
$_SESSION = [];
if (ini_get("session.use_cookies")) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000,
        $params["path"], $params["domain"],
        $params["secure"], $params["httponly"]
    );
}
session_destroy();

// 2. SAML Single Log-Out: invalida la sessione SSO sull'IdP di Ateneo
$simplesaml_path = '/opt/simplesamlphp/lib/_autoload.php';
if (file_exists($simplesaml_path)) {
    require_once $simplesaml_path;
    $as = new \SimpleSAML\Auth\Simple('default-sp');
    // Indirizzo del portale (URL_SITO del .env, vedi App\Core\Sito). Solo l'autoload delle classi: questa pagina non carica config.php né functions.php.
    require_once dirname(__DIR__) . '/src/bootstrap.php';
    $env_logout = new \App\Sistema\FileEnv(FILE_ENV);
    $return_url = (new \App\Core\Sito(dirname(__DIR__), $env_logout->valore('URL_SITO'), null, $env_logout->valore('HOST_AMMESSI')))->urlBase() . '/' . $pagina_uscita;
    $as->logout($return_url);
    // Non arriva mai qui se SAML era attivo
}

// 3. Fallback (SimpleSAML non installato o utente non autenticato via SAML):

header("Location: " . $pagina_uscita);
exit;
