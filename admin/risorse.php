<?php
// admin/risorse.php - Calendari e risorse: aule, laboratori e sportelli dell'area (tipo "calendario") con
// orari settimanali (fino a due fasce al giorno), regole di prenotazione e chiusure (della risorsa o di tutta l'area).
require_once 'admin_header.php';

if (!$is_area_manager || tipo_area($page_cfg) !== 'calendario') {
    echo "<div class='alert alert-warning fw-bold shadow-sm m-4'><i class='fa fa-ban me-2'></i>" . (tipo_area($page_cfg) !== 'calendario' ? "Quest'area non è di tipo Calendari e risorse." : "Non gestisci quest'area.") . "</div>";
    require_once 'admin_footer.php'; exit;
}
$repo_ris = \App\Core\App::per($conn)->get(\App\Risorse\RisorsaRepository::class);
$torna = fn(string $qs = '') => vai_a("risorse.php?p_id=$filtro_p&r=" . time() . $qs); // &r=: con un'ancora la pagina deve ricaricarsi
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');

// ── Registro del mezzo (diario di bordo): esportazione in Excel, PDF o CSV. La tabella è la stessa di «Gestisci la risorsa» e di «Le mie risorse» (ServizioDiarioBordo::tabellaRegistro) ──
if (isset($_GET['diario_xlsx']) && ($r_x = risorsa($conn, (int)$_GET['diario_xlsx'])) && (int)$r_x['pagina_id'] === (int)$filtro_p) {
    while (ob_get_level() > 0) ob_end_clean();
    \App\Core\App::per($conn)->get(\App\Risorse\ServizioDiarioBordo::class)->tabellaRegistro($r_x)
        ->scarica((string)($_GET['scarica'] ?? 'xlsx'), 'Registro_' . preg_replace('/[^A-Za-z0-9]+/', '_', (string)$r_x['nome']) . '_' . date('Ymd'));
}
// ── Registro di tutti i mezzi dell'area con il diario acceso (D4): stesse colonne con «Mezzo» per prima, totali per mezzo e generali (ServizioDiarioBordo::tabellaParcoAuto).
//    Senza date nell'indirizzo vale il mese in corso; date scritte ma vuote = tutto il periodo ──
if (isset($_GET['parco_auto']) && isset(\App\Infrastructure\Documenti\TabellaEsportabile::FORMATI[(string)($_GET['scarica'] ?? '')])) {
    $diario_pa = \App\Core\App::per($conn)->get(\App\Risorse\ServizioDiarioBordo::class);
    $data_pa = fn($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && date('Y-m-d', (int)strtotime($v)) === $v ? $v : '';
    [$pa_dal, $pa_al] = !isset($_GET['rdal']) && !isset($_GET['ral']) ? $diario_pa->meseCorrente() : [$data_pa($_GET['rdal'] ?? ''), $data_pa($_GET['ral'] ?? '')];
    if ($_GET['scarica'] === 'xlsx' && !class_exists(\ZipArchive::class)) { flash_set("Su questo server il file Excel non si può creare: scarica il CSV, che si apre con Excel.", 'warning'); $torna('#parco-auto'); exit; }
    registra_log_audit($conn, "Registro di tutti i mezzi esportato", ["Area" => $page_cfg['titolo'], "Formato" => $_GET['scarica'], "Dal" => $pa_dal ?: '—', "Al" => $pa_al ?: '—']);
    while (ob_get_level() > 0) ob_end_clean();
    $diario_pa->tabellaParcoAuto((int)$filtro_p, (string)$page_cfg['titolo'], $pa_dal ?: null, $pa_al ?: null)
        ->scarica((string)$_GET['scarica'], 'Registro_mezzi_' . (preg_replace('/[^A-Za-z0-9]+/', '_', (string)$page_cfg['titolo']) ?: 'area') . '_' . date('Ymd'));
}

// ── Salvataggio della risorsa ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['salva_risorsa'])) {
    csrf_verify($_POST['csrf_token'] ?? '');
    $id = (int)($_POST['risorsa_id'] ?? 0);
    if ($id && !($r_old = risorsa($conn, $id)) || ($id && (int)$r_old['pagina_id'] !== (int)$filtro_p)) { flash_set("Risorsa non trovata.", 'danger'); $torna(); exit; }
    // La lettura e il controllo del modulo stanno in ServizioGestioneRisorse::datiDaModulo (le stesse regole di «Gestisci la risorsa»)
    $mod = \App\Risorse\ServizioGestioneRisorse::datiDaModulo($_POST);
    if ($mod['errore'] !== null) { flash_set($mod['errore'], 'danger'); $torna($id ? "&modifica=$id" : '&nuova=1'); exit; }
    $nome = $mod['dati']['nome']; $avvisi = $mod['avvisi'];
    // Sportello di ricevimento di un docente dell'anagrafe: il docente ne gestisce orari e appuntamenti da ricevimento.php
    $pers_r = persona_ateneo($conn, (string)($_POST['persona_id'] ?? ''));
    $id = \App\Core\App::per($conn)->get(\App\Risorse\ServizioGestioneRisorse::class)->salva((int)$filtro_p, $id, $mod['dati'], $mod['colore'], $pers_r, $pers_r ? nome_persona($pers_r) : null, $mod['fasce']);
    // Come si prenota (a orario o a richiesta, per i laboratori a campioni): lo sceglie solo il pannello, mai «Gestisci la risorsa»
    $repo_ris->impostaModalita($id, (string)($_POST['modalita'] ?? 'orario'));
    registra_log_audit($conn, "Risorsa salvata", ["Area" => $page_cfg['titolo'], "Risorsa" => $nome]);
    flash_set("Risorsa \"" . $nome . "\" salvata." . \App\Risorse\ServizioGestioneRisorse::testoAvvisiOrari($avvisi), $avvisi ? 'warning' : 'success');
    $torna(); exit;
}

// ── Eliminazione (solo senza prenotazioni future; altrimenti si disattiva) ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['elimina_risorsa'])) {
    csrf_verify($_POST['csrf_token'] ?? '');
    $id = (int)$_POST['elimina_risorsa'];
    $r = risorsa($conn, $id);
    if ($r && (int)$r['pagina_id'] === (int)$filtro_p) {
        $fut = \App\Core\App::per($conn)->get(\App\Risorse\ServizioGestioneRisorse::class)->eliminaODisattiva($id);
        if ($fut > 0) {
            flash_set("\"" . $r['nome'] . "\" ha $fut prenotazioni future: non l'ho eliminata ma resa non prenotabile. Annulla prima le prenotazioni se vuoi eliminarla.", 'warning');
        } else {
            registra_log_audit($conn, "Risorsa eliminata", ["Area" => $page_cfg['titolo'], "Risorsa" => $r['nome']]);
            flash_set("Risorsa \"" . $r['nome'] . "\" eliminata.", 'warning');
        }
    }
    $torna(); exit;
}

// ── Responsabili della risorsa (persone dell'anagrafe di Ateneo) ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['aggiungi_responsabile']) || isset($_POST['salva_responsabili']) || isset($_POST['togli_responsabile']) || isset($_POST['aggiungi_ufficio_resp']) || isset($_POST['togli_ufficio_resp']))) {
    csrf_verify($_POST['csrf_token'] ?? '');
    $svc_resp = \App\Core\App::per($conn)->get(\App\Risorse\ServizioResponsabiliRisorse::class);
    $rid = (int)($_POST['risorsa_id'] ?? 0);
    $r_resp = $rid ? risorsa($conn, $rid) : null;
    if (!$r_resp || (int)$r_resp['pagina_id'] !== (int)$filtro_p) { flash_set("Risorsa non trovata.", 'danger'); $torna(); exit; }
    if (isset($_POST['aggiungi_ufficio_resp'])) {
        $err = $svc_resp->aggiungiUfficio($rid, (int)($_POST['ufficio_id'] ?? 0));
        if (!$err) registra_log_audit($conn, "Risorsa: ufficio responsabile aggiunto", ["Risorsa" => $r_resp['nome'], "Ufficio" => (int)($_POST['ufficio_id'] ?? 0)]);
        flash_set($err ?? "Ufficio aggiunto: tutte le sue persone ricevono le richieste e le gestiscono da «Le mie risorse».", $err ? 'danger' : 'success');
    } elseif (isset($_POST['togli_ufficio_resp'])) {
        $xu = $svc_resp->ufficioPerId((int)$_POST['togli_ufficio_resp']);
        if ($xu && (int)$xu['risorsa_id'] === $rid) { $svc_resp->togliUfficio((int)$xu['id']); registra_log_audit($conn, "Risorsa: ufficio responsabile tolto", ["Risorsa" => $r_resp['nome'], "Ufficio" => (int)$xu['ufficio_id']]); }
        flash_set("Ufficio tolto dai responsabili.", 'warning');
    } elseif (isset($_POST['aggiungi_responsabile'])) {
        $err = $svc_resp->aggiungi($rid, (string)($_POST['persona_id'] ?? ''));
        if (!$err) registra_log_audit($conn, "Risorsa: responsabile aggiunto", ["Risorsa" => $r_resp['nome'], "Persona" => $_POST['persona_id'] ?? '']);
        flash_set($err ?? "Responsabile aggiunto: riceve le richieste e le gestisce da «Le mie risorse» nella sua Area personale.", $err ? 'danger' : 'success');
    } elseif (isset($_POST['togli_responsabile'])) {
        $x = $svc_resp->perId((int)$_POST['togli_responsabile']);
        if ($x && (int)$x['risorsa_id'] === $rid) { $svc_resp->togli((int)$x['id']); registra_log_audit($conn, "Risorsa: responsabile tolto", ["Risorsa" => $r_resp['nome'], "Persona" => $x['nominativo']]); }
        flash_set("Responsabile tolto.", 'warning');
    } else {
        foreach ($svc_resp->elenco($rid) as $x) $svc_resp->imposta((int)$x['id'], !empty($_POST['notifiche'][$x['id']]), !empty($_POST['approva'][$x['id']]));
        foreach ($svc_resp->elencoUffici($rid) as $xu) $svc_resp->impostaUfficio((int)$xu['id'], !empty($_POST['notifiche_u'][$xu['id']]), !empty($_POST['approva_u'][$xu['id']]));
        flash_set("Permessi dei responsabili salvati.");
    }
    $torna("&modifica=$rid#responsabili"); exit;
}

