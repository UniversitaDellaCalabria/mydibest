<?php if (!($d ?? null) instanceof \App\Http\DatiVista) { exit; } // Editor dei «Servizi e analisi» di una risorsa (righe parallele sv_id[], sv_nome[], sv_descr[], sv_max[], sv_giorni[], sv_attivo[]): lo usano il pannello (admin/risorse.php) e «Gestisci la risorsa». Dati: righe (id, nome, descrizione, max, giorni, attivo), mostraCampioni (0/1: per un laboratorio a richiesta il numero di campioni si chiede sempre), chiedeCampioni (0/1), errore, campoCsrf, nascosti (nome, valore), azione (indirizzo del form, vuoto = la pagina stessa), pulsanteNome, pulsanteValore, altre (id, nome: le risorse da cui copiare), copiaNascosti (nome, valore), copiaPulsanteNome, copiaPulsanteValore ?>
<?php if ($d->errore !== ''): ?><div class="alert alert-danger small" role="alert"><i class="fa fa-triangle-exclamation me-1" aria-hidden="true"></i><?php echo $d->errore; ?></div><?php endif; ?>
<form method="POST"<?php if ($d->azione !== ''): ?> action="<?php echo $d->azione; ?>"<?php endif; ?> id="fServiziRis"><?php echo $d->grezzo('campoCsrf'); ?>
    <?php foreach ($d->elenco('nascosti') as $n): ?><input type="hidden" name="<?php echo $n->nome; ?>" value="<?php echo $n->valore; ?>"><?php endforeach; ?>
    <div class="row g-2 small fw-bold text-secondary d-none d-md-flex mb-1">
        <div class="col-md-3">Nome *</div><div class="col-md-3">Descrizione breve</div><div class="col-md-1">Quantità massima</div><div class="col-md-1">Giorni lavorativi</div><div class="col-md-4"></div>
    </div>
    <div id="svElenco">
        <?php foreach ($d->elenco('righe') as $s): ?>
        <div class="row g-2 align-items-center mb-2 sv-voce">
            <input type="hidden" name="sv_id[]" value="<?php echo (int) $s->id; ?>">
            <div class="col-md-3"><input type="text" class="form-control form-control-sm" name="sv_nome[]" value="<?php echo $s->nome; ?>" maxlength="255" placeholder="es. Analisi XRF" aria-label="Nome del servizio"></div>
            <div class="col-md-3"><input type="text" class="form-control form-control-sm" name="sv_descr[]" value="<?php echo $s->descrizione; ?>" maxlength="500" placeholder="facoltativa" aria-label="Descrizione breve"></div>
            <div class="col-6 col-md-1"><input type="number" min="1" max="9999" class="form-control form-control-sm" name="sv_max[]" value="<?php echo $s->max; ?>" placeholder="nessun limite" aria-label="Quantità massima per prenotazione"></div>
            <div class="col-6 col-md-1"><input type="number" min="1" max="365" class="form-control form-control-sm" name="sv_giorni[]" value="<?php echo $s->giorni; ?>" placeholder="non detto" aria-label="Giorni lavorativi indicativi"></div>
            <div class="col-md-4 d-flex flex-nowrap gap-2 align-items-center">
                <input type="hidden" name="sv_attivo[]" value="<?php echo (int) $s->attivo === 1 ? '1' : '0'; ?>"><label class="form-check small m-0 text-nowrap"><input class="form-check-input sv-attivo" type="checkbox"<?php echo (int) $s->attivo === 1 ? ' checked' : ''; ?>> attivo</label>
                <button type="button" class="btn btn-sm btn-outline-secondary sv-su" aria-label="Sposta su"><i class="fa fa-arrow-up" aria-hidden="true"></i></button>
                <button type="button" class="btn btn-sm btn-outline-secondary sv-giu" aria-label="Sposta giù"><i class="fa fa-arrow-down" aria-hidden="true"></i></button>
                <button type="button" class="btn btn-sm btn-outline-danger sv-togli" aria-label="Togli il servizio"><i class="fa fa-times" aria-hidden="true"></i></button>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <template id="svModello"><div class="row g-2 align-items-center mb-2 sv-voce">
        <input type="hidden" name="sv_id[]" value="0">
        <div class="col-md-3"><input type="text" class="form-control form-control-sm" name="sv_nome[]" maxlength="255" placeholder="es. Analisi XRF" aria-label="Nome del servizio"></div>
        <div class="col-md-3"><input type="text" class="form-control form-control-sm" name="sv_descr[]" maxlength="500" placeholder="facoltativa" aria-label="Descrizione breve"></div>
        <div class="col-6 col-md-1"><input type="number" min="1" max="9999" class="form-control form-control-sm" name="sv_max[]" placeholder="nessun limite" aria-label="Quantità massima per prenotazione"></div>
        <div class="col-6 col-md-1"><input type="number" min="1" max="365" class="form-control form-control-sm" name="sv_giorni[]" placeholder="non detto" aria-label="Giorni lavorativi indicativi"></div>
        <div class="col-md-4 d-flex flex-nowrap gap-2 align-items-center">
            <input type="hidden" name="sv_attivo[]" value="1"><label class="form-check small m-0 text-nowrap"><input class="form-check-input sv-attivo" type="checkbox" checked> attivo</label>
            <button type="button" class="btn btn-sm btn-outline-secondary sv-su" aria-label="Sposta su"><i class="fa fa-arrow-up" aria-hidden="true"></i></button>
            <button type="button" class="btn btn-sm btn-outline-secondary sv-giu" aria-label="Sposta giù"><i class="fa fa-arrow-down" aria-hidden="true"></i></button>
            <button type="button" class="btn btn-sm btn-outline-danger sv-togli" aria-label="Togli il servizio"><i class="fa fa-times" aria-hidden="true"></i></button>
        </div>
    </div></template>
    <?php if ((int) $d->mostraCampioni === 1): ?>
    <div class="form-check form-switch my-3"><input class="form-check-input" type="checkbox" id="svChiedeCampioni" name="chiede_campioni" value="1"<?php echo (int) $d->chiedeCampioni === 1 ? ' checked' : ''; ?>><label class="form-check-label small" for="svChiedeCampioni">Chiedi anche quanti campioni (obbligatorio, almeno 1) in ogni prenotazione</label></div>
    <?php endif; ?>
    <div class="d-flex flex-wrap gap-2 align-items-center">
        <button type="button" class="btn btn-sm btn-outline-secondary fw-bold" id="svAggiungi"><i class="fa fa-plus me-1" aria-hidden="true"></i>Aggiungi un servizio</button>
        <button type="submit" name="<?php echo $d->pulsanteNome; ?>" value="<?php echo $d->pulsanteValore; ?>" class="btn btn-sm btn-primary fw-bold"><i class="fa fa-save me-1" aria-hidden="true"></i>Salva i servizi</button>
    </div>
