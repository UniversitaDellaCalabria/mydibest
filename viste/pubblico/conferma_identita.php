<?php if (!($d ?? null) instanceof \App\Http\DatiVista) { exit; } // «Conferma che sei tu». Documento intero, senza la testata del sito. Dati: nome, torna, csrfToken, temaHtml ?>
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#B30000">
    <title>Conferma che sei tu - MyDiBEST</title>
    <link href="assets/vendor/jsdelivr/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="assets/vendor/cdnjs/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="assets/css/dibest-colori.css">
    <style>
        body { background: var(--dibest-sfondo); color: var(--dibest-testo); min-height: 100vh; min-height: 100dvh; display: flex; align-items: center; justify-content: center; padding: 1rem; }
        .conferma { width: 100%; max-width: 26rem; background: var(--dibest-sfondo-scheda); border: 1px solid var(--dibest-bordo-scheda); border-top: 5px solid var(--dibest-rosso-scuro); border-radius: 14px; padding: 2rem 1.5rem; text-align: center; box-shadow: 0 10px 30px var(--dibest-ombra); }
        .conferma .icona { font-size: 3rem; color: var(--dibest-rosso-testo); }
        .conferma h1 { font-size: 1.4rem; font-weight: 700; }
        .conferma .tenue { color: var(--dibest-testo-secondario); }
        .conferma .btn { min-height: 48px; }
        .conferma .btn-outline-secondary { color: var(--dibest-testo); border-color: var(--dibest-testo-tenue); }
        .conferma .btn-outline-secondary:hover { background: var(--dibest-sfondo-lieve); }
    </style>
</head>
<body>
<?php echo $d->grezzo('temaHtml'); ?>
<main class="conferma" data-conferma-identita data-url="conferma_identita.php" data-csrf="<?php echo $d->csrfToken; ?>">
    <div class="icona mb-3"><i class="fa fa-fingerprint" aria-hidden="true"></i></div>
    <h1 class="mb-2">Conferma che sei tu</h1>
    <p class="tenue mb-4"><?php echo $d->nome !== '' ? 'Ciao ' . $d->nome . '. ' : ''; ?>Sblocca come fai con il telefono: impronta, volto, PIN o sequenza.</p>
    <input type="hidden" data-torna value="<?php echo $d->torna; ?>">
    <div class="small mb-3" data-stato role="status" aria-live="polite"></div>
    <button type="button" class="btn btn-danger w-100 fw-bold" data-conferma-ora><i class="fa fa-unlock me-2" aria-hidden="true"></i>Conferma</button>
    <noscript><p class="mt-3">Serve JavaScript: entra con le credenziali di Ateneo.</p></noscript>
    <form method="post" action="conferma_identita.php" class="mt-4">
        <input type="hidden" name="csrf_token" value="<?php echo $d->csrfToken; ?>">
        <input type="hidden" name="torna" value="<?php echo $d->torna; ?>">
        <button type="submit" name="azione" value="ateneo" class="btn btn-outline-secondary w-100 mb-2">Accedi con le credenziali di Ateneo</button>
        <button type="submit" name="azione" value="continua" class="btn btn-link w-100 tenue">Continua senza accedere</button>
    </form>
</main>
<script src="assets/js/assistenza-push.js?v=8" nonce="<?php echo csp_nonce(); ?>"></script>
<script src="assets/js/passkey.js?v=1" nonce="<?php echo csp_nonce(); ?>"></script>
</body>
</html>
