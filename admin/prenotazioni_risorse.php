<?php
// admin/prenotazioni_risorse.php - Calendari e risorse: agenda e prenotazioni dell'area (è anche la dashboard
// delle aree di tipo "calendario"). Approvazione, rifiuto e annullamento con email a chi ha prenotato; esportazione CSV.
// Se l'area ha un laboratorio a campioni (risorsa «su richiesta») c'è anche la scheda «Richieste ai laboratori»: elenco con filtri ed esportazione in Excel, PDF e CSV
// (App\Risorse\ElencoRichieste; la scheda di ogni richiesta è richiesta_risorsa.php).
if (isset($_GET['csv'])) ob_start(); // il CSV scarta la pagina prodotta dall'intestazione
require_once 'admin_header.php';

if (!$is_area_manager || tipo_area($page_cfg) !== 'calendario') {
    echo "<div class='alert alert-warning fw-bold shadow-sm m-4'><i class='fa fa-ban me-2'></i>" . (tipo_area($page_cfg) !== 'calendario' ? "Quest'area non è di tipo Calendari e risorse." : "Non gestisci quest'area.") . "</div>";
    require_once 'admin_footer.php'; exit;
}
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$pid = (int)$filtro_p;
$repo_ris = \App\Core\App::per($conn)->get(\App\Risorse\RisorsaRepository::class);
$filtri = [
    'risorsa' => (int)($_GET['risorsa'] ?? 0),
    'stato'   => in_array($_GET['stato'] ?? '', ['confermata', 'da_approvare', 'annullata', 'rifiutata', 'attive'], true) ? $_GET['stato'] : 'attive',
    'periodo' => in_array($_GET['periodo'] ?? '', ['future', 'passate', 'tutte'], true) ? $_GET['periodo'] : 'future',
    'q'       => mb_substr(trim((string)($_GET['q'] ?? '')), 0, 80),
];
$qs = fn(array $cambia = []) => 'prenotazioni_risorse.php?' . http_build_query(array_merge(['p_id' => $pid, 'modo' => 'elenco'], array_filter($filtri, fn($v) => $v !== '' && $v !== 0), $cambia));

// ── Azioni: approva / rifiuta / annulla (anche tutta la serie settimanale) ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['azione_pren'])) {
    csrf_verify($_POST['csrf_token'] ?? '');
    $nuovo = ['approva' => 'confermata', 'rifiuta' => 'rifiutata', 'annulla' => 'annullata'][$_POST['azione_pren']] ?? null;
    $id = (int)($_POST['pren_id'] ?? 0);
    $p = $nuovo ? prenotazione_risorsa($conn, $id) : null;
    $fatte = 0;
    if ($p && (int)$p['pagina_id'] === $pid) {
        $nota = mb_substr(trim((string)($_POST['nota'] ?? '')), 0, 500);
        $ids = [$id];
        if (!empty($_POST['tutta_serie']) && $p['serie']) {
            $ids = $repo_ris->idPrenotazioniDellaSerie((string)$p['serie'], (int)$p['risorsa_id']);
        }
        foreach ($ids as $i) {
            if ($nota !== '') $repo_ris->impostaNota((int)$i, $nota);
            if (cambia_stato_prenotazione_risorsa($conn, (int)$i, $nuovo, true)) $fatte++;
        }
        registra_log_audit($conn, "Prenotazione risorsa: " . $_POST['azione_pren'], ["Risorsa" => $p['risorsa_nome'], "Codice" => $p['codice'], "Quante" => $fatte]);
    }
    flash_set($fatte ? ($fatte === 1 ? "Prenotazione aggiornata: abbiamo avvisato chi l'ha fatta." : "$fatte prenotazioni aggiornate: abbiamo avvisato chi le ha fatte.") : "Nessuna prenotazione aggiornata (forse era già stata gestita).", $fatte ? 'success' : 'warning');
    vai_a($qs());
}

