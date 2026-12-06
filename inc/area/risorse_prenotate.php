<?php
// Tessera «risorse_prenotate» del cruscotto dell'area personale: la include area_personale.php, quindi usa le variabili della pagina ($conn, $user_info, $u_id…).
// Aule, laboratori e appuntamenti prenotati dalla persona (aree Calendari e risorse) e le sue richieste di campioni ai laboratori: l'elenco, l'annullamento e
// «Le mie richieste» stanno in miei_eventi.php
$mie_risorse = \App\Core\App::get(\App\Iscrizioni\AreaPersonaleRepository::class)->risorsePrenotate((int)$u_id);
$mie_ric_aperte = array_values(array_filter(\App\Core\App::get(\App\Risorse\ServizioRichieste::class)->leMie((int)$u_id), fn($q) => !\App\Risorse\StatiRichiesta::eFinale((string)$q['stato'])));
if ($mie_risorse || $mie_ric_aperte) {
    $in_attesa_r = count(array_filter($mie_risorse, fn($m) => $m['stato'] === 'da_approvare'));
    $pronte_r = count(array_filter($mie_ric_aperte, fn($q) => $q['stato'] === 'pronta'));
    $parti_r = array_filter([
        $mie_risorse ? count($mie_risorse) . ' prenotazioni' . ($in_attesa_r ? ' · ' . $in_attesa_r . ' in attesa di approvazione' : '') : '',
        $mie_ric_aperte ? count($mie_ric_aperte) . (count($mie_ric_aperte) === 1 ? ' richiesta ai laboratori' : ' richieste ai laboratori') . ($pronte_r ? ' · ' . $pronte_r . ' pronte' : '') : '',
    ]);
    area_tessera('fa-door-open', '#0056B3', 'Aule e appuntamenti', implode(' · ', $parti_r), 'miei_eventi.php#aule');
}
