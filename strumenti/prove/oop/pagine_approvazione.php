<?php
// Prove via HTTP (ambiente locale acceso) del giro completo di una richiesta di pubblicazione con i tre passaggi dell'approvazione: si compongono le cinque liste di persone e si accende
// l'approvazione dal pannello, un docente invia, il primo approvatore (collegato alla voce «Studenti universitari») dà il primo ok, chi controlla corregge un testo e approva, il Direttore approva
// e la richiesta entra da sola nel file Excel; poi un rifiuto con motivo e un operatore limitato da «Chi compila cosa» che compila solo le sue colonne.
// Chiamato da esegui.php: usa $http, $jar (amministratore), $loc, $SITO, $BASE.
sezione("Approvazione delle pubblicazioni: il giro completo (invia → primo ok → controllo → Direttore → file Excel → «Chi compila cosa»)");

$ap_errore = fn(array $r): bool => (bool) preg_match('/<b>(Fatal error|Parse error|Warning|Deprecated|Notice)<\/b>|Uncaught /', $r['corpo']);
$ap_apre = fn(array $r, string ...$testi): bool => $r['codice'] === 200 && !$ap_errore($r) && str_contains($r['corpo'], '</html>') && array_reduce($testi, fn($ok, $t) => $ok && str_contains($r['corpo'], $t), true);
$ap_accedi = function (int $u) use ($http): string { $j = tempnam(sys_get_temp_dir(), 'jar'); $http('/__accesso?u=' . $u, null, $j); return $j; };
$ap_token = fn(array $r): string => preg_match('/name="csrf_token" value="([^"]+)"/', $r['corpo'], $m) ? $m[1] : '';
$ap_uno = fn(string $q) => $loc->query($q)->fetch_row()[0] ?? null;
/** I valori del modulo di correzione (#cr-modulo) com'è disegnato dalla pagina: campi di testo, caselle e scelte spuntate, aree di testo. Così «salvare» manda quello che la persona vede. */
$ap_modulo = function (string $html): array {
    $dom = new DOMDocument();
    @$dom->loadHTML('<?xml encoding="UTF-8">' . $html);
    $xp = new DOMXPath($dom);
    $dati = [];
    $metti = function (string $nome, string $v) use (&$dati): void {
        if (str_ends_with($nome, '[]')) { $dati[substr($nome, 0, -2)][] = $v; } else { $dati[$nome] = $v; }
    };
    foreach ($xp->query('//form[@id="cr-modulo"]//input[@name]') as $i) {
        $tipo = strtolower($i->getAttribute('type') ?: 'text');
        if (in_array($tipo, ['checkbox', 'radio'], true) && !$i->hasAttribute('checked')) continue;
        if (in_array($tipo, ['submit', 'button'], true)) continue;
        $metti($i->getAttribute('name'), $i->hasAttribute('value') || $tipo !== 'checkbox' ? $i->getAttribute('value') : 'on');
    }
    foreach ($xp->query('//form[@id="cr-modulo"]//textarea[@name]') as $t) $metti($t->getAttribute('name'), $t->textContent);
    return $dati;
};

// ── Preparazione: quello che c'era si rimette alla fine ──
$http('/mydibest/admin/amministrazione.php', null, $jar); // lo schema si aggiorna da solo
$ap_col = ['pubblicazioni_chi_puo_inviare', 'pubblicazioni_aperta', 'pubblicazioni_email_notifica', 'pubblicazioni_ricevuta', 'pubblicazioni_allegati_obbligatori', 'pubblicazioni_giorni_minimi', 'pubblicazioni_approvazione_attiva'];
$ap_imp_prima = $loc->query('SELECT ' . implode(', ', $ap_col) . ' FROM impostazioni_sistema WHERE id = 1')->fetch_assoc() ?: [];
$ap_persone_prima = $loc->query('SELECT * FROM pubblicazioni_persone')->fetch_all(MYSQLI_ASSOC);
$ap_colonne_prima = $loc->query('SELECT * FROM pubblicazioni_colonne_utenti')->fetch_all(MYSQLI_ASSOC);
$ap_ids = '99981, 99982, 99983, 99984, 99985, 99986, 99987';
$ap_titolo = 'Richiesta di prova GIRO approvazione';

