</main>
<!-- FINE WRAPPER PRINCIPALE CONTENUTI -->

<?php
// RECUPERO SICURO DATI FOOTER
if (!isset($conn) || !($conn instanceof mysqli)) {
    if (file_exists(__DIR__ . '/config.php')) { require_once __DIR__ . '/config.php'; }
}
// Fase 3: serve per get_configurazione_portale(); se footer.php viene incluso dopo
// header.php è già caricato, altrimenti lo includiamo qui in sicurezza.
if (!function_exists('get_configurazione_portale') && file_exists(__DIR__ . '/functions.php')) {
    require_once __DIR__ . '/functions.php';
}

$footer_titolo = 'MyDiBEST';
$footer_sottotitolo = 'Portale Eventi e Laboratori Dipartimentali';
$footer_nome_dipartimento = 'DiBEST - Dipartimento di Biologia, Ecologia e Scienze della Terra (UNICAL)';
$footer_indirizzo = 'Via Pietro Bucci, 87036 Rende (CS)';
$footer_contatti = 'Email: dipartimento@unical.it';
$footer_realizzato_da = 'Realizzato per il Dipartimento da Emanuele Dodaro';
$footer_assistenza = 'emanuele.dodaro@unical.it';
$footer_copyright = 'Università della Calabria - DiBEST';
$footer_url_accessibilita = '';

if (isset($conn) && $conn instanceof mysqli) {
    // Stessa cache di header.php (get_configurazione_portale), niente seconda query al DB
    $row_foot = get_configurazione_portale($conn);
    if (!empty($row_foot)) {
        $footer_titolo = !empty($row_foot['nome_portale']) ? $row_foot['nome_portale'] : $footer_titolo;
        $footer_sottotitolo = !empty($row_foot['sottotitolo_portale']) ? $row_foot['sottotitolo_portale'] : $footer_sottotitolo;
        
        $footer_nome_dipartimento = !empty($row_foot['footer_nome_dipartimento']) ? $row_foot['footer_nome_dipartimento'] : $footer_nome_dipartimento;
        $footer_indirizzo = !empty($row_foot['footer_indirizzo']) ? $row_foot['footer_indirizzo'] : $footer_indirizzo;
        $footer_contatti = !empty($row_foot['footer_contatti']) ? $row_foot['footer_contatti'] : $footer_contatti;
        
        $footer_realizzato_da = !empty($row_foot['footer_realizzato_da']) ? $row_foot['footer_realizzato_da'] : $footer_realizzato_da;
        $footer_assistenza = !empty($row_foot['footer_assistenza']) ? $row_foot['footer_assistenza'] : $footer_assistenza;
        $footer_copyright = !empty($row_foot['footer_copyright']) ? $row_foot['footer_copyright'] : $footer_copyright;
        // Dichiarazione di accessibilità (impostata in Testata e home): il link compare solo se è un indirizzo http(s)
        $u_acc = trim((string)($row_foot['url_accessibilita'] ?? ''));
        $footer_url_accessibilita = preg_match('#^https?://#i', $u_acc) ? $u_acc : '';
    }
}
?>