// ── Campi della prenotazione e contatori (quantità prenotabili) ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && array_intersect(array_keys($_POST), ['salva_scadenza', 'elimina_scadenza', 'rinnova_scadenza'])) {
    csrf_verify($_POST['csrf_token'] ?? '');
    $rid = (int)($_POST['risorsa_id'] ?? 0);
    $r_c = $rid ? risorsa($conn, $rid) : null;
    if (!$r_c || (int)$r_c['pagina_id'] !== (int)$filtro_p) { flash_set("Risorsa non trovata.", 'danger'); $torna(); exit; }
    $scad_svc = \App\Core\App::per($conn)->get(\App\Risorse\ServizioScadenzeRisorsa::class);
    if (isset($_POST['salva_scadenza'])) {
        [$err] = $scad_svc->salva($rid, (int)($_POST['scadenza_id'] ?? 0), $_POST);
        if (!$err) registra_log_audit($conn, "Risorsa: scadenza salvata", ["Risorsa" => $r_c['nome'], "Scadenza" => $_POST['nome'] ?? '']);
        flash_set($err ?? "Scadenza salvata: il responsabile riceve un avviso prima della data.", $err ? 'danger' : 'success');
    } elseif (isset($_POST['rinnova_scadenza'])) {
        $err = $scad_svc->rinnova($rid, (int)$_POST['rinnova_scadenza'], (string)($_POST['nuova_data'] ?? ''));
        flash_set($err ?? "Scadenza rinnovata.", $err ? 'danger' : 'success');
    } else {
        $scad_svc->elimina($rid, (int)$_POST['elimina_scadenza']);
        flash_set("Scadenza eliminata.", 'warning');
    }
    $torna("&modifica=$rid#scadenze"); exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['salva_diario_risorsa'])) {
    csrf_verify($_POST['csrf_token'] ?? '');
    $rid = (int)($_POST['risorsa_id'] ?? 0);
    $r_c = $rid ? risorsa($conn, $rid) : null;
    if (!$r_c || (int)$r_c['pagina_id'] !== (int)$filtro_p) { flash_set("Risorsa non trovata.", 'danger'); $torna(); exit; }
    \App\Core\App::per($conn)->get(\App\Risorse\ServizioDiarioBordo::class)->salvaConfigurazione($rid, $_POST, \App\Core\App::per($conn)->get(\App\Risorse\ServizioCampiRisorsa::class));
    registra_log_audit($conn, "Risorsa: diario di bordo e ritiro configurati", ["Risorsa" => $r_c['nome'], "Diario obbligatorio" => !empty($_POST['diario_attivo']) ? 'sì' : 'no', "Ritiro e riconsegna" => !empty($_POST['ritiro_riconsegna']) ? 'sì' : 'no']);
    flash_set((!empty($_POST['diario_attivo']) ? "Diario di bordo acceso: chi usa il mezzo deve compilarlo, e finché non lo fa non prenota di nuovo." : "Diario di bordo spento.")
        . (!empty($_POST['ritiro_riconsegna']) ? " Ritiro e riconsegna accesi." : " Ritiro e riconsegna spenti."));
    $torna("&modifica=$rid#diario"); exit;
}
// ── Servizi e analisi (R8): la stessa validazione di «Gestisci la risorsa» (ServizioServiziRisorsa). Se qualcosa non va non si scrive niente e la scheda si riapre con quello che era scritto ──
$err_servizi = ''; $righe_servizi_post = null; $chiede_campioni_post = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['salva_servizi_risorsa']) || isset($_POST['copia_servizi_risorsa']))) {
    csrf_verify($_POST['csrf_token'] ?? '');
    $rid = (int)($_POST['risorsa_id'] ?? 0);
    $r_c = $rid ? risorsa($conn, $rid) : null;
    if (!$r_c || (int)$r_c['pagina_id'] !== (int)$filtro_p) { flash_set("Risorsa non trovata.", 'danger'); $torna(); exit; }
    $servizi_svc = \App\Core\App::per($conn)->get(\App\Risorse\ServizioServiziRisorsa::class);
    if (isset($_POST['copia_servizi_risorsa'])) {
        $da_r = (int)($_POST['da_risorsa'] ?? 0); $altra_r = $da_r ? risorsa($conn, $da_r) : null;
        $ok = $altra_r && (int)$altra_r['pagina_id'] === (int)$filtro_p && ($r_c['modalita'] ?? 'orario') !== 'periodo' && $servizi_svc->copiaDa($rid, $da_r);
        if ($ok) registra_log_audit($conn, "Risorsa: servizi copiati da un'altra risorsa", ["Risorsa" => $r_c['nome'], "Da" => $altra_r['nome']]);
        flash_set($ok ? "Servizi copiati: controllali e ritocca quello che cambia." : "L'altra risorsa non ha servizi da copiare.", $ok ? 'success' : 'warning');
        $torna("&modifica=$rid#servizi"); exit;
    }
    $errori_s = $servizi_svc->salvaDaModulo($r_c, $_POST);
    if ($errori_s) {
        $err_servizi = implode(' ', $errori_s); $righe_servizi_post = \App\Risorse\ServizioServiziRisorsa::righeDalModulo($_POST); $chiede_campioni_post = !empty($_POST['chiede_campioni']);
        $_GET['modifica'] = $rid;
    } else {
        registra_log_audit($conn, "Risorsa: servizi e analisi salvati", ["Risorsa" => $r_c['nome']]);
        flash_set("Servizi e analisi salvati: compaiono nel modulo di prenotazione.");
        $torna("&modifica=$rid#servizi"); exit;
    }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && array_intersect(array_keys($_POST), ['salva_campi_risorsa', 'copia_campi_risorsa', 'salva_contatore', 'elimina_contatore', 'movimento_contatore'])) {
    csrf_verify($_POST['csrf_token'] ?? '');
    $rid = (int)($_POST['risorsa_id'] ?? 0);
    $r_c = $rid ? risorsa($conn, $rid) : null;
    if (!$r_c || (int)$r_c['pagina_id'] !== (int)$filtro_p) { flash_set("Risorsa non trovata.", 'danger'); $torna(); exit; }
    $campi_svc = \App\Core\App::per($conn)->get(\App\Risorse\ServizioCampiRisorsa::class);
    $cont_svc = \App\Core\App::per($conn)->get(\App\Risorse\ServizioContatoriRisorse::class);
    $autore_r = trim(($utente_admin['nome'] ?? '') . ' ' . ($utente_admin['cognome'] ?? '')) ?: 'Admin';
    if (isset($_POST['salva_campi_risorsa'])) {
        $campi_svc->salva($rid, $_POST);
        registra_log_audit($conn, "Risorsa: campi della prenotazione salvati", ["Risorsa" => $r_c['nome']]);
        flash_set("Campi della prenotazione salvati: compaiono nel modulo di prenotazione.");
        $torna("&modifica=$rid#campi"); exit;
    }
    if (isset($_POST['copia_campi_risorsa'])) {
        $ok = $campi_svc->copiaDa($rid, (int)($_POST['da_risorsa'] ?? 0));
        flash_set($ok ? "Campi copiati: controllali e ritocca quello che cambia." : "L'altra risorsa non ha campi da copiare.", $ok ? 'success' : 'warning');
        $torna("&modifica=$rid#campi"); exit;
    }
    if (isset($_POST['salva_contatore'])) {
        $cid = (int)($_POST['contatore_id'] ?? 0);
        if ($cid && (!($c_old = $cont_svc->perId($cid)) || (int)$c_old['risorsa_id'] !== $rid)) { flash_set("Contatore non trovato.", 'danger'); $torna("&modifica=$rid#contatori"); exit; }
        [$err, $cid] = $cont_svc->salva($rid, $cid, $_POST, $autore_r);
        if (!$err) registra_log_audit($conn, "Risorsa: contatore salvato", ["Risorsa" => $r_c['nome'], "Contatore" => $_POST['nome'] ?? '']);
        flash_set($err ?? "Contatore salvato.", $err ? 'danger' : 'success');
        $torna("&modifica=$rid#contatori"); exit;
    }
    $cid = (int)($_POST['elimina_contatore'] ?? $_POST['contatore_id'] ?? 0);
    $c_x = $cid ? $cont_svc->perId($cid) : null;
    if (!$c_x || (int)$c_x['risorsa_id'] !== $rid) { flash_set("Contatore non trovato.", 'danger'); $torna("&modifica=$rid#contatori"); exit; }
    if (isset($_POST['elimina_contatore'])) {
        $cont_svc->elimina($cid);
        registra_log_audit($conn, "Risorsa: contatore eliminato", ["Risorsa" => $r_c['nome'], "Contatore" => $c_x['nome']]);
        flash_set("Contatore eliminato con le sue quantità prenotate.", 'warning');
    } else {
        $err = $cont_svc->movimento($cid, (int)($_POST['quantita'] ?? 0), mb_substr(trim((string)($_POST['nota'] ?? '')), 0, 255), $autore_r);
        flash_set($err ?? "Movimento registrato.", $err ? 'danger' : 'success');
    }
    $torna("&modifica=$rid#contatori"); exit;
}

// ── Chiusure (a giorni interi o a ore): le regole stanno in ServizioGestioneRisorse, le stesse della pagina «Gestisci la risorsa» ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['aggiungi_chiusura'])) {
    csrf_verify($_POST['csrf_token'] ?? '');
    $rid = (int)($_POST['risorsa_chiusura'] ?? 0);
    if ($rid && (!($rc = risorsa($conn, $rid)) || (int)$rc['pagina_id'] !== (int)$filtro_p)) $rid = 0;
    $esito_c = \App\Core\App::per($conn)->get(\App\Risorse\ServizioGestioneRisorse::class)->aggiungiChiusura(
        (int)$filtro_p, $rid ?: null, (string)($_POST['dal'] ?? ''), (string)($_POST['al'] ?? ''), (string)($_POST['dalle'] ?? ''), (string)($_POST['alle'] ?? ''),
        (string)($_POST['motivo'] ?? ''), trim(($utente_admin['nome'] ?? '') . ' ' . ($utente_admin['cognome'] ?? '')));
    if ($esito_c['errore'] !== null) {
        flash_set($esito_c['errore'], 'danger');
    } else {
        registra_log_audit($conn, "Risorsa: indisponibilità aggiunta", ["Area" => $page_cfg['titolo'], "Risorsa" => $rid ?: "tutta l'area", "Dal" => $_POST['dal'] ?? '', "Al" => ($_POST['al'] ?? '') ?: ($_POST['dal'] ?? ''), "Ore" => (($_POST['dalle'] ?? '') !== '' ? $_POST['dalle'] . '–' . $_POST['alle'] : 'giorno intero')]);
        // Prenotazioni già presenti nei giorni (o nelle ore) chiusi: si segnalano (si annullano a mano, con l'avviso a chi ha prenotato)
        $n_c = $esito_c['coperte'];
        flash_set("Chiusura aggiunta." . ($n_c ? " Attenzione: in quel periodo ci sono $n_c prenotazioni: annullale da Prenotazioni per avvisare chi le ha fatte." : ''), $n_c ? 'warning' : 'success');
    }
    $torna('#chiusure'); exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['elimina_chiusura'])) {
    csrf_verify($_POST['csrf_token'] ?? '');
    $repo_ris->eliminaChiusura((int)$_POST['elimina_chiusura'], (int)$filtro_p);
    flash_set("Chiusura eliminata.");
    $torna('#chiusure'); exit;
}