// ── Elenco filtrato ──
$righe = $repo_ris->elenco($pid, $filtri);
// Quantità dei contatori e risposte ai campi personalizzati di ogni prenotazione
$usi_pren = \App\Core\App::per($conn)->get(\App\Risorse\ServizioContatoriRisorse::class)->usiDi(array_map('intval', array_column($righe, 'id')));
$dettagli_pren = function (array $p) use ($usi_pren): array {
    $out = [];
    if (!empty($usi_pren[(int)$p['id']])) $out[] = ['Quantità', \App\Risorse\ServizioContatoriRisorse::testoUsi($usi_pren[(int)$p['id']])];
    return array_merge($out, \App\Risorse\ServizioCampiRisorsa::coppie($p['risposte_json'] ?? null));
};
$NOMI_STATO = ['confermata' => ['Confermata', 'success'], 'da_approvare' => ['Da approvare', 'warning'], 'annullata' => ['Annullata', 'secondary'], 'rifiutata' => ['Rifiutata', 'danger']];

// Le richieste ai laboratori a campioni dell'area: stesso permesso della pagina (gestore dell'area); la scheda compare solo se c'è almeno un laboratorio a richiesta
$elenco_ric = \App\Core\App::per($conn)->get(\App\Risorse\ElencoRichieste::class);
$lab_ric = $elenco_ric->laboratori($pid);
if (($_GET['modo'] ?? '') === 'richieste' && $lab_ric && isset($_GET['scarica'])) {
    $elenco_ric->tabella($pid, $elenco_ric->filtri($pid, $_GET), (string)($page_cfg['titolo'] ?? 'laboratori'))
        ->scarica((string)$_GET['scarica'], 'richieste_' . preg_replace('/[^a-z0-9]+/i', '_', (string)$page_cfg['slug']) . '_' . date('Ymd'));
    exit;
}

if ((isset($_GET['csv']) || isset($_GET['scarica'])) && ($_GET['modo'] ?? '') !== 'richieste') {
    while (ob_get_level() > 0) ob_end_clean();
    // Colonne in più: una per ogni quantità (contatore) e una per ogni domanda personalizzata che compare nelle prenotazioni esportate
    $col_extra = [];
    foreach ($righe as $p) foreach ($dettagli_pren($p) as [$k_d]) $col_extra[$k_d] = true;
    $col_extra = array_keys($col_extra);
    $dati_rp = [];
    foreach ($righe as $p) {
        $det = []; foreach ($dettagli_pren($p) as [$k_d, $v_d]) $det[$k_d] = $v_d;
        $dati_rp[] = array_merge([$p['codice'], $p['risorsa_nome'], date('d/m/Y', strtotime($p['inizio'])), date('H:i', strtotime($p['inizio'])), date('H:i', strtotime($p['fine'])),
            $p['cognome'], $p['nome'], $p['email'], $p['motivo'], $NOMI_STATO[$p['stato']][0] ?? $p['stato'], $p['serie'], $p['nota_gestore'], $p['creata_il']], array_map(fn($k) => $det[$k] ?? '', $col_extra));
    }
    (new \App\Infrastructure\Documenti\TabellaEsportabile('Prenotazioni: ' . (string)($page_cfg['titolo'] ?? 'risorse'),
        array_merge(['Codice', 'Risorsa', 'Data', 'Dalle', 'Alle', 'Cognome', 'Nome', 'Email', 'Motivo', 'Stato', 'Serie', 'Nota gestore', 'Creata il'], $col_extra), $dati_rp, 'Stampato il ' . date('d/m/Y')))
        ->scarica(isset($_GET['scarica']) ? (string)$_GET['scarica'] : 'csv', 'prenotazioni_' . preg_replace('/[^a-z0-9]+/i', '_', $page_cfg['slug']) . '_' . date('Ymd'));
    exit;
}

