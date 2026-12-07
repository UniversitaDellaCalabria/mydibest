<?php
// registro_tutorato.php - Registro delle attività di tutorato (serve l'accesso):
// - il tutor (riconosciuto dal codice fiscale) segna giorno, ore e attività e, alla fine, dichiara concluse le attività;
// - il docente responsabile (uno dei docenti della lettera, riconosciuto da email, codice fiscale o scheda dell'anagrafe) approva o respinge le ore
//   dei SUOI insegnamenti (con più insegnamenti il tutor sceglie a quale appartiene ogni attività) e conferma la fine: il portale prepara la dichiarazione di fine attività da firmare in PAdES (firma_incarico.php).
// Logica in inc/tutorato_registro.php.
require_once dirname(__DIR__) . '/middleware.php';

$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$miei = incarichi_registro($conn, $user_info);
$id = (int)($_GET['id'] ?? 0);
$i = null;
foreach ($miei as $x) if ((int)$x['id'] === $id) $i = $x;
if (!$i && count($miei) === 1 && !$id) $i = $miei[0];

if ($i && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify($_POST['csrf_token'] ?? '');
    $err = null; $ok = '';
    $tutor = $i['_ruolo'] === 'tutor';
    if ($tutor && isset($_POST['aggiungi'])) {
        $date_p = array_map('strval', (array)($_POST['data'] ?? []));
        $err = registro_tutorato_servizio($conn)->aggiungiDate((int)$i['id'], $date_p, $_POST['ore'] ?? '', (string)($_POST['attivita'] ?? ''), (int)($_POST['insegnamento'] ?? 0) ?: null);
        $ok = count(array_filter($date_p)) > 1 ? "Attività segnata in " . count(array_unique(array_filter($date_p))) . " giorni: il docente le approverà." : "Attività segnata nel registro: il docente la approverà.";
    }
    elseif ($tutor && isset($_POST['ripeti'])) { $err = registro_tutorato_servizio($conn)->ripetiUltima((int)$i['id']); $ok = "Ripetuta l'ultima attività con la data di oggi."; }
    elseif ($tutor && isset($_POST['salva_riga'])) { $err = registro_tutorato_servizio($conn)->modifica((int)$i['id'], (int)$_POST['salva_riga'], (string)($_POST['data'][0] ?? ''), $_POST['ore'] ?? '', (string)($_POST['attivita'] ?? ''), (int)($_POST['insegnamento'] ?? 0) ?: null); $ok = "Riga corretta: il docente la approverà."; }
    elseif ($tutor && isset($_POST['togli'])) { $err = togli_registro($conn, (int)$i['id'], (int)$_POST['togli']); $ok = "Riga tolta."; }
    elseif ($tutor && isset($_POST['concludi'])) { $err = empty($_POST['conferma']) ? "Spunta la conferma." : richiedi_fine_attivita($conn, (int)$i['id']); $ok = "Fatto: il docente responsabile riceve l'avviso per approvare le ore e confermare la fine."; }
    elseif (!$tutor && (isset($_POST['approva']) || isset($_POST['respingi']))) {
        $n = decidi_registro($conn, (int)$i['id'], isset($_POST['respingi']) ? 'respinta' : 'approvata', array_map('intval', (array)($_POST['righe'] ?? [])), (string)($_POST['nota'] ?? ''), (int)$i['_docente_id']);
        if (!$n) $err = "Scegli le righe."; else $ok = "$n righe " . (isset($_POST['respingi']) ? 'respinte' : 'approvate') . ".";
    } elseif (!$tutor && isset($_POST['conferma_fine'])) {
        [$tok, $err] = conferma_fine_attivita($conn, (int)$i['id'], trim(($user_info['nome'] ?? '') . ' ' . ($user_info['cognome'] ?? '')), (int)$i['_docente_id']);   // solo la sua dichiarazione, sulle ore dei suoi insegnamenti
        if (!$err) { flash_set("Dichiarazione di fine attività pronta: controllala e firmala in PAdES."); header('Location: firma_incarico.php?t=' . $tok); exit; }
    }
    flash_set($err ?? $ok, $err ? 'danger' : 'success');
    header('Location: registro_tutorato.php?id=' . (int)$i['id'] . '&r=' . time()); exit;
}

