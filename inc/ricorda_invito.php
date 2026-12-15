<?php
// inc/ricorda_invito.php - La striscia «Resta collegato su questo telefono» in area personale. La accende assets/js/passkey.js, nell'app e nel
// browser di un telefono o tablet: sui computer resta nascosta e non cambia niente. «No grazie» la nasconde per 30 giorni. Niente se il telefono è già
// collegato, né in visione («Entra come…»). Richiede $conn e $user_info (la riga dell'utente entrato).
if (empty($_SESSION['simula']) && !empty($_SESSION['utente_id'])) {
    try {
        $__telefoni = \App\Core\App::per($conn)->get(\App\Auth\Passkey\TelefoniCollegati::class);
        $__proponi = $__telefoni->puoRestare($user_info ?? null) && $__telefoni->questo() === null;
    } catch (\Throwable $__e) {
        error_log('[Passkey] striscia: ' . $__e->getMessage());
        $__proponi = false;
    }
    if ($__proponi) {
        ?>
<div class="border rounded-3 p-3 mb-3 ui-bg-sfondo-lieve d-none d-print-none" role="region" aria-labelledby="restaCollegatoTitolo"
     data-resta-collegato data-striscia data-url="collega_telefono.php" data-csrf="<?php echo htmlspecialchars((string) csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
    <div class="d-flex flex-wrap align-items-center gap-2">
        <i class="fa fa-fingerprint fs-4 text-secondary" aria-hidden="true"></i>
        <div class="flex-grow-1 ui-minw-0">
            <strong id="restaCollegatoTitolo">Resta collegato su questo telefono per 12 mesi</strong>
            <div class="small text-secondary" data-stato aria-live="polite">Rientri con impronta, volto, PIN o sequenza del telefono.</div>
        </div>
        <div class="d-flex gap-2 ms-auto">
            <button type="button" class="btn btn-sm btn-link text-secondary" data-no>No grazie</button>
            <button type="button" class="btn btn-sm btn-primary fw-bold" data-attiva>Sì</button>
        </div>
    </div>
</div>
<script src="assets/js/assistenza-push.js?v=8" nonce="<?php echo csp_nonce(); ?>"></script>
<script src="assets/js/passkey.js?v=2" nonce="<?php echo csp_nonce(); ?>"></script>
<?php
    }
    unset($__telefoni, $__proponi, $__e);
}