$risorse = $repo_ris->elencoConFuture((int)$filtro_p);
$modifica = isset($_GET['modifica']) ? risorsa($conn, (int)$_GET['modifica']) : null;
if ($modifica && (int)$modifica['pagina_id'] !== (int)$filtro_p) $modifica = null;
$mostra_form = $modifica || isset($_GET['nuova']) || !$risorse;
$f = $modifica ?: ['id' => 0, 'nome' => '', 'tipo' => 'aula', 'descrizione' => '', 'luogo' => '', 'capienza' => null, 'referente' => '', 'email_notifiche' => '',
                   'durata_slot' => 60, 'max_slot' => 2, 'anticipo_ore' => 2, 'max_giorni' => 60, 'accesso' => 'tutti', 'approvazione' => 0, 'ripetizione' => 0, 'chiede_motivo' => 1, 'attiva' => 1];
$orari_f = $modifica ? orari_risorsa($conn, (int)$modifica['id']) : [1 => [['09:00:00', '13:00:00'], ['14:30:00', '17:30:00']], 2 => [['09:00:00', '13:00:00'], ['14:30:00', '17:30:00']], 3 => [['09:00:00', '13:00:00'], ['14:30:00', '17:30:00']], 4 => [['09:00:00', '13:00:00'], ['14:30:00', '17:30:00']], 5 => [['09:00:00', '13:00:00']]];
$chiusure = $repo_ris->chiusureRecenti((int)$filtro_p);
$url_pub = '../' . $page_cfg['slug'] . '.php';
?>
<div class="d-flex align-items-center justify-content-between mb-2 flex-wrap gap-2">
    <h4 class="fw-bold text-dark mb-0"><i class="fa fa-door-open me-2 text-primary" aria-hidden="true"></i>Risorse, orari e chiusure</h4>
    <div class="d-flex gap-2">
        <a href="<?php echo $h($url_pub); ?>" target="_blank" rel="noopener" class="btn btn-outline-secondary btn-sm"><i class="fa fa-eye me-1" aria-hidden="true"></i>Pagina pubblica</a>
        <?php if (!$mostra_form): ?><a href="risorse.php?p_id=<?php echo $filtro_p; ?>&amp;nuova=1" class="btn btn-primary btn-sm fw-bold"><i class="fa fa-plus-circle me-1" aria-hidden="true"></i>Nuova risorsa</a><?php endif; ?>
    </div>
</div>
<p class="text-secondary small mb-3">Ogni risorsa (aula, laboratorio, sportello di un ufficio) ha i suoi orari settimanali divisi in slot: chi ha fatto l'accesso prenota dalla pagina pubblica dell'area uno o più slot consecutivi, senza sovrapposizioni.</p>

<?php if ($mostra_form): ?>
<form method="POST" class="card border-0 shadow-sm mb-4">
    <?php csrf_field(); ?>
    <input type="hidden" name="risorsa_id" value="<?php echo (int)$f['id']; ?>">
    <div class="card-header bg-white fw-bold"><?php echo $modifica ? 'Modifica: ' . $h($f['nome']) : 'Nuova risorsa'; ?></div>
    <div class="card-body">
        <div class="row g-3">
            <div class="col-md-5"><label class="form-label small fw-bold" for="rNome">Nome *</label><input type="text" class="form-control" id="rNome" name="nome" value="<?php echo $h($f['nome']); ?>" required maxlength="150" placeholder="es. Laboratorio di microscopia, Sportello didattica"></div>
            <div class="col-md-3"><label class="form-label small fw-bold" for="rTipo">Tipo</label>
                <select class="form-select" id="rTipo" name="tipo"><?php foreach (TIPI_RISORSA as $k => [$n]): ?><option value="<?php echo $k; ?>"<?php echo $f['tipo'] === $k ? ' selected' : ''; ?>><?php echo $h($n); ?></option><?php endforeach; ?></select></div>
            <div class="col-md-4"><label class="form-label small fw-bold" for="rLuogo">Luogo</label><input type="text" class="form-control" id="rLuogo" name="luogo" value="<?php echo $h($f['luogo']); ?>" maxlength="255" placeholder="es. Cubo 4B, piano terra"></div>
            <div class="col-md-8"><label class="form-label small fw-bold" for="rDescr">Descrizione</label><textarea class="form-control" id="rDescr" name="descrizione" rows="2" maxlength="3000" placeholder="Attrezzature, regole d'uso, cosa portare…"><?php echo $h($f['descrizione']); ?></textarea></div>
            <div class="col-md-2"><label class="form-label small fw-bold" for="rCap">Capienza</label><input type="number" min="0" class="form-control" id="rCap" name="capienza" value="<?php echo $h($f['capienza']); ?>"></div>
            <div class="col-md-2"><label class="form-label small fw-bold" for="rCol">Colore nel calendario</label>
                <input type="color" class="form-control form-control-color w-100" id="rCol" name="colore" data-togli-spunta="#rColNo" value="<?php echo $h($f['colore'] ?? '') ?: '#e2e8f0'; ?>">
                <div class="form-check small mt-1"><input class="form-check-input" type="checkbox" name="colore_nessuno" value="1" id="rColNo" <?php echo empty($f['colore']) ? 'checked' : ''; ?>><label class="form-check-label" for="rColNo">nessun colore</label></div></div>
            <div class="col-md-2"><label class="form-label small fw-bold" for="rRef">Referente</label><input type="text" class="form-control" id="rRef" name="referente" value="<?php echo $h($f['referente']); ?>" maxlength="150"></div>
            <div class="col-md-4"><label class="form-label small fw-bold" for="rDoc">Docente del ricevimento <span class="fw-normal text-muted">(sportelli)</span></label>
                <select class="form-select" id="rDoc" name="persona_id"><option value="">Nessuno</option>
                    <?php foreach ($repo_ris->docentiAttivi() as $d_doc): ?><option value="<?php echo $h($d_doc['id']); ?>"<?php echo ($f['persona_id'] ?? '') === $d_doc['id'] ? ' selected' : ''; ?>><?php echo $h($d_doc['cognome'] . ' ' . $d_doc['nome']); ?></option><?php endforeach; ?>
                </select>
                <div class="form-text">Il docente gestisce giorni, orari e appuntamenti da "Il mio ricevimento" (Area personale); dalla sua pagina pubblica gli studenti prenotano.</div></div>
            <div class="col-12"><label class="form-label small fw-bold" for="rEmail">Email per le notifiche</label><input type="text" class="form-control" id="rEmail" name="email_notifiche" value="<?php echo $h($f['email_notifiche']); ?>" placeholder="separate da virgola; vuoto = gestori dell'area">
                <div class="form-text">Ricevono un'email a ogni nuova prenotazione, richiesta da approvare o annullamento.</div></div>
        </div>

        <h6 class="fw-bold mt-4 mb-2">Regole di prenotazione</h6>
        <div class="row g-3">
            <div class="col-12 col-md-8"><label class="form-label small fw-bold" for="rMod">Come si prenota</label>
                <select class="form-select" id="rMod" name="modalita">
                    <option value="orario"<?php echo !in_array($f['modalita'] ?? 'orario', ['richiesta', 'periodo'], true) ? ' selected' : ''; ?>>A orario: chi prenota sceglie uno slot nel calendario</option>
                    <option value="richiesta"<?php echo ($f['modalita'] ?? 'orario') === 'richiesta' ? ' selected' : ''; ?>>A richiesta (laboratorio a campioni): chi ha bisogno invia una richiesta e il laboratorio indica quando consegna</option>
                    <option value="periodo"<?php echo ($f['modalita'] ?? 'orario') === 'periodo' ? ' selected' : ''; ?>>Dal… al… (auto e mezzi): chi prenota sceglie giorno e ora di inizio e di fine, anche su più giorni, e segna ritiro e riconsegna</option>
                </select>
                <div class="form-text">Con «a richiesta» gli slot, la durata e il preavviso non servono: restano solo chi può chiedere e i campi del modulo. Con «dal… al…» si sceglie un inizio e una fine (a passi della durata dello slot) e gli orari sono facoltativi: senza orari il mezzo si prende e si riporta a qualunque ora; niente ripetizione né lista d'attesa. Lo cambia solo chi gestisce l'area; il referente lo vede ma non lo modifica.</div></div>
            <div class="col-6 col-md-2" data-solo-orario><label class="form-label small fw-bold" for="rDur">Durata slot</label>
                <select class="form-select" id="rDur" name="durata_slot"><?php foreach ([10, 15, 20, 30, 45, 60, 90, 120, 180, 240] as $m): ?><option value="<?php echo $m; ?>"<?php echo (int)$f['durata_slot'] === $m ? ' selected' : ''; ?>><?php echo $m < 60 ? "$m min" : ($m / 60) . ' or' . ($m === 60 ? 'a' : 'e'); ?></option><?php endforeach; ?></select></div>
            <div class="col-6 col-md-2" data-solo-orario data-non-periodo><label class="form-label small fw-bold" for="rMax">Slot per prenotazione</label><input type="number" min="1" max="12" class="form-control" id="rMax" name="max_slot" value="<?php echo (int)$f['max_slot']; ?>"></div>
            <div class="col-6 col-md-2" data-solo-orario><label class="form-label small fw-bold" for="rAnt">Preavviso (ore)</label><input type="number" min="0" max="720" class="form-control" id="rAnt" name="anticipo_ore" value="<?php echo (int)$f['anticipo_ore']; ?>"></div>
            <div class="col-6 col-md-2" data-solo-orario><label class="form-label small fw-bold" for="rGg">Fino a (giorni)</label><input type="number" min="1" max="365" class="form-control" id="rGg" name="max_giorni" value="<?php echo (int)$f['max_giorni']; ?>"></div>
            <div class="col-md-4"><label class="form-label small fw-bold" for="rAcc">Chi può prenotare</label>
                <select class="form-select" id="rAcc" name="accesso"><?php foreach (ACCESSI_RISORSA as $k => $n): ?><option value="<?php echo $k; ?>"<?php echo $f['accesso'] === $k ? ' selected' : ''; ?>><?php echo $h($n); ?></option><?php endforeach; ?></select>
                <div class="form-text">I gestori dell'area possono sempre prenotare.</div></div>
            <div class="col-12 d-flex flex-wrap gap-4">
                <div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="rAppr" name="approvazione"<?php echo (int)$f['approvazione'] ? ' checked' : ''; ?>><label class="form-check-label small" for="rAppr">Richiede approvazione dei gestori</label></div>
                <div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="rRip" name="ripetizione"<?php echo (int)$f['ripetizione'] ? ' checked' : ''; ?>><label class="form-check-label small" for="rRip">Consenti la ripetizione settimanale (es. un corso per il semestre)</label></div>
                <div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="rMot" name="chiede_motivo"<?php echo (int)$f['chiede_motivo'] ? ' checked' : ''; ?>><label class="form-check-label small" for="rMot">Chiedi il motivo (obbligatorio)</label></div>
                <div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="rAtt" name="attiva"<?php echo (int)$f['attiva'] ? ' checked' : ''; ?>><label class="form-check-label small" for="rAtt">Prenotabile</label></div>
            </div>
        </div>

        <div data-solo-orario>
            <h6 class="fw-bold mt-4 mb-1">Orari settimanali</h6>
            <p class="small text-secondary mb-2">Fino a due fasce al giorno (es. mattina e pomeriggio); giorno vuoto = chiuso. Le fasce sono divise in slot della durata scelta.</p>
            <?php echo \App\Http\Vista::rendi('pannello/_risorse_orari', ['righe' => \App\Risorse\ServizioGestioneRisorse::righeOrari($orari_f)]); ?>
        </div>
    </div>
    <?php // Con «a richiesta» durata, slot, preavviso, giorni e orari non servono: si nascondono (restano nel modulo, quindi i valori salvati non cambiano); con «dal… al…» non serve solo «slot per prenotazione» ?>
    <script nonce="<?php echo csp_nonce(); ?>">
    (function () {
        var scelta = document.getElementById('rMod');
        if (!scelta) return;
        function applica() {
            var surichiesta = scelta.value === 'richiesta';
            var aperiodo = scelta.value === 'periodo';
            document.querySelectorAll('[data-solo-orario]').forEach(function (e) { e.classList.toggle('d-none', surichiesta || (aperiodo && e.hasAttribute('data-non-periodo'))); });
        }
        scelta.addEventListener('change', applica);
        applica();
    })();
    </script>
    <div class="card-footer bg-white d-flex gap-2">
        <button type="submit" name="salva_risorsa" value="1" class="btn btn-primary fw-bold"><i class="fa fa-save me-1" aria-hidden="true"></i>Salva</button>
        <?php if ($risorse): ?><a href="risorse.php?p_id=<?php echo $filtro_p; ?>" class="btn btn-outline-secondary">Annulla</a><?php endif; ?>
    </div>
