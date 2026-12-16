<?php
// =========================================================================
// Area personale: il cruscotto. Una tessera per argomento (pratiche, eventi, tutorato, assistenza…) con le novità in evidenza; ogni tessera porta alla
// pagina dell'argomento. Le tessere e il loro ordine dipendono dai profili della persona e li sceglie l'amministratore (Sito > Area personale).
// Le pagine: miei_eventi.php (eventi, attestati, sondaggi, aule), profilo.php, il_mio_tutorato.php.
// Autenticazione e dati utente: middleware.php ($u_id, $u_ruolo, $is_full_admin, $user_info, $u_email_sql).
// =========================================================================
ini_set('display_errors', 0);
ini_set('log_errors', 1);
error_reporting(E_ALL);

require_once dirname(__DIR__) . '/middleware.php';

// I vecchi indirizzi (link nelle email già inviate, segnalibri) ora sono in miei_eventi.php
if (isset($_GET['conferma_posto']) || isset($_GET['cancella_prenotazione'])) {
    header('Location: miei_eventi.php?' . http_build_query(array_intersect_key($_GET, ['conferma_posto' => 1, 'cancella_prenotazione' => 1, 'csrf' => 1])));
    exit;
}

// La pagina chiede più volte gli stessi uffici e la stessa Direzione (tessere, «Da fare», profili): si leggono una volta per richiesta.
\App\Core\App::per($conn)->get(\App\Uffici\Direzione::class)->memorizzaLetture();
// Profili della persona (studente, docente, direttore…) e riquadri da mostrare: li sceglie l'amministratore dal pannello (Sito > Area personale).
// Con più profili si può restringere con ?p=; l'amministratore può «vedere come» un profilo con ?come= (solo per guardare, non cambia nulla).
$profili_persona = \App\Core\App::per($conn)->get(\App\Portale\Area\ProfiliPersona::class)->di($user_info ?? null);
$vedi_come = (!empty($is_full_admin) && isset($_GET['come']) && isset(\App\Portale\Area\Profili::NOMI[$_GET['come']])) ? (string)$_GET['come'] : null;
// Il filtro «Tutto / Studente / Docente…» ricorda l'ultima scelta (in sessione) e la riapplica quando si torna all'area senza ?p= (regole in App\Portale\Area\FiltroProfilo)
$scelta_profilo = \App\Portale\Area\FiltroProfilo::scegli($profili_persona, isset($_GET['p']) ? (string)$_GET['p'] : null, isset($_SESSION['area_profilo']) ? (string)$_SESSION['area_profilo'] : null);
if ($scelta_profilo['salva'] !== null) $_SESSION['area_profilo'] = $scelta_profilo['salva'];
$solo_profilo = $scelta_profilo['scelto'];
$profili_mostrati = $vedi_come !== null ? [$vedi_come] : ($solo_profilo !== null ? [$solo_profilo] : $profili_persona);
$riquadri = [];
$pagamenti_tutorato_attivi = false;
try {
    $riq_repo = \App\Core\App::per($conn)->get(\App\Portale\Area\RiquadriRepository::class);
    $riquadri = $riq_repo->perProfili($profili_mostrati);
    foreach ($riq_repo->tutti() as $r_tp) if ($r_tp['chiave'] === 'tutorato_pagamenti' && $r_tp['attivo']) $pagamenti_tutorato_attivi = true;
} catch (\Throwable $e_riq) { error_log('[Area personale] riquadri non disponibili: ' . $e_riq->getMessage()); }

// «Da fare per te» si legge una volta sola: serve a «Il prossimo passo» in cima, al riquadro «Da fare per te» e al numero della barra del telefono.
// Guardando l'area «come» un profilo non c'è «Il prossimo passo» (sarebbe il mio, non quello del profilo).
$da_fare_gr = null;
$prossimo_passo = null;
if ($vedi_come === null) {
    try {
        $da_fare_gr = \App\Core\App::per($conn)->get(\App\Portale\DaFarePersona::class)->gruppi($user_info ?? null);
        $prossimo_passo = \App\Portale\ProssimaCosa::tessera($da_fare_gr, date('Y-m-d'));
    } catch (\Throwable $e_pp) { error_log('[Area personale] il prossimo passo non è disponibile: ' . $e_pp->getMessage()); }
}