$risorse = $repo_ris->sintesiDellArea($pid);
// Vista: calendario (griglia risorse × ore, mese) oppure elenco con filtri
$modo = in_array($_GET['modo'] ?? '', ['elenco', 'statistiche'], true) || (($_GET['modo'] ?? '') === 'richieste' && $lab_ric) ? $_GET['modo'] : 'calendario';
$kpi = $repo_ris->kpi($pid);
// Agenda di oggi
$oggi = $repo_ris->oggi($pid);
$url_pub = '../' . $page_cfg['slug'] . '.php';
?>
<div class="d-flex align-items-center justify-content-between mb-3 flex-wrap gap-2">
    <h4 class="fw-bold text-dark mb-0"><i class="fa fa-calendar-check me-2 text-primary" aria-hidden="true"></i>Prenotazioni · <?php echo $h($page_cfg['titolo']); ?></h4>
    <div class="d-flex gap-2">
        <a href="<?php echo $h($url_pub); ?>" target="_blank" rel="noopener" class="btn btn-outline-secondary btn-sm"><i class="fa fa-calendar-plus me-1" aria-hidden="true"></i>Prenota dalla pagina pubblica</a>
        <a href="risorse.php?p_id=<?php echo $pid; ?>" class="btn btn-outline-primary btn-sm"><i class="fa fa-door-open me-1" aria-hidden="true"></i>Risorse e orari</a>
    </div>
</div>

<?php if (!$risorse): ?>
    <div class="card border-0 shadow-sm"><div class="card-body text-center py-5">
        <p class="mb-3">Quest'area non ha ancora risorse prenotabili.</p>
        <a href="risorse.php?p_id=<?php echo $pid; ?>&amp;nuova=1" class="btn btn-primary fw-bold"><i class="fa fa-plus-circle me-1" aria-hidden="true"></i>Crea la prima risorsa</a>
    </div></div>
<?php require_once 'admin_footer.php'; exit; endif; ?>

<ul class="nav nav-pills gap-1 mb-3" style="--bs-nav-pills-link-active-bg:#1e293b;">
    <li class="nav-item"><a class="nav-link fw-bold<?php echo $modo === 'calendario' ? ' active' : ' bg-light text-dark'; ?>" href="prenotazioni_risorse.php?p_id=<?php echo $pid; ?>&amp;modo=calendario"<?php echo $modo === 'calendario' ? ' aria-current="page"' : ''; ?>><i class="fa fa-calendar-days me-1" aria-hidden="true"></i>Calendario</a></li>
    <li class="nav-item"><a class="nav-link fw-bold<?php echo $modo === 'elenco' ? ' active' : ' bg-light text-dark'; ?>" href="prenotazioni_risorse.php?p_id=<?php echo $pid; ?>&amp;modo=elenco"<?php echo $modo === 'elenco' ? ' aria-current="page"' : ''; ?>><i class="fa fa-list me-1" aria-hidden="true"></i>Elenco, approvazioni e CSV</a></li>
    <?php if ($lab_ric): ?><li class="nav-item"><a class="nav-link fw-bold<?php echo $modo === 'richieste' ? ' active' : ' bg-light text-dark'; ?>" href="prenotazioni_risorse.php?p_id=<?php echo $pid; ?>&amp;modo=richieste"<?php echo $modo === 'richieste' ? ' aria-current="page"' : ''; ?>><i class="fa fa-flask me-1" aria-hidden="true"></i>Richieste ai laboratori</a></li><?php endif; ?>
    <li class="nav-item"><a class="nav-link fw-bold<?php echo $modo === 'statistiche' ? ' active' : ' bg-light text-dark'; ?>" href="prenotazioni_risorse.php?p_id=<?php echo $pid; ?>&amp;modo=statistiche"<?php echo $modo === 'statistiche' ? ' aria-current="page"' : ''; ?>><i class="fa fa-chart-column me-1" aria-hidden="true"></i>Statistiche</a></li>
</ul>

