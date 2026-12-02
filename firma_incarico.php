<?php
// firma_incarico.php - Firma digitale PAdES della lettera di incarico di tutorato (link personale dall'email):
// (anche la dichiarazione di fine attività del docente, token_fine: vedi inc/tutorato_registro.php)
// prima i docenti responsabili dell'attività (presa visione), uno dopo l'altro, poi il Direttore: il link è di UN docente e la firma si può dare solo quando tocca a lui/lei. Si firma con U-Sign (da questa pagina o dalla
// scrivania delle firme) oppure scaricando il PDF, firmandolo in PAdES (es. ArubaSign, Dike, Acrobat) e caricandolo. Il portale accetta solo PDF firmati PAdES che contengono la lettera
// senza modifiche (i .p7m CAdES sono rifiutati). Logica in inc/tutorato.php.
require_once __DIR__ . '/middleware.php';

$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$tok = (string)($_GET['t'] ?? '');
// Firma con U-Sign: se la persona torna qui dopo aver firmato su U-Sign, la firma si registra prima di leggere lo stato della lettera
$usign_inc = null;
try {
    $usign_inc = \App\Core\App::per($conn)->get(\App\Firme\AzioniFirmaRemota::class);
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && $usign_inc->apertura((array) ($user_info ?? [])) !== null) da_fare_aggiorna();
} catch (\Throwable $e_us) { error_log('[Tutorato] U-Sign non disponibile: ' . $e_us->getMessage()); }
// Ruoli: docente e direttore sulla lettera di incarico; «fine» = docente sulla dichiarazione di fine attività
$ruolo = 'docente';
$i = incarico_per_token($conn, 'docente', $tok);
if (!$i && ($i = incarico_per_token($conn, 'direttore', $tok))) $ruolo = 'direttore';
if (!$i && ($i = incarico_per_token($conn, 'fine', $tok))) $ruolo = 'fine';
$fine = $ruolo === 'fine';
// I docenti della lettera firmano uno dopo l'altro: il link di firma è di UN docente. Qui: chi è (mio), a chi tocca adesso (turno)
$mio = $turno = null;
if ($i && $fine) {
    // La dichiarazione di fine attività è di UN docente: il link è il suo
    $mio = \App\Tutorato\ServizioIncarichi::docenteDelLink($i, $tok, 'token_fine');
    if (!$mio) $i = null;
} elseif ($i && $ruolo === 'docente') {
    $mio = \App\Tutorato\ServizioIncarichi::docenteDelLink($i, $tok);
    if ($mio) $turno = $i['stato'] === 'confermata' ? \App\Tutorato\ServizioIncarichi::docenteDiTurno($i) : null;
    else $i = null;
}
$atteso = ['docente' => 'confermata', 'direttore' => 'firmata_docente', 'fine' => 'da_firmare'][$ruolo];
$stato_ora = $i ? ($fine ? ((string)$i['fine_stato'] === 'protocollata' ? 'protocollata' : (string)$mio['fine_stato']) : $i['stato']) : '';
$sequenza = $fine ? ['', 'richiesta', 'da_firmare', 'firmata', 'protocollata'] : ['bozza', 'inviata', 'confermata', 'firmata_docente', 'in_titulus', 'firmata', 'protocollata'];
$io = $i && firmatario_incarico($i, $ruolo === 'direttore' ? 'direttore' : 'docente', $user_info, $mio);
$nome_docente = fn($dc) => trim(($dc['titolo'] ?: 'Prof.') . ' ' . trim($dc['nome'] . ' ' . $dc['cognome']));
$chi = $i ? ($ruolo === 'direttore' ? 'Prof. ' . $i['direttore_nome'] : ($mio ? $nome_docente($mio) : ($i['docente_titolo'] ?: 'Prof.') . ' ' . trim($i['docente_nome'] . ' ' . $i['docente_cognome']))) : '';
// Firma della lettera da parte del docente: ha già firmato · non tocca ancora a lui/lei · tocca a lui/lei
$gia_firmato = !$fine && $mio && (string)($mio['firmata_il'] ?? '') !== '';
$non_tocca = !$fine && $mio && !$gia_firmato && $stato_ora === 'confermata' && (!$turno || (string)$turno['id'] !== (string)$mio['id']);
// «pronta»: la firma che questa pagina aspetta adesso (per il docente: la lettera è in firma dai docenti e tocca a lui/lei)
$pronta = $stato_ora === $atteso && !$gia_firmato && !$non_tocca;
$file_corrente = fn($i) => $fine ? pdf_fine_corrente($i, $mio) : pdf_corrente_incarico($i);

