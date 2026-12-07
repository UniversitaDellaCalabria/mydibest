<?php
// Prove via HTTP delle pagine del modulo Risorse (ambiente locale acceso): sportelli di ricevimento, pannello e file .ics.
sezione("Modulo Risorse: pagine");
$senza_errori = fn(array $r) => $r['codice'] === 200 && !str_contains($r['corpo'], 'Fatal error') && !str_contains($r['corpo'], 'Warning:') && !str_contains($r['corpo'], 'Uncaught');

prova($http('/mydibest/risorsa_ics.php?code=XX')['codice'] === 404, "risorsa_ics.php: codice non valido, pagina non trovata");
prova($http('/mydibest/risorsa_ics.php?code=RS-00000000')['codice'] === 404, "risorsa_ics.php: prenotazione inesistente, pagina non trovata");
prova($senza_errori($http('/mydibest/ricevimento.php', null, $jar2)), "ricevimento.php da docente: 200 senza errori PHP");
prova($senza_errori($http('/mydibest/ricevimento.php', null, $jar)), "ricevimento.php da amministratore: 200 senza errori PHP");
prova($http('/mydibest/ricevimento.php', ['risorsa_id' => '1', 'salva_ricevimento' => '1', 'csrf_token' => 'sbagliato'], $jar2)['codice'] === 403, "ricevimento.php: token CSRF sbagliato respinto");
foreach (['risorse.php?p_id=1', 'prenotazioni_risorse.php?p_id=1', 'prenotazioni_risorse.php?p_id=1&modo=elenco', 'prenotazioni_risorse.php?p_id=1&csv=1'] as $pag) {
    $r = $http("/mydibest/admin/$pag", null, $jar);
    prova($r['codice'] === 200 && !str_contains($r['corpo'], 'Fatal error') && !str_contains($r['corpo'], 'Warning:'), "admin/$pag da amministratore: 200 senza errori PHP");
}
foreach (['risorse.php' => ['salva_risorsa' => '1', 'nome' => 'X'], 'prenotazioni_risorse.php' => ['azione_pren' => 'annulla', 'pren_id' => '1']] as $pag => $dati) {
    $r = $http("/mydibest/admin/$pag?p_id=1", $dati + ['csrf_token' => 'sbagliato'], $jar);
    prova($r['codice'] === 200 && str_contains($r['corpo'], 'non è di tipo Calendari e risorse'), "admin/$pag su un'area che non è di tipo calendario: richiesta rifiutata");
}

// ── Registro di tutti i mezzi (D4): nel pannello dell'area con i mezzi (198 «parco_auto» dei dati locali, tutti con il diario acceso) il riquadro con il periodo e i tre
//    formati; il CSV ha «Mezzo» per prima e in fondo «Tutti i mezzi»; un formato sconosciuto non scarica niente (la pagina si mostra) ──
$pa_pag = $http('/mydibest/admin/risorse.php?p_id=198', null, $jar);
if (!str_contains($pa_pag['corpo'], 'Furgone Volkswagen')) {
    prova(false, "registro di tutti i mezzi: manca l'area 198 «parco_auto» con i mezzi nell'ambiente locale");
} else {
    prova($senza_errori($pa_pag) && str_contains($pa_pag['corpo'], 'id="parco-auto"') && str_contains($pa_pag['corpo'], 'name="parco_auto"') && str_contains($pa_pag['corpo'], 'name="scarica" value="xlsx"'),
        "admin/risorse.php: il riquadro «Registro di tutti i mezzi» con il periodo e Excel, PDF, CSV");
    $pa_csv = $http('/mydibest/admin/risorse.php?p_id=198&parco_auto=1&rdal=&ral=&scarica=csv', null, $jar);
    $pa_righe = array_map(fn($l) => str_getcsv($l, ';', '"', '\\'), preg_split('/\r?\n/', trim(preg_replace('/^\xEF\xBB\xBF/', '', $pa_csv['corpo']))));
    prova($pa_csv['codice'] === 200 && ($pa_righe[0][0] ?? '') === 'Mezzo' && ($pa_righe[0][1] ?? '') === 'Data' && in_array('Furgone Volkswagen (VRA04448)', array_column($pa_righe, 0), true)
        && (end($pa_righe)[0] ?? '') === 'Tutti i mezzi', "admin/risorse.php?parco_auto: il CSV di tutto il periodo con «Mezzo» per prima e il totale di tutti i mezzi in fondo");
    $pa_pdf = $http('/mydibest/admin/risorse.php?p_id=198&parco_auto=1&scarica=pdf', null, $jar);
    prova($pa_pdf['codice'] === 200 && str_starts_with($pa_pdf['corpo'], '%PDF'), "admin/risorse.php?parco_auto: il PDF del mese in corso");
    prova($senza_errori($http('/mydibest/admin/risorse.php?p_id=198&parco_auto=1&scarica=zip', null, $jar)), "admin/risorse.php?parco_auto: un formato sconosciuto mostra la pagina");
    prova(!str_contains($http('/mydibest/admin/risorse.php?p_id=198&parco_auto=1&scarica=csv')['corpo'], 'Mezzo;Data'), "admin/risorse.php?parco_auto: senza accesso niente registro");
}

