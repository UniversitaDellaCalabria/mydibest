<?php
// calendario_area.php - Pagina pubblica delle aree "Calendari e risorse": elenco delle risorse (aule, laboratori,
// sportelli) e, scelta una risorsa, la settimana con gli slot liberi da prenotare (uno o più di seguito,
// anche ogni settimana se la risorsa lo consente). Incluso da master_template.php dopo i controlli di visibilità:
// usa $page_cfg, $p_id, $utente_logged, $current_filename, $banner_manutenzione_admin.
if (!isset($page_cfg) || tipo_area($page_cfg) !== 'calendario') { http_response_code(404); exit; }

$repo_ris = \App\Core\App::per($conn)->get(\App\Risorse\RisorsaRepository::class);
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$pagina_url = $current_filename . '.php';
$col = colore_valido($page_cfg['colore_primario'] ?? '', '#0056B3');
$col_txt = colore_testo_su($col);
$utente = null;
if ($utente_logged) {
    $utente = $repo_ris->utente((int)$_SESSION['utente_id']);
}

// ── Prenotazione ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['prenota_risorsa'])) {
    csrf_verify($_POST['csrf_token'] ?? '');
    $r = risorsa($conn, (int)($_POST['risorsa_id'] ?? 0));
    $torna = $pagina_url . '?risorsa=' . (int)($r['id'] ?? 0) . '&dal=' . urlencode((string)($_POST['settimana'] ?? ''));
    if (!$utente) { flash_set("Accedi per prenotare.", 'warning'); }
    elseif (!$r || (int)$r['pagina_id'] !== $p_id) { flash_set("Risorsa non trovata.", 'danger'); }
    elseif ((int)$r['chiede_motivo'] && trim((string)($_POST['motivo'] ?? '')) === '') { flash_set(($r['tipo'] ?? '') === 'laboratorio' ? "Indica il titolo della prenotazione." : "Indica il motivo della prenotazione.", 'danger'); }
    elseif (!check_rate_limit($conn, 'prenota_risorsa', 30, 600)) { flash_set("Troppe richieste: riprova tra qualche minuto.", 'danger'); }
    else {
        // Campi personalizzati della risorsa e quantità dei contatori (vedi admin: Risorse → «Campi della prenotazione» e «Contatori»)
        $svc_campi = \App\Core\App::per($conn)->get(\App\Risorse\ServizioCampiRisorsa::class);
        [$risposte_json, $err_campi] = $svc_campi->leggi($svc_campi->campi($r), $_POST);
        // Servizi e analisi del laboratorio e numero di campioni (R8): letti e controllati contro l'elenco della risorsa, non contro quello che dice il browser
        $letto_servizi = ($r['modalita'] ?? 'orario') === 'orario' ? \App\Core\App::per($conn)->get(\App\Risorse\ServizioServiziRisorsa::class)->leggi($r, $_POST) : null;
        if ($letto_servizi !== null) $err_campi = array_merge($err_campi, $letto_servizi['errori']);
        // Descrizione e file allegati (R12, solo laboratori a orario): i file si controllano prima di prenotare (se uno non va non si prenota niente), si salvano dopo
        $svc_messaggi = \App\Core\App::per($conn)->get(\App\Risorse\ServizioMessaggiPrenotazione::class);
        $file_pren = \App\Risorse\AllegatiRichieste::elenco($_FILES['allegati'] ?? null);
        $err_campi = array_merge($err_campi, $svc_messaggi->erroriAllegatiCreazione($r, $file_pren));
        $conducenti_json = (int)$r['diario_attivo'] ? \App\Core\App::per($conn)->get(\App\Risorse\ServizioDiarioBordo::class)->coConducentiDaForm($_POST) : null;
        $esito = $err_campi ? ['errore' => implode(' ', $err_campi), 'codici' => [], 'saltate' => [], 'stato' => '', 'serie' => null]
            : (($r['modalita'] ?? 'orario') === 'periodo'
                // un mezzo si prenota «dal… al…» su più giorni (anche con un POST fatto a mano): il servizio rifà tutti i controlli, la sovrapposizione dentro la transazione
                ? \App\Core\App::per($conn)->get(\App\Risorse\ServizioRisorse::class)->prenotaPeriodo($r, $utente, (string)($_POST['inizio'] ?? ''), (string)($_POST['fine'] ?? ''), (string)($_POST['motivo'] ?? ''),
                    ['risposte_json' => $risposte_json, 'co_conducenti_json' => $conducenti_json])
            : prenota_risorsa($conn, $r, $utente, (string)($_POST['inizio'] ?? ''), (int)($_POST['n_slot'] ?? 1), (string)($_POST['motivo'] ?? ''),
                              !empty($_POST['ripeti']) ? (string)($_POST['ripeti_fino'] ?? '') : null, ['quantita' => array_map('intval', (array)($_POST['qta'] ?? [])), 'risposte_json' => $risposte_json,
                               'co_conducenti_json' => $conducenti_json, 'descrizione' => (string)($_POST['descrizione'] ?? '')] + ($letto_servizi !== null ? ['servizi' => $letto_servizi] : []), (string)($_POST['frequenza'] ?? 'settimana')));
        if ($esito['errore']) flash_set($esito['errore'], 'danger');
        else {
            $pren = array_values(array_filter(array_map(fn($c) => prenotazione_risorsa($conn, $c), $esito['codici'])));
            $err_file = $svc_messaggi->allegaAllaCreazione($r, $utente, $esito['codici'], $file_pren);
            if ($pren) {
                email_prenotazione_risorsa($conn, $pren[0], 'registrata', array_slice($pren, 1), $esito['saltate']);
                notifica_gestori_risorsa($conn, $pren[0], 'nuova', count($pren));
            }
            $msg = ($esito['stato'] === 'da_approvare' ? "Richiesta inviata: riceverai un'email quando sarà approvata." : "Prenotazione confermata.")
                 . ((int)($r['ritiro_riconsegna'] ?? 0) === 1 ? " Quando prendi il mezzo e quando lo riporti segnalo dalla prenotazione (qui sotto): «Ritiro e riconsegna»." : '')
                 . (count($pren) > 1 ? " Date prenotate: " . count($pren) . "." : '')
                 . ($esito['saltate'] ? " Non disponibili e quindi saltate: " . $h(implode(', ', array_map(fn($d) => date('d/m', strtotime($d)), array_keys($esito['saltate'])))) . "." : '')
                 . " Ti abbiamo inviato un'email di riepilogo."
                 . ($err_file !== null ? " Ma i file allegati non si sono salvati (" . $h($err_file) . "): puoi mandarli dai messaggi della prenotazione." : '');
            flash_set($msg, ($esito['saltate'] || $err_file !== null) ? 'warning' : 'success');
        }
    }
    header('Location: ' . $torna); exit;
}

// ── Lista d'attesa: ci si mette in coda per uno slot occupato, o si esce dalla coda ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['attesa_risorsa']) || isset($_POST['annulla_attesa']))) {
    csrf_verify($_POST['csrf_token'] ?? '');
    $r = risorsa($conn, (int)($_POST['risorsa_id'] ?? 0));
    $torna = $pagina_url . '?risorsa=' . (int)($r['id'] ?? 0) . '&dal=' . urlencode((string)($_POST['settimana'] ?? ''));
    if (!$utente) flash_set("Accedi per metterti in lista d'attesa.", 'warning');
    elseif (!$r || (int)$r['pagina_id'] !== $p_id) flash_set("Risorsa non trovata.", 'danger');
    elseif (isset($_POST['annulla_attesa'])) {
        flash_set(\App\Core\App::per($conn)->get(\App\Risorse\ListaAttesaRisorse::class)->annulla((int)$_POST['annulla_attesa'], (int)$utente['id']) ? "Sei uscito dalla lista d'attesa." : "Non è stato possibile togliere la lista d'attesa.", 'success');
    } elseif (!check_rate_limit($conn, 'attesa_risorsa', 30, 600)) flash_set("Troppe richieste: riprova tra qualche minuto.", 'danger');
    else {
        $err_att = \App\Core\App::per($conn)->get(\App\Risorse\ServizioRisorse::class)->mettiInAttesa($r, $utente, (string)($_POST['inizio'] ?? ''), (int)($_POST['n_slot'] ?? 1), (string)($_POST['motivo'] ?? ''));
        flash_set($err_att ?? "Sei in lista d'attesa: se lo slot si libera ricevi un'email e hai 24 ore per prenotarlo.", $err_att ? 'warning' : 'success');
    }
    header('Location: ' . $torna); exit;
}

// ── Annullamento da parte di chi ha prenotato ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['annulla_pren_risorsa'])) {
    csrf_verify($_POST['csrf_token'] ?? '');
    $p = prenotazione_risorsa($conn, (int)$_POST['annulla_pren_risorsa']);
    if ($utente && $p && (int)$p['utente_id'] === (int)$utente['id'] && strtotime($p['inizio']) > time()
        && cambia_stato_prenotazione_risorsa($conn, (int)$p['id'], 'annullata', false)) flash_set("Prenotazione annullata.");
    else flash_set("Non è stato possibile annullare la prenotazione.", 'warning');
    header('Location: ' . $pagina_url . (isset($_POST['risorsa_id']) ? '?risorsa=' . (int)$_POST['risorsa_id'] : '')); exit;
}

