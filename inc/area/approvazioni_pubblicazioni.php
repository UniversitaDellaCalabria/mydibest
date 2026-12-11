<?php
// Tessera «approvazioni_pubblicazioni» del cruscotto dell'area personale: la include area_personale.php, quindi usa le variabili della pagina ($conn, $user_info…).
// Solo per chi ha un ruolo nell'approvazione delle richieste di pubblicazione (ApprovazionePubblicazioni::puoApprovare: primo approvatore, chi controlla o Direttore con un account
// collegato, per persona_id e mai per email): mostra quante richieste QUELLA persona può decidere adesso (contaDaFare) e porta alla pagina approva_pubblicazioni.php.
// Per tutti gli altri non stampa niente.
$app_ap = \App\Core\App::per($conn);
$appr_ap = $app_ap->get(\App\Pubblicazioni\ApprovazionePubblicazioni::class);
if (!$appr_ap->puoApprovare($user_info ?? null)) {
    return;
}
$attesa_ap = 0;
try {
    $attesa_ap = $appr_ap->contaDaFare($user_info ?? null);
} catch (\Throwable $e) {
    error_log('Tessera approvazioni pubblicazioni: ' . $e->getMessage());
}
area_tessera('fa-stamp', '#be123c', 'Richieste di pubblicazione da approvare',
    $attesa_ap > 0
        ? 'Un docente ha chiesto di pubblicare un evento: guarda il riepilogo e approva o respingi. Per ogni passaggio basta una persona sola.'
        : 'Non c\'è niente da approvare. Quando arriva una richiesta che tocca a te ricevi una email.',
    'approva_pubblicazioni.php', $attesa_ap, $attesa_ap === 1 ? 'richiesta da approvare' : 'richieste da approvare',
    [['Apri l\'elenco', 'approva_pubblicazioni.php', false, $attesa_ap > 0]]);
