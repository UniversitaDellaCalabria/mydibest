<?php
// utenti.php - Utenti e gruppi. Cosa può gestire una persona si assegna in «Chi gestisce cosa» (gestori.php).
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
// PREPARAZIONE DATI
// ==============================================================================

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

// Riepilogo in cima: gli amministratori del portale
$utenti_per_id = [];
foreach ($utenti as $u_r) $utenti_per_id[(int)$u_r['id']] = $u_r;
$amministratori = array_filter($utenti, fn($x) => (int)($x['ruolo_id'] ?? 5) === 1 || in_array('1', array_map('trim', explode(',', $x['ruoli_secondari'] ?? '')), true));
$nome_utente = fn(int $id) => isset($utenti_per_id[$id]) ? trim(mb_strtoupper($utenti_per_id[$id]['cognome'] . ' ' . $utenti_per_id[$id]['nome'])) : "Utente #$id (non più presente)";
// Scheda di una persona (anagrafica, gruppi, cosa può gestire): si scrive solo per chi la apre (richiesta ?scheda=ID dall'elenco), non per tutti nell'elenco
$corpo_utente = function (array $u) use ($ruoli, $filtro_p, $pagine_disponibili): void {
    $uid       = (int)$u['id'];
    $u_sec_arr = array_filter(explode(',', $u['ruoli_secondari'] ?? ''));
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
                <p class="small text-secondary mt-2 mb-0">Il gruppo «Gestori» non dà permessi nel pannello (serve per le voci di menu riservate). Cosa una persona può gestire si sceglie in «Chi gestisce cosa».</p>
            </div>

            <!-- SEZIONE 3: COSA PUÒ GESTIRE (si cambia in «Chi gestisce cosa») -->
            <div class="usr-section">
                <div class="usr-section-label"><i class="fa fa-key" aria-hidden="true"></i>Cosa può gestire</div>
                <?php if (\App\Auth\Permessi::eAmministratoreDa($u)): ?>
                    <p class="small mb-0"><strong>Può gestire:</strong> può tutto (è amministratore).</p>
                <?php else:
                    $scelta = \App\Core\App::get(\App\Auth\Abilitazioni\ServizioGestori::class)->leggi($uid);
                    $in_parole = \App\Auth\Abilitazioni\ElencoGestori::testo($scelta, array_column($pagine_disponibili, 'titolo', 'id'), MODULI_PORTALE); ?>
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <p class="small mb-0 ui-flex-1"><strong>Può gestire:</strong> <?php echo htmlspecialchars($in_parole); ?></p>
                        <a class="btn btn-sm btn-outline-primary fw-bold" href="gestori.php?p_id=<?php echo (int)$filtro_p; ?>&amp;persona=<?php echo $uid; ?>" aria-label="Cambia cosa può gestire">Cambia</a>
                    </div>
                <?php endif; ?>
            </div>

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
.chevron-icon { transition:transform .2s; flex-shrink:0; }
.usr-header[aria-expanded="true"] .chevron-icon { transform:rotate(180deg); }
</style>

<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <div><h1 class="pn-titolo"><i class="fa fa-users-cog me-2 text-danger" aria-hidden="true"></i>Utenti</h1><p class="pn-aiuto">Chi è entrato nel portale: anagrafica, ruolo e gruppi.</p></div>
    <div class="d-flex flex-wrap gap-2">
        <a class="btn btn-sm btn-azione fw-bold ui-r-8" href="gestori.php?p_id=<?php echo (int)$filtro_p; ?>"><i class="fa fa-user-check me-1" aria-hidden="true"></i>Chi gestisce cosa</a>
        <button class="btn btn-sm btn-outline-danger fw-bold ui-r-8" data-bs-toggle="modal" data-bs-target="#modCreaGruppo">
            <i class="fa fa-plus me-1"></i>Crea Gruppo
        </button>
    </div>
</div>

<!-- Barra cerca -->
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
</div>

<!-- Riepilogo: chi amministra il portale -->
<style>
.riep-card { border:1px solid var(--dibest-bordo-scheda); border-radius:12px; background:var(--dibest-sfondo-scheda); box-shadow:0 1px 5px rgba(0,0,0,.05); height:100%; }
.riep-card h6 { font-size:.72rem; font-weight:800; text-transform:uppercase; letter-spacing:.06em; color:var(--dibest-testo-secondario); margin:0; }
.riep-riga { display:flex; align-items:flex-start; gap:10px; padding:8px 0; border-top:1px dashed var(--dibest-bordo-scheda); }
.riep-riga:first-child { border-top:0; }
.riep-nome { font-weight:700; color:var(--dibest-testo); background:none; border:0; padding:0; text-align:left; }
.riep-nome:hover { text-decoration:underline; }
</style>
<div class="row g-3 mb-3">
    <div class="col-lg-6">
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
?>
<div class="usr-card" id="card<?php echo $uid; ?>" data-gruppi=",<?php echo implode(',', $gruppi_utente($u)); ?>," data-senzamail="<?php echo trim((string)($u['email'] ?? '')) === '' ? '1' : '0'; ?>" data-search="<?php echo htmlspecialchars(strtolower(($u['nome']??'').' '.($u['cognome']??'').' '.($u['email']??'').' '.($u['matricola_studente']??'').' '.($u['matricola_dipendente']??''))); ?>">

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
    // Select2 di ruolo e gruppi: inizializza all'apertura del collapse
    document.querySelectorAll('[data-bs-toggle="collapse"]').forEach(function(btn) {
        btn.addEventListener('click', function() {
            var target = document.querySelector(btn.getAttribute('data-bs-target'));
            if (!target) return;
            target.addEventListener('shown.bs.collapse', function() {
                if (typeof jQuery !== 'undefined' && $.fn.select2) {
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

// Ricerca per testo, per gruppo (ruolo principale o secondario) e solo senza email, combinabili
function filtraUtenti(q) {
    q = q.toLowerCase().trim();
    var senzaMail = document.getElementById('soloSenzaMail').checked;
    var gruppo = document.getElementById('filtroGruppo').value, n = 0, mostrati = 0;
    // Senza ricerca né filtri si vedono i primi 25: gli altri con «Mostra tutti» (con una ricerca si cerca tra tutti)
    var filtrando = !!(q || senzaMail || gruppo), limite = (filtrando || window.utentiTutti) ? Infinity : 25;
    document.querySelectorAll('#listaUtenti .usr-card').forEach(function(card) {
        var ok = (!q || card.dataset.search.includes(q)) && (!senzaMail || card.dataset.senzamail === '1')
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
