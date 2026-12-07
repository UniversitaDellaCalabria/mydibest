<?php
// firma_convenzione_tesi.php - Firma PAdES del Direttore sulla convenzione per la tesi già firmata dall'azienda (link personale dall'email).
// Si firma con U-Sign dalla scrivania delle firme (firme.php) oppure scaricando il PDF, firmandolo in PAdES e caricandolo: il PDF deve avere
// una firma in più di quello dell'azienda; se altro non torna la firma si registra con un avviso per l'ufficio. Con «Direttore assente» firma il vice. Logica in src/ConvenzioniTesi/.
require_once dirname(__DIR__) . '/middleware.php';

$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$svc = \App\Core\App::per($conn)->get(\App\ConvenzioniTesi\ServizioConvenzioniTesi::class);
$S = \App\ConvenzioniTesi\Costanti::class;
$tok = preg_replace('/[^a-f0-9]/', '', (string)($_GET['t'] ?? ''));
$c = $svc->perTokenDirettore($tok);
$io = $c && $svc->puoFirmare($user_info);
$in_attesa = $c && ($c['stato'] ?? '') === $S::DA_FIRMARE;
$azienda = $c ? (string)$c['azienda'] : '';

// PDF dell'azienda da vedere o scaricare
if ($c && $io && isset($_GET['pdf']) && ($p = $svc->pdfDaFirmare($c))) {
    while (ob_get_level() > 0) ob_end_clean();
    header('Content-Type: application/pdf'); header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: ' . (isset($_GET['scarica']) ? 'attachment' : 'inline') . '; filename="Convenzione_tesi_da_firmare.pdf"');
    header('Content-Length: ' . filesize($p));
    readfile($p); exit;
}

if ($c && $io && $in_attesa && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify($_POST['csrf_token'] ?? '');
    $err = null;
    $f = isset($_POST['carica']) ? ($_FILES['pdf_firmato'] ?? null) : null;
    if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$f['tmp_name']) || $f['size'] > 20 * 1024 * 1024) $err = "Scegli il PDF firmato (fino a 20 MB).";
    else $err = $svc->caricaFirmatoDirettore($c, (string)file_get_contents($f['tmp_name']));
    if (!$err) registra_log_audit($conn, "Convenzione di tesi firmata dal Direttore", ["Convenzione" => (int)$c['id'], "Azienda" => $azienda]);
    flash_set($err ?? "Firma registrata: la convenzione passa all'Ufficio per il protocollo. Grazie.", $err ? 'danger' : 'success');
    header('Location: firma_convenzione_tesi.php?t=' . urlencode($tok) . '&r=' . time()); exit;
}

$page_cfg['titolo'] = 'Firma della convenzione di tesi';
require_once 'header.php';
?>
<div class="container my-4" style="max-width: 1000px;">
    <?php echo flash_html() . ui_prossima_cosa(); ?>
    <?php if (!$c || ($c['stato'] ?? '') === $S::RIFIUTATA): ?>
        <?php echo ui_link_non_valido('Documento non disponibile', 'Il link non è valido o la convenzione non è più in attesa della firma.'); ?>
    <?php elseif (!$io): $d = $svc->chiFirma(); ?>
        <h1 class="fw-bold h3">Firma della convenzione di tesi</h1>
        <div class="alert alert-warning">Questa pagina è per <strong><?php echo $h($d['nome'] ?: 'il Direttore del Dipartimento'); ?></strong>: accedi con le sue credenziali (Unical ID, SPID o CIE).</div>
        <?php echo \App\Core\App::get(\App\Portale\Vista\AvvisoEmail::class)->per($user_info, 'profilo.php#email', true); ?>
        <a class="btn btn-outline-secondary" href="esci.php">Esci</a>
    <?php else: ?>
        <h1 class="fw-bold h3 mb-1">Convenzione per la tesi · <?php echo $h($azienda); ?></h1>
        <p class="text-secondary mb-3">Già firmata dal legale rappresentante<?php echo !empty($c['firmatario']) ? ' (' . $h($c['firmatario']) . ')' : ''; ?> e protocollata in entrata (<?php echo $h($c['protocollo_ingresso']); ?>).</p>
        <div class="row g-3">
            <div class="col-lg-5">
                <?php if ($in_attesa): ?>
                    <div class="alert alert-info small"><i class="fa fa-circle-info me-1" aria-hidden="true"></i>Firma richiesta: <strong>firma digitale PAdES del Direttore</strong> sul PDF qui a fianco, senza modificarlo.</div>
                    <form method="POST" enctype="multipart/form-data" class="card border-0 shadow-sm"><div class="card-body">
                        <?php csrf_field(); ?>
                        <h2 class="h6 fw-bold"><i class="fa fa-upload me-1" aria-hidden="true"></i>Firma e carica il PDF</h2>
                        <ol class="small ps-3 mb-2"><li><a href="firma_convenzione_tesi.php?t=<?php echo $h(urlencode($tok)); ?>&amp;pdf=1&amp;scarica=1">Scarica il PDF</a> della convenzione.</li>
                            <li>Firmalo con il tuo strumento di firma (es. ArubaSign, Dike, Acrobat) scegliendo <strong>PAdES</strong> (PDF), non CAdES (.p7m).</li><li>Carica qui il PDF firmato, senza modificarlo.</li></ol>
                        <input type="file" name="pdf_firmato" class="form-control form-control-sm mb-2" accept=".pdf,application/pdf" required aria-label="PDF firmato in PAdES" data-pdf-firmato="firmato"><script src="assets/js/controllo-pdf-firmato.js" defer></script>
                        <button type="submit" name="carica" value="1" class="btn btn-primary fw-bold">Carica il PDF firmato</button>
                    </div></form>
                <?php elseif (in_array($c['stato'], [$S::FIRMATA, $S::PROTOCOLLATA], true)): ?>
                    <div class="alert alert-success">Hai già firmato la convenzione: grazie. Ora è all'Ufficio per il protocollo.</div>
                <?php else: ?>
                    <div class="alert alert-secondary">La convenzione non è ancora pronta per la tua firma: riceverai un'email.</div>
                <?php endif; ?>
            </div>
            <div class="col-lg-7">
                <div class="card border-0 shadow-sm"><div class="card-body p-1">
                    <iframe src="firma_convenzione_tesi.php?t=<?php echo $h(urlencode($tok)); ?>&amp;pdf=1" title="Convenzione in PDF" style="width:100%;height:78vh;border:0;"></iframe>
                </div></div>
            </div>
        </div>
    <?php endif; ?>
</div>
<?php require_once 'footer.php'; ?>