if ($i && preg_match('/^\d{4}-\d{2}$/', (string)($_GET['riepilogo'] ?? ''))) {
    $mese_pdf = (string)$_GET['riepilogo'];
    $pdf_mese = \App\Core\App::per($conn)->get(\App\Tutorato\RiepilogoRegistroPdf::class)->genera($i, registro_incarico($conn, (int)$i['id']), $mese_pdf);
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="registro_' . preg_replace('/[^A-Za-z0-9_-]/', '', (string)$i['codice']) . '_' . $mese_pdf . '.pdf"');
    header('Content-Length: ' . strlen($pdf_mese));
    echo $pdf_mese; exit;
}

$page_cfg['titolo'] = 'Registro delle attività di tutorato';
require_once 'header.php';
echo ui_tema_script();
?>
<div class="container my-4 ui-maxw-1050">
    <nav aria-label="Percorso" class="mb-3 small"><a href="area_personale.php">Area personale</a> <span class="text-secondary mx-1">/</span> <span class="text-secondary">Registro delle attività di tutorato</span></nav>
    <?php echo flash_html() . ui_prossima_cosa(); ?>
    <?php if (!$miei): ?>
        <h1 class="fw-bold h3">Registro delle attività di tutorato</h1>
        <div class="alert alert-light border">Non ci sono incarichi di tutorato attivi per te. Il registro si apre quando la lettera di incarico ha tutte le firme.</div>
    <?php elseif (!$i): ?>
        <h1 class="fw-bold h3 mb-3">Registro delle attività di tutorato</h1>
        <div class="list-group">
        <?php foreach ($miei as $x): $o = ore_registro(registro_tutorato_servizio($conn)->righePer($x));
            $x_ore = $x['_ruolo'] === 'docente' ? \App\Tutorato\ServizioRegistroTutorato::previste($x, (int)$x['_docente_id']) : $x['ore']; ?>
            <a class="list-group-item list-group-item-action d-flex flex-wrap justify-content-between gap-2" href="registro_tutorato.php?id=<?php echo (int)$x['id']; ?>">
                <span><strong><?php echo $h($x['_ruolo'] === 'tutor' ? $x['bando_titolo'] : trim($x['cognome'] . ' ' . $x['nome'])); ?></strong><span class="d-block small text-secondary"><?php echo $h(mb_strimwidth((string)$x['attivita'], 0, 90, '…')); ?></span></span>
                <span class="small"><?php echo $x['_ruolo'] === 'docente' ? '<span class="badge bg-light text-dark border">sei il responsabile</span> ' : ''; ?><?php echo ore_testo($o['totale']); ?> / <?php echo ore_testo($x_ore); ?> ore<?php echo $o['inviata'] > 0 ? ' · <span class="badge ui-bg-ambra-solido">' . ore_testo($o['inviata']) . ' da approvare</span>' : ''; ?></span>
            </a>
        <?php endforeach; ?>
        </div>
    <?php else:
        $tutor = $i['_ruolo'] === 'tutor';
        $reg_tutte = registro_incarico($conn, (int)$i['id']);
        $reg = registro_tutorato_servizio($conn)->righePer($i);   // il docente vede solo le righe dei suoi insegnamenti
        $o = ore_registro($reg);
        $ins = \App\Tutorato\ServizioRegistroTutorato::insegnamentiDellaLettera($i);
        $ore_ins = \App\Tutorato\ServizioRegistroTutorato::orePerInsegnamento($i, $reg_tutte, $tutor ? null : (int)$i['_docente_id']);   // una voce per ogni insegnamento che questa persona vede
        $piu_ins = count($ins) > 1;
        $docenti_l = \App\Tutorato\ServizioIncarichi::docentiDellaLettera($i);
        $ore_prev = $tutor ? $i['ore'] : \App\Tutorato\ServizioRegistroTutorato::previste($i, (int)$i['_docente_id']);
        $nome_ins = [];
        foreach ($ins as $x_ins) $nome_ins[(int)$x_ins['id']] = trim((string)$x_ins['insegnamento']) . ($x_ins['corso_laurea'] !== '' ? ' (' . $x_ins['corso_laurea'] . ')' : '');
        $pc = $ore_prev ? min(100, round($o['approvata'] * 100 / (float)$ore_prev)) : 0;
        $pc_att = $ore_prev ? min(100 - $pc, round($o['inviata'] * 100 / (float)$ore_prev)) : 0;
        // La fine attività è di ogni docente: il docente vede il suo stato (e il suo link di firma), il tutor quello della lettera
        $mio_dc = $tutor ? null : \App\Tutorato\ServizioRegistroTutorato::docenteDellaFine($i, (int)$i['_docente_id']);
        $piu_doc = count($docenti_l) > 1;
        $fine_vista = $piu_doc && $mio_dc && $i['fine_stato'] !== 'protocollata' ? (string)$mio_dc['fine_stato'] : (string)$i['fine_stato'];
        [$fs_nome, $fs_col] = STATI_FINE_ATTIVITA[$fine_vista] ?? ['', '#64748b'];
        $aperto = registro_aperto($i);
        if ($mio_dc) $aperto = \App\Tutorato\ServizioRegistroTutorato::apertoPerDocente($i, $mio_dc);
        // Il tutor segna solo sugli insegnamenti ancora aperti; «Hai finito?» finché c'è un docente da avvisare
        $ore_ins_aperti = array_filter($ore_ins, static fn ($x) => !\App\Tutorato\ServizioRegistroTutorato::insegnamentoChiuso($i, (int)$x['riga']['id']));
        $da_avvisare = $tutor && $aperto && \App\Tutorato\ServizioRegistroTutorato::daAvvisareDellaFine($i) !== [];
        $scrive = $tutor && $aperto && ($piu_doc ? $ore_ins_aperti !== [] : $i['fine_stato'] === ''); ?>
        <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
            <div><h1 class="fw-bold h3 mb-0">Registro delle attività di tutorato</h1>
                <div class="text-secondary"><?php echo $h($tutor ? $i['bando_titolo'] : 'Tutor: ' . trim($i['nome'] . ' ' . $i['cognome']) . ' · ' . $i['bando_titolo']); ?></div></div>
            <?php echo ui_stato_colore($fs_col, $fs_nome); ?>
        </div>
        <div class="row g-3 mb-3">
            <div class="col-md-8"><div class="card border-0 shadow-sm h-100"><div class="card-body">
                <div class="small text-secondary mb-1">Attività</div><div class="mb-2"><?php echo nl2br($h($i['attivita'])); ?></div>
                <div class="small text-secondary">Periodo: <?php echo $h($i['periodo']); ?> · <?php echo count($docenti_l) > 1 ? 'Docenti' : 'Responsabile'; ?>: <?php echo $h(implode(', ', array_map(static fn ($d) => trim($d['titolo'] . ' ' . $d['nome'] . ' ' . $d['cognome']), $docenti_l))); ?></div>
                <?php if ($piu_ins): ?>
                <div class="table-responsive mt-2"><table class="table table-sm small mb-0 ui-tabella-schede">
                    <thead class="table-light"><tr><th>Insegnamento</th><th>Docente</th><th class="text-center">Ore segnate</th><th class="text-center">Previste</th></tr></thead><tbody>
                    <?php foreach ($ore_ins as $oi): $dc_ins = null; foreach ($docenti_l as $d_x) if ((int)$d_x['id'] === (int)$oi['riga']['docente_id']) $dc_ins = $d_x; ?>
                        <tr><td><?php echo $h($nome_ins[(int)$oi['riga']['id']]); ?></td><td><?php echo $h($dc_ins ? trim($dc_ins['titolo'] . ' ' . $dc_ins['nome'] . ' ' . $dc_ins['cognome']) : ''); ?></td>
                            <td class="text-center"><?php echo ore_testo($oi['ore']['totale']); ?><?php echo $oi['ore']['inviata'] > 0 ? ' <span class="badge ui-bg-ambra-solido">' . ore_testo($oi['ore']['inviata']) . ' da approvare</span>' : ''; ?></td>
                            <td class="text-center"><?php echo $oi['previste'] !== null ? ore_testo($oi['previste']) : '–'; ?></td></tr>
                    <?php endforeach; ?></tbody></table></div>
                <?php endif; ?>
            </div></div></div>
            <div class="col-md-4"><div class="card border-0 shadow-sm h-100"><div class="card-body">
                <div class="small text-secondary">Ore</div>
                <div class="fs-3 fw-bold"><?php echo ore_testo($o['totale']); ?> <span class="fs-6 text-secondary fw-normal">/ <?php echo ore_testo($ore_prev); ?></span></div>
                <div class="progress mb-1 ui-h-10" role="img" aria-label="<?php echo ore_testo($o['approvata']); ?> ore approvate, <?php echo ore_testo($o['inviata']); ?> da approvare">
                    <div class="progress-bar" style="width:<?php echo $pc; ?>%;background:#15803d;"></div><div class="progress-bar" style="width:<?php echo $pc_att; ?>%;background:#f59e0b;"></div></div>
                <div class="small"><span class="ui-c-verde">■</span> <?php echo ore_testo($o['approvata']); ?> approvate · <span style="color:#f59e0b;">■</span> <?php echo ore_testo($o['inviata']); ?> da approvare</div>
            </div></div></div>
        </div>

        <?php if ($scrive): ?>
        <form method="POST" class="card border-0 shadow-sm mb-3 ui-bsx-5-smeraldo"><div class="card-body">
            <?php csrf_field(); ?>
            <?php $riga_mod = null; foreach ($reg as $r_m) { if ((int)$r_m['id'] === (int)($_GET['modifica'] ?? 0) && $r_m['stato'] !== 'approvata') $riga_mod = $r_m; } ?>
            <h2 class="h6 fw-bold"><?php echo $riga_mod ? 'Correggi l\'attività del ' . date('d/m/Y', strtotime($riga_mod['data'])) : 'Segna un\'attività'; ?></h2>
            <?php if ($piu_ins): $ins_scelto = $riga_mod ? \App\Tutorato\ServizioRegistroTutorato::rigaDelRegistro($i, $riga_mod) : 0; ?>
            <div class="mb-2"><label class="form-label small fw-bold mb-0" for="rIns">Insegnamento</label>
                <select class="form-select" id="rIns" name="insegnamento" required>
                    <option value="">Scegli l'insegnamento…</option>
                    <?php foreach ($ore_ins_aperti as $oi): ?><option value="<?php echo (int)$oi['riga']['id']; ?>"<?php echo $ins_scelto === (int)$oi['riga']['id'] ? ' selected' : ''; ?>><?php echo $h($nome_ins[(int)$oi['riga']['id']]); ?> — <?php echo ore_testo($oi['ore']['totale']); ?><?php echo $oi['previste'] !== null ? ' / ' . ore_testo($oi['previste']) : ''; ?> ore</option><?php endforeach; ?>
                </select></div>
            <?php endif; ?>
            <div class="row g-2 align-items-end">
                <div class="col-md-3"><label class="form-label small fw-bold mb-0" for="rData">Giorno</label><div id="rDate"><input type="date" class="form-control mb-1" id="rData" name="data[]" value="<?php echo $h($riga_mod ? $riga_mod['data'] : date('Y-m-d')); ?>" max="<?php echo date('Y-m-d'); ?>" required></div>
                    <?php if (!$riga_mod): ?><button type="button" class="btn btn-link btn-sm p-0" id="rAltroGiorno"><i class="fa fa-calendar-plus me-1" aria-hidden="true"></i>Stessa attività in un altro giorno</button><?php endif; ?></div>
                <div class="col-md-2"><label class="form-label small fw-bold mb-0" for="rOre">Ore (per giorno)</label><input type="number" class="form-control" id="rOre" name="ore" min="0.5" max="12" step="0.5" value="<?php echo $riga_mod ? $h(rtrim(rtrim(number_format((float)$riga_mod['ore'], 1, '.', ''), '0'), '.')) : ''; ?>" required></div>
                <div class="col-md-5"><label class="form-label small fw-bold mb-0" for="rAtt">Attività svolta</label><input class="form-control" id="rAtt" name="attivita" maxlength="1000" required value="<?php echo $riga_mod ? $h($riga_mod['attivita']) : ''; ?>" placeholder="es. esercitazione di stechiometria con 12 studenti"></div>
                <div class="col-md-2"><?php if ($riga_mod): ?><button type="submit" name="salva_riga" value="<?php echo (int)$riga_mod['id']; ?>" class="btn btn-success fw-bold w-100"><i class="fa fa-check me-1" aria-hidden="true"></i>Salva</button>
                    <a href="registro_tutorato.php?id=<?php echo (int)$i['id']; ?>" class="btn btn-link btn-sm w-100">Annulla</a>
                    <?php else: ?><button type="submit" name="aggiungi" value="1" class="btn btn-success fw-bold w-100"><i class="fa fa-plus me-1" aria-hidden="true"></i>Segna</button><?php endif; ?></div>
            </div>
            <?php if (!$riga_mod && $reg): ?><div class="mt-2"><button type="submit" name="ripeti" value="1" class="btn btn-outline-secondary btn-sm" formnovalidate><i class="fa fa-clone me-1" aria-hidden="true"></i>Ripeti l'ultima (<?php echo $h(mb_strimwidth((string)$reg[count($reg) - 1]['attivita'], 0, 40, '…')); ?>, <?php echo ore_testo($reg[count($reg) - 1]['ore']); ?> h) con la data di oggi</button></div><?php endif; ?>
            <script nonce="<?php echo csp_nonce(); ?>">(function(){var b=document.getElementById('rAltroGiorno'),c=document.getElementById('rDate');if(!b||!c)return;b.addEventListener('click',function(){var i=c.querySelector('input').cloneNode();i.removeAttribute('id');i.value='';i.required=false;i.setAttribute('aria-label','Altro giorno');c.appendChild(i);i.focus();});})();</script>
        </div></form>
        <?php endif; ?>

        <form method="POST" class="card border-0 shadow-sm mb-3"><div class="card-body">
            <?php csrf_field(); ?>
            <h2 class="h6 fw-bold">Registro</h2>
            <div class="table-responsive"><table class="table table-sm align-middle small mb-2 ui-tabella-schede">
                <thead class="table-light"><tr><?php if (!$tutor && $aperto): ?><th class="ui-w-28"><input type="checkbox" class="form-check-input" id="rTutte" aria-label="Seleziona tutte le righe da approvare"></th><?php endif; ?><th>Giorno</th><th class="text-center">Ore</th><?php if (count($ore_ins) > 1): ?><th>Insegnamento</th><?php endif; ?><th>Attività</th><th>Stato</th><?php if ($tutor && $aperto): ?><th></th><?php endif; ?></tr></thead><tbody>
                <?php foreach ($reg as $r): [$sn, $sc] = STATI_REGISTRO[$r['stato']];
                    $chiusa = $tutor && \App\Tutorato\ServizioRegistroTutorato::insegnamentoChiuso($i, \App\Tutorato\ServizioRegistroTutorato::rigaDelRegistro($i, $r)); ?>
                    <tr><?php if (!$tutor && $aperto): ?><td><?php if ($r['stato'] === 'inviata'): ?><input type="checkbox" class="form-check-input r-sel" name="righe[]" value="<?php echo (int)$r['id']; ?>" aria-label="Seleziona il <?php echo date('d/m/Y', strtotime($r['data'])); ?>"><?php endif; ?></td><?php endif; ?>
                        <td class="text-nowrap"><?php echo date('d/m/Y', strtotime($r['data'])); ?></td><td class="text-center"><?php echo ore_testo($r['ore']); ?></td>
                        <?php if (count($ore_ins) > 1): ?><td><?php echo $h($nome_ins[\App\Tutorato\ServizioRegistroTutorato::rigaDelRegistro($i, $r)] ?? ''); ?></td><?php endif; ?>
                        <td><?php echo $h($r['attivita']); ?><?php echo $r['nota_docente'] !== '' ? '<div class="text-secondary"><i class="fa fa-comment me-1" aria-hidden="true"></i>' . $h($r['nota_docente']) . '</div>' : ''; ?></td>
                        <td><?php echo ui_stato_colore($sc, $sn); ?></td>
                        <?php if ($tutor && $aperto): ?><td><?php if ($r['stato'] !== 'approvata' && !$chiusa): ?><a href="registro_tutorato.php?id=<?php echo (int)$i['id']; ?>&amp;modifica=<?php echo (int)$r['id']; ?>" class="btn btn-sm btn-link p-0 me-2" aria-label="Correggi la riga"><i class="fa fa-pen" aria-hidden="true"></i></a><?php endif; ?><?php if ($r['stato'] === 'inviata' && !$chiusa): ?><button type="submit" name="togli" value="<?php echo (int)$r['id']; ?>" class="btn btn-sm btn-link text-danger p-0" data-confirm="Togliere questa riga?" aria-label="Togli la riga"><i class="fa fa-trash" aria-hidden="true"></i></button><?php endif; ?></td><?php endif; ?></tr>
                <?php endforeach; ?>
                <?php if (!$reg): ?><tr><td colspan="6" class="text-center text-muted py-3">Nessuna attività segnata.</td></tr><?php endif; ?>
            </tbody></table></div>
            <div class="d-flex flex-wrap gap-2 align-items-center small mb-2"><label for="rMese" class="fw-bold">Riepilogo mensile in PDF</label>
                <input type="month" id="rMese" class="form-control form-control-sm ui-maxw-170" value="<?php echo date('Y-m'); ?>">
                <a href="#" class="btn btn-outline-secondary btn-sm" data-href-base="registro_tutorato.php?id=<?php echo (int)$i['id']; ?>&amp;riepilogo=" data-href-valore="#rMese"><i class="fa fa-file-pdf me-1" aria-hidden="true"></i>Scarica</a></div>

            <?php if (!$tutor && $aperto && $o['inviata'] > 0): ?>
                <div class="d-flex flex-wrap gap-2 align-items-center">
                    <input class="form-control form-control-sm ui-maxw-320" name="nota" maxlength="500" placeholder="Nota per il tutor (facoltativa)" aria-label="Nota per il tutor">
                    <button type="submit" name="approva" value="1" class="btn btn-sm btn-success fw-bold"><i class="fa fa-check me-1" aria-hidden="true"></i>Approva le selezionate</button>
                    <button type="submit" name="respingi" value="1" class="btn btn-sm btn-outline-danger">Respingi le selezionate</button>
                </div>
            <?php endif; ?>
        </div></form>

        <?php if ($da_avvisare && $reg): ?>
        <form method="POST" class="card border-0 shadow-sm"><div class="card-body">
            <?php csrf_field(); ?>
            <h2 class="h6 fw-bold">Hai finito?</h2>
            <p class="small text-secondary mb-2">Quando hai svolto tutte le attività dichiarale concluse: <?php echo $piu_doc ? 'ogni docente responsabile approva le ore dei suoi insegnamenti e firma la sua dichiarazione di fine attività' : 'il docente responsabile approva le ore e firma la dichiarazione di fine attività'; ?>; poi l'Ufficio procede per il compenso.</p>
            <label class="form-check small mb-2"><input class="form-check-input" type="checkbox" name="conferma" value="1" required> Dichiaro di aver concluso le attività e che il registro è completo.</label>
            <button type="submit" name="concludi" value="1" class="btn btn-primary fw-bold"><i class="fa fa-flag-checkered me-1" aria-hidden="true"></i>Ho concluso le attività</button>
        </div></form>
        <?php elseif (!$tutor && $aperto && $reg): ?>
        <form method="POST" class="card border-0 shadow-sm ui-bsx-5-viola"><div class="card-body">
            <?php csrf_field(); ?>
            <h2 class="h6 fw-bold">Conferma la fine delle attività</h2>
            <p class="small text-secondary mb-2"><?php echo $mio_dc && $mio_dc['fine_stato'] === 'richiesta' ? 'Il tutor ha dichiarato concluse le attività. ' : ''; ?>Con la conferma il portale prepara la <strong>dichiarazione di fine attività</strong> (modello del Dipartimento) con le <?php echo ore_testo($o['approvata']); ?> ore approvate<?php echo $piu_doc ? ' dei tuoi insegnamenti' : ''; ?>, da firmare in PAdES.<?php echo $o['inviata'] > 0 ? ' Prima approva o respingi le ore ancora da decidere.' : ''; ?></p>
            <button type="submit" name="conferma_fine" value="1" class="btn fw-bold text-white ui-bg-viola-solido"<?php echo $o['inviata'] > 0 ? ' disabled' : ''; ?>><i class="fa fa-file-signature me-1" aria-hidden="true"></i>Conferma e prepara la dichiarazione</button>
        </div></form>
        <?php elseif ($mio_dc && $mio_dc['fine_stato'] === 'da_firmare'): ?>
            <div class="alert alert-warning">La dichiarazione di fine attività aspetta la sua firma: <a href="firma_incarico.php?t=<?php echo $h($mio_dc['token_fine']); ?>" class="fw-bold">apri e firma</a>.</div>
        <?php elseif ($mio_dc && $piu_doc && $mio_dc['fine_stato'] === 'firmata' && $i['fine_stato'] === 'da_firmare'): ?>
            <div class="alert alert-success">Hai firmato la tua dichiarazione di fine attività. Aspettiamo quelle degli altri docenti.</div>
        <?php endif; ?>
        <script nonce="<?php echo csp_nonce(); ?>">(function () { var t = document.getElementById('rTutte'); if (t) t.addEventListener('change', function () { document.querySelectorAll('.r-sel').forEach(function (c) { c.checked = t.checked; }); }); })();</script>
    <?php endif; ?>
</div>
<style>
/* Bordi e misure usati solo in questa pagina */
.ui-bsx-5-smeraldo { border-left: 5px solid var(--dibest-smeraldo) !important; }
.ui-bsx-5-viola { border-left: 5px solid var(--dibest-viola) !important; }
.ui-h-10 { height: 10px; }
.ui-maxw-1050 { max-width: 1050px; }
</style>
<?php require_once 'footer.php'; ?>
