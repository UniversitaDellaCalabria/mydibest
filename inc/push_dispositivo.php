<?php
// inc/push_dispositivo.php - Il recapito delle notifiche di questo browser segue chi è collegato (assets/js/assistenza-push.js): una volta per accesso
// si tolgono gli avvisi personali e da operatore di chi c'era prima (all'uscita non si toglie niente). Si include dai piè di pagina
// (footer.php, admin/admin_footer.php). Il file si carica sempre, perché è lui che riconosce l'app Android e se lo ricorda anche prima
// dell'accesso (AssistenzaPush.dallApp). I dati per spostare il recapito (data-url) ci sono solo per chi è collegato, con le chiavi VAPID e
// fuori dalla simulazione («Entra come…»: il browser è dell'amministratore e l'identità è di un altro).
$__push_attivo = false;
if (!empty($_SESSION['utente_id']) && empty($_SESSION['simula'])) {
    try { $__push_attivo = \App\Core\App::get(\App\Assistenza\Push\ServizioPush::class)->attivo(); } catch (\Throwable $__e) { $__push_attivo = false; }
}
$__base = rtrim((string)parse_url(url_base_sito(), PHP_URL_PATH), '/');
?>
<script src="<?php echo htmlspecialchars($__base, ENT_QUOTES, 'UTF-8'); ?>/assets/js/assistenza-push.js?v=6" nonce="<?php echo csp_nonce(); ?>"<?php if ($__push_attivo) { ?>

    data-url="<?php echo htmlspecialchars($__base, ENT_QUOTES, 'UTF-8'); ?>/push_persona_ajax.php" data-csrf="<?php echo htmlspecialchars((string)csrf_token(), ENT_QUOTES, 'UTF-8'); ?>"
    data-allinea="<?php echo (int)($_SESSION['push_allineato'] ?? 0) === (int)$_SESSION['utente_id'] ? '0' : '1'; ?>"<?php } ?>></script>
<?php
unset($__push_attivo, $__base, $__e);
