<?php if (!($d ?? null) instanceof \App\Http\DatiVista) { exit; } // La scelta dei servizi e delle analisi di un laboratorio (e, se serve, del numero di campioni) dentro il modulo di prenotazione o di richiesta. Dati: righe (id, nome, descrizione, max, giorni, scelto, qta), mostraCampioni (0/1: per la richiesta il campo «Quanti campioni» sta già nel suo modulo), valCampioni: vedi ServizioServiziRisorsa::righeModulo ?>
<?php $righe = $d->elenco('righe'); ?>
<?php if ($righe): ?>
<fieldset class="border rounded p-3 mb-1 sv-scelta" id="svScelta">
    <legend class="fs-6 fw-bold float-none w-auto px-2 mb-1">Servizi e analisi *</legend>
    <div class="form-text mb-2">Scegli almeno una voce e, se serve, la quantità (per esempio quanti campioni).</div>
    <?php foreach ($righe as $s): ?>
    <div class="row g-2 align-items-center py-1 border-top sv-riga" data-giorni="<?php echo $s->giorni; ?>">
        <div class="col-12 col-md-8">
            <div class="form-check m-0">
                <input class="form-check-input sv-casella" type="checkbox" name="sv_scelto[<?php echo (int) $s->id; ?>]" value="1" id="svS<?php echo (int) $s->id; ?>"<?php echo (int) $s->scelto === 1 ? ' checked' : ''; ?>>
                <label class="form-check-label fw-semibold" for="svS<?php echo (int) $s->id; ?>"><?php echo $s->nome; ?></label>
            </div>
            <?php if ($s->descrizione !== ''): ?><div class="small text-secondary ms-4"><?php echo $s->descrizione; ?></div><?php endif; ?>
            <?php if ($s->giorni !== ''): ?><div class="small text-secondary ms-4"><i class="fa fa-clock me-1" aria-hidden="true"></i>circa <?php echo $s->giorni; ?> giorni lavorativi</div><?php endif; ?>
        </div>
        <div class="col-12 col-md-4">
            <label class="visually-hidden" for="svQ<?php echo (int) $s->id; ?>">Quantità: <?php echo $s->nome; ?></label>
            <div class="input-group input-group-sm">
                <span class="input-group-text">Quantità</span>
                <input type="number" class="form-control sv-qta" name="sv_qta[<?php echo (int) $s->id; ?>]" id="svQ<?php echo (int) $s->id; ?>" min="1"<?php echo $s->max !== '' ? ' max="' . $s->max . '"' : ''; ?> inputmode="numeric" placeholder="1" value="<?php echo $s->qta; ?>">
            </div>
            <?php if ($s->max !== ''): ?><div class="form-text">al massimo <?php echo $s->max; ?></div><?php endif; ?>
        </div>
    </div>
    <?php endforeach; ?>
    <div class="text-danger small fw-bold mt-2" id="svErrore" role="alert" hidden>Scegli almeno un servizio o un'analisi.</div>
    <p class="small fw-semibold mb-0 mt-2" id="svTempo" aria-live="polite" hidden><i class="fa fa-hourglass-half me-1" aria-hidden="true"></i><span id="svTempoTesto"></span></p>
</fieldset>
<?php endif; ?>
<?php if ((int) $d->mostraCampioni === 1): ?>
<div class="mt-2">
    <label class="form-label fw-bold" for="svCampioni">Quanti campioni *</label>
    <div class="form-text mb-1">Un numero.</div>
    <input type="number" class="form-control ui-maxw-170" id="svCampioni" name="numero_campioni" min="1" max="9999" inputmode="numeric" required value="<?php echo $d->valCampioni; ?>">
</div>
<?php endif; ?>
<?php if ($righe): ?>
<script nonce="<?php echo csp_nonce(); ?>">
(function () {
    var box = document.getElementById('svScelta'); if (!box) return;
    var tempo = document.getElementById('svTempo'), testo = document.getElementById('svTempoTesto');
    // Il tempo indicativo è il massimo dei giorni lavorativi dei servizi scelti
    function aggiorna() {
        var max = 0;
        box.querySelectorAll('.sv-riga').forEach(function (r) {
            var c = r.querySelector('.sv-casella'), g = parseInt(r.getAttribute('data-giorni'), 10);
            if (c.checked && g > max) max = g;
        });
        tempo.hidden = max === 0;
        testo.textContent = max === 0 ? '' : 'Tempo indicativo: fino a ' + max + (max === 1 ? ' giorno lavorativo' : ' giorni lavorativi');
    }
    box.addEventListener('change', function (e) {
        // scrivere una quantità sceglie anche il servizio
        if (e.target.classList.contains('sv-qta') && e.target.value !== '') e.target.closest('.sv-riga').querySelector('.sv-casella').checked = true;
        aggiorna();
    });
    aggiorna();
    // Almeno una voce: lo ricontrolla comunque il server, qui si evita solo di perdere quello che si è scritto
    var modulo = box.closest('form'), errore = document.getElementById('svErrore');
    if (modulo) modulo.addEventListener('submit', function (e) {
        var una = box.querySelector('.sv-casella:checked');
        errore.hidden = !!una;
        if (!una) { e.preventDefault(); box.scrollIntoView({ behavior: 'smooth', block: 'center' }); }
    });
})();
</script>
<?php endif; ?>
