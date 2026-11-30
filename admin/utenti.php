<?php
// utenti.php - Gestione Unificata Utenti, Gruppi e Abilitazioni
require_once 'admin_header.php';

if (!$is_full_admin) nega_accesso_pannello("Accesso negato. Riservato agli amministratori globali.");

function admin_redirect($url) {
    vai_a($url);
}


// ==============================================================================
// BACKEND: UTENTI & GRUPPI
// ==============================================================================

if (isset($_POST['add_nuovo_ruolo'])) {
    csrf_verify($_POST['csrf_token'] ?? '');
    $nome_ruolo = trim($_POST['nome_ruolo'] ?? '');
    if (!empty($nome_ruolo)) {
        \App\Core\App::get(\App\Auth\RuoloRepository::class)->crea($nome_ruolo);
        registra_log_audit($conn, "Creazione Gruppo", ["Nome" => $conn->real_escape_string($nome_ruolo)]);
        flash_set("Gruppo creato!");
    }
    admin_redirect("utenti.php?p_id=$filtro_p");
}

if (isset($_POST['change_user_role'])) {
    csrf_verify($_POST['csrf_token'] ?? '');
    $u_id_mod    = (int)$_POST['utente_id'];
    $r_id_mod    = (int)$_POST['ruolo_id'];
    $sec_roles   = isset($_POST['ruoli_secondari']) && is_array($_POST['ruoli_secondari'])
                   ? implode(',', array_map('intval', $_POST['ruoli_secondari'])) : '';
    $nome_mod    = trim($_POST['nome']    ?? '');
    $cognome_mod = trim($_POST['cognome'] ?? '');
    $email_mod   = trim($_POST['email']   ?? '');
    $repo_utenti = \App\Core\App::get(\App\Auth\UtenteRepository::class);
    $avviso_admin = \App\Core\App::get(\App\Auth\AvvisoAmministratori::class);
    $u_prima = $repo_utenti->perId($u_id_mod);
    $admin_prima = $avviso_admin->destinatari();
    $repo_utenti->aggiornaDaAdmin($u_id_mod, $r_id_mod, $sec_roles,
        !empty($nome_mod) ? $nome_mod : null, $cognome_mod, !empty($email_mod) ? $email_mod : null);
    registra_log_audit($conn, "Modifica Utente", ["ID" => $u_id_mod, "Ruolo" => $r_id_mod]);
    $avviso_admin->seCambiato($u_prima, $repo_utenti->perId($u_id_mod), $admin_prima, (int)$_SESSION['utente_id'], (string)($_SERVER['REMOTE_ADDR'] ?? ''));
    flash_set("Utente aggiornato!");
    admin_redirect("utenti.php?p_id=$filtro_p");
}

if (isset($_POST['del_user'])) {
    csrf_verify($_POST['csrf_token'] ?? '');
    $u_del_id = (int)$_POST['del_user'];
    if ($u_del_id !== (int)$_SESSION['utente_id']) {
        $repo_utenti = \App\Core\App::get(\App\Auth\UtenteRepository::class);
        $avviso_admin = \App\Core\App::get(\App\Auth\AvvisoAmministratori::class);
        $u_prima = $repo_utenti->perId($u_del_id);
        $admin_prima = $avviso_admin->destinatari();
        $repo_utenti->eliminaConPrenotazioni($u_del_id);
        registra_log_audit($conn, "Eliminazione Utente", ["ID" => $u_del_id]);
        $avviso_admin->seCambiato($u_prima, $repo_utenti->perId($u_del_id), $admin_prima, (int)$_SESSION['utente_id'], (string)($_SERVER['REMOTE_ADDR'] ?? ''));
        flash_set("Utente eliminato!");
    } else {
        flash_set("Non puoi eliminare il tuo account.", 'danger');
    }
    admin_redirect("utenti.php?p_id=$filtro_p");
}

// Email scelta a mano e mai confermata: il pannello manda il codice di conferma ALLA PERSONA (al suo indirizzo), che lo scrive nel suo profilo
// (App\Auth\VerificaEmail::richiediDalPannello); oppure l'amministratore, se è sicuro che l'email è sua, la segna verificata senza codice (sotto)
if (isset($_POST['manda_codice_email'])) {
    csrf_verify($_POST['csrf_token'] ?? '');
    $u_codice_id = (int)$_POST['manda_codice_email'];
    $err_codice = \App\Core\App::get(\App\Auth\VerificaEmail::class)->richiediDalPannello($u_codice_id);
    if ($err_codice === null) registra_log_audit($conn, "Pannello: codice di conferma email mandato", ["ID" => $u_codice_id]);
    flash_set($err_codice ?? "Codice mandato all'indirizzo della persona. L'email risulta confermata solo quando lei scrive il codice nel suo profilo.", $err_codice === null ? 'success' : 'danger');
    admin_redirect("utenti.php?p_id=$filtro_p");
}
// La pagina è solo degli amministratori globali ($is_full_admin in cima): chi preme si fa garante che l'email è della persona
if (isset($_POST['verifica_email_admin'])) {
    csrf_verify($_POST['csrf_token'] ?? '');
    $u_ver_id = (int)$_POST['verifica_email_admin'];
    $u_ver = \App\Core\App::get(\App\Auth\UtenteRepository::class)->perId($u_ver_id);
    $err_ver = \App\Core\App::get(\App\Auth\VerificaEmail::class)->verificaDalPannello($u_ver_id);
    if ($err_ver === null) registra_log_audit($conn, "Pannello: email segnata verificata dall'amministratore", ["ID" => $u_ver_id, "Email" => (string)($u_ver['email'] ?? '')]);
    flash_set($err_ver ?? "Email segnata come verificata: da ora le prenotazioni e i compiti legati a questo indirizzo sono della persona.", $err_ver === null ? 'success' : 'danger');
    admin_redirect("utenti.php?p_id=$filtro_p");
}

// ==============================================================================
// BACKEND: ABILITAZIONI PER PERIMETRO
// Nell'area corrente: tutta l'area (anche le impostazioni) oppure una parte: tutti i progetti, tutti gli eventi
// e/o attività scelte. Formazione Scuola Lavoro (tutte le aree): tutto oppure solo convenzioni / anagrafe scuole.
// Dentro il perimetro si gestisce tutto (attività, iscritti, sondaggi, moduli, attestati, statistiche).
// ==============================================================================

// Perimetro scelto nel modulo (scheda dell'utente o "Abilita una persona")
function leggi_perimetro_post(): array {
    return \App\Auth\Abilitazioni\Perimetri::daModulo($_POST);
}

// [[ambito, pagina_id, eventi_ids], …] corrispondenti al perimetro
function ambiti_da_perimetro(array $p, int $pagina_id): array {
    return \App\Auth\Abilitazioni\Perimetri::ambiti($p, $pagina_id);
}

// Sostituisce le abilitazioni dell'utente nell'area e quelle FSL con il perimetro scelto
function salva_perimetro($conn, int $uid, int $pagina_id, array $p, int $da): void {
    \App\Core\App::per($conn)->get(\App\Auth\Abilitazioni\ServizioPerimetri::class)->salva($uid, $pagina_id, $p, $da);
}

// Descrizione breve per riepiloghi e messaggi
function testo_perimetro(array $p, array $titoli_att = []): string {
    return \App\Auth\Abilitazioni\Perimetri::testo($p, $titoli_att, MODULI_PORTALE);
}

if (isset($_POST['salva_abilitazioni'])) {
    csrf_verify($_POST['csrf_token'] ?? '');
    $u_id = (int)$_POST['utente_id'];
    if ($u_id > 0 && $filtro_p > 0) {
        $p_sc = leggi_perimetro_post();
        salva_perimetro($conn, $u_id, $filtro_p, $p_sc, (int)$_SESSION['utente_id']);
        registra_log_audit($conn, "Abilitazioni salvate", ["Utente" => $u_id, "Area" => $filtro_p, "Perimetro" => testo_perimetro($p_sc)]);
        flash_set("Abilitazioni salvate: " . testo_perimetro($p_sc) . ".");
    }
    admin_redirect("utenti.php?p_id=$filtro_p");
}

