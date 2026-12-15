<?php if (!($d ?? null) instanceof \App\Http\DatiVista) { exit; } // i pulsanti dell'app nella Home da computer (index.php, widget «percorsi»). Dati: vedi App\Portale\HomeTelefono::pulsanti() ?>
<section class="container my-4 ui-maxw-1200 ui-home-tel ui-home-pc" id="cosa-vuoi-fare" aria-labelledby="homePcTitolo">
    <div class="ui-home-tel-testa"><h2 id="homePcTitolo">Cosa vuoi fare?</h2></div>
    <?php echo $d->parziale('pubblico/_cosa_vuoi_fare', ['scelte' => $d->grezzo('scelte'), 'azioni' => $d->grezzo('azioni')]); ?>
</section>