<?php if ($modo === 'calendario'):
    // Griglia di tutte le risorse dell'area (filtri per tipo e capienza); i gestori vedono chi ha prenotato
    $f_tipo = isset(TIPI_RISORSA[$_GET['tipo_ris'] ?? '']) ? $_GET['tipo_ris'] : '';
    $f_cap = max(0, (int)($_GET['capienza'] ?? 0));
    $ris_cal = $repo_ris->dellArea($pid);
    $ris_cal = array_values(array_filter($ris_cal, fn($r) => ($f_tipo === '' || $r['tipo'] === $f_tipo) && (!$f_cap || (int)$r['capienza'] >= $f_cap)));
    $url_cal = fn(array $c) => 'prenotazioni_risorse.php?' . http_build_query(array_filter(array_merge(['p_id' => $pid, 'modo' => 'calendario', 'vista' => $_GET['vista'] ?? 'settimana', 'data' => $_GET['data'] ?? '', 'tipo_ris' => $f_tipo, 'capienza' => $f_cap ?: ''], $c), fn($v) => $v !== '' && $v !== null));
    echo css_calendario_risorse();
    echo '<div class="card border-0 shadow-sm mb-3"><div class="card-body">';
    // Chi vede i nomi lo decide PermessiRisorsa; un'ora libera porta alla prenotazione dalla pagina pubblica, una prenotazione alla sua riga dell'elenco
    $utente_cal = $repo_ris->utente((int)$u_id_curr);
    $perm_ris = \App\Core\App::per($conn)->get(\App\Risorse\PermessiRisorsa::class);
    echo html_calendario_risorse($conn, $ris_cal, ['vista' => $_GET['vista'] ?? 'settimana', 'data' => $_GET['data'] ?? date('Y-m-d'), 'uid' => (int)$u_id_curr, 'vede_nomi' => $perm_ris->vedeNomi($utente_cal),
        'url' => $url_cal, 'url_risorsa' => fn(int $id, string $g) => $url_pub . '?risorsa=' . $id . '&dal=' . $g,
        'url_richiesta' => fn(array $q, array $r) => '../richiesta_risorsa.php?c=' . urlencode((string)$q['codice']),
        'url_slot' => fn(array $r, string $inizio) => (int)$r['attiva'] ? $url_pub . '?' . http_build_query(['risorsa' => (int)$r['id'], 'dal' => substr($inizio, 0, 10), 'slot' => $inizio]) : null,
        'url_prenotazione' => fn(array $p, array $r) => 'prenotazioni_risorse.php?' . http_build_query(['p_id' => $pid, 'modo' => 'elenco', 'periodo' => 'tutte', 'q' => $p['codice']]),
        'filtri' => ['tipo' => $f_tipo, 'capienza' => $f_cap], 'campi_nascosti' => ['p_id' => $pid, 'modo' => 'calendario']]);
    echo '<p class="small text-secondary mt-2 mb-0"><i class="fa fa-circle-info me-1" aria-hidden="true"></i>Clicca un orario libero per prenotare la risorsa dalla pagina pubblica; clicca una prenotazione per approvarla o annullarla nell\'elenco.</p></div></div>';
    require_once 'admin_footer.php'; exit;
endif; ?>

<?php if ($modo === 'richieste'):
    // Richieste ai laboratori a campioni dell'area: elenco filtrato (stato, laboratorio, periodo di invio, testo) e stesso elenco da scaricare
    $f_ric = $elenco_ric->filtri($pid, $_GET);
    $righe_ric = $elenco_ric->righe($pid, $f_ric);
    $qs_ric = array_filter(['p_id' => $pid, 'modo' => 'richieste', 'stato' => $f_ric['stato'], 'risorsa' => $f_ric['risorsa'] ?: '', 'dal' => $f_ric['dal'], 'al' => $f_ric['al'], 'q' => $f_ric['q']], fn($v) => $v !== '' && $v !== null);
    echo '<p class="small text-secondary mb-3">Le richieste di campioni arrivate ai laboratori di quest&rsquo;area. Per seguirne una (presa in carico, messaggi, consegna) apri la sua scheda; lo stesso elenco si scarica in Excel, PDF e CSV, con una colonna per ogni domanda personalizzata del laboratorio.</p>';
    echo \App\Http\Vista::rendi('pannello/richieste_laboratori', [
        'pid' => $pid, 'filtri' => $f_ric,
        'stati' => array_map(fn($k, $v) => ['valore' => $k, 'testo' => $v[0], 'scelto' => $f_ric['stato'] === $k], array_keys(\App\Risorse\StatiRichiesta::STATI), \App\Risorse\StatiRichiesta::STATI),
        'laboratori' => array_map(fn($l) => ['id' => $l['id'], 'nome' => $l['nome'], 'scelto' => $f_ric['risorsa'] === $l['id']], $lab_ric),
        'filtrato' => ($f_ric['stato'] !== '' || $f_ric['risorsa'] > 0 || $f_ric['dal'] !== '' || $f_ric['al'] !== '' || $f_ric['q'] !== '') ? 1 : 0,
        'scaricaHtml' => pn_scarica('prenotazioni_risorse.php?' . http_build_query($qs_ric)),
        'totale' => count($righe_ric), 'voci' => $elenco_ric->voci($righe_ric, '../richiesta_risorsa.php?c=', date('Y-m-d')),
    ]);
    require_once 'admin_footer.php'; exit;
