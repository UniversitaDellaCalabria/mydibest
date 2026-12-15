<?php if (!($d ?? null) instanceof \App\Http\DatiVista) { exit; } // Dati: campoCsrf (HTML), voci e nuovo (righe di PaginaPulsantiTelefono::riga), prova (nome del gruppo + titoli che vede) ?>
<h1 class="pn-titolo"><i class="fa fa-mobile-screen me-2" aria-hidden="true"></i>Pulsanti «Cosa vuoi fare?»</h1>
<p class="pn-aiuto">I pulsanti dell'app Android e della home del sito, da telefono e da computer. Accendi quelli che vuoi, mettili in ordine, cambia il nome e scegli chi li vede. L'app li prende da qui: non va aggiornata. Per farli comparire nella home del sito accendi «Cosa vuoi fare?» (computer) e «Home da telefono» in <a href="testata.php?sezione=widgets">Testata e home</a>.</p>

<div class="row g-4">
<div class="col-lg-8">
    <form method="POST">
        <?php echo $d->grezzo('campoCsrf'); ?>
        <div id="pulsantiElenco" class="d-flex flex-column gap-2">
            <?php foreach ($d->elenco('voci') as $i => $v) { echo $d->parziale('pannello/_pulsante_telefono', ['v' => $v, 'i' => (string) $i]); } ?>
        </div>
        <div class="d-flex flex-wrap gap-2 mt-3">
            <button type="submit" name="salva" value="1" class="btn btn-azione fw-bold"><i class="fa fa-save me-1" aria-hidden="true"></i>Salva i pulsanti</button>
            <button type="button" id="pulsanteAggiungi" class="btn btn-outline-secondary"><i class="fa fa-plus me-1" aria-hidden="true"></i>Aggiungi un pulsante</button>
        </div>
    </form>
    <form method="POST" class="mt-3"><?php echo $d->grezzo('campoCsrf'); ?><button type="submit" name="ripristina" value="1" class="btn btn-link p-0" data-conferma="Tornare ai pulsanti di partenza? Si perdono ordine, nomi e pulsanti aggiunti.">Torna ai pulsanti di partenza</button></form>
</div>

<div class="col-lg-4">
    <div class="card border-0 shadow-sm"><div class="card-body">
        <h2 class="h6 fw-bold">Che cosa si vede adesso</h2>
        <p class="small text-secondary">Prima di entrare, con quello che è salvato. Chi è entrato vede anche i pulsanti che dipendono da lui (le sue pubblicazioni, le richieste SOS…).</p>
        <?php foreach ($d->elenco('prova') as $p): $titoli = $p->elenco('titoli'); ?>
            <div class="small mb-2"><strong><?php echo $p->nome; ?></strong><br><?php echo $titoli ? implode(' · ', $titoli) : 'nessun pulsante'; ?></div>
        <?php endforeach; ?>
    </div></div>
</div>
</div>

<template id="pulsanteNuovo"><?php echo $d->parziale('pannello/_pulsante_telefono', ['v' => $d->nuovo, 'i' => '__N__']); ?></template>
<script nonce="<?php echo csp_nonce(); ?>">
(function () {
    var elenco = document.getElementById('pulsantiElenco'), modello = document.getElementById('pulsanteNuovo'), n = elenco.children.length;
    document.getElementById('pulsanteAggiungi').addEventListener('click', function () {
        var box = document.createElement('div');
        box.innerHTML = modello.innerHTML.trim().replace(/__N__/g, String(n++));
        var riga = elenco.appendChild(box.firstElementChild);
        riga.querySelector('details').open = true;
        riga.querySelector('input[type="text"]').focus();
    });
    elenco.addEventListener('click', function (e) {
        var b = e.target.closest('button[data-fai]');
        if (!b) return;
        var riga = b.closest('[data-pulsante]');
        if (b.dataset.fai === 'togli') { riga.remove(); return; }
        if (b.dataset.fai === 'su' && riga.previousElementSibling) elenco.insertBefore(riga, riga.previousElementSibling);
        if (b.dataset.fai === 'giu' && riga.nextElementSibling) elenco.insertBefore(riga.nextElementSibling, riga);
        b.focus();
    });
})();
</script>