if ($i && $io && isset($_GET['pdf']) && ($f = $file_corrente($i))) {
    while (ob_get_level() > 0) ob_end_clean();
    $nome = $fine ? 'FINE_ATTIVITA_' . str_replace('LETTERA_INCARICO_', '', nome_file_incarico($i)) : nome_file_incarico($i, $ruolo === 'direttore' ? 'firmata_docente' : '');
    header('Content-Type: application/pdf'); header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: ' . (isset($_GET['scarica']) ? 'attachment' : 'inline') . '; filename="' . $nome . '"');
    header('Content-Length: ' . filesize($f));
    readfile($f); exit;
}
// Fine attività: il docente scarica il registro delle presenze (ore approvate) insieme alla dichiarazione da firmare
if ($i && $io && $fine && isset($_GET['registro']) && ($pdf_registro = \App\Core\App::per($conn)->get(\App\Tutorato\ServizioPagamenti::class)->pdfRegistro($i, $mio)) !== null) {
    while (ob_get_level() > 0) ob_end_clean();
    header('Content-Type: application/pdf'); header('X-Content-Type-Options: nosniff'); header('Cache-Control: private, no-store');
    header('Content-Disposition: ' . (isset($_GET['scarica']) ? 'attachment' : 'inline') . '; filename="REGISTRO_PRESENZE_' . str_replace('LETTERA_INCARICO_', '', nome_file_incarico($i)) . '"');
    header('Content-Length: ' . strlen($pdf_registro));
    echo $pdf_registro; exit;
}
if ($i && $io && $pronta && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify($_POST['csrf_token'] ?? '');
    $registra = fn(string $pdf, string $come) => $fine ? registra_firma_fine($conn, (int)$i['id'], $pdf, $come, (int)$mio['id']) : registra_firma_incarico($conn, (int)$i['id'], $ruolo, $pdf, $come);
    $f = isset($_POST['carica']) ? ($_FILES['pdf_firmato'] ?? null) : null;
    if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || $f['size'] > 20 * 1024 * 1024) $err = "Scegli il PDF firmato (fino a 20 MB).";
    else $err = $registra((string)file_get_contents($f['tmp_name']), 'PDF firmato caricato');
    // con l'iter «approva e firma» dopo il docente la lettera non va al Direttore nel portale
    $dopo = !$err && $ruolo === 'docente' && ($i_dopo = incarico_tutorato($conn, (int)$i['id'])) ? \App\Tutorato\Vista\StatiIncarico::chiave($i_dopo) : '';
    // con più docenti l'avviso all'Ufficio parte solo con l'ultima dichiarazione firmata
    $fine_firmata = !$err && $fine && (incarico_tutorato($conn, (int)$i['id'])['fine_stato'] ?? '') === 'firmata'
        ? "Firma registrata: l'Ufficio riceve l'avviso di attività completate."
        : "Firma registrata. L'Ufficio riceve l'avviso di attività completate quando avranno firmato tutti i docenti.";
    flash_set($err ?? ['docente' => ['confermata' => "Firma registrata: ora tocca al docente successivo, che riceve un'email con il suo link.", 'in_titulus' => "Firma registrata: ora la lettera è in firma in Titulus.", 'da_inviare' => "Firma registrata: l'Ufficio la manda al protocollo per la firma del Direttore."][$dopo] ?? "Firma registrata: la lettera passa al Direttore.", 'direttore' => "Firma registrata: la lettera passa all'Ufficio per il protocollo.", 'fine' => $fine_firmata][$ruolo], $err ? 'danger' : 'success');
    header('Location: firma_incarico.php?t=' . urlencode($tok) . '&r=' . time()); exit;
}

// Firma con U-Sign: il documento di questa pagina nella scrivania delle firme; l'avvio (e il ritorno) passa da firme.php, che ha le richieste
$usign_chiave = '';
$usign_puo = false;
$usign_in_firma = false;
if ($usign_inc && $i && $io && $pronta) {
    try {
        $docs_us = \App\Core\App::per($conn)->get(\App\Firme\ScrivaniaFirme::class)->documenti($user_info ?? null);
        foreach ($docs_us as $d_us) {
            if ($d_us->linkFirma === 'firma_incarico.php?t=' . urlencode($tok)) {
                $usign_chiave = $d_us->tipo . ':' . $d_us->id;
                $usign_in_firma = isset($usign_inc->riquadro((array) ($user_info ?? []), $docs_us)['inFirma'][$usign_chiave]);
                $usign_puo = !$usign_in_firma && $usign_inc->puoAvviare((array) ($user_info ?? []));
                break;
            }
        }
    } catch (\Throwable $e_us2) { error_log('[Tutorato] U-Sign: ' . $e_us2->getMessage()); }
}