$ap_pulisci = function () use ($loc, $SITO, $ap_ids, $ap_titolo): void {
    foreach ($loc->query("SELECT a.percorso FROM pubblicazioni_allegati a JOIN pubblicazioni p ON p.id = a.pubblicazione_id WHERE p.titolo = '$ap_titolo'")->fetch_all(MYSQLI_ASSOC) as $x) {
        if (str_starts_with($x['percorso'], 'uploads/pubblicazioni/') && is_file($SITO . '/' . $x['percorso'])) unlink($SITO . '/' . $x['percorso']);
    }
    $loc->query("DELETE FROM pubblicazioni WHERE titolo = '$ap_titolo'");
    $loc->query("DELETE FROM pubblicazioni_persone WHERE persona_id LIKE 'PROVA-GIRO-%'");
    $loc->query("DELETE FROM pubblicazioni_colonne_utenti WHERE utente_id IN ($ap_ids)");
    $loc->query("DELETE FROM abilitazioni_ambito WHERE utente_id IN ($ap_ids)");
    $loc->query("DELETE FROM log_attivita WHERE utente_id IN ($ap_ids)");
    $loc->query("DELETE FROM utenti WHERE id IN ($ap_ids)");
    $loc->query("DELETE FROM personale_ateneo WHERE id LIKE 'PROVA-GIRO-%'");
    $loc->query("DELETE FROM log_email WHERE destinatario LIKE '%.giro@example.org'");
};
$ap_pulisci();
$loc->query('DELETE FROM pubblicazioni_persone');
$loc->query('DELETE FROM pubblicazioni_colonne_utenti');
$loc->query("UPDATE impostazioni_sistema SET pubblicazioni_chi_puo_inviare = 'docenti,pta', pubblicazioni_aperta = 1, pubblicazioni_email_notifica = 'comunicazione.giro@example.org', pubblicazioni_ricevuta = 1,
    pubblicazioni_allegati_obbligatori = 0, pubblicazioni_giorni_minimi = 0, pubblicazioni_approvazione_attiva = 0 WHERE id = 1");

// Le persone: A primo approvatore (voce «Studenti universitari»), F primo approvatore di un'altra voce («Docenti»), B chi controlla, E il Direttore,
// C chi lavora (con O, operatore senza persona dell'anagrafe), D chi è informato, e il docente che chiede
$ap_docenti = (int) $ap_uno("SELECT id FROM ruoli WHERE nome = 'Docenti'");
foreach ([['A', 'Primo', 'Anna', 'appr1'], ['B', 'Secondo', 'Bruno', 'appr2'], ['C', 'Operatrice', 'Carla', 'oper1'], ['D', 'Informato', 'Dario', 'info'], ['E', 'Direttore', 'Elena', 'dir'], ['F', 'Fuori', 'Fabio', 'fuori']] as [$k, $cog, $nome, $email]) {
    $loc->query("INSERT INTO personale_ateneo (id, cognome, nome, email, attivo) VALUES ('PROVA-GIRO-$k', '$cog', '$nome', '$email.giro@example.org', 1)");
}
$loc->query("INSERT INTO utenti (id, codice_fiscale, nome, cognome, email, ruolo_id, persona_id) VALUES
    (99981, 'APPGIRO99981XXXX', 'Anna', 'Primo', 'appr1.giro@example.org', 4, 'PROVA-GIRO-A'),
    (99982, 'APPGIRO99982XXXX', 'Bruno', 'Secondo', 'appr2.giro@example.org', 4, 'PROVA-GIRO-B'),
    (99983, 'APPGIRO99983XXXX', 'Carla', 'Operatrice', 'oper1.giro@example.org', 4, 'PROVA-GIRO-C'),
    (99984, 'APPGIRO99984XXXX', 'Elio', 'Operatore', 'oper2.giro@example.org', 4, NULL),
    (99986, 'APPGIRO99986XXXX', 'Elena', 'Direttore', 'dir.giro@example.org', 4, 'PROVA-GIRO-E')");
$loc->query("INSERT INTO utenti (id, codice_fiscale, nome, cognome, email, ruolo_id, persona_id, ruoli_secondari) VALUES (99987, 'APPGIRO99987XXXX', 'Fabio', 'Fuori', 'fuori.giro@example.org', 4, 'PROVA-GIRO-F', '$ap_docenti')"); // anche docente: ha una pagina con un modulo, da cui prende il token
$loc->query("INSERT INTO utenti (id, codice_fiscale, nome, cognome, email, ruolo_id, ruoli_secondari) VALUES (99985, 'APPGIRO99985XXXX', 'Franca', 'Richiedente', 'docente.giro@example.org', 4, '$ap_docenti')");
$loc->query("INSERT INTO abilitazioni_ambito (utente_id, tipo, pagina_id) VALUES (99983, 'modulo_pubblicazioni', 0), (99984, 'modulo_pubblicazioni', 0)");

// ── Dal pannello: le cinque liste dall'anagrafe (i primi approvatori con le loro voci) e l'approvazione accesa per ultima ──
$ap_imp_url = '/mydibest/admin/amministrazione.php?tab=impostazioni';
$ap_tok_admin = $ap_token($http($ap_imp_url, null, $jar));
$ap_liste = [
    ['approvatore', 'PROVA-GIRO-A', ['per_studenti']], ['approvatore', 'PROVA-GIRO-F', ['per_docenti']], ['revisore', 'PROVA-GIRO-B', []], ['direttore', 'PROVA-GIRO-E', []],
    ['ufficio', 'PROVA-GIRO-C', []], ['conoscenza', 'PROVA-GIRO-D', []],
];
$http($ap_imp_url, ['csrf_token' => $ap_tok_admin, 'pb_persona_aggiungi' => 1, 'pb_lista' => 'approvatore', 'pb_persona' => 'PROVA-GIRO-A'], $jar); // senza voci un primo approvatore non si aggiunge
prova((int) $ap_uno("SELECT COUNT(*) FROM pubblicazioni_persone") === 0, "impostazioni: un primo approvatore senza nessuna voce collegata non si aggiunge");
foreach ($ap_liste as [$lista, $persona, $voci]) {
    $http($ap_imp_url, ['csrf_token' => $ap_tok_admin, 'pb_persona_aggiungi' => 1, 'pb_lista' => $lista, 'pb_persona' => $persona] + ($voci ? ['pb_voci' => $voci] : []), $jar);
}
prova((int) $ap_uno("SELECT COUNT(*) FROM pubblicazioni_persone") === 6, "impostazioni: le persone dell'anagrafe si aggiungono alle cinque liste", (string) $ap_uno("SELECT COUNT(*) FROM pubblicazioni_persone"));
prova((string) $ap_uno("SELECT destinatari FROM pubblicazioni_persone WHERE persona_id = 'PROVA-GIRO-A'") === 'per_studenti', "impostazioni: il primo approvatore è collegato alla sua voce", (string) $ap_uno("SELECT destinatari FROM pubblicazioni_persone WHERE persona_id = 'PROVA-GIRO-A'"));
$http($ap_imp_url, ['csrf_token' => $ap_tok_admin, 'salva_approvazione_pubblicazioni' => 1, 'approvazione_attiva' => 1], $jar);
prova((int) $ap_uno("SELECT pubblicazioni_approvazione_attiva FROM impostazioni_sistema WHERE id = 1") === 1, "impostazioni: l'approvazione si accende (c'è un Direttore con un account)");

// ── Il docente invia ──
$ap_email_da = (int) $ap_uno("SELECT COALESCE(MAX(id), 0) FROM log_email");
$ap_email = function (string $chi) use ($loc, &$ap_email_da): int {
    return (int) $loc->query("SELECT COUNT(*) FROM log_email WHERE id > $ap_email_da AND destinatario = '$chi.giro@example.org'")->fetch_row()[0];
};
$ap_tutte = fn() => array_combine($n = ['appr1', 'appr2', 'dir', 'fuori', 'oper1', 'info', 'docente', 'comunicazione'], array_map($ap_email, $n));
$ap_azzera_email = function () use ($ap_uno, &$ap_email_da): void { $ap_email_da = (int) $ap_uno("SELECT COALESCE(MAX(id), 0) FROM log_email"); };
$j_doc = $ap_accedi(99985);
$rp = '/mydibest/richiesta_pubblicazione.php';
$ap_pdf = tempnam(sys_get_temp_dir(), 'pdf');
file_put_contents($ap_pdf, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n");
$ap_png = tempnam(sys_get_temp_dir(), 'png'); // ogni richiesta è anche per i social: con la locandina PDF serve la copertina
file_put_contents($ap_png, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
$ch = curl_init($BASE . $rp);
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 60, CURLOPT_COOKIEJAR => $j_doc, CURLOPT_COOKIEFILE => $j_doc, CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => ['csrf_token' => $ap_token($http($rp, null, $j_doc)), 'ho_letto' => 1, 'data_evento' => date('Y-m-d', strtotime('+40 days')), 'modalita' => 'online', 'url_docente' => 'https://www.unical.it/giro',
        'titolo' => $ap_titolo, 'sottotitolo' => 'Una frase', 'contenuto' => 'Contenuto del giro', 'descrizione' => 'Descrizione del giro', 'per_studenti' => 1, 'tag' => 't', 'note' => 'n', 'data_inizio_pubblicazione' => date('Y-m-d', strtotime('+10 days')),
        'social_testo' => 'Testo per i social', 'locandina' => new CURLFile($ap_pdf, 'application/pdf', 'manifesto.pdf'), 'social_copertina' => new CURLFile($ap_png, 'image/png', 'copertina.png')]]);
curl_exec($ch);
$ap_dove = (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL);
curl_close($ch);
unlink($ap_pdf);
$ap_riga = fn() => $loc->query("SELECT * FROM pubblicazioni WHERE titolo = '$ap_titolo'")->fetch_assoc() ?: [];
$id_g = (int) ($ap_riga()['id'] ?? 0);
prova($id_g > 0 && $ap_riga()['stato'] === 'da_approvare', "invio: la richiesta, rivolta agli studenti, nasce «in attesa del primo approvatore»", (string) ($ap_riga()['stato'] ?? 'nessuna riga'));
$r = $http($ap_dove !== '' ? $ap_dove : $rp, null, $j_doc);
prova($ap_apre($r, 'in attesa di approvazione') && !str_contains($r['corpo'], 'arrivata all&#039;ufficio comunicazione') && !str_contains($r['corpo'], "arrivata all'ufficio comunicazione"),
    "invio: la conferma dice che aspetta l'approvazione, non che è arrivata all'ufficio");
$e = $ap_tutte();
prova($e['appr1'] === 1 && $e['fuori'] === 0 && $e['appr2'] === 0 && $e['dir'] === 0 && $e['docente'] === 1 && $e['oper1'] === 0 && $e['info'] === 0 && $e['comunicazione'] === 0,
    "invio: email solo al primo approvatore collegato alla voce e a chi invia (non a chi è collegato ad altre voci, né agli altri passaggi, né all'ufficio)", json_encode($e));

// In attesa non si manda nel file Excel
$u_pb = '/mydibest/admin/pubblicazioni.php';
$j_op1 = $ap_accedi(99983);
$ap_tok_op1 = $ap_token($http($u_pb . '?id=' . $id_g, null, $j_op1));
$http($u_pb, ['csrf_token' => $ap_tok_op1, 'azione' => 'invia_excel', 'id' => $id_g, 'da' => 'scheda'], $j_op1);
prova((int) $ap_riga()['nel_monitoraggio'] === 0 && $ap_riga()['stato'] === 'da_approvare', "in attesa: l'ufficio non può mandarla nel file Excel");

// ── Primo passaggio: solo chi è collegato alla voce ──
$u_ap = '/mydibest/approva_pubblicazioni.php';
$r = $http($u_ap . '?id=' . $id_g);
prova(in_array($r['codice'], [302, 303], true) && str_contains($r['dove'], 'saml_login.php'), "approva_pubblicazioni.php senza accesso: porta al login", $r['codice'] . ' ' . $r['dove']);
$r = $http($u_ap . '?id=' . $id_g, null, $j_op1);
prova($r['codice'] === 403 && !str_contains($r['corpo'], $ap_titolo), "approva_pubblicazioni.php: chi lavora le richieste ma non approva non entra", (string) $r['codice']);
$j_f = $ap_accedi(99987);
$r = $http($u_ap . '?id=' . $id_g, null, $j_f);
prova($r['codice'] === 403 && !str_contains($r['corpo'], $ap_titolo), "primo approvatore collegato a un'altra voce (Docenti): non apre la richiesta", (string) $r['codice']);
$r = $http($u_ap, null, $j_f);
prova($ap_apre($r) && !str_contains($r['corpo'], $ap_titolo), "primo approvatore collegato a un'altra voce: nel suo elenco la richiesta non c'è");
$http($u_ap . '?id=' . $id_g, ['csrf_token' => $ap_token($http($rp, null, $j_f)), 'id' => $id_g, 'fase' => 'da_approvare', 'approva' => 1], $j_f);
prova($ap_riga()['stato'] === 'da_approvare' && $ap_riga()['primo_da'] === null, "primo approvatore non collegato che prova lo stesso: rifiutato, la richiesta resta dov'è");

$j_a1 = $ap_accedi(99981);
$pag_a1 = $http($u_ap . '?id=' . $id_g, null, $j_a1);
prova($ap_apre($pag_a1, $ap_titolo, 'name="approva"', 'name="respingi"', 'allegato_pubblicazione.php?p=' . $id_g, 'value="da_approvare"') && !str_contains($pag_a1['corpo'], 'id="cr-modulo"'),
    "approva_pubblicazioni.php: il primo approvatore vede il riepilogo, la locandina e i due pulsanti, ma non il modulo di correzione");
$ap_azzera_email();
$r = $http($u_ap . '?id=' . $id_g, ['csrf_token' => $ap_token($pag_a1), 'id' => $id_g, 'fase' => 'da_approvare', 'approva' => 1], $j_a1);
$riga = $ap_riga();
prova(in_array($r['codice'], [302, 303], true) && $riga['stato'] === 'da_rivedere' && (int) $riga['primo_da'] === 99981 && !empty($riga['primo_il']) && (int) $riga['nel_monitoraggio'] === 0,
    "il primo approvatore approva: la richiesta passa a «Da controllare», con chi e quando", $r['codice'] . ' ' . ($riga['stato'] ?? ''));
$e = $ap_tutte();
prova($e['appr2'] === 1 && $e['appr1'] === 0 && $e['dir'] === 0 && $e['docente'] === 0 && $e['oper1'] === 0 && $e['info'] === 0 && $e['comunicazione'] === 0,
    "primo ok: email solo a chi controlla (chi ha inviato aspetta la fine)", json_encode($e));
$ap_azzera_email();
$http($u_ap . '?id=' . $id_g, ['csrf_token' => $ap_token($pag_a1), 'id' => $id_g, 'fase' => 'da_approvare', 'approva' => 1], $j_a1); // doppio clic, o pagina rimasta aperta
$r = $http($u_ap . '?id=' . $id_g, null, $j_a1);
prova($ap_riga()['stato'] === 'da_rivedere' && (int) $ap_riga()['primo_da'] === 99981 && array_sum($ap_tutte()) === 0 && !str_contains($r['corpo'], 'name="approva"'),
    "il primo approvatore preme due volte: niente cambia, non parte nessuna email e non approva anche il passaggio dopo", json_encode($ap_tutte()));

// ── Secondo passaggio: chi controlla corregge un testo e approva ──
$j_a2 = $ap_accedi(99982);
$pag_a2 = $http($u_ap . '?id=' . $id_g, null, $j_a2);
prova($ap_apre($pag_a2, $ap_titolo, 'id="cr-modulo"', 'name="correggi"', 'value="da_rivedere"', 'name="respingi"'), "approva_pubblicazioni.php: chi controlla vede il modulo di correzione e «Salva e approva»");
$modulo = $ap_modulo($pag_a2['corpo']);
prova(($modulo['titolo'] ?? '') === $ap_titolo && ($modulo['sottotitolo'] ?? '') === 'Una frase' && isset($modulo['versione']) && !empty($modulo['csrf_token']), "il modulo di correzione parte con i testi scritti da chi ha inviato", json_encode(array_keys($modulo)));
$ap_azzera_email();
$r0 = $http($u_ap . '?id=' . $id_g, ['csrf_token' => $ap_token($http($u_ap . '?id=' . $id_g, null, $j_a1)), 'correggi' => 'approva', 'sottotitolo' => 'Un\'altra frase'] + $modulo, $j_a1); // il primo approvatore non è chi controlla
prova($ap_riga()['stato'] === 'da_rivedere' && (string) $ap_riga()['sottotitolo'] === 'Una frase', "chi non controlla non corregge anche forzando il modulo", $ap_riga()['stato'] . ' / ' . $ap_riga()['sottotitolo']);
$r = $http($u_ap . '?id=' . $id_g, ['correggi' => 'approva', 'sottotitolo' => 'Una frase corretta da chi controlla'] + $modulo, $j_a2);
$riga = $ap_riga();
prova(in_array($r['codice'], [302, 303], true) && $riga['stato'] === 'da_decidere' && (int) $riga['rivista_da'] === 99982 && (string) $riga['sottotitolo'] === 'Una frase corretta da chi controlla',
    "«Salva e approva»: il testo corretto si salva e la richiesta passa al Direttore, senza toccare il file Excel", $r['codice'] . ' ' . ($riga['stato'] ?? '') . ' / ' . ($riga['sottotitolo'] ?? '') . ' ' . substr(strip_tags($r['corpo']), 0, 200));
prova((int) $riga['nel_monitoraggio'] === 0 && (int) $ap_uno("SELECT COUNT(*) FROM log_attivita WHERE utente_id = 99982 AND azione LIKE 'Richieste di pubblicazione: testi corretti'") === 1,
    "la correzione lascia una riga nel registro (campo per campo il valore di prima e di adesso)");
$e = $ap_tutte();
prova($e['dir'] === 1 && $e['appr2'] === 0 && $e['appr1'] === 0 && $e['docente'] === 0 && $e['oper1'] === 0 && $e['info'] === 0 && $e['comunicazione'] === 0, "controllo fatto: email solo al Direttore", json_encode($e));

// ── Terzo passaggio: il Direttore approva, la richiesta entra da sola nel file Excel ──
$j_dir = $ap_accedi(99986);
$pag_d = $http($u_ap . '?id=' . $id_g, null, $j_dir);
prova($ap_apre($pag_d, $ap_titolo, 'name="approva"', 'value="da_decidere"', 'rivisti da') && !str_contains($pag_d['corpo'], 'id="cr-modulo"'),
    "approva_pubblicazioni.php: il Direttore vede chi ha rivisto i testi e il pulsante finale, non il modulo di correzione");
$r = $http($u_ap . '?id=' . $id_g, null, $j_a1);
prova($ap_apre($r, $ap_titolo) && !str_contains($r['corpo'], 'name="approva"'), "il primo approvatore che riapre una richiesta già andata avanti non ha più i pulsanti");
$ap_azzera_email();
$r = $http($u_ap . '?id=' . $id_g, ['csrf_token' => $ap_token($pag_d), 'id' => $id_g, 'fase' => 'da_decidere', 'approva' => 1], $j_dir);
$riga = $ap_riga();
prova(in_array($r['codice'], [302, 303], true) && $riga['stato'] === 'ricevuta' && (int) $riga['decisa_da'] === 99986 && (int) $riga['nel_monitoraggio'] === 1,
    "il Direttore approva: stato «Approvata», chi ha deciso e la richiesta è già nel file Excel", $r['codice'] . ' ' . ($riga['stato'] ?? '') . ' nel file ' . ($riga['nel_monitoraggio'] ?? ''));
$e = $ap_tutte();
prova($e['oper1'] === 1 && $e['info'] === 1 && $e['docente'] === 1 && $e['dir'] === 0 && $e['appr1'] === 0 && $e['appr2'] === 0 && $e['fuori'] === 0 && $e['comunicazione'] === 0,
    "approvata: email a chi lavora (lista «Chi lavora»), per conoscenza e a chi ha inviato; non al Direttore che ha deciso né all'indirizzo di prima", json_encode($e));
$ap_azzera_email();
$http($u_ap . '?id=' . $id_g, ['csrf_token' => $ap_token($pag_d), 'id' => $id_g, 'fase' => 'da_decidere', 'approva' => 1], $j_dir);
prova($ap_riga()['stato'] === 'ricevuta' && (int) $ap_riga()['decisa_da'] === 99986 && array_sum($ap_tutte()) === 0, "una seconda approvazione dello stesso passaggio non cambia niente e non manda email", json_encode($ap_tutte()));
$r = $http($u_ap . '?id=' . $id_g, null, $j_dir);
prova($ap_apre($r, 'già stata approvata', 'Elena') || $ap_apre($r, 'approvata', 'Elena'), "il Direttore riapre la richiesta e legge chi l'ha approvata", (string) $r['codice']);

// ── Un rifiuto: serve il motivo, lo legge chi ha inviato ──
$loc->query("UPDATE pubblicazioni SET stato = 'da_rivedere', nel_monitoraggio = 0, monitoraggio_dal = NULL, decisa_da = NULL, decisa_il = NULL, rivista_da = NULL, rivista_il = NULL WHERE id = $id_g");
$pag_a2 = $http($u_ap . '?id=' . $id_g, null, $j_a2);
$ap_azzera_email();
$http($u_ap . '?id=' . $id_g, ['csrf_token' => $ap_token($pag_a2), 'id' => $id_g, 'fase' => 'da_rivedere', 'respingi' => 1, 'motivo' => '   '], $j_a2);
prova($ap_riga()['stato'] === 'da_rivedere' && array_sum($ap_tutte()) === 0, "respingere senza motivo non si può: la richiesta resta da controllare e non parte niente", $ap_riga()['stato']);
$http($u_ap . '?id=' . $id_g, ['csrf_token' => $ap_token($pag_a2), 'id' => $id_g, 'fase' => 'da_rivedere', 'respingi' => 1, 'motivo' => 'La locandina è sbagliata'], $j_a2);
$riga = $ap_riga();
prova($riga['stato'] === 'respinta' && (int) $riga['decisa_da'] === 99982 && (string) $riga['respinta_motivo'] === 'La locandina è sbagliata', "chi controlla respinge con il motivo: stato «Respinta»", $riga['stato'] . ' / ' . $riga['respinta_motivo']);
$e = $ap_tutte();
prova($e['docente'] === 1 && $e['oper1'] === 0 && $e['info'] === 0 && $e['dir'] === 0 && $e['appr1'] === 0 && $e['comunicazione'] === 0, "respinta: email solo a chi ha inviato (con il motivo), niente all'ufficio né per conoscenza", json_encode($e));
$loc->query("UPDATE pubblicazioni SET stato = 'ricevuta', nel_monitoraggio = 1, monitoraggio_dal = NOW(), decisa_da = 99986, decisa_il = NOW(), respinta_motivo = '', primo_da = 99981, primo_il = NOW(), rivista_da = 99982, rivista_il = NOW() WHERE id = $id_g");

// ── L'ufficio lavora la richiesta; «Chi compila cosa» limita i due operatori ──
$u_campi = '/mydibest/admin/amministrazione.php?tab=campi';
$r = $http($u_campi, null, $jar);
prova($ap_apre($r, 'Chi compila cosa', 'name="chi[j_tipo_iniziativa][]"'), "Campi e colonne: c'è la griglia «Chi compila cosa»");
$http($u_campi, ['csrf_token' => $ap_token($r), 'salva_chi_compila' => 1, 'chi' => ['j_tipo_iniziativa' => [99983], 'c_altri_referenti' => [99984]]], $jar);
prova((int) $ap_uno("SELECT COUNT(*) FROM pubblicazioni_colonne_utenti") === 2, "Campi e colonne: le assegnazioni si salvano", (string) $ap_uno("SELECT COUNT(*) FROM pubblicazioni_colonne_utenti"));

$r = $http($u_pb . '?id=' . $id_g, null, $j_op1);
prova($ap_apre($r, 'name="j_tipo_iniziativa"') && !str_contains($r['corpo'], 'name="c_altri_referenti"'), "operatore limitato, scheda: compila la sua colonna e non quella dell'altro");
$r = $http($u_pb . '?vista=da_compilare', null, $j_op1);
prova($ap_apre($r, $ap_titolo, "c[$id_g][j_tipo_iniziativa]") && !str_contains($r['corpo'], "c[$id_g][c_altri_referenti]"), "operatore limitato, «Da compilare»: nella scheda della richiesta c'è solo la sua colonna");
$ap_salva = fn(array $celle) => $http($u_pb, ['csrf_token' => $ap_tok_op1, 'azione' => 'salva', 'id' => $id_g, 'da' => 'scheda', 'stato' => 'ricevuta'] + $celle, $j_op1);
$ap_salva(['j_tipo_iniziativa' => 'Seminario', 'c_altri_referenti' => 'Intruso']);
prova((string) $ap_riga()['c_altri_referenti'] === '' && (string) $ap_riga()['j_tipo_iniziativa'] !== 'Intruso', "una colonna non sua viene rifiutata dal server", json_encode([$ap_riga()['c_altri_referenti'], $ap_riga()['j_tipo_iniziativa']]));
$prima_col = (string) $ap_riga()['j_tipo_iniziativa'];
$ap_salva(['c_altri_referenti' => 'Intruso']);
prova((string) $ap_riga()['c_altri_referenti'] === '' && (string) $ap_riga()['j_tipo_iniziativa'] === $prima_col, "forzando il POST con la sola colonna dell'altro non cambia niente");
$ap_salva(['j_tipo_iniziativa' => 'Seminario divulgativo']);
prova((string) $ap_riga()['j_tipo_iniziativa'] === 'Seminario divulgativo' && (string) $ap_riga()['c_altri_referenti'] === '', "l'operatore compila la sua colonna e si salva", (string) $ap_riga()['j_tipo_iniziativa']);
$http($u_pb, ['csrf_token' => $ap_tok_op1, 'azione' => 'salva', 'id' => $id_g, 'da' => 'scheda', 'stato' => 'da_decidere'], $j_op1);
prova((string) $ap_riga()['stato'] === 'ricevuta', "l'ufficio non può rimettere una richiesta in uno stato di attesa dalla scheda", (string) $ap_riga()['stato']);

// ── «Entra come…» (sola lettura) come operatore limitato e come primo approvatore ──
$ap_entra = function (int $u) use ($http, $ap_accedi, $ap_token): array {
    $j = $ap_accedi(1);
    return [$j, $http('/mydibest/admin/simula.php', ['csrf_token' => $ap_token($http('/mydibest/admin/simula.php', null, $j)), 'utente_id' => $u], $j)];
};
[$j_sim_op, $r] = $ap_entra(99983);
prova(in_array($r['codice'], [302, 303], true), "«Entra come…» l'operatore limitato: la simulazione parte", $r['codice'] . ' ' . $r['dove']);
$r = $http($u_pb . '?id=' . $id_g, null, $j_sim_op);
prova($ap_apre($r, 'name="j_tipo_iniziativa"', 'simula_esci.php') && !str_contains($r['corpo'], 'name="c_altri_referenti"'), "«Entra come…» operatore: vede la scheda con la sola sua colonna", (string) $r['codice']);
$http($u_pb, ['csrf_token' => $ap_token($r), 'azione' => 'salva', 'id' => $id_g, 'da' => 'scheda', 'stato' => 'ricevuta', 'j_tipo_iniziativa' => 'Simulata'], $j_sim_op);
prova((string) $ap_riga()['j_tipo_iniziativa'] === 'Seminario divulgativo', "«Entra come…» operatore: è in sola lettura, non salva", (string) $ap_riga()['j_tipo_iniziativa']);

$loc->query("UPDATE pubblicazioni SET stato = 'da_approvare', nel_monitoraggio = 0, monitoraggio_dal = NULL, decisa_da = NULL, decisa_il = NULL, primo_da = NULL, primo_il = NULL, rivista_da = NULL, rivista_il = NULL WHERE id = $id_g");
[$j_sim_ap] = $ap_entra(99981);
$r = $http('/mydibest/area_personale.php', null, $j_sim_ap);
prova($ap_apre($r, 'Richieste di pubblicazione da approvare', 'approva_pubblicazioni.php'), "«Entra come…» primo approvatore: nell'area personale c'è la tessera delle richieste da approvare", (string) $r['codice']);
$r = $http($u_ap . '?id=' . $id_g, null, $j_sim_ap);
prova($ap_apre($r, $ap_titolo, 'name="approva"', 'simula_esci.php'), "«Entra come…» primo approvatore: apre la richiesta da approvare", (string) $r['codice']);
$ap_azzera_email();
$http($u_ap . '?id=' . $id_g, ['csrf_token' => $ap_token($r), 'id' => $id_g, 'fase' => 'da_approvare', 'approva' => 1], $j_sim_ap);
prova($ap_riga()['stato'] === 'da_approvare' && $ap_riga()['primo_da'] === null && array_sum($ap_tutte()) === 0, "«Entra come…» primo approvatore: è in sola lettura, non approva e non parte nessuna email", (string) $ap_riga()['stato']);

// ── Pulizia: persone, richiesta, file, email e impostazioni di prima ──
$ap_pulisci();
foreach (['pubblicazioni_persone' => $ap_persone_prima, 'pubblicazioni_colonne_utenti' => $ap_colonne_prima] as $tab => $righe) {
    $loc->query("DELETE FROM $tab");
    foreach ($righe as $x) {
        $st = $loc->prepare("INSERT INTO $tab (" . implode(', ', array_keys($x)) . ') VALUES (' . implode(', ', array_fill(0, count($x), '?')) . ')');
        $v = array_values($x);
        $st->bind_param(str_repeat('s', count($v)), ...$v);
        $st->execute();
    }
}
if ($ap_imp_prima) {
    $st = $loc->prepare('UPDATE impostazioni_sistema SET ' . implode(', ', array_map(fn($c) => "$c = ?", array_keys($ap_imp_prima))) . ' WHERE id = 1');
    $v = array_values($ap_imp_prima);
    $st->bind_param(str_repeat('s', count($v)), ...$v);
    $st->execute();
}
foreach ([$j_doc, $j_op1, $j_f, $j_a1, $j_a2, $j_dir, $j_sim_op, $j_sim_ap] as $j) is_file($j) && unlink($j);