<!-- FOOTER CUSTOM -->
<footer class="ui-bg-rosso-scuro" style="margin-top: auto;">
    <div class="py-4">
        <div class="container">
            <div class="row align-items-center text-center text-md-start">
                
                <!-- COLONNA SINISTRA: Titoli, Dipartimento, Indirizzo e Mail -->
                <div class="col-md-6 mb-4 mb-md-0 border-md-end" style="border-color: rgba(255,255,255,0.2) !important;">
                    <h3 class="fw-bold text-white mb-1"><?php echo htmlspecialchars($footer_titolo); ?></h3>
                    <p class="text-white opacity-75 small mb-3"><?php echo htmlspecialchars($footer_sottotitolo); ?></p>
                    
                    <p class="text-white fw-bold small mb-1"><?php echo htmlspecialchars($footer_nome_dipartimento); ?></p>
                    <p class="text-white opacity-75 small mb-1"><i class="fa fa-map-marker-alt me-1"></i> <?php echo htmlspecialchars($footer_indirizzo); ?></p>
                    <p class="text-white opacity-75 small mb-0"><i class="fa fa-envelope me-1"></i> <?php echo htmlspecialchars($footer_contatti); ?></p>
                </div>

                <!-- COLONNA DESTRA: Link Utili, Crediti e Assistenza -->
                <div class="col-md-6 ps-md-4">
                    <div class="d-flex flex-wrap justify-content-center justify-content-md-start gap-3 mb-2">
                        <a href="area_personale.php" class="text-white text-decoration-none small"><i class="fa fa-user-circle me-1"></i> Area Personale</a>
                        <a href="https://www.unical.it" target="_blank" class="text-white text-decoration-none small"><i class="fa fa-university me-1"></i> Portale Unical</a>
                    </div>
                    <div class="text-white small opacity-75 mt-3 pt-2 border-top" style="border-color: rgba(255,255,255,0.2) !important;">
                        <strong class="text-white"><?php echo htmlspecialchars($footer_realizzato_da); ?></strong><br>
                        <span class="mt-1 d-inline-block">Per assistenza: <span class="text-white fw-bold"><?php echo htmlspecialchars($footer_assistenza); ?></span></span>
                    </div>
                </div>

            </div>
        </div>
    </div>
    
    <!-- BARRA INFERIORE: PRIVACY, COOKIE E COPYRIGHT -->
    <div class="py-3" style="background-color: #333333;">
        <div class="container d-flex flex-wrap justify-content-between align-items-center small text-white opacity-75">
            <ul class="list-inline mb-0 d-flex flex-wrap gap-4">
                <li class="list-inline-item"><a class="text-white text-decoration-none" href="privacy.php">Privacy</a></li>
                <li class="list-inline-item"><a class="text-white text-decoration-none" href="privacy.php#cookie">Cookie</a></li>
                <li class="list-inline-item"><a class="text-white text-decoration-none" href="https://www.unical.it/note-legali/" target="_blank" rel="noopener">Note Legali</a></li>
                <li class="list-inline-item"><a class="text-white text-decoration-none" href="crediti.php">Credits</a></li>
                <?php if ($footer_url_accessibilita !== ''): ?><li class="list-inline-item"><a class="text-white text-decoration-none" href="<?php echo htmlspecialchars($footer_url_accessibilita); ?>" target="_blank" rel="noopener">Dichiarazione di accessibilità<span class="visually-hidden"> (si apre in una nuova scheda)</span></a></li><?php endif; ?>
            </ul>
            <div class="mt-2 mt-md-0 fw-bold">
                © <?php echo date('Y'); ?> <?php echo htmlspecialchars($footer_copyright); ?>
            </div>
        </div>
    </div>
</footer>
<?php if (function_exists('ui_barra_come_app')) echo ui_barra_come_app(); // sul telefono, con la «Home da telefono» accesa: la barra in basso come nell'app ?>

