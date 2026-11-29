<?php
// Prove via HTTP delle pagine del modulo Iscritti (ambiente locale acceso): pannello iscritti, partecipanti, scanner, messaggi, badge,
// stampa della lista, form builder, endpoint dei messaggi non letti e cron (accesso negato).
sezione("Modulo Iscritti: pagine");
$senza_errori = fn(array $r) => $r['codice'] === 200 && !str_contains($r['corpo'], 'Fatal error') && !str_contains($r['corpo'], 'Warning:') && !str_contains($r['corpo'], 'Uncaught');

foreach (['iscritti.php?p_id=1', 'iscritti.php?p_id=1&f_turno=100', 'iscritti.php?p_id=1&f_stato=confermata', 'iscritti.php?p_id=1&f_cerca=rossi&f_data_da=2020-01-01&f_data_fine=2999-12-31',
          'iscritti.php?p_id=1&archivio=1', 'iscritti.php?p_id=2', 'iscritti.php?p_id=1&page=99', 'partecipanti.php?p_id=1', 'partecipanti.php?p_id=2', 'scanner.php?p_id=1', 'scanner.php?p_id=1&turno=100',
          'messaggi.php?p_id=1', 'stampa_badge.php?p_id=1', 'stampa_lista_iscritti.php?p_id=1', 'stampa_lista_iscritti.php?p_id=1&f_stato=in_attesa', 'form_builder.php?p_id=1'] as $pag) {
    prova($senza_errori($http("/mydibest/admin/$pag", null, $jar)), "admin/$pag da amministratore: 200 senza errori PHP");
}

// Endpoint JSON
$r = $http('/mydibest/admin/api_unread.php?p_id=1', null, $jar);
$j = json_decode($r['corpo'], true);
prova($r['codice'] === 200 && is_array($j) && isset($j['unread']) && $j['auth'] === true, "api_unread.php: numero di conversazioni da leggere");
$j = json_decode($http('/mydibest/admin/api_unread.php?p_id=1')['corpo'], true);
prova(($j['auth'] ?? null) === false && ($j['unread'] ?? null) === 0, "api_unread.php senza accesso: auth false");
$j = json_decode($http('/mydibest/admin/api_unread.php', null, $jar)['corpo'], true);
prova(($j['auth'] ?? null) === true && is_int($j['unread'] ?? null), "api_unread.php senza area: il numero è lo stesso, la casella dei messaggi è unica");
$j = json_decode($http('/mydibest/admin/scanner.php?p_id=1&turno=100&ajax=stato', null, $jar)['corpo'], true);
prova(($j['esito'] ?? '') === 'ok' && isset($j['presenti'], $j['totale'], $j['lista']), "scanner: stato del turno in JSON");
$j = json_decode($http('/mydibest/admin/scanner.php?p_id=1&turno=1&ajax=stato', null, $jar)['corpo'], true);
prova(($j['titolo'] ?? '') === 'Turno non valido', "scanner: turno non valido");
$j = json_decode($http('/mydibest/admin/scanner.php?p_id=1&turno=100&ajax=checkin', ['codice' => 'XXXX', 'csrf_token' => 'sbagliato'], $jar)['corpo'], true);
prova(($j['titolo'] ?? '') === 'Sessione scaduta', "scanner: check-in senza token CSRF valido respinto");
$r = $http('/mydibest/admin/iscritti.php?p_id=1&ajax_cerca_utenti=1&q=a', null, $jar);
$j = json_decode($r['corpo'], true);
prova(is_array($j) && count($j) <= 20 && (!$j || isset($j[0]['id'], $j[0]['matricola'])), "iscritti: ricerca utenti per la prenotazione manuale");
$r = $http('/mydibest/admin/iscritti.php?p_id=1&ajax_cerca_utenti=1&q=a', null, $jar2);
prova($r['codice'] === 403 && json_decode($r['corpo'], true) === ['status' => 'error', 'msg' => 'Accesso negato.'], "iscritti: il docente non cerca utenti");
$r = $http('/mydibest/admin/iscritti.php?p_id=1&ajax_campi_turno=100', null, $jar);
prova($r['codice'] === 200 && !str_contains($r['corpo'], 'Fatal error') && !str_contains($r['corpo'], '<html'), "iscritti: campi del form del turno (frammento HTML)");
prova($http('/mydibest/admin/iscritti.php?p_id=1&ajax_campi_turno=1', null, $jar)['codice'] === 403, "iscritti: campi del form di un turno non dell'area: 403");
$r = $http('/mydibest/admin/iscritti.php?p_id=1', ['ajax_action' => 'start', 'p_id' => '1', 'csrf_token' => 'x'], $jar);
prova($r['codice'] === 403 && json_decode($r['corpo'], true) === ['status' => 'error', 'msg' => 'Token CSRF non valido.'], "email massiva: senza il token di sessione è respinta");

