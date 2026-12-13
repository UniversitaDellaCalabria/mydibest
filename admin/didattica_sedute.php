<?php
// didattica_sedute.php - Sedute e verbali: consigli (referenti, componenti), sedute, presenze, pratiche con esiti e decisioni, verbale.
// Convocazione per email (facoltativa), estratti per gli studenti, verbale firmato in PAdES: inc/sedute.php.
// Scheda del pannello Didattica: si apre da didattica.php?tab=sedute (stesso indirizzo di sempre), mai direttamente.
// $fase = 'azioni': gestisce i POST della scheda (ognuno risponde con un rimando e termina); $fase = 'vista': la pagina.
if (!defined('DIDATTICA_PANNELLO')) { http_response_code(403); exit('Accesso negato.'); }

if ($fase === 'azioni') {
    // ── Consigli: dati, referenti (Ufficio didattico) e componenti (anche i referenti) ──
    if (isset($_POST['salva_consiglio']) && !$solo_ref) {
        $cid = (int)($_POST['consiglio_id'] ?? 0);
        $esito_c = \App\Core\App::per($conn)->get(\App\Didattica\ServizioConsigli::class)->salvaDaModulo($cid, $_POST);
        if ($esito_c['errore'] === 'nome') flash_set("Scrivi il nome del consiglio.", 'danger');
        else {
            $cid = $esito_c['id'];
            registra_log_audit($conn, "Consiglio salvato", ["Consiglio" => $esito_c['nome']]);
            flash_set("Consiglio salvato.");
        }
        admin_redirect("$base&tab=sedute&consiglio=$cid&r=" . time());
    }
    if (isset($_POST['aggiungi_persona_consiglio'])) {
        $cid = (int)($_POST['consiglio_id'] ?? 0); $ruolo_p = ($_POST['ruolo_persona'] ?? '') === 'referente' ? 'referente' : 'componente';
        if (!$puo_consiglio($cid) || ($ruolo_p === 'referente' && $solo_ref)) nega_accesso();
        $err = aggiungi_persona_consiglio($conn, $cid, $ruolo_p, (string)($_POST['persona_id'] ?? ''), (string)($_POST['qualifica'] ?? ''), (string)($_POST['nominativo'] ?? ''), (string)($_POST['email_persona'] ?? ''));
        if (!$err) registra_log_audit($conn, "Consiglio: " . $ruolo_p . " aggiunto", ["Consiglio" => $cid, "Persona" => $_POST['persona_id'] ?: ($_POST['nominativo'] ?? '')]);
        flash_set($err ?? ($ruolo_p === 'referente' ? "Referente aggiunto: entra nel pannello Didattica con le credenziali Unical e vede le sedute del consiglio." : "Componente aggiunto: lo trovi nelle presenze delle sedute."), $err ? 'danger' : 'success');
        admin_redirect("$base&tab=sedute&consiglio=$cid&r=" . time());
    }
    if (isset($_POST['togli_persona_consiglio'])) {
        $pid_c = (int)$_POST['togli_persona_consiglio'];
        $x = \App\Core\App::per($conn)->get(\App\Didattica\ServizioConsigli::class)->persona($pid_c);
        if (!$x || !$puo_consiglio((int)$x['consiglio_id']) || ($x['ruolo'] === 'referente' && $solo_ref)) nega_accesso();
        \App\Core\App::per($conn)->get(\App\Didattica\ServizioConsigli::class)->togliPersona($pid_c);
        registra_log_audit($conn, "Consiglio: persona tolta", ["Consiglio" => $x['consiglio_id'], "Persona" => $x['nominativo']]);
        flash_set($x['nominativo'] . " tolto dal consiglio (resta nelle sedute già registrate).", 'warning');
        admin_redirect("$base&tab=sedute&consiglio=" . (int)$x['consiglio_id'] . "&r=" . time());
    }
    if (isset($_POST['importa_componenti'])) {
        $cid = (int)($_POST['consiglio_id'] ?? 0); $da = (int)($_POST['da_consiglio'] ?? 0);
        if (!$puo_consiglio($cid)) nega_accesso();
        $n = importa_componenti_consiglio($conn, $da, $cid);
        registra_log_audit($conn, "Consiglio: componenti importati", ["Consiglio" => $cid, "Da" => $da, "Aggiunti" => $n]);
        flash_set($n ? "$n componenti importati: controlla gruppi e ordine." : "Nessun componente da importare (sono già tutti presenti).", $n ? 'success' : 'warning');
        admin_redirect("$base&tab=sedute&consiglio=$cid&r=" . time());
    }
    if (isset($_POST['salva_qualifiche'])) {
        $cid = (int)($_POST['consiglio_id'] ?? 0);
        if (!$puo_consiglio($cid)) nega_accesso();
        \App\Core\App::per($conn)->get(\App\Didattica\ServizioConsigli::class)->salvaQualifiche($cid, (array)($_POST['qualifica_p'] ?? []), (array)($_POST['ordine_p'] ?? []));
        flash_set("Gruppi e ordine dei componenti salvati.");
        admin_redirect("$base&tab=sedute&consiglio=$cid&r=" . time());
    }

    // ── Seduta: presenze, esiti e decisioni sulle pratiche ──
    if (isset($_POST['salva_presenze'])) {
        $sed = seduta_didattica($conn, (int)($_POST['seduta_id'] ?? 0));
        if (!$puo_seduta($sed)) nega_accesso();
        $n = salva_presenze_seduta($conn, $sed, array_map('strval', (array)($_POST['presenza'] ?? [])));
        registra_log_audit($conn, "Seduta: presenze salvate", ["Seduta" => $sed['id'], "Componenti" => $n]);
        flash_set("Presenze salvate ($n componenti): sono nel verbale.");
        admin_redirect("$base&tab=sedute&id=" . (int)$sed['id'] . "&r=" . time() . "#presenze");
    }
    if (isset($_POST['salva_punti'])) {
        $sed = seduta_didattica($conn, (int)($_POST['seduta_id'] ?? 0));
        if (!$puo_seduta($sed)) nega_accesso();
        $n = \App\Core\App::per($conn)->get(\App\Didattica\ServizioPuntiSeduta::class)->salva($sed, array_map('strval', (array)($_POST['testo'] ?? [])), array_map('strval', (array)($_POST['tipo'] ?? [])), array_map('strval', (array)($_POST['pratica_punto'] ?? [])));
        registra_log_audit($conn, "Seduta: testi dei punti salvati", ["Seduta" => $sed['id'], "Punti" => $n]);
        flash_set("Testi salvati ($n punti): sono nel verbale in Word.");
        admin_redirect("$base&tab=sedute&id=" . (int)$sed['id'] . "&passo=punti&r=" . time());
    }
    if (isset($_POST['salva_decisioni'])) {
        $id = (int)($_POST['pratica_id'] ?? 0); $p = pratica($conn, $id);
        $sed = $p && $p['seduta_id'] ? seduta_didattica($conn, (int)$p['seduta_id']) : null;
        if (!$puo_seduta($sed)) nega_accesso();
        $m = modulo_didattica($conn, (int)$p['modulo_id']); $tipo_d = decisione_modulo($m);
        $dec = $tipo_d !== '' ? leggi_decisioni_post($conn, $tipo_d, $_POST) : null;
        salva_decisioni_seduta($conn, $id, (string)($_POST['esito_seduta'] ?? ''), $dec, isset($_POST['delibera']) ? (string)$_POST['delibera'] : null);
        registra_log_audit($conn, "Seduta: decisioni sulla pratica", ["Pratica" => $p['codice'], "Esito" => $_POST['esito_seduta'] ?? '']);
        flash_set("Decisioni salvate per " . trim($p['cognome'] . ' ' . $p['nome']) . ".");
        admin_redirect("$base&tab=sedute&id=" . (int)$sed['id'] . "&r=" . time() . "#pr" . $id);
    }
    if (isset($_POST['applica_esiti'])) {
        $sed = seduta_didattica($conn, (int)($_POST['seduta_id'] ?? 0));
        if (!$puo_seduta($sed)) nega_accesso();
        [$na, $nr, $nn] = applica_esiti_seduta($conn, $sed, $uid, $autore_nome);
        registra_log_audit($conn, "Seduta: esiti applicati", ["Seduta" => $sed['id'], "Accolte" => $na, "Respinte" => $nr, "Rinviate" => $nn]);
        flash_set("Esiti applicati: $na accolte, $nr respinte (gli studenti ricevono l'email), $nn rinviate alla prossima seduta.");
        admin_redirect("$base&tab=sedute&id=" . (int)$sed['id'] . "&r=" . time());
    }
    // ── Convocazione per email (facoltativa, testo personalizzato) ──
    if (isset($_POST['invia_convocazione'])) {
        $sed = seduta_didattica($conn, (int)($_POST['seduta_id'] ?? 0));
        if (!$puo_seduta($sed)) nega_accesso();
        [$n, $senza, $err] = invia_convocazione($conn, $sed, (string)($_POST['conv_oggetto'] ?? ''), (string)($_POST['conv_testo'] ?? ''), !empty($_POST['conv_link']));
        if (!$err) registra_log_audit($conn, "Seduta: convocazione inviata", ["Seduta" => $sed['id'], "Email" => $n]);
        flash_set($err ?? "Convocazione inviata a $n componenti." . ($senza ? " $senza senza email: avvisali tu." : ''), $err ? 'danger' : 'success');
        admin_redirect("$base&tab=sedute&id=" . (int)$sed['id'] . "&r=" . time() . "#convocazione");
    }
    // ── Sollecito a mano a chi deve firmare il verbale ──
    if (isset($_POST['sollecita_verbale'])) {
        $sed = seduta_didattica($conn, (int)($_POST['seduta_id'] ?? 0));
        if (!$puo_seduta($sed)) nega_accesso();
        $err = sollecita_verbale_firma($conn, (int)$sed['id']);
        if (!$err) registra_log_audit($conn, "Seduta: sollecito della firma del verbale", ["Seduta" => $sed['id']]);
        flash_set($err ?? "Sollecito inviato: chi deve firmare riceve di nuovo l'email con il link.", $err ? 'warning' : 'success');
        admin_redirect("$base&tab=sedute&id=" . (int)$sed['id'] . "&r=" . time() . "#ps-firme");
    }
    // ── Verbale firmato in PAdES: PDF alla firma del segretario e del coordinatore ──
    if (isset($_POST['invia_verbale_firma']) || isset($_POST['carica_verbale_firmato'])) {
        $sed = seduta_didattica($conn, (int)($_POST['seduta_id'] ?? 0));
        if (!$puo_seduta($sed)) nega_accesso();
        $f = $_FILES['verbale_pdf'] ?? null;
        if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || $f['size'] > 30 * 1024 * 1024) $err = "Scegli il PDF (fino a 30 MB).";
        elseif (isset($_POST['invia_verbale_firma'])) $err = invia_verbale_alla_firma($conn, (int)$sed['id'], (string)file_get_contents($f['tmp_name']), (string)($_POST['segretario_email'] ?? ''), (string)($_POST['coordinatore_email'] ?? ''));
        else $err = registra_firma_verbale($conn, (int)$sed['id'], (string)file_get_contents($f['tmp_name']), 'caricata da ' . $autore_nome);
        if (!$err) registra_log_audit($conn, isset($_POST['invia_verbale_firma']) ? "Seduta: verbale inviato alla firma" : "Seduta: firma del verbale caricata", ["Seduta" => $sed['id']]);
        flash_set($err ?? (isset($_POST['invia_verbale_firma']) ? "Verbale inviato: il segretario riceve l'email per firmarlo, poi tocca al coordinatore." : "Firma registrata."), $err ? 'danger' : 'success');
        admin_redirect("$base&tab=sedute&id=" . (int)$sed['id'] . "&r=" . time() . "#ps-firme");
    }
    // ── Archivio verbali: importazione di PDF vecchi (una richiesta per gruppo di file: risponde in JSON) e modifica dei dati ──
    if (isset($_POST['importa_verbali'])) {
        while (ob_get_level() > 0) ob_end_clean();
        header('Content-Type: application/json; charset=utf-8');
        $cons_raw = (string)($_POST['consiglio_id'] ?? '0'); // «12» = consiglio, «o5» = altro organo
        $org_i = preg_match('/^o(\d+)$/', $cons_raw, $mo_i) ? (int)$mo_i[1] : 0;
        $cons_i = $org_i ? 0 : (int)$cons_raw;
        if ($org_i ? !$puo_didattica_tutto : ($cons_i ? !$puo_consiglio($cons_i) : !$puo_didattica_tutto)) { http_response_code(403); echo json_encode(['errore' => 'Scegli un consiglio che puoi gestire.']); exit; }
        if (function_exists('set_time_limit')) set_time_limit(180);
        $arch = \App\Core\App::per($conn)->get(\App\Didattica\ArchivioVerbali::class);
        $f_i = $_FILES['file'] ?? ['name' => [], 'tmp_name' => [], 'error' => []];
        $percorsi_i = array_map('strval', (array)($_POST['percorso'] ?? []));
        $aa_i = preg_match('#^\d{4}/\d{4}$#', (string)($_POST['anno_accademico'] ?? '')) ? (string)$_POST['anno_accademico'] : '';
        $ris_i = [];
        foreach ((array)$f_i['name'] as $k => $nome_i) {
            if (($f_i['error'][$k] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                $ris_i[] = ['esito' => 'errore', 'nome' => (string)$nome_i, 'messaggio' => in_array($f_i['error'][$k] ?? 0, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'troppo grande per il server' : 'caricamento non riuscito'];
                continue;
            }
            $ris_i[] = $arch->importa((string)$f_i['tmp_name'][$k], (string)$nome_i, $percorsi_i[$k] ?? (string)$nome_i, $cons_i ?: null, (string)($_POST['organo'] ?? ''), $aa_i, $org_i ?: null);
        }
        $n_ok = count(array_filter($ris_i, fn($r) => $r['esito'] === 'ok'));
        if ($n_ok) registra_log_audit($conn, "Archivio verbali: verbali importati", ["Verbali" => $n_ok, "Consiglio" => $cons_i, "Organo" => $org_i]);
        echo json_encode(['risultati' => $ris_i], JSON_UNESCAPED_UNICODE); exit;
    }
    // ── Archivio verbali: organi, cartelle sul NAS e scansione (solo Ufficio didattico) ──
    if (array_intersect(array_keys($_POST), ['scansiona_archivio', 'pausa_scansione', 'collega_automatico', 'salva_organo', 'elimina_organo', 'crea_organi_standard', 'cartella_consiglio', 'collega_cartella'])) {
        if (!$puo_didattica_tutto) nega_accesso();
        $app_o = \App\Core\App::per($conn);
        $org_s = $app_o->get(\App\Didattica\OrganiArchivio::class);
        $scan_s = $app_o->get(\App\Didattica\ScansioneArchivio::class);
        $url_a = "$base&tab=sedute&archivio=1";
        $riassunto = function (array $r): string {
            $t = $r['nuovi'] . ' nuovi, ' . $r['aggiornati'] . ' aggiornati, ' . $r['spostati'] . ' spostati, ' . $r['rimossi'] . ' tolti';
            if ($r['doppi']) $t .= ', ' . $r['doppi'] . ' già presenti';
            if ($r['restanti']) $t .= '. Ne restano ' . $r['restanti'] . ' da leggere: premi di nuovo «Scansiona ora» (o aspetta, il portale continua da solo)';
            return $t;
        };
        if (isset($_POST['scansiona_archivio'])) {
            if (function_exists('set_time_limit')) set_time_limit(280);
            $r = $scan_s->eseguiERicorda(60);
            registra_log_audit($conn, "Archivio verbali: scansione della cartella", ["Nuovi" => $r['nuovi'], "Aggiornati" => $r['aggiornati'], "Tolti" => $r['rimossi']]);
            flash_set('Scansione fatta: ' . $riassunto($r) . '.' . ($r['errori'] ? ' Ci sono ' . count($r['errori']) . ' problemi (sotto).' : ''), $r['errori'] ? 'warning' : 'success');
        } elseif (isset($_POST['pausa_scansione'])) {
            $scan_s->pausa((string)$_POST['pausa_scansione'] === '1');
            registra_log_audit($conn, (string)$_POST['pausa_scansione'] === '1' ? "Archivio verbali: scansione automatica sospesa" : "Archivio verbali: scansione automatica riattivata", []);
            flash_set((string)$_POST['pausa_scansione'] === '1' ? 'Scansione automatica sospesa: i PDF si leggono solo con «Scansiona ora».' : 'Scansione automatica riattivata (ogni ora).', 'success');
        } elseif (isset($_POST['collega_automatico'])) {
            $r_a = $app_o->get(\App\Didattica\ProposteCartelle::class)->applica();
            registra_log_audit($conn, "Archivio verbali: cartelle collegate in automatico", ["Collegate" => $r_a['collegate']]);
            flash_set('Collegate ' . $r_a['collegate'] . ' cartelle agli organi.' . ($r_a['problemi'] ? ' Problemi: ' . implode(' · ', $r_a['problemi']) : ' Ora controlla qui sotto, poi premi «Scansiona ora» quando vuoi leggere i PDF.'), $r_a['problemi'] ? 'warning' : 'success');
        } elseif (isset($_POST['salva_organo'])) {
            [$tp_o, $tn_o] = \App\Didattica\OrganiArchivio::risolviTipo((string)($_POST['tipo'] ?? 'altro'), (string)($_POST['tipo_nuovo'] ?? ''));
            $err = $org_s->salva((int)($_POST['id'] ?? 0), (string)($_POST['nome'] ?? ''), $tp_o, (string)($_POST['corso'] ?? ''), (string)($_POST['cartella'] ?? ''), $tn_o);
            if (!$err) registra_log_audit($conn, "Archivio verbali: organo salvato", ["Organo" => trim((string)$_POST['nome']), "Cartella" => \App\Didattica\OrganiArchivio::cartella((string)($_POST['cartella'] ?? ''))]);
            flash_set($err ?? 'Organo salvato.', $err ? 'danger' : 'success');
        } elseif (isset($_POST['elimina_organo'])) {
            $err = $org_s->elimina((int)$_POST['elimina_organo']);
            if (!$err) registra_log_audit($conn, "Archivio verbali: organo eliminato", ["Organo" => (int)$_POST['elimina_organo']]);
            flash_set($err ?? 'Organo eliminato.', $err ? 'warning' : 'success');
        } elseif (isset($_POST['crea_organi_standard'])) {
            $n = $org_s->creaStandard((string)($_POST['corso'] ?? ''), (string)($_POST['cartella_corso'] ?? ''));
            if ($n) registra_log_audit($conn, "Archivio verbali: organi standard creati", ["Corso" => trim((string)$_POST['corso']), "Organi" => $n]);
            flash_set($n ? "Creati $n organi (commissione didattica, gruppo di riesame, riunioni con gli studenti): controlla le cartelle qui sotto." : 'Scrivi il corso di studi (o gli organi di quel corso ci sono già).', $n ? 'success' : 'warning');
        } elseif (isset($_POST['cartella_consiglio'])) {
            $err = $org_s->cartellaConsiglio((int)$_POST['cartella_consiglio'], (string)($_POST['cartella'] ?? ''));
            if (!$err) registra_log_audit($conn, "Archivio verbali: cartella di un consiglio", ["Consiglio" => (int)$_POST['cartella_consiglio'], "Cartella" => (string)($_POST['cartella'] ?? '')]);
            flash_set($err ?? 'Cartella del consiglio salvata. Premi «Scansiona ora» per leggere i PDF.', $err ? 'danger' : 'success');
        } elseif (isset($_POST['collega_cartella'])) {
            $cart = \App\Didattica\OrganiArchivio::cartella((string)($_POST['cartella'] ?? ''));
            $sc = (string)($_POST['scelta'] ?? 'nuovo');
            if ($cart === '') $err = 'Cartella non valida.';
            elseif ($sc === '') $err = 'Scegli di quale organo sono i verbali di questa cartella (o «Un organo nuovo»).';
            elseif (preg_match('/^c(\d+)$/', $sc, $mc)) $err = $org_s->cartellaConsiglio((int)$mc[1], $cart);
            elseif (preg_match('/^o(\d+)$/', $sc, $mo2) && ($og = $org_s->perId((int)$mo2[1]))) $err = $org_s->salva((int)$og['id'], (string)$og['nome'], (string)$og['tipo'], (string)$og['corso'], $cart, (string)$og['tipo_nome']);
            else { [$tp_o, $tn_o] = \App\Didattica\OrganiArchivio::risolviTipo((string)($_POST['tipo'] ?? 'altro'), (string)($_POST['tipo_nuovo'] ?? '')); $corso_in = trim((string)($_POST['corso'] ?? ''));
                if ($corso_in === '' && ($mp = \App\Didattica\ScansioneArchivio::trova($scan_s->mappe(), dirname($cart) === '.' ? '' : dirname($cart)))) { // il corso è quello della cartella principale
                    $corso_in = $mp['organo_id'] ? (string)($org_s->perId((int)$mp['organo_id'])['corso'] ?? '') : (string)$mp['nome'];
                }
                $err = $org_s->salva(0, (string)($_POST['nome'] ?? '') !== '' ? (string)$_POST['nome'] : basename($cart), $tp_o, $corso_in, $cart, $tn_o); }
            if (!$err) {
                $r = $scan_s->eseguiERicorda(60);
                registra_log_audit($conn, "Archivio verbali: cartella collegata", ["Cartella" => $cart, "Nuovi" => $r['nuovi']]);
                flash_set('Cartella collegata: ' . $riassunto($r) . '.', 'success');
            } else flash_set($err, 'danger');
        }
        admin_redirect($url_a);
    }
    if (isset($_POST['salva_verbale_importato'])) {
        $id = (int)($_POST['id'] ?? 0);
        $imp = seduta_didattica($conn, $id);
        $cons_raw = (string)($_POST['consiglio_id'] ?? '0');
        $cons_n = preg_match('/^o\d+$/', $cons_raw) ? 0 : (int)$cons_raw;
        if (!$imp || $imp['origine'] !== 'importato' || !($imp['consiglio_id'] ? $puo_seduta($imp) : $puo_didattica_tutto) || ($cons_n ? !$puo_consiglio($cons_n) : !$puo_didattica_tutto)) nega_accesso();
        $arch = \App\Core\App::per($conn)->get(\App\Didattica\ArchivioVerbali::class);
        $err = $arch->salvaDati($id, $_POST, $consigli);
        $f_n = $_FILES['verbale_pdf'] ?? null;
        if (!$err && $f_n && ($f_n['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) $err = $arch->sostituisciFile($imp, (string)$f_n['tmp_name'], (string)$f_n['name']);
        if (!$err) registra_log_audit($conn, "Archivio verbali: verbale importato modificato", ["Seduta" => $id]);
        flash_set($err ?? "Verbale salvato.", $err ? 'danger' : 'success');
        admin_redirect("$base&tab=sedute&archivio=1" . ($err ? "&imp=$id" : ''));
    }
    if (isset($_POST['elimina_verbale_importato'])) {
        $id = (int)$_POST['elimina_verbale_importato'];
        $imp = seduta_didattica($conn, $id);
        if (!$imp || $imp['origine'] !== 'importato' || !($imp['consiglio_id'] ? $puo_seduta($imp) : $puo_didattica_tutto)) nega_accesso();
        if (!\App\Core\App::per($conn)->get(\App\Didattica\ArchivioVerbali::class)->elimina($imp)) {
            flash_set("Questo verbale viene dalla cartella dell'archivio sul NAS: per toglierlo elimina il file dalla cartella, sparisce da solo alla prossima scansione.", 'warning');
            admin_redirect("$base&tab=sedute&archivio=1");
        }
        registra_log_audit($conn, "Archivio verbali: verbale importato eliminato", ["Seduta" => $id]);
        flash_set("Verbale tolto dall'archivio.", 'warning');
        admin_redirect("$base&tab=sedute&archivio=1");
    }
    // ── Pagina pubblica dei verbali: accessi con password e pubblicazione dei singoli verbali (solo Ufficio didattico) ──
    if (array_intersect(array_keys($_POST), ['aggiungi_scaricatore_verbali', 'togli_scaricatore_verbali', 'crea_accesso_verbali', 'salva_accesso_verbali', 'nuova_password_verbali', 'stato_accesso_verbali', 'elimina_accesso_verbali', 'pubblica_verbale', 'ritira_verbale', 'pubblica_blocco', 'ritira_blocco'])) {
        if (!$puo_didattica_tutto) nega_accesso();
        $pubb = \App\Core\App::per($conn)->get(\App\Didattica\ServizioVerbaliPubblici::class);
        $rep_acc = \App\Core\App::per($conn)->get(\App\Didattica\AccessoVerbaliRepository::class);
        $url_acc = "$base&tab=sedute&accessi=1";
        $scade_p = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_POST['scade_il'] ?? '')) ? (string)$_POST['scade_il'] : null;
        // Chi può SCARICARE i verbali (accedendo con le credenziali di Ateneo): persone dell'anagrafe nell'ufficio «Download dei verbali»
        if (isset($_POST['aggiungi_scaricatore_verbali']) || isset($_POST['togli_scaricatore_verbali'])) {
            $uff_sv = \App\Core\App::per($conn)->get(\App\Uffici\ServizioUffici::class);
            $uff_scarico = $uff_sv->perChiave('verbali_scarico');
            if (!$uff_scarico) { flash_set("L'ufficio «Download dei verbali» non esiste ancora: apri una pagina del pannello per aggiornare il database.", 'danger'); admin_redirect($url_acc); }
            if (isset($_POST['aggiungi_scaricatore_verbali'])) {
                $err = $uff_sv->aggiungiDaAnagrafe((int)$uff_scarico['id'], (string)($_POST['persona_id'] ?? ''), 'Download dei verbali', []);
                if (!$err) registra_log_audit($conn, "Verbali pubblici: persona abilitata al download", ["Persona" => (string)($_POST['persona_id'] ?? '')]);
                flash_set($err ?? "Persona abilitata: accedendo con le credenziali di Ateneo potrà scaricare i verbali.", $err ? 'danger' : 'success');
            } else {
                $uff_sv->togliPersona((int)$_POST['togli_scaricatore_verbali']);
                registra_log_audit($conn, "Verbali pubblici: persona tolta dal download", ["Riga" => (int)$_POST['togli_scaricatore_verbali']]);
                flash_set("Persona tolta: non può più scaricare i verbali.", 'warning');
            }
            admin_redirect($url_acc . '#scaricatori');
        }
        if (isset($_POST['crea_accesso_verbali'])) {
            [$err, $nid, $pw] = $pubb->crea((string)($_POST['etichetta'] ?? ''), (string)($_POST['password'] ?? ''), $scade_p, (array)($_POST['consigli_ids'] ?? []), !empty($_POST['tutti']), $consigli, $autore_nome);
            if (!$err) { $_SESSION['verbali_nuova_password'] = [(int)$nid, $pw]; registra_log_audit($conn, "Verbali pubblici: accesso creato", ["Accesso" => trim((string)$_POST['etichetta'])]); }
            flash_set($err ?? "Accesso creato: copia subito la password, non si potrà rivedere.", $err ? 'danger' : 'success');
            admin_redirect($url_acc);
        }
        if (isset($_POST['salva_accesso_verbali'])) {
            $id = (int)($_POST['id'] ?? 0);
            $err = $pubb->aggiorna($id, (string)($_POST['etichetta'] ?? ''), $scade_p, (array)($_POST['consigli_ids'] ?? []), !empty($_POST['tutti']), $consigli);
            if (!$err) registra_log_audit($conn, "Verbali pubblici: accesso modificato", ["Accesso" => $id]);
            flash_set($err ?? "Accesso salvato.", $err ? 'danger' : 'success');
            admin_redirect($url_acc);
        }
        if (isset($_POST['nuova_password_verbali'])) {
            $id = (int)$_POST['nuova_password_verbali'];
            $pw = $pubb->nuovaPassword($id);
            if ($pw !== '') { $_SESSION['verbali_nuova_password'] = [$id, $pw]; registra_log_audit($conn, "Verbali pubblici: nuova password", ["Accesso" => $id]); }
            flash_set($pw !== '' ? "Nuova password creata: la vecchia non funziona più. Copiala subito." : "Accesso non trovato.", $pw !== '' ? 'success' : 'danger');
            admin_redirect($url_acc);
        }
        if (isset($_POST['stato_accesso_verbali'])) {
            $id = (int)$_POST['stato_accesso_verbali'];
            $rep_acc->imposta($id, !empty($_POST['attiva']));
            registra_log_audit($conn, !empty($_POST['attiva']) ? "Verbali pubblici: accesso riattivato" : "Verbali pubblici: accesso revocato", ["Accesso" => $id]);
            flash_set(!empty($_POST['attiva']) ? "Accesso riattivato." : "Accesso revocato: chi ha la password non entra più.", !empty($_POST['attiva']) ? 'success' : 'warning');
            admin_redirect($url_acc);
        }
        if (isset($_POST['elimina_accesso_verbali'])) {
            $rep_acc->elimina((int)$_POST['elimina_accesso_verbali']);
            registra_log_audit($conn, "Verbali pubblici: accesso eliminato", ["Accesso" => (int)$_POST['elimina_accesso_verbali']]);
            flash_set("Accesso eliminato.", 'warning');
            admin_redirect($url_acc);
        }
        // pubblicazione o ritiro di più verbali insieme (versione originale, con la conferma sui dati personali)
        if (isset($_POST['pubblica_blocco']) || isset($_POST['ritira_blocco'])) {
            parse_str((string)($_POST['torna'] ?? ''), $q_torna);
            $url_torna = "$base&tab=sedute&archivio=1" . ($q_torna ? '&' . http_build_query(array_diff_key($q_torna, array_flip(['p_id', 'tab', 'archivio', 'r']))) : '');
            $ids_b = array_slice(array_values(array_unique(array_filter(array_map('intval', (array)($_POST['ids'] ?? []))))), 0, 500);
            $ritira_b = isset($_POST['ritira_blocco']);
            if (!$ids_b) { flash_set('Seleziona almeno un verbale.', 'warning'); admin_redirect($url_torna); }
            if (!$ritira_b && empty($_POST['conferma_blocco'])) { flash_set('Per pubblicare conferma di aver verificato che i verbali non contengono dati personali degli studenti.', 'danger'); admin_redirect($url_torna); }
            $n_ok = 0; $n_ko = 0; $primo_err = '';
            foreach ($ids_b as $id_b) {
                $sb = seduta_didattica($conn, $id_b);
                if (!$sb) continue;
                if ($ritira_b) { if ((int)$sb['pubblicabile']) { $pubb->ritira($sb); $n_ok++; } continue; }
                $e_b = $pubb->pubblica($sb, 'integrale', true, null, $autore_nome);
                if ($e_b === null) $n_ok++; else { $n_ko++; $primo_err = $primo_err ?: $e_b; }
            }
            registra_log_audit($conn, $ritira_b ? "Verbali pubblici: verbali ritirati in blocco" : "Verbali pubblici: verbali pubblicati in blocco", ["Verbali" => $n_ok, "Non riusciti" => $n_ko]);
            flash_set(($ritira_b ? "Ritirati dalla pagina pubblica: $n_ok verbali." : "Pubblicati nella pagina dei verbali: $n_ok.") . ($n_ko ? " Non riusciti: $n_ko ($primo_err)" : ''), $n_ko ? 'warning' : 'success');
            admin_redirect($url_torna);
        }
        if (isset($_POST['pubblica_verbale']) || isset($_POST['ritira_verbale'])) {
            $id = (int)($_POST['pubblica_verbale'] ?? $_POST['ritira_verbale']);
            $sp = seduta_didattica($conn, $id);
            if (!$sp) nega_accesso();
            if (isset($_POST['ritira_verbale'])) {
                $pubb->ritira($sp);
                registra_log_audit($conn, "Verbali pubblici: verbale ritirato", ["Seduta" => $id]);
                flash_set("Verbale ritirato dalla pagina pubblica.", 'warning');
                admin_redirect("$base&tab=sedute&archivio=1");
            }
            $f_p = $_FILES['pdf_omissis'] ?? null;
            $err = $pubb->pubblica($sp, ($_POST['modo'] ?? '') === 'omissis' ? 'omissis' : 'integrale', !empty($_POST['conferma']), $f_p && ($f_p['error'] ?? 1) === UPLOAD_ERR_OK ? (string)$f_p['tmp_name'] : null, $autore_nome);
            if (!$err) registra_log_audit($conn, "Verbali pubblici: verbale pubblicato", ["Seduta" => $id, "Modo" => $_POST['modo'] ?? 'integrale']);
            flash_set($err ?? "Verbale pubblicato: chi ha un accesso valido per questo consiglio lo trova nella pagina dei verbali.", $err ? 'danger' : 'success');
            admin_redirect($err ? "$base&tab=sedute&archivio=1&pub=$id" : "$base&tab=sedute&archivio=1");
        }
    }
    // ── Sedute ──
    if (isset($_POST['salva_seduta'])) {
        $id = (int)($_POST['seduta_id'] ?? 0);
        $f = \App\Core\App::per($conn)->get(\App\Didattica\ServizioSedute::class)->campiDaModulo($_POST, $consigli);
        $data = $f['data']; $cons_s = $f['consiglio_id'];
        if ($id && !$puo_seduta(seduta_didattica($conn, $id)) && !$puo_didattica_tutto) nega_accesso();
        if ($solo_ref && !in_array((int)$cons_s, $consigli_referente, true)) nega_accesso();
        if ($f['organo'] === '' && $cons_s) $f['organo'] = $consigli[$cons_s]['nome'];
        if ($f['organo'] === '') { flash_set("Indica l'organo (es. Consiglio del Corso di Laurea in …).", 'danger'); admin_redirect("$base&tab=sedute&" . ($id ? "modifica=$id" : "nuova=1")); }
        $id = \App\Core\App::per($conn)->get(\App\Didattica\ServizioSedute::class)->salva($id, $f);
        registra_log_audit($conn, "Seduta del Consiglio salvata", ["Organo" => $f['organo'], "Data" => $data]);
        flash_set($cons_s ? "Seduta salvata: segna le presenze, porta le pratiche e scarica il verbale." : "Seduta salvata: ora porta le pratiche e scarica il verbale.");
        admin_redirect("$base&tab=sedute&id=$id");
    }
    if (isset($_POST['elimina_seduta'])) {
        $id = (int)$_POST['elimina_seduta'];
        if (!$puo_seduta(seduta_didattica($conn, $id))) nega_accesso();
        \App\Core\App::per($conn)->get(\App\Didattica\ServizioSedute::class)->elimina($id);
        flash_set("Seduta eliminata (le pratiche restano, senza seduta).", 'warning');
        admin_redirect("$base&tab=sedute");
    }

    return;
}
?>
<?php
    $sel = !empty($_GET['id']) ? seduta_didattica($conn, (int)$_GET['id']) : null;
    if ($sel && !$puo_seduta($sel)) $sel = null;
    $mod_s = !empty($_GET['modifica']) ? seduta_didattica($conn, (int)$_GET['modifica']) : null;
    if ($mod_s && !$puo_seduta($mod_s) && !$puo_didattica_tutto) $mod_s = null;
    $cons_sel = isset($_GET['consiglio']) ? ((int)$_GET['consiglio'] ? consiglio_didattica($conn, (int)$_GET['consiglio']) : ['id' => 0, 'nome' => '', 'corsi' => '[]', 'coordinatore' => '', 'segretario' => '', 'luogo' => '', 'odg' => '', 'attivo' => 1, 'ordine' => count($consigli) + 1]) : null;
    if ($cons_sel && ((int)$cons_sel['id'] ? !$puo_consiglio((int)$cons_sel['id']) : $solo_ref)) $cons_sel = null;
    $consigli_vis = array_filter($consigli, fn($c) => $puo_consiglio((int)$c['id']));
    if (!empty($_GET['accessi']) && $puo_didattica_tutto):
        require __DIR__ . '/didattica_accessi.php';
    elseif (!empty($_GET['archivio'])):
        require __DIR__ . '/didattica_archivio.php';
    elseif ($cons_sel):
        // ── Consiglio: dati (Ufficio didattico), referenti (Ufficio didattico), componenti (anche i referenti) ──
        $cid = (int)$cons_sel['id'];
        $referenti = $cid ? persone_consiglio($conn, $cid, 'referente') : [];
        $componenti = $cid ? persone_consiglio($conn, $cid) : [];
        $corsi_c = json_decode((string)$cons_sel['corsi'], true) ?: [];
        $qualifiche = array_values(array_unique(array_merge(QUALIFICHE_CONSIGLIO, array_filter(array_column($componenti, 'qualifica')))));
?>
    <nav class="small mb-2"><a href="<?php echo $base; ?>&amp;tab=sedute" class="text-decoration-none"><i class="fa fa-arrow-left me-1" aria-hidden="true"></i>Sedute e consigli</a></nav>
    <style>
    .dd-chip { display: inline-flex; align-items: center; gap: 4px; background: var(--dibest-neutro-sfondo); border-radius: 999px; padding: 2px 10px; font-size: .75rem; color: #334155; }
    .dd-gruppo th { background: #eff6ff !important; color: var(--dibest-blu-testo); font-size: .7rem; text-transform: uppercase; letter-spacing: .03em; }
    </style>
    <?php if ($cid): $sed_c = array_values(array_filter($sedute, fn($x) => (int)$x['consiglio_id'] === $cid)); ?>
    <div class="card border-0 shadow-sm mb-3 ui-bsx-4-blu"><div class="card-body">
        <div class="d-flex flex-wrap gap-2 align-items-start">
            <div class="flex-grow-1 ui-minw-260">
                <h5 class="fw-bold mb-2"><i class="fa fa-landmark me-1 text-primary" aria-hidden="true"></i><?php echo $h($cons_sel['nome']); ?><?php echo (int)$cons_sel['attivo'] ? '' : ' <span class="badge bg-secondary">non attivo</span>'; ?></h5>
                <div class="d-flex flex-wrap gap-1">
                    <span class="dd-chip"><i class="fa fa-user-tie" aria-hidden="true"></i>Coordinatore: <?php echo $h($cons_sel['coordinatore'] ?: '—'); ?></span>
                    <span class="dd-chip"><i class="fa fa-pen" aria-hidden="true"></i>Segretario: <?php echo $h($cons_sel['segretario'] ?: '—'); ?></span>
                    <?php if ($cons_sel['luogo'] !== ''): ?><span class="dd-chip"><i class="fa fa-location-dot" aria-hidden="true"></i><?php echo $h($cons_sel['luogo']); ?></span><?php endif; ?>
                    <span class="dd-chip"><i class="fa fa-graduation-cap" aria-hidden="true"></i><?php echo count($corsi_c); ?> corsi di studio</span>
                    <span class="dd-chip"><i class="fa fa-calendar" aria-hidden="true"></i><?php echo count($sed_c); ?> sedute</span>
                </div>
            </div>
            <a class="btn btn-sm btn-primary fw-bold" href="<?php echo $base; ?>&amp;tab=sedute&amp;nuova=1&amp;consiglio_id=<?php echo $cid; ?>"><i class="fa fa-plus me-1" aria-hidden="true"></i>Nuova seduta</a>
        </div>
    </div></div>
    <?php endif; ?>
    <?php if (!$solo_ref): ?>
    <details class="card border-0 shadow-sm mb-3"<?php echo $cid ? '' : ' open'; ?>>
        <summary class="card-header bg-white fw-bold small ui-cursore-pointer"><i class="fa fa-sliders me-1 text-primary" aria-hidden="true"></i><?php echo $cid ? 'Dati del consiglio (nome, coordinatore, segretario, corsi, ordine del giorno)' : 'Nuovo consiglio'; ?></summary>
        <form method="POST" class="card-body">
        <?php csrf_field(); ?><input type="hidden" name="consiglio_id" value="<?php echo $cid; ?>">
        <div class="row g-2">
            <div class="col-md-10"><label class="form-label small fw-bold" for="cNome">Nome del consiglio (organo nel verbale) <span class="text-danger">*</span></label><input class="form-control" id="cNome" name="c_nome" value="<?php echo $h($cons_sel['nome']); ?>" required maxlength="500"></div>
            <div class="col-md-1"><label class="form-label small fw-bold" for="cOrd">Ordine</label><input type="number" class="form-control" id="cOrd" name="c_ordine" value="<?php echo (int)$cons_sel['ordine']; ?>"></div>
            <div class="col-md-1 d-flex align-items-end"><label class="form-check"><input class="form-check-input" type="checkbox" name="c_attivo" value="1"<?php echo (int)$cons_sel['attivo'] ? ' checked' : ''; ?>> attivo</label></div>
            <div class="col-md-4"><label class="form-label small fw-bold" for="cCoo">Coordinatore</label><input class="form-control form-control-sm" id="cCoo" name="c_coordinatore" value="<?php echo $h($cons_sel['coordinatore']); ?>" placeholder="Prof. …" maxlength="200"></div>
            <div class="col-md-4"><label class="form-label small fw-bold" for="cSeg">Segretario verbalizzante</label><input class="form-control form-control-sm" id="cSeg" name="c_segretario" value="<?php echo $h($cons_sel['segretario']); ?>" placeholder="la Dott.ssa …" maxlength="200"></div>
            <div class="col-md-4"><label class="form-label small fw-bold" for="cLuo">Luogo abituale</label><input class="form-control form-control-sm" id="cLuo" name="c_luogo" value="<?php echo $h($cons_sel['luogo']); ?>" maxlength="255"></div>
            <div class="col-md-6"><label class="form-label small fw-bold" for="cCorsi">Corsi di studio del consiglio</label>
                <select class="form-select form-select-sm" id="cCorsi" name="c_corsi[]" multiple size="5"><?php foreach (scelte_anagrafe_didattica($conn, 'corso_studio') as $g => $cc): ?><optgroup label="<?php echo $h($g); ?>"><?php foreach ($cc as $c): ?><option<?php echo in_array($c, $corsi_c, true) ? ' selected' : ''; ?>><?php echo $h($c); ?></option><?php endforeach; ?></optgroup><?php endforeach; ?></select>
                <div class="form-text">Con Ctrl se ne scelgono più d'uno: le pratiche di questi corsi vengono proposte per le sedute del consiglio.</div></div>
            <div class="col-md-6"><label class="form-label small fw-bold" for="cOdg">Ordine del giorno proposto</label><textarea class="form-control form-control-sm" id="cOdg" name="c_odg" rows="5" placeholder="Comunicazioni&#10;Pratiche studenti&#10;Varie ed eventuali"><?php echo $h($cons_sel['odg']); ?></textarea></div>
        </div>
        <button type="submit" name="salva_consiglio" value="1" class="btn btn-sm btn-primary fw-bold mt-2"><i class="fa fa-save me-1" aria-hidden="true"></i>Salva il consiglio</button>
        </form>
    </details>
    <?php endif; ?>
    <?php if ($cid):
        $altri = array_filter($consigli_vis, fn($c) => (int)$c['id'] !== $cid && persone_consiglio($conn, (int)$c['id'])); ?>
    <div class="row g-3">
        <div class="col-lg-8">
            <div class="card border-0 shadow-sm"><div class="card-body">
                <div class="d-flex flex-wrap gap-2 align-items-center mb-1">
                    <h6 class="fw-bold mb-0"><i class="fa fa-users me-1 text-primary" aria-hidden="true"></i>Componenti (<?php echo count($componenti); ?>)</h6>
                    <span class="small text-secondary ms-auto">In ogni seduta si segna solo presente / assente giustificato / ingiustificato.</span>
                </div>
                <?php if ($componenti): ?>
                <form method="POST"><?php csrf_field(); ?><input type="hidden" name="consiglio_id" value="<?php echo $cid; ?>">
                    <datalist id="dlQual"><?php foreach ($qualifiche as $q): ?><option value="<?php echo $h($q); ?>"><?php endforeach; ?></datalist>
                    <div class="table-responsive ui-maxh-560 ui-ov-auto"><table class="table table-sm table-hover align-middle small mb-2">
                        <thead class="table-light ui-pos-sticky ui-top-0 ui-z-1"><tr><th>Componente</th><th class="ui-w-36p">Gruppo nel verbale</th><th class="ui-w-72">Ordine</th><th class="ui-w-36"></th></tr></thead><tbody>
                        <?php $g_corr = null; foreach ($componenti as $x): if ($x['qualifica'] !== $g_corr): $g_corr = $x['qualifica']; ?>
                            <tr class="dd-gruppo"><th colspan="4"><?php echo $h($g_corr ?: 'Senza gruppo'); ?></th></tr>
                        <?php endif; ?>
                            <tr><td><strong><?php echo $h($x['nominativo']); ?></strong><?php echo $x['persona_id'] ? ' <i class="fa fa-address-book text-secondary" title="dall\'anagrafe" aria-hidden="true"></i>' : ''; ?><div class="text-secondary"><?php echo $h($x['email'] ?: 'senza email: non riceve la convocazione'); ?></div></td>
                                <td><input class="form-control form-control-sm" name="qualifica_p[<?php echo (int)$x['id']; ?>]" value="<?php echo $h($x['qualifica']); ?>" list="dlQual" aria-label="Gruppo di <?php echo $h($x['nominativo']); ?>"></td>
                                <td><input type="number" class="form-control form-control-sm" name="ordine_p[<?php echo (int)$x['id']; ?>]" value="<?php echo (int)$x['ordine']; ?>" aria-label="Ordine"></td>
                                <td><button type="submit" name="togli_persona_consiglio" value="<?php echo (int)$x['id']; ?>" class="btn btn-sm btn-link text-danger p-0" data-confirm="Togliere <?php echo $h($x['nominativo']); ?> dai componenti?" aria-label="Togli"><i class="fa fa-user-minus" aria-hidden="true"></i></button></td></tr>
                        <?php endforeach; ?>
                        </tbody></table></div>
                    <button type="submit" name="salva_qualifiche" value="1" class="btn btn-sm btn-outline-primary"><i class="fa fa-save me-1" aria-hidden="true"></i>Salva gruppi e ordine</button>
                </form>
                <?php else: ?>
                    <div class="text-center text-secondary small py-4"><i class="fa fa-users fa-2x mb-2 d-block" aria-hidden="true"></i>Nessun componente: aggiungili dall'anagrafe, a mano o importali da un altro consiglio.</div>
                <?php endif; ?>
            </div></div>
        </div>
        <div class="col-lg-4">
            <div class="card border-0 shadow-sm mb-3"><div class="card-body">
                <h6 class="fw-bold"><i class="fa fa-user-plus me-1 text-success" aria-hidden="true"></i>Aggiungi componenti</h6>
                <ul class="nav nav-tabs small mb-2" role="tablist">
                    <li class="nav-item" role="presentation"><button class="nav-link active py-1 px-2" data-bs-toggle="tab" data-bs-target="#agAn" type="button" role="tab">Anagrafe</button></li>
                    <li class="nav-item" role="presentation"><button class="nav-link py-1 px-2" data-bs-toggle="tab" data-bs-target="#agMano" type="button" role="tab">A mano</button></li>
                    <li class="nav-item" role="presentation"><button class="nav-link py-1 px-2" data-bs-toggle="tab" data-bs-target="#agImp" type="button" role="tab">Da un altro consiglio</button></li>
                </ul>
                <div class="tab-content">
                    <div class="tab-pane fade show active" id="agAn" role="tabpanel">
                        <form method="POST" class="dd-scelta-persona"><?php csrf_field(); ?><input type="hidden" name="consiglio_id" value="<?php echo $cid; ?>"><input type="hidden" name="ruolo_persona" value="componente"><input type="hidden" name="persona_id" value="">
                            <input type="hidden" name="aggiungi_persona_consiglio" value="1">
                            <label class="form-label small fw-bold mb-0" for="qualAn">Gruppo (vuoto = dal ruolo dell'anagrafe)</label>
                            <input class="form-control form-control-sm mb-1" id="qualAn" name="qualifica" list="dlQual2" placeholder="es. Professori associati">
                            <datalist id="dlQual2"><?php foreach ($qualifiche as $q): ?><option value="<?php echo $h($q); ?>"><?php endforeach; ?></datalist>
                            <?php echo html_ricerca_personale($conn, 'Aggiungi'); ?>
                        </form>
                    </div>
                    <div class="tab-pane fade" id="agMano" role="tabpanel">
                        <form method="POST"><?php csrf_field(); ?><input type="hidden" name="consiglio_id" value="<?php echo $cid; ?>"><input type="hidden" name="ruolo_persona" value="componente">
                            <div class="small text-secondary mb-1">Chi non è nell'anagrafe (es. rappresentanti degli studenti).</div>
                            <input class="form-control form-control-sm mb-1" name="nominativo" placeholder="Cognome e nome" maxlength="200" aria-label="Cognome e nome">
                            <input class="form-control form-control-sm mb-1" name="email_persona" type="email" placeholder="Email (per la convocazione)" aria-label="Email">
                            <input class="form-control form-control-sm mb-2" name="qualifica" list="dlQual2" value="Rappresentanti degli studenti" aria-label="Gruppo nel verbale">
                            <button type="submit" name="aggiungi_persona_consiglio" value="1" class="btn btn-sm btn-success fw-bold"><i class="fa fa-plus me-1" aria-hidden="true"></i>Aggiungi</button>
                        </form>
                    </div>
                    <div class="tab-pane fade" id="agImp" role="tabpanel">
                        <form method="POST"><?php csrf_field(); ?><input type="hidden" name="consiglio_id" value="<?php echo $cid; ?>">
                            <div class="small text-secondary mb-1">Copia i componenti di un altro consiglio con il loro gruppo: chi c'è già non si duplica.</div>
                            <?php if ($altri): ?>
                            <select class="form-select form-select-sm mb-2" name="da_consiglio" aria-label="Consiglio da cui importare">
                                <?php foreach ($altri as $c): ?><option value="<?php echo (int)$c['id']; ?>"><?php echo $h(mb_strimwidth($c['nome'], 0, 90, '…')); ?> (<?php echo count(persone_consiglio($conn, (int)$c['id'])); ?>)</option><?php endforeach; ?></select>
                            <button type="submit" name="importa_componenti" value="1" class="btn btn-sm btn-outline-primary fw-bold"><i class="fa fa-file-import me-1" aria-hidden="true"></i>Importa componenti</button>
                            <?php else: ?><p class="small text-muted mb-0">Nessun altro consiglio con componenti.</p><?php endif; ?>
                        </form>
                    </div>
                </div>
            </div></div>
            <div class="card border-0 shadow-sm"><div class="card-body">
                <h6 class="fw-bold"><i class="fa fa-user-shield me-1 text-success" aria-hidden="true"></i>Referenti (<?php echo count($referenti); ?>)</h6>
                <p class="small text-secondary mb-2">Entrano nel pannello con le credenziali Unical e gestiscono solo le sedute di questo consiglio.</p>
                <?php foreach ($referenti as $x): ?>
                    <form method="POST" class="d-flex align-items-center gap-2 small border-bottom py-1"><?php csrf_field(); ?>
                        <i class="fa fa-circle-user text-success" aria-hidden="true"></i>
                        <span class="flex-grow-1"><strong><?php echo $h($x['nominativo']); ?></strong><span class="d-block text-secondary"><?php echo $h($x['email']); ?></span></span>
                        <?php if (!$solo_ref): ?><button type="submit" name="togli_persona_consiglio" value="<?php echo (int)$x['id']; ?>" class="btn btn-sm btn-link text-danger p-0" data-confirm="Togliere <?php echo $h($x['nominativo']); ?> dai referenti?" aria-label="Togli"><i class="fa fa-user-minus" aria-hidden="true"></i></button><?php endif; ?>
                    </form>
                <?php endforeach; ?>
                <?php if (!$referenti): ?><p class="small text-muted">Nessun referente.</p><?php endif; ?>
                <?php if (!$solo_ref): ?>
                <form method="POST" class="mt-2 dd-scelta-persona"><?php csrf_field(); ?><input type="hidden" name="consiglio_id" value="<?php echo $cid; ?>"><input type="hidden" name="ruolo_persona" value="referente"><input type="hidden" name="persona_id" value="">
                    <input type="hidden" name="aggiungi_persona_consiglio" value="1">
                    <?php echo html_ricerca_personale($conn, 'Referente'); ?>
                </form>
                <?php endif; ?>
            </div></div>
        </div>
    </div>
    <script nonce="<?php echo csp_nonce(); ?>">
    // Persona scelta dall'anagrafe: si salva subito (referente o componente del consiglio)
    document.querySelectorAll('.dd-scelta-persona').forEach(function (f) {
        f.addEventListener('persona-scelta', function (e) { f.querySelector('[name=persona_id]').value = e.detail.id; f.submit(); });
        f.addEventListener('submit', function (e) { if (!f.querySelector('[name=persona_id]').value) e.preventDefault(); });
    });
    </script>
    <?php endif; ?>

<?php elseif ($mod_s || !empty($_GET['nuova'])):
        // Nuova seduta: dati ripresi dal consiglio scelto e dall'ultima seduta dello stesso consiglio
        $cons_new = (int)($_GET['consiglio_id'] ?? 0);
        if ($solo_ref && !in_array($cons_new, $consigli_referente, true)) $cons_new = (int)($consigli_referente[0] ?? 0);
        $ult = null;
        foreach ($sedute as $x) if (!$cons_new || (int)$x['consiglio_id'] === $cons_new) { $ult = $x; break; }
        $cc = $cons_new ? ($consigli[$cons_new] ?? null) : null;
        $f = $mod_s ?: ['id' => 0, 'consiglio_id' => $cons_new, 'organo' => $cc['nome'] ?? ($ult['organo'] ?? ''), 'anno_accademico' => anno_accademico_corrente() . '/' . (anno_accademico_corrente() + 1), 'data' => '', 'ora_inizio' => '', 'ora_fine' => '',
                        'luogo' => ($cc['luogo'] ?? '') ?: ($ult['luogo'] ?? ''), 'odg' => ($cc['odg'] ?? '') ?: ($ult['odg'] ?? "Comunicazioni\nPratiche studenti\nVarie ed eventuali"), 'presenze' => $cc ? '' : ($ult['presenze'] ?? ''),
                        'segretario' => ($cc['segretario'] ?? '') ?: ($ult['segretario'] ?? ''), 'coordinatore' => ($cc['coordinatore'] ?? '') ?: ($ult['coordinatore'] ?? ''),
                        'numero_verbale' => (string)(1 + count(array_filter($sedute, fn($x) => $cons_new && (int)$x['consiglio_id'] === $cons_new && $x['anno_accademico'] === anno_accademico_corrente() . '/' . (anno_accademico_corrente() + 1))))];
        $organi = array_values(array_unique(array_filter(array_column($sedute, 'organo'))));
?>
    <form method="POST" class="card border-0 shadow-sm"><div class="card-body">
        <?php csrf_field(); ?><input type="hidden" name="seduta_id" value="<?php echo (int)$f['id']; ?>">
        <h5 class="fw-bold mb-1"><?php echo $f['id'] ? 'Modifica seduta' : 'Nuova seduta del Consiglio'; ?></h5>
        <?php if (!$f['id'] && ($cc || $ult)): ?><p class="small text-secondary">Ho ripreso organo, luogo, ordine del giorno, coordinatore e segretario <?php echo $cc ? 'dal consiglio' : "dall'ultima seduta"; ?>: aggiorna quello che cambia.</p><?php endif; ?>
        <div class="row g-2">
            <div class="col-md-12"><label class="form-label small fw-bold" for="sCons">Consiglio</label>
                <select class="form-select" id="sCons" name="consiglio_id" <?php echo (int)$f['id'] ? '' : 'data-vai="' . htmlspecialchars($base . '&tab=sedute&nuova=1&consiglio_id=') . '"'; ?>>
                    <?php if (!$solo_ref): ?><option value="0">— nessuno (presenze scritte a mano) —</option><?php endif; ?>
                    <?php foreach ($consigli_vis as $k => $c): if (!(int)$c['attivo'] && (int)$f['consiglio_id'] !== $k) continue; ?><option value="<?php echo $k; ?>"<?php echo (int)$f['consiglio_id'] === $k ? ' selected' : ''; ?>><?php echo $h(mb_strimwidth($c['nome'], 0, 150, '…')); ?></option><?php endforeach; ?></select>
                <div class="form-text">Con il consiglio le presenze si segnano per componente (presente / assente giustificato / ingiustificato) e finiscono nel verbale.</div></div>
            <div class="col-md-9"><label class="form-label small fw-bold" for="sOrg">Organo <span class="text-danger">*</span></label><input type="text" class="form-control" id="sOrg" name="organo" value="<?php echo $h($f['organo']); ?>" list="sOrgList" required maxlength="500" placeholder="Consiglio del Corso di Laurea in …">
                <datalist id="sOrgList"><?php foreach ($organi as $o): ?><option value="<?php echo $h($o); ?>"><?php endforeach; ?></datalist></div>
            <div class="col-md-3"><label class="form-label small fw-bold" for="sAa">Anno accademico</label><select class="form-select" id="sAa" name="anno_accademico"><?php foreach (anni_accademici_scelta() as $a): ?><option<?php echo $a === $f['anno_accademico'] ? ' selected' : ''; ?>><?php echo $a; ?></option><?php endforeach; ?></select></div>
            <div class="col-md-3"><label class="form-label small fw-bold" for="sData">Data</label><input type="date" class="form-control" id="sData" name="data" value="<?php echo $h($f['data']); ?>"></div>
            <div class="col-md-2"><label class="form-label small fw-bold" for="sOi">Ora di inizio</label><input type="time" class="form-control" id="sOi" name="ora_inizio" value="<?php echo $h($f['ora_inizio']); ?>"></div>
            <div class="col-md-2"><label class="form-label small fw-bold" for="sOf">Ora di fine</label><input type="time" class="form-control" id="sOf" name="ora_fine" value="<?php echo $h($f['ora_fine']); ?>"></div>
            <div class="col-md-5"><label class="form-label small fw-bold" for="sLuogo">Luogo</label><input type="text" class="form-control" id="sLuogo" name="luogo" value="<?php echo $h($f['luogo']); ?>" placeholder="l'aula L3 del cubo 4A" maxlength="255"></div>
            <div class="col-md-6"><label class="form-label small fw-bold" for="sOdg">Ordine del giorno</label><textarea class="form-control" id="sOdg" name="odg" rows="10"><?php echo $h($f['odg']); ?></textarea>
                <div class="form-text">Un punto per riga. Ogni punto ha poi il suo testo nel passo «Cosa è stato detto»; le pratiche vanno nel punto che contiene la parola «pratiche».</div></div>
            <div class="col-md-6"<?php echo (int)$f['consiglio_id'] ? ' hidden' : ''; ?>><label class="form-label small fw-bold" for="sPres">Presenze (senza consiglio)</label><textarea class="form-control font-monospace ui-fs-80" id="sPres" name="presenze" rows="10" placeholder="Professori Ordinari e Associati&#10;Prof. Rossi Mario (Coordinatore) | PRESENTE&#10;Prof.ssa Bianchi Anna | GIUSTIFICATA"><?php echo $h($f['presenze']); ?></textarea>
                <div class="form-text">Una riga per persona: <code>Nome | PRESENTE</code> (o ASSENTE, GIUSTIFICATO). Le righe senza «|» diventano titoli di gruppo.</div></div>
            <div class="col-md-4"><label class="form-label small fw-bold" for="sSeg">Segretario verbalizzante</label><input type="text" class="form-control" id="sSeg" name="segretario" value="<?php echo $h($f['segretario']); ?>" placeholder="la Dott.ssa …" maxlength="200"></div>
            <div class="col-md-4"><label class="form-label small fw-bold" for="sCoo">Coordinatore</label><input type="text" class="form-control" id="sCoo" name="coordinatore" value="<?php echo $h($f['coordinatore']); ?>" placeholder="Prof. …" maxlength="200"></div>
            <div class="col-md-4"><label class="form-label small fw-bold" for="sNum">Verbale n.</label><input type="text" class="form-control" id="sNum" name="numero_verbale" value="<?php echo $h($f['numero_verbale'] ?? ''); ?>" maxlength="10" placeholder="8">
                <div class="form-text">Compare in alto a ogni pagina del Word: «Verbale n. 8 – 07 settembre 2026».</div></div>
        </div>
        <div class="mt-3 d-flex gap-2">
            <button type="submit" name="salva_seduta" value="1" class="btn btn-primary fw-bold"><i class="fa fa-save me-1" aria-hidden="true"></i>Salva</button>
            <a href="<?php echo $base; ?>&amp;tab=sedute<?php echo $f['id'] ? '&amp;id=' . (int)$f['id'] : ''; ?>" class="btn btn-outline-secondary">Annulla</a>
        </div>
    </div></form>
    <?php elseif ($sel):
        $pr_sel = pratiche_per_esportazione($conn, \App\Core\App::per($conn)->get(\App\Didattica\SedutaRepository::class)->idPratiche((int)$sel['id']));
        $cons_s = $sel['consiglio_id'] ? ($consigli[(int)$sel['consiglio_id']] ?? null) : null;
        $corsi_cons = $cons_s ? (json_decode((string)$cons_s['corsi'], true) ?: []) : [];
        $libere = \App\Core\App::per($conn)->get(\App\Didattica\SedutaRepository::class)->pratichePortabili();
        // Pratiche dei corsi del consiglio per prime (per i referenti solo quelle, se il consiglio ha i corsi)
        $corso_di = function ($x) { foreach (json_decode((string)$x['risposte_json'], true) ?: [] as $r) if (($r['tipo'] ?? '') === 'corso_studio' && $r['valore'] !== '') return $r['valore']; return ''; };
        if ($corsi_cons) {
            usort($libere, fn($a, $b) => (int)!in_array($corso_di($a), $corsi_cons, true) <=> (int)!in_array($corso_di($b), $corsi_cons, true));
            if ($solo_ref) $libere = array_values(array_filter($libere, fn($x) => in_array($corso_di($x), $corsi_cons, true)));
        }
        $url_sel = "$base&tab=sedute&id=" . (int)$sel['id'];
        $presenze = presenze_seduta($conn, $sel);
        $pres_reg = presenze_registrate($conn, $sel);
        $np = riepilogo_presenze($pres_reg);
        $conv = convocazioni_seduta($conn, (int)$sel['id']);
        $n_giust = count(array_filter($conv, fn($c) => !empty($c['giustificata_il'])));
        $da_applicare = count(array_filter($pr_sel, fn($x) => (in_array($x['esito_seduta'], ['approvata', 'approvata_mod'], true) && !in_array($x['stato'], ['accolta', 'chiusa'], true)) || ($x['esito_seduta'] === 'respinta' && $x['stato'] !== 'respinta') || $x['esito_seduta'] === 'rinviata'));
        $con_esito = count(array_filter($pr_sel, fn($x) => ($x['esito_seduta'] ?? '') !== ''));
        $vs = (string)($sel['verbale_stato'] ?? ''); $sv = STATI_VERBALE[$vs] ?? STATI_VERBALE[''];
        // Passi della seduta: chiave, nome, fatto?, nota. La convocazione è facoltativa.
        $punti_s = \App\Core\App::per($conn)->get(\App\Didattica\ServizioPuntiSeduta::class)->punti($sel);
        $pr_per_punto = \App\Didattica\ServizioPuntiSeduta::praticheDeiPunti($punti_s, $pr_sel);
        $n_punti_pr = count(array_filter($punti_s, fn($x) => $x['tipo'] === 'pratiche'));
        $passi_s = [
            ['convocazione', 'Convocazione', !empty($sel['convocazione_il']), 'facoltativa'],
            ['presenze', 'Presenze', count(array_filter($presenze, fn($r) => !empty($r['_salvata']))) > $n_giust, ''],
            ['punti', 'Cosa è stato detto', count(array_filter($punti_s, fn($x) => trim((string)$x['testo']) !== '')) > 0, ''],
            ['pratiche', 'Pratiche e decisioni', !empty($pr_sel) && $con_esito === count($pr_sel), ''],
            ['esiti', 'Esiti agli studenti', !empty($pr_sel) && $con_esito > 0 && !$da_applicare, ''],
            ['verbale', 'Verbale', $vs !== '', ''],
            ['firme', 'Firme', $vs === 'firmato', ''],
        ];
        // Passo corrente: il primo che manca dopo l'ultimo fatto (la convocazione è facoltativa e non conta).
        // Passo da mostrare: quello scelto (?passo=), altrimenti il corrente (la convocazione se la seduta è futura e non è ancora partita).
        $chiavi_passi = array_column($passi_s, 0);
        $ultimo_fatto = 0;
        foreach ($passi_s as $i_ps => $ps_) if ($i_ps >= 1 && $ps_[2]) $ultimo_fatto = $i_ps;
        $passo_corrente = '';
        foreach ($passi_s as $i_ps => $ps_) if ($i_ps >= 1 && $i_ps > $ultimo_fatto && !$ps_[2]) { $passo_corrente = $ps_[0]; break; }
        $passo_aperto = in_array($_GET['passo'] ?? '', $chiavi_passi, true) ? (string)$_GET['passo'] : '';
        if ($passo_aperto === '') {
            $passo_aperto = (!$passi_s[0][2] && $sel['data'] && $sel['data'] >= date('Y-m-d') && $ultimo_fatto === 0) ? 'convocazione' : ($passo_corrente ?: 'firme');
        }
        $ins_dip = insegnamenti_dipartimento_scelta($conn);
    ?>
    <nav class="small mb-2"><a href="<?php echo $base; ?>&amp;tab=sedute" class="text-decoration-none"><i class="fa fa-arrow-left me-1" aria-hidden="true"></i>Tutte le sedute</a></nav>
    <div class="card border-0 shadow-sm mb-3"><div class="card-body d-flex flex-wrap gap-3 align-items-start">
        <div class="flex-grow-1 ui-minw-260">
            <h5 class="fw-bold mb-1"><?php echo $h($sel['organo']); ?></h5>
            <div class="small text-secondary"><?php echo $sel['data'] ? date('d/m/Y', strtotime($sel['data'])) : 'data da definire'; ?><?php echo $sel['ora_inizio'] ? ' · ore ' . $h($sel['ora_inizio']) : ''; ?><?php echo $sel['luogo'] ? ' · ' . $h($sel['luogo']) : ''; ?><?php echo $sel['anno_accademico'] ? ' · a.a. ' . $h($sel['anno_accademico']) : ''; ?></div>
            <?php if ($cons_s): ?><div class="small"><a href="<?php echo $base; ?>&amp;tab=sedute&amp;consiglio=<?php echo (int)$cons_s['id']; ?>"><i class="fa fa-users me-1" aria-hidden="true"></i>Componenti e referenti del consiglio</a></div><?php endif; ?>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <div class="dropdown"><button type="button" class="btn btn-outline-secondary dropdown-toggle fw-bold" data-bs-toggle="dropdown" aria-expanded="false"><i class="fa fa-download me-1" aria-hidden="true"></i>Scarica</button>
                <ul class="dropdown-menu dropdown-menu-end">
                    <li><a class="dropdown-item" data-risponde-file href="<?php echo $h($url_sel); ?>&amp;esporta=docx"><i class="fa fa-file-word me-2" aria-hidden="true"></i>Verbale in Word</a></li>
                    <li><a class="dropdown-item" data-risponde-file href="<?php echo $h($url_sel); ?>&amp;esporta=xlsx"><i class="fa fa-file-excel me-2" aria-hidden="true"></i>Pratiche in Excel</a></li>
                    <li><a class="dropdown-item" data-risponde-file href="<?php echo $h($url_sel); ?>&amp;esporta=pdf"><i class="fa fa-file-pdf me-2" aria-hidden="true"></i>Pratiche in PDF</a></li>
                    <li><a class="dropdown-item" data-risponde-file href="<?php echo $h($url_sel); ?>&amp;esporta=csv"><i class="fa fa-file-csv me-2" aria-hidden="true"></i>Pratiche in CSV</a></li>
                </ul></div>
            <div class="dropdown pn-altro"><button type="button" class="btn btn-outline-secondary dropdown-toggle fw-bold" data-bs-toggle="dropdown" aria-expanded="false"><i class="fa fa-ellipsis me-1" aria-hidden="true"></i>Altro</button>
                <ul class="dropdown-menu dropdown-menu-end">
                    <li><a class="dropdown-item" href="<?php echo $base; ?>&amp;tab=sedute&amp;modifica=<?php echo (int)$sel['id']; ?>"><i class="fa fa-pen me-2" aria-hidden="true"></i>Modifica data, luogo e ordine del giorno</a></li>
                    <li><form method="POST" class="m-0"><?php csrf_field(); ?><button type="submit" name="elimina_seduta" value="<?php echo (int)$sel['id']; ?>" class="dropdown-item text-danger" data-confirm="Eliminare la seduta? Le pratiche restano, senza seduta."><i class="fa fa-trash me-2" aria-hidden="true"></i>Elimina la seduta</button></form></li>
                </ul></div>
        </div>
    </div></div>

    <?php
    // Cosa fare adesso: il passo corrente, con un solo pulsante che lo apre
    $n_pr_s = count($pr_sel); $n_senza_esito_s = $n_pr_s - $con_esito;
    $testi_passo = [
        'presenze' => ['Passo 2: segna chi era presente', 'Spunta i componenti presenti e quelli assenti giustificati.'],
        'punti' => ['Passo 3: scrivi cosa è stato detto', 'Un testo per ogni punto dell\'ordine del giorno: finiscono nel verbale.'],
        'pratiche' => ['Passo 4: decidi le pratiche', $n_pr_s ? 'Manca la decisione su ' . $n_senza_esito_s . ' pratiche su ' . $n_pr_s . '.' : 'Non ci sono pratiche in questa seduta: portale dall\'elenco delle pratiche, oppure passa avanti.'],
        'esiti' => ['Passo 5: comunica gli esiti agli studenti', 'Gli studenti ricevono l\'estratto della decisione.'],
        'verbale' => ['Passo 6: prepara il verbale e mandalo alla firma', 'Controlla il testo e invia: il segretario e il coordinatore ricevono il link.'],
        'firme' => ['Passo 7: aspetta le firme', 'Chi deve firmare ha ricevuto l\'email; puoi sollecitare o caricare il PDF già firmato.'],
    ];
    if ($vs === 'firmato') echo pn_prossima('Seduta conclusa', 'Il verbale è firmato: non c\'è altro da fare.', '', 'ok');
    elseif (isset($testi_passo[$passo_corrente])) { [$t_pp, $x_pp] = $testi_passo[$passo_corrente];
        echo pn_prossima($t_pp, $x_pp, '<button type="button" class="btn btn-danger fw-bold" data-on-click="sedutaVaiAlPasso" data-args=\'["ps-' . $passo_corrente . '"]\'>Vai al passo <i class="fa fa-arrow-down ms-1" aria-hidden="true"></i></button>', $passo_corrente === 'firme' ? 'attesa' : '');
    } ?>
    <nav class="pn-passi" role="tablist" aria-label="Passi della seduta">
        <?php foreach ($passi_s as $i_ps => [$k_ps, $n_ps, $fatto_ps, $nota_ps]): $on_ps = $k_ps === $passo_aperto; ?>
        <button type="button" class="pn-passo<?php echo $fatto_ps ? ' fatto' : ''; echo $k_ps === $passo_corrente ? ' qui' : ''; echo $on_ps ? ' active' : ''; ?>" role="tab" data-bs-toggle="tab" data-bs-target="#ps-<?php echo $k_ps; ?>" aria-selected="<?php echo $on_ps ? 'true' : 'false'; ?>">
            <span class="pn-passo-n"><?php echo $fatto_ps ? '<i class="fa fa-check" aria-hidden="true"></i><span class="visually-hidden">fatto: </span>' : $i_ps + 1; ?></span>
            <span><?php echo $h($n_ps); ?><?php echo $nota_ps ? '<small>' . $h($nota_ps) . '</small>' : ''; ?></span>
        </button>
        <?php endforeach; ?>
    </nav>
    <div class="tab-content">


    <div class="tab-pane fade<?php echo $passo_aperto === 'convocazione' ? ' show active' : ''; ?>" id="ps-convocazione" role="tabpanel">
    <?php if ($cons_s):
        $con_email = count(array_filter(persone_consiglio($conn, (int)$cons_s['id']), fn($c) => filter_var($c['email'], FILTER_VALIDATE_EMAIL)));
        $conv_ok = $sel['data'] && $sel['data'] >= date('Y-m-d'); ?>
    <details class="card border-0 shadow-sm mb-3" id="convocazione" open>
        <summary class="card-header bg-white small d-flex flex-wrap gap-2 align-items-center ui-cursore-pointer">
            <span class="fw-bold"><i class="fa fa-envelope me-1 text-primary" aria-hidden="true"></i>Convocazione per email <span class="fw-normal text-secondary">(facoltativa)</span></span>
            <span class="ms-auto text-secondary"><?php echo $sel['convocazione_il'] ? 'Inviata il ' . date('d/m/Y H:i', strtotime($sel['convocazione_il'])) . ' · ' . count($conv) . ' componenti · ' . $n_giust . ' assenze giustificate' : 'Non inviata'; ?></span>
        </summary>
        <form method="POST" class="card-body"><?php csrf_field(); ?><input type="hidden" name="seduta_id" value="<?php echo (int)$sel['id']; ?>">
            <?php if (!$conv_ok): ?><div class="alert alert-light border small py-2"><?php echo $sel['data'] ? 'La seduta è già passata.' : 'Indica prima la data della seduta (Modifica).'; ?></div><?php endif; ?>
            <div class="row g-2">
                <div class="col-lg-8">
                    <label class="form-label small fw-bold mb-0" for="cvOgg">Oggetto</label>
                    <input class="form-control form-control-sm mb-2" id="cvOgg" name="conv_oggetto" maxlength="255" value="<?php echo $h($sel['convocazione_oggetto'] ?: 'Convocazione {ORGANO} – {DATA} ore {ORA}'); ?>">
                    <label class="form-label small fw-bold mb-0" for="cvTxt">Testo dell'email (personalizzalo)</label>
                    <textarea class="form-control form-control-sm font-monospace ui-fs-80" id="cvTxt" name="conv_testo" rows="12" maxlength="10000"><?php echo $h($sel['convocazione_testo'] ?: TESTO_CONVOCAZIONE); ?></textarea>
                </div>
                <div class="col-lg-4 small">
                    <div class="bg-light rounded p-2 mb-2"><div class="fw-bold mb-1">Segnaposti</div>
                        <?php foreach (['{NOME}' => 'nome del componente', '{ORGANO}' => 'nome del consiglio', '{DATA}' => 'data', '{ORA}' => 'ora di inizio', '{LUOGO}' => 'luogo', '{ODG}' => 'ordine del giorno numerato', '{COORDINATORE}' => 'coordinatore', '{LINK_GIUSTIFICA}' => 'link personale per giustificare'] as $k => $n): ?><div><code><?php echo $k; ?></code> <?php echo $h($n); ?></div><?php endforeach; ?>
                    </div>
                    <label class="form-check mb-2"><input class="form-check-input" type="checkbox" name="conv_link" value="1" checked> ogni componente riceve il <strong>link per giustificare l'assenza</strong>: chi lo usa risulta «assente giustificato» nelle presenze</label>
                    <p class="text-secondary mb-2"><?php echo $con_email; ?> componenti con email<?php echo count(persone_consiglio($conn, (int)$cons_s['id'])) - $con_email > 0 ? ', ' . (count(persone_consiglio($conn, (int)$cons_s['id'])) - $con_email) . ' senza (vanno avvisati a parte)' : ''; ?>.</p>
                    <button type="submit" name="invia_convocazione" value="1" class="btn btn-sm btn-primary fw-bold"<?php echo $conv_ok && $con_email ? '' : ' disabled'; ?> data-confirm="Inviare la convocazione a <?php echo $con_email; ?> componenti?"><i class="fa fa-paper-plane me-1" aria-hidden="true"></i><?php echo $sel['convocazione_il'] ? 'Invia di nuovo' : 'Invia la convocazione'; ?></button>
                </div>
            </div>
        </form>
    </details>
    <?php else: ?><div class="alert alert-light border small">Questa seduta non è collegata a un consiglio: non c'è nessuna convocazione da inviare.</div>
    <?php endif; ?>
    </div>

    <div class="tab-pane fade<?php echo $passo_aperto === 'presenze' ? ' show active' : ''; ?>" id="ps-presenze" role="tabpanel">
    <?php if ($presenze): ?>
    <form method="POST" class="card border-0 shadow-sm mb-3" id="presenze"><div class="card-body">
        <?php csrf_field(); ?><input type="hidden" name="seduta_id" value="<?php echo (int)$sel['id']; ?>">
        <div class="d-flex flex-wrap gap-2 align-items-center mb-2">
            <h6 class="fw-bold mb-0"><i class="fa fa-clipboard-user me-1 text-primary" aria-hidden="true"></i>Presenze</h6>
            <span class="small text-secondary"><?php echo $pres_reg ? "Presenti {$np['P']} · assenti giustificati {$np['AG']} · ingiustificati {$np['AI']}" . ($n_giust ? " · $n_giust giustificati dal link della convocazione" : '') : 'Non ancora registrate: tutti proposti presenti.'; ?></span>
            <span class="ms-auto d-flex gap-1">
                <?php foreach (STATI_PRESENZA as $k => $n): ?><button type="button" class="btn btn-sm btn-outline-secondary py-0 dd-tutti" data-stato="<?php echo $k; ?>">Tutti: <?php echo $h(mb_strtolower($n)); ?></button><?php endforeach; ?>
            </span>
        </div>
        <div class="table-responsive ui-maxh-520 ui-ov-auto"><table class="table table-sm align-middle small mb-2">
            <thead class="table-light ui-pos-sticky ui-top-0 ui-z-1"><tr><th>Componente</th><?php foreach (STATI_PRESENZA as $k => $n): ?><th class="text-center ui-w-120"><?php echo $h($n); ?></th><?php endforeach; ?></tr></thead><tbody>
            <?php $g_corr = null; foreach ($presenze as $cid_p => $r): if ($r['qualifica'] !== $g_corr): $g_corr = $r['qualifica']; ?><tr class="table-light"><th colspan="4" class="text-uppercase text-secondary ui-fs-80"><?php echo $h($g_corr ?: 'Senza gruppo'); ?></th></tr><?php endif; $cv = $conv[(int)$cid_p] ?? null; ?>
                <tr><td><?php echo $h($r['nominativo']); ?><?php if ($cv && $cv['giustificata_il']): ?> <span class="badge text-bg-warning" title="<?php echo $h($cv['motivo']); ?>"><i class="fa fa-user-clock me-1" aria-hidden="true"></i>giustificato il <?php echo date('d/m', strtotime($cv['giustificata_il'])); ?></span><?php if ($cv['motivo'] !== ''): ?><div class="text-secondary fst-italic"><?php echo $h($cv['motivo']); ?></div><?php endif; ?><?php elseif ($cv): ?> <i class="fa fa-envelope-circle-check text-secondary" title="convocato per email" aria-hidden="true"></i><?php endif; ?></td>
                    <?php foreach (STATI_PRESENZA as $k => $n): ?><td class="text-center"><input class="form-check-input dd-pres" type="radio" name="presenza[<?php echo (int)$cid_p; ?>]" value="<?php echo $k; ?>"<?php echo $r['stato'] === $k ? ' checked' : ''; ?> aria-label="<?php echo $h($r['nominativo'] . ': ' . $n); ?>"></td><?php endforeach; ?></tr>
            <?php endforeach; ?>
            </tbody></table></div>
        <button type="submit" name="salva_presenze" value="1" class="btn btn-sm btn-primary fw-bold"><i class="fa fa-save me-1" aria-hidden="true"></i>Salva le presenze</button>
    </div></form>
    <?php elseif ($cons_s): ?>
        <div class="alert alert-light border small">Il consiglio non ha ancora componenti: <a href="<?php echo $base; ?>&amp;tab=sedute&amp;consiglio=<?php echo (int)$cons_s['id']; ?>">inseriscili una volta sola</a> e qui segnerai le presenze.</div>
    <?php endif; ?>
    </div>

    <div class="tab-pane fade<?php echo $passo_aperto === 'punti' ? ' show active' : ''; ?>" id="ps-punti" role="tabpanel">
        <form method="POST" class="card border-0 shadow-sm" id="punti" data-tinymce-salva><div class="card-body">
            <?php csrf_field(); ?><input type="hidden" name="seduta_id" value="<?php echo (int)$sel['id']; ?>">
            <div class="d-flex flex-wrap gap-2 align-items-center mb-1">
                <h6 class="fw-bold mb-0"><i class="fa fa-pen-to-square me-1 text-primary" aria-hidden="true"></i>Cosa è stato detto, punto per punto</h6>
                <a class="btn btn-sm btn-outline-secondary ms-auto" href="<?php echo $base; ?>&amp;tab=sedute&amp;modifica=<?php echo (int)$sel['id']; ?>"><i class="fa fa-list-ol me-1" aria-hidden="true"></i>Cambia l'ordine del giorno</a>
            </div>
            <p class="small text-secondary">Un riquadro per ogni punto dell'ordine del giorno: quello che scrivi finisce sotto il titolo del punto nel verbale in Word. Il punto delle <strong>pratiche studenti</strong> porta da solo le pratiche della seduta, ordinate per tipo di pratica; qui puoi aggiungere un'introduzione. I punti lasciati vuoti restano con «…» da completare nel Word.</p>
            <?php foreach ($punti_s as $i_pt => $pt): $id_pt = (int)$pt['id']; $sue_pr = $pr_per_punto[$id_pt] ?? []; ?>
            <div class="border rounded p-2 mb-3">
                <div class="d-flex flex-wrap gap-2 align-items-center mb-2">
                    <span class="badge text-bg-primary"><?php echo $i_pt + 1; ?></span>
                    <strong class="flex-grow-1"><?php echo $h($pt['titolo']); ?></strong>
                    <select class="form-select form-select-sm w-auto" name="tipo[<?php echo $id_pt; ?>]" aria-label="Tipo del punto <?php echo $i_pt + 1; ?>">
                        <?php foreach (\App\Didattica\ServizioPuntiSeduta::TIPI as $k_t => $n_t): ?><option value="<?php echo $k_t; ?>"<?php echo $pt['tipo'] === $k_t ? ' selected' : ''; ?>><?php echo $h($n_t); ?></option><?php endforeach; ?>
                    </select>
                </div>
                <textarea class="form-control editor-html" name="testo[<?php echo $id_pt; ?>]" id="pt<?php echo $id_pt; ?>" rows="5" aria-label="Testo del punto <?php echo $i_pt + 1; ?>"><?php echo $h($pt['testo']); ?></textarea>
                <?php if ($pt['tipo'] === 'pratiche'): ?>
                    <div class="small mt-2"><i class="fa fa-folder-open me-1 text-secondary" aria-hidden="true"></i><strong><?php echo count($sue_pr); ?> pratiche</strong> sotto questo punto<?php echo $sue_pr ? ': ' . $h(implode(', ', array_map(fn($x) => trim($x['cognome'] . ' ' . $x['nome']), array_slice($sue_pr, 0, 6))) . (count($sue_pr) > 6 ? '…' : '')) : ''; ?>.</div>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
            <?php if (!$punti_s): ?><div class="alert alert-light border small">La seduta non ha un ordine del giorno: <a href="<?php echo $base; ?>&amp;tab=sedute&amp;modifica=<?php echo (int)$sel['id']; ?>">scrivilo</a> (un punto per riga).</div><?php endif; ?>
            <?php if ($n_punti_pr > 1 && $pr_sel): ?>
            <div class="border rounded p-2 mb-3 bg-light">
                <div class="fw-bold small mb-1"><i class="fa fa-folder-tree me-1 text-primary" aria-hidden="true"></i>Assegna le pratiche ai punti</div>
                <p class="small text-secondary mb-2">Ci sono più punti per le pratiche: scegli sotto quale compare ognuna (di default, il primo).</p>
                <?php foreach ($pr_sel as $x_pr): $cur = 0; foreach ($pr_per_punto as $k_pp => $l_pp) foreach ($l_pp as $y_pr) if ((int)$y_pr['id'] === (int)$x_pr['id']) $cur = $k_pp; ?>
                <div class="d-flex flex-wrap gap-2 align-items-center small mb-1">
                    <span class="flex-grow-1"><?php echo $h(trim($x_pr['cognome'] . ' ' . $x_pr['nome'])); ?> <span class="text-secondary">· <?php echo $h($x_pr['modulo_titolo']); ?></span></span>
                    <select class="form-select form-select-sm w-auto" name="pratica_punto[<?php echo (int)$x_pr['id']; ?>]" aria-label="Punto di <?php echo $h(trim($x_pr['cognome'] . ' ' . $x_pr['nome'])); ?>">
                        <?php foreach ($punti_s as $i_pt => $pt): if ($pt['tipo'] !== 'pratiche') continue; ?><option value="<?php echo (int)$pt['id']; ?>"<?php echo $cur === (int)$pt['id'] ? ' selected' : ''; ?>><?php echo ($i_pt + 1) . '. ' . $h(mb_strimwidth($pt['titolo'], 0, 60, '…')); ?></option><?php endforeach; ?>
                    </select>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
            <?php if ($punti_s): ?><button type="submit" name="salva_punti" value="1" class="btn btn-primary fw-bold"><i class="fa fa-save me-1" aria-hidden="true"></i>Salva i testi</button>
            <span class="small text-secondary ms-2">L'anteprima in Word è nel menu «Scarica» in alto.</span><?php endif; ?>
        </div></form>
    </div>

    <div class="tab-pane fade<?php echo $passo_aperto === 'pratiche' ? ' show active' : ''; ?>" id="ps-pratiche" role="tabpanel">
    <div class="row g-3">
        <div class="col-lg-8">
            <div class="card border-0 shadow-sm" id="pratiche"><div class="card-body">
                <div class="d-flex flex-wrap gap-2 align-items-center mb-2">
                    <h6 class="fw-bold mb-0"><i class="fa fa-folder-open me-1 text-primary" aria-hidden="true"></i>Pratiche in seduta (<?php echo count($pr_sel); ?>)</h6>
                    <?php if ($con_esito): ?><a class="btn btn-sm btn-outline-success fw-bold ms-auto" href="#ps-esiti">Passo successivo: esiti agli studenti <i class="fa fa-arrow-right ms-1" aria-hidden="true"></i></a><?php endif; ?>
                </div>
                <?php if (!$pr_sel): ?><p class="small text-muted mb-0">Nessuna: aggiungile dall'elenco a destra<?php echo $vede_pratiche ? ' o dalla scheda Pratiche' : ''; ?>.</p><?php endif; ?>
                <?php $mod_corr = null; foreach ($pr_sel as $x):
                    if ($mod_corr !== $x['modulo_titolo']): $mod_corr = $x['modulo_titolo']; ?><div class="small fw-bold text-secondary text-uppercase mt-3 ui-fs-80"><?php echo $h($mod_corr); ?></div><?php endif;
                    $m_x = ['verbale_json' => $x['verbale_json']]; $tipo_d = decisione_modulo($m_x); $campi_x = campi_modulo($x['campi_json']);
                    $dec = $tipo_d !== '' ? decisioni_pratica($x, $tipo_d, $campi_x) : null;
                    $es = ESITI_SEDUTA[$x['esito_seduta'] ?? ''] ?? null; ?>
                    <details class="border rounded mb-2" id="pr<?php echo (int)$x['id']; ?>"<?php echo (int)($_GET['apri'] ?? 0) === (int)$x['id'] ? ' open' : ''; ?>>
                        <summary class="d-flex flex-wrap gap-2 align-items-center small p-2 ui-cursore-pointer">
                            <strong><?php echo $h(trim($x['cognome'] . ' ' . $x['nome'])); ?></strong><span class="text-secondary"><?php echo $h($x['matricola']); ?></span>
                            <span class="ms-auto"><?php echo $es ? '<span class="badge" style="background:' . $es[1] . ';">' . $h($es[0]) . '</span>' : '<span class="badge bg-light text-secondary border">esito da decidere</span>'; ?> <?php echo badge_stato_pratica($x['stato']); ?></span>
                        </summary>
                        <div class="p-2 border-top">
                            <dl class="row small mb-2">
                                <?php foreach (json_decode((string)$x['risposte_json'], true) ?: [] as $i => $r): if (!empty($r['nascosto'])) continue; ?>
                                    <dt class="col-sm-4"><?php echo $h($r['etichetta']); ?></dt>
                                    <dd class="col-sm-8"><?php if (!empty($r['file'])): ?><a href="../allegato_pratica.php?p=<?php echo (int)$x['id']; ?>&amp;r=<?php echo $i; ?>"><i class="fa fa-paperclip me-1" aria-hidden="true"></i><?php echo $h($r['nome_file']); ?></a><?php else: echo html_risposta_pratica($r); endif; ?></dd>
                                <?php endforeach; ?>
                            </dl>
                            <?php if ($vede_pratiche): ?><p class="small mb-2"><a href="<?php echo $base; ?>&amp;tab=pratiche&amp;id=<?php echo (int)$x['id']; ?>">Apri la pratica completa</a></p><?php endif; ?>
                            <form method="POST" class="bg-light rounded p-2 dd-dec" data-tipo="<?php echo $h($tipo_d); ?>"><?php csrf_field(); ?><input type="hidden" name="pratica_id" value="<?php echo (int)$x['id']; ?>">
                                <div class="d-flex flex-wrap gap-3 small mb-2"><span class="fw-bold">Esito in seduta:</span>
                                    <?php foreach (ESITI_SEDUTA as $k => [$n]): ?><label class="form-check m-0"><input class="form-check-input" type="radio" name="esito_seduta" value="<?php echo $k; ?>"<?php echo ($x['esito_seduta'] ?? '') === $k ? ' checked' : ''; ?>> <?php echo $h($n); ?></label><?php endforeach; ?>
                                </div>
                                <?php if ($tipo_d !== ''): ?>
                                    <div class="small fw-bold mb-1"><?php echo $tipo_d === 'piano' ? 'Insegnamenti richiesti: in piano o fuori piano' : 'Convalide: insegnamento indicato dallo studente → insegnamento del Dipartimento'; ?><?php echo !empty($dec['_proposte']) && $dec['righe'] ? ' <span class="badge bg-warning text-dark">proposte dalla domanda, da confermare</span>' : ''; ?></div>
                                    <?php echo html_editor_decisioni($tipo_d, $dec, $ins_dip); ?>
                                <?php endif; ?>
                                <label for="del<?php echo (int)$x['id']; ?>" class="form-label small fw-bold mb-0">Delibera nel verbale</label>
                                <textarea class="form-control form-control-sm mb-2" id="del<?php echo (int)$x['id']; ?>" name="delibera" rows="2" maxlength="5000" placeholder="<?php echo $h(verbale_modulo($m_x + ['titolo' => $x['modulo_titolo']])['delibera'] ?: 'Vuoto = testo predefinito del modulo'); ?>"><?php echo $h($x['delibera']); ?></textarea>
                                <button type="submit" name="salva_decisioni" value="1" class="btn btn-sm btn-primary fw-bold"><i class="fa fa-save me-1" aria-hidden="true"></i>Salva</button>
                            </form>
                        </div>
                    </details>
                <?php endforeach; ?>
                <?php if ($pr_sel): ?>
                <form method="POST" class="mt-2"><?php csrf_field(); ?><input type="hidden" name="torna" value="<?php echo $h($url_sel); ?>"><input type="hidden" name="seduta_id" value="0">
                    <details class="small"><summary>Togli pratiche dalla seduta</summary>
                        <?php foreach ($pr_sel as $x): ?><label class="d-block"><input type="checkbox" class="form-check-input" name="ids[]" value="<?php echo (int)$x['id']; ?>"> <?php echo $h(trim($x['cognome'] . ' ' . $x['nome']) . ' – ' . $x['modulo_titolo']); ?></label><?php endforeach; ?>
                        <button type="submit" name="assegna_seduta" value="1" class="btn btn-sm btn-outline-danger mt-1">Togli le selezionate</button></details>
                </form>
                <?php endif; ?>
            </div></div>
            <?php echo html_supporto_decisioni($ins_dip); ?>
            <script nonce="<?php echo csp_nonce(); ?>">
            (function () {
                document.querySelectorAll('.dd-tutti').forEach(function (b) { b.addEventListener('click', function () { document.querySelectorAll('.dd-pres[value="' + b.dataset.stato + '"]').forEach(function (r) { r.checked = true; }); }); });
            })();
            </script>
        </div>
        <div class="col-lg-4">
            <form method="POST" class="card border-0 shadow-sm"><div class="card-body">
                <?php csrf_field(); ?><input type="hidden" name="torna" value="<?php echo $h($url_sel); ?>"><input type="hidden" name="seduta_id" value="<?php echo (int)$sel['id']; ?>">
                <h6 class="fw-bold">Pratiche ancora senza seduta (<?php echo count($libere); ?>)</h6>
                <?php if ($corsi_cons): ?><p class="small text-secondary"><?php echo $solo_ref ? 'Le pratiche dei corsi del consiglio.' : 'Prima quelle dei corsi del consiglio.'; ?></p><?php endif; ?>
                <div class="ui-maxh-520 ui-ov-auto">
                <?php foreach ($libere as $x): $del_cons = $corsi_cons && in_array($corso_di($x), $corsi_cons, true); ?>
                    <label class="d-flex gap-2 align-items-center small py-1 border-bottom"><input type="checkbox" class="form-check-input" name="ids[]" value="<?php echo (int)$x['id']; ?>">
                        <span><?php echo $h(trim($x['cognome'] . ' ' . $x['nome'])); ?><span class="d-block text-secondary"><?php echo $h($x['modulo_titolo']); ?><?php echo $del_cons ? ' · <i class="fa fa-star text-warning" aria-hidden="true"></i> corso del consiglio' : ''; ?></span></span><span class="ms-auto"><?php echo badge_stato_pratica($x['stato']); ?></span></label>
                <?php endforeach; ?>
                <?php if (!$libere): ?><p class="small text-muted mb-0">Nessuna pratica da portare in seduta.</p><?php endif; ?>
                </div>
                <?php if ($libere): ?><button type="submit" name="assegna_seduta" value="1" class="btn btn-sm btn-dark fw-bold mt-2"><i class="fa fa-plus me-1" aria-hidden="true"></i>Porta in seduta</button><?php endif; ?>
            </div></form>
        </div>
    </div>
    </div>
    <div class="tab-pane fade<?php echo $passo_aperto === 'esiti' ? ' show active' : ''; ?>" id="ps-esiti" role="tabpanel">
        <div class="card border-0 shadow-sm"><div class="card-body">
            <h6 class="fw-bold"><i class="fa fa-check-double me-1 text-primary" aria-hidden="true"></i>Esiti agli studenti</h6>
            <?php if (!$pr_sel): ?>
                <p class="small text-muted mb-0">Non ci sono pratiche in questa seduta: portale dal passo «Pratiche e decisioni».</p>
            <?php else: $conta_es = []; foreach ($pr_sel as $x_es) { $k_es = ($x_es['esito_seduta'] ?? '') ?: 'nessuno'; $conta_es[$k_es] = ($conta_es[$k_es] ?? 0) + 1; } ?>
                <p class="small text-secondary">Quando hai deciso su tutte le pratiche, applica gli esiti: le approvate diventano <strong>accolte</strong> e le respinte <strong>respinte</strong>, gli studenti ricevono l'email e trovano nella pratica l'estratto del verbale in PDF; le rinviate tornano senza seduta.</p>
                <div class="d-flex flex-wrap gap-2 mb-3">
                    <?php foreach (ESITI_SEDUTA as $k_es => $e_es): if (empty($conta_es[$k_es])) continue; ?><span class="badge" style="background:<?php echo $e_es[1]; ?>;font-size:.85rem;"><?php echo (int)$conta_es[$k_es]; ?> · <?php echo $h($e_es[0]); ?></span><?php endforeach; ?>
                    <?php if (!empty($conta_es['nessuno'])): ?><span class="badge bg-light text-secondary border ui-fs-85"><?php echo (int)$conta_es['nessuno']; ?> · senza esito</span><?php endif; ?>
                </div>
                <?php if ($con_esito < count($pr_sel)): ?>
                    <div class="alert alert-warning small py-2"><i class="fa fa-circle-exclamation me-1" aria-hidden="true"></i><?php echo count($pr_sel) - $con_esito; ?> pratiche non hanno ancora un esito: <a href="#ps-pratiche">torna a «Pratiche e decisioni»</a>. Puoi comunque applicare quelli già decisi.</div>
                <?php endif; ?>
                <?php if ($con_esito && !$da_applicare): ?>
                    <p class="small text-success mb-0"><i class="fa fa-check me-1" aria-hidden="true"></i>Gli esiti sono già stati applicati: gli studenti sono stati avvisati. Resta il verbale.</p>
                <?php elseif ($con_esito): ?>
                    <form method="POST" class="m-0"><?php csrf_field(); ?><input type="hidden" name="seduta_id" value="<?php echo (int)$sel['id']; ?>">
                        <button type="submit" name="applica_esiti" value="1" class="btn btn-success fw-bold" data-confirm="Applicare gli esiti? Le approvate diventano accolte e le respinte respinte: gli studenti ricevono l'email e trovano nella pratica l'estratto del verbale in PDF; le rinviate tornano senza seduta."><i class="fa fa-check-double me-1" aria-hidden="true"></i>Applica gli esiti e avvisa gli studenti (<?php echo (int)$con_esito; ?>)</button>
                    </form>
                <?php else: ?>
                    <p class="small text-muted mb-0">Registra almeno un esito nel passo «Pratiche e decisioni».</p>
                <?php endif; ?>
            <?php endif; ?>
        </div></div>
    </div>
    <div class="tab-pane fade<?php echo $passo_aperto === 'verbale' ? ' show active' : ''; ?>" id="ps-verbale" role="tabpanel">
        <div class="card border-0 shadow-sm" id="verbale" style="border-left:4px solid <?php echo $sv[1]; ?> !important;"><div class="card-body">
            <div class="d-flex flex-wrap gap-2 align-items-center mb-2">
                <h6 class="fw-bold mb-0"><i class="fa fa-file-lines me-1 text-primary" aria-hidden="true"></i>Verbale</h6>
                <span class="badge" style="background:<?php echo $sv[1]; ?>;"><?php echo $h($sv[0]); ?></span>
                <span class="ms-auto d-flex gap-2 flex-wrap">
                    <a class="btn btn-sm btn-primary fw-bold" data-risponde-file href="<?php echo $h($url_sel); ?>&amp;esporta=docx"><i class="fa fa-file-word me-1" aria-hidden="true"></i>Verbale in Word</a>
                    <?php if ($sel['verbale_pdf']): ?><?php echo pn_menu_riga([pn_voce_link($url_sel . '&esporta=verbale_pdf', $vs === 'firmato' ? 'PDF firmato' : 'PDF caricato', 'fa-download'), pn_voce_link($url_sel . '&esporta=xlsx', 'Pratiche in Excel', 'fa-file-excel', false, 'data-risponde-file')], 'Altro'); ?><?php else: ?><?php echo pn_menu_riga([pn_voce_link($url_sel . '&esporta=xlsx', 'Pratiche in Excel', 'fa-file-excel', false, 'data-risponde-file')], 'Altro'); ?><?php endif; ?>
                </span>
            </div>
            <?php if ($vs === ''): ?>
                <ol class="small mb-3"><li>Scarica il <strong>Verbale in Word</strong> (ha già presenze, decisioni e delibere).</li><li>Completalo e salvalo in <strong>PDF</strong>.</li><li>Caricalo qui sotto e indica chi firma: prima il <strong>segretario verbalizzante</strong>, poi il <strong>coordinatore</strong>; ricevono un link personale per email (firmano con U-Sign oppure scaricano, firmano e ricaricano).</li></ol>
                <form method="POST" enctype="multipart/form-data" class="row g-2 align-items-end"><?php csrf_field(); ?><input type="hidden" name="seduta_id" value="<?php echo (int)$sel['id']; ?>">
                    <div class="col-md-4"><label class="form-label small fw-bold mb-0" for="vPdf">Verbale in PDF</label><input type="file" class="form-control form-control-sm" id="vPdf" name="verbale_pdf" accept=".pdf,application/pdf" required></div>
                    <div class="col-md-3"><label class="form-label small fw-bold mb-0" for="vSeg">Email del segretario<?php echo $sel['segretario'] ? ' (' . $h($sel['segretario']) . ')' : ''; ?></label><input type="email" class="form-control form-control-sm" id="vSeg" name="segretario_email" required value="<?php echo $h($sel['segretario_email'] ?? ''); ?>"></div>
                    <div class="col-md-3"><label class="form-label small fw-bold mb-0" for="vCoo">Email del coordinatore<?php echo $sel['coordinatore'] ? ' (' . $h($sel['coordinatore']) . ')' : ''; ?></label><input type="email" class="form-control form-control-sm" id="vCoo" name="coordinatore_email" required value="<?php echo $h($sel['coordinatore_email'] ?? ''); ?>"></div>
                    <div class="col-md-2"><button type="submit" name="invia_verbale_firma" value="1" class="btn btn-sm btn-primary fw-bold w-100"><i class="fa fa-paper-plane me-1" aria-hidden="true"></i>Invia alla firma</button></div>
                </form>
            <?php else: ?>
                <p class="small mb-0"><i class="fa fa-paper-plane me-1 text-primary" aria-hidden="true"></i>Il verbale è stato inviato alla firma<?php echo !empty($sel['verbale_inviato_il']) ? ' il ' . date('d/m/Y H:i', strtotime($sel['verbale_inviato_il'])) : ''; ?>. Come sta andando lo vedi nel passo <a href="#ps-firme">Firme</a>.</p>
            <?php endif; ?>
        </div></div>
    </div>

    <div class="tab-pane fade<?php echo $passo_aperto === 'firme' ? ' show active' : ''; ?>" id="ps-firme" role="tabpanel">
        <div class="card border-0 shadow-sm" id="firme" style="border-left:4px solid <?php echo $sv[1]; ?> !important;"><div class="card-body">
            <h6 class="fw-bold"><i class="fa fa-file-signature me-1 text-primary" aria-hidden="true"></i>Firme del verbale</h6>
            <?php if ($vs === ''): ?>
                <p class="small text-secondary mb-2">Il verbale non è ancora stato inviato alla firma.</p>
                <a class="btn btn-sm btn-primary fw-bold" href="#ps-verbale">Vai al passo Verbale</a>
            <?php else:
                echo pn_iter([
                    ['nome' => 'Segretario verbalizzante', 'stato' => $vs === 'segretario' ? 'qui' : 'fatto', 'nota' => (string)($sel['segretario_email'] ?? '')],
                    ['nome' => 'Coordinatore', 'stato' => $vs === 'coordinatore' ? 'qui' : ($vs === 'firmato' ? 'fatto' : ''), 'nota' => (string)($sel['coordinatore_email'] ?? '')],
                    ['nome' => 'Verbale firmato', 'stato' => $vs === 'firmato' ? 'fatto' : ''],
                ], 'Firme del verbale'); ?>
                <?php if ($vs === 'firmato'): ?>
                    <p class="small mb-0 text-success"><i class="fa fa-check me-1" aria-hidden="true"></i>Firmato dal segretario e dal coordinatore il <?php echo date('d/m/Y H:i', strtotime($sel['verbale_firmato_il'])); ?>: il PDF è stato inviato ai referenti.</p>
                <?php else: $chi_v = $vs === 'segretario' ? 'del segretario (' . $sel['segretario_email'] . ')' : 'del coordinatore (' . $sel['coordinatore_email'] . ')'; ?>
                    <p class="small mb-2">In attesa della firma <?php echo $h($chi_v); ?>: ha ricevuto l'email con il link<?php echo !empty($sel['verbale_inviato_il']) ? ' il ' . date('d/m/Y', strtotime($sel['verbale_inviato_il'])) : ''; ?><?php echo $sel['verbale_solleciti'] ? ' · ' . (int)$sel['verbale_solleciti'] . ' solleciti' : ''; ?>. Un sollecito parte da solo ogni pochi giorni (al massimo 3); puoi anche mandarlo tu.</p>
                    <form method="POST" class="mb-3"><?php csrf_field(); ?><input type="hidden" name="seduta_id" value="<?php echo (int)$sel['id']; ?>">
                        <button type="submit" name="sollecita_verbale" value="1" class="btn btn-sm btn-warning fw-bold"><i class="fa fa-bell me-1" aria-hidden="true"></i>Sollecita la firma ora</button>
                    </form>
                    <div class="small text-secondary mb-1">Se ti ha mandato il PDF già firmato in PAdES, caricalo qui:</div>
                    <form method="POST" enctype="multipart/form-data" class="d-flex flex-wrap gap-2"><?php csrf_field(); ?><input type="hidden" name="seduta_id" value="<?php echo (int)$sel['id']; ?>">
                        <input type="file" class="form-control form-control-sm ui-maxw-360" name="verbale_pdf" accept=".pdf,application/pdf" required aria-label="Verbale firmato">
                        <button type="submit" name="carica_verbale_firmato" value="1" class="btn btn-sm btn-primary fw-bold"><i class="fa fa-upload me-1" aria-hidden="true"></i>Carica la firma <?php echo $vs === 'segretario' ? 'del segretario' : 'del coordinatore'; ?></button>
                    </form>
                <?php endif; ?>
            <?php endif; ?>
        </div></div>
    </div>
    </div>
    <script nonce="<?php echo csp_nonce(); ?>">
    // I collegamenti interni (#presenze, #pr12, #ps-esiti…) aprono il passo che li contiene
    document.addEventListener('DOMContentLoaded', function () {
        function apri() {
            var h = location.hash; if (!h || h.length < 2) return;
            var el; try { el = document.querySelector(h); } catch (e) { return; }
            var pane = el && el.closest('.tab-pane'); if (!pane) return;
            var b = document.querySelector('[data-bs-target="#' + pane.id + '"]');
            if (b && window.bootstrap) { bootstrap.Tab.getOrCreateInstance(b).show(); if (el !== pane) el.scrollIntoView(); }
        }
        apri(); window.addEventListener('hashchange', apri);
    });
    </script>
    <?php else:
        // ── Elenco: consigli (schede) e sedute (prossime e passate) con lo stato di convocazione, presenze e verbale ──
        $oggi = date('Y-m-d');
        $n_pres = \App\Core\App::per($conn)->get(\App\Didattica\SedutaRepository::class)->conteggioPresenze();
        $f_cons = (int)($_GET['cons'] ?? 0);
        $sedute_vis = array_values(array_filter($sedute, fn($x) => !$f_cons || (int)$x['consiglio_id'] === $f_cons));
        $prossime = array_reverse(array_values(array_filter($sedute_vis, fn($x) => !$x['data'] || $x['data'] >= $oggi)));
        $passate = array_values(array_filter($sedute_vis, fn($x) => $x['data'] && $x['data'] < $oggi));
        $riga_seduta = function (array $x) use ($h, $base, $n_pres, $consigli) {
            $ts = $x['data'] ? strtotime($x['data']) : null;
            $gg = ['dom', 'lun', 'mar', 'mer', 'gio', 'ven', 'sab']; $mm = [1 => 'gen', 'feb', 'mar', 'apr', 'mag', 'giu', 'lug', 'ago', 'set', 'ott', 'nov', 'dic'];
            $badge = [];
            if (!empty($x['convocazione_il'])) $badge[] = '<span class="badge rounded-pill text-bg-light border"><i class="fa fa-envelope me-1" aria-hidden="true"></i>convocata</span>';
            if (!empty($n_pres[(int)$x['id']])) $badge[] = '<span class="badge rounded-pill text-bg-light border"><i class="fa fa-clipboard-user me-1" aria-hidden="true"></i>presenze</span>';
            $vs = STATI_VERBALE[$x['verbale_stato'] ?? ''] ?? null;
            if (($x['verbale_stato'] ?? '') !== '' && $vs) $badge[] = '<span class="badge rounded-pill" style="background:' . $vs[1] . ';"><i class="fa fa-file-signature me-1" aria-hidden="true"></i>' . $h($x['verbale_stato'] === 'firmato' ? 'verbale firmato' : 'verbale in firma') . '</span>';
            $cons = $x['consiglio_id'] ? ($consigli[(int)$x['consiglio_id']]['nome'] ?? '') : '';
            return '<a class="list-group-item list-group-item-action d-flex gap-3 align-items-center py-2" href="' . $base . '&amp;tab=sedute&amp;id=' . (int)$x['id'] . '">'
                . '<span class="dd-data text-center flex-shrink-0">' . ($ts ? '<span class="d-block small text-uppercase">' . $gg[(int)date('w', $ts)] . '</span><strong class="d-block fs-5 lh-1">' . date('d', $ts) . '</strong><span class="d-block small">' . date('m/Y', $ts) . '</span>' : '<strong>—</strong>') . '</span>'
                . '<span class="flex-grow-1 small ui-minw-0"><span class="fw-bold text-dark dd-due-righe">' . $h($x['organo']) . '</span>'
                . '<span class="text-secondary">' . ($x['ora_inizio'] ? 'ore ' . $h($x['ora_inizio']) . ' · ' : '') . ($x['luogo'] ? $h($x['luogo']) . ' · ' : '') . (int)$x['n_pratiche'] . ' pratiche</span> ' . implode(' ', $badge) . '</span>'
                . '<i class="fa fa-chevron-right text-secondary" aria-hidden="true"></i></a>';
        };
    ?>
    <style>
    .dd-cons { border-left: 4px solid var(--dibest-blu) !important; transition: box-shadow .15s; }
    .dd-cons:hover { box-shadow: 0 .5rem 1rem rgba(0,0,0,.08) !important; }
    .dd-cons.dd-off { border-left-color: #94a3b8 !important; opacity: .8; }
    .dd-due-righe { display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
    .dd-data { width: 60px; line-height: 1.2; background: #eff6ff; color: var(--dibest-blu-testo); border-radius: .5rem; padding: 4px 0; }
    .dd-chip { display: inline-flex; align-items: center; gap: 4px; background: var(--dibest-neutro-sfondo); border-radius: 999px; padding: 2px 10px; font-size: .75rem; color: #334155; }
    </style>
    <?php
    // Cose in sospeso per i consigli visibili: verbali da firmare, pratiche portate in seduta e non ancora decise, sedute senza data, consigli senza componenti
    $in_attesa_c = array_intersect_key(\App\Core\App::per($conn)->get(\App\Didattica\SedutaRepository::class)->praticheSenzaEsitoPerConsiglio(), $consigli_vis);
    $n_verbali_firma = count(array_filter($sedute, fn($x) => in_array($x['verbale_stato'] ?? '', ['segretario', 'coordinatore'], true)));
    $n_senza_data = count(array_filter($sedute, fn($x) => !$x['data']));
    $n_senza_comp = count(array_filter($consigli_vis, fn($c, $k) => !persone_consiglio($conn, (int)$k), ARRAY_FILTER_USE_BOTH));
    echo pn_percorso([
        ['numero' => $n_verbali_firma, 'testo' => 'Verbali in attesa di firma', 'nota' => 'dal segretario o dal coordinatore', 'href' => '#sedute-elenco', 'avviso' => $n_verbali_firma > 0],
        ['numero' => array_sum($in_attesa_c), 'testo' => 'Pratiche da decidere', 'nota' => 'portate in seduta, senza esito', 'href' => '#sedute-elenco'],
        ['numero' => $n_senza_data, 'testo' => 'Sedute senza data', 'nota' => 'da fissare', 'href' => '#sedute-elenco', 'avviso' => $n_senza_data > 0],
        ['numero' => $n_senza_comp, 'testo' => 'Consigli senza componenti', 'nota' => 'servono per le presenze', 'href' => '#consigli', 'avviso' => $n_senza_comp > 0],
    ], 'Cosa aspetta i consigli');
    ?>
    <div class="d-flex flex-wrap gap-2 align-items-center mb-2" id="consigli">
        <h2 class="h5 fw-bold mb-0"><i class="fa fa-landmark me-1 ui-c-pn-mod" aria-hidden="true"></i>Consigli dei corsi di studio</h2>
        <?php if (!$solo_ref && $consigli_vis): ?><span class="ms-auto"><?php echo pn_menu_riga([pn_voce_link($base . '&tab=sedute&consiglio=0', 'Nuovo consiglio', 'fa-plus')]); ?></span><?php endif; ?>
    </div>
    <p class="small text-secondary mb-2"><?php echo $solo_ref ? ($tutte_le_sedute ? 'Segui tutti i consigli dei corsi di studio' : 'Sei referente di questi consigli') . ': inserisci i componenti una volta sola, crea le sedute, segna le presenze e decidi sulle pratiche.' : "L'Ufficio didattico sceglie i referenti di ogni consiglio; i referenti inseriscono i componenti e gestiscono le sedute."; ?></p>
    <div class="row g-3 mb-4">
    <?php foreach ($consigli_vis as $k => $c):
        $nr = count(persone_consiglio($conn, $k, 'referente')); $nc = count(persone_consiglio($conn, $k));
        $sed_c = array_filter($sedute, fn($x) => (int)$x['consiglio_id'] === $k);
        $pross = null; foreach ($sed_c as $x) if ($x['data'] && $x['data'] >= $oggi) $pross = $x;
        $ultima = null; foreach ($sed_c as $x) if ($x['data'] && $x['data'] < $oggi) { $ultima = $x; break; }
        $stato_v = ['' => ['Non ancora inviato alla firma', 'attesa'], 'segretario' => ['Da firmare: segretario', 'attesa'], 'coordinatore' => ['Da firmare: coordinatore', 'attesa'], 'firmato' => ['Firmato', 'ok']]; ?>
        <div class="col-md-6 col-xl-4">
            <div class="card border-0 shadow-sm h-100 dd-cons<?php echo (int)$c['attivo'] ? '' : ' dd-off'; ?>" style="border-top:4px solid var(--pn-mod) !important;border-left:0 !important;"><div class="card-body d-flex flex-column">
                <div class="fw-bold dd-due-righe" title="<?php echo $h($c['nome']); ?>"><?php echo $h($c['nome']); ?></div>
                <div class="small text-secondary mb-2"><?php echo $c['coordinatore'] !== '' ? 'Coordinatore: ' . $h($c['coordinatore']) . ' · ' : ''; ?><span class="<?php echo $nc ? '' : 'text-danger fw-bold'; ?>"><?php echo $nc; ?> componenti</span> · <?php echo $nr; ?> referenti<?php echo !(int)$c['attivo'] ? ' · <span class="badge bg-secondary">non attivo</span>' : ''; ?></div>
                <div class="pn-riga"><span>Prossima seduta</span><?php echo $pross ? '<a class="fw-bold text-decoration-none" href="' . $base . '&amp;tab=sedute&amp;id=' . (int)$pross['id'] . '">' . date('d/m/Y', strtotime($pross['data'])) . '</a>' : pn_stato('Da fissare', 'attesa'); ?></div>
                <div class="pn-riga"><span>Pratiche da decidere</span><b><?php echo (int)($in_attesa_c[$k] ?? 0); ?></b></div>
                <div class="pn-riga"><span>Ultimo verbale<?php echo $ultima ? ' (' . date('d/m', strtotime($ultima['data'])) . ')' : ''; ?></span><?php if ($ultima): [$lv, $tv] = $stato_v[$ultima['verbale_stato'] ?? ''] ?? $stato_v['']; echo '<a href="' . $base . '&amp;tab=sedute&amp;id=' . (int)$ultima['id'] . '&amp;passo=firme" class="text-decoration-none">' . pn_stato($lv, $tv) . '</a>'; else: ?><span class="text-secondary">nessuno</span><?php endif; ?></div>
                <div class="d-flex gap-2 mt-3 pt-1">
                    <?php if ($pross): ?><a class="btn btn-sm fw-bold flex-fill ui-bg-pn-mod ui-bc-pn-mod ui-c-pn-mod-testo" href="<?php echo $base; ?>&amp;tab=sedute&amp;id=<?php echo (int)$pross['id']; ?>"><i class="fa fa-folder-open me-1" aria-hidden="true"></i>Apri la seduta</a>
                    <?php else: ?><a class="btn btn-sm fw-bold flex-fill ui-bg-pn-mod ui-bc-pn-mod ui-c-pn-mod-testo" href="<?php echo $base; ?>&amp;tab=sedute&amp;nuova=1&amp;consiglio_id=<?php echo $k; ?>"><i class="fa fa-calendar-plus me-1" aria-hidden="true"></i>Fissa una seduta</a><?php endif; ?>
                    <a class="btn btn-sm btn-outline-secondary flex-fill" href="<?php echo $base; ?>&amp;tab=sedute&amp;consiglio=<?php echo $k; ?>"><i class="fa fa-users me-1" aria-hidden="true"></i><?php echo $solo_ref ? 'Componenti' : 'Gestisci'; ?></a>
                </div>
            </div></div>
        </div>
    <?php endforeach; ?>
    <?php if (!$consigli_vis): ?><div class="col-12"><?php echo $solo_ref && $tutte_le_sedute
        ? ui_vuoto('fa-landmark', 'Non ci sono ancora consigli', "Quando l'Ufficio didattico crea un consiglio, lo trovi qui con le sue sedute.")
        : ($solo_ref
        ? ui_vuoto('fa-landmark', 'Non sei ancora referente di nessun consiglio', "Quando l'Ufficio didattico ti sceglie come referente di un consiglio, lo trovi qui con le sue sedute.")
        : ui_vuoto('fa-landmark', 'Non ci sono ancora consigli', 'Crea il primo consiglio, poi aggiungi i componenti e fissa le sedute.', $base . '&tab=sedute&consiglio=0', 'Crea il primo consiglio')); ?></div><?php endif; ?>
    </div>

    <div class="d-flex flex-wrap gap-2 align-items-center mb-2" id="sedute-elenco">
        <h2 class="h5 fw-bold mb-0"><i class="fa fa-calendar-days me-1 ui-c-pn-mod" aria-hidden="true"></i>Sedute</h2>
        <form method="GET" class="d-flex gap-1 ms-auto"><input type="hidden" name="p_id" value="<?php echo (int)$filtro_p; ?>"><input type="hidden" name="tab" value="sedute">
            <select class="form-select form-select-sm ui-maxw-320" name="cons" data-auto-submit aria-label="Filtra per consiglio"><option value="0">Tutti i consigli</option>
                <?php foreach ($consigli_vis as $k => $c): ?><option value="<?php echo $k; ?>"<?php echo $f_cons === $k ? ' selected' : ''; ?>><?php echo $h(mb_strimwidth($c['nome'], 0, 70, '…')); ?></option><?php endforeach; ?></select></form>
        <?php if (!$solo_ref): ?><a href="<?php echo $base; ?>&amp;tab=sedute&amp;nuova=1" class="btn btn-primary btn-sm fw-bold"><i class="fa fa-plus-circle me-1" aria-hidden="true"></i>Nuova seduta</a><?php endif; ?>
        <?php echo pn_menu_riga([pn_voce_link($base . '&tab=sedute&archivio=1', 'Archivio verbali', 'fa-box-archive')]); ?>
    </div>
    <div class="row g-3">
        <div class="col-lg-6">
            <div class="card border-0 shadow-sm h-100"><div class="card-header bg-white fw-bold small">Prossime (<?php echo count($prossime); ?>)</div>
                <div class="list-group list-group-flush"><?php foreach ($prossime as $x) echo $riga_seduta($x); ?><?php if (!$prossime): ?><div class="list-group-item small text-muted">Nessuna seduta in programma.</div><?php endif; ?></div></div>
        </div>
        <div class="col-lg-6">
            <div class="card border-0 shadow-sm h-100"><div class="card-header bg-white fw-bold small">Passate (<?php echo count($passate); ?>)</div>
                <div class="list-group list-group-flush ui-maxh-560 ui-ov-auto"><?php foreach ($passate as $x) echo $riga_seduta($x); ?><?php if (!$passate): ?><div class="list-group-item small text-muted">Nessuna.</div><?php endif; ?></div></div>
        </div>
    </div>
    <p class="small text-secondary mt-3 mb-0"><i class="fa fa-circle-info me-1" aria-hidden="true"></i>In ogni seduta: convocazione per email (facoltativa) → presenze → pratiche con le decisioni → esiti agli studenti con l'estratto → verbale in Word e firma PAdES del segretario e del coordinatore.</p>
    <?php endif; ?>
<script nonce="<?php echo csp_nonce(); ?>">
// «Vai al passo» del riquadro «Prossimo passo» (chiamata da data-on-click, vedi assets/js/azioni.js)
function sedutaVaiAlPasso(id) {
    var b = document.querySelector('[data-bs-target="#' + id + '"]');
    if (b) { b.click(); b.scrollIntoView({ behavior: 'smooth', block: 'center' }); }
}
</script>
