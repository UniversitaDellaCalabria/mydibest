<?php
// ingresso.php - Punto d'ingresso delle pagine in pagine/ (riordino della radice, documentazione/piano_riordino_radice.md): il .htaccess (regola 2)
// e strumenti/locale/router.php ci mandano /agenda.php o /agenda quando nella radice il file non c'è ma c'è pagine/agenda.php. L'indirizzo non
// cambia, e la pagina vede ciò che vedeva dalla radice: lavora dalla radice (chdir, così i require senza percorso e uploads/… restano validi) e
// trova in SCRIPT_NAME e PHP_SELF il suo indirizzo pubblico (/mydibest/agenda.php: menu attivo, CSP, Richiesta::cartellaDi…).
// Chiamato direttamente (/ingresso.php, anche /ingresso.php/agenda.php) o con un nome che non è una pagina: 404 di testo, come nucleo.php, senza
// aprire database e sessione. Nessuna variabile resta in giro: la pagina parte con lo stesso ambito globale di prima.
$__ingresso_cartella = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? ''))), '/');   // es. /mydibest
$__ingresso_percorso = (string) preg_replace('#/+#', '/', rawurldecode((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH)));
$__ingresso_nome = str_starts_with($__ingresso_percorso, $__ingresso_cartella . '/')
    ? (string) preg_replace('/\.php$/', '', substr($__ingresso_percorso, strlen($__ingresso_cartella) + 1)) : '';
if (str_contains($__ingresso_percorso, 'ingresso.php') || !preg_match('/^[a-zA-Z0-9_-]+$/', $__ingresso_nome)
    || !is_file(__DIR__ . '/pagine/' . $__ingresso_nome . '.php')) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Pagina non trovata.');
}
chdir(__DIR__);
$_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = $__ingresso_cartella . '/' . $__ingresso_nome . '.php';
$_SERVER['SCRIPT_FILENAME'] = __DIR__ . '/pagine/' . $__ingresso_nome . '.php';
unset($__ingresso_cartella, $__ingresso_percorso, $__ingresso_nome);
require $_SERVER['SCRIPT_FILENAME'];