</form>
<?php endif; ?>

<?php if ($modifica):
    $svc_resp = \App\Core\App::per($conn)->get(\App\Risorse\ServizioResponsabiliRisorse::class); $resp_r = $svc_resp->elenco((int)$modifica['id']); $uff_r = $svc_resp->elencoUffici((int)$modifica['id']);
    $uff_tutti = \App\Core\App::per($conn)->get(\App\Uffici\ServizioUffici::class)->elenco(null, true); ?>
<div class="card border-0 shadow-sm mb-4" id="responsabili" style="border-left:4px solid #0f766e !important;"><div class="card-body">
    <h6 class="fw-bold mb-1"><i class="fa fa-user-shield me-1 text-success" aria-hidden="true"></i>Chi se ne occupa</h6>
    <p class="small text-secondary mb-3">I responsabili si scelgono dall'anagrafe di Ateneo. Ricevono un'email a ogni richiesta e vedono solo questa risorsa (e le altre di cui sono responsabili) in <strong>«Le mie risorse»</strong>, nella loro Area personale: non serve abilitarli al pannello. Se la risorsa richiede approvazione, i responsabili abilitati accettano o rifiutano le richieste.</p>
    <?php if ($resp_r || $uff_r): ?>
    <form method="POST" class="mb-3"><?php csrf_field(); ?><input type="hidden" name="risorsa_id" value="<?php echo (int)$modifica['id']; ?>">
        <div class="table-responsive"><table class="table table-sm align-middle small mb-2">
            <thead class="table-light"><tr><th>Responsabile</th><th class="text-center">Riceve le email</th><th class="text-center">Approva e rifiuta</th><th class="ui-w-40"></th></tr></thead><tbody>
            <?php foreach ($resp_r as $x): ?>
                <tr><td><strong><?php echo $h($x['nominativo']); ?></strong><div class="text-secondary"><?php echo $h($x['email']); ?></div></td>
                    <td class="text-center"><input class="form-check-input" type="checkbox" name="notifiche[<?php echo (int)$x['id']; ?>]" value="1"<?php echo (int)$x['riceve_notifiche'] ? ' checked' : ''; ?> aria-label="Riceve le email: <?php echo $h($x['nominativo']); ?>"></td>
                    <td class="text-center"><input class="form-check-input" type="checkbox" name="approva[<?php echo (int)$x['id']; ?>]" value="1"<?php echo (int)$x['puo_approvare'] ? ' checked' : ''; ?> aria-label="Approva e rifiuta: <?php echo $h($x['nominativo']); ?>"></td>
                    <td><button type="submit" name="togli_responsabile" value="<?php echo (int)$x['id']; ?>" class="btn btn-sm btn-link text-danger p-0" data-confirm="Togliere <?php echo $h($x['nominativo']); ?> dai responsabili?" aria-label="Togli"><i class="fa fa-user-minus" aria-hidden="true"></i></button></td></tr>
            <?php endforeach; ?>
            <?php foreach ($uff_r as $xu): ?>
                <tr class="table-light"><td><i class="fa fa-sitemap me-1 text-secondary" aria-hidden="true"></i><strong><?php echo $h($xu['nome']); ?></strong><div class="text-secondary">ufficio · <?php echo (int)$xu['n_persone']; ?> persone</div></td>
                    <td class="text-center"><input class="form-check-input" type="checkbox" name="notifiche_u[<?php echo (int)$xu['id']; ?>]" value="1"<?php echo (int)$xu['riceve_notifiche'] ? ' checked' : ''; ?> aria-label="Riceve le email: <?php echo $h($xu['nome']); ?>"></td>
                    <td class="text-center"><input class="form-check-input" type="checkbox" name="approva_u[<?php echo (int)$xu['id']; ?>]" value="1"<?php echo (int)$xu['puo_approvare'] ? ' checked' : ''; ?> aria-label="Approva e rifiuta: <?php echo $h($xu['nome']); ?>"></td>
                    <td><button type="submit" name="togli_ufficio_resp" value="<?php echo (int)$xu['id']; ?>" class="btn btn-sm btn-link text-danger p-0" data-confirm="Togliere l'ufficio <?php echo $h($xu['nome']); ?> dai responsabili?" aria-label="Togli"><i class="fa fa-trash" aria-hidden="true"></i></button></td></tr>
            <?php endforeach; ?>
        </tbody></table></div>
        <button type="submit" name="salva_responsabili" value="1" class="btn btn-sm btn-outline-primary"><i class="fa fa-save me-1" aria-hidden="true"></i>Salva i permessi</button>
    </form>
    <?php else: ?><p class="small text-muted">Nessun responsabile: le richieste arrivano agli indirizzi indicati sopra o ai gestori dell'area.</p><?php endif; ?>
    <form method="POST" class="dd-scelta-persona"><?php csrf_field(); ?><input type="hidden" name="risorsa_id" value="<?php echo (int)$modifica['id']; ?>"><input type="hidden" name="persona_id" value=""><input type="hidden" name="aggiungi_responsabile" value="1">
        <div class="small fw-bold mb-1">Aggiungi un responsabile dall'anagrafe</div>
        <?php echo html_ricerca_personale($conn, 'Aggiungi'); ?>
    </form>
    <form method="POST" class="d-flex flex-wrap gap-2 align-items-end mt-3"><?php csrf_field(); ?><input type="hidden" name="risorsa_id" value="<?php echo (int)$modifica['id']; ?>">
        <div><label class="form-label small fw-bold mb-0" for="rUff">Oppure un ufficio intero</label>
            <select class="form-select form-select-sm" id="rUff" name="ufficio_id"><option value="0">— scegli l'ufficio —</option><?php foreach ($uff_tutti as $uf): ?><option value="<?php echo (int)$uf['id']; ?>"><?php echo $h($uf['nome']); ?> (<?php echo (int)$uf['n_persone']; ?>)</option><?php endforeach; ?></select></div>
        <button type="submit" name="aggiungi_ufficio_resp" value="1" class="btn btn-sm btn-outline-primary fw-bold"><i class="fa fa-sitemap me-1" aria-hidden="true"></i>Aggiungi l'ufficio</button>
        <div class="form-text w-100">Tutte le persone dell'ufficio ricevono le richieste e le gestiscono da «Le mie risorse». Gli uffici e le persone si gestiscono in <a href="uffici.php">Persone e permessi → Uffici e persone</a>.</div>
    </form>
    <script nonce="<?php echo csp_nonce(); ?>">
    document.querySelectorAll('.dd-scelta-persona').forEach(function (f) {
        f.addEventListener('persona-scelta', function (e) { f.querySelector('[name=persona_id]').value = e.detail.id; f.submit(); });
        f.addEventListener('submit', function (e) { if (!f.querySelector('[name=persona_id]').value) e.preventDefault(); });
    });
    </script>
</div></div>

<?php
    $campi_svc = \App\Core\App::per($conn)->get(\App\Risorse\ServizioCampiRisorsa::class);
    $cont_svc = \App\Core\App::per($conn)->get(\App\Risorse\ServizioContatoriRisorse::class);
    $contatori_m = $cont_svc->elenco((int)$modifica['id'], false);
    $con_campi_r = array_values(array_filter($risorse, fn($x) => (int)$x['id'] !== (int)$modifica['id']));