$risorse = $repo_ris->attiveDellArea((int)$p_id);
$sel = null;
if (isset($_GET['risorsa'])) foreach ($risorse as $x) if ((int)$x['id'] === (int)$_GET['risorsa']) $sel = $x;

// Settimana mostrata (da lunedì); non prima di questa settimana
$lun_oggi = strtotime('monday this week', strtotime('today'));
// «slot» = l'ora libera cliccata nel calendario (Y-m-d H:i:s): la settimana si apre su quel giorno e lo slot è già scelto nel modulo
$slot_pre = preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string)($_GET['slot'] ?? '')) ? (string)$_GET['slot'] : '';
$dal_param = (string)($_GET['dal'] ?? '') !== '' ? (string)$_GET['dal'] : substr($slot_pre, 0, 10);
$dal = preg_match('/^\d{4}-\d{2}-\d{2}$/', $dal_param) ? strtotime('monday this week', strtotime($dal_param)) : $lun_oggi;
if ($dal < $lun_oggi) $dal = $lun_oggi;
$ultimo = $sel ? strtotime('+' . (int)$sel['max_giorni'] . ' days', strtotime('today')) : $dal;
if ($dal > $ultimo) $dal = strtotime('monday this week', $ultimo);

$mie = [];
if ($utente) {
    $mie = $repo_ris->prenotazioniDellUtente((int)$p_id, (int)$utente['id']);
}
$puo = $sel && $utente ? puo_prenotare_risorsa($conn, $sel, $utente) : false;
$svc_attesa = \App\Core\App::per($conn)->get(\App\Risorse\ListaAttesaRisorse::class);
$mie_attese = $sel && $utente ? array_values(array_filter($svc_attesa->dellUtente((int)$utente['id']), fn($x) => (int)$x['risorsa_id'] === (int)$sel['id'])) : [];
$url_login = 'saml_login.php?redirect=' . urlencode($pagina_url . ($sel ? '?risorsa=' . (int)$sel['id'] : ''));