<script src="<?php echo url_vendor('jsdelivr/npm/bootstrap-italia@2.8.3/dist/js/bootstrap-italia.bundle.min.js'); ?>" integrity="sha384-Uf9ZvEEEoRYjUlBeVUHMbjfQKOtjQKqCfLchDholmnW8vcgVNn8kkh6yne+cfW6v" crossorigin="anonymous"></script>
<?php // Pulsante di Didacticus (il gufo con la nuvoletta «Chiedi a Didacticus») dell'assistenza: si spegne dalla pagina Assistenza del pannello (o con ASSISTENZA_WIDGET=0 nel .env); non compare nella pagina dell'assistenza stessa
$widget_assistenza = basename($_SERVER['PHP_SELF']) !== 'assistenza.php' && env_valore('ASSISTENZA_WIDGET') !== '0';
if ($widget_assistenza) { try { $widget_assistenza = class_exists(\App\Assistenza\OrariAssistenza::class) && \App\Core\App::get(\App\Assistenza\OrariAssistenza::class)->attiva(); } catch (\Throwable $e_as) { $widget_assistenza = false; } } ?>
<?php // Finestra di conferma unica (data-conferma, data-conferma-scrivi, data-confirm): la stessa del pannello ?>
<script src="<?php echo htmlspecialchars(rtrim((string)parse_url(url_base_sito(), PHP_URL_PATH), '/')); ?>/assets/js/conferma.js?v=1"></script>
<script src="<?php echo htmlspecialchars(rtrim((string)parse_url(url_base_sito(), PHP_URL_PATH), '/')); ?>/assets/js/azioni.js?v=<?php echo (int)\App\Core\File::modificato(__DIR__ . '/assets/js/azioni.js'); ?>"></script>
<?php if ($widget_assistenza): ?>
<script src="<?php echo htmlspecialchars(rtrim((string)parse_url(url_base_sito(), PHP_URL_PATH), '/')); ?>/assets/js/assistenza-widget.js?v=8" defer></script>
<?php endif; ?>
<?php if (!empty($GLOBALS['usa_campo_scuola'])): // campo "Scuola" con ricerca nell'anagrafe ?>
<script src="<?php echo htmlspecialchars(rtrim((string)parse_url(url_base_sito(), PHP_URL_PATH), '/')); ?>/assets/js/campo-scuola.js?v=4"></script>
<?php endif; ?>

<?php // Statistiche d'uso (App\Sistema\ContaUso): uso.js solo se il conteggio è acceso; la chiave delle pagine delle aree è l'id dell'area
try { echo \App\Core\App::get(\App\Sistema\ContaUso::class)->script((string)($_SERVER['SCRIPT_NAME'] ?? ''), (int)($page_cfg['id'] ?? 0)); } catch (\Throwable $e_uso) { error_log('[footer] conteggio d\'uso: ' . $e_uso->getMessage()); } ?>
<!-- Fase 4: Registrazione Service Worker PWA (Stale-While-Revalidate + Cache-First + fallback offline) -->
<script nonce="<?php echo csp_nonce(); ?>">
if ('serviceWorker' in navigator) {
    window.addEventListener('load', function () {
        navigator.serviceWorker.register(<?php $sw_base = rtrim((string)parse_url(url_base_sito(), PHP_URL_PATH), '/') . '/'; echo json_encode($sw_base . 'sw.js'); ?>, { scope: <?php echo json_encode($sw_base); ?> })
            .then(function (reg) {
                // Controlla aggiornamenti ogni volta che l'utente naviga
                reg.update();

                // Se c'è un nuovo SW in attesa, ricarica la pagina per attivarlo subito
                reg.addEventListener('updatefound', function () {
                    var newWorker = reg.installing;
                    if (!newWorker) return;
                    newWorker.addEventListener('statechange', function () {
                        if (newWorker.state === 'installed' && navigator.serviceWorker.controller) {
                            // SW aggiornato: ricarica silenziosamente per applicarlo
                            newWorker.postMessage({ type: 'SKIP_WAITING' });
                            navigator.serviceWorker.addEventListener('controllerchange', function () {
                                window.location.reload();
                            });
                        }
                    });
                });
            })
            .catch(function (err) {
                // SW non disponibile: app funziona normalmente senza cache offline
                console.warn('[SW] Registrazione non riuscita:', err);
            });
    });
}
</script>

<?php include __DIR__ . '/inc/push_dispositivo.php'; // il recapito delle notifiche segue chi è collegato; porta anche AssistenzaPush.dallApp() ?>

