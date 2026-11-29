<?php
// stampa_attestato.php - Attestato personale (PDF da stampare), con codice e QR di verifica.
// Eventi: dopo il check-in. Progetti: solo se prevedono attestati e a progetto concluso; nei progetti
// per le scuole gli attestati sono quelli degli studenti (attestati_gruppo.php).
require_once 'config.php'; // apre la sessione con i parametri sicuri del cookie
require_once 'functions.php';

sync_sso_user($conn);

$code = trim((string)($_GET['code'] ?? ''));
if ($code === '') { die("Codice di sicurezza non valido."); }
// Prima l'accesso e poi la ricerca: senza accesso la risposta non dice se il codice esiste. Dopo l'accesso si torna qui (link nelle email).
if (empty($_SESSION['utente_id'])) { header('Location: saml_login.php?redirect=' . urlencode('stampa_attestato.php?code=' . urlencode($code))); exit; }
// Il codice non si deve poter indovinare provando a raffica: numero limitato di tentativi FALLITI per indirizzo
if (limite_superato('stampa_attestato', 30, 3600)) {
    while (ob_get_level() > 0) ob_end_clean();
    http_response_code(429);
    exit('Troppi tentativi ravvicinati. Riprova più tardi.');
}

$base = get_attestato($conn, $code);
if (!$base) { registra_tentativo_fallito('stampa_attestato'); die("Nessun dato trovato per questo codice."); }
$p = prenotazione_per_attestati($conn, (int)$base['id']);

$avviso = fn($titolo, $testo) => die("<div style='text-align:center; font-family:sans-serif; margin-top:50px;'><h2 style='color:#dc3545;'>" . htmlspecialchars($titolo) . "</h2><p>" . $testo . "</p></div>");

// CONTROLLO DI SICUREZZA
if ((int)$p['presente'] !== 1) {
    $avviso("Attestato non disponibile", "Questo attestato viene generato solo per gli utenti che hanno fisicamente partecipato all'evento (check-in effettuato).");
}
if (!puo_vedere_prenotazione($p)) { die("Accesso negato. Non sei autorizzato a visualizzare questo attestato."); }

// Regole dei progetti
$regola = regola_attestato_evento($conn, (int)$p['evento_id']);
if ($regola === 'no') $avviso("Attestato non previsto", ($p['evento_tipo'] ?? '') === 'progetto' ? "Questo progetto non prevede attestati di partecipazione." : "Questo evento non rilascia attestati di partecipazione: la presenza è registrata solo per le statistiche.");
if ($regola === 'attendi') $avviso("Attestato non ancora disponibile", "L'attestato sarà disponibile al termine del progetto.");
if ($regola === 'gruppo') {
    header('Location: attestati_gruppo.php?code=' . urlencode($code));
    exit;
}

$dati = dati_attestato($p, trim($p['nome'] . ' ' . $p['cognome']), (string)$p['codice_prenotazione'], (string)($base['matricola_effettiva'] ?? ''))
      + ['file' => 'attestato_' . slug_file($p['cognome'] . ' ' . $p['nome'])];
echo pagina_attestati([$dati], 'Attestato - ' . $p['nome'] . ' ' . $p['cognome']);