$page_cfg['titolo'] = $fine ? 'Firma della dichiarazione di fine attività' : 'Firma della lettera di incarico';
require_once 'header.php';
?>
<div class="container my-4" style="max-width: 1000px;">
    <?php echo flash_html() . ui_prossima_cosa(); ?>
    <?php if (!$i || $i['stato'] === 'annullata'): ?>
        <?php echo ui_link_non_valido('Documento non disponibile', 'Il link non è valido o la lettera è stata annullata.'); ?>
    <?php elseif (!$io): ?>
        <h1 class="fw-bold h3"><?php echo $fine ? 'Firma della dichiarazione di fine attività' : 'Firma della lettera di incarico'; ?></h1>
        <div class="alert alert-warning">Questa pagina è per <strong><?php echo $h($chi); ?></strong>: accedi con le sue credenziali (Unical ID, SPID o CIE).</div>
        <a class="btn btn-outline-secondary" href="esci.php">Esci</a>
    <?php else: $d = dati_lettera_incarico($i); ?>
        <h1 class="fw-bold h3 mb-1"><?php echo $fine ? 'Fine attività di tutorato di ' : 'Lettera di incarico di '; ?><?php echo $h($d['NOMINATIVO']); ?></h1>
        <p class="text-secondary mb-3"><?php echo $h($i['bando_titolo']); ?> · <?php echo $fine ? ui_stato_colore(STATI_FINE_ATTIVITA[(string)$i['fine_stato']][1], STATI_FINE_ATTIVITA[(string)$i['fine_stato']][0]) : badge_stato_incarico(\App\Tutorato\Vista\StatiIncarico::chiave($i)); ?></p>
        <div class="row g-3">
            <div class="col-lg-5">
                <?php if ($pronta): ?>
                    <div class="alert alert-info small"><i class="fa fa-circle-info me-1" aria-hidden="true"></i>Firma richiesta: <strong><?php echo ['docente' => 'presa visione del responsabile dell\'attività', 'direttore' => 'Direttore', 'fine' => 'dichiarazione di fine attività del docente responsabile'][$ruolo]; ?></strong>, in formato <strong>PAdES</strong> (firma dentro il PDF). Il formato CAdES (.p7m) non è accettato.</div>
                    <?php if ($usign_in_firma): ?>
                    <div class="card border-0 shadow-sm mb-3"><div class="card-body">
                        <h2 class="h6 fw-bold"><i class="fa fa-file-signature me-1 text-danger" aria-hidden="true"></i>In firma su U-Sign</h2>
                        <p class="small mb-2">Hai già chiesto di firmare <?php echo $fine ? 'questa dichiarazione' : 'questa lettera'; ?> con U-Sign. Firma su U-Sign (PIN e OTP), poi torna qui: la firma si registra da sola. Dalla scrivania delle firme puoi riaprire U-Sign o annullare la richiesta.</p>
                        <a class="btn btn-sm btn-outline-danger fw-bold" href="firme.php?tipo=tutorato"><i class="fa fa-pen-nib me-1" aria-hidden="true"></i>Apri la scrivania delle firme</a>
                    </div></div>
                    <?php elseif ($usign_puo): ?>
                    <form method="POST" action="firme.php?tipo=tutorato" class="card border-0 shadow-sm mb-3"><div class="card-body">
                        <?php csrf_field(); ?>
                        <input type="hidden" name="usign_riga" value="<?php echo $h($usign_chiave); ?>">
                        <h2 class="h6 fw-bold"><i class="fa fa-file-signature me-1 text-danger" aria-hidden="true"></i>Firma con U-Sign</h2>
                        <p class="small text-secondary">La firma remota di Ateneo: entri su U-Sign con UNICAL_ID e firmi con PIN e OTP. Il portale non vede le tue credenziali e registra la firma quando torni.</p>
                        <button type="submit" class="btn btn-danger fw-bold"><i class="fa fa-pen-nib me-1" aria-hidden="true"></i>Firma con U-Sign</button>
                    </div></form>
                    <?php endif; ?>
                    <form method="POST" enctype="multipart/form-data" class="card border-0 shadow-sm"><div class="card-body">
                        <?php csrf_field(); ?>
                        <h2 class="h6 fw-bold"><i class="fa fa-upload me-1" aria-hidden="true"></i><?php echo $usign_puo ? 'Oppure: carica il PDF firmato' : 'Firma e carica il PDF'; ?></h2>
                        <ol class="small ps-3 mb-2"><li><a href="firma_incarico.php?t=<?php echo $h(urlencode($tok)); ?>&amp;pdf=1&amp;scarica=1">Scarica il PDF</a> <?php echo $fine ? 'della dichiarazione' : 'della lettera'; ?><?php echo $fine ? ' (e, se ti serve, il <a href="firma_incarico.php?t=' . $h(urlencode($tok)) . '&amp;registro=1&amp;scarica=1">registro delle presenze</a>)' : ''; ?>.</li>
                            <li>Firmalo con il tuo strumento di firma (es. ArubaSign, Dike, Acrobat) scegliendo <strong>PAdES</strong> (PDF), non CAdES (.p7m).</li><li>Carica qui il PDF firmato, senza modificarlo.</li></ol>
                        <input type="file" name="pdf_firmato" class="form-control form-control-sm mb-2" accept=".pdf,application/pdf" required aria-label="PDF firmato in PAdES" data-pdf-firmato="firmato"><script src="assets/js/controllo-pdf-firmato.js" defer></script>
                        <button type="submit" name="carica" value="1" class="btn btn-primary fw-bold">Carica il PDF firmato</button>
                    </div></form>
                <?php elseif ($gia_firmato && $stato_ora === 'confermata'): // ha firmato lui/lei, mancano i docenti dopo ?>
                    <div class="alert alert-success">Hai già firmato la lettera: grazie. Aspetta la firma degli altri docenti: poi la lettera passa al passo successivo.</div>
                <?php elseif ($fine && $stato_ora === 'firmata' && $i['fine_stato'] === 'da_firmare'): // ha firmato lui/lei, mancano altri docenti ?>
                    <div class="alert alert-success">Hai già firmato la dichiarazione: grazie. Aspettiamo quelle degli altri docenti.</div>
                <?php elseif ($non_tocca): ?>
                    <div class="alert alert-secondary">Prima di te deve firmare <strong><?php echo $h($turno ? $nome_docente($turno) : 'un altro docente'); ?></strong>: i docenti firmano uno dopo l'altro. Quando toccherà a te riceverai un'email con questo link.</div>
                <?php elseif (array_search($stato_ora, $sequenza, true) > array_search($atteso, $sequenza, true)): ?>
                    <div class="alert alert-success">Hai già firmato <?php echo $fine ? 'la dichiarazione' : 'la lettera'; ?>: grazie. Ora è «<?php echo $h($fine ? STATI_FINE_ATTIVITA[$stato_ora][0] : (STATI_INCARICO[\App\Tutorato\Vista\StatiIncarico::chiave($i)][0] ?? $i['stato'])); ?>».</div>
                <?php else: ?>
                    <div class="alert alert-secondary"><?php echo $fine ? 'La dichiarazione' : 'La lettera'; ?> non è ancora pronta per la tua firma: riceverai un'email.</div>
                <?php endif; ?>
                <div class="card border-0 shadow-sm mt-3"><div class="card-body small">
                    <h2 class="h6 fw-bold">In sintesi</h2>
                    <?php if ($fine): [, $ore_mie] = \App\Tutorato\ServizioRegistroTutorato::parteDelDocente($i, [], $mio); ?><p class="mb-1"><strong>Ore approvate nel registro:</strong> <?php echo $h(ore_testo($mio['ore_approvate'])); ?> su <?php echo $h(ore_testo($ore_mie)); ?> · <a href="registro_tutorato.php?id=<?php echo (int)$i['id']; ?>">apri il registro</a> · <a href="firma_incarico.php?t=<?php echo $h(urlencode($tok)); ?>&amp;registro=1&amp;scarica=1">scarica il registro delle presenze (PDF)</a></p><?php endif; ?>
                    <p class="mb-1"><strong>Attività:</strong> <?php echo nl2br($h($d['ATTIVITA'])); ?></p>
                    <p class="mb-1"><strong>Ore · periodo · compenso:</strong> <?php echo $h($d['ORE'] . ' · ' . $d['PERIODO'] . ' · ' . $d['COMPENSO']); ?></p>
                    <?php if ($fs = json_decode((string)$i['studente_firma_json'], true)): ?><p class="mb-0"><strong>Accettata dallo studente</strong> con <?php echo $h(METODI_ACCESSO[$fs['metodo']] ?? $fs['metodo']); ?> il <?php echo date('d/m/Y H:i', strtotime($fs['confermata_il'])); ?>.</p><?php endif; ?>
                </div></div>
            </div>
            <div class="col-lg-7">
                <div class="card border-0 shadow-sm"><div class="card-body p-1">
                    <iframe src="firma_incarico.php?t=<?php echo $h(urlencode($tok)); ?>&amp;pdf=1" title="<?php echo $fine ? 'Dichiarazione di fine attività' : 'Lettera di incarico'; ?> in PDF" style="width:100%;height:720px;border:0;"></iframe>
                </div></div>
            </div>
        </div>
    <?php endif; ?>
</div>
<?php require_once 'footer.php'; ?>