require_once 'header.php';
?>
<style>
.cal-wrap { max-width: <?php echo $h($page_cfg['larghezza_contenitore'] ?? '85%'); ?>; }
@media (max-width: 767px) { .cal-wrap { max-width: 100%; } }
.ris-card { border-top: 4px solid <?php echo $col; ?> !important; border-radius: 12px; height: 100%; }
.ris-card::after { display: none; }
.sett { display: grid; grid-template-columns: repeat(auto-fit, minmax(130px, 1fr)); gap: .75rem; }
.giorno { background: #fff; border: 1px solid #e2e8f0; border-radius: 10px; padding: .6rem; }
.giorno.oggi { border-color: <?php echo $col; ?>; box-shadow: 0 0 0 1px <?php echo $col; ?>; }
.giorno h3 { font-size: .85rem; font-weight: 700; margin: 0 0 .5rem; text-transform: capitalize; }
.slot { display: block; width: 100%; border-radius: 6px; font-size: .8rem; padding: .3rem .2rem; margin-bottom: .3rem; text-align: center; border: 1px solid transparent; font-weight: 600; }
.slot-libero { background: #ecfdf5; color: #065f46; border-color: #a7f3d0; cursor: pointer; }
.slot-libero:hover, .slot-libero:focus-visible { background: <?php echo $col; ?>; color: <?php echo $col_txt; ?>; border-color: <?php echo $col; ?>; }
.slot-libero.scelto { background: <?php echo $col; ?>; color: <?php echo $col_txt; ?>; outline: 2px solid #0f172a; }
.slot-no { background: #f1f5f9; color: #94a3b8; text-decoration: line-through; }
.slot-attesa { cursor: pointer; text-decoration: none; }
.slot-attesa:hover, .slot-attesa:focus-visible { background: #fef3c7; color: #92400e; border-color: #fcd34d; }
.slot-chiuso { background: #fef2f2; color: #991b1b; font-weight: 500; font-size: .75rem; }
.giorno-nav { display: flex; align-items: center; gap: .5rem; margin-bottom: .75rem; }
.giorno-nav-nome { flex: 1; text-align: center; font-weight: 700; text-transform: capitalize; line-height: 1.2; }
.giorno-nav .btn { white-space: nowrap; font-size: .85rem; padding: .45rem .6rem; }
@media (max-width: 767.98px) {
    /* U1: sul telefono un giorno alla volta (con JS; senza JS restano tutti, uno sotto l'altro) e orari più grandi da toccare */
    #settimana.un-giorno { grid-template-columns: 1fr; }
    #settimana.un-giorno .giorno:not(.mostrato) { display: none; }
    #settimana.un-giorno .giorno h3 { display: none; }
    #settimana.un-giorno .slot { font-size: .95rem; padding: .6rem .3rem; }
}
#formPrenRis { scroll-margin-top: 1rem; }
.legenda span { display: inline-flex; align-items: center; gap: .3rem; margin-right: 1rem; font-size: .8rem; }
.legenda i { width: 14px; height: 14px; border-radius: 3px; display: inline-block; }
</style>

<div class="container cal-wrap my-4">
    <?php echo $banner_manutenzione_admin; ?>
    <?php echo flash_html(); ?>

    <div class="card shadow-sm border-0 p-4 mb-4" style="border-left: 5px solid <?php echo $col; ?> !important; border-radius: 12px;">
        <h1 class="fw-bold m-0" style="color: <?php echo $col; ?>;"><?php echo $h($page_cfg['titolo']); ?></h1>
        <?php if (!empty($page_cfg['sottotitolo'])): ?><div class="fs-5 fw-semibold text-secondary"><?php echo $h($page_cfg['sottotitolo']); ?></div><?php endif; ?>
        <?php if (!empty($page_cfg['hero_descrizione'])): ?><div class="mt-2"><?php echo $page_cfg['hero_descrizione']; ?></div><?php endif; ?>
        <?php if (!$utente): ?>
            <div class="mt-3"><a href="<?php echo $h($url_login); ?>" class="btn btn-sm fw-bold" style="background: <?php echo $col; ?>; color: <?php echo $col_txt; ?>;"><i class="fa fa-key me-1" aria-hidden="true"></i>Accedi per prenotare</a>
                <span class="small text-secondary ms-2">Le disponibilità si vedono anche senza accesso.</span></div>
        <?php endif; ?>
    </div>

    <?php $diari_dc = $utente ? \App\Core\App::per($conn)->get(\App\Risorse\ServizioDiarioBordo::class)->daCompilare($utente) : [];
    $diari_dc = array_values(array_filter($diari_dc, fn($x) => in_array((int)$x['risorsa_id'], array_map(fn($rr) => (int)$rr['id'], $risorse), true)));
    if ($diari_dc): ?>
    <div class="card border-0 mb-4 ui-r-12" style="border-left: 5px solid #0369a1 !important; box-shadow: 0 1px 6px rgba(15,23,42,.08);">
        <div class="card-body">
            <h2 class="h6 fw-bold mb-2"><i class="fa fa-book-open me-1" style="color:#0369a1;" aria-hidden="true"></i>Diario di bordo da compilare</h2>
            <ul class="list-unstyled mb-0 small">
            <?php foreach ($diari_dc as $dd): ?>
                <li class="d-flex flex-wrap align-items-center gap-2 py-1 border-bottom"><strong><?php echo $h(quando_risorsa($dd)); ?></strong> · <?php echo $h($dd['risorsa_nome']); ?>
                    <a href="prenotazione_mezzo.php?c=<?php echo urlencode($dd['codice']); ?>#tratte" class="btn btn-sm btn-primary fw-bold ms-auto py-0">Compila il diario</a></li>
            <?php endforeach; ?>
            </ul>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($mie): ?>
    <div class="card shadow-sm border-0 mb-4 ui-r-12">
        <div class="card-body">
            <h2 class="h6 fw-bold mb-2"><i class="fa fa-bookmark me-1" style="color: <?php echo $col; ?>;" aria-hidden="true"></i>Le tue prossime prenotazioni</h2>
            <ul class="list-unstyled mb-0 small">
            <?php foreach ($mie as $m): ?>
                <li class="d-flex flex-wrap align-items-center gap-2 py-1 border-bottom">
                    <strong><?php echo $h(quando_risorsa($m)); ?></strong> · <?php echo $h($m['risorsa_nome']); ?>
                    <?php if ($m['stato'] === 'da_approvare'): ?><span class="badge bg-warning text-dark">In attesa di approvazione</span><?php endif; ?>
                    <?php $mezzo_m = ($m['risorsa_modalita'] ?? 'orario') === 'periodo'; $ritiro_m = (int)($m['risorsa_ritiro'] ?? 0) === 1; $da_riconsegnare_m = $ritiro_m && $m['stato'] === 'confermata' && empty($m['riconsegnata_il']) && strtotime($m['fine']) < time() - 2 * 3600; ?>
                    <?php if ($da_riconsegnare_m): ?><span class="badge bg-danger">Da riconsegnare</span><?php elseif ($ritiro_m && !empty($m['ritirata_il']) && empty($m['riconsegnata_il'])): ?><span class="badge bg-success">In corso</span><?php endif; ?>
                    <span class="ms-auto d-flex gap-2 align-items-center">
                        <?php if (($mezzo_m || $ritiro_m) && $m['stato'] === 'confermata'): ?><a href="prenotazione_mezzo.php?c=<?php echo urlencode($m['codice']); ?>" class="btn btn-sm btn-outline-primary fw-bold py-0"><i class="fa <?php echo $ritiro_m ? 'fa-key' : 'fa-car'; ?> me-1" aria-hidden="true"></i><?php echo $ritiro_m ? 'Ritiro e riconsegna' : 'Scheda del viaggio'; ?></a><?php endif; ?>
                        <a data-risponde-file href="risorsa_ics.php?code=<?php echo urlencode($m['codice']); ?>" class="text-decoration-none" title="Aggiungi al calendario"><i class="fa fa-calendar-plus" aria-hidden="true"></i><span class="visually-hidden">Aggiungi al calendario</span></a>
                        <form method="POST" class="m-0"><?php csrf_field(); ?><?php if ($sel): ?><input type="hidden" name="risorsa_id" value="<?php echo (int)$sel['id']; ?>"><?php endif; ?>
                            <?php if (!$mezzo_m || strtotime($m['inizio']) > time()): ?><button type="submit" name="annulla_pren_risorsa" value="<?php echo (int)$m['id']; ?>" class="btn btn-link btn-sm text-danger p-0" data-conferma="Annullare la prenotazione?">Annulla</button><?php endif; ?></form>
                    </span>
                </li>
            <?php endforeach; ?>
            </ul>
        </div>
    </div>
    <?php endif; ?>

    <?php if (!$risorse): ?>
        <div class="alert alert-info">Al momento non ci sono risorse prenotabili in quest'area.</div>
    <?php elseif (!$sel):
        // Due modi di vedere l'area: schede delle risorse oppure calendario di tutte le risorse (giorno, settimana, mese)
        $vista_cal = isset(\App\Risorse\Vista\Calendario::VISTE[$_GET['vista'] ?? '']) ? $_GET['vista'] : '';
    ?>
        <ul class="nav nav-pills gap-1 mb-3">
            <li class="nav-item"><a class="nav-link fw-bold<?php echo $vista_cal === '' ? ' active' : ''; ?>" style="<?php echo $vista_cal === '' ? 'background:' . $col . ';color:' . $col_txt . ';' : ''; ?>" href="<?php echo $h($pagina_url); ?>"<?php echo $vista_cal === '' ? ' aria-current="page"' : ''; ?>><i class="fa fa-table-cells-large me-1" aria-hidden="true"></i>Risorse</a></li>
            <li class="nav-item"><a class="nav-link fw-bold<?php echo $vista_cal !== '' ? ' active' : ''; ?>" style="<?php echo $vista_cal !== '' ? 'background:' . $col . ';color:' . $col_txt . ';' : ''; ?>" href="<?php echo $h($pagina_url . '?vista=settimana'); ?>"<?php echo $vista_cal !== '' ? ' aria-current="page"' : ''; ?>><i class="fa fa-calendar-days me-1" aria-hidden="true"></i>Calendario</a></li>
        </ul>
        <?php if ($vista_cal !== ''):
            $f_tipo = isset(TIPI_RISORSA[$_GET['tipo_ris'] ?? '']) ? $_GET['tipo_ris'] : '';
            $f_cap = max(0, (int)($_GET['capienza'] ?? 0));
            $ris_cal = array_values(array_filter($risorse, fn($r) => ($f_tipo === '' || $r['tipo'] === $f_tipo) && (!$f_cap || (int)$r['capienza'] >= $f_cap)));
            $url_cal = fn(array $c) => $pagina_url . '?' . http_build_query(array_filter(array_merge(['vista' => $vista_cal, 'data' => $_GET['data'] ?? '', 'tipo_ris' => $f_tipo, 'capienza' => $f_cap ?: ''], $c), fn($v) => $v !== '' && $v !== null));
            // Chi vede i nomi lo decide PermessiRisorsa (chi gestisce la risorsa); un'ora libera porta alla prenotazione di quella risorsa a quell'ora
            // (solo se chi guarda può prenotarla: la risposta si ricorda per risorsa); il menu porta alle altre aree «Calendari e risorse» visibili
            $perm_ris = \App\Core\App::per($conn)->get(\App\Risorse\PermessiRisorsa::class);
            $puo_ris = [];
            $url_slot = function (array $r, string $inizio) use ($conn, $utente, $pagina_url, &$puo_ris): ?string {
                if (($r['modalita'] ?? 'orario') === 'richiesta') return null;   // un laboratorio a campioni non si prenota a ore: si invia una richiesta
                $puo_ris[(int)$r['id']] ??= $utente && (int)$r['attiva'] && puo_prenotare_risorsa($conn, $r, $utente);
                return $puo_ris[(int)$r['id']] ? $pagina_url . '?' . http_build_query(['risorsa' => (int)$r['id'], 'dal' => substr($inizio, 0, 10), 'slot' => $inizio]) : null;
            };
            $aree_menu = [];
            foreach ($repo_ris->areeCalendarioVisibili() as $a_m) {
                $aree_menu[] = ['titolo' => $a_m['titolo'], 'corrente' => (int)$a_m['id'] === (int)$p_id,
                    'url' => $a_m['slug'] . '.php?' . http_build_query(array_filter(['vista' => $vista_cal, 'data' => $_GET['data'] ?? ''], fn($v) => $v !== ''))];
            }
            echo css_calendario_risorse();
            echo '<div class="card shadow-sm border-0 p-3 ui-r-12">';
            echo html_calendario_risorse($conn, $ris_cal, ['vista' => $vista_cal, 'data' => $_GET['data'] ?? date('Y-m-d'), 'uid' => (int)($utente['id'] ?? 0), 'vede_nomi' => $perm_ris->vedeNomi($utente),
                'url' => $url_cal, 'url_risorsa' => fn(int $id, string $g) => $pagina_url . '?risorsa=' . $id . '&dal=' . $g, 'url_slot' => $url_slot, 'aree' => $aree_menu,
                'filtri' => ['tipo' => $f_tipo, 'capienza' => $f_cap]]);
            echo '<p class="small text-secondary mt-2 mb-0"><i class="fa fa-hand-pointer me-1" aria-hidden="true"></i>Clicca una risorsa (o un orario libero) per prenotarla.</p></div>';
        else: ?>
        <div class="row g-3">
        <?php foreach ($risorse as $r): $a_richiesta = ($r['modalita'] ?? 'orario') === 'richiesta'; $a_periodo = ($r['modalita'] ?? 'orario') === 'periodo'; $orari = $a_richiesta ? [] : orari_risorsa($conn, (int)$r['id']); ?>
            <div class="col-md-6 col-lg-4">
                <div class="card shadow-sm border-0 ris-card">
                    <div class="card-body d-flex flex-column">
                        <h2 class="h5 fw-bold mb-1"><i class="fa <?php echo TIPI_RISORSA[$r['tipo']][1] ?? 'fa-cube'; ?> me-1" style="color: <?php echo $col; ?>;" aria-hidden="true"></i><?php echo $h($r['nome']); ?></h2>
                        <div class="small text-secondary mb-2"><?php echo $h(implode(' · ', array_filter([TIPI_RISORSA[$r['tipo']][0] ?? '', $r['luogo'], $r['capienza'] ? $r['capienza'] . ' posti' : '']))); ?></div>
                        <?php if (trim((string)$r['descrizione']) !== ''): ?><p class="small mb-2"><?php echo nl2br($h($r['descrizione'])); ?></p><?php endif; ?>
                        <div class="small text-secondary mb-3">
                            <?php foreach ($orari as $g => $fasce): ?><div><strong><?php echo GIORNI_SETTIMANA[$g]; ?></strong> <?php echo $h(implode(', ', array_map(fn($x) => substr($x[0], 0, 5) . '–' . substr($x[1], 0, 5), $fasce))); ?></div><?php endforeach; ?>
                            <?php if ($a_richiesta): ?><div>A richiesta: il laboratorio lavora i campioni in ordine di arrivo · <?php echo $h(ACCESSI_RISORSA[$r['accesso']] ?? ''); ?></div>
                            <?php elseif ($a_periodo): ?><div class="mt-1">Si prenota dal giorno e ora di inizio al giorno e ora di fine, anche su più giorni<?php echo (int)$r['approvazione'] ? ' · su approvazione' : ''; ?> · <?php echo $h(ACCESSI_RISORSA[$r['accesso']] ?? ''); ?></div>
                            <?php else: ?><div class="mt-1">Slot da <?php echo (int)$r['durata_slot']; ?> minuti<?php echo (int)$r['approvazione'] ? ' · su approvazione' : ''; ?> · <?php echo $h(ACCESSI_RISORSA[$r['accesso']] ?? ''); ?></div><?php endif; ?>
                        </div>
                        <?php if ($a_richiesta): ?>
                        <a href="<?php echo $h($pagina_url . '?risorsa=' . (int)$r['id']); ?>" class="btn fw-bold mt-auto" style="background: <?php echo $col; ?>; color: <?php echo $col_txt; ?>;"><i class="fa fa-paper-plane me-1" aria-hidden="true"></i>Invia una richiesta</a>
                        <?php elseif ($a_periodo): ?>
                        <a href="<?php echo $h($pagina_url . '?risorsa=' . (int)$r['id']); ?>" class="btn fw-bold mt-auto" style="background: <?php echo $col; ?>; color: <?php echo $col_txt; ?>;"><i class="fa fa-route me-1" aria-hidden="true"></i>Prenota dal… al…</a>
                        <?php else: ?>
                        <a href="<?php echo $h($pagina_url . '?risorsa=' . (int)$r['id']); ?>" class="btn fw-bold mt-auto" style="background: <?php echo $col; ?>; color: <?php echo $col_txt; ?>;"><i class="fa fa-calendar-days me-1" aria-hidden="true"></i>Vedi disponibilità</a>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
        </div>
        <?php endif; // schede o calendario ?>
    <?php elseif (($sel['modalita'] ?? 'orario') === 'richiesta'): ?>
        <nav aria-label="Percorso" class="small mb-2"><a href="<?php echo $h($pagina_url); ?>" class="text-decoration-none"><i class="fa fa-arrow-left me-1" aria-hidden="true"></i>Tutte le risorse</a></nav>
        <div class="mb-3">
            <h2 class="h4 fw-bold mb-0"><?php echo $h($sel['nome']); ?></h2>
            <div class="small text-secondary"><?php echo $h(implode(' · ', array_filter([TIPI_RISORSA[$sel['tipo']][0] ?? '', $sel['luogo'], $sel['referente'] ? 'Referente: ' . $sel['referente'] : '']))); ?></div>
        </div>
        <?php if (trim((string)$sel['descrizione']) !== ''): ?><p class="small"><?php echo nl2br($h($sel['descrizione'])); ?></p><?php endif; ?>
        <div class="card shadow-sm border-0 p-3 mb-4 ui-r-12">
            <h3 class="h6 fw-bold mb-2"><i class="fa fa-flask me-1" style="color: <?php echo $col; ?>;" aria-hidden="true"></i>Questo laboratorio lavora su richiesta</h3>
            <p class="small mb-2">Il laboratorio lavora i campioni in ordine di arrivo: dopo l'invio ti dirà quando pensa di consegnare. Non c'è un orario da scegliere.</p>
            <?php if (!$utente): ?>
                <div><a href="<?php echo $h($url_login); ?>" class="btn fw-bold" style="background: <?php echo $col; ?>; color: <?php echo $col_txt; ?>;"><i class="fa fa-key me-1" aria-hidden="true"></i>Accedi per inviare una richiesta</a></div>
            <?php elseif (!$puo): ?>
                <div class="alert alert-warning mb-0">Questa risorsa è aperta solo a: <strong><?php echo $h(ACCESSI_RISORSA[$sel['accesso']] ?? ''); ?></strong>. Se pensi di averne diritto scrivi ai gestori dell'area.</div>
            <?php else: ?>
                <div><a href="richiesta_risorsa.php?risorsa=<?php echo (int)$sel['id']; ?>" class="btn fw-bold" style="background: <?php echo $col; ?>; color: <?php echo $col_txt; ?>;"><i class="fa fa-paper-plane me-1" aria-hidden="true"></i>Invia una richiesta</a></div>
            <?php endif; ?>
        </div>
    <?php elseif (($sel['modalita'] ?? 'orario') === 'periodo'):
        // Un mezzo si prenota «dal… al…» su più giorni: un modulo con inizio e fine (non gli slot di un giorno) e, accanto, quando il mezzo è già preso o indisponibile
        $svc_campi_p = \App\Core\App::per($conn)->get(\App\Risorse\ServizioCampiRisorsa::class);
        $campi_p = $svc_campi_p->campi($sel);
        // U1: i campi si aprono con le risposte dell'ultima prenotazione della stessa persona in quest'area (modificabili; mai file né dichiarazioni)
        $prec_p = $utente ? $svc_campi_p->valoriDaUltimePrenotazioni($campi_p, (int)$p_id, (int)$utente['id']) : [];
        $perm_p = \App\Core\App::per($conn)->get(\App\Risorse\PermessiRisorsa::class);
        $vede_p = $perm_p->vedeNomi($utente)($sel);
        $prese_p = array_slice($repo_ris->appuntamentiFuturi((int)$sel['id']), 0, 15);
        $chiuse_p = $repo_ris->chiusureFutureConArea((int)$sel['id'], (int)$p_id);
        $dt_locale = fn(string $v) => date('Y-m-d\TH:i', (int)strtotime($v));
        $passo_p = max(5, (int)$sel['durata_slot']);
        $passo_txt = $passo_p < 60 ? $passo_p . ' minuti' : ($passo_p % 60 === 0 ? ($passo_p / 60) . ($passo_p === 60 ? ' ora' : ' ore') : $passo_p . ' minuti');
    ?>
        <nav aria-label="Percorso" class="small mb-2"><a href="<?php echo $h($pagina_url); ?>" class="text-decoration-none"><i class="fa fa-arrow-left me-1" aria-hidden="true"></i>Tutte le risorse</a></nav>
        <div class="mb-3">
            <h2 class="h4 fw-bold mb-0"><?php echo $h($sel['nome']); ?></h2>
            <div class="small text-secondary"><?php echo $h(implode(' · ', array_filter([TIPI_RISORSA[$sel['tipo']][0] ?? '', $sel['luogo'], $sel['referente'] ? 'Referente: ' . $sel['referente'] : '']))); ?></div>
        </div>
        <?php if (trim((string)$sel['descrizione']) !== ''): ?><p class="small"><?php echo nl2br($h($sel['descrizione'])); ?></p><?php endif; ?>
        <div class="row g-3 mb-4">
            <div class="col-lg-5">
                <div class="card shadow-sm border-0 p-3 ui-r-12 h-100" id="mezzo-occupato">
                    <h3 class="h6 fw-bold mb-2"><i class="fa fa-calendar-xmark me-1" style="color: <?php echo $col; ?>;" aria-hidden="true"></i>Quando il mezzo è già preso</h3>
                    <?php if (!$prese_p && !$chiuse_p): ?>
                        <p class="small mb-0 text-secondary">Nessuna prenotazione né indisponibilità in programma: il mezzo è libero.</p>
                    <?php else: ?>
                    <ul class="list-unstyled small mb-0">
                        <?php foreach ($chiuse_p as $c_p): ?>
                        <li class="py-1 border-bottom"><span class="badge bg-danger me-1">Non disponibile</span><strong><?php echo $h(date('d/m/Y', strtotime($c_p['dal'])) . ($c_p['al'] !== $c_p['dal'] ? ' – ' . date('d/m/Y', strtotime($c_p['al'])) : '')); ?></strong><?php echo \App\Risorse\Chiusure::giornoIntero($c_p) ? '' : ' · ' . $h(\App\Risorse\Chiusure::testoOre($c_p)); ?> · <?php echo $h(\App\Risorse\Chiusure::motivo($c_p)); ?></li>
                        <?php endforeach; ?>
                        <?php foreach ($prese_p as $pp): $mia_p = $utente && (int)$pp['utente_id'] === (int)$utente['id']; ?>
                        <li class="py-1 border-bottom"><span class="badge <?php echo $pp['stato'] === 'da_approvare' ? 'bg-warning text-dark' : 'bg-secondary'; ?> me-1"><?php echo $pp['stato'] === 'da_approvare' ? 'Da approvare' : 'Prenotato'; ?></span>
                            <strong>dal <?php echo $h(date('d/m H:i', strtotime($pp['inizio']))); ?> al <?php echo $h(date('d/m H:i', strtotime($pp['fine']))); ?></strong><?php echo $vede_p ? ' · ' . $h(trim($pp['nome'] . ' ' . $pp['cognome'])) : ($mia_p ? ' · la tua prenotazione' : ''); ?></li>
                        <?php endforeach; ?>
                    </ul>
                    <?php endif; ?>
                    <p class="small text-secondary mt-2 mb-0">Per vedere il mezzo sul calendario: <a href="<?php echo $h($pagina_url . '?vista=condensata'); ?>">calendario settimanale</a>. Un clic su un'ora libera porta qui con l'inizio già scelto.</p>
                </div>
            </div>
            <div class="col-lg-7">
        <?php if (!$utente): ?>
            <div class="card shadow-sm border-0 p-3 ui-r-12 h-100"><h3 class="h6 fw-bold mb-2">Prenota il mezzo</h3><div><a href="<?php echo $h($url_login); ?>" class="btn fw-bold" style="background: <?php echo $col; ?>; color: <?php echo $col_txt; ?>;"><i class="fa fa-key me-1" aria-hidden="true"></i>Accedi per prenotare</a></div></div>
        <?php elseif (!$puo): ?>
            <div class="alert alert-warning mb-0">Questa risorsa è prenotabile solo da: <strong><?php echo $h(ACCESSI_RISORSA[$sel['accesso']] ?? ''); ?></strong>. Se pensi di averne diritto scrivi ai gestori dell'area.</div>
        <?php else: ?>
            <form method="POST" id="formPrenPeriodo" class="card shadow-sm border-0 p-3 ui-r-12 h-100 ui-modulo">
                <?php csrf_field(); ?>
                <input type="hidden" name="risorsa_id" value="<?php echo (int)$sel['id']; ?>">
                <h3 class="h6 fw-bold mb-1"><i class="fa fa-route me-1" style="color: <?php echo $col; ?>;" aria-hidden="true"></i>Prenota dal… al…</h3>
                <p class="small text-secondary mb-2">Scegli quando prendi il mezzo e quando lo riporti, anche in giorni diversi. Gli orari si scelgono a passi di <?php echo $h($passo_txt); ?>; si prenota fino a <?php echo (int)$sel['max_giorni']; ?> giorni da oggi<?php echo (int)$sel['anticipo_ore'] > 0 ? ' e con almeno ' . (int)$sel['anticipo_ore'] . ((int)$sel['anticipo_ore'] === 1 ? ' ora' : ' ore') . ' di anticipo' : ''; ?>. Per questo mezzo non c'è la ripetizione né la lista d'attesa.</p>
                <div class="row g-2">
                    <div class="col-md-6"><label class="form-label small fw-bold" for="mzIni">Dal giorno e dall'ora *</label><input type="datetime-local" class="form-control form-control-sm" id="mzIni" name="inizio" step="<?php echo $passo_p * 60; ?>" required value="<?php echo $h($slot_pre !== '' ? $dt_locale($slot_pre) : ''); ?>"></div>
                    <div class="col-md-6"><label class="form-label small fw-bold" for="mzFine">Al giorno e all'ora *</label><input type="datetime-local" class="form-control form-control-sm" id="mzFine" name="fine" step="<?php echo $passo_p * 60; ?>" required></div>
                    <div class="col-12"><label class="form-label small fw-bold" for="mzMotivo">Motivo<?php echo (int)$sel['chiede_motivo'] ? ' *' : ''; ?></label>
                        <input type="text" class="form-control form-control-sm" name="motivo" id="mzMotivo" maxlength="500" placeholder="es. Missione di rilevamento a …"<?php echo (int)$sel['chiede_motivo'] ? ' required' : ''; ?>></div>
                    <?php if ((int)$sel['diario_attivo']): ?>
                    <div class="col-12">
                        <div class="small fw-bold mb-1"><i class="fa fa-user-group me-1" aria-hidden="true"></i>Altri conducenti <span class="fw-normal text-secondary">(facoltativo: potranno ritirare il mezzo e compilare il diario di bordo)</span></div>
                        <datalist id="dlConducenti"><?php foreach (\App\Core\App::per($conn)->get(\App\Risorse\ServizioDiarioBordo::class)->nominativi() as $nom_c): ?><option value="<?php echo $h($nom_c); ?>"><?php endforeach; ?></datalist>
                        <div id="mzConducenti" class="d-flex flex-column gap-1 mb-1"></div>
                        <button type="button" class="btn btn-sm btn-outline-secondary" id="mzAggConducente"><i class="fa fa-plus me-1" aria-hidden="true"></i>Aggiungi un conducente</button>
                    </div>
                    <?php endif; ?>
                    <?php if ($campi_p): ?>
                    <div class="col-12"><?php if ($prec_p): ?><p class="small text-secondary mb-2" id="mzPrecompilati"><i class="fa fa-clock-rotate-left me-1" aria-hidden="true"></i>Alcune risposte vengono dalla tua ultima prenotazione: controllale e cambiale se serve.</p><?php endif; ?>
                        <div class="row g-2"><?php echo html_datalist_didattica($conn, $campi_p); foreach ($campi_p as $c_p) echo html_campo_pratica($c_p, $prec_p[$c_p['nome']] ?? '', $conn, true); ?></div></div>
                    <?php endif; ?>
                </div>
                <div class="mt-3"><button type="submit" name="prenota_risorsa" value="1" class="btn fw-bold" style="background: <?php echo $col; ?>; color: <?php echo $col_txt; ?>;"><i class="fa fa-check me-1" aria-hidden="true"></i><?php echo (int)$sel['approvazione'] ? 'Invia la richiesta' : 'Conferma la prenotazione'; ?></button></div>
                <?php if ((int)$sel['approvazione']): ?><div class="small text-secondary mt-2">Questo mezzo richiede l'approvazione dei gestori: il periodo resta riservato finché non rispondono.</div><?php endif; ?>
            </form>
            <script nonce="<?php echo csp_nonce(); ?>">
            (function () {
                var ini = document.getElementById('mzIni'), fine = document.getElementById('mzFine');
                // la fine non può precedere l'inizio; se l'inizio cambia e la fine è vuota si parte dallo stesso giorno
                ini.addEventListener('change', function () { fine.min = ini.value; if (!fine.value && ini.value) fine.value = ini.value.substr(0, 11) + '18:00' > ini.value ? ini.value.substr(0, 11) + '18:00' : ini.value; });
                if (ini.value) fine.min = ini.value;
                var btn = document.getElementById('mzAggConducente');
                if (btn) btn.addEventListener('click', function () {
                    var d = document.createElement('div'); d.className = 'd-flex gap-1';
                    d.innerHTML = '<input type="text" class="form-control form-control-sm" name="conducenti[]" list="dlConducenti" maxlength="150" placeholder="Cognome e nome (dall\'elenco del personale)" aria-label="Altro conducente" autocomplete="off"><button type="button" class="btn btn-sm btn-outline-danger" aria-label="Togli il conducente"><i class="fa fa-times" aria-hidden="true"></i></button>';
                    d.querySelector('button').addEventListener('click', function () { d.remove(); });
                    document.getElementById('mzConducenti').appendChild(d); d.querySelector('input').focus();
                });
            })();
            </script>
        <?php endif; ?>
            </div>
        </div>
    <?php else:
        $giorni = [];
        for ($i = 0; $i < 7; $i++) {
            $d = date('Y-m-d', strtotime("+$i days", $dal));
            if (empty(orari_risorsa($conn, (int)$sel['id'])[(int)date('N', strtotime($d))])) continue;
            $giorni[$d] = slot_risorsa($conn, $sel, $d);
        }
        $prec = strtotime('-7 days', $dal); $succ = strtotime('+7 days', $dal);
        $contatori_f = \App\Core\App::per($conn)->get(\App\Risorse\ServizioContatoriRisorse::class)->riepilogo((int)$sel['id'], array_keys($giorni));
        $svc_campi_f = \App\Core\App::per($conn)->get(\App\Risorse\ServizioCampiRisorsa::class);
        $campi_f = $svc_campi_f->campi($sel);
        // U1: i campi si aprono con le risposte dell'ultima prenotazione della stessa persona in quest'area (modificabili; mai file né dichiarazioni)
        $prec_f = $utente ? $svc_campi_f->valoriDaUltimePrenotazioni($campi_f, (int)$p_id, (int)$utente['id']) : [];
        $e_lab = ($sel['tipo'] ?? '') === 'laboratorio';
        $svc_servizi = \App\Core\App::per($conn)->get(\App\Risorse\ServizioServiziRisorsa::class);
        $servizi_f = \App\Http\Vista::rendi('pubblico/_servizi_scelta', ['righe' => $svc_servizi->righeModulo($sel), 'mostraCampioni' => \App\Risorse\ServizioServiziRisorsa::chiedeCampioni($sel) ? 1 : 0, 'valCampioni' => '']);
    ?>
        <nav aria-label="Percorso" class="small mb-2"><a href="<?php echo $h($pagina_url); ?>" class="text-decoration-none"><i class="fa fa-arrow-left me-1" aria-hidden="true"></i>Tutte le risorse</a></nav>
        <div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-3">
            <div>
                <h2 class="h4 fw-bold mb-0"><?php echo $h($sel['nome']); ?></h2>
                <div class="small text-secondary"><?php echo $h(implode(' · ', array_filter([TIPI_RISORSA[$sel['tipo']][0] ?? '', $sel['luogo'], $sel['capienza'] ? $sel['capienza'] . ' posti' : '', $sel['referente'] ? 'Referente: ' . $sel['referente'] : '']))); ?></div>
            </div>
            <div class="btn-group" role="group" aria-label="Settimana">
                <a class="btn btn-sm btn-outline-secondary<?php echo $prec < $lun_oggi ? ' disabled' : ''; ?>" href="<?php echo $h($pagina_url . '?risorsa=' . (int)$sel['id'] . '&dal=' . date('Y-m-d', $prec)); ?>"<?php echo $prec < $lun_oggi ? ' aria-disabled="true" tabindex="-1"' : ''; ?>><i class="fa fa-chevron-left" aria-hidden="true"></i><span class="visually-hidden">Settimana precedente</span></a>
                <span class="btn btn-sm btn-light fw-bold" aria-live="polite"><?php echo date('d/m', $dal) . ' – ' . date('d/m/Y', strtotime('+6 days', $dal)); ?></span>
                <a class="btn btn-sm btn-outline-secondary<?php echo $succ > $ultimo ? ' disabled' : ''; ?>" href="<?php echo $h($pagina_url . '?risorsa=' . (int)$sel['id'] . '&dal=' . date('Y-m-d', $succ)); ?>"<?php echo $succ > $ultimo ? ' aria-disabled="true" tabindex="-1"' : ''; ?>><i class="fa fa-chevron-right" aria-hidden="true"></i><span class="visually-hidden">Settimana successiva</span></a>
            </div>
        </div>
        <?php if (trim((string)$sel['descrizione']) !== ''): ?><p class="small"><?php echo nl2br($h($sel['descrizione'])); ?></p><?php endif; ?>
        <?php if ($puo && $giorni): ?>
        <div id="prPassi" class="mb-3"><?php echo ui_passi([['titolo' => 'Clicca un orario libero'], ['titolo' => 'Compila'], ['titolo' => 'Invia']], 0, 'piccolo', 'Come si prenota'); ?></div>
        <?php endif; ?>
        <div class="legenda mb-2 text-secondary"><span><i style="background:#ecfdf5;border:1px solid #a7f3d0;"></i>Libero</span><span><i class="ui-bg-neutro-sfondo"></i>Occupato o non prenotabile</span><span><i class="ui-bg-pericolo-sfondo-lieve"></i>Chiuso</span></div>

        <?php if (!$giorni): ?>
            <div class="alert alert-info">Nessun orario di apertura in questa settimana.</div>
        <?php else: ?>
        <?php $in_coda_giorno = []; if ($sel) foreach (array_keys($giorni) as $gd) $in_coda_giorno[$gd] = $svc_attesa->incoda((int)$sel['id'], $gd); ?>
        <div class="giorno-nav d-md-none" id="giornoNav" hidden data-prec="<?php echo $prec < $lun_oggi ? '' : $h($pagina_url . '?risorsa=' . (int)$sel['id'] . '&dal=' . date('Y-m-d', $prec)); ?>" data-succ="<?php echo $succ > $ultimo ? '' : $h($pagina_url . '?risorsa=' . (int)$sel['id'] . '&dal=' . date('Y-m-d', $succ)); ?>">
            <button type="button" class="btn btn-outline-secondary btn-sm" data-giorno-passo="-1"><i class="fa fa-chevron-left me-1" aria-hidden="true"></i>Giorno prima</button>
            <span class="giorno-nav-nome" aria-live="polite"></span>
            <button type="button" class="btn btn-outline-secondary btn-sm" data-giorno-passo="1">Giorno dopo<i class="fa fa-chevron-right ms-1" aria-hidden="true"></i></button>
        </div>
        <div class="sett mb-4" id="settimana">
            <?php foreach ($giorni as $d => $slot): $chiuso = $slot && $slot[0]['stato'] === 'chiuso' ? chiusura_risorsa($conn, $sel, $d) : null; ?>
            <div class="giorno<?php echo $d === date('Y-m-d') ? ' oggi' : ''; ?>">
                <h3><?php echo GIORNI_SETTIMANA[(int)date('N', strtotime($d))] . ' ' . date('d/m', strtotime($d)); ?></h3>
                <?php if ($chiuso !== null): ?>
                    <div class="slot slot-chiuso"><?php echo $h($chiuso); ?></div>
                <?php else: foreach ($slot as $k => $s): $t = date('H:i', strtotime($s['inizio'])) . '–' . date('H:i', strtotime($s['fine'])); ?>
                    <?php if ($s['stato'] === 'libero' && $puo): ?>
                        <button type="button" class="slot slot-libero" data-inizio="<?php echo $h($s['inizio']); ?>" data-fine="<?php echo $h($s['fine']); ?>" data-fascia="<?php echo $d . '_' . $s['fascia']; ?>" data-k="<?php echo $k; ?>" data-giorno="<?php echo $d; ?>" aria-label="Prenota <?php echo $h(GIORNI_SETTIMANA[(int)date('N', strtotime($d))] . ' ' . date('d/m', strtotime($d)) . ' ' . $t); ?>"><?php echo $t; ?></button>
                    <?php elseif ($s['stato'] === 'libero'): ?>
                        <span class="slot slot-libero ui-cursore-default"><?php echo $t; ?></span>
                    <?php elseif ($s['stato'] === 'occupato' && $puo): $in_coda = $in_coda_giorno[$d][$s['inizio']] ?? 0; ?>
                        <button type="button" class="slot slot-no slot-attesa" data-inizio="<?php echo $h($s['inizio']); ?>" title="Occupato: mettiti in lista d'attesa<?php echo $in_coda ? ' (' . $in_coda . ' in coda)' : ''; ?>" aria-label="Occupato alle <?php echo $h(date('H:i', strtotime($s['inizio']))); ?>: mettiti in lista d'attesa"><?php echo $t; ?><span class="d-block fw-normal ui-fs-80" style="text-decoration:none;"><i class="fa fa-hourglass-half me-1" aria-hidden="true"></i><?php echo $in_coda ? $in_coda . ' in coda' : "lista d'attesa"; ?></span></button>
                    <?php else: ?>
                        <span class="slot slot-no" title="<?php echo ['occupato' => 'Occupato', 'passato' => 'Non più prenotabile', 'lontano' => 'Non ancora prenotabile', 'chiuso' => 'Chiuso (indisponibile)'][$s['stato']] ?? ''; ?>"><span class="visually-hidden"><?php echo ['occupato' => 'Occupato', 'passato' => 'Non più prenotabile', 'lontano' => 'Non ancora prenotabile', 'chiuso' => 'Chiuso (indisponibile)'][$s['stato']] ?? ''; ?>: </span><?php echo $t; ?></span>
                    <?php endif; ?>
                <?php endforeach; endif; ?>
            </div>
            <?php endforeach; ?>
        </div>
        <script nonce="<?php echo csp_nonce(); ?>">
        // U1: sul telefono la settimana si guarda un giorno alla volta (stessi orari, solo la vista); al primo o all'ultimo giorno le frecce passano alla settimana vicina
        (function () {
            var sett = document.getElementById('settimana'), nav = document.getElementById('giornoNav'); if (!sett || !nav) return;
            var gg = Array.prototype.slice.call(sett.querySelectorAll('.giorno')); if (!gg.length) return;
            var prima = nav.querySelector('[data-giorno-passo="-1"]'), dopo = nav.querySelector('[data-giorno-passo="1"]'), nome = nav.querySelector('.giorno-nav-nome');
            var urlPrec = nav.getAttribute('data-prec'), urlSucc = nav.getAttribute('data-succ'), cur = 0;
            function mostra(i) {
                cur = i;
                gg.forEach(function (g, j) { g.classList.toggle('mostrato', j === i); });
                nome.textContent = gg[i].querySelector('h3').textContent;
                prima.disabled = i === 0 && !urlPrec; dopo.disabled = i === gg.length - 1 && !urlSucc;
            }
            prima.addEventListener('click', function () { if (cur > 0) mostra(cur - 1); else if (urlPrec) location.href = urlPrec + '#ultimo'; });
            dopo.addEventListener('click', function () { if (cur < gg.length - 1) mostra(cur + 1); else if (urlSucc) location.href = urlSucc; });
            // uno slot scelto (anche arrivando dal calendario dell'area, con lo slot già nell'indirizzo) mostra il suo giorno
            sett.addEventListener('click', function (e) { var g = e.target.closest('.giorno'), i = gg.indexOf(g); if (i >= 0 && i !== cur) mostra(i); });
            // si parte da oggi, dall'ultimo giorno (tornando indietro di una settimana) o dal primo
            var i0 = 0;
            gg.forEach(function (g, j) { if (g.classList.contains('oggi')) i0 = j; });
            if (location.hash === '#ultimo') i0 = gg.length - 1;
            mostra(i0);
            sett.classList.add('un-giorno'); nav.hidden = false;
        })();
        </script>
        <?php endif; ?>

        <?php if (!$utente): ?>
            <div class="alert alert-light border"><a href="<?php echo $h($url_login); ?>" class="fw-bold">Accedi</a> per prenotare uno slot libero.</div>
        <?php elseif (!$puo): ?>
            <div class="alert alert-warning">Questa risorsa è prenotabile solo da: <strong><?php echo $h(ACCESSI_RISORSA[$sel['accesso']] ?? ''); ?></strong>. Se pensi di averne diritto scrivi ai gestori dell'area.</div>
        <?php else: ?>
        <?php $con_allegati = \App\Risorse\ServizioRisorse::chiedeDescrizioneEAllegati($sel); ?>
        <form method="POST" id="formPrenRis" class="card shadow-sm border-0 p-3 mb-4 ui-r-12 ui-modulo" style="display:none;" aria-live="polite"<?php echo $con_allegati ? ' enctype="multipart/form-data"' : ''; ?>>
            <?php csrf_field(); ?>
            <input type="hidden" name="risorsa_id" value="<?php echo (int)$sel['id']; ?>">
            <input type="hidden" name="settimana" value="<?php echo date('Y-m-d', $dal); ?>">
            <input type="hidden" name="inizio" id="prInizio">
            <h2 class="h5 fw-bold mb-3" id="prTitolo">Prenotazione</h2>
            <div class="row g-3">
                <div class="col-md-4"><label class="form-label" for="prSlot">Durata</label>
                    <div class="form-text" id="prSlotAiuto">Da quando hai cliccato fino a quando ti serve.</div>
                    <select class="form-select" name="n_slot" id="prSlot" aria-describedby="prSlotAiuto"></select></div>
                <div class="col-md-8"><label class="form-label" for="prMotivo"><?php echo $e_lab ? 'Titolo' : 'Motivo'; ?><?php echo (int)$sel['chiede_motivo'] ? ' *' : ''; ?></label>
                    <div class="form-text" id="prMotivoAiuto"><?php echo $e_lab ? 'In breve, es. Analisi SEM per la tesi di …' : 'In breve, es. Esercitazione del corso di …, ricevimento per tesi'; ?></div>
                    <input type="text" class="form-control" name="motivo" id="prMotivo" maxlength="500" aria-describedby="prMotivoAiuto"<?php echo (int)$sel['chiede_motivo'] ? ' required' : ''; ?>></div>
                <?php foreach ($contatori_f as $ct): ?>
                <div class="col-md-6 pr-contatore" data-id="<?php echo (int)$ct['id']; ?>">
                    <label class="form-label" for="prQta<?php echo (int)$ct['id']; ?>"><?php echo $h($ct['nome'] . ($ct['unita'] !== '' ? ' (' . $ct['unita'] . ')' : '')); ?><?php echo $ct['obbligatorio'] ? ' *' : ''; ?></label>
                    <div class="form-text pr-resta" id="prQtaAiuto<?php echo (int)$ct['id']; ?>" aria-live="polite">Quanti ne usi.</div>
                    <input type="number" class="form-control" name="qta[<?php echo (int)$ct['id']; ?>]" id="prQta<?php echo (int)$ct['id']; ?>" min="0" step="1" inputmode="numeric" aria-describedby="prQtaAiuto<?php echo (int)$ct['id']; ?>"<?php echo $ct['obbligatorio'] ? ' required' : ''; ?>>
                </div>
                <?php endforeach; ?>
                <?php if (trim($servizi_f) !== ''): ?><div class="col-12"><?php echo $servizi_f; ?></div><?php endif; ?>
                <?php if ($con_allegati): ?>
                <div class="col-12"><label class="form-label" for="prDescrizione">Descrizione <span class="fw-normal text-secondary">(facoltativa)</span></label>
                    <div class="form-text" id="prDescrizioneAiuto">Che cosa farai, con quali campioni o materiali: lo legge chi gestisce il laboratorio.</div>
                    <textarea class="form-control" name="descrizione" id="prDescrizione" rows="3" maxlength="5000" aria-describedby="prDescrizioneAiuto"></textarea></div>
                <div class="col-12"><label class="form-label" for="prAllegati">File allegati <span class="fw-normal text-secondary">(facoltativi)</span></label>
                    <div class="form-text" id="prAllegatiAiuto">Fino a <?php echo (int)\App\Risorse\AllegatiRichieste::MAX_ALLA_CREAZIONE; ?> file (<?php echo $h(\App\Risorse\AllegatiRichieste::estensioni()); ?>), al massimo <?php echo $h(\App\Pubblicazioni\LimitiCaricamento::dalServer(\App\Risorse\AllegatiRichieste::MAX_ALLA_CREAZIONE)->fileMaxInParole()); ?> l'uno. Altri li potrai mandare dopo, dai messaggi della prenotazione.</div>
                    <input type="file" class="form-control" name="allegati[]" id="prAllegati" multiple accept="<?php echo $h(\App\Risorse\AllegatiRichieste::accept()); ?>" aria-describedby="prAllegatiAiuto"></div>
                <?php endif; ?>
                <?php if ((int)$sel['diario_attivo']): ?>
                <div class="col-12">
                    <div class="form-label"><i class="fa fa-user-group me-1" aria-hidden="true"></i>Altri conducenti <span class="fw-normal text-secondary">(facoltativo)</span></div>
                    <div class="form-text">Potranno compilare il diario di bordo.</div>
                    <datalist id="dlConducenti"><?php foreach (\App\Core\App::per($conn)->get(\App\Risorse\ServizioDiarioBordo::class)->nominativi() as $nom_c): ?><option value="<?php echo $h($nom_c); ?>"><?php endforeach; ?></datalist>
                    <div id="prConducenti" class="d-flex flex-column gap-1 mb-1"></div>
                    <button type="button" class="btn btn-sm btn-outline-secondary" id="prAggConducente"><i class="fa fa-plus me-1" aria-hidden="true"></i>Aggiungi un conducente</button>
                </div>
                <?php endif; ?>
                <?php if ($campi_f): ?>
                <div class="col-12"><?php if ($prec_f): ?><p class="small text-secondary mb-2" id="prPrecompilati"><i class="fa fa-clock-rotate-left me-1" aria-hidden="true"></i>Alcune risposte vengono dalla tua ultima prenotazione: controllale e cambiale se serve.</p><?php endif; ?>
                    <div class="row g-2"><?php echo html_datalist_didattica($conn, $campi_f); foreach ($campi_f as $c_f) echo html_campo_pratica($c_f, $prec_f[$c_f['nome']] ?? '', $conn, true); ?></div></div>
                <?php endif; ?>
                <?php if ((int)$sel['ripetizione']): ?>
                <div class="col-12">
                    <div class="form-label">Ripetizione <span class="fw-normal text-secondary">(facoltativa)</span></div>
                    <div class="form-text">Le date non disponibili vengono saltate e te le indichiamo.</div>
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <div class="form-check m-0"><input class="form-check-input" type="checkbox" name="ripeti" value="1" id="prRip"><label class="form-check-label" for="prRip">Ripeti</label></div>
                        <select class="form-select w-auto" name="frequenza" aria-label="Frequenza della ripetizione"><?php foreach (\App\Risorse\Costanti::FREQUENZE as $fk => $fn): ?><option value="<?php echo $h($fk); ?>"><?php echo $h($fn); ?></option><?php endforeach; ?></select>
                        <span>fino al</span>
                        <input type="date" class="form-control ui-maxw-170" name="ripeti_fino" id="prRipFino" min="<?php echo date('Y-m-d', strtotime('+7 days', $dal)); ?>" max="<?php echo date('Y-m-d', $ultimo); ?>" aria-label="Ripeti fino al">
                    </div>
                </div>
                <?php endif; ?>
            </div>
            <div class="d-flex gap-2 mt-3">
                <button type="submit" name="prenota_risorsa" value="1" class="btn fw-bold" style="background: <?php echo $col; ?>; color: <?php echo $col_txt; ?>;"><i class="fa fa-check me-1" aria-hidden="true"></i><?php echo (int)$sel['approvazione'] ? 'Invia la richiesta' : 'Conferma la prenotazione'; ?></button>
                <button type="button" class="btn btn-outline-secondary" id="prAnnulla">Annulla</button>
            </div>
            <?php if ((int)$sel['approvazione']): ?><div class="small text-secondary mt-2">Questa risorsa richiede l'approvazione dei gestori: lo slot resta riservato finché non rispondono.</div><?php endif; ?>
        </form>
        <form method="POST" id="formAttesa" class="d-none"><?php csrf_field(); ?>
            <input type="hidden" name="risorsa_id" value="<?php echo (int)$sel['id']; ?>"><input type="hidden" name="settimana" value="<?php echo date('Y-m-d', $dal); ?>">
            <input type="hidden" name="inizio" id="attInizio"><input type="hidden" name="n_slot" value="1"><input type="hidden" name="attesa_risorsa" value="1">
        </form>
        <script nonce="<?php echo csp_nonce(); ?>">
        document.querySelectorAll('#settimana .slot-attesa').forEach(function (b) {
            b.addEventListener('click', function () {
                pnConferma("Mettersi in lista d'attesa per questo orario? Se la prenotazione viene annullata ricevi un'email e hai 24 ore per prenotare lo slot.", function () {
                    document.getElementById('attInizio').value = b.dataset.inizio; document.getElementById('formAttesa').submit();
                });
            });
        });
        </script>
        <?php if ($mie_attese): ?>
        <div class="card shadow-sm border-0 p-3 mb-4 ui-r-12 ui-bsx-5-ambra">
            <h2 class="h6 fw-bold mb-2"><i class="fa fa-hourglass-half me-1 ui-c-ambra" aria-hidden="true"></i>Le tue liste d'attesa per questa risorsa</h2>
            <?php foreach ($mie_attese as $at): ?>
                <form method="POST" class="d-flex flex-wrap align-items-center gap-2 border-top py-2 small"><?php csrf_field(); ?>
                    <input type="hidden" name="risorsa_id" value="<?php echo (int)$sel['id']; ?>"><input type="hidden" name="settimana" value="<?php echo date('Y-m-d', $dal); ?>">
                    <span class="fw-semibold"><?php echo $h(date('d/m/Y H:i', strtotime($at['inizio']))); ?>–<?php echo $h(date('H:i', strtotime($at['fine']))); ?></span>
                    <span class="text-secondary"><?php echo $at['stato'] === 'avvisata' ? 'avvisato: hai tempo per prenotare lo slot' : 'in coda, posizione ' . (int)$at['posizione']; ?></span>
                    <button type="submit" name="annulla_attesa" value="<?php echo (int)$at['id']; ?>" class="btn btn-sm btn-outline-danger ms-auto">Togli dalla lista</button>
                </form>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
        <script nonce="<?php echo csp_nonce(); ?>">
        (function () {
            var form = document.getElementById('formPrenRis'), max = <?php echo (int)$sel['max_slot']; ?>, durata = <?php echo (int)$sel['durata_slot']; ?>;
            var selSlot = document.getElementById('prSlot'), titolo = document.getElementById('prTitolo'), inizio = document.getElementById('prInizio');
            var giorni = <?php echo json_encode(array_map(fn($d) => GIORNI_SETTIMANA[(int)date('N', strtotime($d))] . ' ' . date('d/m/Y', strtotime($d)), array_combine(array_keys($giorni), array_keys($giorni)))); ?>;
            var contatori = <?php echo json_encode($contatori_f, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;
            var inviaBtn = form.querySelector('button[name=prenota_risorsa]');
            var btnCond = document.getElementById('prAggConducente');
            if (btnCond) btnCond.addEventListener('click', function () {
                var d = document.createElement('div'); d.className = 'd-flex gap-1';
                d.innerHTML = '<input type="text" class="form-control form-control-sm" name="conducenti[]" list="dlConducenti" maxlength="150" placeholder="Cognome e nome (dall\'elenco del personale)" aria-label="Altro conducente" autocomplete="off"><button type="button" class="btn btn-sm btn-outline-danger" aria-label="Togli il conducente"><i class="fa fa-times" aria-hidden="true"></i></button>';
                d.querySelector('button').addEventListener('click', function () { d.remove(); });
                document.getElementById('prConducenti').appendChild(d); d.querySelector('input').focus();
            });
            // Quanti ne restano nel giorno scelto: limite del campo e avviso; senza abbastanza non si può inviare
            function aggiornaContatori(giorno) {
                var bloccato = false;
                contatori.forEach(function (c) {
                    var box = form.querySelector('.pr-contatore[data-id="' + c.id + '"]'), inp = box.querySelector('input'), msg = box.querySelector('.pr-resta');
                    var resta = c.resta[giorno]; if (resta === undefined) resta = 0;
                    var tetto = c.massimo !== null ? Math.min(c.massimo, resta) : resta;
                    inp.max = tetto; inp.min = c.obbligatorio ? c.minimo : 0; if (inp.value && +inp.value > tetto) inp.value = tetto;
                    var quando = c.modalita === 'periodo' ? (c.periodo === 'giorno' ? ' in questo giorno' : (c.periodo === 'settimana' ? ' in questa settimana' : ' in questo mese')) : ' in totale';
                    if (resta < c.minimo && c.obbligatorio) { msg.textContent = 'Esaurito' + quando + ': non si può prenotare.'; msg.className = 'form-text pr-resta text-danger fw-bold'; bloccato = true; }
                    else { msg.textContent = 'Ne restano ' + resta + quando + (c.massimo !== null ? ' (al massimo ' + c.massimo + ' per prenotazione)' : '') + '.'; msg.className = 'form-text pr-resta' + (resta <= c.minimo * 2 ? ' text-warning fw-bold' : ''); }
                });
                if (inviaBtn) inviaBtn.disabled = bloccato;
            }
            function hhmm(s) { return s.substr(11, 5); }
            // I tre passi in cima (U1): 1 Clicca un orario libero · 2 Compila · 3 Invia (stesso disegno di ui_passi)
            var passi = document.querySelectorAll('#prPassi .ui-passo');
            function passo(k) {
                passi.forEach(function (li, i) {
                    var stato = i < k ? 'fatto' : (i === k ? 'corrente' : 'da_fare');
                    li.setAttribute('data-stato', stato);
                    if (i === k) li.setAttribute('aria-current', 'step'); else li.removeAttribute('aria-current');
                    var segno = li.querySelector('.ui-passo-segno'), parola = li.querySelector('.ui-passo-titolo + .visually-hidden');
                    if (segno) segno.innerHTML = stato === 'fatto' ? '<i class="fa fa-check"></i>' : String(i + 1);
                    if (parola) parola.textContent = ' (' + (stato === 'fatto' ? 'fatto' : (stato === 'corrente' ? 'passo attuale' : 'da fare')) + ')';
                });
            }
            form.addEventListener('submit', function () { passo(2); });
            document.querySelectorAll('#settimana .slot-libero[data-inizio]').forEach(function (b) {
                b.addEventListener('click', function () {
                    document.querySelectorAll('#settimana .scelto').forEach(function (x) { x.classList.remove('scelto'); });
                    b.classList.add('scelto');
                    // Slot liberi consecutivi nella stessa fascia (fino al massimo consentito)
                    var seguenti = [b], k = +b.dataset.k, giorno = b.closest('.giorno');
                    while (seguenti.length < max) {
                        var n = giorno.querySelector('.slot-libero[data-k="' + (k + seguenti.length) + '"]');
                        if (!n || n.dataset.fascia !== b.dataset.fascia) break;
                        seguenti.push(n);
                    }
                    selSlot.innerHTML = '';
                    seguenti.forEach(function (s, i) {
                        var o = document.createElement('option'); o.value = i + 1;
                        var min = (i + 1) * durata;
                        o.textContent = hhmm(b.dataset.inizio) + '–' + hhmm(s.dataset.fine) + ' (' + (min < 60 ? min + ' min' : (min / 60) + (min === 60 ? ' ora' : ' ore')) + ')';
                        selSlot.appendChild(o);
                    });
                    inizio.value = b.dataset.inizio;
                    aggiornaContatori(b.dataset.giorno);
                    titolo.textContent = 'Prenota: ' + (giorni[b.dataset.giorno] || '') + ', dalle ' + hhmm(b.dataset.inizio);
                    form.style.display = '';
                    passo(1);
                    // la pagina scorre sul modulo e il primo campo da compilare è già selezionato (la durata solo se c'è da scegliere)
                    form.scrollIntoView({ behavior: 'smooth', block: 'start' });
                    (selSlot.options.length > 1 ? selSlot : document.getElementById('prMotivo')).focus({ preventScroll: true });
                });
            });
            // Arrivati dal clic su un'ora libera del calendario: lo slot è già scelto e il modulo aperto
            var pre = <?php echo json_encode($slot_pre); ?>;
            if (pre) { var scelto = document.querySelector('#settimana .slot-libero[data-inizio="' + pre + '"]'); if (scelto) scelto.click(); }
            document.getElementById('prAnnulla').addEventListener('click', function () {
                form.style.display = 'none';
                passo(0);
                var s = document.querySelector('#settimana .scelto'); if (s) { s.classList.remove('scelto'); s.focus(); }
            });
            var rip = document.getElementById('prRip'), fino = document.getElementById('prRipFino');
            if (rip) rip.addEventListener('change', function () { fino.required = rip.checked; if (rip.checked && !fino.value) fino.focus(); });
            if (fino) fino.addEventListener('input', function () { if (fino.value) rip.checked = true; });
        })();
        </script>
        <?php endif; ?>
    <?php endif; ?>
</div>
<style>
/* Colori, bordi e cursore usati solo in questa pagina */
.ui-bg-pericolo-sfondo-lieve { background-color: var(--dibest-pericolo-sfondo-lieve) !important; }
.ui-bsx-5-ambra { border-left: 5px solid var(--dibest-ambra) !important; }
.ui-cursore-default { cursor: default; }
</style>
<?php require_once 'footer.php';
