<?php
// cerca_personale.php - Ricerca nell'anagrafe del personale di Ateneo (JSON) per referenti e abilitazioni.
// Solo per chi lavora nel pannello: amministratori, gestori di almeno un'area o un evento, Ufficio didattico e referenti dei consigli.
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../functions.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

// Dalla sessione solo l'id: i ruoli si leggono dal database
$uid = (int)($_SESSION['utente_id'] ?? 0);
$utente = $uid > 0 ? \App\Core\App::get(\App\Auth\UtenteRepository::class)->perId($uid) : null;
$sec = explode(',', (string)($utente['ruoli_secondari'] ?? ''));
$ok = \App\Auth\Permessi::eAmministratoreDa($utente) || (int)($utente['ruolo_id'] ?? 0) === 2 || in_array('2', $sec, true);
if ($utente && !$ok) {
    $ok = utente_ha_abilitazioni($conn, $uid); // abilitati a un perimetro (progetti, eventi, FSL) o gestori di un'area o di un evento
}
if ($utente && !$ok) {
    // Ufficio didattico e referenti dei consigli (referenti, componenti, docenti delle lettere di incarico)
    $ok = utente_gestisce_didattica($conn, $utente) || (bool)consigli_referente($conn, $utente);
}
if (!$ok) { http_response_code(403); echo json_encode(['errore' => 'Accesso non consentito']); exit; }
session_write_close();

$q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 80);
$gruppo = (string)($_GET['gruppo'] ?? '');
$ruolo = preg_replace('/[^A-Z0-9]/', '', strtoupper((string)($_GET['ruolo'] ?? '')));
$struttura = preg_replace('/[^A-Za-z0-9.]/', '', (string)($_GET['struttura'] ?? ''));
// Serve almeno un filtro: 2 lettere del nome oppure ruolo/struttura
if (mb_strlen($q) < 2 && $ruolo === '' && $struttura === '' && !isset(GRUPPI_PERSONALE[$gruppo])) { echo json_encode(['risultati' => []]); exit; }
echo json_encode(['risultati' => cerca_personale($conn, $q, $gruppo, $ruolo, $struttura, 25)], JSON_UNESCAPED_UNICODE);