endif; ?>

<?php if ($modo === 'statistiche'):
    // Statistiche dell'area: ore prenotate e utilizzo per risorsa, fasce più richieste, annullamenti
    $s_dal = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['dal'] ?? '')) ? $_GET['dal'] : date('Y-m-d', strtotime('-3 months'));
    $s_al = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['al'] ?? '')) ? $_GET['al'] : date('Y-m-d', strtotime('+1 month'));
    $sr = statistiche_risorse($conn, $pid, $s_dal, $s_al);
    $max_f = max(1, ...array_values(array_map(fn($r) => max($r ?: [0]), $sr['fasce'] ?: [[0]])));
    $ore_f = range(7, 20);
?>
    <form method="GET" class="d-flex flex-wrap gap-2 align-items-end mb-3">
        <input type="hidden" name="p_id" value="<?php echo $pid; ?>"><input type="hidden" name="modo" value="statistiche">
        <div><label class="form-label small fw-bold mb-0" for="srDal">Dal</label><input type="date" class="form-control form-control-sm" id="srDal" name="dal" value="<?php echo $h($s_dal); ?>"></div>
        <div><label class="form-label small fw-bold mb-0" for="srAl">Al</label><input type="date" class="form-control form-control-sm" id="srAl" name="al" value="<?php echo $h($s_al); ?>"></div>
        <button class="btn btn-sm btn-primary fw-bold">Aggiorna</button>
    </form>
    <div class="row g-3 mb-3">
        <?php $tt = $sr['totali'] + ['prenotazioni' => 0, 'ore' => 0, 'annullate' => 0, 'rifiutate' => 0];
        foreach ([['Prenotazioni', $tt['prenotazioni'], '#0056B3', 'fa-calendar-check'], ['Ore prenotate', $tt['ore'], '#047857', 'fa-clock'],
                  ['Annullate', $tt['annullate'] . ($tt['prenotazioni'] ? ' (' . round($tt['annullate'] * 100 / $tt['prenotazioni']) . '%)' : ''), '#b91c1c', 'fa-ban'],
                  ['Rifiutate', $tt['rifiutate'], '#b45309', 'fa-circle-xmark']] as [$t, $v, $c, $i]): ?>
            <div class="col-6 col-lg-3"><div class="card border-0 shadow-sm h-100"><div class="card-body py-2"><div class="small text-secondary"><i class="fa <?php echo $i; ?> me-1" style="color:<?php echo $c; ?>;" aria-hidden="true"></i><?php echo $t; ?></div><div class="fs-3 fw-bold" style="color:<?php echo $c; ?>;"><?php echo $h($v); ?></div></div></div></div>
        <?php endforeach; ?>
    </div>
    <div class="card border-0 shadow-sm mb-3"><div class="card-body">
        <h6 class="fw-bold">Per risorsa</h6>
        <p class="small text-secondary mb-2">Ore prenotate (prenotazioni confermate) sulle ore di apertura degli orari settimanali del periodo (senza togliere le chiusure).</p>
        <div class="table-responsive"><table class="table table-sm align-middle small mb-0">
            <thead class="table-light"><tr><th>Risorsa</th><th class="text-center">Prenotazioni</th><th class="text-center">Confermate</th><th class="text-center">Annullate</th><th class="text-center">Rifiutate</th><th class="text-center">Ore prenotate</th><th class="text-center">Ore aperte</th><th class="ui-w-22p">Utilizzo</th></tr></thead><tbody>
            <?php foreach ($sr['risorse'] as $x): ?>
                <tr><td class="fw-bold"><?php echo $h($x['nome']); ?><div class="text-secondary fw-normal"><?php echo $h(TIPI_RISORSA[$x['tipo']][0] ?? ''); ?></div></td>
                    <td class="text-center"><?php echo $x['prenotazioni']; ?></td><td class="text-center"><?php echo $x['confermate']; ?></td><td class="text-center"><?php echo $x['annullate']; ?></td><td class="text-center"><?php echo $x['rifiutate']; ?></td>
                    <td class="text-center"><?php echo $x['ore']; ?></td><td class="text-center"><?php echo $x['ore_aperte'] ?: '—'; ?></td>
                    <td><?php if ($x['utilizzo'] !== null): ?><div class="d-flex align-items-center gap-2"><div class="flex-grow-1 bg-light rounded ui-h-8"><div class="rounded" style="height:8px;width:<?php echo min(100, $x['utilizzo']); ?>%;background:#047857;"></div></div><span class="small text-secondary"><?php echo $x['utilizzo']; ?>%</span></div><?php else: ?><span class="text-secondary">orari non impostati</span><?php endif; ?></td></tr>
            <?php endforeach; ?>
            <?php if (!$sr['risorse']): ?><tr><td colspan="8" class="text-center text-muted py-3">Nessuna risorsa nell'area.</td></tr><?php endif; ?>
        </tbody></table></div>
    </div></div>
    <div class="card border-0 shadow-sm mb-3"><div class="card-body">
        <h6 class="fw-bold">Fasce più richieste</h6>
        <p class="small text-secondary mb-2">Ore prenotate per giorno della settimana e fascia oraria (più scuro = più richiesto).</p>
        <div class="table-responsive"><table class="table table-sm table-bordered text-center small mb-0" style="table-layout:fixed;">
            <thead class="table-light"><tr><th class="ui-w-90"></th><?php foreach ($ore_f as $o): ?><th><?php echo $o; ?></th><?php endforeach; ?></tr></thead><tbody>
            <?php foreach (GIORNI_SETTIMANA as $g => $nome_g): ?>
                <tr><th class="text-start"><?php echo $h($nome_g); ?></th>
                    <?php foreach ($ore_f as $o): $v = $sr['fasce'][$g][$o] ?? 0; $alfa = $v ? 0.15 + 0.85 * $v / $max_f : 0; ?>
                        <td style="background:rgba(4,120,87,<?php echo round($alfa, 2); ?>);color:<?php echo $alfa > .55 ? '#fff' : '#334155'; ?>;" title="<?php echo $h($nome_g . ' ore ' . $o . ': ' . $v); ?>"><?php echo $v ?: ''; ?></td>
                    <?php endforeach; ?></tr>
            <?php endforeach; ?>
        </tbody></table></div>
    </div></div>
