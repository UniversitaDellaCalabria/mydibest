<?php
// inc/push_invito.php - La striscia «Ricevi le notifiche su questo dispositivo» in area personale: compare se il browser sa fare notifiche, il permesso
// non è negato e questo dispositivo non è iscritto. «Attiva» chiede il permesso e iscrive (avvisi «persona»); «Non ora» la nasconde per 30 giorni.
// Aperta dall'app (AssistenzaPush.dallApp) ha il suo «Non ora», di 7 giorni.
// Niente senza chiavi VAPID né in visione («Entra come…»).
if (empty($_SESSION['simula'])) {
    try { $__push_invito = \App\Core\App::get(\App\Assistenza\Push\ServizioPush::class)->attivo(); } catch (\Throwable $__e) { $__push_invito = false; }
    if ($__push_invito) {
        ?>
<div class="border rounded-3 p-3 mb-3 ui-bg-sfondo-lieve d-none d-print-none" id="pushInvito" role="region" aria-labelledby="pushInvitoTitolo">
    <div class="d-flex flex-wrap align-items-center gap-2">
        <i class="fa fa-bell fs-4 text-secondary" aria-hidden="true"></i>
        <div class="flex-grow-1 ui-minw-0">
            <strong id="pushInvitoTitolo">Ricevi le notifiche su questo dispositivo</strong>
            <div class="small text-secondary" id="pushInvitoStato" aria-live="polite">Le novità arrivano subito, anche con il portale chiuso.</div>
        </div>
        <div class="d-flex gap-2 ms-auto" id="pushInvitoPulsanti">
            <button type="button" class="btn btn-sm btn-link text-secondary" id="pushInvitoNo">Non ora</button>
            <button type="button" class="btn btn-sm btn-primary fw-bold" id="pushInvitoSi">Attiva</button>
        </div>
    </div>
</div>
<script src="assets/js/assistenza-push.js?v=8"></script>
<script nonce="<?php echo csp_nonce(); ?>">
(function () {
    var box = document.getElementById('pushInvito'), P = window.AssistenzaPush;
    if (!box || !P || !P.supportato() || (window.Notification && Notification.permission === 'denied')) return;
    var app = P.dallApp();
    // due chiavi diverse: un «Non ora» dato dal browser non nasconde la striscia al primo accesso dall'app
    var chiave = app ? 'push_invito_no_app' : 'push_invito_no', giorni = app ? 7 : 30;
    try { if (Date.now() - Number(localStorage.getItem(chiave) || 0) < giorni * 86400000) return; } catch (e) {}

    var persona = P.persona('push_persona_ajax.php', <?php echo json_encode(csrf_token()); ?>);
    var si = document.getElementById('pushInvitoSi'), st = document.getElementById('pushInvitoStato');
    persona.stato().then(function (s) { if (!s.iscritto && s.permesso !== 'denied') box.classList.remove('d-none'); }).catch(function () {});
    document.getElementById('pushInvitoNo').addEventListener('click', function () {
        try { localStorage.setItem(chiave, String(Date.now())); } catch (e) {}
        box.classList.add('d-none');
    });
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
