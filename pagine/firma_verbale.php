<?php
// firma_verbale.php - Firma digitale PAdES del verbale di una seduta (link personale dall'email): prima il segretario
// verbalizzante, poi il coordinatore. Si firma con U-Sign (da questa pagina o dalla scrivania delle firme: «Firma qui» nel portale,
// se accesa, oppure sul sito di U-Sign; riquadro in inc/firma_usign_pagina.php, i moduli vanno a firme.php) oppure si scarica il PDF,
// si firma in PAdES e si ricarica. I .p7m (CAdES) non sono accettati. Logica in inc/sedute.php.
require_once dirname(__DIR__) . '/middleware.php';
require_once dirname(__DIR__) . '/inc/firma_usign_pagina.php';

$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$tok = (string)($_GET['t'] ?? '');
// Firma con U-Sign: se la persona torna qui dopo aver firmato su U-Sign, la firma si registra prima di leggere lo stato del verbale
$usign_ver = null;
try {
    $usign_ver = \App\Core\App::per($conn)->get(\App\Firme\AzioniFirmaRemota::class);
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && ($registrati_us = $usign_ver->apertura((array) ($user_info ?? []))) !== null) {
        da_fare_aggiorna();
        flash_set($registrati_us, 'success');
    }
} catch (\Throwable $e_us) { error_log('[Verbale] U-Sign non disponibile: ' . $e_us->getMessage()); }
$s = seduta_per_token_verbale($conn, $tok);
$io = $s && firmatario_verbale($s, $user_info);
$chi = $s ? ($s['verbale_stato'] === 'segretario' ? 'segretario verbalizzante' : 'coordinatore') : '';

if ($s && $io && isset($_GET['pdf']) && ($f = percorso_verbale_pdf($s))) {
    while (ob_get_level() > 0) ob_end_clean();
    header('Content-Type: application/pdf'); header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: ' . (isset($_GET['scarica']) ? 'attachment' : 'inline') . '; filename="Verbale_' . ($s['data'] ? date('d_m_Y', strtotime($s['data'])) : 'seduta') . '.pdf"');
    header('Content-Length: ' . filesize($f));
    readfile($f); exit;
}
if ($s && $io && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify($_POST['csrf_token'] ?? '');
    $f = isset($_POST['carica']) ? ($_FILES['pdf_firmato'] ?? null) : null;
    $err = (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || $f['size'] > 30 * 1024 * 1024) ? "Scegli il PDF firmato (fino a 30 MB)." : registra_firma_verbale($conn, (int)$s['id'], (string)file_get_contents($f['tmp_name']), 'PDF firmato caricato');
    flash_set($err ?? ($s['verbale_stato'] === 'segretario' ? "Firma registrata: il verbale passa al coordinatore." : "Firma registrata: il verbale è firmato."), $err ? 'danger' : 'success');
    header('Location: firma_verbale.php?t=' . urlencode($tok) . '&r=' . time()); exit;
}

// Firma con U-Sign: solo per chi deve firmare adesso ($io vale solo per un verbale che aspetta la sua firma)
$usign_html = '';
$usign_pulsanti = false;
if ($usign_ver && $s && $io) {
    try {
        $docs_us = \App\Core\App::per($conn)->get(\App\Firme\ScrivaniaFirme::class)->documenti($user_info ?? null);
        $qui_us = 'firma_verbale.php?t=' . urlencode($tok);
        $stato_us = $usign_ver->perPagina((array) ($user_info ?? []), $docs_us, $qui_us);
        $usign_html = firma_usign_pagina($stato_us, 'questo verbale', $qui_us);
        $usign_pulsanti = $stato_us['sito'] || $stato_us['quiAperta'] > 0;
    } catch (\Throwable $e_us2) { error_log('[Verbale] U-Sign: ' . $e_us2->getMessage()); }
}