// ── Prenotazione dalla pagina dell'area (calendario_area.php) di un laboratorio con servizi e numero di campioni (R8), e scheda della prenotazione (R9) ──
// Dati nel database dell'ambiente locale ($loc, lo stesso delle pagine): risorsa 9791 nell'area 20, con approvazione, due servizi (il primo con quantità massima 20) e «Chiedi anche
// quanti campioni». Si prova la pagina vecchia vera: scelta mancante, campioni mancanti e quantità oltre il massimo = niente prenotazione; scelta buona = prenotazione con le scelte
// salvate; poi la scheda (chi decide vede i pulsanti, chi ha prenotato no) e il fatto che gli elenchi non approvano più, nemmeno con un POST fatto a mano.
sezione("Modulo Risorse: prenotazione da calendario_area.php con servizi e campioni, scheda della prenotazione");
$loc_r9 = new mysqli('127.0.0.1', 'root', '', (parse_ini_file($SITO . '/.env.locale')['DB_NAME'] ?? 'eventi_locale'));
$loc_r9->set_charset('utf8mb4');
$val_r9 = fn(string $sql) => ($r_x = $loc_r9->query($sql)) ? ($r_x->fetch_row()[0] ?? null) : null;
$pulisci_r9 = function () use ($loc_r9) {
    $loc_r9->query("DELETE FROM prenotazioni_risorse_messaggi WHERE prenotazione_id IN (SELECT id FROM prenotazioni_risorse WHERE risorsa_id = 9791)");
    $loc_r9->query("DELETE FROM risorse_servizi_scelti WHERE prenotazione_id IN (SELECT id FROM prenotazioni_risorse WHERE risorsa_id = 9791)");
    $loc_r9->query("DELETE FROM prenotazioni_risorse WHERE risorsa_id = 9791");
    $loc_r9->query("DELETE FROM risorse_servizi WHERE risorsa_id = 9791");
    $loc_r9->query("DELETE FROM risorse_orari WHERE risorsa_id = 9791");
    $loc_r9->query("DELETE FROM risorse WHERE id = 9791");
};
$pulisci_r9();
$slug_r9 = (string)$val_r9("SELECT slug FROM pagine_eventi WHERE id = 20 AND tipo_area = 'calendario'");
if ($slug_r9 === '') {
    prova(false, "prenotazione con servizi: manca l'area 20 di tipo calendario nell'ambiente locale (dati di strumenti/locale/dati_prova.sql)");
} else {
    $lun_r9 = date('Y-m-d', strtotime('monday next week'));
    $loc_r9->query("INSERT INTO risorse (id, pagina_id, nome, tipo, luogo, durata_slot, max_slot, anticipo_ore, max_giorni, accesso, approvazione, ripetizione, chiede_motivo, attiva, chiede_campioni, modalita, campi_json)
        VALUES (9791, 20, 'Laboratorio di prova R9', 'laboratorio', 'Cubo 9', 60, 2, 0, 60, 'tutti', 1, 0, 0, 1, 1, 'orario', '[{\"etichetta\":\"Cellulare\",\"tipo\":\"tel\"}]')");
    $loc_r9->query("INSERT INTO risorse_orari (risorsa_id, giorno, dalle, alle) VALUES (9791, 1, '09:00:00', '13:00:00')");
    $loc_r9->query("INSERT INTO risorse_servizi (risorsa_id, nome, descrizione, quantita_max, giorni_stimati, ordine, attivo) VALUES (9791, 'Analisi XRF', '', 20, 7, 1, 1), (9791, 'Preparazione campioni', '', NULL, NULL, 2, 1), (9791, 'Analisi SEM', '', 1, 5, 3, 1)");
    $sv1 = (int)$val_r9("SELECT id FROM risorse_servizi WHERE risorsa_id = 9791 AND ordine = 1");
    $sv2 = (int)$val_r9("SELECT id FROM risorse_servizi WHERE risorsa_id = 9791 AND ordine = 2");
    $sv3 = (int)$val_r9("SELECT id FROM risorse_servizi WHERE risorsa_id = 9791 AND ordine = 3");
    $url_r9 = "/mydibest/$slug_r9.php";
    $pagina_r9 = $http("$url_r9?risorsa=9791&dal=$lun_r9", null, $jar2);
    preg_match('/name="csrf_token" value="([^"]+)"/', $pagina_r9['corpo'], $m_r9);
    $tok_r9 = $m_r9[1] ?? '';
    prova($senza_errori($pagina_r9) && str_contains($pagina_r9['corpo'], 'Analisi XRF') && str_contains($pagina_r9['corpo'], 'name="sv_scelto[' . $sv1 . ']"') && str_contains($pagina_r9['corpo'], 'name="numero_campioni"') && $tok_r9 !== '', "calendario_area.php: il modulo mostra i servizi con la quantità e il numero di campioni");
    // U1: nei laboratori «Titolo» al posto di «Motivo», i tre passi in cima, la vista a un giorno per il telefono, «Analisi SEM» (massimo 1) senza quantità, l'aiuto dei campioni
    prova(str_contains($pagina_r9['corpo'], 'for="prMotivo">Titolo') && str_contains($pagina_r9['corpo'], 'Analisi SEM per la tesi di') && !str_contains($pagina_r9['corpo'], 'for="prMotivo">Motivo'),
        "calendario_area.php: in un laboratorio il campo si chiama «Titolo» con l'esempio sopra la casella (U1)");
    prova(str_contains($pagina_r9['corpo'], 'aria-label="Come si prenota"') && str_contains($pagina_r9['corpo'], 'Clicca un orario libero') && str_contains($pagina_r9['corpo'], 'id="giornoNav"')
        && str_contains($pagina_r9['corpo'], 'id="formPrenRis" class="card shadow-sm border-0 p-3 mb-4 ui-r-12 ui-modulo"'), "calendario_area.php: i tre passi in cima, le frecce del giorno per il telefono e il modulo leggibile (U1)");
    prova(str_contains($pagina_r9['corpo'], 'name="sv_scelto[' . $sv3 . ']"') && !str_contains($pagina_r9['corpo'], 'name="sv_qta[' . $sv3 . ']"') && str_contains($pagina_r9['corpo'], 'name="sv_qta[' . $sv1 . ']"')
        && str_contains($pagina_r9['corpo'], 'Quanti campioni porti in laboratorio.') && !str_contains($pagina_r9['corpo'], 'id="svCerca"'), "calendario_area.php: con il massimo 1 la quantità non c'è; con 3 voci niente ricerca (U1)");
    prova(!str_contains($pagina_r9['corpo'], 'id="prPrecompilati"') && str_contains($pagina_r9['corpo'], 'name="campo_c1" value=""'), "calendario_area.php: alla prima prenotazione il cellulare è vuoto (U1)");
    $base_r9 = ['prenota_risorsa' => '1', 'risorsa_id' => '9791', 'inizio' => "$lun_r9 09:00:00", 'n_slot' => '1', 'motivo' => 'Prova R9', 'settimana' => $lun_r9, 'csrf_token' => $tok_r9];
    $n_pren = fn() => (int)$val_r9("SELECT COUNT(*) FROM prenotazioni_risorse WHERE risorsa_id = 9791");
    $esito_r9 = function (array $dati) use ($http, $jar2, $url_r9) { $r = $http($url_r9, $dati, $jar2); return $r['dove'] !== '' ? $http($r['dove'], null, $jar2)['corpo'] : $r['corpo']; };

    $corpo = $esito_r9($base_r9 + ['numero_campioni' => '5']);
    prova($n_pren() === 0 && str_contains($corpo, 'Scegli almeno un servizio'), "calendario_area.php: nessun servizio scelto = errore, niente prenotazione");
    $corpo = $esito_r9($base_r9 + ['sv_scelto' => [$sv1 => '1'], 'sv_qta' => [$sv1 => '3']]);
    prova($n_pren() === 0 && str_contains($corpo, 'Indica quanti campioni'), "calendario_area.php: numero di campioni mancante = errore, niente prenotazione");
    $corpo = $esito_r9($base_r9 + ['sv_scelto' => [$sv1 => '1'], 'sv_qta' => [$sv1 => '21'], 'numero_campioni' => '5']);
    prova($n_pren() === 0 && str_contains($corpo, 'al massimo 20'), "calendario_area.php: quantità oltre il massimo = errore, niente prenotazione");

    $esito_r9($base_r9 + ['sv_scelto' => [$sv1 => '1', $sv2 => '1'], 'sv_qta' => [$sv1 => '3'], 'numero_campioni' => '5', 'campo_c1' => '3331234567']);
    $cod_r9 = (string)$val_r9("SELECT codice FROM prenotazioni_risorse WHERE risorsa_id = 9791 LIMIT 1");
    prova($n_pren() === 1 && $cod_r9 !== '' && $val_r9("SELECT stato FROM prenotazioni_risorse WHERE risorsa_id = 9791") === 'da_approvare' && (int)$val_r9("SELECT numero_campioni FROM prenotazioni_risorse WHERE risorsa_id = 9791") === 5,
        "calendario_area.php: scelta buona = prenotazione da approvare con 5 campioni");
    prova((int)$val_r9("SELECT COUNT(*) FROM risorse_servizi_scelti s JOIN prenotazioni_risorse p ON p.id = s.prenotazione_id WHERE p.risorsa_id = 9791") === 2
        && (int)$val_r9("SELECT s.quantita FROM risorse_servizi_scelti s JOIN prenotazioni_risorse p ON p.id = s.prenotazione_id WHERE p.risorsa_id = 9791 AND s.nome = 'Analisi XRF'") === 3
        && (int)$val_r9("SELECT s.giorni_stimati FROM risorse_servizi_scelti s JOIN prenotazioni_risorse p ON p.id = s.prenotazione_id WHERE p.risorsa_id = 9791 AND s.nome = 'Analisi XRF'") === 7
        && (int)$val_r9("SELECT s.quantita FROM risorse_servizi_scelti s JOIN prenotazioni_risorse p ON p.id = s.prenotazione_id WHERE p.risorsa_id = 9791 AND s.nome = 'Preparazione campioni'") === 1,
        "calendario_area.php: le scelte sono salvate col nome, la quantità (1 se non scritta) e i giorni");
    // U1: la prenotazione dopo si apre con il cellulare di prima; «Analisi SEM» (massimo 1) scelta senza quantità si salva con 1
    $pagina_u1 = $http("$url_r9?risorsa=9791&dal=$lun_r9", null, $jar2)['corpo'];
    prova(str_contains($pagina_u1, 'name="campo_c1" value="3331234567"') && str_contains($pagina_u1, 'id="prPrecompilati"'), "calendario_area.php: il modulo si apre con le risposte dell'ultima prenotazione (U1)");
    $esito_r9(['inizio' => "$lun_r9 12:00:00", 'motivo' => 'Prova U1'] + $base_r9 + ['sv_scelto' => [$sv3 => '1'], 'numero_campioni' => '2']);
    prova((int)$val_r9("SELECT s.quantita FROM risorse_servizi_scelti s JOIN prenotazioni_risorse p ON p.id = s.prenotazione_id WHERE p.risorsa_id = 9791 AND p.motivo = 'Prova U1' AND s.nome = 'Analisi SEM'") === 1,
        "calendario_area.php: un servizio con il massimo 1 scelto senza quantità si salva con 1 (U1)");

    // La scheda (R9): chi ha prenotato la vede senza pulsanti, l'amministratore con Approva e Rifiuta
    $s_ut = $http("/mydibest/prenotazione_risorsa.php?c=$cod_r9", null, $jar2);
    prova($senza_errori($s_ut) && str_contains($s_ut['corpo'], 'Analisi XRF') && str_contains($s_ut['corpo'], 'Da approvare') && str_contains($s_ut['corpo'], 'id="pr-campioni">5<') && !str_contains($s_ut['corpo'], 'value="approva"') && str_contains($s_ut['corpo'], 'value="annulla"'),
        "prenotazione_risorsa.php: chi ha prenotato vede servizi, campioni e stato, può solo annullare");
    $s_ad = $http("/mydibest/prenotazione_risorsa.php?c=$cod_r9", null, $jar);
    prova($senza_errori($s_ad) && str_contains($s_ad['corpo'], 'value="approva"') && str_contains($s_ad['corpo'], 'value="rifiuta"'), "prenotazione_risorsa.php: l'amministratore vede Approva e Rifiuta");
    prova($http("/mydibest/prenotazione_risorsa.php?c=RS-NONESISTE", null, $jar2)['codice'] === 403, "prenotazione_risorsa.php: un codice che non c'è = 403");
    preg_match('/name="csrf_token" value="([^"]+)"/', $s_ad['corpo'], $m_ad);
    $tok_ad = $m_ad[1] ?? '';
    $id_r9 = (int)$val_r9("SELECT id FROM prenotazioni_risorse WHERE codice = '$cod_r9'");

    // Un POST fatto a mano negli elenchi non approva più (token giusto, utente giusto: manca proprio il gestore dell'azione)
    $http('/mydibest/admin/prenotazioni_risorse.php?p_id=20&modo=elenco', ['azione_pren' => 'approva', 'pren_id' => (string)$id_r9, 'csrf_token' => $tok_ad], $jar);
    $http('/mydibest/risorse_responsabile.php', ['decidi' => 'approva', 'pren_id' => (string)$id_r9, 'csrf_token' => $tok_ad], $jar);
    prova($val_r9("SELECT stato FROM prenotazioni_risorse WHERE id = $id_r9") === 'da_approvare', "elenchi (pannello e «Le mie risorse»): un POST fatto a mano non approva più");
    // …e chi ha prenotato non approva nemmeno dalla scheda
    preg_match('/name="csrf_token" value="([^"]+)"/', $s_ut['corpo'], $m_ut);
    $http("/mydibest/prenotazione_risorsa.php?c=$cod_r9", ['c' => $cod_r9, 'azione' => 'approva', 'csrf_token' => $m_ut[1] ?? ''], $jar2);
    prova($val_r9("SELECT stato FROM prenotazioni_risorse WHERE id = $id_r9") === 'da_approvare', "scheda: chi ha prenotato non può approvare nemmeno con un POST a mano");
    // Rifiuto senza motivo: non passa; con il motivo sì; l'approvazione dalla scheda funziona (dall'amministratore)
    $http("/mydibest/prenotazione_risorsa.php?c=$cod_r9", ['c' => $cod_r9, 'azione' => 'rifiuta', 'motivo' => '', 'csrf_token' => $tok_ad], $jar);
    prova($val_r9("SELECT stato FROM prenotazioni_risorse WHERE id = $id_r9") === 'da_approvare', "scheda: il rifiuto senza motivo non passa");
    $ap = $http("/mydibest/prenotazione_risorsa.php?c=$cod_r9", ['c' => $cod_r9, 'azione' => 'approva', 'csrf_token' => $tok_ad], $jar);
    prova(in_array($ap['codice'], [302, 303], true) && $val_r9("SELECT stato FROM prenotazioni_risorse WHERE id = $id_r9") === 'confermata' && (int)$val_r9("SELECT COUNT(*) FROM log_attivita WHERE azione = 'Prenotazione risorsa: approvata' AND dettagli_json LIKE '%$cod_r9%'") === 1,
        "scheda: l'amministratore approva (resta nel registro delle operazioni)");
    prova(str_contains($http("/mydibest/prenotazione_risorsa.php?c=$cod_r9", null, $jar)['corpo'], 'Approvata da'), "scheda: la cronologia racconta chi ha approvato");

    // R10: chi gestisce modifica la prenotazione dalla scheda, chi ha prenotato e chi gestisce si scrivono, il file di un messaggio passa dal controllo di chi lo chiede
    $s_ad2 = $http("/mydibest/prenotazione_risorsa.php?c=$cod_r9", null, $jar);
    $s_ut2 = $http("/mydibest/prenotazione_risorsa.php?c=$cod_r9", null, $jar2);
    prova(str_contains($s_ad2['corpo'], 'id="pr-modulo-modifica"') && !str_contains($s_ut2['corpo'], 'id="pr-modulo-modifica"') && str_contains($s_ut2['corpo'], 'id="pr-messaggio"'),
        "scheda: il modulo di modifica lo vede solo chi gestisce, la casella dei messaggi anche chi ha prenotato");
    $modifica_r9 = ['c' => $cod_r9, 'azione' => 'modifica', 'giorno' => $lun_r9, 'ora' => '10:00', 'slot' => '1', 'motivo' => 'Prova R10', 'sv_scelto' => [$sv1 => '1', $sv2 => '1'], 'sv_qta' => [$sv1 => '3'], 'numero_campioni' => '7', 'nota' => 'Spostata di un\'ora'];
    $http("/mydibest/prenotazione_risorsa.php?c=$cod_r9", ['csrf_token' => $m_ut[1] ?? ''] + $modifica_r9, $jar2);
    prova((int)$val_r9("SELECT numero_campioni FROM prenotazioni_risorse WHERE id = $id_r9") === 5, "scheda: chi ha prenotato non modifica nemmeno con un POST a mano");
    $mo = $http("/mydibest/prenotazione_risorsa.php?c=$cod_r9", ['csrf_token' => $tok_ad] + $modifica_r9, $jar);
    prova(in_array($mo['codice'], [302, 303], true) && (int)$val_r9("SELECT numero_campioni FROM prenotazioni_risorse WHERE id = $id_r9") === 7 && $val_r9("SELECT TIME(inizio) FROM prenotazioni_risorse WHERE id = $id_r9") === '10:00:00'
        && $val_r9("SELECT motivo FROM prenotazioni_risorse WHERE id = $id_r9") === 'Prova R10' && $val_r9("SELECT stato FROM prenotazioni_risorse WHERE id = $id_r9") === 'confermata',
        "scheda: chi gestisce modifica orario, motivo e campioni (lo stato non cambia)");
    prova(str_contains($http("/mydibest/prenotazione_risorsa.php?c=$cod_r9", null, $jar)['corpo'], 'Modificata da'), "scheda: la cronologia racconta la modifica (dalla tabella dei messaggi)");
    $http("/mydibest/prenotazione_risorsa.php?c=$cod_r9", ['c' => $cod_r9, 'azione' => 'messaggio', 'testo' => 'Porto i campioni lunedì', 'csrf_token' => $m_ut[1] ?? ''], $jar2);
    prova((int)$val_r9("SELECT COUNT(*) FROM prenotazioni_risorse_messaggi WHERE prenotazione_id = $id_r9 AND ruolo = 'prenotante' AND testo = 'Porto i campioni lunedì'") === 1
        && str_contains($http("/mydibest/prenotazione_risorsa.php?c=$cod_r9", null, $jar)['corpo'], 'Porto i campioni lunedì'), "scheda: il messaggio di chi ha prenotato arriva in cronologia");
    // R13: la scheda ha prima la prenotazione, poi «Cosa puoi fare», in fondo «Messaggi»; nell'elenco del pannello la riga ha «Messaggi» con il numero (senza le righe automatiche)
    $s_r13 = $http("/mydibest/prenotazione_risorsa.php?c=$cod_r9", null, $jar)['corpo'];
    $pos_r13 = array_map(fn($x) => strpos($s_r13, $x), ['id="pr-dati"', 'id="titolo-azioni"', 'id="messaggi"']);
    prova(!in_array(false, $pos_r13, true) && $pos_r13[0] < $pos_r13[1] && $pos_r13[1] < $pos_r13[2] && !str_contains($s_r13, 'A che punto siamo'), "scheda: la prenotazione, poi «Cosa puoi fare», poi «Messaggi»");
    $n_msg_r13 = (int)$val_r9("SELECT COUNT(*) FROM prenotazioni_risorse_messaggi WHERE prenotazione_id = $id_r9 AND ruolo <> 'sistema'");
    $el_r13 = $http('/mydibest/admin/prenotazioni_risorse.php?p_id=20&modo=elenco&periodo=tutte', null, $jar)['corpo'];
    prova($n_msg_r13 >= 1 && str_contains($el_r13, "prenotazione_risorsa.php?c=$cod_r9#messaggi\"><i class=\"fa fa-comments me-md-1\" aria-hidden=\"true\"></i><span class=\"d-none d-md-inline\">Messaggi</span><span class=\"visually-hidden d-md-none\">Messaggi</span> <span class=\"badge text-bg-primary\">$n_msg_r13</span>"),
        "admin/prenotazioni_risorse.php: accanto ad «Apri» il pulsante «Messaggi» con il numero ($n_msg_r13)");
    $login_r9 = $http('/mydibest/prenotazione_risorsa_allegato.php?id=1');
    prova($login_r9['codice'] === 302 && str_contains($login_r9['dove'], 'saml_login.php'), "prenotazione_risorsa_allegato.php: non collegato = login");
    prova($http('/mydibest/prenotazione_risorsa_allegato.php?id=999999', null, $jar2)['codice'] === 404, "prenotazione_risorsa_allegato.php: un file che non c'è = «File non trovato.»");

    // R12: descrizione e file nel modulo a orario del laboratorio (multipart), descrizione e file nella scheda, il file lo scarica solo chi vede la scheda
    $multi_r12 = function (string $url, array $campi, array $file, string $jar_) use ($BASE) {
        $dati = $campi;
        foreach ($file as $i => [$nome, $contenuto]) {
            $tmp = tempnam(sys_get_temp_dir(), 'r12'); file_put_contents($tmp, $contenuto);
            $dati["allegati[$i]"] = new CURLFile($tmp, 'application/octet-stream', $nome);
        }
        $ch = curl_init($BASE . $url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 20, CURLOPT_COOKIEJAR => $jar_, CURLOPT_COOKIEFILE => $jar_, CURLOPT_POST => true, CURLOPT_POSTFIELDS => $dati]);
        curl_exec($ch); curl_close($ch);
    };
    prova(str_contains($pagina_r9['corpo'], 'enctype="multipart/form-data"') && str_contains($pagina_r9['corpo'], 'name="descrizione"') && str_contains($pagina_r9['corpo'], 'name="allegati[]"'),
        "calendario_area.php: il modulo di un laboratorio a orario chiede Descrizione e file (multipart)");
    $prima_r12 = $n_pren();
    $base_r12 = ['prenota_risorsa' => '1', 'risorsa_id' => '9791', 'inizio' => "$lun_r9 11:00:00", 'n_slot' => '1', 'motivo' => 'Prova R12', 'settimana' => $lun_r9, 'csrf_token' => $tok_r9,
        "sv_scelto[$sv1]" => '1', "sv_qta[$sv1]" => '2', 'numero_campioni' => '3', 'descrizione' => "Misure su tre campioni
di roccia"];
    $multi_r12($url_r9, $base_r12, [['virus.exe', 'MZ....']], $jar2);
    prova($n_pren() === $prima_r12, "calendario_area.php: un file non ammesso (exe) = niente prenotazione");
    $multi_r12($url_r9, $base_r12, [['elenco.pdf', "%PDF-1.4
1 0 obj<<>>endobj
trailer<<>>
%%EOF
"]], $jar2);
    $cod_r12 = (string)$val_r9("SELECT codice FROM prenotazioni_risorse WHERE risorsa_id = 9791 AND motivo = 'Prova R12'");
    $id_r12 = (int)$val_r9("SELECT id FROM prenotazioni_risorse WHERE codice = '$cod_r12'");
    prova($n_pren() === $prima_r12 + 1 && $cod_r12 !== '' && str_contains((string)$val_r9("SELECT descrizione FROM prenotazioni_risorse WHERE id = $id_r12"), 'di roccia'), "calendario_area.php: con descrizione e un pdf la prenotazione c'è e la descrizione è salvata");
    $mid_r12 = (int)$val_r9("SELECT id FROM prenotazioni_risorse_messaggi WHERE prenotazione_id = $id_r12 AND allegato_nome = 'elenco.pdf' AND ruolo = 'prenotante'");
    prova($mid_r12 > 0 && str_starts_with((string)$val_r9("SELECT allegato_file FROM prenotazioni_risorse_messaggi WHERE id = $mid_r12"), 'uploads/richieste_risorse/'), "calendario_area.php: il file sta nella cartella chiusa, come quelli delle richieste");
    $s_r12 = $http("/mydibest/prenotazione_risorsa.php?c=$cod_r12", null, $jar2);
    prova($senza_errori($s_r12) && str_contains($s_r12['corpo'], 'id="pr-descrizione"') && str_contains($s_r12['corpo'], 'di roccia') && str_contains($s_r12['corpo'], "prenotazione_risorsa_allegato.php?id=$mid_r12"), "prenotazione_risorsa.php: la scheda ha la descrizione e il file");
    $f_ut = $http("/mydibest/prenotazione_risorsa_allegato.php?id=$mid_r12", null, $jar2);
    $f_ad = $http("/mydibest/prenotazione_risorsa_allegato.php?id=$mid_r12", null, $jar);
    $f_an = $http("/mydibest/prenotazione_risorsa_allegato.php?id=$mid_r12");
    prova($f_ut['codice'] === 200 && str_starts_with($f_ut['corpo'], '%PDF') && $f_ad['codice'] === 200 && $f_an['codice'] === 302 && str_contains($f_an['dove'], 'saml_login.php'),
        "prenotazione_risorsa_allegato.php: il file lo scarica chi ha prenotato e chi gestisce, non collegato va al login");
}
foreach ((array)($loc_r9->query("SELECT allegato_file FROM prenotazioni_risorse_messaggi WHERE allegato_file <> '' AND prenotazione_id IN (SELECT id FROM prenotazioni_risorse WHERE risorsa_id = 9791)")?->fetch_all(MYSQLI_NUM) ?: []) as [$f_r12]) {
    @unlink($SITO . '/' . $f_r12);   // i file di prova non restano sul disco dell'ambiente locale
}
$pulisci_r9();

// ── La pagina «Prenotazioni» (R11): prenotazioni.php, un file del nucleo (la cartella /prenotazioni/ di LibreBooking non c'entra) ──
// Chi non è collegato vede l'elenco senza i collegamenti personali; chi è collegato ha «Le mie prenotazioni e richieste»; chi gestisce risorse anche «Le mie risorse».
sezione("Modulo Risorse: pagina «Prenotazioni»");
$pr_anon = $http('/mydibest/prenotazioni.php');
prova($senza_errori($pr_anon) && str_contains($pr_anon['corpo'], '<h1>Prenotazioni</h1>') && !str_contains($pr_anon['corpo'], 'miei_eventi.php#mie-richieste') && !str_contains($pr_anon['corpo'], 'risorse_responsabile.php'),
    "prenotazioni.php: non collegato vede la pagina senza i collegamenti personali");
$pr_doc = $http('/mydibest/prenotazioni.php', null, $jar2);
prova($senza_errori($pr_doc) && str_contains($pr_doc['corpo'], 'Le mie prenotazioni e richieste') && str_contains($pr_doc['corpo'], 'miei_eventi.php#mie-richieste'),
    "prenotazioni.php: chi è collegato ha «Le mie prenotazioni e richieste»");
$pr_ad = $http('/mydibest/prenotazioni.php', null, $jar);
prova($senza_errori($pr_ad) && str_contains($pr_ad['corpo'], 'risorse_responsabile.php') && str_contains($pr_ad['corpo'], 'Le mie risorse'),
    "prenotazioni.php: l'amministratore ha anche «Le mie risorse»");
prova($http('/mydibest/prenotazioni.php', ['x' => '1'])['codice'] === 403, "prenotazioni.php: un POST senza token è respinto dal nucleo");
// «Le mie risorse» da amministratore: la sezione «Le risorse che gestisci» (schede brevi con il badge delle richieste) si apre senza errori (era un 500)
$rr_ad = $http('/mydibest/risorse_responsabile.php', null, $jar);
prova($senza_errori($rr_ad) && str_contains($rr_ad['corpo'], 'id="gestisci-tutte"'), "risorse_responsabile.php da amministratore: 200 con «Le risorse che gestisci»");
