<?php
// tutorato.php - Modulo Didattica › Tutorato: bandi e lettere di incarico dei vincitori.
// L'operatore inserisce il bando (decreto del bando e della commissione, direttore dall'anagrafe, operatore che protocolla)
// e per ogni vincitore dati, attività, ore, periodo, compenso e docente responsabile; scarica il Word precompilato,
// vede l'anteprima del PDF e invia la lettera allo studente. Poi: conferma dello studente con SPID/CIE (incarico.php),
// firme PAdES del docente e del direttore (firma_incarico.php), protocollo. Dopo la firma: registro delle attività del tutor
// (registro_tutorato.php), dichiarazione di fine attività precompilata e firmata dal docente, protocollo della fine.
// Logica in inc/tutorato.php e inc/tutorato_registro.php.
require_once 'admin_header.php';
require_once __DIR__ . '/../inc/parziali/protocollo_stato.php';

if (!$puo_tutorato) nega_accesso();
function admin_redirect($url) { vai_a($url); }
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$base = "tutorato.php?p_id=" . (int)$filtro_p;
$autore = trim(($utente_admin['nome'] ?? '') . ' ' . ($utente_admin['cognome'] ?? ''));

// ==============================================================================
// FILE: anteprima del PDF, PDF corrente (con le firme), Word precompilato
// ==============================================================================
if (isset($_GET['file'], $_GET['incarico'])) {
    $i = incarico_tutorato($conn, (int)$_GET['incarico']);
    if (!$i) nega_accesso();
    while (ob_get_level() > 0) ob_end_clean();
    if ($_GET['file'] === 'ticket') {
        // «Per il ticket»: lettera repertoriata e dichiarazione individuale firmata in un .zip (la pagina è già riservata a chi gestisce il tutorato)
        $pk_t = \App\Core\App::per($conn)->get(\App\Tutorato\PacchettoTicket::class)->zip([(int)$i['id']], $puo_tutorato, $utente_admin);
        if ($pk_t['errore'] !== null) { http_response_code(404); exit($pk_t['errore']); }
        registra_log_audit($conn, "Tutorato: file per il ticket scaricati", ["Lettera" => (int)$i['id']]);
        invia_file_scaricabile($pk_t['percorso'], $pk_t['nome'], 'application/zip');
    }
    if ($_GET['file'] === 'word' && ($tmp = docx_lettera_incarico($i))) {
        invia_file_scaricabile($tmp, str_replace('.pdf', '.docx', nome_file_incarico($i)), 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');
    }
    if ($_GET['file'] === 'pdf' && ($f = pdf_corrente_incarico($i))) {
        header('Content-Type: application/pdf');
        header('Content-Disposition: ' . (isset($_GET['scarica']) ? 'attachment' : 'inline') . '; filename="' . nome_file_incarico($i, in_array($i['stato'], ['firmata', 'protocollata'], true) ? 'firmata' : '') . '"');
        header('Content-Length: ' . filesize($f)); header('X-Content-Type-Options: nosniff');
        readfile($f); exit;
    }
    // Originale e documento protocollato (e il file ripreso da Titulus, «Apri in Titulus»): solo chi lavora al tutorato, con lo stesso controllo di accesso della lettera
    if (in_array($_GET['file'], ['originale', 'protocollato', 'titulus', 'apri'], true)) {
        $fp_t = \App\Core\App::get(\App\Protocollo\FileProtocollato::class);
        if ($_GET['file'] === 'apri') {
            $url_t = $fp_t->indirizzoTitulus(\App\Protocollo\FileProtocollato::RIF_LETTERA, (int)$i['id']);
            if ($url_t === null) { http_response_code(404); exit('Documento non trovato in Titulus.'); }
            header('Location: ' . $url_t); exit;
        }
        $fd_t = $fp_t->apri(\App\Protocollo\FileProtocollato::RIF_LETTERA, (int)$i['id'], (string)$_GET['file']);
        if (!$fd_t) { http_response_code(404); exit('Documento non disponibile.'); }
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="' . preg_replace('/[^\w.\-]+/', '_', $fd_t['nome']) . '"');
        header('Content-Length: ' . filesize($fd_t['percorso'])); header('X-Content-Type-Options: nosniff');
        readfile($fd_t['percorso']); exit;
    }
    if ($_GET['file'] === 'segnata' && ($f = \App\Core\App::get(\App\Tutorato\ArchivioIncarichi::class)->segnatoCorrente($i))) {
        // La copia della lettera firmata con la segnatura di protocollo (l'originale firmato resta quello di Titulus)
        header('Content-Type: application/pdf');
        header('Content-Disposition: ' . (isset($_GET['scarica']) ? 'attachment' : 'inline') . '; filename="' . nome_file_incarico($i, 'protocollata') . '"');
        header('Content-Length: ' . filesize($f)); header('X-Content-Type-Options: nosniff');
        readfile($f); exit;
    }
    // Con più docenti la dichiarazione di fine attività è di uno di loro (&docente=ID, senza: il primo)
    $dc_f = \App\Tutorato\ServizioRegistroTutorato::docenteDellaFine($i, isset($_GET['docente']) ? (int)$_GET['docente'] : null) ?? \App\Tutorato\ServizioIncarichi::docentiDellaLettera($i)[0];
    if ($_GET['file'] === 'fine' && ($f = pdf_fine_corrente($i, $dc_f))) {
        $suff_f = count(\App\Tutorato\ServizioIncarichi::docentiDellaLettera($i)) > 1 ? 'docente_' . (int)$dc_f['ordine'] : '';
        header('Content-Type: application/pdf');
        header('Content-Disposition: ' . (isset($_GET['scarica']) ? 'attachment' : 'inline') . '; filename="FINE_ATTIVITA_' . str_replace('LETTERA_INCARICO_', '', nome_file_incarico($i, $suff_f)) . '"');
        header('Content-Length: ' . filesize($f)); header('X-Content-Type-Options: nosniff');
        readfile($f); exit;
    }
    if ($_GET['file'] === 'fine_anteprima') {
        // Anteprima della dichiarazione di fine attività con i dati attuali (ore approvate finora)
        $reg = registro_incarico($conn, (int)$i['id']);
        [$reg_f] = \App\Tutorato\ServizioRegistroTutorato::parteDelDocente($i, $reg, $dc_f);
        [$pdf] = pdf_fine_attivita($i, $reg, $dc_f['ore_approvate'] !== null ? (float)$dc_f['ore_approvate'] : (ore_registro($reg_f)['approvata'] ?: null), $dc_f);
        header('Content-Type: application/pdf'); header('Content-Disposition: inline; filename="anteprima_fine_attivita.pdf"');
        header('X-Content-Type-Options: nosniff');
        echo $pdf; exit;
    }
    if ($_GET['file'] === 'anteprima') {
        [$pdf] = pdf_lettera_incarico($i, json_decode((string)$i['studente_firma_json'], true) ?: null);
        header('Content-Type: application/pdf'); header('Content-Disposition: inline; filename="anteprima_' . nome_file_incarico($i) . '"');
        header('X-Content-Type-Options: nosniff');
        echo $pdf; exit;
    }
    http_response_code(404); exit('File non disponibile.');
}

// ==============================================================================
// AZIONI
// ==============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify($_POST['csrf_token'] ?? '');
    // Decreti in PDF, estremi del decreto di approvazione atti e ufficio di Ateneo che paga i tutor del bando
    if (isset($_POST['invita_registro_bando'])) {
        $bid = (int)($_POST['bando_id'] ?? 0);
        $n_inv = \App\Core\App::per($conn)->get(\App\Tutorato\ServizioRegistroTutorato::class)->invitaARegistroIlBando($bid, $autore);
        if ($n_inv) registra_log_audit($conn, "Tutorato: invito in blocco a compilare il registro", ["Bando" => $bid, "Inviti" => $n_inv]);
        flash_set($n_inv ? "Invito inviato a $n_inv tutor." : "Nessun tutor ha il registro indietro: non è partito niente.", $n_inv ? 'success' : 'warning');
        admin_redirect("$base&bando=$bid");
    }
    if (isset($_POST['salva_decreti'])) {
        $bid = (int)($_POST['bando_id'] ?? 0);
        $fsv = \App\Core\App::per($conn)->get(\App\Tutorato\FileTutorato::class);
        $bsv = \App\Core\App::per($conn)->get(\App\Tutorato\BandoRepository::class);
        $errd = [];
        if (!$bsv->perId($bid)) { flash_set('Bando non trovato.', 'danger'); admin_redirect($base); }
        foreach (['bando' => 'del bando', 'commissione' => 'della commissione', 'atti' => 'di approvazione atti'] as $t => $nome_t) {
            $fd = $_FILES['decreto_' . $t] ?? null;
            if ($fd && (int)($fd['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                [$ee, $pdf_d] = $fsv->leggiUpload($fd);
                $ee ??= $fsv->salvaDecreto($bid, $t, (string)$pdf_d);
                if ($ee) $errd[] = "Decreto $nome_t: $ee";
            }
        }
        if ($err_atti = $bsv->salvaDecretoAtti($bid, (string)($_POST['decreto_atti'] ?? ''), (string)($_POST['decreto_atti_data'] ?? ''))) $errd[] = $err_atti;
        $bsv->impostaUfficio($bid, (int)($_POST['ufficio_ateneo_id'] ?? 0) ?: null);
        registra_log_audit($conn, "Tutorato: decreti e ufficio pagamenti del bando", ["Bando" => $bid]);
        flash_set($errd ? implode(' ', $errd) : "Decreti e ufficio pagamenti salvati.", $errd ? 'danger' : 'success');
        admin_redirect("$base&bando=$bid");
    }
    // UNILAV del tutor (si carica dopo il protocollo della lettera)
    if (isset($_POST['carica_unilav'])) {
        $iid_u = (int)($_POST['incarico_id'] ?? 0);
        $fsv = \App\Core\App::per($conn)->get(\App\Tutorato\FileTutorato::class);
        [$ee, $pdf_u] = $fsv->leggiUpload($_FILES['unilav_pdf'] ?? null);
        $ee ??= $fsv->salvaUnilav($iid_u, (string)$pdf_u);
        if (!$ee) registra_log_audit($conn, "Tutorato: UNILAV caricato", ["Lettera" => $iid_u]);
        flash_set($ee ?? "UNILAV caricato.", $ee ? 'danger' : 'success');
        admin_redirect("$base&incarico=$iid_u#pagamento");
    }
    // «Per il ticket» per le pratiche scelte insieme
    if (isset($_POST['per_ticket'])) {
        $pk_t = \App\Core\App::per($conn)->get(\App\Tutorato\PacchettoTicket::class)->zip(array_map('intval', (array)($_POST['ids'] ?? [])), $puo_tutorato, $utente_admin);
        if ($pk_t['errore'] !== null) { flash_set($pk_t['errore'], 'warning'); admin_redirect("$base&vista=validare"); }
        registra_log_audit($conn, "Tutorato: file per il ticket scaricati", ["Lettere" => $pk_t['lettere']]);
        invia_file_scaricabile($pk_t['percorso'], $pk_t['nome'], 'application/zip');
    }
    // Il referente valida e passa le pratiche all'ufficio pagamenti (una, alcune o tutte)
    if (isset($_POST['passa_pagamenti'])) {
        $es = \App\Core\App::per($conn)->get(\App\Tutorato\ServizioPagamenti::class)->passa(array_map('intval', (array)($_POST['ids'] ?? [])), $autore);
        if ($es['passate']) registra_log_audit($conn, "Tutorato: pratiche passate all'ufficio pagamenti", ["Pratiche" => $es['passate']]);
        $msg = $es['passate'] ? $es['passate'] . ($es['passate'] === 1 ? " pratica passata" : " pratiche passate") . " all'ufficio pagamenti: ha ricevuto una notifica." : '';
        if ($es['errori']) {
            $nomi = [];
            foreach ($es['errori'] as $eid => $em) { $x = incarico_tutorato($conn, (int)$eid); $nomi[] = ($x ? trim($x['cognome'] . ' ' . $x['nome']) : "n. $eid") . ': ' . $em; }
            $msg .= ($msg !== '' ? ' ' : '') . 'Non passate: ' . implode(' · ', $nomi) . '.';
        }
        flash_set($msg !== '' ? $msg : 'Seleziona almeno una pratica.', $es['errori'] ? ($es['passate'] ? 'warning' : 'danger') : ($es['passate'] ? 'success' : 'warning'));
        admin_redirect("$base&vista=validare");
    }
    // Il referente rimanda la fine attività al docente con il motivo
    if (isset($_POST['rimanda_docente'])) {
        // con più docenti la scelta è «id lettera:id docente»
        [$rim_id, $rim_doc] = array_pad(explode(':', (string)($_POST['incarico_id'] ?? ''), 2), 2, null);
        $err = \App\Core\App::per($conn)->get(\App\Tutorato\ServizioPagamenti::class)->rimandaAlDocente((int)$rim_id, (string)($_POST['motivo'] ?? ''), $autore, $rim_doc !== null ? (int)$rim_doc : null);
        if (!$err) registra_log_audit($conn, "Tutorato: fine attività rimandata al docente", ["Lettera" => (int)($_POST['incarico_id'] ?? 0)]);
        flash_set($err ?? "Rimandata al docente: ha ricevuto l'email con il motivo.", $err ? 'danger' : 'warning');
        admin_redirect("$base&vista=validare");
    }
    // Import dei vincitori dal Word del decreto di approvazione atti: anteprima (resta nella pagina) e conferma
    if (isset($_POST['anteprima_graduatoria'])) {
        $bid_g = (int)($_POST['bando_id'] ?? 0);
        [$eg, $docx_g] = \App\Core\App::per($conn)->get(\App\Tutorato\FileTutorato::class)->leggiUpload($_FILES['graduatoria'] ?? null);
        $anteprima = $eg === null ? \App\Core\App::per($conn)->get(\App\Tutorato\ServizioImportBando::class)->anteprima($bid_g, (string)$docx_g) : ['errore' => str_replace('PDF', 'Word', $eg), 'righe' => [], 'decreti' => []];
        $_GET['bando'] = $bid_g; $_GET['importa'] = 1;
    } elseif (isset($_POST['importa_graduatoria'])) {
        $bid_g = (int)($_POST['bando_id'] ?? 0);
        $es_g = \App\Core\App::per($conn)->get(\App\Tutorato\ServizioImportBando::class)->importa($bid_g, (array)($_POST['r'] ?? []));
        $fatte_g = $es_g['creati'] + $es_g['aggiornati'];
        if ($fatte_g) registra_log_audit($conn, "Tutorato: vincitori importati dalla graduatoria", ["Bando" => $bid_g, "Lettere" => $es_g['creati'], "Bozze aggiornate" => $es_g['aggiornati']]);
        $msg_g = $es_g['creati'] . ($es_g['creati'] === 1 ? ' lettera creata' : ' lettere create') . ' in bozza'
               . ($es_g['aggiornati'] ? ', ' . $es_g['aggiornati'] . ($es_g['aggiornati'] === 1 ? ' bozza che c\'era già completata' : ' bozze che c\'erano già completate') . ' con i nuovi insegnamenti' : '')
               . ($es_g['saltati'] ? ", {$es_g['saltati']} " . ($es_g['saltati'] === 1 ? 'insegnamento già presente saltato' : 'insegnamenti già presenti saltati') : '') . '.'
               . ($fatte_g ? ' Completa codice fiscale ed email dei vincitori (le lettere con «dati da completare» non si possono ancora inviare).' : '')
               . ($es_g['errori'] ? ' ' . implode(' ', $es_g['errori']) : '');
        flash_set($msg_g, $es_g['errori'] ? ($fatte_g ? 'warning' : 'danger') : 'success');
        admin_redirect("$base&bando=$bid_g");
    }
    if (isset($_POST['elimina_bando'])) {
        $bid_e = (int)($_POST['bando_id'] ?? 0);
        $bando_e = \App\Core\App::per($conn)->get(\App\Tutorato\BandoRepository::class)->perId($bid_e);
        $err_e = \App\Core\App::per($conn)->get(\App\Tutorato\ServizioBandi::class)->elimina($bid_e);
        if (!$err_e) registra_log_audit($conn, "Tutorato: bando eliminato", ["Bando" => $bando_e['titolo'] ?? '', "Id" => $bid_e]);
        flash_set($err_e ?? "Bando «" . ($bando_e['titolo'] ?? '') . "» eliminato.", $err_e ? 'danger' : 'success');
        admin_redirect($err_e ? "$base&bando=$bid_e" : $base);
    }
    if (isset($_POST['salva_bando'])) {
        [$bid, $err] = salva_bando_tutorato($conn, $_POST + ['id' => (int)($_POST['bando_id'] ?? 0)], (int)$u_id_curr);
        if (!$err) registra_log_audit($conn, "Tutorato: bando salvato", ["Bando" => $_POST['titolo'] ?? '']);
        flash_set($err ?? "Bando salvato: ora aggiungi i vincitori.", $err ? 'danger' : 'success');
        admin_redirect($err ? "$base&" . ((int)($_POST['bando_id'] ?? 0) ? 'bando=' . (int)$_POST['bando_id'] . '&modifica=1' : 'nuovo_bando=1') : "$base&bando=$bid");
    }
    if (isset($_POST['salva_incarico'])) {
        [$iid, $err] = salva_incarico_tutorato($conn, $_POST + ['id' => (int)($_POST['incarico_id'] ?? 0)]);
        if (!$err) registra_log_audit($conn, "Tutorato: lettera di incarico salvata", ["Vincitore" => trim(($_POST['cognome'] ?? '') . ' ' . ($_POST['nome'] ?? ''))]);
        // Insegnamento, corso, titolo e date del periodo stanno ora nelle righe della lettera: le salva già salva_incarico_tutorato()
        if ($err) { $_SESSION['incarico_post'] = $_POST; flash_set($err, 'danger'); admin_redirect("$base&" . ($iid ? "incarico=$iid" : "nuovo_incarico=1&bando=" . (int)($_POST['bando_id'] ?? 0))); }
        flash_set("Lettera salvata: controlla l'anteprima e inviala allo studente.");
        admin_redirect("$base&incarico=$iid");
    }
    $iid = (int)($_POST['incarico_id'] ?? 0);
    if (isset($_POST['invia_studente'])) {
        $err = invia_incarico_studente($conn, $iid, $autore);
        if (!$err) registra_log_audit($conn, "Tutorato: lettera inviata allo studente", ["Lettera" => $iid]);
        flash_set($err ?? "Lettera inviata: lo studente riceve l'email con il link per controllare e confermare con SPID/CIE.", $err ? 'danger' : 'success');
        admin_redirect("$base&incarico=$iid");
    }
    if (isset($_POST['cambia_iter'])) {
        $err = \App\Core\App::per($conn)->get(\App\Tutorato\ServizioIncarichi::class)->cambiaIter($iid, (string)($_POST['iter'] ?? ''), $autore);
        if (!$err) registra_log_audit($conn, "Tutorato: iter della lettera cambiato", ["Lettera" => $iid, "Iter" => $_POST['iter'] ?? '']);
        flash_set($err ?? "Iter della lettera aggiornato.", $err ? 'danger' : 'success');
        admin_redirect("$base&incarico=$iid");
    }
    if (isset($_POST['sollecita_firma'])) {
        $err = \App\Core\App::per($conn)->get(\App\Tutorato\ServizioRegistroTutorato::class)->sollecitaFirma($iid, $autore);
        if (!$err) registra_log_audit($conn, "Tutorato: sollecito della firma", ["Lettera" => $iid]);
        flash_set($err ?? "Sollecito inviato: la persona riceve di nuovo l'email con il link per firmare.", $err ? 'danger' : 'success');
        admin_redirect("$base&incarico=$iid");
    }
    if (isset($_POST['invita_registro'])) {
        $err = \App\Core\App::per($conn)->get(\App\Tutorato\ServizioRegistroTutorato::class)->invitaARegistro($iid, $autore);
        if (!$err) registra_log_audit($conn, "Tutorato: invito a compilare il registro", ["Lettera" => $iid]);
        flash_set($err ?? "Invito inviato al tutor.", $err ? 'danger' : 'success');
        admin_redirect("$base&incarico=$iid#fine");
    }
    if (isset($_POST['invia_fine_docente'])) {
        // con più docenti il pulsante dice di chi è («d» + id del docente)
        $v_fine = (string)$_POST['invia_fine_docente'];
        $err = \App\Core\App::per($conn)->get(\App\Tutorato\ServizioRegistroTutorato::class)->inviaFineAlDocente($iid, $autore, str_starts_with($v_fine, 'd') ? (int)substr($v_fine, 1) : null);
        if (!$err) registra_log_audit($conn, "Tutorato: fine attività inviata al docente per la firma", ["Lettera" => $iid]);
        flash_set($err ?? "Dichiarazione di fine attività inviata al docente per la firma.", $err ? 'danger' : 'success');
        admin_redirect("$base&incarico=$iid#fine");
    }
    if (isset($_POST['presa_servizio'])) {
        $err = \App\Core\App::per($conn)->get(\App\Tutorato\ServizioIncarichi::class)->presaServizio($iid, $autore);
        if (!$err) registra_log_audit($conn, "Tutorato: presa di servizio su Uniticket verificata", ["Lettera" => $iid]);
        flash_set($err ?? "Presa di servizio verificata: ora puoi inviare la lettera allo studente.", $err ? 'danger' : 'success');
        admin_redirect("$base&incarico=$iid");
    }
    if (isset($_POST['carica_firmato'])) {
        // L'operatore carica il PDF firmato ricevuto dal docente o dal direttore (es. firmato fuori dal portale)
        $i = incarico_tutorato($conn, $iid);
        $ruolo = $i && $i['stato'] === 'confermata' ? 'docente' : 'direttore';
        $f = $_FILES['pdf_firmato'] ?? null;
        $err = (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || $f['size'] > 20 * 1024 * 1024) ? "Scegli il PDF firmato (fino a 20 MB)." : registra_firma_incarico($conn, $iid, $ruolo, (string)file_get_contents($f['tmp_name']), 'caricata dall\'Ufficio: ' . $autore);
        if (!$err) registra_log_audit($conn, "Tutorato: firma caricata dall'ufficio", ["Lettera" => $iid, "Firma" => $ruolo]);
        flash_set($err ?? "Firma del " . $ruolo . " registrata: la lettera è passata al passo successivo.", $err ? 'danger' : 'success');
        admin_redirect("$base&incarico=$iid");
    }
    if (isset($_POST['riprova_file_prot'])) {
        // «Riprova da Titulus»: riprende il file protocollato della lettera (solo lettura)
        if (incarico_tutorato($conn, $iid)) {
            [$msg_fp, $tipo_fp] = protocollo_file_azione($conn, \App\Protocollo\FileProtocollato::RIF_LETTERA, $iid, 'Tutorato: lettera');
            flash_set($msg_fp, $tipo_fp);
        }
        admin_redirect("$base&incarico=$iid");
    }
    if (isset($_POST['protocolla_titulus'])) {
        // Il numero lo assegna Titulus: la lettera firmata parte come documento e il protocollo si registra da solo
        $es_t = \App\Core\App::per($conn)->get(\App\Tutorato\ProtocollaLetteraInTitulus::class)->protocolla($iid, !empty($_POST['invia_copia']), $autore, (int)($_SESSION['utente_id'] ?? 0) ?: null);
        if ($es_t['errore'] === null) registra_log_audit($conn, "Tutorato: lettera protocollata con Titulus", ["Lettera" => $iid, "Protocollo" => $es_t['numero']]);
        flash_set($es_t['errore'] ?? ("Protocollata in Titulus con il numero " . $es_t['numero'] . "."), $es_t['errore'] ? 'danger' : 'success');
        admin_redirect("$base&incarico=$iid");
    }
    // Esito incerto o «in approvazione» in Titulus: lo chiude l'operatore dopo aver cercato la lettera in Titulus
    if (isset($_POST['prot_incerto_chiudi']) || isset($_POST['prot_respinto'])) {
        if ($x_st = incarico_tutorato($conn, $iid)) {
            [$msg_st, $tipo_st] = protocollo_stato_azione($conn, \App\Tutorato\ProtocollaLetteraInTitulus::RIF, $iid, isset($_POST['prot_respinto']), 'Tutorato: lettera');
            if ($x_st['stato'] === 'in_titulus' && $tipo_st === 'success') {
                \App\Core\App::per($conn)->get(\App\Tutorato\ServizioIncarichi::class)->nonInTitulus($iid, $autore);
                $msg_st = isset($_POST['prot_respinto']) ? "Registrato: in Titulus la lettera è stata respinta. Ora puoi premere «Invia al protocollo»." : "Registrato: in Titulus la lettera non c'è. Ora puoi premere «Invia al protocollo».";
            }
            flash_set($msg_st, $tipo_st);
        }
        admin_redirect("$base&incarico=$iid");
    }
    // Iter «approva e firma»: invio al protocollo, controllo, documento confermato a mano, ritorno al Direttore nel portale se la regola non è più «iter»
    if (isset($_POST['invia_iter'])) {
        $r_it = \App\Core\App::per($conn)->get(\App\Tutorato\AvvioIterLettera::class)->invia($iid, $autore, (int)($_SESSION['utente_id'] ?? 0) ?: null);
        if ($r_it['inviata']) registra_log_audit($conn, "Tutorato: lettera inviata al protocollo per la firma in Titulus", ["Lettera" => $iid]);
        flash_set($r_it['messaggio'], $r_it['tono']);
        admin_redirect("$base&incarico=$iid");
    }
    if (isset($_POST['manda_direttore'])) {
        $err = \App\Tutorato\AvvioIterLettera::regolaInIter(\App\Core\App::per($conn)->get(\App\Protocollo\ProtocolloRepository::class))
            ? "La regola delle lettere è in azione «iter»: premi «Invia al protocollo»."
            : \App\Core\App::per($conn)->get(\App\Tutorato\ServizioIncarichi::class)->passaAlDirettore($iid, '', $autore);
        if (!$err) registra_log_audit($conn, "Tutorato: lettera mandata alla firma del Direttore nel portale", ["Lettera" => $iid]);
        flash_set($err ?? "Il Direttore ha ricevuto l'email con il link per firmare.", $err ? 'danger' : 'success');
        admin_redirect("$base&incarico=$iid");
    }
    if (isset($_POST['controlla_iter'])) {
        if (incarico_tutorato($conn, $iid)) {
            [$msg_it, $tono_it] = protocollo_iter_azione($conn, \App\Tutorato\ProtocollaLetteraInTitulus::RIF, $iid);
            flash_set($msg_it, $tono_it);
        }
        admin_redirect("$base&incarico=$iid");
    }
    if (isset($_POST['carica_titulus'])) {
        // Il file «da controllare» si conferma a mano: è la lettera firmata dal Direttore, con il numero già letto da Titulus
        $f = $_FILES['pdf_titulus'] ?? null;
        $err = (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$f['tmp_name'])) ? "Scegli il PDF del documento protocollato."
            : (incarico_tutorato($conn, $iid) ? \App\Core\App::per($conn)->get(\App\Protocollo\GiroIter::class)->confermaAMano(\App\Tutorato\ProtocollaLetteraInTitulus::RIF, $iid, (string)$f['tmp_name'], (int)($_SESSION['utente_id'] ?? 0) ?: null) : "Lettera non trovata.");
        if (!$err) registra_log_audit($conn, "Tutorato: lettera firmata in Titulus confermata dall'ufficio", ["Lettera" => $iid]);
        flash_set($err ?? "Documento confermato: la lettera è repertoriata e il registro del tutor è aperto.", $err ? 'danger' : 'success');
        admin_redirect("$base&incarico=$iid");
    }
    if (isset($_POST['protocolla'])) {
        // il numero scritto a mano passa dalla prenotazione dell'invio: non si accetta se Titulus ne ha dato un altro, e chiude un esito incerto solo se la registrazione riesce
        $f = $_FILES['pdf_titulus'] ?? null; // solo per una lettera «in firma in Titulus»: il PDF firmato dal Direttore lì
        $pdf_t = $f && ($f['error'] ?? 1) === UPLOAD_ERR_OK && $f['size'] <= 20 * 1024 * 1024 && is_uploaded_file((string)$f['tmp_name']) ? (string)file_get_contents($f['tmp_name']) : '';
        $err = \App\Core\App::per($conn)->get(\App\Tutorato\ProtocollaLetteraInTitulus::class)->protocolloAMano($iid, (string)($_POST['protocollo'] ?? ''), (string)($_POST['protocollo_data'] ?? ''), !empty($_POST['invia_copia']), $autore, $pdf_t);
        if (!$err) registra_log_audit($conn, "Tutorato: lettera protocollata", ["Lettera" => $iid, "Protocollo" => $_POST['protocollo'] ?? '']);
        flash_set($err ?? "Protocollo registrato.", $err ? 'danger' : 'success');
        admin_redirect("$base&incarico=$iid");
    }
    if (isset($_POST['salva_dati_fine'])) {
        $err = salva_dati_fine_attivita($conn, $iid, $_POST);
        flash_set($err ?? "Dati della fine attività salvati.", $err ? 'danger' : 'success');
        admin_redirect("$base&incarico=$iid#fine");
    }
    if (isset($_POST['carica_fine_firmata'])) {
        // Dichiarazione di fine attività firmata dal docente fuori dal portale
        $f = $_FILES['pdf_firmato'] ?? null;
        $err = (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || $f['size'] > 20 * 1024 * 1024) ? "Scegli il PDF firmato (fino a 20 MB)." : registra_firma_fine($conn, $iid, (string)file_get_contents($f['tmp_name']), 'caricata dall\'Ufficio: ' . $autore, !empty($_POST['fine_docente']) ? (int)$_POST['fine_docente'] : null);
        if (!$err) registra_log_audit($conn, "Tutorato: fine attività firmata caricata dall'ufficio", ["Lettera" => $iid]);
        flash_set($err ?? "Firma della dichiarazione di fine attività registrata.", $err ? 'danger' : 'success');
        admin_redirect("$base&incarico=$iid#fine");
    }
    if (isset($_POST['protocolla_fine'])) {
        $err = protocolla_fine_attivita($conn, $iid, (string)($_POST['fine_protocollo'] ?? ''), $autore);
        if (!$err) registra_log_audit($conn, "Tutorato: fine attività protocollata", ["Lettera" => $iid, "Protocollo" => $_POST['fine_protocollo'] ?? '']);
        flash_set($err ?? "Protocollo della fine attività registrato.", $err ? 'danger' : 'success');
        admin_redirect("$base&incarico=$iid#fine");
    }
    if (isset($_POST['annulla'])) {
        $err = annulla_incarico($conn, $iid, (string)($_POST['motivo'] ?? ''), $autore);
        if (!$err) registra_log_audit($conn, "Tutorato: lettera annullata", ["Lettera" => $iid]);
        flash_set($err ?? "Lettera annullata: i link inviati non funzionano più.", $err ? 'danger' : 'warning');
        admin_redirect("$base&incarico=$iid");
    }
    if (isset($_POST['duplica'])) {
        $nuovo = duplica_incarico($conn, $iid);
        flash_set($nuovo ? "Copia creata in bozza: correggi e invia." : "Copia non riuscita.", $nuovo ? 'success' : 'danger');
        admin_redirect($nuovo ? "$base&incarico=$nuovo" : "$base&incarico=$iid");
    }
}

// ==============================================================================
// PAGINA
// ==============================================================================
$operatori_b = operatori_ufficio($conn, 'bandi') ?: operatori_ufficio($conn);
$inc_sel = !empty($_GET['incarico']) ? incarico_tutorato($conn, (int)$_GET['incarico']) : null;
$bando_sel = !empty($_GET['bando']) ? bando_tutorato($conn, (int)$_GET['bando']) : ($inc_sel ? bando_tutorato($conn, (int)$inc_sel['bando_id']) : null);
if ($bando_sel) $percorso_elemento = (string)$bando_sel['titolo']; // ultimo pezzo del percorso del pannello (briciole)
$passi_html = function (array $i) use ($h) {
    $o = '<ol class="list-unstyled d-flex flex-wrap gap-1 mb-0 small" aria-label="Iter della lettera">';
    foreach (passi_incarico($i) as $k => [$n, $fatto, $ora]) {
        $st = $fatto ? 'background:#dcfce7;color:#166534;' : ($ora ? 'background:#047857;color:#fff;' : 'background:#f1f5f9;color:#475569;');
        if ($k) $o .= '<li class="align-self-center text-secondary" aria-hidden="true">›</li>';
        $o .= '<li class="px-2 py-1 rounded fw-bold" style="' . $st . '"' . ($ora ? ' aria-current="step"' : '') . '><i class="fa ' . ($fatto ? 'fa-check' : ($ora ? 'fa-location-dot' : 'fa-circle')) . ' me-1" aria-hidden="true"></i>' . $h($n) . '</li>';
    }
    return $o . '</ol>';
};
?>
<?php
echo pn_testata('Tutorato · lettere di incarico', 'fa-user-graduate',
    'Per ogni bando: i vincitori, la lettera di incarico, la conferma dello studente, le firme e il protocollo.',
    '<a class="btn btn-sm btn-outline-secondary" href="email.php?p_id=' . (int)$filtro_p . '&amp;gruppo=Tutorato"><i class="fa fa-envelope-open-text me-1" aria-hidden="true"></i>Testi delle email</a>',
    );
?>

<?php
$pag_sv = \App\Core\App::per($conn)->get(\App\Tutorato\ServizioPagamenti::class);
$da_validare = $pag_sv->daValidare();
$cifr_ok = \App\Core\App::per($conn)->get(\App\Tutorato\ServizioDichiarazione::class)->richiesta();
$vista_validare = ($_GET['vista'] ?? '') === 'validare';
$vista_cosa = ($_GET['vista'] ?? '') === 'cosa'; // «Cosa devo fare»: si apre dalla voce di menu del modulo; chi arriva con altri indirizzi vede ciò che vedeva
// Lettere che l'iter in Titulus non riesce a chiudere da solo
$da_controllare_t = array_values(array_filter(\App\Core\App::per($conn)->get(\App\Protocollo\GiroIter::class)->daControllare(), fn(array $x): bool => $x['rif_tipo'] === \App\Tutorato\ProtocollaLetteraInTitulus::RIF));
?>
<ul class="nav nav-pills mb-3" aria-label="Sezioni del tutorato">
    <li class="nav-item"><a class="nav-link<?php echo $vista_cosa ? ' active' : ''; ?>"<?php echo $vista_cosa ? ' aria-current="page"' : ''; ?> href="<?php echo $base; ?>&amp;vista=cosa"><i class="fa fa-list-check me-1" aria-hidden="true"></i>Cosa devo fare</a></li>
    <li class="nav-item"><a class="nav-link<?php echo !$vista_validare && !$vista_cosa ? ' active' : ''; ?>" href="<?php echo $base; ?>"><i class="fa fa-user-graduate me-1" aria-hidden="true"></i>Bandi e lettere</a></li>
    <li class="nav-item"><a class="nav-link<?php echo $vista_validare ? ' active' : ''; ?>" href="<?php echo $base; ?>&amp;vista=validare"><i class="fa fa-clipboard-check me-1" aria-hidden="true"></i>Da validare e pagamenti<?php echo $da_validare ? ' <span class="badge bg-warning text-dark">' . count($da_validare) . '</span>' : ''; ?></a></li>
</ul>
<?php if (!$cifr_ok && $is_full_admin): ?><div class="alert alert-warning small"><i class="fa fa-triangle-exclamation me-1" aria-hidden="true"></i><strong>Dichiarazione individuale online non attiva.</strong> Per conservare i dati bancari dei tutor cifrati scrivi nel file <code>.env</code> la riga <code>CIFRATURA_CHIAVE=</code> seguita da una frase lunga e casuale (almeno 16 caratteri, da conservare anche fuori dal server). Finché manca, la dichiarazione non si richiede agli studenti.</div><?php endif; ?>
<?php if ($da_controllare_t): ?>
<div class="alert alert-warning small" role="alert" data-iter-da-controllare><i class="fa fa-triangle-exclamation me-1" aria-hidden="true"></i><strong>Lettere da controllare in Titulus:</strong>
    <ul class="mb-0 mt-1"><?php foreach ($da_controllare_t as $x): ?><li><a class="fw-bold" href="<?php echo $base; ?>&amp;incarico=<?php echo (int)$x['rif_id']; ?>"><?php echo $h($x['oggetto']); ?></a><?php echo $x['motivo'] !== '' ? ' · ' . $h($x['motivo']) : ''; ?></li><?php endforeach; ?></ul></div>
<?php endif; ?>

<?php if ($vista_cosa):
    // Cosa devo fare nel tutorato: i numeri di ciò che aspetta chi gestisce, su tutti i bandi (CoseDaFare); ogni pulsante apre la scheda giusta
    $cose_t = \App\Core\App::get(\App\Portale\CoseDaFare::class);
    $per_stato_t = []; $n_registri_t = 0;
    try { $per_stato_t = $cose_t->tutoratoPerStato(); $n_registri_t = $cose_t->tutoratoRegistriDaControllare();
        // le firmate dal docente senza il link del Direttore non sono «da firmare»: aspettano di andare al protocollo
        if ($n_fermi_t = $cose_t->tutoratoLettereDaInviare()) { $per_stato_t['da_inviare'] = $n_fermi_t; $per_stato_t['firmata_docente'] = max(0, ($per_stato_t['firmata_docente'] ?? 0) - $n_fermi_t); } } catch (\Throwable $e) { error_log('Tutorato, cosa devo fare: ' . $e->getMessage()); }
    $nt = fn(string ...$k) => array_sum(array_map(fn($x) => $per_stato_t[$x] ?? 0, $k));
    // le due tessere dell'iter «approva e firma» solo se serve (regola in «iter», o lettere rimaste in quegli stati)
    $con_iter_t = \App\Tutorato\AvvioIterLettera::regolaInIter(\App\Core\App::per($conn)->get(\App\Protocollo\ProtocolloRepository::class)) || $nt('da_inviare', 'in_titulus') > 0;
    echo pn_compiti(array_merge($con_iter_t ? [
        ['numero' => $nt('da_inviare'), 'titolo' => 'Da inviare al protocollo', 'testo' => 'Firmate dal docente e non partite per Titulus.', 'href' => $base, 'bottone' => 'Apri i bandi', 'tono' => 'tuo', 'vuoto' => 'Nessuna lettera ferma.'],
        ['numero' => $nt('in_titulus'), 'titolo' => 'In firma in Titulus', 'testo' => 'Il Direttore le firma in Titulus: il portale controlla da solo.', 'href' => $base, 'bottone' => 'Vedi i bandi', 'tono' => 'attesa', 'vuoto' => 'Nessuna lettera in firma in Titulus.'],
    ] : [], [
        ['numero' => $nt('bozza'), 'titolo' => 'Lettere da inviare', 'testo' => 'Vincitori con la lettera ancora in bozza.', 'href' => $base, 'bottone' => 'Apri i bandi', 'tono' => 'tuo', 'vuoto' => 'Nessuna lettera in bozza.'],
        ['numero' => $nt('firmata'), 'titolo' => 'Lettere da validare', 'testo' => 'Firmate da tutti: controllale e registra il protocollo.', 'href' => $base, 'bottone' => 'Apri i bandi', 'tono' => 'tuo', 'vuoto' => 'Nessuna lettera da validare.'],
        ['numero' => $nt('confermata', 'firmata_docente'), 'titolo' => 'Incarichi da firmare', 'testo' => 'Firma del docente o del Direttore: hanno ricevuto il link.', 'href' => $base, 'bottone' => 'Vedi i bandi', 'tono' => 'attesa', 'vuoto' => 'Nessuna firma in attesa.'],
        ['numero' => $n_registri_t, 'titolo' => 'Registri da controllare', 'testo' => 'Tutor con ore inviate e non ancora approvate dal docente.', 'href' => $base, 'bottone' => 'Vedi i bandi', 'tono' => 'attesa', 'vuoto' => 'Nessun registro da controllare.'],
        ['numero' => count($da_validare), 'titolo' => 'Pagamenti da preparare', 'testo' => 'Fine attività firmata: controlla e passa all\'ufficio pagamenti.', 'href' => $base . '&vista=validare', 'bottone' => 'Prepara i pagamenti', 'tono' => 'tuo', 'vuoto' => 'Nessun pagamento da preparare.'],
        ['numero' => $nt('inviata'), 'titolo' => 'Aspettano lo studente', 'testo' => 'Devono confermare con SPID o CIE. Puoi rimandare l\'email dalla lettera.', 'href' => $base, 'bottone' => 'Vedi', 'tono' => 'attesa', 'vuoto' => 'Nessuna conferma in attesa.'],
    ]), 'Cosa devo fare nel tutorato'); ?>
    <div class="d-flex flex-wrap gap-2"><a class="btn btn-outline-secondary fw-bold" href="<?php echo $base; ?>"><i class="fa fa-user-graduate me-1" aria-hidden="true"></i>Bandi e lettere</a>
        <a class="btn btn-outline-secondary fw-bold" href="<?php echo $base; ?>&amp;nuovo_bando=1"><i class="fa fa-plus-circle me-1" aria-hidden="true"></i>Nuovo bando</a></div>

<?php elseif ($vista_validare): ?>
    <p class="small text-secondary">Pratiche con la lettera protocollata e la <strong>fine attività firmata dal docente titolare</strong> (non serve il protocollo). Controlla ore e documenti, poi passale all'ufficio pagamenti: una sola notifica per ufficio con l'elenco.</p>
    <?php if (!$da_validare): ?><div class="card border-0 shadow-sm"><div class="card-body"><?php echo pn_vuoto("Niente da validare: quando un docente firma la fine attività la pratica compare qui.", "fa-clipboard-check"); ?></div></div>
    <?php else: ?>
    <form method="POST" id="formValida"><?php csrf_field(); ?>
    <div class="card border-0 shadow-sm"><div class="table-responsive"><table class="table table-sm align-middle small mb-0">
        <thead class="table-light"><tr><th class="ui-w-34"><input type="checkbox" class="form-check-input" id="selTutte" aria-label="Seleziona tutte le pratiche pronte"></th><th>Tutor</th><th class="text-center">Ore</th><th>Compenso</th><th>Controlli</th><th></th></tr></thead><tbody>
        <?php foreach ($da_validare as $x): $pronta = !$x['_controlli']; $c = $x['_compenso']; ?>
            <tr><td><input type="checkbox" class="form-check-input pratica-pronta" name="ids[]" value="<?php echo (int)$x['id']; ?>"<?php echo $pronta ? '' : ' disabled'; ?> aria-label="Seleziona <?php echo $h(trim($x['cognome'] . ' ' . $x['nome'])); ?>"></td>
                <td><a class="fw-bold text-decoration-none" href="<?php echo $base; ?>&amp;incarico=<?php echo (int)$x['id']; ?>#pagamento"><?php echo $h(trim($x['cognome'] . ' ' . $x['nome'])); ?></a><div class="text-secondary"><?php echo $h($x['bando_titolo']); ?></div>
                    <?php if ($x['pagamento_stato'] === 'rimandata'): ?><div class="mt-1"><span class="badge bg-warning text-dark">Rimandata dall'ufficio</span> <span class="text-secondary"><?php echo $h($x['pagamento_nota']); ?></span></div><?php endif; ?></td>
                <td class="text-center"><strong<?php echo $c['cambiato'] ? ' class="text-warning-emphasis"' : ''; ?>><?php echo $h(ore_testo($c['ore'])); ?></strong> / <?php echo $h(ore_testo($x['ore'])); ?></td>
                <td class="text-nowrap">€ <?php echo number_format($c['lettera'], 2, ',', '.'); ?><div class="text-secondary ui-fs-80">lordo ente € <?php echo number_format($c['lordo'], 2, ',', '.'); ?><?php echo $c['cambiato'] ? ' · in lettera era € ' . number_format($c['lettera_originale'], 2, ',', '.') : ''; ?></div></td>
                <td><?php if ($pronta): ?><span class="badge bg-success">tutto presente</span><?php else: ?><ul class="mb-0 ps-3 text-danger ui-maxw-340"><?php foreach ($x['_controlli'] as $m): ?><li><?php echo $h($m); ?></li><?php endforeach; ?></ul><?php endif; ?></td>
                <td class="text-end"><a class="btn btn-sm btn-outline-secondary py-0" href="<?php echo $base; ?>&amp;incarico=<?php echo (int)$x['id']; ?>#pagamento">Apri</a></td></tr>
        <?php endforeach; ?>
        </tbody></table></div></div>
    <p class="mt-3 d-flex flex-wrap gap-2 align-items-center"><button type="submit" name="passa_pagamenti" value="1" class="btn btn-success fw-bold" data-confirm="Passare le pratiche selezionate all'ufficio pagamenti?"><i class="fa fa-paper-plane me-1" aria-hidden="true"></i>Passa le selezionate all'ufficio pagamenti</button>
        <?php if (\App\Tutorato\PacchettoTicket::disponibile()): ?><button type="submit" name="per_ticket" value="1" data-risponde-file class="btn btn-outline-primary fw-bold" title="Un .zip con la lettera repertoriata e la dichiarazione individuale firmata delle pratiche selezionate"><i class="fa fa-file-zipper me-1" aria-hidden="true"></i>Per il ticket</button><?php endif; ?>
        <span class="small text-secondary">Una pratica con documenti mancanti non si può passare: la colonna «Controlli» dice cosa manca.</span></p>
    </form>
    <script nonce="<?php echo csp_nonce(); ?>">document.getElementById('selTutte').addEventListener('change', function (e) { document.querySelectorAll('.pratica-pronta:not(:disabled)').forEach(function (c) { c.checked = e.target.checked; }); });</script>
    <details class="mt-3"><summary class="fw-bold small">Rimandare una pratica al docente (fine attività da rivedere)</summary>
        <form method="POST" class="row g-2 mt-1"><?php csrf_field(); ?>
            <div class="col-md-4"><select name="incarico_id" class="form-select form-select-sm" required aria-label="Pratica"><option value="">Scegli la pratica…</option><?php foreach ($da_validare as $x): $dc_r = \App\Tutorato\ServizioIncarichi::docentiDellaLettera(incarico_tutorato($conn, (int)$x['id']) ?? $x); ?><?php if (count($dc_r) > 1): foreach ($dc_r as $d_r): ?><option value="<?php echo (int)$x['id'] . ':' . (int)$d_r['id']; ?>"><?php echo $h(trim($x['cognome'] . ' ' . $x['nome']) . ' · dichiarazione di Prof. ' . trim($d_r['nome'] . ' ' . $d_r['cognome'])); ?></option><?php endforeach; else: ?><option value="<?php echo (int)$x['id']; ?>"><?php echo $h(trim($x['cognome'] . ' ' . $x['nome'])); ?></option><?php endif; ?><?php endforeach; ?></select></div>
            <div class="col-md-6"><input class="form-control form-control-sm" name="motivo" maxlength="500" required placeholder="Perché la rimandi (il docente lo riceve per email)" aria-label="Motivo"></div>
            <div class="col-md-2"><button type="submit" name="rimanda_docente" value="1" class="btn btn-sm btn-outline-danger w-100">Rimanda al docente</button></div></form></details>
    <?php endif; ?>

<?php elseif (!empty($_GET['nuovo_bando']) || ($bando_sel && !empty($_GET['modifica']))):
    $b = $bando_sel ?: ['id' => 0, 'titolo' => '', 'anno_accademico' => anno_accademico_corrente() . '/' . (anno_accademico_corrente() + 1), 'decreto_bando' => '', 'decreto_bando_data' => '', 'decreto_commissione' => '', 'decreto_commissione_data' => '',
                         'direttore_persona_id' => '', 'direttore_nome' => '', 'direttore_email' => '', 'direttore_cf' => '', 'operatore_id' => operatore_ufficio($conn, 0, $utente_admin)['id'] ?? null, 'luogo' => 'Rende'];
    // Direttore proposto: quello dell'ultimo bando
    if (!$b['id'] && ($ult = bandi_tutorato($conn)[0] ?? null)) foreach (['direttore_persona_id', 'direttore_nome', 'direttore_email', 'direttore_cf', 'operatore_id', 'luogo'] as $k) $b[$k] = $ult[$k];
?>
    <nav class="small mb-2"><a href="<?php echo $base; ?>" class="text-decoration-none"><i class="fa fa-arrow-left me-1" aria-hidden="true"></i>Bandi</a></nav>
    <form method="POST" class="card border-0 shadow-sm" id="formBando"><div class="card-body">
        <?php csrf_field(); ?><input type="hidden" name="bando_id" value="<?php echo (int)$b['id']; ?>">
        <h5 class="fw-bold mb-3"><?php echo $b['id'] ? 'Modifica bando' : 'Nuovo bando di tutorato'; ?></h5>
        <div class="row g-2">
            <div class="col-md-9"><label class="form-label small fw-bold" for="bTit">Titolo <span class="text-danger">*</span></label><input class="form-control" id="bTit" name="titolo" value="<?php echo $h($b['titolo']); ?>" required maxlength="255" placeholder="es. Tutorato e attività didattico-integrative – I semestre"></div>
            <div class="col-md-3"><label class="form-label small fw-bold" for="bAa">Anno accademico</label><select class="form-select" id="bAa" name="anno_accademico"><?php foreach (anni_accademici_scelta() as $a): ?><option<?php echo $a === $b['anno_accademico'] ? ' selected' : ''; ?>><?php echo $a; ?></option><?php endforeach; ?></select></div>
            <div class="col-md-3"><label class="form-label small fw-bold" for="bDb">Decreto del bando (D.D. n.) <span class="text-danger">*</span></label><input class="form-control" id="bDb" name="decreto_bando" value="<?php echo $h($b['decreto_bando']); ?>" required maxlength="100" placeholder="es. 123/2026"></div>
            <div class="col-md-3"><label class="form-label small fw-bold" for="bDbd">del</label><input type="date" class="form-control" id="bDbd" name="decreto_bando_data" value="<?php echo $h($b['decreto_bando_data']); ?>"></div>
            <div class="col-md-3"><label class="form-label small fw-bold" for="bDc">Decreto della commissione / approvazione atti</label><input class="form-control" id="bDc" name="decreto_commissione" value="<?php echo $h($b['decreto_commissione']); ?>" maxlength="100" placeholder="es. 150/2026"></div>
            <div class="col-md-3"><label class="form-label small fw-bold" for="bDcd">del</label><input type="date" class="form-control" id="bDcd" name="decreto_commissione_data" value="<?php echo $h($b['decreto_commissione_data']); ?>"></div>
            <div class="col-12"><hr class="my-2"><h6 class="fw-bold mb-1">Direttore del Dipartimento</h6><p class="small text-secondary mb-1">Firma per ultimo, in PAdES. Sceglilo dall'anagrafe (nome ed email si compilano da soli) o scrivilo a mano.</p></div>
            <div class="col-md-12"><?php echo html_ricerca_personale($conn, 'Direttore'); ?></div>
            <input type="hidden" name="direttore_persona_id" id="bDirPid" value="<?php echo $h($b['direttore_persona_id']); ?>">
            <div class="col-md-4"><label class="form-label small fw-bold" for="bDirN">Nome e cognome</label><input class="form-control form-control-sm" id="bDirN" name="direttore_nome" value="<?php echo $h($b['direttore_nome']); ?>" maxlength="200"></div>
            <div class="col-md-4"><label class="form-label small fw-bold" for="bDirE">Email</label><input type="email" class="form-control form-control-sm" id="bDirE" name="direttore_email" value="<?php echo $h($b['direttore_email']); ?>" maxlength="150"></div>
            <div class="col-md-4"><label class="form-label small fw-bold" for="bDirC">Codice fiscale (facoltativo)</label><input class="form-control form-control-sm text-uppercase" id="bDirC" name="direttore_cf" value="<?php echo $h($b['direttore_cf']); ?>" maxlength="16"><div class="form-text">Se indicato, la firma deve essere del suo certificato.</div></div>
            <div class="col-12"><hr class="my-2"></div>
            <div class="col-md-6"><label class="form-label small fw-bold" for="bOp">Operatore che riceve le lettere firmate e le protocolla</label>
                <select class="form-select form-select-sm" id="bOp" name="operatore_id"><option value="0">Chi ha il compito «Bandi» nell'Ufficio didattico</option>
                    <?php foreach ($operatori_b as $o): ?><option value="<?php echo (int)$o['id']; ?>"<?php echo (int)$b['operatore_id'] === (int)$o['id'] ? ' selected' : ''; ?>><?php echo $h(etichetta_operatore($o)); ?></option><?php endforeach; ?></select></div>
            <div class="col-md-6"><label class="form-label small fw-bold" for="bIter">Iter delle lettere di questo bando</label>
                <select class="form-select form-select-sm" id="bIter" name="iter"><?php foreach (\App\Tutorato\Costanti::ITER as $k_it => $v_it): ?><option value="<?php echo $h($k_it); ?>"<?php echo (\App\Tutorato\Costanti::iterValido($b['iter'] ?? '')) === $k_it ? ' selected' : ''; ?>><?php echo $h($v_it[0]); ?></option><?php endforeach; ?></select>
                <div class="form-text">«Iter per Uniticket»: il vincitore prende servizio su Uniticket e tu lo verifichi prima di mandargli la lettera; a firme finite scarichi lettera e modello SCAFIS da allegare lì. Dopo la firma il percorso è lo stesso dell'iter nel portale (registro, fine attività, UNILAV e pagamento). Le nuove lettere del bando lo ereditano (finché sono in bozza lo puoi cambiare per la singola lettera).</div></div>
            <div class="col-md-3"><label class="form-label small fw-bold" for="bLuogo">Luogo della lettera</label><input class="form-control form-control-sm" id="bLuogo" name="luogo" value="<?php echo $h($b['luogo']); ?>" maxlength="100"></div>
        </div>
        <div class="mt-3 d-flex gap-2"><button type="submit" name="salva_bando" value="1" class="btn btn-primary fw-bold"><i class="fa fa-save me-1" aria-hidden="true"></i>Salva</button>
            <a href="<?php echo $bando_sel ? "$base&amp;bando=" . (int)$bando_sel['id'] : $base; ?>" class="btn btn-outline-secondary">Annulla</a></div>
    </div></form>
    <script nonce="<?php echo csp_nonce(); ?>">
    document.getElementById('formBando').addEventListener('persona-scelta', function (e) {
        var p = e.detail;
        document.getElementById('bDirPid').value = p.id; document.getElementById('bDirN').value = p.nome; document.getElementById('bDirE').value = p.email || '';
    });
    ['bDirN', 'bDirE'].forEach(function (k) { document.getElementById(k).addEventListener('input', function () { document.getElementById('bDirPid').value = ''; }); });
    </script>

<?php elseif (!empty($_GET['nuovo_incarico']) || ($inc_sel && $inc_sel['stato'] === 'bozza')):
    // Form della lettera (nuova o in bozza); dopo un errore si ripropongono i dati scritti
    $i = $inc_sel ?: ['id' => 0, 'bando_id' => (int)($_GET['bando'] ?? 0), 'genere' => 'M', 'cognome' => '', 'nome' => '', 'luogo_nascita' => '', 'data_nascita' => '', 'comune_residenza' => '', 'indirizzo' => '', 'civico' => '',
                      'codice_fiscale' => '', 'email' => '', 'telefono' => '', 'attivita' => '', 'ore' => '', 'periodo' => '', 'compenso' => '', 'docente_persona_id' => '', 'docente_nome' => '', 'docente_cognome' => '', 'docente_email' => '', 'docente_cf' => '', 'data_lettera' => date('Y-m-d'),
                      'docente_titolo' => 'Prof.', 'insegnamento_docente' => '', 'corso_laurea' => '', 'data_inizio' => '', 'data_fine' => ''];
    $post_righe = null;
    if (!empty($_SESSION['incarico_post'])) {
        $post_righe = is_array($_SESSION['incarico_post']['righe'] ?? null) ? array_values(array_filter($_SESSION['incarico_post']['righe'], 'is_array')) : null;
        foreach ($_SESSION['incarico_post'] as $k => $v) if (array_key_exists($k, $i) && $k !== 'id') $i[$k] = $v; unset($_SESSION['incarico_post']);
    }
    // Le righe del modulo: quanto era stato scritto prima di un errore, altrimenti quelle salvate nella bozza, altrimenti una riga vuota
    $righe_form = $post_righe ?: ($inc_sel ? \App\Tutorato\ServizioIncarichi::righeDellaLettera($inc_sel) : []);
    if (!$righe_form) $righe_form = [[]];
    $b = bando_tutorato($conn, (int)$i['bando_id']);
    if (!$b): ?><div class="alert alert-warning">Scegli prima il bando.</div><?php else: ?>
    <nav class="small mb-2"><a href="<?php echo $base; ?>&amp;bando=<?php echo (int)$b['id']; ?>" class="text-decoration-none"><i class="fa fa-arrow-left me-1" aria-hidden="true"></i><?php echo $h($b['titolo']); ?></a></nav>
    <form method="POST" class="card border-0 shadow-sm" id="formInc"><div class="card-body">
        <?php csrf_field(); ?><input type="hidden" name="incarico_id" value="<?php echo (int)$i['id']; ?>"><input type="hidden" name="bando_id" value="<?php echo (int)$b['id']; ?>">
        <h5 class="fw-bold mb-1"><?php echo $i['id'] ? 'Lettera di incarico (bozza)' : 'Nuova lettera di incarico'; ?></h5>
        <p class="small text-secondary">Bando: <strong><?php echo $h($b['titolo']); ?></strong> · D.D. n. <?php echo $h(decreto_testo($b['decreto_bando'], $b['decreto_bando_data'])); ?><?php echo $b['decreto_commissione'] !== '' ? ' · atti approvati con D.D. n. ' . $h(decreto_testo($b['decreto_commissione'], $b['decreto_commissione_data'])) : ''; ?> · Direttore: <?php echo $h($b['direttore_nome']); ?></p>
        <h6 class="fw-bold mt-2">Vincitore</h6>
        <div class="row g-2">
            <div class="col-md-2"><label class="form-label small fw-bold" for="iGen">Titolo</label><select class="form-select" id="iGen" name="genere"><option value="M"<?php echo $i['genere'] !== 'F' ? ' selected' : ''; ?>>Dott.</option><option value="F"<?php echo $i['genere'] === 'F' ? ' selected' : ''; ?>>Dott.ssa</option></select></div>
            <div class="col-md-3"><label class="form-label small fw-bold" for="iCog">Cognome <span class="text-danger">*</span></label><input class="form-control" id="iCog" name="cognome" value="<?php echo $h($i['cognome']); ?>" required maxlength="100"></div>
            <div class="col-md-3"><label class="form-label small fw-bold" for="iNom">Nome <span class="text-danger">*</span></label><input class="form-control" id="iNom" name="nome" value="<?php echo $h($i['nome']); ?>" required maxlength="100"></div>
            <div class="col-md-4"><label class="form-label small fw-bold" for="iCf">Codice fiscale <span class="text-danger">*</span></label><input class="form-control text-uppercase font-monospace" id="iCf" name="codice_fiscale" value="<?php echo $h($i['codice_fiscale']); ?>" required maxlength="16" pattern="[A-Za-z0-9]{16}"><div class="form-text">Lo studente potrà confermare solo entrando con lo SPID/CIE di questo codice fiscale.</div></div>
            <div class="col-md-4"><label class="form-label small fw-bold" for="iLn">Luogo di nascita</label><input class="form-control" id="iLn" name="luogo_nascita" value="<?php echo $h($i['luogo_nascita']); ?>" maxlength="150"></div>
            <div class="col-md-3"><label class="form-label small fw-bold" for="iDn">Data di nascita</label><input type="date" class="form-control" id="iDn" name="data_nascita" value="<?php echo $h($i['data_nascita']); ?>"></div>
            <div class="col-md-5"><label class="form-label small fw-bold" for="iEm">Email <span class="text-danger">*</span></label><input type="email" class="form-control" id="iEm" name="email" value="<?php echo $h($i['email']); ?>" required maxlength="255"></div>
            <div class="col-md-4"><label class="form-label small fw-bold" for="iCr">Comune di residenza</label><input class="form-control" id="iCr" name="comune_residenza" value="<?php echo $h($i['comune_residenza']); ?>" maxlength="150"></div>
            <div class="col-md-5"><label class="form-label small fw-bold" for="iInd">Indirizzo</label><input class="form-control" id="iInd" name="indirizzo" value="<?php echo $h($i['indirizzo']); ?>" maxlength="255" placeholder="es. Via Roma"></div>
            <div class="col-md-1"><label class="form-label small fw-bold" for="iCiv">N°</label><input class="form-control" id="iCiv" name="civico" value="<?php echo $h($i['civico']); ?>" maxlength="20"></div>
            <div class="col-md-2"><label class="form-label small fw-bold" for="iTel">Telefono</label><input class="form-control" id="iTel" name="telefono" value="<?php echo $h($i['telefono']); ?>" maxlength="40"></div>
        </div>
        <h6 class="fw-bold mt-3">Insegnamenti <span class="small fw-normal text-secondary">(una riga per insegnamento, con il suo docente titolare: firma la presa visione in PAdES)</span></h6>
        <?php
        // Il pannello di ricerca nell'anagrafe si genera una volta sola: ogni riga ne riceve una copia con gli id suoi (le etichette puntano ai campi giusti)
        $box_base = html_ricerca_personale($conn, 'Responsabile');
        $box_id = preg_match('/id="(rp_[0-9a-f]+)g"/', $box_base, $m_box) ? $m_box[1] : '';
        $box_riga = fn(string $n): string => $box_id !== '' ? str_replace($box_id, 'rp_t' . $n . '_', $box_base) : $box_base;
        $riga_html = function (string $n, array $r) use ($h, $box_riga): string {
            $v = fn(string $k): string => $h($r[$k] ?? '');
            $ore_r = (string)($r['ore'] ?? '');
            if (str_contains($ore_r, '.')) $ore_r = rtrim(rtrim($ore_r, '0'), '.');
            $comp_r = (string)($r['compenso'] ?? '');
            if ($comp_r !== '' && is_numeric($comp_r)) $comp_r = number_format((float)$comp_r, 2, ',', '.');
            $titolo_r = ($r['docente_titolo'] ?? '') ?: 'Prof.';
            $p = "righe[$n]";
            ob_start(); ?>
        <div class="border rounded p-2 mb-3 t-riga" data-n="<?php echo $h($n); ?>">
            <div class="d-flex align-items-center mb-2 t-riga-testa d-none"><span class="fw-bold small">Insegnamento <span class="t-riga-n"></span></span>
                <button type="button" class="btn btn-sm btn-outline-danger ms-auto" data-on-click="tutTogliRiga" data-args='["@this"]'><i class="fa fa-trash me-1" aria-hidden="true"></i>Togli</button></div>
            <input type="hidden" name="<?php echo $p; ?>[insegnamento_id]" value="<?php echo $v('insegnamento_id'); ?>"><input type="hidden" name="<?php echo $p; ?>[insegnamento_codice]" value="<?php echo $v('insegnamento_codice'); ?>"><input type="hidden" name="<?php echo $p; ?>[ambito]" value="<?php echo $v('ambito'); ?>">
            <div class="row g-2">
                <div class="col-md-6"><label class="form-label small fw-bold" for="t<?php echo $h($n); ?>ins">Insegnamento di cui il docente è titolare</label><input class="form-control form-control-sm" id="t<?php echo $h($n); ?>ins" name="<?php echo $p; ?>[insegnamento]" value="<?php echo $v('insegnamento'); ?>" maxlength="255" placeholder="es. Chimica generale"></div>
                <div class="col-md-6"><label class="form-label small fw-bold" for="t<?php echo $h($n); ?>cdl">Corso di laurea</label><input class="form-control form-control-sm" id="t<?php echo $h($n); ?>cdl" name="<?php echo $p; ?>[corso_laurea]" value="<?php echo $v('corso_laurea'); ?>" maxlength="255" placeholder="es. Scienze Biologiche"><div class="form-text">Per la dichiarazione di fine attività, che si compila da sola.</div></div>
                <div class="col-md-6"><label class="form-label small fw-bold" for="t<?php echo $h($n); ?>att">Attività da svolgere <span class="text-danger">*</span></label><textarea class="form-control" id="t<?php echo $h($n); ?>att" name="<?php echo $p; ?>[attivita]" rows="3" required maxlength="3000" placeholder="es. Tutorato di Chimica generale per gli studenti del primo anno del CdL in Biologia"><?php echo $v('attivita'); ?></textarea></div>
                <div class="col-md-2"><label class="form-label small fw-bold" for="t<?php echo $h($n); ?>ore">N. ore <span class="text-danger">*</span></label><input class="form-control" id="t<?php echo $h($n); ?>ore" name="<?php echo $p; ?>[ore]" value="<?php echo $h($ore_r); ?>" required inputmode="decimal"></div>
                <div class="col-md-4"><label class="form-label small fw-bold" for="t<?php echo $h($n); ?>per">Periodo <span class="text-danger">*</span></label><input class="form-control" id="t<?php echo $h($n); ?>per" name="<?php echo $p; ?>[periodo]" value="<?php echo $v('periodo'); ?>" required maxlength="255" placeholder="es. dal 01/11/2026 al 28/02/2027"></div>
                <div class="col-md-3"><label class="form-label small fw-bold" for="t<?php echo $h($n); ?>comp">Compenso (€, al netto degli oneri dell'Ente) <span class="text-danger">*</span></label><input class="form-control" id="t<?php echo $h($n); ?>comp" name="<?php echo $p; ?>[compenso]" value="<?php echo $h($comp_r); ?>" required inputmode="decimal" placeholder="es. 1.200,00"></div>
                <div class="col-md-3"><label class="form-label small fw-bold" for="t<?php echo $h($n); ?>di">Inizio delle attività</label><input type="date" class="form-control" id="t<?php echo $h($n); ?>di" name="<?php echo $p; ?>[data_inizio]" value="<?php echo $v('data_inizio'); ?>"></div>
                <div class="col-md-3"><label class="form-label small fw-bold" for="t<?php echo $h($n); ?>df">Fine delle attività</label><input type="date" class="form-control" id="t<?php echo $h($n); ?>df" name="<?php echo $p; ?>[data_fine]" value="<?php echo $v('data_fine'); ?>"><div class="form-text">Serve per il registro e per i promemoria al tutor verso la fine.</div></div>
            </div>
            <div class="fw-bold small mt-3 mb-1">Docente titolare <span class="fw-normal text-secondary">(firma la presa visione in PAdES)</span></div>
            <?php echo $box_riga($n); ?>
            <input type="hidden" class="d-pid" name="<?php echo $p; ?>[docente_persona_id]" value="<?php echo $v('docente_persona_id'); ?>">
            <div class="small mb-1 d-anag"<?php echo ($r['docente_persona_id'] ?? '') !== '' ? '' : ' hidden'; ?>><span class="badge bg-success"><i class="fa fa-address-book me-1" aria-hidden="true"></i>dall'anagrafe</span></div>
            <div class="row g-2">
                <div class="col-md-2"><label class="form-label small fw-bold" for="t<?php echo $h($n); ?>dt">Titolo</label><select class="form-select form-select-sm" id="t<?php echo $h($n); ?>dt" name="<?php echo $p; ?>[docente_titolo]"><?php foreach (\App\Tutorato\Costanti::TITOLI_DOCENTE as $t): ?><option<?php echo $titolo_r === $t ? ' selected' : ''; ?>><?php echo $t; ?></option><?php endforeach; ?></select></div>
                <div class="col-md-3"><label class="form-label small fw-bold" for="t<?php echo $h($n); ?>dn">Nome</label><input class="form-control form-control-sm i-doc d-nom" id="t<?php echo $h($n); ?>dn" name="<?php echo $p; ?>[docente_nome]" value="<?php echo $v('docente_nome'); ?>" maxlength="100"></div>
                <div class="col-md-3"><label class="form-label small fw-bold" for="t<?php echo $h($n); ?>dc">Cognome</label><input class="form-control form-control-sm i-doc d-cog" id="t<?php echo $h($n); ?>dc" name="<?php echo $p; ?>[docente_cognome]" value="<?php echo $v('docente_cognome'); ?>" maxlength="100"></div>
                <div class="col-md-4"><label class="form-label small fw-bold" for="t<?php echo $h($n); ?>de">Email</label><input type="email" class="form-control form-control-sm i-doc d-ema" id="t<?php echo $h($n); ?>de" name="<?php echo $p; ?>[docente_email]" value="<?php echo $v('docente_email'); ?>" maxlength="150"></div>
                <div class="col-md-4"><label class="form-label small fw-bold" for="t<?php echo $h($n); ?>dcf">Codice fiscale</label><input class="form-control form-control-sm text-uppercase i-doc" id="t<?php echo $h($n); ?>dcf" name="<?php echo $p; ?>[docente_cf]" value="<?php echo $v('docente_cf'); ?>" maxlength="16"><div class="form-text">Se non è nell'anagrafe: serve per riconoscerlo all'accesso e nella firma.</div></div>
            </div>
        </div>
            <?php return (string)ob_get_clean();
        };
        ?>
        <div id="tRighe" data-prossimo="<?php echo count($righe_form); ?>">
            <?php foreach ($righe_form as $n_r => $r_f) echo $riga_html((string)$n_r, (array)$r_f); ?>
        </div>
        <template id="tRigaModello"><?php echo $riga_html('__N__', []); ?></template>
        <p class="mb-2"><button type="button" class="btn btn-sm btn-outline-primary fw-bold" data-on-click="tutAggiungiRiga"><i class="fa fa-plus me-1" aria-hidden="true"></i>Aggiungi un insegnamento</button>
            <span class="small text-secondary ms-2">Con più insegnamenti la lettera ha una riga per ognuno e il totale; i docenti firmano uno dopo l'altro.</span></p>
        <div class="row g-2">
            <div class="col-md-3"><label class="form-label small fw-bold" for="iDl">Data della lettera</label><input type="date" class="form-control" id="iDl" name="data_lettera" value="<?php echo $h($i['data_lettera']); ?>"></div>
        </div>
        <div class="mt-3 d-flex gap-2"><button type="submit" name="salva_incarico" value="1" class="btn btn-primary fw-bold"><i class="fa fa-save me-1" aria-hidden="true"></i>Salva</button>
            <a href="<?php echo $base; ?>&amp;bando=<?php echo (int)$b['id']; ?>" class="btn btn-outline-secondary">Annulla</a></div>
    </div></form>
    <script nonce="<?php echo csp_nonce(); ?>">
    (function () {
        var form = document.getElementById('formInc'), cont = document.getElementById('tRighe'), modello = document.getElementById('tRigaModello');
        // Numero e «Togli» delle righe: l'intestazione di ogni riga si vede solo quando le righe sono più di una
        function aggiorna() {
            var righe = cont.querySelectorAll('.t-riga');
            righe.forEach(function (r, k) {
                r.querySelector('.t-riga-n').textContent = k + 1;
                r.querySelector('.t-riga-testa').classList.toggle('d-none', righe.length < 2);
            });
        }
        window.tutAggiungiRiga = function () {
            var n = parseInt(cont.dataset.prossimo, 10) || 0, nuova = document.createElement('div');
            cont.dataset.prossimo = n + 1;
            nuova.innerHTML = modello.innerHTML.split('__N__').join(n);
            var riga = nuova.firstElementChild;
            cont.appendChild(riga);
            if (window.attivaRicerchePersonali) window.attivaRicerchePersonali();
            aggiorna();
            var primo = riga.querySelector('input:not([type=hidden])'); if (primo) primo.focus();
        };
        window.tutTogliRiga = function (el) {
            var riga = el.closest('.t-riga');
            if (riga && cont.querySelectorAll('.t-riga').length > 1) { riga.remove(); aggiorna(); }
        };
        // La persona scelta nell'anagrafe riempie il docente della SUA riga
        form.addEventListener('persona-scelta', function (e) {
            var r = e.target.closest ? e.target.closest('.t-riga') : null; if (!r) return;
            var p = e.detail;
            r.querySelector('.d-pid').value = p.id; r.querySelector('.d-anag').hidden = false;
            r.querySelector('.d-cog').value = p.cognome || ''; r.querySelector('.d-nom').value = (p.nome || '').replace(new RegExp('\\s*' + (p.cognome || '') + '$', 'i'), '').trim();
            r.querySelector('.d-ema').value = p.email || '';
        });
        // Scritto a mano: non è più la persona dell'anagrafe
        form.addEventListener('input', function (e) {
            if (!e.target.classList || !e.target.classList.contains('i-doc')) return;
            var r = e.target.closest('.t-riga'); if (!r) return;
            r.querySelector('.d-pid').value = ''; r.querySelector('.d-anag').hidden = true;
        });
        aggiorna();
    })();
    </script>
    <?php endif; ?>
    <?php if ($inc_sel): $iter_sel = \App\Tutorato\Costanti::iterValido($inc_sel['iter'] ?? ''); $presa_ok = !empty($inc_sel['presa_servizio_il']); ?>
        <div class="card border-0 shadow-sm mt-3" style="border-left:4px solid <?php echo $iter_sel === 'uniticket' ? '#b45309' : '#0f766e'; ?> !important;"><div class="card-body">
            <div class="d-flex flex-wrap gap-2 align-items-center">
                <h6 class="fw-bold mb-0"><i class="fa fa-route me-1" aria-hidden="true"></i>Iter: <?php echo $h(\App\Tutorato\Costanti::ITER[$iter_sel][0]); ?></h6>
                <form method="POST" class="d-flex gap-1 align-items-center m-0 ms-auto"><?php csrf_field(); ?><input type="hidden" name="incarico_id" value="<?php echo (int)$inc_sel['id']; ?>">
                    <select class="form-select form-select-sm" name="iter" aria-label="Iter di questa lettera"><?php foreach (\App\Tutorato\Costanti::ITER as $k_it => $v_it): ?><option value="<?php echo $h($k_it); ?>"<?php echo $iter_sel === $k_it ? ' selected' : ''; ?>><?php echo $h($v_it[0]); ?></option><?php endforeach; ?></select>
                    <button class="btn btn-sm btn-outline-secondary" name="cambia_iter" value="1">Cambia</button></form>
            </div>
            <?php if ($iter_sel === 'uniticket'): ?>
                <div class="small mt-2"><?php if ($presa_ok): ?><i class="fa fa-circle-check text-success me-1" aria-hidden="true"></i>Presa di servizio su Uniticket <strong>verificata</strong> il <?php echo date('d/m/Y H:i', strtotime($inc_sel['presa_servizio_il'])); ?><?php echo $inc_sel['presa_servizio_da'] !== '' ? ' da ' . $h($inc_sel['presa_servizio_da']) : ''; ?>.
                    <?php else: ?><i class="fa fa-hourglass-half text-warning me-1" aria-hidden="true"></i>Prima di inviare la lettera controlla su Uniticket che il vincitore abbia <strong>preso servizio</strong>.
                        <form method="POST" class="d-inline m-0 ms-2"><?php csrf_field(); ?><input type="hidden" name="incarico_id" value="<?php echo (int)$inc_sel['id']; ?>"><button class="btn btn-sm btn-warning fw-bold" name="presa_servizio" value="1"><i class="fa fa-check me-1" aria-hidden="true"></i>Presa di servizio verificata</button></form><?php endif; ?></div>
            <?php endif; ?>
        </div></div>
        <div class="card border-0 shadow-sm mt-3"><div class="card-body d-flex flex-wrap gap-2 align-items-center">
            <?php echo pn_menu_riga([
                pn_voce_link($base . '&incarico=' . (int)$inc_sel['id'] . '&file=anteprima', 'Anteprima del PDF', 'fa-file-pdf', false, 'target="_blank" rel="noopener"'),
                pn_voce_link($base . '&incarico=' . (int)$inc_sel['id'] . '&file=word', 'Word precompilato', 'fa-file-word'),
            ]); ?>
            <form method="POST" class="m-0 ms-auto"><?php csrf_field(); ?><input type="hidden" name="incarico_id" value="<?php echo (int)$inc_sel['id']; ?>">
                <button type="submit" name="invia_studente" value="1" class="btn btn-success fw-bold"<?php echo $iter_sel === 'uniticket' && !$presa_ok ? ' disabled title="Prima verifica la presa di servizio su Uniticket"' : ''; ?> data-confirm="Inviare la lettera a <?php echo $h($inc_sel['email']); ?>? Dopo l'invio i dati non si modificano più."><i class="fa fa-paper-plane me-1" aria-hidden="true"></i><?php echo $iter_sel === 'uniticket' ? 'Invia email allo studente per compilare e accettare' : 'Invia email allo studente per la conferma'; ?></button></form>
        </div></div>
    <?php endif; ?>

<?php elseif ($inc_sel):
    $i = $inc_sel;
    $firma_s = json_decode((string)$i['studente_firma_json'], true) ?: null;
    $eventi = \App\Core\App::per($conn)->get(\App\Tutorato\ServizioIncarichi::class)->eventi((int)$i['id']);
    $d = dati_lettera_incarico($i);
?>
    <nav class="small mb-2"><a href="<?php echo $base; ?>&amp;bando=<?php echo (int)$i['bando_id']; ?>" class="text-decoration-none"><i class="fa fa-arrow-left me-1" aria-hidden="true"></i><?php echo $h($i['bando_titolo']); ?></a></nav>
    <div class="card border-0 shadow-sm mb-3"><div class="card-body">
        <div class="d-flex flex-wrap gap-2 align-items-start mb-2">
            <div class="flex-grow-1"><h5 class="fw-bold mb-0"><?php echo $h($d['TITOLO'] . ' ' . $d['NOMINATIVO']); ?></h5><div class="small text-secondary font-monospace"><?php echo $h($i['codice']); ?> · <?php echo $h($i['codice_fiscale']); ?> · <?php echo $h($i['email']); ?></div></div>
            <?php if ((string)$i['iter'] === 'uniticket'): ?><span class="badge text-bg-warning align-self-center" title="Il vincitore prende servizio su Uniticket; lettera e modello SCAFIS vanno allegati lì"><i class="fa fa-route me-1" aria-hidden="true"></i>Iter per Uniticket</span><?php endif; ?>
            <?php echo badge_stato_incarico(\App\Tutorato\Vista\StatiIncarico::chiave($i)); ?><?php echo !empty($i['anonimizzata']) ? ' <span class="badge bg-secondary" title="Dati personali, PDF e registro cancellati per la conservazione dei dati">dati cancellati</span>' : ''; ?>
        </div>
        <?php if ($i['stato'] !== 'annullata') echo $passi_html($i); ?>
        <?php if ($i['nota_studente'] && $i['stato'] === 'inviata'): ?><div class="alert alert-warning small mt-2 mb-0"><strong>Segnalazione dello studente:</strong> <?php echo nl2br($h($i['nota_studente'])); ?> — annulla la lettera e crea una copia corretta.</div><?php endif; ?>
    </div></div>
    <div class="row g-3">
        <div class="col-lg-7">
            <div class="card border-0 shadow-sm mb-3"><div class="card-body">
                <h6 class="fw-bold">Dati della lettera</h6>
                <dl class="row small mb-0">
                    <dt class="col-sm-4">Nascita e residenza</dt><dd class="col-sm-8"><?php echo $h($d['NATO'] . ' a ' . $d['LUOGO_NASCITA'] . ' il ' . $d['DATA_NASCITA'] . ' – residente a ' . $d['COMUNE_RESIDENZA'] . ', ' . $d['INDIRIZZO']); ?></dd>
                    <dt class="col-sm-4">Attività</dt><dd class="col-sm-8"><?php echo nl2br($h($d['ATTIVITA'])); ?></dd>
                    <dt class="col-sm-4">Ore · periodo · compenso</dt><dd class="col-sm-8"><?php echo $h($d['ORE'] . ' ore · ' . $d['PERIODO'] . ' · ' . $d['COMPENSO']); ?></dd>
                    <dt class="col-sm-4">Decreti</dt><dd class="col-sm-8">Bando D.D. n. <?php echo $h($d['DECRETO_BANDO']); ?> · atti D.D. n. <?php echo $h($d['DECRETO_COMMISSIONE']); ?></dd>
                    <?php $ins_s = (array)($i['insegnamenti'] ?? []); $doc_s = (array)($i['docenti'] ?? []);
                    if (count($ins_s) > 1): $doc_per_id = []; foreach ($doc_s as $dc_s) $doc_per_id[(string)$dc_s['id']] = $dc_s; ?>
                        <dt class="col-sm-4">Insegnamenti</dt><dd class="col-sm-8"><?php foreach ($ins_s as $k_s => $r_s): $dc_r = $doc_per_id[(string)$r_s['docente_id']] ?? []; ?>
                            <div><?php echo ($k_s + 1) . '. ' . $h(trim($r_s['insegnamento'] . ($r_s['corso_laurea'] !== '' ? ' (' . $r_s['corso_laurea'] . ')' : '')) ?: 'Insegnamento non indicato'); ?> – <?php echo $h(trim(($dc_r['titolo'] ?? '') . ' ' . ($dc_r['nome'] ?? '') . ' ' . ($dc_r['cognome'] ?? ''))); ?> · <?php echo $h(\App\Tutorato\DatiLettera::oreTesto($r_s['ore'])); ?> ore<?php echo $r_s['periodo'] !== '' ? ' · ' . $h($r_s['periodo']) : ''; ?></div>
                        <?php endforeach; ?></dd>
                    <?php endif; ?>
                    <?php // Docenti con il loro stato di firma: «firmato il …» (tutorato_docenti.firmata_il), «tocca a lui/lei» (il primo che non ha firmato), «dopo»
                    $in_firma_docenti = $i['stato'] === 'confermata'; $tocca_trovato = false; ?>
                    <dt class="col-sm-4"><?php echo count($doc_s) > 1 ? 'Docenti responsabili' : "Responsabile dell'attività"; ?></dt><dd class="col-sm-8">
                    <?php if (!$doc_s): ?><?php echo $h($d['FIRMA_DOCENTE']); ?> · <?php echo $h($i['docente_email']); ?><?php echo $i['docente_persona_id'] ? ' <span class="badge bg-light text-dark border">anagrafe</span>' : ''; ?>
                    <?php else: foreach ($doc_s as $k_d => $dc_s):
                        $firmato_il = (string)($dc_s['firmata_il'] ?? '');
                        $stato_d = $firmato_il !== '' ? 'firmato il ' . date('d/m/Y H:i', strtotime($firmato_il)) : ($in_firma_docenti && !$tocca_trovato ? 'tocca a lui/lei' : (in_array($i['stato'], ['bozza', 'inviata', 'confermata'], true) ? 'dopo' : ''));
                        if ($firmato_il === '' && $in_firma_docenti && !$tocca_trovato) $tocca_trovato = true; ?>
                        <div><?php echo $h(trim(($dc_s['titolo'] ?? '') . ' ' . $dc_s['nome'] . ' ' . $dc_s['cognome'])); ?> · <?php echo $h($dc_s['email']); ?><?php echo (string)$dc_s['persona_id'] !== '' ? ' <span class="badge bg-light text-dark border">anagrafe</span>' : ''; ?>
                            <?php if ($stato_d !== '' && (count($doc_s) > 1 || $firmato_il !== '' || $in_firma_docenti)): ?><span class="badge <?php echo $firmato_il !== '' ? 'bg-success' : ($stato_d === 'dopo' ? 'bg-secondary' : 'bg-warning text-dark'); ?>"><?php echo $h($stato_d); ?></span><?php endif; ?></div>
                    <?php endforeach; endif; ?></dd>
                    <dt class="col-sm-4">Direttore</dt><dd class="col-sm-8"><?php echo $h($d['FIRMA_DIRETTORE']); ?> · <?php echo $h($i['direttore_email']); ?></dd>
                    <?php if ($firma_s): ?><dt class="col-sm-4">Accettazione</dt><dd class="col-sm-8">con <?php echo $h(METODI_ACCESSO[$firma_s['metodo']] ?? $firma_s['metodo']); ?><?php echo $firma_s['livello'] ? ' livello ' . (int)$firma_s['livello'] : ''; ?> il <?php echo date('d/m/Y H:i', strtotime($firma_s['confermata_il'])); ?><?php echo $firma_s['spid_code'] ? ' · spidCode ' . $h($firma_s['spid_code']) : ''; ?></dd><?php endif; ?>
                    <?php if ($i['protocollo'] !== ''): ?><dt class="col-sm-4">Protocollo</dt><dd class="col-sm-8"><?php echo $h($i['protocollo'] . ' del ' . date('d/m/Y', strtotime($i['protocollo_data'])) . ((string)($i['repertorio'] ?? '') !== '' ? ' · repertorio ' . $i['repertorio'] : '')); ?></dd><?php endif; ?>
                </dl>
                <div class="d-flex flex-wrap gap-2 mt-3 align-items-center">
                    <?php $url_inc_i = $base . '&incarico=' . (int)$i['id']; ?>
                    <?php if ($i['file_pdf']): ?>
                        <a class="btn btn-sm btn-primary fw-bold" href="<?php echo $h($url_inc_i); ?>&amp;file=pdf&amp;scarica=1"><i class="fa fa-download me-1" aria-hidden="true"></i><?php echo in_array($i['stato'], ['firmata', 'protocollata'], true) ? 'Scarica il PDF con tutte le firme' : 'Scarica il PDF attuale'; ?></a>
                    <?php endif; ?>
                    <?php if ($i['stato'] === 'protocollata' && empty($i['anonimizzata'])): ?>
                        <?php if (\App\Tutorato\PacchettoTicket::disponibile()): ?>
                            <a class="btn btn-sm btn-outline-primary fw-bold" data-risponde-file href="<?php echo $h($url_inc_i); ?>&amp;file=ticket" title="Un .zip con la lettera repertoriata e la dichiarazione individuale firmata"><i class="fa fa-file-zipper me-1" aria-hidden="true"></i>Per il ticket</a>
                        <?php else: // senza l'estensione zip: i due file uno alla volta ?>
                            <a class="btn btn-sm btn-outline-primary" href="<?php echo $h($url_inc_i); ?>&amp;file=<?php echo !empty($i['file_segnato']) ? 'segnata' : 'pdf'; ?>&amp;scarica=1">Per il ticket: lettera</a>
                            <?php if (!empty($i['scafis_pdf'])): ?><a class="btn btn-sm btn-outline-primary" data-risponde-file href="../documento_tutorato.php?i=<?php echo (int)$i['id']; ?>&amp;f=scafis&amp;scarica=1">Per il ticket: dichiarazione</a><?php endif; ?>
                        <?php endif; ?>
                    <?php endif; ?>
                    <?php echo pn_menu_riga([
                        $i['file_pdf'] ? pn_voce_link($url_inc_i . '&file=pdf','Apri il PDF', 'fa-up-right-from-square', false, 'target="_blank" rel="noopener"') : pn_voce_link($url_inc_i . '&file=anteprima', 'Anteprima del PDF', 'fa-file-pdf', false, 'target="_blank" rel="noopener"'),
                        $i['file_pdf'] && !empty($i['file_segnato']) ? pn_voce_link($url_inc_i . '&file=segnata&scarica=1', 'Scarica la copia con la segnatura', 'fa-stamp', false, 'title="Copia della lettera firmata con numero e data di protocollo in alto a destra"') : '',
                        pn_voce_link($url_inc_i . '&file=word', 'Word precompilato', 'fa-file-word'),
                    ]); ?>
                </div>
            </div></div>
            <div class="card border-0 shadow-sm"><div class="card-body">
                <h6 class="fw-bold">Storico</h6>
                <?php foreach ($eventi as $e): ?>
                    <div class="small border-start border-3 ps-2 mb-2"><span class="text-secondary"><?php echo date('d/m/Y H:i', strtotime($e['creato_il'])); ?><?php echo $e['autore'] !== '' ? ' · ' . $h($e['autore']) : ''; ?><?php echo $e['ip'] !== '' ? ' · IP ' . $h($e['ip']) : ''; ?></span><div><?php echo nl2br($h($e['testo'])); ?></div></div>
                <?php endforeach; ?>
            </div></div>
        </div>
        <div class="col-lg-5">
            <?php if ($i['stato'] === 'inviata'): ?>
                <form method="POST" class="card border-0 shadow-sm mb-3"><div class="card-body"><?php csrf_field(); ?><input type="hidden" name="incarico_id" value="<?php echo (int)$i['id']; ?>">
                    <h6 class="fw-bold">In attesa della conferma dello studente</h6>
                    <p class="small text-secondary">Inviata il <?php echo date('d/m/Y H:i', strtotime($i['inviata_il'])); ?> a <?php echo $h($i['email']); ?>.</p>
                    <button type="submit" name="invia_studente" value="1" class="btn btn-sm btn-outline-primary"><i class="fa fa-rotate-right me-1" aria-hidden="true"></i>Invia di nuovo l'email</button>
                </div></form>
            <?php endif; ?>
            <?php $chiave_i = \App\Tutorato\Vista\StatiIncarico::chiave($i); ?>
            <?php if ($chiave_i === 'da_inviare' || $chiave_i === 'in_titulus'):
                $rif_t = \App\Tutorato\ProtocollaLetteraInTitulus::RIF; $nasc_t = ['incarico_id' => (string)(int)$i['id']];
                protocollo_stato_riquadro(\App\Core\App::per($conn)->get(\App\Tutorato\ProtocollaLetteraInTitulus::class)->stato((int)$i['id']), 'prot_incerto_chiudi', 'prot_respinto', '1', $nasc_t);
            endif; ?>
            <?php if ($chiave_i === 'da_inviare'): $con_iter_i = \App\Tutorato\AvvioIterLettera::regolaInIter(\App\Core\App::per($conn)->get(\App\Protocollo\ProtocolloRepository::class)); ?>
                <form method="POST" class="card border-0 shadow-sm mb-3 ui-bsx-4-ambra"><div class="card-body"><?php csrf_field(); ?><input type="hidden" name="incarico_id" value="<?php echo (int)$i['id']; ?>">
                    <h6 class="fw-bold"><i class="fa fa-paper-plane me-1" aria-hidden="true"></i>Da inviare al protocollo</h6>
                    <?php if ((string)($i['iter_respinto'] ?? '') !== ''): ?><div class="alert alert-danger small py-1"><strong>Respinta in Titulus:</strong> <?php echo $h($i['iter_respinto']); ?></div><?php endif; ?>
                    <?php if ((string)($i['iter_motivo'] ?? '') !== ''): ?><div class="alert alert-warning small py-1"><strong>Non è partita da sola:</strong> <?php echo $h($i['iter_motivo']); ?></div><?php endif; ?>
                    <?php if ($con_iter_i): ?>
                        <p class="small text-secondary">Il docente ha firmato. Il portale manda la lettera a Titulus, in partenza per il tutor: il Direttore la firma lì.</p>
                        <button type="submit" name="invia_iter" value="1" class="btn btn-sm btn-success fw-bold" data-conferma="Mandare la lettera a Titulus per la firma del Direttore?"><i class="fa fa-paper-plane me-1" aria-hidden="true"></i>Invia al protocollo</button>
                    <?php else: ?>
                        <p class="small text-secondary">La regola delle lettere non è più in azione «iter»: il Direttore la firma nel portale.</p>
                        <button type="submit" name="manda_direttore" value="1" class="btn btn-sm btn-primary fw-bold"><i class="fa fa-file-signature me-1" aria-hidden="true"></i>Manda al Direttore</button>
                    <?php endif; ?>
                </div></form>
            <?php elseif ($chiave_i === 'in_titulus'): $sit_i = \App\Core\App::per($conn)->get(\App\Protocollo\GiroIter::class)->situazione($rif_t, (int)$i['id']);
                protocollo_iter_riquadro($conn, $rif_t, (int)$i['id'], 'controlla_iter', '1', $nasc_t); ?>
                <div class="card border-0 shadow-sm mb-3 ui-bsx-4-verde"><div class="card-body">
                    <h6 class="fw-bold"><i class="fa fa-file-signature me-1" aria-hidden="true"></i>In firma in Titulus</h6>
                    <p class="small text-secondary">Il Direttore firma la lettera in Titulus. Quando c'è il numero il portale la registra, apre il registro al tutor e avvisa come dopo il protocollo.</p>
                    <?php if ($sit_i && $sit_i['numero'] !== ''): ?>
                        <form method="POST" enctype="multipart/form-data" class="mb-2"><?php csrf_field(); ?><input type="hidden" name="incarico_id" value="<?php echo (int)$i['id']; ?>">
                            <label class="small fw-bold" for="pdfTitulus">Documento protocollato (n. <?php echo $h($sit_i['numero']); ?>)</label>
                            <input type="file" id="pdfTitulus" name="pdf_titulus" class="form-control form-control-sm mb-2" accept=".pdf,application/pdf" required>
                            <button type="submit" name="carica_titulus" value="1" class="btn btn-sm btn-primary fw-bold"><i class="fa fa-upload me-1" aria-hidden="true"></i>Carica e conferma</button></form>
                    <?php endif; ?>
                    <details class="small"><summary class="fw-bold">Registra a mano il protocollo</summary>
                        <form method="POST" enctype="multipart/form-data" class="mt-2"><?php csrf_field(); ?><input type="hidden" name="incarico_id" value="<?php echo (int)$i['id']; ?>">
                            <div class="row g-2"><div class="col-7"><input class="form-control form-control-sm" name="protocollo" value="<?php echo $h($sit_i['numero'] ?? ''); ?>" placeholder="Numero di protocollo" aria-label="Numero di protocollo" required></div>
                                <div class="col-5"><input type="date" class="form-control form-control-sm" name="protocollo_data" value="<?php echo date('Y-m-d'); ?>" aria-label="Data del protocollo"></div></div>
                            <label class="small mt-2" for="pdfTitulusMano">PDF firmato dal Direttore in Titulus</label>
                            <input type="file" id="pdfTitulusMano" name="pdf_titulus" class="form-control form-control-sm" accept=".pdf,application/pdf" required>
                            <label class="form-check mt-2"><input class="form-check-input" type="checkbox" name="invia_copia" value="1" checked> invia allo studente la lettera firmata</label>
                            <button type="submit" name="protocolla" value="1" class="btn btn-sm btn-success fw-bold mt-1">Registra il protocollo</button></form></details>
                </div></div>
            <?php endif; ?>
            <?php if (in_array($chiave_i, ['confermata', 'firmata_docente'], true)):
                // I docenti firmano uno dopo l'altro: il pulsante e il PDF caricato valgono per il docente di turno (con più docenti si dice chi è)
                $turno_p = $i['stato'] === 'confermata' ? \App\Tutorato\ServizioIncarichi::docenteDiTurno($i) : null;
                $n_doc_p = count(\App\Tutorato\ServizioIncarichi::docentiDellaLettera($i));
                $chi = $i['stato'] === 'confermata' ? ($turno_p && $n_doc_p > 1 ? 'del docente ' . trim(($turno_p['titolo'] ?: 'Prof.') . ' ' . $turno_p['nome'] . ' ' . $turno_p['cognome']) . ' (' . (int)$turno_p['ordine'] . ' di ' . $n_doc_p . ')' : 'del docente') : 'del direttore'; ?>
                <form method="POST" enctype="multipart/form-data" class="card border-0 shadow-sm mb-3"><div class="card-body"><?php csrf_field(); ?><input type="hidden" name="incarico_id" value="<?php echo (int)$i['id']; ?>">
                    <h6 class="fw-bold">In attesa della firma <?php echo $chi; ?></h6>
                    <p class="small text-secondary">Ha ricevuto l'email con il link per firmare. Se ti invia il PDF firmato (PAdES), caricalo qui: deve essere la lettera scaricata dal portale con la sua firma aggiunta.</p>
                    <input type="file" name="pdf_firmato" class="form-control form-control-sm mb-2" accept=".pdf,application/pdf" required aria-label="PDF firmato">
                    <button type="submit" name="carica_firmato" value="1" class="btn btn-sm btn-primary fw-bold"><i class="fa fa-upload me-1" aria-hidden="true"></i>Carica la firma <?php echo $chi; ?></button>
                    <div class="border-top mt-3 pt-2">
                        <?php $dal_firma = $i['stato'] === 'confermata' ? (($turno_p['attesa_dal'] ?? '') ?: $i['confermata_il']) : $i['firmata_docente_il']; ?>
                        <div class="small text-secondary mb-1">In attesa da <?php echo $dal_firma ? max(0, (int)floor((time() - strtotime($dal_firma)) / 86400)) . ' giorni (dal ' . date('d/m/Y', strtotime($dal_firma)) . ')' : 'poco'; ?><?php echo $i['sollecito_il'] ? ' · ultimo sollecito il ' . date('d/m/Y H:i', strtotime($i['sollecito_il'])) : ''; ?></div>
                        <button type="submit" name="sollecita_firma" value="1" class="btn btn-sm btn-outline-warning fw-bold" formnovalidate data-confirm="Rimandare subito l'email per la firma <?php echo $chi; ?>?"><i class="fa fa-bell me-1" aria-hidden="true"></i>Sollecita <?php echo $i['stato'] === 'confermata' ? 'il docente' : 'il direttore'; ?></button>
                    </div>
                </div></form>
            <?php endif; ?>
            <?php if (in_array($i['stato'], ['firmata', 'protocollata'], true) && (string)$i['iter'] === 'uniticket'): $scafis_ok = !empty($i['scafis_pdf']); ?>
                <div class="card border-0 shadow-sm mb-3 ui-bsx-4-ambra"><div class="card-body">
                    <h6 class="fw-bold"><i class="fa fa-paperclip me-1" aria-hidden="true"></i>Da allegare su Uniticket</h6>
                    <?php $segnata_ok = !empty($i['file_segnato']); $da_prot = !$segnata_ok && $i['stato'] !== 'protocollata'; /* con l'iter in Titulus la lettera arriva già protocollata */ ?>
                    <p class="small text-secondary mb-2">Due file: la <strong>lettera di incarico firmata da tutte le parti</strong><?php echo $segnata_ok ? ', con il numero di protocollo in alto a destra,' : ($da_prot ? ' (da protocollare)' : ''); ?> e il <strong>modello SCAFIS</strong> compilato, con i dati dell'identità digitale (SPID/CIE) del vincitore.<?php echo $da_prot ? ' Poi registra qui sotto il protocollo.' : ''; ?></p>
                    <div class="d-flex flex-wrap gap-2">
                        <?php if ($segnata_ok): ?><a class="btn btn-sm btn-primary fw-bold" href="<?php echo $base; ?>&amp;incarico=<?php echo (int)$i['id']; ?>&amp;file=segnata&amp;scarica=1"><i class="fa fa-download me-1" aria-hidden="true"></i>1. Lettera di incarico firmata e protocollata</a>
                        <?php else: ?><a class="btn btn-sm btn-primary fw-bold" href="<?php echo $base; ?>&amp;incarico=<?php echo (int)$i['id']; ?>&amp;file=pdf&amp;scarica=1"><i class="fa fa-download me-1" aria-hidden="true"></i>1. Lettera di incarico firmata</a><?php endif; ?>
                        <?php if ($scafis_ok): ?><a class="btn btn-sm btn-primary fw-bold" data-risponde-file href="../documento_tutorato.php?i=<?php echo (int)$i['id']; ?>&amp;f=scafis&amp;scarica=1"><i class="fa fa-download me-1" aria-hidden="true"></i>2. Modello SCAFIS compilato</a>
                        <?php else: ?><span class="badge text-bg-warning align-self-center">Il modello SCAFIS non è disponibile (la dichiarazione individuale non è stata compilata)</span><?php endif; ?>
                    </div>
                    <div class="small text-secondary mt-2"><i class="fa fa-lock me-1" aria-hidden="true"></i>Il modello SCAFIS contiene l'IBAN: ogni apertura viene registrata.</div>
                </div></div>
            <?php endif; ?>
            <?php if (in_array($i['stato'], ['firmata', 'protocollata'], true)): $titulus_tut_ok = \App\Core\App::per($conn)->get(\App\Tutorato\ProtocollaLetteraInTitulus::class)->disponibile();
                protocollo_stato_riquadro(\App\Core\App::per($conn)->get(\App\Tutorato\ProtocollaLetteraInTitulus::class)->stato((int)$i['id']), 'prot_incerto_chiudi', 'prot_respinto', '1', ['incarico_id' => (string)(int)$i['id']]);
                if ($i['stato'] === 'protocollata') { echo '<div class="fw-bold small mb-1">Lettera protocollata</div>'; protocollo_file_riquadro($conn, \App\Protocollo\FileProtocollato::RIF_LETTERA, (int)$i['id'], fn(string $v) => $base . '&incarico=' . (int)$i['id'] . '&file=' . $v, 'riprova_file_prot', '1', ['incarico_id' => (string)(int)$i['id']]); } ?>
                <form method="POST" class="card border-0 shadow-sm mb-3 ui-bsx-4-verde"><div class="card-body"><?php csrf_field(); ?><input type="hidden" name="incarico_id" value="<?php echo (int)$i['id']; ?>">
                    <h6 class="fw-bold"><i class="fa fa-stamp me-1 text-success" aria-hidden="true"></i>Protocollo</h6>
                    <?php if ($i['stato'] === 'firmata' && $titulus_tut_ok): ?>
                    <p class="small text-secondary mb-1">Il portale manda la lettera firmata a Titulus, prende il numero di protocollo e lo registra.</p>
                    <button type="submit" name="protocolla_titulus" value="1" class="btn btn-sm btn-success fw-bold mb-2" data-conferma="Mandare la lettera a Titulus? Il protocollo si assegna subito e non si annulla da qui."><i class="fa fa-stamp me-1" aria-hidden="true"></i>Protocolla in Titulus</button>
                    <p class="small text-secondary mb-1"><strong>Oppure a mano</strong>: scarica il PDF con tutte le firme, protocollalo e registra qui il numero.</p>
                    <?php else: ?>
                    <p class="small text-secondary">Scarica il PDF con tutte le firme, protocollalo e registra qui il numero.</p>
                    <?php endif; ?>
                    <div class="row g-2"><div class="col-7"><input class="form-control form-control-sm" name="protocollo" value="<?php echo $h($i['protocollo']); ?>" placeholder="Numero di protocollo" aria-label="Numero di protocollo"<?php echo $i['stato'] === 'firmata' && $titulus_tut_ok ? '' : ' required'; ?>></div>
                        <div class="col-5"><input type="date" class="form-control form-control-sm" name="protocollo_data" value="<?php echo $h($i['protocollo_data'] ?: date('Y-m-d')); ?>" aria-label="Data del protocollo"></div></div>
                    <label class="form-check small mt-2"><input class="form-check-input" type="checkbox" name="invia_copia" value="1"<?php echo $i['stato'] === 'firmata' ? ' checked' : ''; ?>> invia allo studente la lettera firmata</label>
                    <button type="submit" name="protocolla" value="1" class="btn btn-sm btn-success fw-bold mt-1">Registra il protocollo</button>
                </div></form>
            <?php endif; ?>
            <?php if (in_array($i['stato'], ['firmata', 'protocollata'], true)):
                $reg = registro_incarico($conn, (int)$i['id']); $o = ore_registro($reg); $fs = (string)$i['fine_stato']; $sf = STATI_FINE_ATTIVITA[$fs] ?? STATI_FINE_ATTIVITA[''];
                $perc = $i['ore'] > 0 ? min(100, round($o['approvata'] / (float)$i['ore'] * 100)) : 0; ?>
                <div class="card border-0 shadow-sm mb-3" id="fine" style="border-left:4px solid <?php echo $sf[1]; ?> !important;"><div class="card-body">
                    <h6 class="fw-bold"><i class="fa fa-clipboard-list me-1" aria-hidden="true"></i>Registro e fine attività</h6>
                    <span class="badge mb-2" style="background:<?php echo $sf[1]; ?>;white-space:normal;text-align:left;"><?php echo $h($sf[0]); ?></span>
                    <div class="small mb-1">Ore approvate <strong><?php echo ore_testo($o['approvata']); ?></strong> su <?php echo ore_testo($i['ore']); ?><?php echo $o['inviata'] > 0 ? ' · <span class="text-warning-emphasis">' . ore_testo($o['inviata']) . ' da approvare</span>' : ''; ?><?php echo $o['respinta'] > 0 ? ' · ' . ore_testo($o['respinta']) . ' respinte' : ''; ?></div>
                    <div class="progress mb-2 ui-h-8" role="progressbar" aria-label="Ore approvate" aria-valuenow="<?php echo $perc; ?>" aria-valuemin="0" aria-valuemax="100"><div class="progress-bar bg-success" style="width:<?php echo $perc; ?>%"></div></div>
                    <?php if ($i['data_inizio'] || $i['data_fine']): ?><div class="small text-secondary mb-2">Periodo: <?php echo $i['data_inizio'] ? date('d/m/Y', strtotime($i['data_inizio'])) : '…'; ?> – <?php echo $i['data_fine'] ? date('d/m/Y', strtotime($i['data_fine'])) : '…'; ?></div><?php endif; ?>
                    <?php if ($reg): ?>
                        <details class="small mb-2"><summary class="fw-bold">Registro (<?php echo count($reg); ?> giorni)</summary>
                            <table class="table table-sm small mb-0 mt-1"><thead><tr><th>Data</th><th class="text-center">Ore</th><th>Attività</th><th>Stato</th></tr></thead><tbody>
                            <?php foreach ($reg as $r): ?><tr><td class="text-nowrap"><?php echo date('d/m/Y', strtotime($r['data'])); ?></td><td class="text-center"><?php echo ore_testo($r['ore']); ?></td><td><?php echo $h($r['attivita']); ?><?php echo $r['nota_docente'] !== '' && $r['nota_docente'] !== null ? '<div class="text-secondary fst-italic">' . $h($r['nota_docente']) . '</div>' : ''; ?></td>
                                <td><span class="badge" style="background:<?php echo STATI_REGISTRO[$r['stato']][1]; ?>;"><?php echo $h(STATI_REGISTRO[$r['stato']][0]); ?></span></td></tr><?php endforeach; ?>
                            </tbody></table></details>
                    <?php else: ?><p class="small text-secondary">Il tutor non ha ancora segnato attività nel registro.</p><?php endif; ?>
                    <?php $docenti_f = \App\Tutorato\ServizioIncarichi::docentiDellaLettera($i); $piu_f = count($docenti_f) > 1;
                    $nome_f = static fn ($d) => trim(($d['titolo'] ?: 'Prof.') . ' ' . $d['nome'] . ' ' . $d['cognome']); ?>
                    <?php if ($piu_f): // una dichiarazione per docente ?>
                    <ul class="list-unstyled small mb-2">
                        <?php foreach ($docenti_f as $d_f): $st_f = (string)$d_f['fine_stato']; $pronto_f = in_array($st_f, ['da_firmare', 'firmata', 'protocollata'], true);
                            [$reg_df] = \App\Tutorato\ServizioRegistroTutorato::parteDelDocente($i, $reg, $d_f); $o_f = ore_registro($reg_df); ?>
                        <li class="border-top py-1"><strong><?php echo $h($nome_f($d_f)); ?></strong> · <?php echo ore_testo($o_f['approvata']); ?> ore approvate<?php echo $o_f['inviata'] > 0 ? ', ' . ore_testo($o_f['inviata']) . ' da approvare' : ''; ?> ·
                            <?php echo ['' => 'in corso', 'richiesta' => 'deve confermare', 'da_firmare' => 'deve firmare', 'firmata' => 'firmata', 'protocollata' => 'firmata'][$st_f] ?? ''; ?> ·
                            <a href="<?php echo $base; ?>&amp;incarico=<?php echo (int)$i['id']; ?>&amp;docente=<?php echo (int)$d_f['id']; ?>&amp;file=<?php echo $pronto_f ? 'fine&amp;scarica=1' : 'fine_anteprima'; ?>"<?php echo $pronto_f ? '' : ' target="_blank" rel="noopener"'; ?>><?php echo $pronto_f ? 'dichiarazione' . ($st_f === 'da_firmare' ? ' (da firmare)' : ' firmata') : 'anteprima'; ?></a></li>
                        <?php endforeach; ?>
                    </ul>
                    <?php else: ?>
                    <div class="d-flex flex-wrap gap-2 mb-2">
                        <?php if (in_array($fs, ['da_firmare', 'firmata', 'protocollata'], true)): ?>
                            <a class="btn btn-sm btn-primary fw-bold" href="<?php echo $base; ?>&amp;incarico=<?php echo (int)$i['id']; ?>&amp;file=fine&amp;scarica=1"><i class="fa fa-download me-1" aria-hidden="true"></i>Dichiarazione di fine attività<?php echo $fs === 'da_firmare' ? ' (da firmare)' : ' firmata'; ?></a>
                        <?php else: ?>
                            <a class="btn btn-sm btn-outline-secondary" href="<?php echo $base; ?>&amp;incarico=<?php echo (int)$i['id']; ?>&amp;file=fine_anteprima" target="_blank" rel="noopener"><i class="fa fa-file-pdf me-1" aria-hidden="true"></i>Anteprima della dichiarazione</a>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                    <?php if (in_array($fs, ['', 'richiesta', 'da_firmare'], true)):
                        $ultimo_ev = [];
                        foreach (\App\Core\App::per($conn)->get(\App\Tutorato\ServizioIncarichi::class)->eventi((int)$i['id']) as $ev_p) {
                            if (in_array($ev_p['tipo'], ['invito_registro', 'fine_al_docente'], true) && (!isset($ultimo_ev[$ev_p['tipo']]) || $ev_p['creato_il'] > $ultimo_ev[$ev_p['tipo']])) $ultimo_ev[$ev_p['tipo']] = $ev_p['creato_il'];
                        }
                        $fine_pronta = $o['inviata'] <= 0 && $o['approvata'] > 0; ?>
                        <form method="POST" class="border-top pt-2 mb-2"><?php csrf_field(); ?><input type="hidden" name="incarico_id" value="<?php echo (int)$i['id']; ?>">
                            <div class="small fw-bold mb-1">Promemoria manuali</div>
                            <div class="d-flex flex-wrap gap-2">
                                <?php if ($fs === ''): ?>
                                    <button type="submit" name="invita_registro" value="1" class="btn btn-sm btn-outline-primary"><i class="fa fa-bell me-1" aria-hidden="true"></i>Invita a compilare il registro</button>
                                <?php endif; ?>
                                <?php if ($piu_f): foreach ($docenti_f as $d_f): $st_f = (string)$d_f['fine_stato'];
                                    if (in_array($st_f, ['firmata', 'protocollata'], true)) continue;
                                    [$reg_df] = \App\Tutorato\ServizioRegistroTutorato::parteDelDocente($i, $reg, $d_f); $o_f = ore_registro($reg_df); $pronta_f = $o_f['inviata'] <= 0 && $o_f['approvata'] > 0; ?>
                                    <button type="submit" name="invia_fine_docente" value="d<?php echo (int)$d_f['id']; ?>" class="btn btn-sm btn-outline-primary"<?php echo $st_f === 'da_firmare' ? '' : ($pronta_f ? ' data-confirm="Il portale prepara la dichiarazione di fine attività con le ore approvate di questo docente e la manda per la firma. Procedere?"' : ' disabled title="Servono sue ore approvate e nessuna da approvare"'); ?>><i class="fa fa-file-signature me-1" aria-hidden="true"></i><?php echo $h(($st_f === 'da_firmare' ? 'Rimanda l\'email per la firma a ' : 'Invia la fine attività a ') . $nome_f($d_f)); ?></button>
                                <?php endforeach; elseif ($fs === 'da_firmare'): ?>
                                    <button type="submit" name="invia_fine_docente" value="1" class="btn btn-sm btn-outline-primary"><i class="fa fa-paper-plane me-1" aria-hidden="true"></i>Rimanda al docente l'email per la firma</button>
                                <?php else: ?>
                                    <button type="submit" name="invia_fine_docente" value="1" class="btn btn-sm btn-outline-primary"<?php echo $fine_pronta ? ' data-confirm="Il portale prepara la dichiarazione di fine attività con le ore approvate e la manda al docente per la firma. Procedere?"' : ' disabled title="Servono ore approvate e nessuna ora ancora da approvare"'; ?>><i class="fa fa-file-signature me-1" aria-hidden="true"></i>Invia al docente la fine attività da firmare</button>
                                <?php endif; ?>
                            </div>
                            <?php if (isset($ultimo_ev['invito_registro']) && $fs === ''): ?><div class="form-text">Ultimo invito al tutor: <?php echo date('d/m/Y H:i', strtotime($ultimo_ev['invito_registro'])); ?></div><?php endif; ?>
                            <?php if (isset($ultimo_ev['fine_al_docente'])): ?><div class="form-text">Ultimo invio al docente: <?php echo date('d/m/Y H:i', strtotime($ultimo_ev['fine_al_docente'])); ?></div><?php endif; ?>
                            <?php if (!$piu_f && $fs !== 'da_firmare' && !$fine_pronta): ?><div class="form-text">Il pulsante per il docente si attiva quando le ore del registro sono tutte approvate.</div><?php endif; ?>
                        </form>
                    <?php endif; ?>
                    <?php if (in_array($fs, ['', 'richiesta'], true) && ($piu_f || \App\Tutorato\DatiLettera::piuRighe($i))): ?>
                        <p class="small text-secondary border-top pt-2 mb-0">La dichiarazione si compila da sola con gli insegnamenti della lettera<?php echo $piu_f ? ', una per docente' : ''; ?>.</p>
                    <?php elseif (in_array($fs, ['', 'richiesta'], true)): ?>
                        <form method="POST" class="border-top pt-2"><?php csrf_field(); ?><input type="hidden" name="incarico_id" value="<?php echo (int)$i['id']; ?>">
                            <div class="small fw-bold mb-1">Dati per la dichiarazione (si compila da sola)</div>
                            <div class="row g-1">
                                <div class="col-4"><select class="form-select form-select-sm" name="docente_titolo" aria-label="Titolo del docente"><?php foreach (['Prof.', 'Prof.ssa', 'Dott.', 'Dott.ssa'] as $t): ?><option<?php echo ($i['docente_titolo'] ?: 'Prof.') === $t ? ' selected' : ''; ?>><?php echo $t; ?></option><?php endforeach; ?></select></div>
                                <div class="col-8"><input class="form-control form-control-sm" name="insegnamento_docente" value="<?php echo $h($i['insegnamento_docente']); ?>" placeholder="Insegnamento del docente" aria-label="Insegnamento del docente" maxlength="255"></div>
                                <div class="col-12"><input class="form-control form-control-sm" name="corso_laurea" value="<?php echo $h($i['corso_laurea']); ?>" placeholder="Corso di laurea" aria-label="Corso di laurea" maxlength="255"></div>
                                <div class="col-6"><input type="date" class="form-control form-control-sm" name="data_inizio" value="<?php echo $h($i['data_inizio']); ?>" aria-label="Inizio delle attività" title="Inizio delle attività"></div>
                                <div class="col-6"><input type="date" class="form-control form-control-sm" name="data_fine" value="<?php echo $h($i['data_fine']); ?>" aria-label="Fine delle attività" title="Fine delle attività"></div>
                            </div>
                            <button type="submit" name="salva_dati_fine" value="1" class="btn btn-sm btn-outline-primary mt-2">Salva</button>
                        </form>
                    <?php elseif ($fs === 'da_firmare'): ?>
                        <form method="POST" enctype="multipart/form-data" class="border-top pt-2"><?php csrf_field(); ?><input type="hidden" name="incarico_id" value="<?php echo (int)$i['id']; ?>">
                            <p class="small text-secondary mb-1">Il docente ha il link per firmare. Se ti manda il PDF firmato in PAdES, caricalo qui.</p>
                            <?php if ($piu_f): ?><select name="fine_docente" class="form-select form-select-sm mb-2" required aria-label="Di quale docente è la dichiarazione"><option value="">Di quale docente?</option>
                                <?php foreach ($docenti_f as $d_f): if ((string)$d_f['fine_stato'] !== 'da_firmare') continue; ?><option value="<?php echo (int)$d_f['id']; ?>"><?php echo $h($nome_f($d_f)); ?></option><?php endforeach; ?></select><?php endif; ?>
                            <input type="file" name="pdf_firmato" class="form-control form-control-sm mb-2" accept=".pdf,application/pdf" required aria-label="Dichiarazione firmata">
                            <button type="submit" name="carica_fine_firmata" value="1" class="btn btn-sm btn-primary fw-bold"><i class="fa fa-upload me-1" aria-hidden="true"></i>Carica la dichiarazione firmata</button>
                        </form>
                    <?php elseif ($fs === 'firmata' || ($fs === 'protocollata' && $i['fine_protocollo'] === '')): ?>
                        <p class="small border-top pt-2 mb-0"><i class="fa fa-circle-check text-success me-1" aria-hidden="true"></i>Firmata dal docente titolare: <strong>non serve il protocollo</strong>. Controlla ore e documenti e passa la pratica ai pagamenti dalla vista <a href="<?php echo $base; ?>&amp;vista=validare">«Da validare»</a>.</p>
                    <?php else: ?>
                        <form method="POST" class="border-top pt-2"><?php csrf_field(); ?><input type="hidden" name="incarico_id" value="<?php echo (int)$i['id']; ?>">
                            <label class="small fw-bold mb-1" for="fProt">Protocollo della fine attività</label>
                            <div class="d-flex gap-1"><input class="form-control form-control-sm" id="fProt" name="fine_protocollo" value="<?php echo $h($i['fine_protocollo']); ?>" required placeholder="Numero di protocollo">
                            <button type="submit" name="protocolla_fine" value="1" class="btn btn-sm btn-success fw-bold">Registra</button></div>
                        </form>
                    <?php endif; ?>
                </div></div>
            <?php endif; ?>
            <?php if ($i['stato'] === 'protocollata'):
                $comp_i = $pag_sv->compenso($i); $contr_i = $pag_sv->controlli($i); $ps_i = (string)$i['pagamento_stato']; ?>
                <div class="card border-0 shadow-sm mb-3 ui-bsx-4-verde" id="pagamento"><div class="card-body">
                    <h6 class="fw-bold"><i class="fa fa-euro-sign me-1" aria-hidden="true"></i>UNILAV, compenso e pagamento</h6>
                    <div class="row g-2 small mb-2">
                        <div class="col-6"><div class="text-secondary">Lordo ente · <?php echo $h(ore_testo($comp_i['ore'])); ?> ore × € 25,00</div><div class="fs-6 fw-bold">€ <?php echo number_format($comp_i['lordo'], 2, ',', '.'); ?></div></div>
                        <div class="col-6"><div class="text-secondary">Compenso in lettera (÷ 1,24)</div><div class="fs-6 fw-bold">€ <?php echo number_format($comp_i['lettera'], 2, ',', '.'); ?></div></div>
                    </div>
                    <?php if ($comp_i['cambiato']): ?><div class="alert alert-warning small py-1">Ore approvate <?php echo $h(ore_testo($comp_i['ore'])); ?> su <?php echo $h(ore_testo($i['ore'])); ?>: il compenso si è <strong>ricalcolato</strong> (nella lettera c'era € <?php echo number_format($comp_i['lettera_originale'], 2, ',', '.'); ?>). Carica l'UNILAV aggiornato con le nuove ore.</div><?php endif; ?>
                    <div class="small fw-bold mb-1">UNILAV</div>
                    <?php if (!empty($i['unilav_file'])): ?><div class="small mb-1"><i class="fa fa-circle-check text-success" aria-hidden="true"></i> Caricato il <?php echo date('d/m/Y', strtotime($i['unilav_il'])); ?> · riporta <?php echo $h(ore_testo($i['unilav_ore'])); ?> ore · <a href="documento_tutorato.php?i=<?php echo (int)$i['id']; ?>&amp;f=unilav" target="_blank" rel="noopener">apri</a></div><?php endif; ?>
                    <?php if (!in_array($ps_i, ['in_ufficio', 'pagata'], true)): ?>
                        <form method="POST" enctype="multipart/form-data" class="d-flex gap-1 mb-2"><?php csrf_field(); ?><input type="hidden" name="incarico_id" value="<?php echo (int)$i['id']; ?>">
                            <input type="file" name="unilav_pdf" class="form-control form-control-sm" accept=".pdf,application/pdf" required aria-label="UNILAV in PDF">
                            <button type="submit" name="carica_unilav" value="1" class="btn btn-sm btn-primary fw-bold text-nowrap"><i class="fa fa-upload me-1" aria-hidden="true"></i><?php echo !empty($i['unilav_file']) ? 'Sostituisci' : 'Carica'; ?></button></form>
                    <?php else: ?><p class="small text-secondary">La pratica è all'ufficio pagamenti: l'UNILAV non si cambia più.</p><?php endif; ?>
                    <div class="small fw-bold mb-1">Stato</div>
                    <?php if ($ps_i === 'pagata'): ?><span class="badge bg-success">Pagato il <?php echo date('d/m/Y', strtotime($i['pagamento_data'])); ?></span> <span class="small text-secondary"><?php echo $h($i['pagamento_riferimento']); ?> · <?php echo $h($i['pagato_da']); ?></span>
                    <?php elseif ($ps_i === 'in_ufficio'): ?><span class="badge bg-primary">All'ufficio pagamenti</span> <span class="small text-secondary">dal <?php echo date('d/m/Y', strtotime($i['pagamento_passato_il'])); ?> · <?php echo $h($i['pagamento_passato_da']); ?></span>
                    <?php elseif ($contr_i): ?><span class="badge bg-warning text-dark">Non ancora pronta</span><ul class="small text-danger ps-3 mt-1 mb-0"><?php foreach ($contr_i as $m): ?><li><?php echo $h($m); ?></li><?php endforeach; ?></ul>
                    <?php else: ?><span class="badge bg-success">Pronta</span> <a class="small fw-bold" href="<?php echo $base; ?>&amp;vista=validare">Passala ai pagamenti dalla vista «Da validare»</a><?php endif; ?>
                    <?php if ($ps_i === 'rimandata' && $i['pagamento_nota'] !== ''): ?><div class="alert alert-warning small mt-2 mb-0"><strong>Rimandata dall'ufficio pagamenti:</strong> <?php echo nl2br($h($i['pagamento_nota'])); ?></div><?php endif; ?>
                </div></div>
            <?php endif; ?>
            <div class="card border-0 shadow-sm"><div class="card-body d-flex flex-wrap gap-2 align-items-center">
                <span class="small text-secondary">Altre azioni su questa lettera</span>
                <span class="ms-auto"><?php
                    ob_start(); csrf_field(); $csrf_i = (string)ob_get_clean();
                    echo pn_menu_riga([
                        pn_voce_post('duplica', '1', 'Crea una copia in bozza', 'fa-copy', '', false, ['incarico_id' => (int)$i['id']]),
                        !in_array($i['stato'], ['protocollata', 'annullata', 'in_titulus'], true)
                            ?'<form method="POST" class="px-3 py-2 pn-voce-pericolo">' . $csrf_i . '<input type="hidden" name="incarico_id" value="' . (int)$i['id'] . '">'
                                . '<label class="small fw-bold d-block" for="motivoAnn">Annulla la lettera</label>'
                                . '<input class="form-control form-control-sm mb-2" id="motivoAnn" name="motivo" placeholder="Motivo (facoltativo)">'
                                . '<button type="submit" name="annulla" value="1" class="btn btn-sm btn-outline-danger w-100" data-conferma="Annullare la lettera? I link inviati smettono di funzionare." data-conferma-livello="pericolo"><i class="fa fa-ban me-1" aria-hidden="true"></i>Annulla la lettera</button></form>'
                            : '',
                    ]); ?></span>
            </div></div>
        </div>
    </div>

<?php elseif ($bando_sel && !empty($_GET['importa'])):
    $b = $bando_sel; $an = $anteprima ?? null; ?>
    <nav class="small mb-2"><a href="<?php echo $base; ?>&amp;bando=<?php echo (int)$b['id']; ?>" class="text-decoration-none"><i class="fa fa-arrow-left me-1" aria-hidden="true"></i><?php echo $h($b['titolo']); ?></a></nav>
    <div class="card border-0 shadow-sm mb-3"><div class="card-body">
        <h5 class="fw-bold">Importa i vincitori dal decreto di approvazione atti</h5>
        <p class="small text-secondary mb-2">Carica il Word (.docx) del decreto: il portale legge la tabella dei vincitori dell'<strong>ART. 2</strong> (cognome, nome, corso di laurea, insegnamento, ore, periodo, compenso), abbina ogni riga a un <strong>insegnamento dell'anagrafe di Ateneo</strong> (con codice, corso e <strong>docente titolare</strong>) e crea le lettere in <strong>bozza</strong>: <strong>una per vincitore</strong>, con un insegnamento per riga. Nel decreto non ci sono codice fiscale ed email: si completano qui sotto o dopo, nella lettera.</p>
        <form method="POST" enctype="multipart/form-data" class="d-flex flex-wrap gap-2 align-items-end"><?php csrf_field(); ?><input type="hidden" name="bando_id" value="<?php echo (int)$b['id']; ?>">
            <div><label class="form-label small fw-bold mb-0" for="gradFile">Decreto in Word (.docx)</label><input type="file" class="form-control form-control-sm" id="gradFile" name="graduatoria" accept=".docx,application/vnd.openxmlformats-officedocument.wordprocessingml.document" required></div>
            <button type="submit" name="anteprima_graduatoria" value="1" class="btn btn-primary fw-bold"><i class="fa fa-magnifying-glass me-1" aria-hidden="true"></i>Leggi e mostra l'anteprima</button></form>
    </div></div>
    <?php if ($an && $an['errore']): ?><div class="alert alert-danger"><?php echo $h($an['errore']); ?></div>
    <?php elseif ($an && $an['righe']): ?>
        <?php if ($an['decreti']): ?><p class="small text-secondary">Dal decreto: bando D.D. n. <?php echo $h($an['decreti']['bando'] ?? ''); ?><?php echo !empty($an['decreti']['commissione']) ? ' · commissione D.D. n. ' . $h($an['decreti']['commissione']) : ''; ?> (nel bando: D.D. n. <?php echo $h($b['decreto_bando']); ?>).</p><?php endif; ?>
        <form method="POST"><?php csrf_field(); ?><input type="hidden" name="bando_id" value="<?php echo (int)$b['id']; ?>">
        <?php $vincitori_g = count(array_unique(array_column($an['righe'], 'capogruppo'))); ?>
        <div class="alert alert-info small py-2"><?php echo $vincitori_g; ?> vincitori letti<?php echo $vincitori_g < count($an['righe']) ? ' (' . count($an['righe']) . ' insegnamenti: chi è su più righe ha una lettera sola)' : ''; ?>. Controlla l'<strong>insegnamento</strong> abbinato (cambiandolo cambia anche il docente titolare, che puoi correggere), il genere (M/F) e completa codice fiscale ed email se li hai.</div>
        <div class="card border-0 shadow-sm"><div class="table-responsive"><table class="table table-sm align-middle small mb-0 ui-minw-1250">
            <thead class="table-light"><tr><th></th><th>Vincitore</th><th>Corso e insegnamento (anagrafe di Ateneo)</th><th>Ore · periodo · compenso</th><th>Docente titolare</th></tr></thead><tbody>
            <?php foreach ($an['righe'] as $n => $r): $p = "r[$n]"; $segue = $r['capogruppo'] !== $n; ?>
                <tr<?php echo $r['duplicato'] ? ' class="table-secondary"' : ''; ?>>
                    <td><input type="checkbox" class="form-check-input" name="<?php echo $p; ?>[includi]" value="1"<?php echo $r['duplicato'] ? '' : ' checked'; ?> aria-label="Importa la riga <?php echo $n + 1; ?>"><?php echo $r['duplicato'] ? '<div class="text-secondary">già presente</div>' : ''; ?>
                        <?php if ($segue): ?><input type="hidden" name="<?php echo $p; ?>[stessa_di]" value="<?php echo (int)$r['capogruppo']; ?>"><?php endif; ?></td>
                    <?php if (!$segue): // i dati del vincitore una volta sola, accanto a tutti i suoi insegnamenti ?>
                    <td class="ui-minw-260" rowspan="<?php echo (int)$r['nel_gruppo']; ?>"><div class="d-flex gap-1 mb-1"><input class="form-control form-control-sm" name="<?php echo $p; ?>[cognome]" value="<?php echo $h($r['cognome']); ?>" placeholder="Cognome" aria-label="Cognome" maxlength="100"><input class="form-control form-control-sm" name="<?php echo $p; ?>[nome]" value="<?php echo $h($r['nome']); ?>" placeholder="Nome" aria-label="Nome" maxlength="100">
                            <select class="form-select form-select-sm ui-w-68" name="<?php echo $p; ?>[genere]" aria-label="Genere"><option>M</option><option>F</option></select></div>
                        <div class="d-flex gap-1"><input class="form-control form-control-sm text-uppercase" name="<?php echo $p; ?>[codice_fiscale]" placeholder="Codice fiscale" aria-label="Codice fiscale" maxlength="16"><input type="email" class="form-control form-control-sm" name="<?php echo $p; ?>[email]" placeholder="Email" aria-label="Email"></div>
                        <div class="text-secondary mt-1"><?php echo $h(implode(' · ', array_unique(array_column(array_slice($an['righe'], $n, $r['nel_gruppo']), 'ambito')))); ?></div>
                        <?php if ($r['nuovi'] && $r['bozza'] !== ''): ?><div class="text-primary-emphasis fw-bold mt-1"><i class="fa fa-layer-group me-1" aria-hidden="true"></i>Ha già una lettera in bozza (<?php echo $h($r['bozza']); ?>): gli insegnamenti spuntati si aggiungono a quella.</div>
                        <?php elseif ($r['nuovi'] && $r['inviata'] !== ''): ?><div class="text-warning-emphasis fw-bold mt-1"><i class="fa fa-triangle-exclamation me-1" aria-hidden="true"></i>La sua lettera <?php echo $h($r['inviata']); ?> è già stata inviata: se ne prepara una nuova.</div>
                        <?php elseif ($r['nuovi'] > 1): ?><div class="fw-bold mt-1"><i class="fa fa-layer-group me-1" aria-hidden="true"></i>Una lettera con <?php echo (int)$r['nuovi']; ?> insegnamenti.</div><?php endif; ?></td>
                    <?php endif; ?>
                    <td class="ui-minw-330"><div class="text-secondary mb-1">Nel decreto: <?php echo $h($r['corso'] . ' – ' . $r['insegnamento']); ?></div>
                        <input type="hidden" name="<?php echo $p; ?>[ambito]" value="<?php echo $h($r['ambito']); ?>"><input type="hidden" name="<?php echo $p; ?>[corso]" value="<?php echo $h($r['corso']); ?>"><input type="hidden" name="<?php echo $p; ?>[insegnamento]" value="<?php echo $h($r['insegnamento']); ?>">
                        <select class="form-select form-select-sm ins-sel" name="<?php echo $p; ?>[insegnamento_id]" aria-label="Insegnamento dell'anagrafe">
                            <?php foreach ($r['candidati'] as $c): $pe = $c['persona'] ?? null; ?>
                                <option value="<?php echo (int)$c['id']; ?>"<?php echo (int)$c['id'] === (int)$r['insegnamento_id'] ? ' selected' : ''; ?> data-pid="<?php echo $h($pe['persona_id'] ?? ''); ?>" data-dn="<?php echo $h($pe['nome'] ?? ''); ?>" data-dc="<?php echo $h($pe['cognome'] ?? $c['docente']); ?>" data-de="<?php echo $h($pe['email'] ?? ''); ?>"><?php echo $h($c['codice'] . ' · ' . $c['nome'] . ' · ' . $c['cds_nome'] . ($c['docente'] !== '' ? ' · ' . $c['docente'] : '')); ?></option>
                            <?php endforeach; ?>
                            <option value="0"<?php echo $r['candidati'] ? '' : ' selected'; ?> data-pid="" data-dn="" data-dc="" data-de="">Nessuno: uso il testo del decreto</option>
                        </select><?php if (!$r['candidati']): ?><div class="text-danger mt-1">Nessun insegnamento simile in anagrafe: resta il testo del decreto.</div><?php endif; ?></td>
                    <td class="ui-minw-250"><div class="d-flex gap-1 mb-1"><input class="form-control form-control-sm ui-w-70" name="<?php echo $p; ?>[ore]" value="<?php echo $h($r['ore']); ?>" aria-label="Ore"><input class="form-control form-control-sm ui-w-110" name="<?php echo $p; ?>[compenso]" value="<?php echo $h($r['compenso_decreto'] !== null ? number_format((float)$r['compenso_decreto'], 2, ',', '') : ($r['compenso_calcolato'] !== null ? number_format($r['compenso_calcolato'], 2, ',', '') : '')); ?>" aria-label="Compenso in lettera"></div>
                        <input class="form-control form-control-sm" name="<?php echo $p; ?>[periodo]" value="<?php echo $h($r['periodo']); ?>" aria-label="Periodo"><input type="hidden" name="<?php echo $p; ?>[data_fine]" value="<?php echo $h($r['data_fine']); ?>">
                        <?php if ($r['compenso_diverso']): ?><div class="text-warning-emphasis mt-1"><i class="fa fa-triangle-exclamation me-1" aria-hidden="true"></i>Il decreto scrive € <?php echo number_format((float)$r['compenso_decreto'], 2, ',', '.'); ?>; ore × 25 € ÷ 1,24 = € <?php echo number_format($r['compenso_calcolato'], 2, ',', '.'); ?>. Scegli quale tenere.</div><?php endif; ?></td>
                    <td class="ui-minw-230"><input type="hidden" name="<?php echo $p; ?>[docente_persona_id]" class="d-pid" value="<?php echo $h($r['docente']['persona_id'] ?? ''); ?>">
                        <div class="d-flex gap-1 mb-1"><input class="form-control form-control-sm d-cog" name="<?php echo $p; ?>[docente_cognome]" value="<?php echo $h($r['docente']['cognome'] ?? $r['docente_testo']); ?>" placeholder="Cognome" aria-label="Cognome del docente"><input class="form-control form-control-sm d-nom" name="<?php echo $p; ?>[docente_nome]" value="<?php echo $h($r['docente']['nome'] ?? ''); ?>" placeholder="Nome" aria-label="Nome del docente"></div>
                        <input type="email" class="form-control form-control-sm d-ema" name="<?php echo $p; ?>[docente_email]" value="<?php echo $h($r['docente']['email'] ?? ''); ?>" placeholder="Email del docente" aria-label="Email del docente">
                        <?php if (!$r['docente'] && $r['docente_testo'] !== ''): ?><div class="text-secondary mt-1">Nell'anagrafe degli insegnamenti: <?php echo $h($r['docente_testo']); ?>. Completa nome ed email.</div><?php endif; ?></td></tr>
            <?php endforeach; ?>
            </tbody></table></div></div>
        <p class="mt-3"><button type="submit" name="importa_graduatoria" value="1" class="btn btn-success fw-bold" data-confirm="Creare le lettere in bozza per le righe selezionate?"><i class="fa fa-file-import me-1" aria-hidden="true"></i>Crea le lettere in bozza</button>
            <a class="btn btn-outline-secondary" href="<?php echo $base; ?>&amp;bando=<?php echo (int)$b['id']; ?>">Annulla</a></p>
        </form>
        <script nonce="<?php echo csp_nonce(); ?>">
        // Cambiando l'insegnamento si propone il docente titolare di quell'insegnamento (resta modificabile)
        document.querySelectorAll('.ins-sel').forEach(function (s) {
            s.addEventListener('change', function () {
                var o = s.options[s.selectedIndex], tr = s.closest('tr');
                tr.querySelector('.d-pid').value = o.dataset.pid || ''; tr.querySelector('.d-cog').value = o.dataset.dc || '';
                tr.querySelector('.d-nom').value = o.dataset.dn || ''; tr.querySelector('.d-ema').value = o.dataset.de || '';
            });
        });
        </script>
    <?php endif; ?>

<?php elseif ($bando_sel):
    $b = $bando_sel;
    $inc =\App\Core\App::per($conn)->get(\App\Tutorato\ServizioIncarichi::class)->delBando((int)$b['id']);
?>
    <nav class="small mb-2"><a href="<?php echo $base; ?>" class="text-decoration-none"><i class="fa fa-arrow-left me-1" aria-hidden="true"></i>Bandi</a></nav>
    <div class="card border-0 shadow-sm mb-3"><div class="card-body d-flex flex-wrap gap-2 align-items-start">
        <div class="flex-grow-1"><h5 class="fw-bold mb-0"><?php echo $h($b['titolo']); ?></h5>
            <div class="small text-secondary">a.a. <?php echo $h($b['anno_accademico']); ?> · bando D.D. n. <?php echo $h(decreto_testo($b['decreto_bando'], $b['decreto_bando_data'])); ?><?php echo $b['decreto_commissione'] !== '' ? ' · atti D.D. n. ' . $h(decreto_testo($b['decreto_commissione'], $b['decreto_commissione_data'])) : ''; ?> · Direttore <?php echo $h($b['direttore_nome']); ?></div></div>
        <?php $n_indietro = count(\App\Core\App::per($conn)->get(\App\Tutorato\ServizioRegistroTutorato::class)->idRegistroIndietro((int)$b['id'])); ?>
        <div class="d-flex flex-wrap gap-2 align-items-start justify-content-end ms-auto">
        <a class="btn btn-sm btn-primary fw-bold" href="<?php echo $base; ?>&amp;nuovo_incarico=1&amp;bando=<?php echo (int)$b['id']; ?>"><i class="fa fa-user-plus me-1" aria-hidden="true"></i>Nuovo vincitore</a>
        <a class="btn btn-sm btn-outline-primary fw-bold" href="<?php echo $base; ?>&amp;bando=<?php echo (int)$b['id']; ?>&amp;importa=1"><i class="fa fa-file-import me-1" aria-hidden="true"></i>Importa dalla graduatoria (Word)</a>
        <?php echo pn_menu_riga([
            pn_voce_link($base . '&bando=' . (int)$b['id'] . '&modifica=1', 'Modifica il bando', 'fa-pen'),
            $n_indietro ? pn_voce_post('invita_registro_bando', '1', 'Invita a compilare il registro (' . $n_indietro . ' in ritardo)', 'fa-bell', "Mandare l'invito a compilare il registro a " . $n_indietro . ' tutor?', false, ['bando_id' => (int)$b['id']]) : '',
            $inc ? '<span class="dropdown-item-text small text-secondary" title="Un bando con lettere (anche annullate) non si elimina: le lettere restano nell\'archivio.">Ha delle lettere: il bando non si può eliminare</span>' : '',
            !$inc ? pn_voce_post('elimina_bando', '1', 'Elimina il bando', 'fa-trash', 'Eliminare il bando «' . $b['titolo'] . '» e i PDF dei suoi decreti? Non si può annullare.', true, ['bando_id' => (int)$b['id']]) : '',
        ]); ?>
        </div>
    </div></div>
    <?php // I passi del bando, dallo stato già salvato (decreti con il loro PDF, lettere, fine attività, pagamenti)
    $passi_b = \App\Portale\Vista\PassiScheda::bandoTutorato($b, $inc, ['decreti' => '#decreti-bando', 'lettere' => '#lettere-bando', 'registro' => '#lettere-bando', 'pagamenti' => $base . '&vista=validare']);
    echo ui_passi($passi_b['passi'], $passi_b['corrente'], 'normale', 'Passi del bando di tutorato'); ?>
    <?php $uffici_ateneo_b =\App\Core\App::per($conn)->get(\App\Ateneo\ServizioUfficiAteneo::class)->elenco(true);
          $dec_b = [['bando', 'decreto_bando_file', 'Decreto del bando', decreto_testo($b['decreto_bando'], $b['decreto_bando_data'])], ['commissione', 'decreto_commissione_file', 'Decreto della commissione', decreto_testo($b['decreto_commissione'], $b['decreto_commissione_data'])],
                    ['atti', 'decreto_atti_file', 'Decreto di approvazione atti', decreto_testo($b['decreto_atti'] ?? '', $b['decreto_atti_data'] ?? null)]]; ?>
    <details class="card border-0 shadow-sm mb-3" id="decreti-bando"<?php echo (empty($b['decreto_atti_file']) || empty($b['ufficio_ateneo_id'])) ? ' open' : ''; ?>><summary class="card-body fw-bold py-2 ui-cursore-pointer"><i class="fa fa-file-pdf me-1" aria-hidden="true"></i>Decreti in PDF e ufficio pagamenti
        <?php if (empty($b['decreto_bando_file']) || empty($b['decreto_commissione_file']) || empty($b['decreto_atti_file']) || empty($b['ufficio_ateneo_id'])): ?><span class="badge bg-warning text-dark ms-1">da completare</span><?php else: ?><span class="badge bg-success ms-1">completo</span><?php endif; ?></summary>
        <div class="card-body pt-0">
        <form method="POST" enctype="multipart/form-data" class="row g-2"><?php csrf_field(); ?><input type="hidden" name="bando_id" value="<?php echo (int)$b['id']; ?>">
            <?php foreach ($dec_b as [$t_d, $col_d, $nome_d, $est_d]): ?>
                <div class="col-md-4"><label class="form-label small fw-bold mb-0" for="dec<?php echo $t_d; ?>"><?php echo $h($nome_d); ?><?php echo $est_d !== '' ? ' <span class="text-secondary fw-normal">· ' . $h($est_d) . '</span>' : ''; ?></label>
                    <input type="file" class="form-control form-control-sm" id="dec<?php echo $t_d; ?>" name="decreto_<?php echo $t_d; ?>" accept=".pdf,application/pdf">
                    <div class="form-text"><?php if (!empty($b[$col_d])): ?><span class="text-success"><i class="fa fa-circle-check" aria-hidden="true"></i> PDF caricato</span> · <a href="documento_tutorato.php?b=<?php echo (int)$b['id']; ?>&amp;f=decreto_<?php echo $t_d; ?>" target="_blank" rel="noopener">apri</a> (carica solo per sostituirlo)<?php else: ?><span class="text-danger">manca il PDF</span><?php endif; ?></div></div>
            <?php endforeach; ?>
            <div class="col-md-3"><label class="form-label small fw-bold mb-0" for="decAttiN">Approvazione atti: D.D. n.</label><input class="form-control form-control-sm" id="decAttiN" name="decreto_atti" value="<?php echo $h($b['decreto_atti'] ?? ''); ?>" maxlength="100" placeholder="es. 200/2026"></div>
            <div class="col-md-3"><label class="form-label small fw-bold mb-0" for="decAttiD">del</label><input type="date" class="form-control form-control-sm" id="decAttiD" name="decreto_atti_data" value="<?php echo $h($b['decreto_atti_data'] ?? ''); ?>"></div>
            <div class="col-md-6"><label class="form-label small fw-bold mb-0" for="bUff">Ufficio di Ateneo che paga i tutor di questo bando</label>
                <select class="form-select form-select-sm" id="bUff" name="ufficio_ateneo_id"><option value="0">Nessuno (da indicare prima di passare le pratiche)</option>
                    <?php foreach ($uffici_ateneo_b as $ua): ?><option value="<?php echo (int)$ua['id']; ?>"<?php echo (int)($b['ufficio_ateneo_id'] ?? 0) === (int)$ua['id'] ? ' selected' : ''; ?>><?php echo $h($ua['nome']); ?></option><?php endforeach; ?></select>
                <?php if (!$uffici_ateneo_b): ?><div class="form-text text-danger">Nessun ufficio: l'amministratore lo crea in Persone e permessi › Uffici e persone (Uffici di Ateneo).</div><?php endif; ?></div>
            <div class="col-12"><button type="submit" name="salva_decreti" value="1" class="btn btn-sm btn-primary fw-bold"><i class="fa fa-save me-1" aria-hidden="true"></i>Salva decreti e ufficio</button></div>
        </form></div></details>
    <div class="card border-0 shadow-sm" id="lettere-bando"><div class="table-responsive"><table class="table table-sm align-middle small mb-0">
        <thead class="table-light"><tr><th>Vincitore</th><th>Attività</th><th>Responsabile</th><th>Stato</th><th>Aggiornata</th></tr></thead><tbody>
        <?php if (!$inc): ?><tr><td colspan="5"><?php echo ui_vuoto('fa-envelope-open-text', 'Non ci sono ancora lettere', 'Aggiungi il primo vincitore, oppure importa i vincitori dalla graduatoria.', $base . '&nuovo_incarico=1&bando=' . (int)$b['id'], 'Aggiungi il primo vincitore'); ?></td></tr><?php endif; ?>
        <?php foreach ($inc as $x): ?>
            <tr><td><a class="fw-bold text-decoration-none" href="<?php echo $base; ?>&amp;incarico=<?php echo (int)$x['id']; ?>"><?php echo $h(trim($x['cognome'] . ' ' . $x['nome'])); ?></a><div class="text-secondary font-monospace ui-fs-80"><?php echo $h($x['codice']); ?></div></td>
                <td><?php echo $h(mb_strimwidth((string)$x['attivita'], 0, 80, '…')); ?><div class="text-secondary"><?php echo $h(rtrim(rtrim((string)$x['ore'], '0'), '.') . ' ore · € ' . number_format((float)$x['compenso'], 2, ',', '.')); ?></div></td>
                <td><?php echo $h(trim($x['docente_nome'] . ' ' . $x['docente_cognome'])); ?></td>
                <td><?php echo badge_stato_incarico(\App\Tutorato\Vista\StatiIncarico::chiave($x)); ?><?php if ($x['stato'] === 'bozza' && ($mx = \App\Tutorato\ServizioIncarichi::datiMancanti($x))) echo ' <span class="badge bg-warning text-dark" title="' . $h('Mancano: ' . implode(', ', $mx)) . '">dati da completare</span>'; ?><?php echo ($x['pagamento_stato'] ?? '') === 'pagata' ? ' <span class="badge bg-success">pagato</span>' : (($x['pagamento_stato'] ?? '') === 'in_ufficio' ? ' <span class="badge bg-primary">all\'ufficio pagamenti</span>' : (($x['pagamento_stato'] ?? '') === 'rimandata' ? ' <span class="badge bg-warning text-dark">rimandata dall\'ufficio</span>' : '')); ?><?php echo ($x['fine_stato'] ?? '') !== '' ? ' <span class="badge" style="background:' . STATI_FINE_ATTIVITA[$x['fine_stato']][1] . ';">' . ($x['fine_stato'] === 'protocollata' ? 'fine protocollata' : ($x['fine_stato'] === 'firmata' ? 'attività completate' : 'fine attività')) . '</span>' : ''; ?><?php echo $x['nota_studente'] && $x['stato'] === 'inviata' ? ' <span class="badge bg-warning text-dark">segnalazione</span>' : ''; ?></td>
                <td class="text-nowrap"><?php echo date('d/m/Y H:i', strtotime($x['aggiornata_il'] ?: $x['creata_il'])); ?></td></tr>
        <?php endforeach; ?>
        </tbody></table></div></div>

<?php else:
    $bandi = bandi_tutorato($conn);
    // I numeri di «Cosa devo fare» stanno nella loro vista (?vista=cosa), la prima voce del menu del modulo
?>
    <p class="small text-secondary" id="bandi">Il percorso di ogni lettera: vincitore → lettera → conferma dello studente → firma del docente → firma del Direttore → protocollo → registro e fine attività → pagamento. È lo stesso per tutti i bandi; con l'«Iter per Uniticket» in più c'è la presa di servizio prima dell'invio.</p>
    <div class="d-flex flex-wrap gap-2 align-items-center mb-3">
        <a href="<?php echo $base; ?>&amp;nuovo_bando=1" class="btn btn-primary btn-sm fw-bold"><i class="fa fa-plus-circle me-1" aria-hidden="true"></i>Nuovo bando</a>
        <span class="small text-secondary">Per ogni bando: vincitori con i dati della lettera → conferma dello studente con SPID/CIE → firma PAdES del docente responsabile → firma PAdES del direttore → protocollo.</span>
    </div>
    <div class="card border-0 shadow-sm"><div class="table-responsive"><table class="table table-sm align-middle small mb-0">
        <thead class="table-light"><tr><th>Bando</th><th>a.a.</th><th>Decreto</th><th class="text-center">Lettere</th><th class="text-center">Firmate</th></tr></thead><tbody>
        <?php if (!$bandi): ?><tr><td colspan="5"><?php echo ui_vuoto('fa-user-graduate', 'Non ci sono ancora bandi', 'Crea il primo bando: poi inserisci i vincitori e prepari le lettere di incarico.', $base . '&nuovo_bando=1', 'Crea il primo bando'); ?></td></tr><?php endif; ?>
        <?php foreach ($bandi as $b): ?>
            <tr><td><a class="fw-bold text-decoration-none" href="<?php echo $base; ?>&amp;bando=<?php echo (int)$b['id']; ?>"><?php echo $h($b['titolo']); ?></a></td><td><?php echo $h($b['anno_accademico']); ?></td>
                <td><?php echo $h(decreto_testo($b['decreto_bando'], $b['decreto_bando_data'])); ?></td><td class="text-center"><?php echo (int)$b['n_incarichi']; ?></td><td class="text-center"><?php echo (int)$b['n_firmate']; ?></td></tr>
        <?php endforeach; ?>
        </tbody></table></div></div>
<?php endif; ?>

<style>
/* Misure usate solo in questa pagina */
.ui-maxw-340 { max-width: 340px; }
.ui-minw-1250 { min-width: 1250px; }
.ui-minw-230 { min-width: 230px; }
.ui-minw-250 { min-width: 250px; }
.ui-minw-330 { min-width: 330px; }
.ui-w-110 { width: 110px; }
.ui-w-68 { width: 68px; }
.ui-w-70 { width: 70px; }
</style>
<?php require_once 'admin_footer.php'; ?>