?>
<div class="card border-0 shadow-sm mb-4 ui-bsx-4-viola" id="campi"><div class="card-body">
    <h6 class="fw-bold mb-1"><i class="fa fa-list-check me-1 ui-c-viola" aria-hidden="true"></i>Campi della prenotazione</h6>
    <p class="small text-secondary mb-3">Le domande in più che chi prenota deve compilare (es. «Tipo di analisi», «Gruppo di ricerca», «Dichiaro di aver letto il regolamento»). Le risposte arrivano al responsabile, nell'email e nell'export.</p>
    <?php echo \App\Http\Vista::rendi('pannello/_risorse_campi', ['campi' => $campi_svc->righeEditor($modifica), 'tipi' => \App\Risorse\ServizioCampiRisorsa::tipiEditor(), 'campoCsrf' => (new \App\Auth\Csrf(new \App\Auth\SessioneNativa()))->campo(),
        'nascosti' => [['nome' => 'risorsa_id', 'valore' => (string)(int)$modifica['id']]], 'azione' => '', 'pulsanteNome' => 'salva_campi_risorsa', 'pulsanteValore' => '1']); ?>
    <?php if ($con_campi_r): ?>
    <form method="POST" class="d-flex flex-wrap gap-2 align-items-center mt-3"><?php csrf_field(); ?><input type="hidden" name="risorsa_id" value="<?php echo (int)$modifica['id']; ?>">
        <label class="small fw-bold m-0" for="rcDa">Copia i campi da</label>
        <select class="form-select form-select-sm w-auto" id="rcDa" name="da_risorsa"><?php foreach ($con_campi_r as $x): ?><option value="<?php echo (int)$x['id']; ?>"><?php echo $h($x['nome']); ?></option><?php endforeach; ?></select>
        <button type="submit" name="copia_campi_risorsa" value="1" class="btn btn-sm btn-outline-secondary" data-confirm="Sostituire i campi di questa risorsa con quelli dell'altra?">Copia</button>
    </form>
    <?php endif; ?>
</div></div>

<?php if (($modifica['modalita'] ?? 'orario') !== 'periodo'):
    $servizi_svc = \App\Core\App::per($conn)->get(\App\Risorse\ServizioServiziRisorsa::class);
    $altre_servizi = [];
    foreach ($con_campi_r as $x) if (($x['modalita'] ?? 'orario') !== 'periodo' && $servizi_svc->quanti((int)$x['id']) > 0) $altre_servizi[] = ['id' => (int)$x['id'], 'nome' => (string)$x['nome']]; ?>
<div class="card border-0 shadow-sm mb-4 ui-bsx-4-viola" id="servizi"><div class="card-body">
    <h6 class="fw-bold mb-1"><i class="fa fa-flask-vial me-1 ui-c-viola" aria-hidden="true"></i>Servizi e analisi</h6>
    <p class="small text-secondary mb-3">Le analisi e i servizi che questa risorsa offre (i «Prodotti/servizi» di LibreBooking). Se ce ne sono, chi prenota o chiede ne sceglie almeno uno con la quantità (entro il massimo che scrivi qui); i giorni lavorativi sono un tempo indicativo, e la data di consegna di una richiesta si propone da sola. Il referente li può cambiare anche da «Gestisci la risorsa».</p>
    <?php echo \App\Http\Vista::rendi('pannello/_risorse_servizi', ['righe' => $righe_servizi_post ?? $servizi_svc->righeEditor((int)$modifica['id']), 'mostraCampioni' => ($modifica['modalita'] ?? 'orario') === 'richiesta' ? 0 : 1,
        'chiedeCampioni' => ($chiede_campioni_post ?? (int)($modifica['chiede_campioni'] ?? 0) === 1) ? 1 : 0, 'errore' => $err_servizi, 'campoCsrf' => (new \App\Auth\Csrf(new \App\Auth\SessioneNativa()))->campo(),
        'nascosti' => [['nome' => 'risorsa_id', 'valore' => (string)(int)$modifica['id']]], 'azione' => '', 'pulsanteNome' => 'salva_servizi_risorsa', 'pulsanteValore' => '1',
        'altre' => $altre_servizi, 'copiaNascosti' => [['nome' => 'risorsa_id', 'valore' => (string)(int)$modifica['id']]], 'copiaPulsanteNome' => 'copia_servizi_risorsa', 'copiaPulsanteValore' => '1']); ?>
</div></div>
<?php endif; ?>

<div class="card border-0 shadow-sm mb-4 ui-bsx-4-ambra" id="contatori"><div class="card-body">
    <h6 class="fw-bold mb-1"><i class="fa fa-gauge-high me-1 ui-c-ambra" aria-hidden="true"></i>Contatori (quantità prenotabili)</h6>
    <p class="small text-secondary mb-3">Per le risorse con una quantità limitata (es. i campioni che un laboratorio può trattare). Chi prenota indica quanti ne vuole e il contatore li scala: se non ce ne sono abbastanza non può prenotare. Una richiesta in attesa di approvazione tiene occupata la quantità; se è rifiutata o annullata torna disponibile.
        <strong>Per periodo</strong>: la capacità vale per ogni giorno, settimana o mese e si ricarica da sola. <strong>Scorta</strong>: una quantità che si consuma e che il responsabile ricarica con i carichi.</p>
    <?php foreach ($contatori_m as $ct): $scorta = $ct['modalita'] === 'scorta'; ?>
    <div class="border rounded p-2 mb-3<?php echo (int)$ct['attivo'] ? '' : ' bg-light'; ?>">
        <form method="POST" class="row g-2 align-items-end"><?php csrf_field(); ?><input type="hidden" name="risorsa_id" value="<?php echo (int)$modifica['id']; ?>"><input type="hidden" name="contatore_id" value="<?php echo (int)$ct['id']; ?>">
            <div class="col-md-3"><label class="form-label small fw-bold mb-0">Cosa si prenota</label><input aria-label="Cosa si prenota" class="form-control form-control-sm" name="nome" value="<?php echo $h($ct['nome']); ?>" maxlength="100" required></div>
            <div class="col-md-2"><label class="form-label small fw-bold mb-0">Unità</label><input aria-label="Unità" class="form-control form-control-sm" name="unita" value="<?php echo $h($ct['unita']); ?>" maxlength="30" placeholder="es. campioni"></div>
            <div class="col-md-3"><label class="form-label small fw-bold mb-0">Modalità</label><select aria-label="Modalità" class="form-select form-select-sm rc-modalita" name="modalita"><?php foreach (\App\Risorse\ServizioContatoriRisorse::MODALITA as $k => $n): ?><option value="<?php echo $k; ?>"<?php echo $ct['modalita'] === $k ? ' selected' : ''; ?>><?php echo $h($n); ?></option><?php endforeach; ?></select></div>
            <div class="col-6 col-md-2 rc-per"<?php echo $scorta ? ' hidden' : ''; ?>><label class="form-label small fw-bold mb-0">Capacità</label><input aria-label="Capacità" type="number" min="0" class="form-control form-control-sm" name="capacita" value="<?php echo (int)$ct['capacita']; ?>"></div>
            <div class="col-6 col-md-2 rc-per"<?php echo $scorta ? ' hidden' : ''; ?>><label class="form-label small fw-bold mb-0">Ogni</label><select aria-label="Ogni" class="form-select form-select-sm" name="periodo"><?php foreach (\App\Risorse\ServizioContatoriRisorse::PERIODI as $k => $n): ?><option value="<?php echo $k; ?>"<?php echo $ct['periodo'] === $k ? ' selected' : ''; ?>><?php echo $h($n); ?></option><?php endforeach; ?></select></div>
            <div class="col-6 col-md-2"><label class="form-label small fw-bold mb-0">Minimo per prenotazione</label><input aria-label="Minimo per prenotazione" type="number" min="1" class="form-control form-control-sm" name="minimo" value="<?php echo (int)$ct['minimo']; ?>"></div>
            <div class="col-6 col-md-2"><label class="form-label small fw-bold mb-0">Massimo per prenotazione</label><input aria-label="Massimo per prenotazione" type="number" min="1" class="form-control form-control-sm" name="massimo" value="<?php echo $ct['massimo'] !== null ? (int)$ct['massimo'] : ''; ?>" placeholder="nessun limite"></div>
            <div class="col-md-4 d-flex gap-3 align-items-center">
                <label class="form-check small m-0"><input class="form-check-input" type="checkbox" name="obbligatorio" value="1"<?php echo (int)$ct['obbligatorio'] ? ' checked' : ''; ?>> da indicare sempre</label>
                <input type="hidden" name="attivo" value="0"><label class="form-check small m-0"><input class="form-check-input" type="checkbox" name="attivo" value="1"<?php echo (int)$ct['attivo'] ? ' checked' : ''; ?>> attivo</label></div>
            <div class="col-md-4 d-flex gap-2 ms-auto justify-content-end">
                <button type="submit" name="salva_contatore" value="1" class="btn btn-sm btn-primary fw-bold"><i class="fa fa-save me-1" aria-hidden="true"></i>Salva</button>
                <button type="submit" name="elimina_contatore" value="<?php echo (int)$ct['id']; ?>" class="btn btn-sm btn-outline-danger" data-confirm="Eliminare il contatore? Le quantità già prenotate non si vedranno più."><i class="fa fa-trash" aria-hidden="true"></i></button></div>
        </form>
        <?php if ($scorta): $saldo = $cont_svc->disponibile($ct, date('Y-m-d')); ?>
        <div class="border-top mt-2 pt-2">
            <div class="d-flex flex-wrap gap-3 align-items-end">
                <div><div class="small text-secondary">Scorta disponibile</div><div class="fs-4 fw-bold"><?php echo $saldo; ?> <span class="fs-6 fw-normal text-secondary"><?php echo $h($ct['unita'] ?: ''); ?></span></div></div>
                <form method="POST" class="d-flex flex-wrap gap-2 align-items-end m-0"><?php csrf_field(); ?><input type="hidden" name="risorsa_id" value="<?php echo (int)$modifica['id']; ?>"><input type="hidden" name="contatore_id" value="<?php echo (int)$ct['id']; ?>">
                    <div><label for="mv<?php echo (int)$ct['id']; ?>" class="form-label small fw-bold mb-0">Carico (+) o rettifica (−)</label><input type="number" class="form-control form-control-sm ui-w-130" id="mv<?php echo (int)$ct['id']; ?>" name="quantita" required placeholder="es. 50 o -3"></div>
                    <div><label for="mn<?php echo (int)$ct['id']; ?>" class="form-label small fw-bold mb-0">Nota</label><input class="form-control form-control-sm" id="mn<?php echo (int)$ct['id']; ?>" name="nota" maxlength="255" placeholder="es. Nuovo arrivo"></div>
                    <button type="submit" name="movimento_contatore" value="1" class="btn btn-sm btn-outline-success fw-bold"><i class="fa fa-plus-minus me-1" aria-hidden="true"></i>Registra</button></form></div>
            <?php $mov = $cont_svc->movimenti((int)$ct['id']); if ($mov): ?><details class="small mt-2"><summary>Ultimi movimenti</summary><ul class="mb-0 mt-1"><?php foreach ($mov as $mv): ?><li><?php echo date('d/m/Y H:i', strtotime($mv['creato_il'])); ?> · <strong><?php echo ((int)$mv['quantita'] > 0 ? '+' : '') . (int)$mv['quantita']; ?></strong> · <?php echo $h($mv['nota']); ?> <span class="text-secondary">(<?php echo $h($mv['autore']); ?>)</span></li><?php endforeach; ?></ul></details><?php endif; ?>
        </div>
        <?php endif; ?>
    </div>
    <?php endforeach; ?>
    <form method="POST" class="border rounded p-2 bg-light"><?php csrf_field(); ?><input type="hidden" name="risorsa_id" value="<?php echo (int)$modifica['id']; ?>"><input type="hidden" name="contatore_id" value="0">
        <div class="small fw-bold mb-1"><i class="fa fa-plus me-1 text-success" aria-hidden="true"></i>Nuovo contatore</div>
        <div class="row g-2 align-items-end">
            <div class="col-md-3"><label class="form-label small mb-0" for="ncNome">Cosa si prenota</label><input class="form-control form-control-sm" id="ncNome" name="nome" maxlength="100" required placeholder="es. Campioni"></div>
            <div class="col-md-2"><label class="form-label small mb-0" for="ncUn">Unità</label><input class="form-control form-control-sm" id="ncUn" name="unita" maxlength="30" placeholder="es. campioni"></div>
            <div class="col-md-3"><label class="form-label small mb-0" for="ncMod">Modalità</label><select class="form-select form-select-sm rc-modalita" id="ncMod" name="modalita"><?php foreach (\App\Risorse\ServizioContatoriRisorse::MODALITA as $k => $n): ?><option value="<?php echo $k; ?>"><?php echo $h($n); ?></option><?php endforeach; ?></select></div>
            <div class="col-6 col-md-2"><label class="form-label small mb-0 rc-cap-et" for="ncCap">Capacità</label><input type="number" min="0" class="form-control form-control-sm" id="ncCap" name="capacita" value="10"></div>
            <div class="col-6 col-md-2 rc-per"><label class="form-label small mb-0" for="ncPer">Ogni</label><select class="form-select form-select-sm" id="ncPer" name="periodo"><?php foreach (\App\Risorse\ServizioContatoriRisorse::PERIODI as $k => $n): ?><option value="<?php echo $k; ?>"><?php echo $h($n); ?></option><?php endforeach; ?></select></div>
            <div class="col-6 col-md-2"><label class="form-label small mb-0" for="ncMin">Minimo</label><input type="number" min="1" class="form-control form-control-sm" id="ncMin" name="minimo" value="1"></div>
            <div class="col-6 col-md-2"><label class="form-label small mb-0" for="ncMax">Massimo</label><input type="number" min="1" class="form-control form-control-sm" id="ncMax" name="massimo" placeholder="nessun limite"></div>
            <div class="col-md-3"><label class="form-check small m-0"><input class="form-check-input" type="checkbox" name="obbligatorio" value="1" checked> da indicare sempre</label></div>
            <div class="col-md-2 ms-auto"><button type="submit" name="salva_contatore" value="1" class="btn btn-sm btn-success fw-bold w-100"><i class="fa fa-plus me-1" aria-hidden="true"></i>Aggiungi</button></div>
        </div>
        <div class="form-text">Con «Scorta» la capacità è la quantità iniziale; per «Per periodo» è il massimo per ogni giorno, settimana o mese.</div>
    </form>
    <script nonce="<?php echo csp_nonce(); ?>">
    document.querySelectorAll('#contatori .rc-modalita').forEach(function (sel) {
        function agg() { var f = sel.closest('form'); f.querySelectorAll('.rc-per').forEach(function (x) { x.hidden = sel.value === 'scorta'; }); var e = f.querySelector('.rc-cap-et'); if (e) e.textContent = sel.value === 'scorta' ? 'Quantità iniziale' : 'Capacità'; }
        sel.addEventListener('change', agg); agg();
    });
    </script>
