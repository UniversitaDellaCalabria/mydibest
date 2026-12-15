<?php
// inc/ricorda_telefoni.php - Il riquadro «Telefoni collegati» del profilo: i telefoni con «Resta collegato» (modello, attivato il, ultimo uso,
// «Scollega», «Scollega tutti») e, nell'app o nel browser di un telefono, la stessa scelta della striscia dell'area personale (assets/js/passkey.js).
// Su un computer, senza telefoni collegati, il riquadro non si vede. Niente in visione («Entra come…»). Richiede $conn, $user_info e $u_id.
if (empty($_SESSION['simula'])) {
    try {
        $__telefoni = \App\Core\App::per($conn)->get(\App\Auth\Passkey\TelefoniCollegati::class);
        $__elenco = $__telefoni->elenco((int) $u_id);
        $__questo_collegato = in_array(true, array_column($__elenco, 'questo'), true);
        $__proponi = !$__questo_collegato && $__telefoni->puoRestare($user_info ?? null);
    } catch (\Throwable $__e) {
        error_log('[Passkey] riquadro del profilo: ' . $__e->getMessage());
        $__elenco = [];
        $__proponi = false;
    }
    $__csrf = htmlspecialchars((string) csrf_token(), ENT_QUOTES, 'UTF-8');
    $__giorno = static fn (string $quando): string => $quando !== '' ? date('d/m/Y', (int) strtotime($quando)) : 'mai';
    ?>
<div class="card shadow-sm border-0 mb-4<?php echo $__elenco === [] ? ' d-none' : ''; ?>" id="telefoni" data-telefoni>
    <div class="card-header fw-bold"><i class="fa fa-fingerprint me-2 text-secondary" aria-hidden="true"></i>Telefoni collegati</div>
    <div class="card-body">
        <p class="small text-secondary">Con «Resta collegato» il telefono non chiede l'accesso di Ateneo per 12 mesi: basta sbloccarlo con impronta, volto, PIN o sequenza. Vale per l'app o il browser in cui lo attivi. «Esci» scollega il telefono da cui lo premi.</p>
        <?php if ($__elenco !== []): ?>
        <ul class="list-group mb-3">
            <?php foreach ($__elenco as $__t): ?>
            <li class="list-group-item d-flex flex-wrap align-items-center gap-2">
                <div class="flex-grow-1 ui-minw-0">
                    <strong><?php echo htmlspecialchars($__t['modello'], ENT_QUOTES, 'UTF-8'); ?></strong>
                    <?php if ($__t['questo']): ?><span class="badge bg-secondary">questo</span><?php endif; ?>
                    <div class="small text-secondary">Attivato il <?php echo $__giorno($__t['attivato']); ?> · ultimo uso <?php echo $__giorno($__t['ultimo']); ?> · vale fino al <?php echo $__giorno($__t['scade']); ?></div>
                </div>
                <form method="post" action="collega_telefono.php" class="ms-auto">
                    <input type="hidden" name="csrf_token" value="<?php echo $__csrf; ?>">
                    <input type="hidden" name="azione" value="scollega">
                    <input type="hidden" name="id" value="<?php echo (int) $__t['id']; ?>">
                    <button type="submit" class="btn btn-sm btn-outline-secondary">Scollega</button>
                </form>
            </li>
            <?php endforeach; ?>
        </ul>
        <?php if (count($__elenco) > 1): ?>
        <form method="post" action="collega_telefono.php" class="mb-3">
            <input type="hidden" name="csrf_token" value="<?php echo $__csrf; ?>">
            <input type="hidden" name="azione" value="scollega_tutti">
            <button type="submit" class="btn btn-sm btn-outline-danger" data-conferma="Scollegare tutti i telefoni? Al prossimo accesso servono le credenziali di Ateneo.">Scollega tutti</button>
        </form>
        <?php endif; ?>
        <?php endif; ?>
        <?php if ($__proponi): ?>
        <div class="d-none" data-resta-collegato data-ricarica data-url="collega_telefono.php" data-csrf="<?php echo $__csrf; ?>">
            <button type="button" class="btn btn-sm btn-primary fw-bold" data-attiva>Resta collegato su questo telefono per 12 mesi</button>
            <div class="small mt-2" data-stato aria-live="polite"></div>
        </div>
        <?php endif; ?>
    </div>
</div>
<?php if ($__proponi): ?>
<script src="assets/js/assistenza-push.js?v=8" nonce="<?php echo csp_nonce(); ?>"></script>
<script src="assets/js/passkey.js?v=2" nonce="<?php echo csp_nonce(); ?>"></script>
<?php endif;
    unset($__telefoni, $__elenco, $__questo_collegato, $__proponi, $__csrf, $__giorno, $__t, $__e);
}
