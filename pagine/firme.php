<?php
// =========================================================================
// Da firmare: la scrivania delle firme. Tutti i documenti che aspettano la firma della persona collegata (pratiche, convenzioni FSL e di tesi, lettere
// di tutorato, verbali) in un elenco solo, con l'anteprima del PDF a fianco. Le pagine di firma di ogni modulo restano: «Firma» porta lì.
// Logica in App\Firme\ScrivaniaFirme; qui solo il disegno. Si arriva da area_personale.php, dal Cruscotto del Direttore e dalla barra.
// Firma remota U-Sign (pulsanti e riquadro delle richieste): App\Firme\AzioniFirmaRemota. «Firma qui» (riquadro di Cineca nel portale): inc/firma_qui_vista.php.
// =========================================================================
ini_set('display_errors', 0);
ini_set('log_errors', 1);
error_reporting(E_ALL);

require_once dirname(__DIR__) . '/middleware.php';
require_once dirname(__DIR__) . '/inc/firma_qui_vista.php';

$h = static fn ($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
// Firma con U-Sign: all'apertura si chiede com'è andata alle richieste aperte, prima di leggere l'elenco
$usign_fi = null;
$registrati_fi = null;
try {
    $usign_fi = \App\Core\App::per($conn)->get(\App\Firme\AzioniFirmaRemota::class);
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') $registrati_fi = $usign_fi->apertura((array) ($user_info ?? []));
    if ($registrati_fi !== null) da_fare_aggiorna();
} catch (\Throwable $e_us) { error_log('[Firme] U-Sign non disponibile: ' . $e_us->getMessage()); }

$scrivania_fi = null;
$documenti_fi = [];
try {
    $scrivania_fi = \App\Core\App::per($conn)->get(\App\Firme\ScrivaniaFirme::class);
    $documenti_fi = $scrivania_fi->documenti($user_info ?? null);
} catch (\Throwable $e_fi) { error_log('[Firme] non disponibili: ' . $e_fi->getMessage()); }

// Pulsanti della firma con U-Sign: si fa e si torna alla pagina con il messaggio
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && (isset($_POST['usign_riga']) || isset($_POST['usign_qui_riga']) || str_starts_with((string) ($_POST['azione'] ?? ''), 'usign_'))) {
    csrf_verify($_POST['csrf_token'] ?? '');
    $esito_us = ['tipo' => 'warning', 'messaggio' => 'La firma con U-Sign non è disponibile in questo momento.', 'link' => ''];
    try {
        // il pulsante di una riga sta nello stesso modulo dello ZIP: vale lui, non il campo nascosto «azione»
        $azione_us = isset($_POST['usign_riga']) ? \App\Firme\AzioniFirmaRemota::AVVIA : (isset($_POST['usign_qui_riga']) ? \App\Firme\AzioniFirmaRemota::QUI : (string) $_POST['azione']);
        if ($usign_fi) $esito_us = $usign_fi->esegui($azione_us, $_POST, (array) ($user_info ?? []), $documenti_fi);
    } catch (\Throwable $e_us2) { error_log('[Firme] U-Sign: ' . $e_us2->getMessage()); }
    $scrivania_us = (string) ($_GET['tipo'] ?? '');
    $scrivania_us = 'firme.php' . (preg_match('/^[a-z_]+$/', $scrivania_us) ? '?tipo=' . $scrivania_us : '');
    // Dalle pagine del link email (lettera di tutorato, verbale, pratica) arriva «torna»: alla fine si torna lì
    $pagina_us = \App\Firme\AzioniFirmaRemota::tornaValido(is_string($_POST['torna'] ?? null) ? $_POST['torna'] : '') ?? '';
    $torna_us = $pagina_us !== '' ? $pagina_us : $scrivania_us;
    // «Firma qui»: la risposta è la schermata stessa, senza rimando (il token sta solo lì). Solo questa pagina ammette il server di U-Sign
    if (isset($esito_us['schermata'])) {
        header('Content-Security-Policy: ' . csp_intestazione([$esito_us['schermata']['origine']]));
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        $page_cfg['titolo'] = 'Firma qui';
        require_once 'header.php';
        echo ui_tema_script() . firma_qui_vista($esito_us['schermata'], $scrivania_us, $esito_us['messaggio'], $pagina_us);
        require_once 'footer.php';
        exit;
    }
    if (($esito_us['tipo'] === 'success') && ($azione_us ?? '') === \App\Firme\AzioniFirmaRemota::QUI_FATTO) da_fare_aggiorna();
    $altro_us = null;
    if ($esito_us['link'] !== '') {
        $altro_us = '<div class="text-center"><a class="btn btn-sm btn-danger fw-bold" href="' . $h($esito_us['link']) . '" target="_blank" rel="noopener"><i class="fa fa-arrow-up-right-from-square me-1" aria-hidden="true"></i>Apri U-Sign</a></div>';
    } elseif (isset($esito_us['controlla'])) {
        $campi_us = [['azione', 'usign_qui_fatto'], ['processo', $esito_us['controlla']]];
        if ($pagina_us !== '') $campi_us[] = ['torna', $pagina_us];
        $altro_us = '<div class="d-flex justify-content-center">' . firma_qui_modulo($scrivania_us, $campi_us, 'Controlla di nuovo', 'btn-sm btn-danger fw-bold') . '</div>';
    }
    flash_set($esito_us['messaggio'], $esito_us['tipo'], $altro_us);
    vai_a($torna_us);
}