</div></div>

<?php
    $diario_svc = \App\Core\App::per($conn)->get(\App\Risorse\ServizioDiarioBordo::class);
    $conf_d = $diario_svc->configurazione($modifica);
    $reg_d = (int)$modifica['diario_attivo'] ? $diario_svc->registro((int)$modifica['id']) : null;
?>
<div class="card border-0 shadow-sm mb-4" id="diario" style="border-left:4px solid #0369a1 !important;"><div class="card-body">
    <h6 class="fw-bold mb-1"><i class="fa fa-book-open me-1" style="color:#0369a1;" aria-hidden="true"></i>Diario di bordo e ritiro (auto e mezzi)</h6>
    <p class="small text-secondary mb-3">Due interruttori indipendenti, da accendere o spegnere mezzo per mezzo. Dopo ogni uso chi ha prenotato (o un altro conducente che indica, o il responsabile) scrive nella scheda del viaggio le <strong>tratte</strong>: data, chi guida, da dove a dove, km del contachilometri e carburante; i km percorsi si calcolano da soli. I km iniziali si propongono dall'ultima tratta del mezzo (se sono più bassi degli ultimi noti c'è un avviso, non un blocco). Un viaggio con almeno una tratta conta come compilato. Qui sotto si decidono gli <strong>altri campi del viaggio</strong> (per esempio le segnalazioni): quelli che oggi sono nelle tratte (data, conducente, luoghi, ore, km, litri) non si chiedono due volte. Un promemoria per email parte dopo la prenotazione.</p>
    <form method="POST" id="fDiarioRis"><?php csrf_field(); ?><input type="hidden" name="risorsa_id" value="<?php echo (int)$modifica['id']; ?>">
        <div class="row g-3 mb-3">
            <div class="col-md-6"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="dgAtt" name="diario_attivo" value="1" aria-describedby="dgAttAiuto"<?php echo (int)$modifica['diario_attivo'] ? ' checked' : ''; ?>><label class="form-check-label fw-bold" for="dgAtt">Diario di bordo obbligatorio</label></div>
                <div class="form-text" id="dgAttAiuto">Chi ha usato il mezzo deve compilarlo; finché non lo fa non può prenotare di nuovo e riceve un promemoria al giorno.</div></div>
            <div class="col-md-6"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="dgRit" name="ritiro_riconsegna" value="1" aria-describedby="dgRitAiuto"<?php echo (int)($modifica['ritiro_riconsegna'] ?? 0) ? ' checked' : ''; ?>><label class="form-check-label fw-bold" for="dgRit">Ritiro e riconsegna</label></div>
                <div class="form-text" id="dgRitAiuto">Chi prenota segna quando prende il mezzo e quando lo riporta, con i km.</div></div>
        </div>
        <div class="small fw-bold mb-1">Campi del diario <span class="fw-normal text-secondary">(partono dal modulo cartaceo: cambiali, togli o aggiungine)</span></div>
        <div id="rdCampi">
            <?php foreach ($conf_d['campi'] as $c): ?>
            <div class="row g-2 align-items-center mb-2 rc-campo">
                <div class="col-md-3"><input type="text" class="form-control form-control-sm rd-et" name="c_etichetta[]" value="<?php echo $h($c['etichetta']); ?>" placeholder="Domanda" aria-label="Domanda"></div>
                <div class="col-md-2"><select class="form-select form-select-sm" name="c_tipo[]" aria-label="Tipo"><?php foreach (\App\Risorse\ServizioCampiRisorsa::TIPI as $k => $n): ?><option value="<?php echo $k; ?>"<?php echo ($c['tipo'] ?? 'text') === $k ? ' selected' : ''; ?>><?php echo $h($n); ?></option><?php endforeach; ?></select></div>
                <div class="col-md-3"><input type="text" class="form-control form-control-sm" name="c_opzioni[]" value="<?php echo $h(is_array($c['opzioni'] ?? null) ? implode(', ', $c['opzioni']) : ($c['opzioni'] ?? '')); ?>" placeholder="Scelte separate da virgola" aria-label="Scelte"></div>
                <div class="col-md-2"><input type="text" class="form-control form-control-sm" name="c_aiuto[]" value="<?php echo $h($c['aiuto'] ?? ''); ?>" placeholder="Aiuto (facoltativo)" aria-label="Aiuto"></div>
                <div class="col-md-2 d-flex gap-2 align-items-center"><input type="hidden" name="c_obbl[]" value="<?php echo !empty($c['obbligatorio']) ? '1' : '0'; ?>"><label class="form-check small m-0 text-nowrap"><input class="form-check-input rc-obbl" type="checkbox"<?php echo !empty($c['obbligatorio']) ? ' checked' : ''; ?>> obbligatorio</label>
                    <button type="button" class="btn btn-sm btn-outline-danger rc-togli" aria-label="Togli il campo"><i class="fa fa-times" aria-hidden="true"></i></button></div>
            </div>
            <?php endforeach; ?>
        </div>
        <template id="rdModello"><div class="row g-2 align-items-center mb-2 rc-campo">
            <div class="col-md-3"><input type="text" class="form-control form-control-sm rd-et" name="c_etichetta[]" placeholder="Domanda" aria-label="Domanda"></div>
            <div class="col-md-2"><select class="form-select form-select-sm" name="c_tipo[]" aria-label="Tipo"><?php foreach (\App\Risorse\ServizioCampiRisorsa::TIPI as $k => $n): ?><option value="<?php echo $k; ?>"><?php echo $h($n); ?></option><?php endforeach; ?></select></div>
            <div class="col-md-3"><input type="text" class="form-control form-control-sm" name="c_opzioni[]" placeholder="Scelte separate da virgola" aria-label="Scelte"></div>
            <div class="col-md-2"><input type="text" class="form-control form-control-sm" name="c_aiuto[]" placeholder="Aiuto (facoltativo)" aria-label="Aiuto"></div>
            <div class="col-md-2 d-flex gap-2 align-items-center"><input type="hidden" name="c_obbl[]" value="0"><label class="form-check small m-0 text-nowrap"><input class="form-check-input rc-obbl" type="checkbox"> obbligatorio</label>
                <button type="button" class="btn btn-sm btn-outline-danger rc-togli" aria-label="Togli il campo"><i class="fa fa-times" aria-hidden="true"></i></button></div>
        </div></template>
        <button type="button" class="btn btn-sm btn-outline-secondary fw-bold mb-3" id="rdAggiungi"><i class="fa fa-plus me-1" aria-hidden="true"></i>Aggiungi un campo</button>
        <div class="border rounded p-2 bg-light mb-3">
            <div class="small fw-bold mb-1">Quali campi sono… <span class="fw-normal text-secondary">(servono ai controlli sui km e ai totali: anche se cambi i nomi funzionano)</span></div>
            <div class="row g-2">
                <?php foreach (\App\Risorse\ServizioDiarioBordo::RUOLI as $k_r => $n_r): ?>
                <div class="col-md-4"><label class="form-label small mb-0" for="rd_<?php echo $k_r; ?>"><?php echo $h($n_r); ?></label>
                    <select class="form-select form-select-sm rd-ruolo" id="rd_<?php echo $k_r; ?>" name="ruolo_<?php echo $k_r; ?>" data-val="<?php echo $h($conf_d['ruoli'][$k_r] ?? ''); ?>"></select></div>
                <?php endforeach; ?>
            </div>
        </div>
        <button type="submit" name="salva_diario_risorsa" value="1" class="btn btn-sm btn-primary fw-bold"><i class="fa fa-save me-1" aria-hidden="true"></i>Salva diario e ritiro</button>
    </form>
    <?php if ($reg_d): ?>
    <div class="border-top mt-3 pt-2 small">
        <strong><?php echo (int)$reg_d['totali']['viaggi']; ?> viaggi · <?php echo (int)$reg_d['totali']['tratte']; ?> tratte · <?php echo (int)$reg_d['totali']['km']; ?> km · <?php echo number_format($reg_d['totali']['litri'], 1, ',', '.'); ?> litri</strong> nel registro del mezzo.
        <span class="ms-2 d-inline-block"><?php echo pn_scarica('risorse.php?p_id=' . (int)$filtro_p . '&diario_xlsx=' . (int)$modifica['id']); ?></span>
        <span class="text-secondary ms-2">Il registro si guarda anche da «Gestisci la risorsa» (<a href="../risorsa_gestisci.php?id=<?php echo (int)$modifica['id']; ?>#registro">apri</a>); il diario di ogni viaggio lo verifica chi gestisce il mezzo dalla scheda del viaggio.</span>
    </div>
    <?php endif; ?>
    <script nonce="<?php echo csp_nonce(); ?>">
    (function () {
        var box = document.getElementById('rdCampi');
        function ruoli() {
            var et = Array.prototype.map.call(box.querySelectorAll('.rd-et'), function (i) { return i.value.trim(); }).filter(Boolean);
            document.querySelectorAll('#diario .rd-ruolo').forEach(function (s) {
                var v = s.dataset.val !== undefined && s.dataset.val !== '' ? s.dataset.val : s.value; s.innerHTML = '<option value="">— nessuno —</option>';
                et.forEach(function (e) { var o = document.createElement('option'); o.value = e; o.textContent = e; if (e === v) o.selected = true; s.appendChild(o); });
                s.dataset.val = s.value;
            });
        }
        document.getElementById('rdAggiungi').addEventListener('click', function () { box.appendChild(document.getElementById('rdModello').content.cloneNode(true)); box.lastElementChild.querySelector('input').focus(); });
        box.addEventListener('click', function (e) { var b = e.target.closest('.rc-togli'); if (b) { b.closest('.rc-campo').remove(); ruoli(); } });
        box.addEventListener('input', function (e) { if (e.target.classList.contains('rd-et')) { document.querySelectorAll('#diario .rd-ruolo').forEach(function (s) { s.dataset.val = s.value; }); ruoli(); } });
        document.getElementById('diario').addEventListener('change', function (e) {
            if (e.target.classList.contains('rc-obbl')) e.target.closest('div').querySelector('input[type=hidden]').value = e.target.checked ? '1' : '0';
            if (e.target.classList.contains('rd-ruolo')) e.target.dataset.val = e.target.value;
        });
        ruoli();
    })();
    </script>