// Abilitazione di una persona scelta dall'anagrafe di Ateneo (o indicata per email): se ha già fatto accesso
// vale subito, altrimenti resta in attesa e si attiva al suo primo login con quell'email
if (isset($_POST['abilita_da_anagrafe'])) {
    csrf_verify($_POST['csrf_token'] ?? '');
    $email_ab = strtolower(trim((string)($_POST['email'] ?? '')));
    $pid_ab   = trim((string)($_POST['persona_id'] ?? ''));
    $pers_ab  = persona_ateneo($conn, $pid_ab);
    $nome_ab  = $pers_ab ? nome_persona($pers_ab) : mb_substr(trim((string)($_POST['nominativo'] ?? '')), 0, 200);
    $p_ab = leggi_perimetro_post();
    $ambiti_ab = ambiti_da_perimetro($p_ab, $filtro_p);
    if ($filtro_p <= 0 || !filter_var($email_ab, FILTER_VALIDATE_EMAIL) || !$ambiti_ab) {
        flash_set("Abilitazione non salvata: servono un'email valida e almeno una cosa da abilitare.", 'danger');
        admin_redirect("utenti.php?p_id=$filtro_p");
    }
    $u_ab = \App\Core\App::get(\App\Auth\UtenteRepository::class)->perEmailOPersona($email_ab, $pid_ab);
    if ($u_ab) {
        salva_perimetro($conn, (int)$u_ab['id'], $filtro_p, $p_ab, (int)$_SESSION['utente_id']);
        registra_log_audit($conn, "Abilitazioni salvate", ["Utente" => (int)$u_ab['id'], "Area" => $filtro_p, "Perimetro" => testo_perimetro($p_ab), "Da anagrafe" => $nome_ab]);
        flash_set(($nome_ab ?: $email_ab) . " è abilitato/a: " . testo_perimetro($p_ab) . ".");
    } else {
        $pid_s = $pers_ab['id'] ?? null; $da = (int)$_SESSION['utente_id'];
        \App\Core\App::get(\App\Auth\Abilitazioni\ServizioPerimetri::class)->mettiInAttesa($email_ab, $pid_s, $nome_ab, $filtro_p, $ambiti_ab, $da);
        registra_log_audit($conn, "Abilitazione in attesa del primo accesso", ["Email" => $email_ab, "Area" => $filtro_p, "Perimetro" => testo_perimetro($p_ab)]);
        flash_set(($nome_ab ?: $email_ab) . " non ha ancora fatto accesso al portale: l'abilitazione (" . testo_perimetro($p_ab) . ") si attiverà al suo primo accesso con $email_ab.");
    }
    admin_redirect("utenti.php?p_id=$filtro_p");
}

if (isset($_POST['annulla_attesa'])) {
    csrf_verify($_POST['csrf_token'] ?? '');
    $id_att = (int)$_POST['annulla_attesa'];
    $em_att_ann = \App\Core\App::get(\App\Auth\Abilitazioni\ServizioPerimetri::class)->annullaAttesa($id_att, (int)$filtro_p);
    if ($em_att_ann !== null) {
        registra_log_audit($conn, "Annullata abilitazione in attesa", ["Email" => $em_att_ann, "Area" => $filtro_p]);
        flash_set("Abilitazione in attesa annullata.");
    }
    admin_redirect("utenti.php?p_id=$filtro_p");
}

// Attiva / disattiva le email sulle prenotazioni per un gestore dell'area corrente
if (isset($_POST['toggle_notifiche'])) {
    csrf_verify($_POST['csrf_token'] ?? '');
    $u_id   = (int)$_POST['utente_id'];
    $attiva = ($_POST['toggle_notifiche'] === '1');
    if ($u_id > 0 && $filtro_p > 0) {
        set_notifica_gestore($conn, $filtro_p, $u_id, $attiva);
        registra_log_audit($conn, $attiva ? "Attivate notifiche prenotazioni" : "Disattivate notifiche prenotazioni", ["Utente" => $u_id, "Area" => $filtro_p]);
        flash_set($attiva ? "Notifiche email sulle prenotazioni attivate." : "Notifiche email sulle prenotazioni disattivate.");
    }
    admin_redirect("utenti.php?p_id=$filtro_p");
}

if (isset($_POST['remove_user_all'])) {
    csrf_verify($_POST['csrf_token'] ?? '');
    $u_id = (int)$_POST['utente_id'];
    if ($filtro_p > 0) {
        salva_perimetro($conn, $u_id, $filtro_p, ['area' => 'nessuno', 'tipi' => [], 'attivita' => [], 'fsl' => 'nessuno', 'fsl_parti' => [], 'moduli' => []], (int)$_SESSION['utente_id']);
        registra_log_audit($conn, "Revoca abilitazioni", ["Utente" => $u_id, "Area" => $filtro_p]);
        flash_set("Abilitazioni revocate (quest'area e Formazione Scuola Lavoro).");
    }
    admin_redirect("utenti.php?p_id=$filtro_p");
}

// ==============================================================================
// PREPARAZIONE DATI
// ==============================================================================

$in_attesa = [];
if ($filtro_p > 0) {
    $in_attesa = \App\Core\App::get(\App\Auth\Abilitazioni\AbilitazioniAttesaRepository::class)->perArea((int)$filtro_p);
}
$ruoli = get_ruoli($conn);
$ruoli_map = [];
foreach ($ruoli as $r) $ruoli_map[(int)$r['id']] = $r['nome'];
// Gruppi di ciascun utente (ruolo principale + gruppi secondari), per il filtro per gruppo dell'elenco
$gruppi_utente = fn(array $x) => array_values(array_unique(array_filter(array_map('intval', array_merge([(int)($x['ruolo_id'] ?? 5)], explode(',', (string)($x['ruoli_secondari'] ?? '')))))));

$utenti = [];
// Ruolo in Ateneo di chi è collegato all'anagrafe (letto a parte: le due tabelle possono avere collation diverse)
$pers_ut = [];
$pers_ut = \App\Core\App::get(\App\Auth\UtenteRepository::class)->personaleAteneoPerId();
foreach (\App\Core\App::get(\App\Auth\UtenteRepository::class)->tutti() as $row) {
    $row['ruolo_nome'] = $ruoli_map[(int)($row['ruolo_id'] ?? 5)] ?? 'Ospiti';
    if (!empty($row['persona_id']) && ($pu = $pers_ut[$row['persona_id']] ?? null)) {
        $row['ateneo_ruolo'] = $pu['ruolo']; $row['ateneo_struttura'] = $pu['struttura']; $row['ateneo_gruppo'] = $pu['gruppo']; $row['ateneo_attivo'] = $pu['attivo'];
    }
    $utenti[] = $row;
}

$eventi_area   = []; $tipo_att = []; $arch_att = [];
$mappa_gestori = [];
if ($filtro_p > 0) {
    $abil_repo = \App\Core\App::get(\App\Auth\Abilitazioni\AbilitazioniRepository::class);
    foreach ($abil_repo->attivitaDellArea((int)$filtro_p) as $e) { $eventi_area[$e['id']] = $e['titolo']; $tipo_att[$e['id']] = $e['tipo'] === 'progetto' ? 'progetto' : 'evento'; $arch_att[$e['id']] = (int)$e['archiviato']; }

    if ($pr = $abil_repo->gestoriArea((int)$filtro_p)) {
        $pj = json_decode($pr['permessi_gestori_json'] ?: '{}', true) ?: [];
        foreach ($pj as $uid => $perms)
            $mappa_gestori[(int)$uid] = ['ambito' => 'tutti', 'permessi' => $perms, 'eventi_ids' => [], 'eventi' => []];
        // Gestore principale (campo legacy): riceve le notifiche, quindi deve comparire qui
        $uid_princ = (int)($pr['gestore_utente_id'] ?? 0);
        if ($uid_princ > 0 && !isset($mappa_gestori[$uid_princ]))
            $mappa_gestori[$uid_princ] = ['ambito' => 'tutti', 'permessi' => ['full'], 'eventi_ids' => [], 'eventi' => []];
        foreach (array_filter(array_map('trim', explode(',', $pr['gestori_utenti_ids'] ?? ''))) as $uid)
            if (!isset($mappa_gestori[(int)$uid]))
                $mappa_gestori[(int)$uid] = ['ambito' => 'tutti', 'permessi' => ['eventi','iscritti','sondaggi','form'], 'eventi_ids' => [], 'eventi' => []];
    }
    foreach ($abil_repo->gestoriAttivitaAreaConTitolo((int)$filtro_p) as $er) {
        $eid = $er['id']; $etit = $er['titolo'];
        $ej  = json_decode($er['permessi_gestori_json'] ?: '{}', true) ?: [];
        foreach ($ej as $uid => $perms) {
            $uid = (int)$uid;
            if (!isset($mappa_gestori[$uid])) $mappa_gestori[$uid] = ['ambito' => 'specifici', 'permessi' => [], 'eventi_ids' => [], 'eventi' => []];
            if ($mappa_gestori[$uid]['ambito'] !== 'tutti') {
                if (!in_array($eid, $mappa_gestori[$uid]['eventi_ids'])) { $mappa_gestori[$uid]['eventi_ids'][] = $eid; $mappa_gestori[$uid]['eventi'][] = $etit; }
                $mappa_gestori[$uid]['permessi'] = array_unique(array_merge($mappa_gestori[$uid]['permessi'], $perms));
            }
        }
        foreach (array_filter(array_map('trim', explode(',', $er['gestori_utenti_ids'] ?? ''))) as $uid) {
            $uid = (int)$uid;
            if (!isset($mappa_gestori[$uid])) $mappa_gestori[$uid] = ['ambito' => 'specifici', 'permessi' => ['eventi','iscritti'], 'eventi_ids' => [], 'eventi' => []];
            if ($mappa_gestori[$uid]['ambito'] !== 'tutti' && !in_array($eid, $mappa_gestori[$uid]['eventi_ids'])) {
                $mappa_gestori[$uid]['eventi_ids'][] = $eid; $mappa_gestori[$uid]['eventi'][] = $etit;
            }
        }
    }
    // Chi riceve le email sulle prenotazioni (null = mai configurato → tutti i gestori)
    $notifiche_attive = get_notifiche_gestori_attive($conn, $filtro_p);
}

