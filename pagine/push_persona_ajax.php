<?php
// push_persona_ajax.php - Le notifiche «persona» di chi è collegato: iscrizione di questo browser, disiscrizione, prova e scelta delle categorie.
// Qui arriva anche «entrato» (assets/js/assistenza-push.js): il recapito del browser segue chi è collegato.
ini_set('display_errors', 0);

require_once dirname(__DIR__) . '/middleware.php';

while (ob_get_level()) ob_end_clean();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$rispondi = function (array $dati, int $codice = 200) {
    http_response_code($codice);
    echo json_encode($dati, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};

$push = \App\Core\App::per($conn)->get(\App\Assistenza\Push\ServizioPush::class);
$uid = (int)$u_id;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    session_write_close();
    $endpoint = (string)($_GET['endpoint'] ?? '');
    $rispondi(['ok' => true, 'attivo' => $push->attivo(), 'chiave' => $push->chiavePubblica(), 'iscritto' => $endpoint !== '' && $push->iscrittoPersona($endpoint, $uid)]);
}

if (!(new \App\Auth\Csrf(new \App\Auth\SessioneNativa()))->valido($_POST['csrf_token'] ?? '')) $rispondi(['ok' => false, 'errore' => 'Sessione scaduta: ricarica la pagina.'], 403);
$azione = (string)($_POST['azione'] ?? '');
if ($azione === 'entrato') $_SESSION['push_allineato'] = $uid; // una volta per accesso (inc/push_dispositivo.php)
session_write_close();

if ($azione === 'entrato') {
    $push->entraPersona((string)($_POST['endpoint'] ?? ''), $uid);
    $rispondi(['ok' => true]);
}
if ($azione === 'iscrivi') {
    $err = $push->iscriviPersona($uid, (array)json_decode((string)($_POST['sottoscrizione'] ?? ''), true), (string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
    $rispondi($err === null ? ['ok' => true] : ['ok' => false, 'errore' => $err]);
}
if ($azione === 'disiscrivi') {
    $endpoint = (string)($_POST['endpoint'] ?? '');
    $push->disiscrivi($endpoint, \App\Assistenza\Push\SottoscrizioniRepository::PERSONA, $uid);
    $rispondi(['ok' => true, 'altri' => $push->inUso($endpoint)]);
}
if ($azione === 'rinnova') { // app Android: il token del telefono è cambiato, le iscrizioni di chi è collegato passano a quello nuovo
    $push->rinnova($uid, (string)($_POST['vecchio'] ?? ''), (string)($_POST['endpoint'] ?? ''));
    $rispondi(['ok' => true]);
}
if ($azione === 'preferenza') { // la scelta vale per chi è collegato, mai per un altro
    $err = $push->scegliCategoria($uid, (string)($_POST['categoria'] ?? ''), ($_POST['attiva'] ?? '') === '1');
    $rispondi($err === null ? ['ok' => true] : ['ok' => false, 'errore' => $err]);
}
if ($azione === 'prova') {
    $n = $push->avvisaPersona($uid, 'Notifiche attive', 'Funziona: le notifiche arrivano su questo dispositivo.', url_base_sito() . '/area_personale.php', 'prova', categoria: \App\Portale\CategorieAvvisi::PROVA);
    $rispondi($n > 0 ? ['ok' => true, 'inviate' => $n] : ['ok' => false, 'errore' => 'Non è partita nessuna notifica: controlla di averle attivate su questo dispositivo.']);
}
$rispondi(['ok' => false, 'errore' => 'Azione non valida.'], 400);