</div></div>
<?php endif; ?>

<?php if ($modifica):
    $scad_svc = \App\Core\App::per($conn)->get(\App\Risorse\ServizioScadenzeRisorsa::class);
    $scadenze_m = $scad_svc->elenco((int)$modifica['id']);
    $col_sc = ['ok' => ['success', 'in regola'], 'in_scadenza' => ['warning', 'in scadenza'], 'scaduta' => ['danger', 'scaduta']];
?>
<div class="card border-0 shadow-sm mb-4 ui-bsx-4-pericolo-forte" id="scadenze"><div class="card-body">
    <h6 class="fw-bold mb-1"><i class="fa fa-bell me-1 text-danger" aria-hidden="true"></i>Scadenze</h6>
    <p class="small text-secondary mb-3">Per le cose da rinnovare nel tempo (bollo, assicurazione, tagliando, revisione di un'auto; taratura di uno strumento…). Il responsabile riceve un'email prima della data e un'altra se è scaduta; le rinnova dal cruscotto della risorsa.</p>
    <datalist id="dlScad"><?php foreach (\App\Risorse\ServizioScadenzeRisorsa::PROPOSTE as $pr_s): ?><option value="<?php echo $h($pr_s); ?>"><?php endforeach; ?></datalist>
    <?php foreach ($scadenze_m as $sc): [$cl_s, $tx_s] = $col_sc[$sc['stato']]; ?>
    <form method="POST" class="row g-2 align-items-end mb-2"><?php csrf_field(); ?><input type="hidden" name="risorsa_id" value="<?php echo (int)$modifica['id']; ?>"><input type="hidden" name="scadenza_id" value="<?php echo (int)$sc['id']; ?>">
        <div class="col-md-3"><label class="form-label small mb-0">Cosa scade</label><input aria-label="Cosa scade" class="form-control form-control-sm" name="nome" list="dlScad" value="<?php echo $h($sc['nome']); ?>" maxlength="100" required></div>
        <div class="col-md-2"><label class="form-label small mb-0">Scade il</label><input aria-label="Scade il" type="date" class="form-control form-control-sm" name="scade_il" value="<?php echo $h($sc['scade_il']); ?>" required></div>
        <div class="col-md-2"><label class="form-label small mb-0">Avvisa prima (giorni)</label><input aria-label="Avvisa prima (giorni)" type="number" min="0" max="365" class="form-control form-control-sm" name="preavviso_giorni" value="<?php echo (int)$sc['preavviso_giorni']; ?>"></div>
        <div class="col-md-3"><label class="form-label small mb-0">Note</label><input aria-label="Note" class="form-control form-control-sm" name="note" value="<?php echo $h($sc['note']); ?>" maxlength="255"></div>
        <div class="col-md-2 d-flex gap-1 align-items-center"><span class="badge text-bg-<?php echo $cl_s; ?>" title="<?php echo (int)$sc['giorni']; ?> giorni"><?php echo $tx_s; ?></span>
            <button type="submit" name="salva_scadenza" value="1" class="btn btn-sm btn-outline-primary" aria-label="Salva"><i class="fa fa-save" aria-hidden="true"></i></button>
            <button type="submit" name="elimina_scadenza" value="<?php echo (int)$sc['id']; ?>" class="btn btn-sm btn-outline-danger" data-confirm="Eliminare la scadenza?" aria-label="Elimina"><i class="fa fa-trash" aria-hidden="true"></i></button></div>
    </form>
    <?php endforeach; ?>
    <form method="POST" class="row g-2 align-items-end border rounded p-2 bg-light"><?php csrf_field(); ?><input type="hidden" name="risorsa_id" value="<?php echo (int)$modifica['id']; ?>"><input type="hidden" name="scadenza_id" value="0">
        <div class="col-md-3"><label class="form-label small mb-0" for="nsNome">Nuova scadenza</label><input class="form-control form-control-sm" id="nsNome" name="nome" list="dlScad" maxlength="100" required placeholder="es. Assicurazione"></div>
        <div class="col-md-2"><label class="form-label small mb-0" for="nsData">Scade il</label><input type="date" class="form-control form-control-sm" id="nsData" name="scade_il" required></div>
        <div class="col-md-2"><label class="form-label small mb-0" for="nsPre">Avvisa prima (giorni)</label><input type="number" min="0" max="365" class="form-control form-control-sm" id="nsPre" name="preavviso_giorni" value="30"></div>
        <div class="col-md-3"><label class="form-label small mb-0" for="nsNote">Note</label><input class="form-control form-control-sm" id="nsNote" name="note" maxlength="255"></div>
        <div class="col-md-2"><button type="submit" name="salva_scadenza" value="1" class="btn btn-sm btn-success fw-bold w-100"><i class="fa fa-plus me-1" aria-hidden="true"></i>Aggiungi</button></div>
    </form>
</div></div>
<?php endif; ?>

<?php $mezzi_diario = array_values(array_filter($risorse, fn($x) => (int)($x['diario_attivo'] ?? 0) === 1));
if ($mezzi_diario): [$pa_dal_f, $pa_al_f] = \App\Core\App::per($conn)->get(\App\Risorse\ServizioDiarioBordo::class)->meseCorrente(); ?>
<div class="card border-0 shadow-sm mb-4 ui-bsx-4-blu" id="parco-auto"><div class="card-body">
    <h2 class="h6 fw-bold mb-1"><i class="fa fa-car me-1 ui-c-informazione-forte" aria-hidden="true"></i>Registro di tutti i mezzi</h2>
    <p class="small text-secondary mb-3">In un solo file le tratte dei diari di bordo di tutti i mezzi con il diario acceso (<?php echo $h(implode(', ', array_column($mezzi_diario, 'nome'))); ?>): la colonna «Mezzo» per prima, poi le stesse colonne del registro di ogni mezzo, e in fondo i totali di ogni mezzo (viaggi, km, litri) e di tutti insieme. Di partenza il mese in corso; lascia vuote le date per avere tutto.</p>
    <form method="GET" action="risorse.php#parco-auto" data-risponde-file class="d-flex flex-wrap gap-2 align-items-end">
        <input type="hidden" name="p_id" value="<?php echo (int)$filtro_p; ?>"><input type="hidden" name="parco_auto" value="1">
        <div><label class="form-label small fw-bold mb-0" for="paDal">Dal</label><input type="date" class="form-control form-control-sm" id="paDal" name="rdal" value="<?php echo $h($pa_dal_f); ?>"></div>
        <div><label class="form-label small fw-bold mb-0" for="paAl">Al</label><input type="date" class="form-control form-control-sm" id="paAl" name="ral" value="<?php echo $h($pa_al_f); ?>"></div>
        <?php foreach (\App\Infrastructure\Documenti\TabellaEsportabile::FORMATI as $k_f => $n_f): ?>
        <button type="submit" name="scarica" value="<?php echo $k_f; ?>" class="btn btn-sm <?php echo $k_f === 'xlsx' ? 'btn-primary fw-bold' : 'btn-outline-secondary'; ?>"><i class="fa <?php echo ['xlsx' => 'fa-file-excel', 'pdf' => 'fa-file-pdf', 'csv' => 'fa-file-csv'][$k_f]; ?> me-1" aria-hidden="true"></i><?php echo $n_f; ?></button>
        <?php endforeach; ?>
    </form>
</div></div>
<?php endif; ?>

<?php if ($risorse): ?>
<div class="row g-3 mb-4">
    <?php foreach ($risorse as $r): $orari = orari_risorsa($conn, (int)$r['id']); ?>
    <div class="col-md-6 col-xl-4">
        <div class="card border-0 shadow-sm h-100<?php echo (int)$r['attiva'] ? '' : ' opacity-75'; ?>">
            <div class="card-body">
                <div class="d-flex justify-content-between gap-2">
                    <h2 class="h6 fw-bold mb-1"><i class="fa <?php echo TIPI_RISORSA[$r['tipo']][1] ?? 'fa-cube'; ?> me-1 text-primary" aria-hidden="true"></i><?php echo $h($r['nome']); ?></h2>
                    <?php if (!(int)$r['attiva']): ?><span class="badge bg-secondary">Non prenotabile</span><?php endif; ?>
                </div>
                <div class="small text-secondary mb-2"><?php echo $h(implode(' · ', array_filter([TIPI_RISORSA[$r['tipo']][0] ?? '', $r['luogo'], $r['capienza'] ? $r['capienza'] . ' posti' : '']))); ?></div>
                <div class="small mb-2">
                    <?php if (($r['modalita'] ?? 'orario') === 'periodo'): ?>Dal… al…<?php echo (int)($r['ritiro_riconsegna'] ?? 0) ? ' (ritiro e riconsegna)' : ''; ?>, orari a passi di <strong><?php echo (int)$r['durata_slot']; ?> min</strong>, fino a <?php echo (int)$r['max_giorni']; ?> giorni da oggi · <?php echo $h(ACCESSI_RISORSA[$r['accesso']] ?? ''); ?>
                    <?php else: ?>Slot da <strong><?php echo (int)$r['durata_slot']; ?> min</strong><?php echo (int)($r['ritiro_riconsegna'] ?? 0) ? ' (ritiro e riconsegna)' : ''; ?>, fino a <?php echo (int)$r['max_slot']; ?> di seguito · <?php echo $h(ACCESSI_RISORSA[$r['accesso']] ?? ''); ?><?php endif; ?>
                    <?php if ((int)$r['approvazione']): ?> · <span class="text-warning-emphasis fw-bold">con approvazione</span><?php endif; ?>
                    <?php if ((int)$r['ripetizione']): ?> · ripetibile ogni settimana<?php endif; ?>
                </div>
                <div class="small text-secondary">
                    <?php if (!$orari): ?><?php if (($r['modalita'] ?? 'orario') === 'periodo'): ?><span>Nessun orario: si prende e si riporta a qualunque ora.</span><?php elseif (($r['modalita'] ?? 'orario') === 'richiesta'): ?><span>Su richiesta: gli orari non servono.</span><?php else: ?><span class="text-danger">Nessun orario: non prenotabile.</span><?php endif; ?><?php endif; ?>
                    <?php foreach ($orari as $g => $fasce): ?><div><strong><?php echo mb_substr(GIORNI_SETTIMANA[$g], 0, 3); ?></strong> <?php echo $h(implode(', ', array_map(fn($x) => substr($x[0], 0, 5) . '–' . substr($x[1], 0, 5), $fasce))); ?></div><?php endforeach; ?>
                </div>
            </div>
            <div class="card-footer bg-white d-flex justify-content-between align-items-center">
                <a href="prenotazioni_risorse.php?p_id=<?php echo $filtro_p; ?>&amp;risorsa=<?php echo (int)$r['id']; ?>" class="small text-decoration-none"><strong><?php echo (int)$r['future']; ?></strong> prenotazioni future</a>
                <div class="d-flex gap-1">
                    <a href="../risorsa_gestisci.php?id=<?php echo (int)$r['id']; ?>" class="btn btn-sm btn-outline-success" title="Gestisci: indisponibilità" aria-label="Gestisci <?php echo $h($r['nome']); ?>"><i class="fa fa-sliders" aria-hidden="true"></i><span class="ms-1">Gestisci</span></a>
                    <a href="risorse.php?p_id=<?php echo $filtro_p; ?>&amp;modifica=<?php echo (int)$r['id']; ?>" class="btn btn-sm btn-outline-primary" title="Modifica" aria-label="Modifica <?php echo $h($r['nome']); ?>"><i class="fa fa-pen" aria-hidden="true"></i></a>
                    <form method="POST" class="m-0"><?php csrf_field(); ?>
                        <button type="submit" name="elimina_risorsa" value="<?php echo (int)$r['id']; ?>" class="btn btn-sm btn-outline-danger" title="Elimina" aria-label="Elimina <?php echo $h($r['nome']); ?>"
                                data-confirm="Eliminare &quot;<?php echo $h($r['nome']); ?>&quot; con le sue prenotazioni passate? Se ha prenotazioni future verrà solo resa non prenotabile."><i class="fa fa-trash-alt" aria-hidden="true"></i></button>
                    </form>
                </div>
            </div>
        </div>
    </div>
    <?php endforeach; ?>
</div>

<div class="card border-0 shadow-sm" id="chiusure">
    <div class="card-header bg-white fw-bold"><i class="fa fa-calendar-xmark me-1 text-danger" aria-hidden="true"></i>Chiusure (festività, ponti, manutenzione)</div>
    <div class="card-body">
        <form method="POST" class="row g-2 align-items-end mb-3">
            <?php csrf_field(); ?>
            <div class="col-6 col-md-2"><label class="form-label small fw-bold" for="chDal">Dal</label><input type="date" class="form-control form-control-sm" id="chDal" name="dal" required></div>
            <div class="col-6 col-md-2"><label class="form-label small fw-bold" for="chAl">Al</label><input type="date" class="form-control form-control-sm" id="chAl" name="al"></div>
            <div class="col-6 col-md-2"><label class="form-label small fw-bold" for="chDalle">Dalle ore <span class="fw-normal text-muted">(facoltativa)</span></label><input type="time" class="form-control form-control-sm" id="chDalle" name="dalle"></div>
            <div class="col-6 col-md-2"><label class="form-label small fw-bold" for="chAlle">Alle ore <span class="fw-normal text-muted">(facoltativa)</span></label><input type="time" class="form-control form-control-sm" id="chAlle" name="alle"></div>
            <div class="col-md-4"><label class="form-label small fw-bold" for="chRis">Cosa</label>
                <select class="form-select form-select-sm" id="chRis" name="risorsa_chiusura"><option value="0">Tutta l'area</option><?php foreach ($risorse as $r): ?><option value="<?php echo (int)$r['id']; ?>"><?php echo $h($r['nome']); ?></option><?php endforeach; ?></select></div>
            <div class="col-md-6"><label class="form-label small fw-bold" for="chMot">Motivo</label><input type="text" class="form-control form-control-sm" id="chMot" name="motivo" maxlength="255" placeholder="es. Vacanze di Natale, manutenzione dello strumento"></div>
            <div class="col-md-2"><button type="submit" name="aggiungi_chiusura" value="1" class="btn btn-sm btn-outline-danger fw-bold w-100"><i class="fa fa-plus me-1" aria-hidden="true"></i>Aggiungi</button></div>
            <div class="form-text">Senza le ore la risorsa è chiusa per i giorni interi; con le ore, di ogni giorno è chiusa solo da quell'ora a quell'ora (il resto resta prenotabile).</div>
        </form>
        <?php if (!$chiusure): ?>
            <p class="small text-muted mb-0">Nessuna chiusura in programma.</p>
        <?php else: ?>
            <ul class="list-group list-group-flush small">
            <?php foreach ($chiusure as $c): ?>
                <li class="list-group-item d-flex justify-content-between align-items-center px-0">
                    <span><strong><?php echo date('d/m/Y', strtotime($c['dal'])) . ($c['al'] !== $c['dal'] ? ' – ' . date('d/m/Y', strtotime($c['al'])) : ''); ?></strong>
                        · <?php echo $c['risorsa_id'] ? $h($c['risorsa_nome']) : "Tutta l'area"; ?><?php echo !\App\Risorse\Chiusure::giornoIntero($c) ? ' · ' . $h(\App\Risorse\Chiusure::testoOre($c)) : ''; ?><?php echo $c['motivo'] !== '' ? ' · ' . $h($c['motivo']) : ''; ?><?php echo ($c['creata_da'] ?? '') !== '' ? ' <span class="text-secondary">(' . $h($c['creata_da']) . ')</span>' : ''; ?></span>
                    <form method="POST" class="m-0"><?php csrf_field(); ?><button type="submit" name="elimina_chiusura" value="<?php echo (int)$c['id']; ?>" class="btn btn-sm btn-link text-danger p-0" aria-label="Elimina la chiusura"><i class="fa fa-times" aria-hidden="true"></i></button></form>
                </li>
            <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<style>
/* Misure e colori usati solo in questa pagina */
.ui-bsx-4-pericolo-forte { border-left: 4px solid var(--dibest-pericolo-forte) !important; }
.ui-w-40 { width: 40px; }
</style>
<?php require_once 'admin_footer.php'; ?>