</form>
<?php $altre = $d->elenco('altre'); if ($altre): ?>
<form method="POST"<?php if ($d->azione !== ''): ?> action="<?php echo $d->azione; ?>"<?php endif; ?> class="d-flex flex-wrap gap-2 align-items-center mt-3"><?php echo $d->grezzo('campoCsrf'); ?>
    <?php foreach ($d->elenco('copiaNascosti') as $n): ?><input type="hidden" name="<?php echo $n->nome; ?>" value="<?php echo $n->valore; ?>"><?php endforeach; ?>
    <label class="small fw-bold m-0" for="svCopiaDa">Copia i servizi da</label>
    <select class="form-select form-select-sm w-auto" id="svCopiaDa" name="da_risorsa"><?php foreach ($altre as $x): ?><option value="<?php echo (int) $x->id; ?>"><?php echo $x->nome; ?></option><?php endforeach; ?></select>
    <button type="submit" name="<?php echo $d->copiaPulsanteNome; ?>" value="<?php echo $d->copiaPulsanteValore; ?>" class="btn btn-sm btn-outline-secondary" data-conferma="Sostituire i servizi di questa risorsa con quelli dell'altra?">Copia</button>
</form>
<?php endif; ?>
<script nonce="<?php echo csp_nonce(); ?>">
(function () {
    var box = document.getElementById('svElenco'), form = document.getElementById('fServiziRis');
    document.getElementById('svAggiungi').addEventListener('click', function () { box.appendChild(document.getElementById('svModello').content.cloneNode(true)); box.lastElementChild.querySelector('input[type=text]').focus(); });
    box.addEventListener('click', function (e) {
        var v = e.target.closest('.sv-voce'); if (!v) return;
        if (e.target.closest('.sv-togli')) v.remove();
        else if (e.target.closest('.sv-su') && v.previousElementSibling) box.insertBefore(v, v.previousElementSibling);
        else if (e.target.closest('.sv-giu') && v.nextElementSibling) box.insertBefore(v.nextElementSibling, v);
    });
    form.addEventListener('change', function (e) { if (e.target.classList.contains('sv-attivo')) e.target.closest('div').querySelector('input[type=hidden]').value = e.target.checked ? '1' : '0'; });
})();
</script>
