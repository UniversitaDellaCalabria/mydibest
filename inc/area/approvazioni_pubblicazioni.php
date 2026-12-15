<?php
// Tessera «approvazioni_pubblicazioni» del cruscotto dell'area personale: la include area_personale.php, quindi usa le variabili della pagina ($conn, $user_info…).
// Per chi ha un ruolo nell'approvazione delle richieste di pubblicazione (ApprovazionePubblicazioni::puoApprovare: chi controlla o Direttore con un account
// collegato, per persona_id e mai per email): mostra quante richieste QUELLA persona può decidere adesso (contaDaFare) e porta alla pagina approva_pubblicazioni.php.
// Chi le riceve solo per conoscenza all'invio (puoLeggere) ha la stessa tessera senza numero: niente da fare, solo da leggere. Per tutti gli altri non stampa niente.
$app_ap = \App\Core\App::per($conn);
$appr_ap = $app_ap->get(\App\Pubblicazioni\ApprovazionePubblicazioni::class);
if (!$appr_ap->puoLeggere($user_info ?? null)) {
    return;
}
if (!$appr_ap->puoApprovare($user_info ?? null)) {
    area_tessera('fa-eye', '#be123c', 'Richieste di pubblicazione per conoscenza',
        'Le richieste dei docenti che ti riguardano: le leggi e basta, non devi approvare niente.',
        'approva_pubblicazioni.php', 0, '', [['Apri l\'elenco', 'approva_pubblicazioni.php', false, false]]);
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