<!-- App installabile: i pulsanti con data-installa-app (nell'area personale) compaiono solo se il browser permette di installarla; su iPhone/iPad spiegano come fare -->
<script nonce="<?php echo csp_nonce(); ?>">
(function () {
    var evento = null;
    var installata = (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches) || window.navigator.standalone === true;
    var ios = /iphone|ipad|ipod/i.test(navigator.userAgent) && !window.MSStream;
    // Dentro l'app Android l'app c'è già: non si propone di installarla
    if (window.AssistenzaPush && window.AssistenzaPush.dallApp()) installata = true;
    function mostra(si) { document.querySelectorAll('[data-installa-app]').forEach(function (b) { b.hidden = !si; }); }
    window.addEventListener('beforeinstallprompt', function (e) { e.preventDefault(); evento = e; mostra(!installata); });
    window.addEventListener('appinstalled', function () { evento = null; mostra(false); });
    if (ios && !installata) mostra(true);
    window.installaApp = function () {
        if (evento) { evento.prompt(); evento.userChoice.then(function () { evento = null; mostra(false); }); }
        else { alert("Per installare l'app su iPhone o iPad: tocca «Condividi» in Safari e poi «Aggiungi alla schermata Home»."); }
    };
})();
</script>

<!-- BANNER COOKIE NATIVO -->
<style>#cookieBanner { position: fixed; bottom: 0; padding: 15px 20px; }</style>
<div class="ui-left-0 ui-w-100p ui-z-9999" id="cookieBanner" role="region" aria-label="Informativa cookie" style="display: none; background: #1e293b; color: white; box-shadow: 0 -4px 15px rgba(0,0,0,0.2);">
    <div class="container d-flex flex-column flex-md-row justify-content-between align-items-center gap-3">
        <div class="small ui-lh-1_4">
            <i class="fa fa-cookie-bite text-warning me-2 fs-4 align-middle"></i>
            <strong>Informativa:</strong> Questo portale utilizza esclusivamente cookie tecnici necessari per il corretto funzionamento del sistema (come il mantenimento della sessione di login tramite SSO). Non utilizziamo cookie di profilazione o tracciamento a fini pubblicitari. <a href="privacy.php#cookie" class="text-white fw-bold" style="text-decoration: underline;">Dettagli</a>
        </div>
        <div class="flex-shrink-0 text-center text-md-end">
            <button id="acceptCookies" class="btn btn-light btn-sm fw-bold px-4 py-2 text-dark shadow-sm rounded-pill">Ho capito</button>
        </div>
    </div>
</div>

<script nonce="<?php echo csp_nonce(); ?>">
// Accessibilità: dà un nome ai pulsanti di chiusura e ai campi dei moduli che non hanno un'etichetta collegata
document.addEventListener("DOMContentLoaded", function() {
    document.querySelectorAll('.btn-close:not([aria-label])').forEach(function (b) { b.setAttribute('aria-label', 'Chiudi'); });
    document.querySelectorAll('input:not([type=hidden]):not([type=submit]):not([type=button]), select, textarea').forEach(function (c) {
        if (c.getAttribute('aria-label') || c.getAttribute('aria-labelledby') || c.closest('label') || (c.id && document.querySelector('label[for="' + c.id + '"]'))) return;
        var riga = c.closest('.mb-2, .mb-3, .col, [class*="col-"], .form-group, div');
        var et = riga ? riga.querySelector('label, .form-label') : null;
        var testo = (et ? et.textContent : (c.getAttribute('placeholder') || c.getAttribute('title') || '')).replace(/\s+/g, ' ').replace(/\*/g, '').trim();
        if (testo) c.setAttribute('aria-label', testo);
    });
});
</script>

<script nonce="<?php echo csp_nonce(); ?>">
document.addEventListener("DOMContentLoaded", function() {
    if (!localStorage.getItem("cookie_dibest_accepted")) {
        document.getElementById("cookieBanner").style.display = "block";
    }

    document.getElementById("acceptCookies").addEventListener("click", function() {
        localStorage.setItem("cookie_dibest_accepted", "true");
        document.getElementById("cookieBanner").style.opacity = "0";
        setTimeout(() => { document.getElementById("cookieBanner").style.display = "none"; }, 300);
    });
});
</script>

<?php include __DIR__ . '/inc/barra_simulazione.php'; ?>
</body>
</html>