// Email massiva e permessi: due aree di prova; il gestore ha tutta l'area A, il collaboratore una sola attività di A, nessuno dei due l'area B
$em_pulisci = function () use ($loc) {
    $aree = "SELECT id FROM pagine_eventi WHERE slug IN ('prove-email-a', 'prove-email-b')";
    $loc->query("DELETE FROM prenotazioni WHERE email LIKE '%@prove-email.example.org'");
    $loc->query("DELETE FROM turni WHERE evento_id IN (SELECT id FROM eventi WHERE pagina_id IN ($aree))");
    $loc->query("DELETE FROM eventi WHERE pagina_id IN ($aree)");
    $loc->query("DELETE FROM pagine_eventi WHERE slug IN ('prove-email-a', 'prove-email-b')");
    $loc->query("DELETE FROM log_attivita WHERE utente_id IN (SELECT id FROM utenti WHERE email LIKE '%@prove-email.example.org')");
    $loc->query("DELETE FROM utenti WHERE email LIKE '%@prove-email.example.org'");
    $loc->query("DELETE FROM rate_limit_attempts WHERE endpoint LIKE 'email_massiva_%'");
};
$em_pulisci();
$em_ins = function (string $sql) use ($loc): int { if (!$loc->query($sql)) throw new RuntimeException($loc->error . ' — ' . $sql); return (int)$loc->insert_id; };
$em_utente = fn(string $chi, string $cf): int => $em_ins("INSERT INTO utenti (ruolo_id, ruoli_secondari, nome, cognome, email, codice_fiscale) VALUES (5, '', 'Prova', '$chi', '$chi@prove-email.example.org', '$cf')");
$em_gest = $em_utente('gestore', 'PRVEMA80A01D086X');
$em_coll = $em_utente('collaboratore', 'PRVEMB80A01D086X');
$em_a = $em_ins("INSERT INTO pagine_eventi (titolo, slug, tipo_area, visibile, gestori_utenti_ids) VALUES ('Prove email A', 'prove-email-a', 'eventi', 0, '$em_gest')");
$em_b = $em_ins("INSERT INTO pagine_eventi (titolo, slug, tipo_area, visibile) VALUES ('Prove email B', 'prove-email-b', 'eventi', 0)");
$em_turni = [];
// attività 1 di A (del collaboratore): 2 confermati; attività 2 di A: 1 confermato; area B: 1 confermato
foreach (['a1' => [$em_a, (string)$em_coll, 2], 'a2' => [$em_a, '', 1], 'b' => [$em_b, '', 1]] as $nome => [$area_em, $gestori, $quanti]) {
    $ev = $em_ins("INSERT INTO eventi (pagina_id, titolo, tipo, luogo, archiviato, gestori_utenti_ids) VALUES ($area_em, 'Email $nome', 'evento', 'Aula', 0, '$gestori')");
    $em_turni[$nome] = $em_ins("INSERT INTO turni (evento_id, nome_turno, max_posti) VALUES ($ev, 'Unico', 50)");
    for ($i = 1; $i <= $quanti; $i++) $em_ins("INSERT INTO prenotazioni (turno_id, codice_prenotazione, stato, num_posti, nome, cognome, email) VALUES ({$em_turni[$nome]}, 'EM-$nome-$i', 'confermata', 1, 'Iscritto', '$nome', '$nome$i@prove-email.example.org')");
}
// La stessa persona con più prenotazioni (due nella stessa attività, una in un'altra, indirizzo scritto con maiuscole diverse): conta e riceve una volta sola
foreach (['a1' => 'A11@Prove-Email.example.org', 'a2' => 'a11@prove-email.example.org'] as $nome => $doppia) $em_ins("INSERT INTO prenotazioni (turno_id, codice_prenotazione, stato, num_posti, nome, cognome, email) VALUES ({$em_turni[$nome]}, 'EM-$nome-bis', 'confermata', 1, 'Iscritto', '$nome', '$doppia')");
$em_entra = function (int $uid, int $area_em) use ($http): array {
    $cookie = tempnam(sys_get_temp_dir(), 'jar');
    $http("/__accesso?u=$uid", null, $cookie);
    $pagina = $http("/mydibest/admin/iscritti.php?p_id=$area_em", null, $cookie)['corpo'];
    return [$cookie, preg_match('/csrf_token" value="([a-f0-9]+)"/', $pagina, $m) ? $m[1] : ''];
};
$em_chiedi = function (array $chi, int $area_em, string $azione, int $turno = 0) use ($http): array {
    $r = $http("/mydibest/admin/iscritti.php?p_id=$area_em", ['ajax_action' => $azione, 'csrf_token' => $chi[1], 'turno_id' => $turno, 'oggetto' => 'Prova email di massa', 'messaggio' => '<p>Testo riservato</p>'], $chi[0]);
    return [$r['codice'], json_decode($r['corpo'], true)];
};
$em_inviate = fn(): int => count(glob($SITO . '/cache/email_locali/*.html') ?: []);
$em_negato = [403, ['status' => 'error', 'msg' => 'Accesso negato.']];