require_once dirname(__DIR__) . '/inc/area/_tessera.php';
$page_cfg['titolo'] = 'Area personale';
require_once 'header.php';
echo ui_tema_script();
?>

<div class="container my-4 ui-maxw-1040">

    <!-- INTESTAZIONE: chi sei e con quali profili (i numeri e lo scanner stanno nella parte degli eventi) -->
    <?php
    $pers_ap = !empty($user_info['persona_id']) ? persona_ateneo($conn, $user_info['persona_id']) : null;
    $voci_ap = [];
    if ($pers_ap) foreach ([GRUPPI_PERSONALE[$pers_ap['gruppo']] ?? '', $pers_ap['ruolo'], $pers_ap['struttura']] as $v_ap) { $v_ap = trim((string)$v_ap); if ($v_ap !== '') $voci_ap[mb_strtolower($v_ap)] = $v_ap; }
    $matr_ap = (string)($user_info['matricola_studente'] ?: ($user_info['matricola_dipendente'] ?? ''));
    $iniziali_ap = mb_strtoupper(mb_substr((string)$user_info['nome'], 0, 1) . mb_substr((string)$user_info['cognome'], 0, 1));
    ?>
    <div class="ui-testata mb-4">
        <div class="ui-avatar" aria-hidden="true"><?php echo htmlspecialchars($iniziali_ap !== '' ? $iniziali_ap : '?'); ?></div>
        <div class="flex-grow-1 ui-minw-0">
            <div class="ui-etichetta">Area personale</div>
            <h1 class="ui-nome"><?php echo htmlspecialchars($user_info['nome'] . ' ' . $user_info['cognome']); ?></h1>
            <?php if ($voci_ap || $matr_ap !== ''): ?>
                <div class="small text-secondary mt-1">
                    <?php if ($voci_ap): ?><i class="fa fa-address-book me-1" aria-hidden="true"></i><?php echo htmlspecialchars(implode(' · ', $voci_ap)); ?><?php endif; ?>
                    <?php if ($matr_ap !== ''): ?><span class="ms-2 text-nowrap">Matricola <span class="font-monospace"><?php echo htmlspecialchars($matr_ap); ?></span></span><?php endif; ?>
                </div>
            <?php endif; ?>
            <div class="d-flex flex-wrap gap-2 mt-2" aria-label="I tuoi profili">
                <?php foreach ($profili_mostrati as $p_h): ?>
                    <span class="ui-chip"><i class="fa <?php echo \App\Portale\Area\Profili::ICONE[$p_h]; ?> me-1" aria-hidden="true"></i><?php echo htmlspecialchars(\App\Portale\Area\Profili::NOMI[$p_h]); ?></span>
                <?php endforeach; ?>
            </div>
        </div>
        <div class="align-self-start d-print-none d-flex flex-column gap-2 align-items-end"><?php echo ui_tema_pulsante(); ?><button type="button" class="ui-tema-btn" data-installa-app hidden data-on-click="installaApp"><i class="fa fa-mobile-screen" aria-hidden="true"></i><span>Installa l'app</span></button></div>
    </div>

    <?php if ($vedi_come !== null): ?>
        <div class="alert alert-info d-flex flex-wrap align-items-center gap-2 py-2 shadow-sm">
            <i class="fa fa-eye" aria-hidden="true"></i>
            <span>Stai guardando l'area personale come <strong><?php echo htmlspecialchars(\App\Portale\Area\Profili::NOMI[$vedi_come]); ?></strong>: è solo un'anteprima: «Il mio lavoro» non compare perché dipende da cosa gestisce ogni persona; le altre tessere mostrano i tuoi dati.</span>
            <a href="area_personale.php" class="btn btn-sm btn-outline-primary fw-bold ms-auto">Torna alla mia</a>
            <a href="admin/area_personale.php?profilo=<?php echo urlencode($vedi_come); ?>" class="btn btn-sm btn-outline-secondary fw-bold">Cambia i riquadri</a>
        </div>
    <?php elseif (count($profili_persona) > 1): ?>
        <nav class="d-flex flex-wrap gap-2 mb-3" aria-label="Scegli il profilo">
            <a href="area_personale.php?p=<?php echo \App\Portale\Area\FiltroProfilo::TUTTO; ?>" class="btn btn-sm rounded-pill fw-bold <?php echo $solo_profilo === null ? 'btn-primary' : 'btn-outline-primary'; ?>"<?php echo $solo_profilo === null ? ' aria-current="true"' : ''; ?>>Tutto</a>
            <?php foreach ($profili_persona as $p_f): ?>
                <a href="area_personale.php?p=<?php echo urlencode($p_f); ?>" class="btn btn-sm rounded-pill fw-bold <?php echo $solo_profilo === $p_f ? 'btn-primary' : 'btn-outline-primary'; ?>"<?php echo $solo_profilo === $p_f ? ' aria-current="true"' : ''; ?>><i class="fa <?php echo \App\Portale\Area\Profili::ICONE[$p_f]; ?> me-1" aria-hidden="true"></i><?php echo htmlspecialchars(\App\Portale\Area\Profili::NOMI[$p_f]); ?></a>
            <?php endforeach; ?>
        </nav>
    <?php endif; ?>
    <?php if (!empty($is_full_admin) && $vedi_come === null): ?>
        <div class="small text-secondary mb-3"><i class="fa fa-eye me-1" aria-hidden="true"></i>Da amministratore puoi vedere l'area come:
            <?php foreach (\App\Portale\Area\Profili::NOMI as $k_v => $n_v): ?><a href="area_personale.php?come=<?php echo urlencode($k_v); ?>" class="ms-1 fw-semibold"><?php echo htmlspecialchars($n_v); ?></a><?php endforeach; ?>
            · <a href="admin/area_personale.php" class="fw-semibold">Gestisci i riquadri</a></div>
    <?php endif; ?>

    <?php // Dopo un'azione di «Fai subito» (?lavoro=1) il messaggio lo stampa il riquadro «Il mio lavoro», dove si torna
    $avviso_nel_lavoro = isset($_GET['lavoro']) && $vedi_come === null && in_array('lavoro', array_column($riquadri, 'chiave'), true);
    if (!$avviso_nel_lavoro) echo flash_html(); ?>

    <?php // Email scelta a mano e mai confermata: non dà compiti, firme e prenotazioni «per email»; l'avviso dice cosa manca e porta a confermarla
    if ($vedi_come === null) echo \App\Core\App::get(\App\Portale\Vista\AvvisoEmail::class)->per($user_info, 'profilo.php#email'); ?>

    <?php if ($vedi_come === null && trim((string)($user_info['email'] ?? '')) === ''): ?>
        <div class="alert alert-warning d-flex flex-wrap align-items-center gap-2" role="alert">
            <i class="fa fa-envelope" aria-hidden="true"></i>
            <div class="flex-grow-1"><strong>Aggiungi la tua email.</strong> Il portale non ne ha una per te: senza, non ti arrivano conferme di prenotazione, promemoria, avvisi sulle pratiche e firme da fare.</div>
            <a class="btn btn-sm btn-dark fw-bold" href="profilo.php#email">Aggiungila ora</a>
        </div>
    <?php endif; ?>

    <?php if ($vedi_come === null) include dirname(__DIR__) . '/inc/push_invito.php'; // «Ricevi le notifiche su questo dispositivo» ?>
    <?php if ($vedi_come === null) include dirname(__DIR__) . '/inc/ricorda_invito.php'; // «Resta collegato su questo telefono» (nell'app e nel browser del telefono) ?>

    <?php // «Il prossimo passo»: una sola tessera grande con la cosa più urgente, prima delle icone
    if ($prossimo_passo !== null) echo ui_prossimo_passo($prossimo_passo); ?>

    <?php if (!$riquadri): ?>
        <div class="alert alert-light border text-secondary">Per ora non c'è niente da mostrare qui.</div>
    <?php endif; ?>
    <?php
    // I riquadri della persona, nell'ordine scelto dal pannello (Sito > Area personale): quelli di sistema stanno in inc/area/<chiave>.php,
    // quelli scritti dall'amministratore (e le schede) li disegna inc/area/_generico.php. Ognuno stampa una colonna della griglia.
    // Le icone di servizio (assistenza, messaggi, calendario, profilo…) vanno in alto, tre per riga; poi «Da fare per te», le righe del lavoro e le altre tessere.
    $html_icone = '';
    $html_tessere = '';
    foreach ($riquadri as $riq) {
        // Guardando l'area «come» un profilo, «Il mio lavoro» seguirebbe i permessi dell'amministratore (tutte le postazioni): non è ciò che vede quel profilo, quindi si salta
        if ($vedi_come !== null && $riq['tipo'] === \App\Portale\Area\CatalogoRiquadri::SPECIALE && $riq['chiave'] === 'lavoro') continue;
        ob_start();
        if ($riq['tipo'] === \App\Portale\Area\CatalogoRiquadri::SPECIALE) {
            $file_riq = dirname(__DIR__) . '/inc/area/' . $riq['chiave'] . '.php';
            if (is_file($file_riq)) include $file_riq;
        } else {
            include dirname(__DIR__) . '/inc/area/_generico.php';
        }
        $pezzo = (string)ob_get_clean();
        if ($riq['tipo'] === \App\Portale\Area\CatalogoRiquadri::SPECIALE && \App\Portale\Area\CatalogoRiquadri::eIcona((string)$riq['chiave'])) $html_icone .= $pezzo;
        else $html_tessere .= $pezzo;
    }
    // Le tessere senza niente da mostrare (data-vuota) si nascondono; in fondo «Mostra anche le sezioni vuote» le rimette (la scelta resta nel browser)
    $ci_sono_vuote = str_contains($html_icone . $html_tessere, 'data-vuota="1"');
    ?>
    <div id="areaTessere" class="area-solo-piene">
    <?php if ($html_icone !== '') echo '<div class="row g-2 mb-4">' . $html_icone . '</div>'; ?>
    <div class="row g-3 mb-4">
    <?php echo $html_tessere; ?>
    </div>
    </div>
    <?php if ($ci_sono_vuote): ?>
        <div class="text-center mb-4 d-print-none"><button type="button" class="btn btn-sm btn-outline-secondary" id="areaVuoteBtn" aria-pressed="false" aria-controls="areaTessere"><i class="fa fa-eye me-1" aria-hidden="true"></i><span>Mostra anche le sezioni vuote</span></button></div>
        <script nonce="<?php echo csp_nonce(); ?>">
        (function () {
            var c = document.getElementById('areaTessere'), b = document.getElementById('areaVuoteBtn');
            if (!c || !b) return;
            function applica(mostra) {
                c.classList.toggle('area-solo-piene', !mostra);
                b.setAttribute('aria-pressed', mostra ? 'true' : 'false');
                b.querySelector('span').textContent = mostra ? 'Nascondi le sezioni vuote' : 'Mostra anche le sezioni vuote';
            }
            var mostra = false;
            try { mostra = localStorage.getItem('area_mostra_vuote') === '1'; } catch (e) {}
            applica(mostra);
            b.addEventListener('click', function () {
                mostra = !mostra;
                try { localStorage.setItem('area_mostra_vuote', mostra ? '1' : '0'); } catch (e) {}
                applica(mostra);
            });
        })();
        </script>
    <?php endif; ?>
</div>

<?php
// I numeri della barra del telefono (e delle pagine figlie, che non rifanno le letture): da fare e messaggi da leggere restano in sessione per qualche minuto
if ($vedi_come === null) {
    $href_msg_ap = (isset($msg_perm) && ($msg_perm['aree'] || $msg_perm['fsl_convenzioni'] || $msg_perm['assistenza'])) ? 'admin/messaggi.php' : 'miei_eventi.php';
    $n_msg_ap = $href_msg_ap === 'admin/messaggi.php' ? (int)($msg_n ?? 0) : (int)($GLOBALS['area_n_messaggi_prenotazioni'] ?? 0);
    \App\Portale\Area\BarraTelefono::memorizza($_SESSION, $da_fare_gr ? \App\Portale\DaFarePersona::totale($da_fare_gr) : 0, $n_msg_ap, $href_msg_ap, time());
}
echo ui_barra_telefono(); ?>
<style>
/* Misure usate solo in questa pagina */
.ui-maxw-1040 { max-width: 1040px; }
</style>
<?php require_once 'footer.php'; ?>