// Perimetro di ciascun utente nell'area corrente e nella FSL (per i riepiloghi e i moduli)
$PERIMETRO_VUOTO = ['area' => 'nessuno', 'tipi' => [], 'attivita' => [], 'fsl' => 'nessuno', 'fsl_parti' => [], 'moduli' => []];
$perimetri = [];
foreach ($mappa_gestori as $uid_m => $g_m) {
    $p_m = $PERIMETRO_VUOTO;
    if ($g_m['ambito'] === 'tutti') $p_m['area'] = 'area';
    else { $p_m['area'] = 'parziale'; $p_m['attivita'] = array_map('intval', $g_m['eventi_ids']); }
    $perimetri[(int)$uid_m] = $p_m;
}
foreach (\App\Core\App::get(\App\Auth\Abilitazioni\AbilitazioniRepository::class)->perimetriArea((int)$filtro_p) as $x_amb) {
    $uid_m = (int)$x_amb['utente_id'];
    $p_m = $perimetri[$uid_m] ?? $PERIMETRO_VUOTO;
    if (in_array($x_amb['tipo'], ['progetti', 'eventi'], true) && (int)$x_amb['pagina_id'] === (int)$filtro_p && $p_m['area'] !== 'area') { $p_m['area'] = 'parziale'; $p_m['tipi'][] = $x_amb['tipo']; }
    if ($x_amb['tipo'] === 'fsl') { $p_m['fsl'] = 'tutto'; $p_m['fsl_parti'] = []; }
    if (in_array($x_amb['tipo'], ['fsl_convenzioni', 'fsl_scuole'], true) && $p_m['fsl'] !== 'tutto') { $p_m['fsl'] = 'parziale'; $p_m['fsl_parti'][] = $x_amb['tipo']; }
    if (str_starts_with($x_amb['tipo'], 'modulo_')) $p_m['moduli'][] = substr($x_amb['tipo'], 7);
    $perimetri[$uid_m] = $p_m;
}
// Abilitati alla FSL (valgono in tutte le aree)
$abilitati_fsl = array_filter($perimetri, fn($p) => $p['fsl'] !== 'nessuno' || !empty($p['moduli']));
// Abilitati su qualcosa dell'area corrente
$abilitati_area = array_filter($perimetri, fn($p) => $p['area'] !== 'nessuno');

// Controlli del perimetro (scheda utente e "Abilita una persona"); $pref rende unici gli id
function html_perimetro(string $pref, array $p, string $titolo_area, array $eventi_area, array $tipo_att, array $arch_att): string {
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $chk = fn($c) => $c ? ' checked' : '';
    $o = '<div class="row g-3 perimetro" data-pref="' . $h($pref) . '">';
    // Area corrente
    $o .= '<div class="col-lg-7"><fieldset class="p-2 border rounded bg-white h-100"><legend class="form-label small fw-bold mb-1 float-none w-auto px-1">In quest\'area: ' . $h($titolo_area) . '</legend>';
    foreach (['nessuno' => 'Nessuna abilitazione', 'area' => "Tutta l'area (attività, iscritti, sondaggi, moduli, statistiche e impostazioni)", 'parziale' => 'Solo una parte:'] as $v => $l) {
        $o .= '<div class="form-check"><input class="form-check-input per-area" type="radio" name="area_perimetro" id="' . $pref . 'a_' . $v . '" value="' . $v . '"' . $chk($p['area'] === $v) . '><label class="form-check-label small' . ($v === 'area' ? ' fw-bold' : '') . '" for="' . $pref . 'a_' . $v . '">' . $h($l) . '</label></div>';
    }
    $o .= '<div class="per-parziale ms-4 mt-1"' . ($p['area'] === 'parziale' ? '' : ' hidden') . '>'
        . '<div class="form-check"><input class="form-check-input" type="checkbox" name="area_tipi[]" value="progetti" id="' . $pref . 't_pr"' . $chk(in_array('progetti', $p['tipi'], true)) . '><label class="form-check-label small" for="' . $pref . 't_pr">Tutti i progetti <span class="text-muted">(anche quelli creati dopo)</span></label></div>'
        . '<div class="form-check"><input class="form-check-input" type="checkbox" name="area_tipi[]" value="eventi" id="' . $pref . 't_ev"' . $chk(in_array('eventi', $p['tipi'], true)) . '><label class="form-check-label small" for="' . $pref . 't_ev">Tutti gli eventi <span class="text-muted">(anche quelli creati dopo)</span></label></div>'
        . '<label class="form-label small mt-2 mb-1" for="' . $pref . 'att">Attività scelte</label><select name="attivita[]" id="' . $pref . 'att" class="form-select form-select-sm per-att" multiple size="5">';
    foreach (['progetto' => 'Progetti', 'evento' => 'Eventi'] as $tp => $lbl) {
        $grp = array_filter($eventi_area, fn($id) => ($tipo_att[$id] ?? 'evento') === $tp, ARRAY_FILTER_USE_KEY);
        if (!$grp) continue;
        $o .= '<optgroup label="' . $lbl . '">';
        foreach ($grp as $id => $tit) $o .= '<option value="' . (int)$id . '"' . (in_array((int)$id, $p['attivita'], true) ? ' selected' : '') . '>' . $h($tit) . (!empty($arch_att[$id]) ? ' (archiviato)' : '') . '</option>';
        $o .= '</optgroup>';
    }
    $o .= '</select></div></fieldset></div>';
    // Formazione Scuola Lavoro
    $o .= '<div class="col-lg-5"><fieldset class="p-2 border rounded bg-white h-100"><legend class="form-label small fw-bold mb-1 float-none w-auto px-1">Formazione Scuola Lavoro (tutte le aree)</legend>';
    foreach (['nessuno' => 'Nessuna abilitazione', 'tutto' => 'Tutto: pannello FSL e attività FSL di tutte le aree, con iscritti, sondaggi e attestati', 'parziale' => 'Solo:'] as $v => $l) {
        $o .= '<div class="form-check"><input class="form-check-input per-fsl" type="radio" name="fsl_perimetro" id="' . $pref . 'f_' . $v . '" value="' . $v . '"' . $chk($p['fsl'] === $v) . '><label class="form-check-label small' . ($v === 'tutto' ? ' fw-bold' : '') . '" for="' . $pref . 'f_' . $v . '">' . $h($l) . '</label></div>';
    }
    $o .= '<div class="per-fsl-parti ms-4 mt-1"' . ($p['fsl'] === 'parziale' ? '' : ' hidden') . '>'
        . '<div class="form-check"><input class="form-check-input" type="checkbox" name="fsl_parti[]" value="fsl_convenzioni" id="' . $pref . 'fc"' . $chk(in_array('fsl_convenzioni', $p['fsl_parti'], true)) . '><label class="form-check-label small" for="' . $pref . 'fc">Convenzioni</label></div>'
        . '<div class="form-check"><input class="form-check-input" type="checkbox" name="fsl_parti[]" value="fsl_scuole" id="' . $pref . 'fs"' . $chk(in_array('fsl_scuole', $p['fsl_parti'], true)) . '><label class="form-check-label small" for="' . $pref . 'fs">Anagrafe scuole</label></div>'
        . '</div></fieldset></div>';
    // Moduli interi (tutte le aree del modulo, anche quelle create dopo)
    $o .= '<div class="col-12"><fieldset class="p-2 border rounded bg-white"><legend class="form-label small fw-bold mb-1 float-none w-auto px-1">Moduli interi (tutte le aree del modulo, anche quelle create dopo)</legend><div class="d-flex flex-wrap gap-3">';
    foreach (['orientamento' => 'Eventi e seminari (comprende anche la Formazione Scuola Lavoro)', 'calendari' => 'Prenotazioni e risorse', 'didattica' => 'Didattica', 'forms' => 'MyForms', 'amministrazione' => 'Amministrazione (tutto il modulo)', 'pubblicazioni' => 'Amministrazione · Richieste di pubblicazione (solo questa parte)'] as $k_m => $l_m) {
        $o .= '<div class="form-check"><input class="form-check-input" type="checkbox" name="moduli[]" value="' . $k_m . '" id="' . $pref . 'm_' . $k_m . '"' . $chk(in_array($k_m, $p['moduli'] ?? [], true)) . '><label class="form-check-label small" for="' . $pref . 'm_' . $k_m . '">' . $h($l_m) . '</label></div>';
    }
    $o .= '</div></fieldset></div></div>';
    return $o;
}