$chi = $em_entra($em_gest, $em_a);
$prima = $em_inviate();
foreach (['conta', 'start', 'process'] as $azione) prova($em_chiedi($chi, $em_b, $azione) === $em_negato, "email massiva ($azione): il gestore dell'area A riceve 403 sull'area B");
prova($em_chiedi($chi, $em_a, 'process')[0] === 409 && $em_inviate() === $prima && !$loc->query("SELECT 1 FROM log_attivita WHERE utente_id = $em_gest AND azione = 'Email di massa agli iscritti'")->num_rows, "email massiva: dopo il rifiuto non c'è coda, non parte niente e il registro è vuoto");
prova($em_chiedi($chi, $em_a, 'conta') === [200, ['status' => 'ok', 'total' => 3]], "email massiva: sull'area A il gestore conta i 3 iscritti");
prova($em_chiedi($chi, $em_a, 'conta', $em_turni['b']) === [200, ['status' => 'ok', 'total' => 0]], "email massiva: un turno di un'altra area non ha destinatari");
$r = $http("/mydibest/admin/iscritti.php?p_id=$em_b&ajax_cerca_utenti=1&q=a", null, $chi[0]);
prova($r['codice'] === 403, "ricerca utenti: 403 sull'area non gestita");
$r = $http("/mydibest/admin/iscritti.php?p_id=$em_a&ajax_cerca_utenti=1&q=prove-email", null, $chi[0]);
prova($r['codice'] === 200 && count(json_decode($r['corpo'], true) ?: []) === 2, "ricerca utenti: il gestore dell'area (senza ruolo 2) trova le persone");