<?php require_once 'admin_footer.php'; exit;
endif; ?>

<div class="row g-3 mb-3">
    <?php foreach ([['Oggi', $kpi['oggi'], 'fa-sun', '#0056B3', ''], ['Prossimi 7 giorni', $kpi['settimana'], 'fa-calendar-week', '#047857', ''],
                    ['Da approvare', $kpi['da_approvare'], 'fa-hourglass-half', '#b45309', $qs(['stato' => 'da_approvare', 'periodo' => 'future'])],
                    ['Risorse prenotabili', count(array_filter($risorse, fn($r) => (int)$r['attiva'])), 'fa-door-open', '#7c3aed', 'risorse.php?p_id=' . $pid]] as [$et, $val, $ico, $col, $link]): ?>
    <div class="col-6 col-lg-3">
        <<?php echo $link ? 'a href="' . $h($link) . '"' : 'div'; ?> class="card border-0 shadow-sm text-decoration-none h-100" style="border-left:4px solid <?php echo $col; ?> !important;">
            <div class="card-body py-3 d-flex align-items-center gap-3">
                <i class="fa <?php echo $ico; ?> fs-4" style="color:<?php echo $col; ?>;" aria-hidden="true"></i>
                <div><div class="fs-4 fw-bold text-dark lh-1"><?php echo (int)$val; ?></div><div class="small text-secondary"><?php echo $et; ?></div></div>
            </div>
        </<?php echo $link ? 'a' : 'div'; ?>>
    </div>
    <?php endforeach; ?>
