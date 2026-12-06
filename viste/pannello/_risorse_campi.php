<?php if (!($d ?? null) instanceof \App\Http\DatiVista) { exit; } // Editor dei campi del modulo di prenotazione di una risorsa (form con righe parallele c_etichetta[], c_tipo[], c_opzioni[], c_aiuto[], c_obbl[]): lo usano il pannello (admin/risorse.php) e «Gestisci la risorsa». Dati: campi (etichetta, tipo, opzioni, aiuto, obbl), tipi (chiave, nome), campoCsrf, nascosti (nome, valore: i campi nascosti del form), azione (indirizzo del form, vuoto = la pagina stessa), pulsanteNome, pulsanteValore ?>
<?php $tipi = $d->elenco('tipi'); ?>
<form method="POST"<?php if ($d->azione !== ''): ?> action="<?php echo $d->azione; ?>"<?php endif; ?> id="fCampiRis"><?php echo $d->grezzo('campoCsrf'); ?>
    <?php foreach ($d->elenco('nascosti') as $n): ?><input type="hidden" name="<?php echo $n->nome; ?>" value="<?php echo $n->valore; ?>"><?php endforeach; ?>
    <div id="rcCampi">
        <?php foreach ($d->elenco('campi') as $c): ?>
        <div class="row g-2 align-items-center mb-2 rc-campo">
            <div class="col-md-3"><input type="text" class="form-control form-control-sm" name="c_etichetta[]" value="<?php echo $c->etichetta; ?>" placeholder="Domanda" aria-label="Domanda"></div>
            <div class="col-md-2"><select class="form-select form-select-sm" name="c_tipo[]" aria-label="Tipo"><?php foreach ($tipi as $t): ?><option value="<?php echo $t->chiave; ?>"<?php echo $c->tipo === $t->chiave ? ' selected' : ''; ?>><?php echo $t->nome; ?></option><?php endforeach; ?></select></div>
            <div class="col-md-2"><input type="text" class="form-control form-control-sm" name="c_opzioni[]" value="<?php echo $c->opzioni; ?>" placeholder="Scelte separate da virgola" aria-label="Scelte"></div>
            <div class="col-md-2"><input type="text" class="form-control form-control-sm" name="c_aiuto[]" value="<?php echo $c->aiuto; ?>" placeholder="Aiuto (facoltativo)" aria-label="Aiuto"></div>
            <div class="col-md-3 d-flex flex-nowrap gap-2 align-items-center"><input type="hidden" name="c_obbl[]" value="<?php echo (int) $c->obbl === 1 ? '1' : '0'; ?>"><label class="form-check small m-0 text-nowrap"><input class="form-check-input rc-obbl" type="checkbox"<?php echo (int) $c->obbl === 1 ? ' checked' : ''; ?>> obbligatorio</label>
                <button type="button" class="btn btn-sm btn-outline-danger rc-togli" aria-label="Togli il campo"><i class="fa fa-times" aria-hidden="true"></i></button></div>
        </div>
        <?php endforeach; ?>
    </div>
    <template id="rcModello"><div class="row g-2 align-items-center mb-2 rc-campo">
        <div class="col-md-3"><input type="text" class="form-control form-control-sm" name="c_etichetta[]" placeholder="Domanda" aria-label="Domanda"></div>
        <div class="col-md-2"><select class="form-select form-select-sm" name="c_tipo[]" aria-label="Tipo"><?php foreach ($tipi as $t): ?><option value="<?php echo $t->chiave; ?>"><?php echo $t->nome; ?></option><?php endforeach; ?></select></div>
        <div class="col-md-2"><input type="text" class="form-control form-control-sm" name="c_opzioni[]" placeholder="Scelte separate da virgola" aria-label="Scelte"></div>
        <div class="col-md-2"><input type="text" class="form-control form-control-sm" name="c_aiuto[]" placeholder="Aiuto (facoltativo)" aria-label="Aiuto"></div>
        <div class="col-md-3 d-flex flex-nowrap gap-2 align-items-center"><input type="hidden" name="c_obbl[]" value="0"><label class="form-check small m-0 text-nowrap"><input class="form-check-input rc-obbl" type="checkbox"> obbligatorio</label>
            <button type="button" class="btn btn-sm btn-outline-danger rc-togli" aria-label="Togli il campo"><i class="fa fa-times" aria-hidden="true"></i></button></div>
    </div></template>
    <div class="d-flex flex-wrap gap-2 align-items-center">
        <button type="button" class="btn btn-sm btn-outline-secondary fw-bold" id="rcAggiungi"><i class="fa fa-plus me-1" aria-hidden="true"></i>Aggiungi un campo</button>
        <button type="submit" name="<?php echo $d->pulsanteNome; ?>" value="<?php echo $d->pulsanteValore; ?>" class="btn btn-sm btn-primary fw-bold"><i class="fa fa-save me-1" aria-hidden="true"></i>Salva i campi</button>
    </div>
</form>
<script nonce="<?php echo csp_nonce(); ?>">
(function () {
    var box = document.getElementById('rcCampi');
    document.getElementById('rcAggiungi').addEventListener('click', function () { var n = document.getElementById('rcModello').content.cloneNode(true); box.appendChild(n); box.lastElementChild.querySelector('input').focus(); });
    box.addEventListener('click', function (e) { var b = e.target.closest('.rc-togli'); if (b) b.closest('.rc-campo').remove(); });
    document.getElementById('fCampiRis').addEventListener('change', function (e) { if (e.target.classList.contains('rc-obbl')) e.target.closest('div').querySelector('input[type=hidden]').value = e.target.checked ? '1' : '0'; });
})();
</script>