$page_cfg['titolo'] = 'Firma del verbale';
require_once 'header.php';
?>
<div class="container my-4" style="max-width: 1000px;">
    <?php
    $messaggio = flash_html();
    $solo_messaggio = !$s && $messaggio !== ''; // appena firmato: il link di prima non vale più, basta il messaggio
    echo $messaggio . ($solo_messaggio ? '' : ui_prossima_cosa());
    ?>
    <?php if ($solo_messaggio): ?>
        <a class="btn btn-primary fw-bold" href="area_personale.php">Vai all'area personale</a>
    <?php elseif (!$s): ?>
        <?php echo ui_link_non_valido('Verbale non disponibile', "Il link non è valido oppure il verbale è già stato firmato (in quel caso hai ricevuto l'email con il PDF)."); ?>
    <?php elseif (!$io): ?>
        <h1 class="fw-bold h3">Firma del verbale</h1>
        <div class="alert alert-warning">Questa pagina è per il <strong><?php echo $h($chi); ?></strong> (<?php echo $h($s['verbale_stato'] === 'segretario' ? $s['segretario_email'] : $s['coordinatore_email']); ?>): accedi con le sue credenziali (Unical ID, SPID o CIE).</div>
        <a class="btn btn-outline-secondary" href="esci.php">Esci</a>
    <?php else: ?>
        <h1 class="fw-bold h3 mb-1">Verbale della seduta<?php echo $s['data'] ? ' del ' . date('d/m/Y', strtotime($s['data'])) : ''; ?></h1>
        <p class="text-secondary mb-3"><?php echo $h($s['organo']); ?> · <?php echo ui_stato_colore(STATI_VERBALE[$s['verbale_stato']][1], STATI_VERBALE[$s['verbale_stato']][0]); ?></p>
        <div class="row g-3">
            <div class="col-lg-5">
                <div class="alert alert-info small"><i class="fa fa-circle-info me-1" aria-hidden="true"></i>Firma richiesta: <strong><?php echo $h($chi); ?></strong>, in formato <strong>PAdES</strong> (firma dentro il PDF). Il formato CAdES (.p7m) non è accettato.</div>
                <?php echo $usign_html; ?>
                <form method="POST" enctype="multipart/form-data" class="card border-0 shadow-sm"><div class="card-body">
                    <?php csrf_field(); ?>
                    <h2 class="h6 fw-bold"><i class="fa fa-upload me-1" aria-hidden="true"></i><?php echo $usign_pulsanti ? 'Oppure: carica il PDF firmato' : 'Scarica, firma e ricarica'; ?></h2>
                    <ol class="small ps-3 mb-2"><li><a href="firma_verbale.php?t=<?php echo $h(urlencode($tok)); ?>&amp;pdf=1&amp;scarica=1">Scarica il PDF</a> del verbale.</li>
                        <li>Firmalo con il tuo strumento di firma (es. ArubaSign, Dike, Acrobat) scegliendo <strong>PAdES</strong> (PDF), non CAdES (.p7m).</li><li>Carica qui il PDF firmato, senza modificarlo.</li></ol>
                    <input type="file" name="pdf_firmato" class="form-control form-control-sm mb-2" accept=".pdf,application/pdf" required aria-label="PDF firmato in PAdES" data-pdf-firmato="firmato"><script src="assets/js/controllo-pdf-firmato.js" defer></script>
                    <button type="submit" name="carica" value="1" class="btn btn-primary fw-bold">Carica il PDF firmato</button>
                </div></form>
            </div>
            <div class="col-lg-7">
                <div class="card border-0 shadow-sm"><div class="card-body p-1">
                    <iframe src="firma_verbale.php?t=<?php echo $h(urlencode($tok)); ?>&amp;pdf=1" title="Verbale in PDF" style="width:100%;height:720px;border:0;"></iframe>
                </div></div>
            </div>
        </div>
    <?php endif; ?>
</div>
<?php require_once 'footer.php'; ?>