</div>

<?php if ($oggi): ?>
<div class="card border-0 shadow-sm mb-3">
    <div class="card-header bg-white fw-bold small"><i class="fa fa-sun me-1 text-warning" aria-hidden="true"></i>Agenda di oggi, <?php echo date('d/m/Y'); ?></div>
    <ul class="list-group list-group-flush small">
        <?php foreach ($oggi as $p): ?>
        <li class="list-group-item d-flex gap-3 flex-wrap">
            <strong class="font-monospace"><?php echo date('H:i', strtotime($p['inizio'])) . '–' . date('H:i', strtotime($p['fine'])); ?></strong>
            <span><?php echo $h($p['risorsa_nome']); ?></span>
            <span class="fw-semibold"><?php echo $h(trim($p['cognome'] . ' ' . $p['nome'])); ?></span>
            <?php if ($p['motivo'] !== ''): ?><span class="text-secondary"><?php echo $h($p['motivo']); ?></span><?php endif; ?>
            <?php if ($p['stato'] === 'da_approvare'): ?><span class="badge bg-warning text-dark">Da approvare</span><?php endif; ?>
        </li>
        <?php endforeach; ?>
    </ul>
</div>
<?php endif; ?>

<form method="GET" action="prenotazioni_risorse.php" class="card border-0 shadow-sm mb-3">
    <input type="hidden" name="p_id" value="<?php echo $pid; ?>"><input type="hidden" name="modo" value="elenco">
    <div class="card-body row g-2 align-items-end">
        <div class="col-md-3"><label class="form-label small fw-bold mb-0" for="fRis">Risorsa</label>
            <select class="form-select form-select-sm" id="fRis" name="risorsa"><option value="0">Tutte</option><?php foreach ($risorse as $r): ?><option value="<?php echo (int)$r['id']; ?>"<?php echo $filtri['risorsa'] === (int)$r['id'] ? ' selected' : ''; ?>><?php echo $h($r['nome']); ?></option><?php endforeach; ?></select></div>
        <div class="col-6 col-md-2"><label class="form-label small fw-bold mb-0" for="fSt">Stato</label>
            <select class="form-select form-select-sm" id="fSt" name="stato"><?php foreach (['attive' => 'Attive', 'da_approvare' => 'Da approvare', 'confermata' => 'Confermate', 'annullata' => 'Annullate', 'rifiutata' => 'Rifiutate'] as $k => $n): ?><option value="<?php echo $k; ?>"<?php echo $filtri['stato'] === $k ? ' selected' : ''; ?>><?php echo $n; ?></option><?php endforeach; ?></select></div>
        <div class="col-6 col-md-2"><label class="form-label small fw-bold mb-0" for="fPer">Periodo</label>
            <select class="form-select form-select-sm" id="fPer" name="periodo"><?php foreach (['future' => 'In arrivo', 'passate' => 'Passate', 'tutte' => 'Tutte'] as $k => $n): ?><option value="<?php echo $k; ?>"<?php echo $filtri['periodo'] === $k ? ' selected' : ''; ?>><?php echo $n; ?></option><?php endforeach; ?></select></div>
        <div class="col-md-3"><label class="form-label small fw-bold mb-0" for="fQ">Cerca</label><input type="search" class="form-control form-control-sm" id="fQ" name="q" value="<?php echo $h($filtri['q']); ?>" placeholder="Nome, email, codice, motivo"></div>
        <div class="col-md-2 d-flex gap-1">
            <button type="submit" class="btn btn-sm btn-primary fw-bold flex-grow-1"><i class="fa fa-filter me-1" aria-hidden="true"></i>Filtra</button>
            <?php echo pn_scarica($qs(['x' => 1])); ?>
        </div>
    </div>