$coll = $em_entra($em_coll, $em_a);
prova($em_chiedi($coll, $em_a, 'conta') === [200, ['status' => 'ok', 'total' => 2]], "email massiva: chi ha una sola attività conta solo i suoi iscritti");
prova($em_chiedi($coll, $em_a, 'conta', $em_turni['a1']) === [200, ['status' => 'ok', 'total' => 2]] && $em_chiedi($coll, $em_a, 'start', $em_turni['a2']) === $em_negato, "email massiva: il turno di un'attività altrui è negato");
$prima = $em_inviate();
[$codice, $avvio] = $em_chiedi($coll, $em_a, 'start');
[, $giro] = $em_chiedi($coll, $em_a, 'process');
prova($codice === 200 && $avvio === ['status' => 'ok', 'total' => 2] && ($giro['done'] ?? false) === true && ($giro['sent'] ?? 0) === 2 && $em_inviate() === $prima + 2, "email massiva: partono le 2 email delle sue attività", json_encode([$codice, $avvio, $giro, $em_inviate() - $prima]));
$reg = (string)($loc->query("SELECT dettagli_json FROM log_attivita WHERE utente_id = $em_coll AND azione = 'Email di massa agli iscritti'")->fetch_assoc()['dettagli_json'] ?? '');
prova((json_decode($reg, true) ?: []) === ['Area' => $em_a, 'Turno' => 'tutti', 'Oggetto' => 'Prova email di massa', 'Destinatari' => 2] && !str_contains($reg, 'riservato'), "email massiva: registro con area, turno, oggetto e destinatari, senza il testo", $reg);
for ($i = 2; $i <= 5; $i++) $em_chiedi($coll, $em_a, 'start');
[$codice, $sesto] = $em_chiedi($coll, $em_a, 'start');
prova($codice === 429 && str_contains($sesto['msg'] ?? '', '5 invii'), "email massiva: il sesto invio del giorno è rifiutato", json_encode($sesto));
// Il limite vale su 24 ore: la pulizia della tabella non deve cancellare i tentativi di qualche ora fa
$loc->query("UPDATE rate_limit_attempts SET hit_at = NOW() - INTERVAL 3 HOUR WHERE endpoint = 'email_massiva_$em_coll'");
prova($em_chiedi($coll, $em_a, 'start')[0] === 429, "email massiva: dopo 3 ore il limite vale ancora");
is_file($chi[0]) && unlink($chi[0]); is_file($coll[0]) && unlink($coll[0]);
$em_pulisci();

// Esportazioni
$pag = $http('/mydibest/admin/iscritti.php?p_id=1', null, $jar)['corpo'];
$tok = preg_match('/csrf_token" value="([a-f0-9]+)"/', $pag, $m) ? $m[1] : '';
$r = $http('/mydibest/admin/iscritti.php?p_id=1', ['csrf_token' => $tok, 'p_id' => '1', 'export_csv' => '1'], $jar);
prova($r['codice'] === 200 && str_starts_with($r['corpo'], "\xEF\xBB\xBFCodice;Stato;Presenza;Posti;Nome;Cognome;Matricola;Email;Evento;Turno;Data;Ora"), "iscritti: esportazione CSV");
$r = $http('/mydibest/admin/iscritti.php?p_id=1', ['csrf_token' => $tok, 'p_id' => '1', 'export_xls' => '1', 'f_stato_export' => 'confermata'], $jar);
prova($r['codice'] === 200 && str_starts_with($r['corpo'], 'PK'), "iscritti: esportazione Excel");

// Permessi e protezioni
foreach (['iscritti.php?p_id=1' => ['del_pren' => '1'], 'iscritti.php?p_id=1 ' => ['bulk_azione' => 'annulla', 'bulk_ids' => ['1']], 'messaggi.php?p_id=1' => ['invia_risposta_inbox' => '1', 'prenotazione_id' => '1', 'corpo_messaggio' => 'x'],
          'form_builder.php?p_id=1' => ['add_campo_custom' => '1', 'etichetta' => 'x'], 'partecipanti.php?p_id=1&pr=1' => ['segna_presente' => '1', 'pr' => '1']] as $pag => $dati) {
    prova($http('/mydibest/admin/' . trim($pag), $dati + ['csrf_token' => 'sbagliato'], $jar)['codice'] === 403, "admin/" . trim($pag) . ": token CSRF sbagliato respinto");
}
foreach (['iscritti.php?p_id=1', 'partecipanti.php?p_id=1', 'scanner.php?p_id=1', 'messaggi.php?p_id=1', 'stampa_badge.php?p_id=1', 'stampa_lista_iscritti.php?p_id=1', 'form_builder.php?p_id=1'] as $pag) {
    $r = $http("/mydibest/admin/$pag", null, $jar2);
    prova($r['codice'] !== 500 && !str_contains($r['corpo'], 'Fatal error'), "admin/$pag: il docente non provoca errori");
}
foreach (['admin/cron_reminders.php', 'cron_background.php'] as $pag) {
    prova($http("/mydibest/$pag")['codice'] === 403, "$pag senza accesso: 403");
}
prova($http('/mydibest/admin/iscritti.php?p_id=1')['codice'] !== 200, "iscritti.php senza accesso: non si vede");
