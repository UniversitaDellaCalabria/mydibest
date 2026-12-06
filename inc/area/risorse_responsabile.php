<?php
// Tessera «risorse_responsabile» del cruscotto dell'area personale: la include area_personale.php, quindi usa le variabili della pagina ($conn, $user_info, $u_id…).
// Le risorse che la persona gestisce (App\Risorse\PermessiRisorsa::risorseGestibili: referente scelto dall'admin dall'anagrafe, gestore dell'area, amministratore):
// richieste da approvare (solo dove può approvare, cioè da referente abilitato) e prenotazioni in arrivo
$mie_ris = \App\Core\App::per($conn)->get(\App\Risorse\PermessiRisorsa::class)->risorseGestibili($user_info);
if ($mie_ris) {
    $n_da_appr_r = 0; $n_fut_r = 0;
    foreach ($mie_ris as $x_r) { $n_fut_r += (int)$x_r['future']; if ((int)$x_r['puo_approvare'] === 1) $n_da_appr_r += (int)$x_r['da_approvare']; }
    // Richieste di campioni da prendere in carico (laboratori «su richiesta»): solo per chi è referente o gestore dell'area, non per l'amministratore che le vede tutte
    $suoi_r = array_values(array_filter($mie_ris, fn($x_r) => array_intersect($x_r['come'], ['referente', 'gestore']) !== []));
    $n_ric_r = array_sum(array_column(\App\Core\App::per($conn)->get(\App\Risorse\ServizioRichieste::class)->riepilogoRisorse(array_map(fn($x_r) => (int)$x_r['id'], $suoi_r)), 'da_prendere'));
    $n_tot_r = $n_da_appr_r + $n_ric_r;
    $da_fare_r = array_filter([$n_da_appr_r ? ($n_da_appr_r === 1 ? 'Una richiesta da approvare' : $n_da_appr_r . ' richieste da approvare') : '', $n_ric_r ? ($n_ric_r === 1 ? 'Una richiesta di campioni da prendere in carico' : $n_ric_r . ' richieste di campioni da prendere in carico') : '']);
    area_icona('fa-user-shield', '#0f766e', 'Le mie risorse', 'risorse_responsabile.php', (int)$n_tot_r, count($mie_ris) . (count($mie_ris) === 1 ? ' risorsa che gestisci' : ' risorse che gestisci') . ' · ' . $n_fut_r . ' prenotazioni in programma' . ($n_tot_r ? ' · richieste da gestire' : ''), implode(' · ', $da_fare_r));
}