</form>

<div class="card border-0 shadow-sm">
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0 small">
            <thead class="table-light"><tr><th>Quando</th><th>Risorsa</th><th>Chi</th><th>Motivo</th><th>Stato</th><th class="text-end">Azioni</th></tr></thead>
            <tbody>
            <?php if (!$righe): ?><tr><td colspan="6" class="text-center text-muted py-4">Nessuna prenotazione con questi filtri.</td></tr><?php endif; ?>
            <?php foreach ($righe as $p): [$n_st, $c_st] = $NOMI_STATO[$p['stato']] ?? [$p['stato'], 'secondary']; $futura = strtotime($p['fine']) >= time(); ?>
                <tr>
                    <td class="text-nowrap"><strong><?php echo $h(quando_risorsa($p)); ?></strong><div class="text-muted font-monospace ui-fs-80"><?php echo $h($p['codice']); ?><?php echo $p['serie'] ? ' · serie ' . $h($p['serie']) : ''; ?></div></td>
                    <td><?php echo $h($p['risorsa_nome']); ?></td>
                    <td><?php echo $h(trim($p['cognome'] . ' ' . $p['nome'])); ?><div><a href="mailto:<?php echo $h($p['email']); ?>" class="text-decoration-none"><?php echo $h($p['email']); ?></a></div></td>
                    <td class="ui-maxw-260"><?php echo $h($p['motivo']); ?><?php foreach ($dettagli_pren($p) as [$k_d, $v_d]): ?><div class="small"><span class="text-secondary"><?php echo $h($k_d); ?>:</span> <strong><?php echo $h($v_d); ?></strong></div><?php endforeach; ?><?php if ($p['nota_gestore'] !== ''): ?><div class="text-secondary fst-italic">Nota: <?php echo $h($p['nota_gestore']); ?></div><?php endif; ?></td>
                    <td><span class="badge bg-<?php echo $c_st; ?><?php echo $c_st === 'warning' ? ' text-dark' : ''; ?>"><?php echo $n_st; ?></span></td>
                    <td class="text-end">
                        <?php if ($futura && in_array($p['stato'], ['confermata', 'da_approvare'], true)): ?>
                        <form method="POST" action="prenotazioni_risorse.php?p_id=<?php echo $pid; ?>" class="d-inline-flex gap-1 flex-wrap justify-content-end align-items-center">
                            <?php csrf_field(); ?>
                            <input type="hidden" name="pren_id" value="<?php echo (int)$p['id']; ?>">
                            <input type="text" name="nota" class="form-control form-control-sm ui-w-130" placeholder="Nota (facolt.)" aria-label="Nota per chi ha prenotato" maxlength="500">
                            <?php if ($p['serie']): ?><label class="small text-nowrap"><input type="checkbox" name="tutta_serie" value="1" class="form-check-input me-1">tutta la serie</label><?php endif; ?>
                            <?php if ($p['stato'] === 'da_approvare'): ?>
                                <button type="submit" name="azione_pren" value="approva" class="btn btn-sm btn-success fw-bold" title="Approva"><i class="fa fa-check" aria-hidden="true"></i><span class="visually-hidden">Approva</span></button>
                                <button type="submit" name="azione_pren" value="rifiuta" class="btn btn-sm btn-outline-danger" title="Rifiuta" data-confirm="Rifiutare la richiesta? Chi l'ha fatta riceverà un'email."><i class="fa fa-xmark" aria-hidden="true"></i><span class="visually-hidden">Rifiuta</span></button>
                            <?php else: ?>
                                <button type="submit" name="azione_pren" value="annulla" class="btn btn-sm btn-outline-danger" title="Annulla" data-confirm="Annullare la prenotazione? Chi l'ha fatta riceverà un'email."><i class="fa fa-ban" aria-hidden="true"></i><span class="visually-hidden">Annulla</span></button>
                            <?php endif; ?>
                        </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<style>
/* Misure usate solo in questa pagina */
.ui-w-90 { width: 90px; }
</style>
<?php require_once 'admin_footer.php'; ?>
