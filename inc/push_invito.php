<?php
// inc/push_invito.php - La striscia «Ricevi le notifiche su questo dispositivo» in area personale e nella Home da telefono: compare se il browser sa fare
// notifiche, il permesso non è negato e questo dispositivo non è iscritto. «Attiva» chiede il permesso e iscrive (avvisi «persona»); «Non ora» la nasconde
// per 30 giorni. Aperta dall'app (AssistenzaPush.dallApp) ha il suo «Non ora», di 7 giorni.
// Chi interviene per SOS aule e non ha nessun dispositivo iscritto (App\SosAule\InvitoNotificheSos) la vede in evidenza: «Non ora» vale un giorno, e se il
// browser non può (iPhone senza l'icona nella schermata Home, permesso negato) gli si dice che cosa fare invece di non mostrare niente.
// Lascia in $push_invito_sos se è la versione SOS. Niente senza chiavi VAPID né in visione («Entra come…»).
$push_invito_sos = false;
if (!empty($_SESSION['utente_id']) && empty($_SESSION['simula'])) {
    try { $__push_invito = \App\Core\App::get(\App\Assistenza\Push\ServizioPush::class)->attivo(); } catch (\Throwable $__e) { $__push_invito = false; }
    if ($__push_invito) {
        try {
            $push_invito_sos = \App\Core\App::get(\App\SosAule\InvitoNotificheSos::class)->serve(\App\Core\App::get(\App\Auth\UtenteRepository::class)->perId((int)$_SESSION['utente_id']));
        } catch (\Throwable $__e) { error_log('[push_invito] SOS: ' . $__e->getMessage()); }
        ?>
<div class="border rounded-3 p-3 mb-3 <?php echo $push_invito_sos ? 'ui-invito-sos' : 'ui-bg-sfondo-lieve'; ?> d-none d-print-none" id="pushInvito" role="region" aria-labelledby="pushInvitoTitolo">
    <div class="d-flex flex-wrap align-items-center gap-2">
        <i class="fa <?php echo $push_invito_sos ? 'fa-life-ring' : 'fa-bell'; ?> fs-4 text-secondary" aria-hidden="true"></i>
        <div class="flex-grow-1 ui-minw-0">
            <strong id="pushInvitoTitolo"><?php echo $push_invito_sos ? 'SOS aule: attiva le notifiche sul tuo telefono' : 'Ricevi le notifiche su questo dispositivo'; ?></strong>
            <div class="small text-secondary" id="pushInvitoStato" aria-live="polite"><?php echo $push_invito_sos ? 'Ora le richieste di aiuto ti arrivano solo per email. Con le notifiche le vedi subito, anche con il sito chiuso e senza installare l\'app.' : 'Le novità arrivano subito, anche con il portale chiuso.'; ?></div>
        </div>
        <div class="d-flex gap-2 ms-auto" id="pushInvitoPulsanti">
            <button type="button" class="btn btn-sm btn-link text-secondary" id="pushInvitoNo">Non ora</button>
            <button type="button" class="btn btn-sm btn-primary fw-bold" id="pushInvitoSi">Attiva</button>
            <a class="btn btn-sm btn-primary fw-bold" id="pushInvitoGuida" href="installa_iphone.php" hidden>Come si fa</a>
        </div>
    </div>
</div>
<script src="assets/js/assistenza-push.js?v=8"></script>
<script nonce="<?php echo csp_nonce(); ?>">
(function () {
    var box = document.getElementById('pushInvito'), P = window.AssistenzaPush, sos = <?php echo $push_invito_sos ? 'true' : 'false'; ?>;
    if (!box || !P) return;
    var app = P.dallApp();
    // chiavi diverse: un «Non ora» dato dal browser non nasconde la striscia al primo accesso dall'app, né quella di SOS aule
    var chiave = sos ? 'push_invito_no_sos' : (app ? 'push_invito_no_app' : 'push_invito_no'), giorni = sos ? 1 : (app ? 7 : 30);
    try { if (Date.now() - Number(localStorage.getItem(chiave) || 0) < giorni * 86400000) return; } catch (e) {}
    var si = document.getElementById('pushInvitoSi'), st = document.getElementById('pushInvitoStato');
    document.getElementById('pushInvitoNo').addEventListener('click', function () {
        try { localStorage.setItem(chiave, String(Date.now())); } catch (e) {}
        box.classList.add('d-none');
    });
    // solo SOS: dove il pulsante non può funzionare si dice che cosa fare
    function spiega(testo, guida) {
        if (!sos) return;
        st.textContent = testo;
        si.hidden = true;
        document.getElementById('pushInvitoGuida').hidden = !guida;
        box.classList.remove('d-none');
    }
    if (!P.supportato()) {
        if (/iPhone|iPad|iPod/.test(navigator.userAgent)) spiega('Le richieste di aiuto ti arrivano solo per email. Sull\'iPhone le notifiche funzionano se aggiungi MyDiBEST alla schermata Home: bastano pochi tocchi.', true);
        else spiega('Le richieste di aiuto ti arrivano solo per email e questo browser non sa ricevere notifiche: apri il portale con Chrome dal tuo telefono.', false);
        return;
    }
    if (!app && window.Notification && Notification.permission === 'denied') {
        spiega('Le richieste di aiuto ti arrivano solo per email: le notifiche di questo sito sono bloccate. Tocca l\'icona accanto all\'indirizzo, metti «Notifiche: Consenti» e ricarica la pagina.', false);
        return;
    }

    var persona = P.persona('push_persona_ajax.php', <?php echo json_encode(csrf_token()); ?>);
    persona.stato().then(function (s) { if (!s.iscritto && s.permesso !== 'denied') box.classList.remove('d-none'); }).catch(function () {});
    si.addEventListener('click', function () {
        si.disabled = true;
        persona.attiva().then(function () {
            st.textContent = 'Fatto: le notifiche sono attive su questo dispositivo.';
            document.getElementById('pushInvitoPulsanti').classList.add('d-none');
        }).catch(function (e) { st.textContent = e.message || 'Non è stato possibile.'; si.disabled = false; });
    });
})();
</script>
<?php
    }
    unset($__push_invito, $__e);
}