// Scarico dei documenti scelti in un file ZIP (da firmare sul proprio computer e ricaricare)
$errore_fi = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['azione'] ?? '') === 'zip') {
    csrf_verify($_POST['csrf_token'] ?? '');
    $scelti_fi = \App\Firme\PacchettoFirme::scelti($documenti_fi, array_map('strval', (array) ($_POST['scelti'] ?? [])));
    if (!$scelti_fi) {
        $errore_fi = 'Seleziona almeno un documento da scaricare.';
    } else {
        $zip_fi = \App\Firme\PacchettoFirme::crea($scelti_fi);
        if ($zip_fi['percorso'] === null) {
            $errore_fi = 'I documenti scelti non hanno un PDF da scaricare: aprili uno alla volta dal pulsante «Firma».';
        } else {
            header('Content-Type: application/zip');
            header('Content-Disposition: attachment; filename="da_firmare_' . date('Ymd_His') . '.zip"');
            header('Content-Length: ' . filesize($zip_fi['percorso']));
            header('X-Content-Type-Options: nosniff');
            readfile($zip_fi['percorso']);
            \App\Core\File::togli($zip_fi['percorso']);
            exit;
        }
    }
}

// Ricarica dei PDF firmati (uno o più, anche in uno ZIP): ogni file si abbina al documento dal nome e si registra come nella pagina di firma
$esiti_fi = [];
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['azione'] ?? '') === 'carica') {
    csrf_verify($_POST['csrf_token'] ?? '');
    $caricati_fi = [];
    $up_fi = $_FILES['firmati'] ?? null;
    foreach ((array) ($up_fi['name'] ?? []) as $k_fi => $nome_fi) {
        if (($up_fi['error'][$k_fi] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && is_uploaded_file((string) $up_fi['tmp_name'][$k_fi])) {
            $caricati_fi[] = ['nome' => (string) $nome_fi, 'percorso' => (string) $up_fi['tmp_name'][$k_fi]];
        }
    }
    if (!$caricati_fi) {
        $errore_fi = 'Scegli i PDF firmati (o lo ZIP) da caricare.';
    } else {
        $ric_fi = \App\Core\App::per($conn)->get(\App\Firme\RicaricaFirmati::class);
        $esiti_fi = $ric_fi->registra($documenti_fi, $ric_fi->espandi($caricati_fi), (int) ($user_info['id'] ?? 0));
        if (array_filter($esiti_fi, static fn ($e): bool => $e['ok'])) {
            // L'elenco si rilegge: i documenti firmati non aspettano più
            try { $documenti_fi = $scrivania_fi->documenti($user_info ?? null); } catch (\Throwable $e_fi2) { error_log('[Firme] rilettura: ' . $e_fi2->getMessage()); }
        }
    }
}

// Le firme e le conferme già date negli ultimi 12 mesi
$fatte_fi = [];
try { $fatte_fi = \App\Core\App::per($conn)->get(\App\Firme\StoricoFirme::class)->fatte($user_info ?? null); } catch (\Throwable $e_fa) { error_log('[Firme] storico non disponibile: ' . $e_fa->getMessage()); }

// Filtri per tipo di documento, con il loro conteggio
$etichette_fi = [];
$conteggi_fi = [];
foreach ($scrivania_fi ? $scrivania_fi->fonti() : [] as $f_fi) { $etichette_fi[$f_fi->tipo()] = $f_fi->etichetta(); }
foreach ($documenti_fi as $d_fi) { $conteggi_fi[$d_fi->tipo] = ($conteggi_fi[$d_fi->tipo] ?? 0) + 1; }
$filtro_fi = (string) ($_GET['tipo'] ?? '');
if (!isset($conteggi_fi[$filtro_fi])) $filtro_fi = '';
$visibili_fi = $filtro_fi === '' ? $documenti_fi : array_values(array_filter($documenti_fi, static fn ($d): bool => $d->tipo === $filtro_fi));
$totale_fi = count($documenti_fi);

// Firma con U-Sign: il riquadro delle richieste si vede sempre, i pulsanti solo a chi ha un certificato valido
$usign_riq = ['richieste' => [], 'inFirma' => [], 'aperte' => false, 'azioni' => false];
$usign_puo = false;
$qui_puo = false;
try {
    if ($usign_fi) {
        $usign_riq = $usign_fi->riquadro((array) ($user_info ?? []), $documenti_fi);
        $usign_puo = $documenti_fi && $usign_fi->puoAvviare((array) ($user_info ?? []));
        $qui_puo = $usign_puo && $usign_fi->puoFirmareQui((array) ($user_info ?? []));
    }
} catch (\Throwable $e_us3) { error_log('[Firme] richieste U-Sign: ' . $e_us3->getMessage()); }
$qui_fi = 'firme.php' . ($filtro_fi !== '' ? '?tipo=' . urlencode($filtro_fi) : '');

$page_cfg['titolo'] = 'Da firmare';
require_once 'header.php';
echo ui_tema_script();
?>
<style>
    .fi-anteprima { position: sticky; top: 1rem; }
    .fi-anteprima iframe { width: 100%; height: 78vh; border: 0; border-radius: 8px; background: #f1f5f9; }
    @media (max-width: 991.98px) { .fi-anteprima { display: none; } }
</style>
<div class="container my-4 ui-maxw-1200">
    <div class="d-flex flex-wrap align-items-start justify-content-between gap-2">
        <?php echo ui_intestazione('Da firmare', 'area_personale.php', 'Area personale', $totale_fi > 0 ? $totale_fi . ($totale_fi === 1 ? ' documento aspetta la tua firma' : ' documenti aspettano la tua firma') : ''); ?>
        <div class="d-print-none"><?php echo ui_tema_pulsante(); ?></div>
    </div>
    <?php echo flash_html(); ?>
    <?php if ($registrati_fi !== null): ?><div class="alert alert-success py-2" role="status"><i class="fa fa-circle-check me-1" aria-hidden="true"></i><?php echo $h($registrati_fi); ?></div><?php endif; ?>
    <?php if ($usign_riq['richieste']): ?>
        <section class="card border-0 shadow-sm mb-3 d-print-none" style="border-radius: 12px;" aria-labelledby="fi-usign"><div class="card-body">
            <h2 class="h6 fw-bold mb-2" id="fi-usign"><i class="fa fa-signature me-1" aria-hidden="true"></i>Le tue richieste di firma con U-Sign</h2>
            <?php foreach ($usign_riq['richieste'] as $r_us): ?>
                <div class="ui-riga-elenco">
                    <div class="small text-secondary">Richiesta del <?php echo $h($r_us['data']); ?></div>
                    <ul class="list-unstyled mb-1">
                        <?php foreach ($r_us['documenti'] as $d_us): ?>
                            <li><span class="fw-semibold"><?php echo $h($d_us['titolo']); ?></span>
                                <?php if ($d_us['messaggio'] !== ''): ?><span class="d-block small text-warning-emphasis"><?php echo $h($d_us['messaggio']); ?></span><?php endif; ?>
                                <?php if ($d_us['pagina'] !== ''): ?><a class="d-block small" href="<?php echo $h($d_us['pagina']); ?>">Apri la pagina del documento</a><?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                    <div class="small fw-semibold<?php echo $r_us['stato'] === 'aperto' ? '' : ' text-danger-emphasis'; ?>"><?php echo $h($r_us['testo']); ?></div>
                    <?php if ($r_us['nota'] !== ''): ?><div class="small text-secondary"><?php echo $h($r_us['nota']); ?></div><?php endif; ?>
                    <?php if ($r_us['stato'] === 'aperto' && $r_us['link'] === '' && !$r_us['qui']): ?><div class="small text-secondary">Apri U-Sign dal link dell'email che hai ricevuto.</div><?php endif; ?>
                    <?php if ($r_us['stato'] !== 'problema'): ?>
                        <form method="post" action="<?php echo $h($qui_fi); ?>" class="d-flex flex-wrap gap-2 mt-2">
                            <?php csrf_field(); ?>
                            <input type="hidden" name="processo" value="<?php echo $r_us['id']; ?>">
                            <?php if ($r_us['stato'] === 'aperto'): ?>
                                <?php if ($r_us['link'] !== ''): ?><a class="btn btn-sm btn-danger fw-bold" href="<?php echo $h($r_us['link']); ?>" target="_blank" rel="noopener">Apri U-Sign</a><?php endif; ?>
                                <?php if ($usign_riq['azioni']): ?>
                                    <?php if ($r_us['continua']): ?><button type="submit" name="azione" value="usign_qui_riprendi" class="btn btn-sm btn-danger fw-bold">Continua la firma</button><?php endif; ?>
                                    <?php if (!$r_us['qui']): ?><button type="submit" name="azione" value="usign_aggiorna" class="btn btn-sm btn-outline-danger fw-bold">Ho firmato, aggiorna</button><?php endif; ?>
                                    <button type="submit" name="azione" value="usign_annulla" class="btn btn-sm btn-outline-secondary" data-conferma="Annullare la richiesta di firma? Si cancella anche su U-Sign; i documenti restano da firmare." data-conferma-pulsante="Sì, annulla la richiesta">Annulla</button>
                                <?php endif; ?>
                            <?php elseif ($usign_riq['azioni']): ?>
                                <button type="submit" name="azione" value="usign_annulla" class="btn btn-sm btn-outline-secondary">Annulla la richiesta</button>
                            <?php endif; ?>
                        </form>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div></section>
    <?php endif; ?>
    <?php if (!$documenti_fi): ?>
        <?php echo ui_vuoto('fa-circle-check', 'Non hai documenti da firmare', 'Quando un documento aspetta la tua firma (una pratica, una convenzione, una lettera di tutorato, un verbale) compare qui, con l\'anteprima e il pulsante per firmarlo.', 'area_personale.php', 'Torna all\'area personale', '#0f766e'); ?>
    <?php else: ?>
        <div class="d-flex flex-wrap gap-2 mb-3 d-print-none" aria-label="Filtra per tipo di documento">
            <a href="firme.php" class="btn btn-sm <?php echo $filtro_fi === '' ? 'btn-danger' : 'btn-outline-danger'; ?> fw-bold">Tutti <span class="ui-badge-rosso ms-1"><?php echo $totale_fi; ?></span></a>
            <?php foreach ($conteggi_fi as $tipo_fi => $n_fi): ?>
                <a href="firme.php?tipo=<?php echo urlencode($tipo_fi); ?>" class="btn btn-sm <?php echo $filtro_fi === $tipo_fi ? 'btn-danger' : 'btn-outline-danger'; ?> fw-bold"><?php echo $h($etichette_fi[$tipo_fi] ?? $tipo_fi); ?> <span class="ui-badge-rosso ms-1"><?php echo $n_fi; ?></span></a>
            <?php endforeach; ?>
        </div>
        <?php if ($esiti_fi): $ok_fi = count(array_filter($esiti_fi, static fn ($e): bool => $e['ok'])); ?>
            <div class="card border-0 shadow-sm mb-3" style="border-radius: 12px;"><div class="card-body">
                <h2 class="h6 fw-bold mb-2"><?php echo $ok_fi; ?> su <?php echo count($esiti_fi); ?> firme registrate</h2>
                <?php foreach ($esiti_fi as $e_fi): ?>
                    <div class="fi-riga ui-riga-elenco small"><i class="fa <?php echo $e_fi['ok'] ? 'fa-circle-check text-success' : 'fa-circle-xmark text-danger'; ?> me-1" aria-hidden="true"></i><strong><?php echo $h($e_fi['file']); ?></strong><?php echo $e_fi['titolo'] !== '' ? ' · ' . $h($e_fi['titolo']) : ''; ?><span class="d-block text-secondary"><?php echo $h($e_fi['messaggio']); ?></span></div>
                <?php endforeach; ?>
            </div></div>
        <?php endif; ?>
        <?php if ($errore_fi !== ''): ?><div class="alert alert-warning py-2"><?php echo $h($errore_fi); ?></div><?php endif; ?>
        <div class="row g-3">
            <div class="col-lg-6">
                <form method="post" action="firme.php<?php echo $filtro_fi !== '' ? '?tipo=' . urlencode($filtro_fi) : ''; ?>">
                <?php csrf_field(); ?>
                <input type="hidden" name="azione" value="zip">
                <div class="d-flex flex-wrap align-items-center gap-2 mb-2 d-print-none">
                    <label class="small fw-semibold mb-0"><input type="checkbox" class="form-check-input me-1" id="fi-tutti"> Seleziona tutti</label>
                    <button type="submit" data-risponde-file class="btn btn-sm btn-outline-danger fw-bold ms-auto" title="Un PDF per documento, da firmare sul tuo computer"><i class="fa fa-file-zipper me-1" aria-hidden="true"></i>Scarica i selezionati (ZIP)</button>
                    <?php if ($qui_puo): ?>
                        <button type="submit" name="azione" value="usign_qui" class="btn btn-sm btn-danger fw-bold" title="Una sola firma con OTP per tutti i documenti selezionati, senza lasciare il portale"><i class="fa fa-signature me-1" aria-hidden="true"></i>Firma qui</button>
                        <button type="submit" name="azione" value="usign_avvia" class="btn btn-sm btn-outline-secondary">oppure firma sul sito di U-Sign</button>
                    <?php elseif ($usign_puo): ?><button type="submit" name="azione" value="usign_avvia" class="btn btn-sm btn-danger fw-bold" title="Una sola firma con OTP per tutti i documenti selezionati"><i class="fa fa-signature me-1" aria-hidden="true"></i>Firma con U-Sign</button><?php endif; ?>
                </div>
                <div class="card border-0 shadow-sm" style="border-radius: 12px;"><div class="card-body">
                    <?php foreach ($visibili_fi as $d_fi): $in_us = isset($usign_riq['inFirma'][$d_fi->tipo . ':' . $d_fi->id]); ?>
                        <div class="fi-riga ui-riga-elenco" id="fi-<?php echo $h($d_fi->tipo . '-' . $d_fi->id); ?>">
                            <div class="d-flex align-items-start justify-content-between gap-2">
                                <input type="checkbox" class="form-check-input mt-1 fi-sel" name="scelti[]" value="<?php echo $h($d_fi->tipo . ':' . $d_fi->id); ?>" aria-label="Seleziona <?php echo $h($d_fi->titolo); ?>"<?php echo $d_fi->percorso === null ? ' disabled' : ''; ?>>
                                <div class="flex-grow-1">
                                    <span class="fw-semibold"><?php echo $h($d_fi->titolo); ?></span><?php if ($d_fi->giorni >= \App\Portale\DaFarePersona::GIORNI_FERMA): ?> <span class="badge text-bg-danger"><?php echo $d_fi->giorni; ?> giorni</span><?php elseif ($d_fi->giorni > 0): ?> <span class="badge text-bg-light border"><?php echo $d_fi->giorni; ?> g</span><?php endif; ?><?php if ($in_us): ?> <span class="badge text-bg-info">In firma su U-Sign</span><?php endif; ?>
                                    <span class="d-block small text-secondary"><?php echo $h($d_fi->dettaglio); ?></span>
                                </div>
                                <div class="d-flex flex-wrap gap-1 justify-content-end text-nowrap">
                                    <?php if ($d_fi->percorso !== null): ?>
                                        <button type="button" class="btn btn-sm btn-outline-secondary fi-vedi d-none d-lg-inline-block" data-src="<?php echo $h($d_fi->linkPdf()); ?>" data-riga="fi-<?php echo $h($d_fi->tipo . '-' . $d_fi->id); ?>">Anteprima</button>
                                        <a class="btn btn-sm btn-outline-secondary d-lg-none" href="<?php echo $h($d_fi->linkPdf()); ?>" target="_blank" rel="noopener">PDF</a>
                                    <?php endif; ?>
                                    <?php if ($usign_puo && !$in_us && $d_fi->percorso !== null && $d_fi->registra !== null): ?>
                                        <?php if ($qui_puo): ?>
                                            <?php // sulla riga solo «Firma qui»: la firma sul sito di U-Sign resta nella barra sopra, per i documenti selezionati (righe meno affollate) ?>
                                            <button type="submit" name="usign_qui_riga" value="<?php echo $h($d_fi->tipo . ':' . $d_fi->id); ?>" class="btn btn-sm btn-danger fw-bold">Firma qui</button>
                                        <?php else: ?>
                                        <button type="submit" name="usign_riga" value="<?php echo $h($d_fi->tipo . ':' . $d_fi->id); ?>" class="btn btn-sm btn-outline-danger fw-bold">Firma con U-Sign</button>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                    <a class="btn btn-sm <?php echo $qui_puo ? 'btn-outline-secondary' : 'btn-danger'; ?> fw-bold" href="<?php echo $h($d_fi->linkFirma); ?>">Firma <i class="fa fa-arrow-right ms-1" aria-hidden="true"></i></a>
                                </div>
                            </div>
                            <?php if ($d_fi->percorso === null): ?><div class="small text-warning-emphasis mt-1"><i class="fa fa-triangle-exclamation me-1" aria-hidden="true"></i>Il PDF non è disponibile: apri la pagina di firma per i dettagli.</div><?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div></div>
                </form>
                <form method="post" action="firme.php" enctype="multipart/form-data" class="card border-0 shadow-sm mt-3 d-print-none" style="border-radius: 12px;"><div class="card-body">
                    <?php csrf_field(); ?>
                    <input type="hidden" name="azione" value="carica">
                    <h2 class="h6 fw-bold mb-1"><i class="fa fa-upload me-1" aria-hidden="true"></i>Carica i firmati</h2>
                    <p class="small text-secondary mb-2">Dopo aver firmato i PDF sul tuo computer (firma PAdES), caricali qui: uno per uno, tanti insieme o in uno ZIP. Tieni i nomi originali (puoi aggiungere un suffisso come «_signed»): il portale li abbina da solo ai documenti e controlla che siano gli stessi PDF con la tua firma in più.</p>
                    <div class="d-flex flex-wrap gap-2"><input aria-label="Firmati" type="file" name="firmati[]" class="form-control form-control-sm" style="max-width: 320px;" accept=".pdf,.zip,application/pdf,application/zip" multiple required>
                        <button type="submit" class="btn btn-sm btn-danger fw-bold">Carica e registra</button></div>
                </div></form>
                <p class="small text-secondary mt-2 mb-0">«Firma» apre la pagina del documento, dove puoi scaricare il PDF, firmarlo sul tuo computer e ricaricarlo (oppure usa «<?php echo $qui_puo ? 'Firma qui' : 'Firma con U-Sign'; ?>» da qui); con «Scarica i selezionati» ne prendi più d'uno in un solo ZIP, con i nomi che servono per ricaricarli. I più fermi stanno in alto.</p>
            </div>
            <div class="col-lg-6">
                <div class="fi-anteprima card border-0 shadow-sm" style="border-radius: 12px;"><div class="card-body">
                    <div class="small fw-bold mb-2"><i class="fa fa-eye me-1" aria-hidden="true"></i>Anteprima</div>
                    <p id="fi-vuoto" class="small text-secondary mb-0">Scegli «Anteprima» su un documento per vederlo qui, senza uscire dall'elenco.</p>
                    <iframe id="fi-frame" title="Anteprima del documento" hidden></iframe>
                </div></div>
            </div>
        </div>
        <script nonce="<?php echo csp_nonce(); ?>">
        (function () {
            var tutti = document.getElementById('fi-tutti');
            if (tutti) tutti.addEventListener('change', function () { document.querySelectorAll('.fi-sel:not(:disabled)').forEach(function (c) { c.checked = tutti.checked; }); });
            var frame = document.getElementById('fi-frame'), vuoto = document.getElementById('fi-vuoto');
            document.querySelectorAll('.fi-vedi').forEach(function (b) {
                b.addEventListener('click', function () {
                    document.querySelectorAll('.fi-riga.attiva').forEach(function (r) { r.classList.remove('attiva'); });
                    document.getElementById(b.getAttribute('data-riga')).classList.add('attiva');
                    frame.src = b.getAttribute('data-src'); frame.hidden = false; vuoto.hidden = true;
                });
            });
        })();
        </script>
    <?php endif; ?>
    <?php if ($fatte_fi): ?>
        <details class="card border-0 shadow-sm mt-4 d-print-none" style="border-radius: 12px;" id="fi-fatte"<?php echo !$documenti_fi ? ' open' : ''; ?>><summary class="card-body fw-bold" style="cursor:pointer;"><i class="fa fa-clock-rotate-left me-1" aria-hidden="true"></i>Fatte negli ultimi <?php echo \App\Firme\StoricoFirme::MESI; ?> mesi <span class="badge text-bg-secondary"><?php echo count($fatte_fi); ?></span></summary>
            <div class="card-body pt-0">
                <?php foreach ($fatte_fi as $f_fa): ?>
                    <div class="fi-riga ui-riga-elenco d-flex flex-wrap justify-content-between gap-2">
                        <div><span class="fw-semibold"><?php echo $h($f_fa['titolo']); ?></span><span class="d-block small text-secondary"><?php echo $h($f_fa['dettaglio']); ?></span></div>
                        <span class="small text-secondary text-nowrap"><?php echo $h(date('d/m/Y H:i', (int) strtotime($f_fa['quando']))); ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
        </details>
    <?php endif; ?>
</div>

<?php if ($usign_riq['aperte'] && $usign_riq['azioni']): ?>
<script nonce="<?php echo csp_nonce(); ?>">
(function () {
    // Tornando sulla scheda dopo aver firmato su U-Sign la pagina si ricarica (una volta, e non prima di 15 secondi dall'apertura) e controlla da sé
    var aperta = Date.now(), fatto = false;
    document.addEventListener('visibilitychange', function () {
        if (fatto || document.visibilityState !== 'visible' || Date.now() - aperta < 15000) return;
        var file = document.querySelector('input[name="firmati[]"]');
        if (file && file.value) return; // non si perdono i file già scelti per la ricarica
        fatto = true;
        window.location.replace(<?php echo json_encode($qui_fi, JSON_HEX_TAG | JSON_HEX_AMP); ?>);
    });
})();
</script>
<?php endif; ?>

<?php echo ui_barra_telefono(); require_once 'footer.php'; ?>