// Riepilogo in cima: amministratori del portale e abilitati di ogni area (intera area o singoli eventi)
$utenti_per_id = [];
foreach ($utenti as $u_r) $utenti_per_id[(int)$u_r['id']] = $u_r;
$amministratori = array_filter($utenti, fn($x) => (int)($x['ruolo_id'] ?? 5) === 1 || in_array('1', array_map('trim', explode(',', $x['ruoli_secondari'] ?? '')), true));
$ids_amministratori = array_map('intval', array_column($amministratori, 'id'));
$panoramica_aree = [];
foreach ($pagine_disponibili as $pa) {
    $ids_intera = ids_gestori_da_campi($pa['gestore_utente_id'] ?? 0, $pa['gestori_utenti_ids'] ?? '', $pa['permessi_gestori_json'] ?? '');
    $ids_eventi = [];
    foreach (\App\Core\App::get(\App\Auth\Abilitazioni\AbilitazioniRepository::class)->gestoriAttivitaArea((int)$pa['id']) as $ge) {
        foreach (ids_gestori_da_campi(0, $ge['gestori_utenti_ids'], $ge['permessi_gestori_json']) as $id_g) if (!in_array($id_g, $ids_intera, true)) $ids_eventi[$id_g] = true;
    }
    foreach (\App\Core\App::get(\App\Auth\Abilitazioni\AbilitazioniRepository::class)->utentiConPerimetriInArea((int)$pa['id']) as $id_ga) if (!in_array($id_ga, $ids_intera, true)) $ids_eventi[$id_ga] = true;
    $panoramica_aree[] = ['a' => $pa, 'intera' => $ids_intera, 'eventi' => array_keys($ids_eventi)];
}
$nome_utente = fn(int $id) => isset($utenti_per_id[$id]) ? trim(mb_strtoupper($utenti_per_id[$id]['cognome'] . ' ' . $utenti_per_id[$id]['nome'])) : "Utente #$id (non più presente)";
$etichette_perm = ['full' => 'Admin area', 'eventi' => 'Eventi', 'iscritti' => 'Iscritti', 'sondaggi' => 'Sondaggi', 'form' => 'Form'];
// Scheda di una persona (anagrafica, gruppi, abilitazioni): si scrive solo per chi la apre (richiesta ?scheda=ID dall'elenco), non per tutti nell'elenco
$corpo_utente = function (array $u) use ($ruoli, $filtro_p, $page_cfg, $eventi_area, $tipo_att, $arch_att, $perimetri, $PERIMETRO_VUOTO): void {
    $uid       = (int)$u['id'];
    $u_sec_arr = array_filter(explode(',', $u['ruoli_secondari'] ?? ''));
    $is_admin  = (int)($u['ruolo_id'] ?? 5) === 1;
    $pu        = $perimetri[$uid] ?? null;
?>
<div class="usr-body">

            <!-- SEZIONE 1: ANAGRAFICA -->
            <div class="usr-section">
                <div class="usr-section-label"><i class="fa fa-id-card"></i>Anagrafica</div>
                <form method="POST" class="row g-2 align-items-end">
                    <?php csrf_field(); ?>
                    <input type="hidden" name="utente_id" value="<?php echo $uid; ?>">
                    <input type="hidden" name="ruolo_id" value="<?php echo $u['ruolo_id']; ?>">
                    <?php foreach ($u_sec_arr as $sr): ?><input type="hidden" name="ruoli_secondari[]" value="<?php echo (int)$sr; ?>"><?php endforeach; ?>
                    <div class="col-sm-3">
                        <label class="form-label small fw-bold mb-1">Nome</label>
                        <input aria-label="Nome" type="text" name="nome" class="form-control form-control-sm" value="<?php echo htmlspecialchars($u['nome'] ?? ''); ?>" required>
                    </div>
                    <div class="col-sm-3">
                        <label class="form-label small fw-bold mb-1">Cognome</label>
                        <input aria-label="Cognome" type="text" name="cognome" class="form-control form-control-sm" value="<?php echo htmlspecialchars($u['cognome'] ?? ''); ?>">
                    </div>
                    <div class="col-sm-4">
                        <label class="form-label small fw-bold mb-1">Email</label>
                        <input aria-label="Email" type="email" name="email" class="form-control form-control-sm" value="<?php echo htmlspecialchars($u['email'] ?? ''); ?>">
                    </div>
                    <div class="col-sm-2">
                        <button type="submit" name="change_user_role" class="btn btn-sm btn-primary fw-bold w-100">Salva</button>
                    </div>
                </form>
                <?php if (\App\Auth\EmailNonVerificata::indirizzo($u) !== null): ?>
                <form method="POST" class="mt-2 d-flex flex-wrap align-items-center gap-2 ui-fs-80">
                    <?php csrf_field(); ?>
                    <span class="badge ui-bg-attenzione-sfondo ui-c-attenzione-testo"><i class="fa fa-envelope-circle-check me-1" aria-hidden="true"></i>email non verificata</span>
                    <span class="text-secondary">L'ha scelta la persona (o il pannello) e non l'ha confermata: non le dà compiti né permessi. La conferma con il codice; se sei sicuro che l'indirizzo è suo, puoi verificarla tu.</span>
                    <button type="submit" name="manda_codice_email" value="<?php echo $uid; ?>" class="btn btn-sm btn-outline-primary fw-bold" data-confirm="Mandare il codice di conferma all'indirizzo di questa persona?"><i class="fa fa-paper-plane me-1" aria-hidden="true"></i>Manda il codice di conferma</button>
                    <button type="submit" name="verifica_email_admin" value="<?php echo $uid; ?>" class="btn btn-sm btn-outline-success fw-bold" data-conferma="Sei sicuro che <?php echo htmlspecialchars((string)($u['email'] ?? '')); ?> è di <?php echo htmlspecialchars(trim(($u['nome'] ?? '') . ' ' . ($u['cognome'] ?? ''))); ?>? Da verificata, la persona vede le prenotazioni e riceve i compiti legati a questo indirizzo. Resta scritto nel registro." data-conferma-pulsante="Sì, è sua: verifica"><i class="fa fa-circle-check me-1" aria-hidden="true"></i>Verifica tu l'email</button>
                </form>
                <?php endif; ?>
                <?php if (!empty($u['codice_fiscale']) || !empty($u['matricola_studente']) || !empty($u['matricola_dipendente'])): ?>
                <div class="mt-2 d-flex gap-2 flex-wrap ui-fs-80 ui-c-testo-secondario">
                    <?php if (!empty($u['codice_fiscale'])): ?><span>CF: <code><?php echo htmlspecialchars($u['codice_fiscale']); ?></code></span><?php endif; ?>
                    <?php if (!empty($u['matricola_studente'])): ?><span>Matricola studente: <strong><?php echo htmlspecialchars($u['matricola_studente']); ?></strong></span><?php endif; ?>
                    <?php if (!empty($u['matricola_dipendente'])): ?><span>Matricola dipendente: <strong><?php echo htmlspecialchars($u['matricola_dipendente']); ?></strong></span><?php endif; ?>
                </div>
                <?php endif; ?>
            </div>

            <!-- SEZIONE 2: RUOLO & GRUPPI -->
            <div class="usr-section">
                <div class="usr-section-label"><i class="fa fa-user-tag"></i>Ruolo & Gruppi</div>
                <form method="POST" class="row g-2 align-items-end">
                    <?php csrf_field(); ?>
                    <input type="hidden" name="utente_id" value="<?php echo $uid; ?>">
                    <input type="hidden" name="nome" value="">
                    <input type="hidden" name="cognome" value="">
                    <div class="col-sm-4">
                        <label class="form-label small fw-bold mb-1">Ruolo Principale</label>
                        <select aria-label="Ruolo Principale" name="ruolo_id" class="form-select form-select-sm select2-role ui-w-100p">
                            <?php foreach ($ruoli as $r): ?>
                                <option value="<?php echo $r['id']; ?>" <?php echo ($u['ruolo_id'] == $r['id']) ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($r['nome']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-sm-6">
                        <label class="form-label small fw-bold mb-1">Gruppi Secondari</label>
                        <select aria-label="Gruppi Secondari" name="ruoli_secondari[]" multiple class="form-select form-select-sm select2-sec-role ui-w-100p">
                            <?php foreach ($ruoli as $r): ?>
                                <option value="<?php echo $r['id']; ?>" <?php echo in_array((string)$r['id'], $u_sec_arr) ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($r['nome']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-sm-2">
                        <button type="submit" name="change_user_role" class="btn btn-sm btn-primary fw-bold w-100 ui-h-38">Salva</button>
                    </div>
                </form>
            </div>

            <!-- SEZIONE 3: ABILITAZIONI (area corrente e Formazione Scuola Lavoro) -->
            <div class="usr-section">
                <div class="usr-section-label"><i class="fa fa-key" aria-hidden="true"></i>Abilitazioni
                    <?php if ($filtro_p > 0): ?>
                        <span class="ui-fs-80 ui-bg-neutro-sfondo ui-c-testo-secondario ui-p-1-7 ui-r-10 ui-fw-600"><?php echo htmlspecialchars($page_cfg['titolo'] ?? ''); ?> e FSL</span>
                    <?php endif; ?>
                </div>

                <?php if ($filtro_p == 0): ?>
                    <p class="text-muted small mb-0"><i class="fa fa-info-circle me-1" aria-hidden="true"></i>Seleziona un'area dal menu in alto per gestire le abilitazioni di questo utente.</p>

                <?php elseif ($is_admin): ?>
                    <span class="perm-chip ui-bg-pericolo-sfondo ui-c-pericolo-testo ui-fs-80"><i class="fa fa-shield-alt me-1" aria-hidden="true"></i>Admin Globale — accesso completo a tutte le aree</span>

                <?php else: $p_cur = $pu ?? $PERIMETRO_VUOTO; ?>
                <form method="POST">
                    <?php csrf_field(); ?>
                    <input type="hidden" name="utente_id" value="<?php echo $uid; ?>">
                    <p class="small text-secondary mb-2">Dentro ciò che abiliti la persona gestisce tutto: attività, iscritti e check-in, sondaggi, moduli, attestati e statistiche.</p>
                    <?php echo html_perimetro('u' . $uid . '_', $p_cur, (string)($page_cfg['titolo'] ?? ''), $eventi_area, $tipo_att, $arch_att); ?>
                    <div class="mt-2 d-flex gap-2">
                        <button type="submit" name="salva_abilitazioni" value="1" class="btn btn-sm btn-primary fw-bold"><i class="fa fa-save me-1" aria-hidden="true"></i>Salva abilitazioni</button>
                        <?php if ($pu): ?>
                        <button type="submit" name="remove_user_all" value="1" class="btn btn-sm btn-outline-danger fw-bold" data-confirm="Togliere tutte le abilitazioni di questa persona su quest'area e sulla Formazione Scuola Lavoro?"><i class="fa fa-trash-alt me-1" aria-hidden="true"></i>Revoca tutto</button>
                        <?php endif; ?>
                    </div>
                </form>
                <?php endif; ?>
            </div><!-- /sezione abilitazioni -->

        </div><!-- /usr-body -->
<?php
};
if (isset($_GET['scheda'])) {
    $u_sc = null;
    foreach ($utenti as $x_sc) { if ((int)$x_sc['id'] === (int)$_GET['scheda']) { $u_sc = $x_sc; break; } }
    while (ob_get_level() > 0) ob_end_clean();
    if ($u_sc === null) { http_response_code(404); exit; }
    header('Content-Type: text/html; charset=UTF-8');
    $corpo_utente($u_sc);
    exit;
}
?>

<!-- ============================================================
     FRONT-END
     ============================================================ -->
<?php $col_u = '#1e293b'; ?>
<style>
.usr-card { border:1px solid var(--dibest-bordo-scheda); border-radius:12px; background:var(--dibest-sfondo-scheda); box-shadow:0 1px 5px rgba(0,0,0,.05); margin-bottom:6px; overflow:hidden; transition:box-shadow .15s; }
.usr-card:hover { box-shadow:0 3px 12px rgba(0,0,0,.1); }
.usr-header { padding:12px 16px; cursor:pointer; display:flex; align-items:center; gap:12px; user-select:none; }
.usr-header:hover { background:var(--dibest-sfondo-lieve); }
.usr-body { border-top:1px solid #f1f5f9; background:#fafbfc; }
.usr-section { padding:14px 18px; border-bottom:1px solid #f1f5f9; }
.usr-section:last-child { border-bottom:none; }
.usr-section-label { font-size:.68rem; font-weight:700; text-transform:uppercase; letter-spacing:.06em; color:#94a3b8; margin-bottom:10px; display:flex; align-items:center; gap:6px; }
.perm-chip { display:inline-flex; align-items:center; gap:4px; padding:2px 9px; border-radius:20px; font-size:.72rem; font-weight:700; }
.chevron-icon { transition:transform .2s; flex-shrink:0; }
.usr-header[aria-expanded="true"] .chevron-icon { transform:rotate(180deg); }
</style>

<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <div><h1 class="pn-titolo"><i class="fa fa-user-shield me-2 text-danger" aria-hidden="true"></i>Utenti, gruppi e abilitazioni</h1><p class="pn-aiuto">Chi può entrare nel pannello e che cosa può gestire: ogni persona ha uno o più gruppi.</p></div>
    <button class="btn btn-sm btn-outline-danger fw-bold ui-r-8" data-bs-toggle="modal" data-bs-target="#modCreaGruppo">
        <i class="fa fa-plus me-1"></i>Crea Gruppo
    </button>
</div>

<!-- Barra cerca + info area -->
<div class="d-flex gap-2 mb-3 flex-wrap align-items-center">
    <div class="input-group input-group-sm ui-maxw-300">
        <span class="input-group-text bg-white"><i class="fa fa-search text-muted"></i></span>
        <input aria-label="Cerca per nome, email, matricola..." type="text" id="cercaUtente" class="form-control" placeholder="Cerca per nome, email, matricola..." data-on-input="filtraUtenti" data-args='["@value"]'>
    </div>
    <?php $conta_gruppi = []; foreach ($utenti as $x_g) foreach ($gruppi_utente($x_g) as $g_id) $conta_gruppi[$g_id] = ($conta_gruppi[$g_id] ?? 0) + 1; ?>
    <label for="filtroGruppo" class="visually-hidden">Filtra per gruppo</label>
    <select id="filtroGruppo" class="form-select form-select-sm ui-maxw-260" data-on-change="filtraUtenti" data-args='["@#cercaUtente"]'>
        <option value="">Tutti i gruppi</option>
        <?php foreach ($ruoli as $r): ?>
            <option value="<?php echo (int)$r['id']; ?>"><?php echo htmlspecialchars($r['nome']); ?> (<?php echo (int)($conta_gruppi[(int)$r['id']] ?? 0); ?>)</option>
        <?php endforeach; ?>
    </select>
    <small class="text-muted"><span id="contaUtenti"><?php echo count($utenti); ?></span> di <?php echo count($utenti); ?> utenti</small>
    <?php if ($filtro_p > 0): ?>
        <label for="selAreaAbil" class="small fw-bold ms-md-auto mb-0 ui-c-viola-testo"><i class="fa fa-key me-1" aria-hidden="true"></i>Abilitazioni sull'area</label>
        <select id="selAreaAbil" class="form-select form-select-sm fw-bold ui-maxw-280 ui-c-viola-testo" style="border-color:#c4b5fd;" data-vai="utenti.php?p_id=">
            <?php foreach ($pagine_disponibili as $p_opt): ?>
                <option value="<?php echo (int)$p_opt['id']; ?>" <?php echo (int)$p_opt['id'] === (int)$filtro_p ? 'selected' : ''; ?>><?php echo htmlspecialchars($p_opt['titolo']); ?><?php echo (int)($p_opt['visibile'] ?? 1) === 0 ? ' (nascosta)' : ''; ?></option>
            <?php endforeach; ?>
        </select>
    <?php else: ?>
        <span class="badge rounded-pill bg-warning text-dark ui-fs-80">
            <i class="fa fa-exclamation-triangle me-1"></i>Seleziona un'area per gestire le abilitazioni
        </span>
    <?php endif; ?>
</div>

<!-- Riepilogo: chi amministra il portale e chi è abilitato sull'area -->
<style>
.riep-card { border:1px solid var(--dibest-bordo-scheda); border-radius:12px; background:var(--dibest-sfondo-scheda); box-shadow:0 1px 5px rgba(0,0,0,.05); height:100%; }
.riep-card h6 { font-size:.72rem; font-weight:800; text-transform:uppercase; letter-spacing:.06em; color:var(--dibest-testo-secondario); margin:0; }
.riep-riga { display:flex; align-items:flex-start; gap:10px; padding:8px 0; border-top:1px dashed var(--dibest-bordo-scheda); }
.riep-riga:first-child { border-top:0; }
.riep-nome { font-weight:700; color:var(--dibest-testo); background:none; border:0; padding:0; text-align:left; }
.riep-nome:hover { text-decoration:underline; }
</style>
<div class="row g-3 mb-3">
    <div class="col-lg-4">
        <div class="riep-card p-3">
            <h6 class="mb-2"><i class="fa fa-crown me-1 text-danger" aria-hidden="true"></i>Amministratori del portale (<?php echo count($amministratori); ?>)</h6>
            <?php foreach ($amministratori as $ad): ?>
                <div class="riep-riga">
                    <div class="ui-minw-0">
                        <button type="button" class="riep-nome" data-apri="<?php echo (int)$ad['id']; ?>"><?php echo htmlspecialchars($nome_utente((int)$ad['id'])); ?></button>
                        <?php if ((int)$ad['id'] === (int)$_SESSION['utente_id']): ?><span class="badge bg-secondary-subtle text-secondary-emphasis ms-1">tu</span><?php endif; ?>
                        <?php if ((int)($ad['ruolo_id'] ?? 5) !== 1): ?><span class="badge bg-light text-dark border ms-1" title="Amministratore come gruppo secondario">secondario</span><?php endif; ?>
                        <div class="small text-muted text-truncate"><?php echo htmlspecialchars($ad['email'] ?? ''); ?></div>
                    </div>
                </div>
            <?php endforeach; ?>
            <div class="small text-muted mt-2">Vedono e gestiscono tutte le aree.</div>
        </div>
    </div>
    <div class="col-lg-8">
        <div class="riep-card p-3">
            <div class="d-flex justify-content-between align-items-start gap-2 flex-wrap mb-2">
                <h6 class="mb-0"><i class="fa fa-key me-1 ui-c-viola-testo" aria-hidden="true"></i>Abilitati su <?php echo htmlspecialchars($page_cfg['titolo'] ?? ''); ?> (<?php echo count($abilitati_area); ?>)</h6>
                <?php if ($filtro_p > 0): ?><button type="button" class="btn btn-sm fw-bold ui-bg-viola-sfondo ui-c-viola-testo" data-bs-toggle="modal" data-bs-target="#modAbilitaAnagrafe"><i class="fa fa-user-plus me-1" aria-hidden="true"></i>Abilita una persona</button><?php endif; ?>
            </div>
            <?php if (!$abilitati_area && !$in_attesa): ?>
                <div class="text-muted small py-2">Nessuno: in quest'area lavorano solo gli amministratori. Per abilitare qualcuno usa "Abilita una persona" o apri la sua scheda qui sotto.</div>
            <?php endif; ?>
            <?php foreach ($abilitati_area as $id_g => $p_g): $notif = $notifiche_attive === null || in_array((int)$id_g, (array)$notifiche_attive); ?>
                <div class="riep-riga flex-wrap">
                    <div class="ui-minw-200 ui-flex-1">
                        <button type="button" class="riep-nome" data-apri="<?php echo (int)$id_g; ?>"><?php echo htmlspecialchars($nome_utente((int)$id_g)); ?></button>
                        <div class="small text-muted">
                            <i class="fa <?php echo $p_g['area'] === 'area' ? 'fa-folder-open' : 'fa-crosshairs'; ?> me-1" aria-hidden="true"></i><?php echo htmlspecialchars(ucfirst(testo_perimetro(['fsl' => 'nessuno', 'fsl_parti' => []] + $p_g, $eventi_area))); ?>
                            <?php if ($p_g['attivita'] && count($p_g['attivita']) > 1): ?><span title="<?php echo htmlspecialchars(implode(', ', array_map(fn($i) => $eventi_area[$i] ?? "#$i", $p_g['attivita']))); ?>"> <i class="fa fa-circle-info" aria-hidden="true"></i><span class="visually-hidden">: <?php echo htmlspecialchars(implode(', ', array_map(fn($i) => $eventi_area[$i] ?? "#$i", $p_g['attivita']))); ?></span></span><?php endif; ?>
                        </div>
                    </div>
                    <div class="d-flex flex-wrap gap-1 align-items-center">
                        <?php if ($p_g['area'] === 'area'): ?><span class="perm-chip ui-bg-pericolo-sfondo ui-c-pericolo-testo">Tutta l'area</span><?php endif; ?>
                        <span class="perm-chip" style="<?php echo $notif ? 'background:#dcfce7;color:#166534;' : 'background:#f1f5f9;color:#64748b;'; ?>" title="<?php echo $notif ? 'Riceve le email delle prenotazioni' : 'Non riceve le email delle prenotazioni'; ?>"><i class="fa <?php echo $notif ? 'fa-bell' : 'fa-bell-slash'; ?>" aria-hidden="true"></i></span>
                    </div>
                </div>
            <?php endforeach; ?>
            <?php
            // Abilitazioni in attesa del primo accesso: una riga per persona
            $attesa_per_email = [];
            foreach ($in_attesa as $att) $attesa_per_email[$att['email']][] = $att;
            foreach ($attesa_per_email as $em_att => $righe_att):
                $p_att = $PERIMETRO_VUOTO;
                foreach ($righe_att as $att) {
                    $amb_att = (string)($att['ambito'] ?? 'area');
                    if ($amb_att === 'area' && $att['eventi_ids'] !== '') $amb_att = 'attivita';
                    if ($amb_att === 'area') $p_att['area'] = 'area';
                    elseif ($amb_att === 'attivita') { $p_att['area'] = $p_att['area'] === 'area' ? 'area' : 'parziale'; $p_att['attivita'] = array_map('intval', explode(',', $att['eventi_ids'])); }
                    elseif (in_array($amb_att, ['progetti', 'eventi'], true)) { $p_att['area'] = $p_att['area'] === 'area' ? 'area' : 'parziale'; $p_att['tipi'][] = $amb_att; }
                    elseif ($amb_att === 'fsl') $p_att['fsl'] = 'tutto';
                    elseif (str_starts_with($amb_att, 'modulo_')) $p_att['moduli'][] = substr($amb_att, 7);
                    else { $p_att['fsl'] = $p_att['fsl'] === 'tutto' ? 'tutto' : 'parziale'; $p_att['fsl_parti'][] = $amb_att; }
                }
                $att = $righe_att[0]; ?>
                <div class="riep-riga flex-wrap">
                    <div class="ui-minw-200 ui-flex-1">
                        <span class="fw-bold"><?php echo htmlspecialchars($att['nominativo'] ?: $em_att); ?></span>
                        <span class="badge ms-1 ui-bg-attenzione-sfondo ui-c-attenzione-testo" title="Si attiva al primo accesso con questa email"><i class="fa fa-hourglass-half me-1" aria-hidden="true"></i>in attesa del primo accesso</span>
                        <div class="small text-muted"><?php echo htmlspecialchars($em_att); ?> · <?php echo htmlspecialchars(testo_perimetro($p_att, $eventi_area)); ?></div>
                    </div>
                    <form method="POST" class="m-0"><?php csrf_field(); ?><button type="submit" name="annulla_attesa" value="<?php echo (int)$att['id']; ?>" class="btn btn-sm btn-link text-danger p-0 ms-1" data-confirm="Annullare l'abilitazione in attesa di <?php echo htmlspecialchars($att['nominativo'] ?: $em_att); ?>?" title="Annulla" aria-label="Annulla l'abilitazione in attesa"><i class="fa fa-xmark" aria-hidden="true"></i></button></form>
                </div>
            <?php endforeach; ?>

            <div class="mt-3 pt-2 border-top small">
                <div class="fw-bold text-secondary mb-1"><i class="fa fa-cubes me-1" aria-hidden="true"></i>Moduli interi e Formazione Scuola Lavoro (valgono in tutte le aree)</div>
                <?php if (!$abilitati_fsl): ?><span class="text-muted">Solo gli amministratori.</span><?php endif; ?>
                <?php foreach ($abilitati_fsl as $id_f => $p_f): ?>
                    <div class="mb-1"><button type="button" class="riep-nome" data-apri="<?php echo (int)$id_f; ?>"><?php echo htmlspecialchars($nome_utente((int)$id_f)); ?></button>
                        <span class="text-muted">· <?php echo htmlspecialchars(testo_perimetro(['area' => 'nessuno', 'tipi' => [], 'attivita' => []] + $p_f)); ?></span></div>
                <?php endforeach; ?>
            </div>

            <?php $altre = array_filter($panoramica_aree, fn($x) => (int)$x['a']['id'] !== (int)$filtro_p); if ($altre): ?>
                <div class="mt-3 pt-2 border-top small">
                    <div class="fw-bold text-secondary mb-1">Nelle altre aree</div>
                    <?php foreach ($altre as $pa): $tot = count($pa['intera']) + count($pa['eventi']); ?>
                        <div class="mb-1">
                            <a href="utenti.php?p_id=<?php echo (int)$pa['a']['id']; ?>" class="fw-semibold text-decoration-none"><?php echo htmlspecialchars($pa['a']['titolo']); ?></a>:
                            <?php if ($tot === 0): ?><span class="text-muted">nessun abilitato</span>
                            <?php else:
                                $nomi = array_merge(array_map(fn($i) => $nome_utente($i), $pa['intera']), array_map(fn($i) => $nome_utente($i) . ' (parte dell\'area)', $pa['eventi']));
                                echo htmlspecialchars(implode(', ', $nomi));
                            endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<div class="form-check form-switch mb-2">
    <input class="form-check-input" type="checkbox" id="soloAbilitati" data-on-change="filtraUtenti" data-args='["@#cercaUtente"]'>
    <label class="form-check-label small fw-bold" for="soloAbilitati">Mostra solo amministratori e abilitati su quest'area</label>
</div>
<?php $n_senza_mail = count(array_filter($utenti, fn($x) => trim((string)($x['email'] ?? '')) === '')); ?>
<div class="form-check form-switch mb-2">
    <input class="form-check-input" type="checkbox" id="soloSenzaMail" data-on-change="filtraUtenti" data-args='["@#cercaUtente"]'>
    <label class="form-check-label small fw-bold" for="soloSenzaMail">Mostra solo chi non ha l'email (<?php echo (int)$n_senza_mail; ?>): non riceve conferme, promemoria e avvisi</label>
</div>

<!-- Lista utenti -->
<div id="listaUtenti">
<?php foreach ($utenti as $u):
    $uid       = (int)$u['id'];
    $u_sec_arr = array_filter(explode(',', $u['ruoli_secondari'] ?? ''));
    $is_me     = $uid === (int)$_SESSION['utente_id'];
    $is_admin  = (int)($u['ruolo_id'] ?? 5) === 1;
    $initials  = strtoupper(substr($u['nome'] ?? 'U', 0, 1) . substr($u['cognome'] ?? '', 0, 1));
    $av_bg     = $is_admin ? '#dc2626' : '#475569';

    // Dati abilitazioni per questo utente
    $pu = $perimetri[$uid] ?? null;   // perimetro nell'area corrente e nella FSL
?>
<div class="usr-card" id="card<?php echo $uid; ?>" data-gruppi=",<?php echo implode(',', $gruppi_utente($u)); ?>," data-abil="<?php echo ($pu || in_array($uid, $ids_amministratori, true)) ? '1' : '0'; ?>" data-senzamail="<?php echo trim((string)($u['email'] ?? '')) === '' ? '1' : '0'; ?>" data-search="<?php echo htmlspecialchars(strtolower(($u['nome']??'').' '.($u['cognome']??'').' '.($u['email']??'').' '.($u['matricola_studente']??'').' '.($u['matricola_dipendente']??''))); ?>">

    <!-- HEADER (click to expand) -->
    <div class="usr-header" data-bs-toggle="collapse" data-bs-target="#usr<?php echo $uid; ?>" aria-expanded="false">
        <!-- Avatar -->
        <div style="width:38px;height:38px;border-radius:50%;background:<?php echo $av_bg; ?>;display:flex;align-items:center;justify-content:center;font-size:.75rem;font-weight:700;color:#fff;flex-shrink:0;"><?php echo $initials; ?></div>

        <!-- Nome + email -->
        <div class="ui-flex-1 ui-minw-0">
            <div class="fw-semibold text-dark ui-fs-88"><?php echo htmlspecialchars(($u['cognome'] ?? '') . ' ' . ($u['nome'] ?? '')); ?>
                <?php if ($is_me): ?><span class="badge bg-light text-muted border ms-1 ui-fs-80">Tu</span><?php endif; ?>
                <?php if (!empty($u['ateneo_gruppo'])): ?><span class="badge ms-1 ui-fs-80" style="background:#ccfbf1; color:#115e59;" title="<?php echo htmlspecialchars(($u['ateneo_ruolo'] ?? '') . ' · ' . ($u['ateneo_struttura'] ?? '')); ?>"><i class="fa fa-address-book me-1" aria-hidden="true"></i><?php echo htmlspecialchars(GRUPPI_PERSONALE[$u['ateneo_gruppo']] ?? ''); ?><?php echo empty($u['ateneo_attivo']) ? ' · non più nel portale' : ''; ?></span><?php endif; ?>
            </div>
            <div class="text-muted ui-fs-80"><?php echo htmlspecialchars($u['email'] ?? ''); ?><?php if (\App\Auth\EmailNonVerificata::indirizzo($u) !== null): ?> <span class="badge ui-bg-attenzione-sfondo ui-c-attenzione-testo" title="Scelta a mano e mai confermata: non dà compiti né permessi">email non verificata</span><?php endif; ?></div>
        </div>

        <!-- Matricole -->
        <div class="d-none d-md-flex flex-column gap-1 ui-minw-90">
            <?php if (!empty($u['matricola_studente'])): ?>
                <span class="ui-fs-80 ui-bg-informazione-sfondo ui-c-informazione-forte ui-p-1-6 ui-r-4"><?php echo htmlspecialchars($u['matricola_studente']); ?></span>
            <?php endif; ?>
            <?php if (!empty($u['matricola_dipendente'])): ?>
                <span class="ui-fs-80 ui-bg-successo-sfondo ui-c-successo-testo ui-p-1-6 ui-r-4"><?php echo htmlspecialchars($u['matricola_dipendente']); ?></span>
            <?php endif; ?>
        </div>

        <!-- Ruolo badge -->
        <div class="d-none d-sm-block ui-minw-100 ui-ta-center">
            <span class="badge ui-fs-80 <?php echo $is_admin ? 'ui-bg-pericolo-sfondo ui-c-pericolo-testo' : 'ui-bg-neutro-sfondo ui-c-neutro-testo'; ?>">
                <?php echo htmlspecialchars($u['ruolo_nome']); ?>
            </span>
        </div>

        <!-- Abilitazione area badge -->
        <?php if ($filtro_p > 0 && $pu): ?>
        <div class="d-none d-md-block">
            <?php if ($pu['area'] === 'area'): ?><span class="perm-chip ui-bg-viola-sfondo ui-c-viola-testo"><i class="fa fa-folder-open" aria-hidden="true"></i>Area</span>
            <?php elseif ($pu['area'] === 'parziale'): ?><span class="perm-chip ui-bg-successo-sfondo ui-c-successo-testo" title="<?php echo htmlspecialchars(testo_perimetro(['fsl' => 'nessuno', 'fsl_parti' => []] + $pu, $eventi_area)); ?>"><i class="fa fa-crosshairs" aria-hidden="true"></i>Parte dell'area</span><?php endif; ?>
            <?php if ($pu['fsl'] !== 'nessuno'): ?><span class="perm-chip ui-c-arancio-testo" style="background:#ffedd5;"><i class="fa fa-briefcase" aria-hidden="true"></i>FSL</span><?php endif; ?>
        </div>
        <?php $notif_on = ($notifiche_attive === null || in_array($uid, $notifiche_attive, true)); ?>
        <form method="POST" class="d-inline m-0" data-ferma-click>
            <?php csrf_field(); ?>
            <input type="hidden" name="utente_id" value="<?php echo $uid; ?>">
            <?php if ($notif_on): ?>
                <button type="submit" name="toggle_notifiche" value="0" class="btn btn-sm btn-success fw-bold py-0 px-2 ui-fs-80 ui-r-20" title="Riceve un'email a ogni prenotazione/disdetta in quest'area. Clicca per disattivare."><i class="fa fa-bell me-1"></i>Notifiche</button>
            <?php else: ?>
                <button type="submit" name="toggle_notifiche" value="1" class="btn btn-sm btn-outline-secondary fw-bold py-0 px-2 ui-fs-80 ui-r-20" title="Non riceve email sulle prenotazioni di quest'area. Clicca per attivare."><i class="fa fa-bell-slash me-1"></i>Notifiche</button>
            <?php endif; ?>
        </form>
        <?php if (empty($u['email'])): ?><span class="text-danger ui-fs-80" title="Senza email non può ricevere notifiche"><i class="fa fa-exclamation-triangle"></i></span><?php endif; ?>
        <?php endif; ?>

        <!-- Ultimo accesso -->
        <div class="d-none d-lg-block text-muted ui-fs-80 ui-minw-80 ui-ta-right">
            <?php echo !empty($u['ultimo_accesso']) ? date('d/m/y H:i', strtotime($u['ultimo_accesso'])) : 'mai'; ?>
        </div>

        <!-- Entra come… (solo visione) -->
        <?php if (!$is_me && !\App\Auth\SimulazioneAccesso::eAmministratore($u)): ?>
        <form method="POST" action="simula.php" class="d-inline" data-ferma-click>
            <?php csrf_field(); ?>
            <input type="hidden" name="utente_id" value="<?php echo $uid; ?>">
            <button class="ui-w-28 ui-h-28 ui-r-6 ui-d-inline-flex ui-ai-center ui-jc-center ui-fs-75 ui-bg-sfondo-lieve ui-c-testo-forte ui-cursore-pointer" type="submit" style="border:1px solid #cbd5e1;" data-confirm="Vedere il portale come <?php echo htmlspecialchars(trim(($u['nome'] ?? '') . ' ' . ($u['cognome'] ?? '')), ENT_QUOTES); ?>? È solo una visione: non si può modificare niente." title="Entra come questa persona (solo visione)"><i class="fa fa-user-secret"></i></button>
        </form>
        <?php endif; ?>

        <!-- Delete -->
        <?php if (!$is_me): ?>
        <form method="POST" class="d-inline" data-ferma-click>
            <?php csrf_field(); ?>
            <input type="hidden" name="del_user" value="<?php echo $uid; ?>">
            <input type="hidden" name="p_id" value="<?php echo $filtro_p; ?>">
            <button type="submit" class="act-btn red ui-w-28 ui-h-28 ui-r-6 ui-d-inline-flex ui-ai-center ui-jc-center ui-fs-75 ui-c-pericolo-forte ui-cursore-pointer" style="border:1px solid #fecaca; background:#fff1f2;" data-confirm="Eliminare definitivamente questo utente?" data-conferma-scrivi="<?php echo htmlspecialchars(trim(($u['nome'] ?? '') . ' ' . ($u['cognome'] ?? '')) ?: (string)($u['email'] ?? 'elimina'), ENT_QUOTES); ?>" title="Elimina"><i class="fa fa-trash"></i></button>
        </form>
        <?php endif; ?>

        <i class="fa fa-chevron-down chevron-icon text-muted ui-fs-80"></i>
    </div>

    <!-- CORPO COLLASSABILE: la scheda si carica solo quando si apre (?scheda=ID), così l'elenco resta leggero -->
    <div class="collapse" id="usr<?php echo $uid; ?>" data-scheda="<?php echo $uid; ?>">
        <div class="usr-body"><p class="p-3 mb-0 text-muted small"><i class="fa fa-spinner fa-spin me-1" aria-hidden="true"></i>Caricamento…</p></div>
    </div><!-- /collapse -->
</div><!-- /usr-card -->
<?php endforeach; ?>
</div><!-- /listaUtenti -->
<button type="button" id="mostraTuttiUtenti" class="btn btn-outline-secondary mt-2 mb-3" style="display:none;" data-on-click="utentiMostraTutti"></button>

<?php if ($filtro_p > 0): ?>
<!-- MODALE ABILITA UNA PERSONA (anagrafe di Ateneo o email) -->
<div class="modal fade" id="modAbilitaAnagrafe" tabindex="-1" aria-labelledby="titAbAn">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <form method="POST" id="formAbAn">
                <?php csrf_field(); ?>
                <div class="modal-header py-2">
                    <h6 class="modal-title fw-bold" id="titAbAn"><i class="fa fa-user-plus me-1" aria-hidden="true"></i>Abilita una persona su <?php echo htmlspecialchars($page_cfg['titolo'] ?? ''); ?></h6>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Chiudi"></button>
                </div>
                <div class="modal-body">
                    <p class="small text-secondary">Cerca la persona nell'anagrafe di Ateneo oppure scrivi nome ed email. Se non ha ancora fatto accesso al portale, l'abilitazione si attiva al suo primo accesso con quell'email.</p>
                    <?php echo html_ricerca_personale($conn, 'Scegli'); ?>
                    <input type="hidden" name="persona_id" id="abAnPid">
                    <div class="row g-2 mt-1">
                        <div class="col-md-6"><label class="form-label small fw-bold" for="abAnNome">Nome e cognome</label><input type="text" name="nominativo" id="abAnNome" class="form-control form-control-sm" maxlength="200"></div>
                        <div class="col-md-6"><label class="form-label small fw-bold" for="abAnEmail">Email <span class="text-danger">*</span></label><input type="email" name="email" id="abAnEmail" class="form-control form-control-sm" required placeholder="nome.cognome@unical.it"></div>
                    </div>
                    <div id="abAnScelta" class="small mt-1" style="color:#0f766e;" hidden><i class="fa fa-address-book me-1" aria-hidden="true"></i><span></span></div>
                    <div class="mt-2"><?php echo html_perimetro('ab_', $PERIMETRO_VUOTO, (string)($page_cfg['titolo'] ?? ''), $eventi_area, $tipo_att, $arch_att); ?></div>
                </div>
                <div class="modal-footer py-2">
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Annulla</button>
                    <button type="submit" name="abilita_da_anagrafe" value="1" class="btn btn-sm btn-primary fw-bold"><i class="fa fa-save me-1" aria-hidden="true"></i>Abilita</button>
                </div>
            </form>
        </div>
    </div>
</div>
<script nonce="<?php echo csp_nonce(); ?>">
// Persona scelta dall'anagrafe: nome, email e collegamento. Nome o email cambiati a mano: non è più quella persona
document.getElementById('formAbAn').addEventListener('persona-scelta', function (e) {
    var p = e.detail;
    document.getElementById('abAnPid').value = p.id;
    document.getElementById('abAnNome').value = p.nome;
    document.getElementById('abAnEmail').value = p.email || '';
    var s = document.getElementById('abAnScelta'); s.hidden = false;
    s.querySelector('span').textContent = 'Dall\'anagrafe: ' + [p.ruolo, p.struttura].filter(Boolean).join(' · ') + (p.email ? '' : ' — email non pubblicata: scrivila a mano');
    (p.email ? document.querySelector('#formAbAn button[name=abilita_da_anagrafe]') : document.getElementById('abAnEmail')).focus();
});
['abAnNome', 'abAnEmail'].forEach(function (id) {
    document.getElementById(id).addEventListener('input', function () { document.getElementById('abAnPid').value = ''; document.getElementById('abAnScelta').hidden = true; });
});
</script>
<?php endif; ?>

<!-- MODALE CREA GRUPPO -->
<div class="modal fade" id="modCreaGruppo" tabindex="-1">
    <div class="modal-dialog modal-sm modal-dialog-centered">
        <div class="modal-content">
            <form method="POST">
                <?php csrf_field(); ?>
                <div class="modal-header py-2">
                    <h6 class="modal-title fw-bold"><i class="fa fa-users-cog me-1"></i>Crea Nuovo Gruppo</h6>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <label for="c-nome-ruolo" class="form-label small fw-bold">Nome Gruppo</label>
                    <input id="c-nome-ruolo" type="text" name="nome_ruolo" class="form-control form-control-sm" placeholder="Es. Tutors, Docenti, Personale..." required>
                </div>
                <div class="modal-footer py-2">
                    <button type="submit" name="add_nuovo_ruolo" class="btn btn-danger btn-sm fw-bold w-100"><i class="fa fa-plus me-1"></i>Crea</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script nonce="<?php echo csp_nonce(); ?>">
// Select2 dentro una scheda appena aperta (le schede si caricano all'apertura)
function iniziaSelect2(target) {
    if (typeof jQuery === 'undefined' || !$.fn.select2) return;
    $(target).find('.select2-multi-abil').each(function() {
        if (!$(this).hasClass('select2-hidden-accessible')) $(this).select2({ width: '100%', theme: 'bootstrap-5', placeholder: 'Cerca eventi...' });
    });
    $(target).find('.select2-role').each(function() {
        if (!$(this).hasClass('select2-hidden-accessible')) $(this).select2({ width: '100%', theme: 'bootstrap-5', placeholder: 'Cerca ruolo...' });
    });
    $(target).find('.select2-sec-role').each(function() {
        if (!$(this).hasClass('select2-hidden-accessible')) $(this).select2({ width: '100%', theme: 'bootstrap-5', placeholder: 'Seleziona gruppi...', allowClear: true });
    });
}
// La scheda di una persona si scarica alla prima apertura
document.addEventListener('show.bs.collapse', function (e) {
    var c = e.target;
    if (!c.dataset || !c.dataset.scheda || c.dataset.caricata) return;
    c.dataset.caricata = '1';
    fetch('utenti.php?scheda=' + encodeURIComponent(c.dataset.scheda) + '&p_id=<?php echo (int)$filtro_p; ?>', { credentials: 'same-origin' })
        .then(function (r) { return r.ok ? r.text() : Promise.reject(); })
        .then(function (html) { c.innerHTML = html; iniziaSelect2(c); })
        .catch(function () { c.dataset.caricata = ''; c.innerHTML = '<div class="usr-body"><p class="p-3 mb-0 text-danger small">Non riesco a caricare la scheda: riprova.</p></div>'; });
});

document.addEventListener('DOMContentLoaded', function() {
    // Select2 per eventi specifici: inizializza all'apertura del collapse
    document.querySelectorAll('[data-bs-toggle="collapse"]').forEach(function(btn) {
        btn.addEventListener('click', function() {
            var target = document.querySelector(btn.getAttribute('data-bs-target'));
            if (!target) return;
            target.addEventListener('shown.bs.collapse', function() {
                if (typeof jQuery !== 'undefined' && $.fn.select2) {
                    $(target).find('.select2-multi-abil').each(function() {
                        if (!$(this).hasClass('select2-hidden-accessible'))
                            $(this).select2({ width: '100%', theme: 'bootstrap-5', placeholder: 'Cerca eventi...' });
                    });
                    $(target).find('.select2-role').each(function() {
                        if (!$(this).hasClass('select2-hidden-accessible'))
                            $(this).select2({ width: '100%', theme: 'bootstrap-5', placeholder: 'Cerca ruolo...' });
                    });
                    $(target).find('.select2-sec-role').each(function() {
                        if (!$(this).hasClass('select2-hidden-accessible'))
                            $(this).select2({ width: '100%', theme: 'bootstrap-5', placeholder: 'Seleziona gruppi...', allowClear: true });
                    });
                }
            }, { once: true });
        });
    });
});

// Clic su un nome del riepilogo: apre la scheda dell'utente nell'elenco
document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-apri]'); if (!b) return;
    var card = document.getElementById('card' + b.dataset.apri);
    if (!card) return;
    card.style.display = '';
    var corpo = document.getElementById('usr' + b.dataset.apri);
    if (corpo && window.bootstrap) bootstrap.Collapse.getOrCreateInstance(corpo, { toggle: false }).show();
    card.scrollIntoView({ behavior: 'smooth', block: 'start' });
});

// Abilitazioni: "Solo una parte" mostra progetti/eventi/attività, "Solo" della FSL mostra le sue parti
document.addEventListener('change', function (e) {
    var box = e.target.closest('.perimetro'); if (!box) return;
    if (e.target.classList.contains('per-area')) box.querySelector('.per-parziale').hidden = e.target.value !== 'parziale';
    if (e.target.classList.contains('per-fsl')) box.querySelector('.per-fsl-parti').hidden = e.target.value !== 'parziale';
});

// Ricerca per testo, per gruppo (ruolo principale o secondario) e solo abilitati, combinabili
function filtraUtenti(q) {
    q = q.toLowerCase().trim();
    var solo = document.getElementById('soloAbilitati').checked, senzaMail = document.getElementById('soloSenzaMail').checked;
    var gruppo = document.getElementById('filtroGruppo').value, n = 0, mostrati = 0;
    // Senza ricerca né filtri si vedono i primi 25: gli altri con «Mostra tutti» (con una ricerca si cerca tra tutti)
    var filtrando = !!(q || solo || senzaMail || gruppo), limite = (filtrando || window.utentiTutti) ? Infinity : 25;
    document.querySelectorAll('#listaUtenti .usr-card').forEach(function(card) {
        var ok = (!q || card.dataset.search.includes(q)) && (!solo || card.dataset.abil === '1') && (!senzaMail || card.dataset.senzamail === '1')
              && (!gruppo || card.dataset.gruppi.indexOf(',' + gruppo + ',') !== -1);
        if (ok) n++;
        var vedi = ok && mostrati < limite;
        if (vedi) mostrati++;
        card.style.display = vedi ? '' : 'none';
    });
    document.getElementById('contaUtenti').textContent = n;
    var b = document.getElementById('mostraTuttiUtenti');
    if (b) { b.style.display = (n > mostrati) ? '' : 'none'; b.textContent = 'Mostra tutti i ' + n + ' utenti'; }
}
document.addEventListener('DOMContentLoaded', function () { filtraUtenti(document.getElementById('cercaUtente').value); });
</script>

<style>
/* Misure usate solo in questa pagina */
.ui-h-38 { height: 38px; }
.ui-minw-100 { min-width: 100px; }
.ui-minw-80 { min-width: 80px; }
</style>
<script nonce="<?php echo csp_nonce(); ?>">
// «Mostra tutti» (data-on-click): toglie il limite di righe e rifà il filtro
function utentiMostraTutti() { window.utentiTutti = true; filtraUtenti(document.getElementById('cercaUtente').value); }
</script>
<?php require_once 'admin_footer.php'; ?>
