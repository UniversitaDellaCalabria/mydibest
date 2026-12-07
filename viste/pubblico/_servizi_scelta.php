<?php if (!($d ?? null) instanceof \App\Http\DatiVista) { exit; } // La scelta dei servizi e delle analisi di un laboratorio (e, se serve, del numero di campioni) dentro il modulo di prenotazione o di richiesta. Dati: righe (id, nome, descrizione, max, giorni, scelto, qta), mostraCampioni (0/1: per la richiesta il campo «Quanti campioni» sta già nel suo modulo), valCampioni: vedi ServizioServiziRisorsa::righeModulo. U1: la quantità compare solo per le voci spuntate (senza JS sempre) e mai se il massimo è 1 (vale 1); con più di 8 voci c'è «Cerca un'analisi» (solo con JS) ?>
<?php $righe = $d->elenco('righe'); $conCerca = count($righe) > 8; ?>
<?php if ($righe): ?>
<fieldset class="border rounded p-3 mb-1 sv-scelta" id="svScelta">
    <legend class="fs-6 fw-bold float-none w-auto px-2 mb-1">Servizi e analisi *</legend>
    <div class="form-text mb-2">Scegli almeno una voce e, se serve, la quantità (per esempio quanti campioni).</div>
    <?php if ($conCerca): ?>
    <div class="mb-2 sv-cerca" hidden>
        <label class="form-label" for="svCerca">Cerca un'analisi</label>
        <div class="form-text" id="svCercaAiuto">Scrivi una parola del nome: l'elenco si accorcia mentre scrivi. Le voci già spuntate restano.</div>
        <input type="search" class="form-control" id="svCerca" autocomplete="off" aria-describedby="svCercaAiuto" aria-controls="svScelta">
        <div class="small text-secondary mt-1" id="svNessuna" aria-live="polite" hidden>Nessuna voce con queste parole.</div>
    </div>
    <?php endif; ?>
    <?php foreach ($righe as $s): $solo_una = $s->max === '1'; ?>
    <div class="row g-2 align-items-center py-1 border-top sv-riga" data-giorni="<?php echo $s->giorni; ?>">
        <div class="col-12<?php echo $solo_una ? '' : ' col-md-8'; ?>">
            <div class="form-check m-0">
                <input class="form-check-input sv-casella" type="checkbox" name="sv_scelto[<?php echo (int) $s->id; ?>]" value="1" id="svS<?php echo (int) $s->id; ?>"<?php echo (int) $s->scelto === 1 ? ' checked' : ''; ?>>
                <label class="form-check-label fw-semibold" for="svS<?php echo (int) $s->id; ?>"><?php echo $s->nome; ?></label>
            </div>
            <?php if ($s->descrizione !== ''): ?><div class="small text-secondary ms-4"><?php echo $s->descrizione; ?></div><?php endif; ?>
            <?php if ($s->giorni !== ''): ?><div class="small text-secondary ms-4"><i class="fa fa-clock me-1" aria-hidden="true"></i>circa <?php echo $s->giorni; ?> <?php echo $s->giorni === '1' ? 'giorno lavorativo' : 'giorni lavorativi'; ?></div><?php endif; ?>
        </div>
        <?php if (!$solo_una): ?>
        <div class="col-12 col-md-4 sv-qta-box">
            <label class="visually-hidden" for="svQ<?php echo (int) $s->id; ?>">Quantità: <?php echo $s->nome; ?></label>
            <div class="input-group input-group-sm">
                <span class="input-group-text">Quantità</span>
                <input type="number" class="form-control sv-qta" name="sv_qta[<?php echo (int) $s->id; ?>]" id="svQ<?php echo (int) $s->id; ?>" min="1"<?php echo $s->max !== '' ? ' max="' . $s->max . '"' : ''; ?> inputmode="numeric" placeholder="1" value="<?php echo $s->qta; ?>">
            </div>
            <?php if ($s->max !== ''): ?><div class="form-text">al massimo <?php echo $s->max; ?></div><?php endif; ?>
        </div>
        <?php endif; ?>
    </div>
    <?php endforeach; ?>
    <div class="text-danger small fw-bold mt-2" id="svErrore" role="alert" hidden>Scegli almeno un servizio o un'analisi.</div>
    <p class="small fw-semibold mb-0 mt-2" id="svTempo" aria-live="polite" hidden><i class="fa fa-hourglass-half me-1" aria-hidden="true"></i><span id="svTempoTesto"></span></p>
</fieldset>
<?php endif; ?>
<?php if ((int) $d->mostraCampioni === 1): ?>
<div class="mt-2">
    <label class="form-label fw-bold" for="svCampioni">Quanti campioni *</label>
    <div class="form-text mb-1" id="svCampioniAiuto">Quanti campioni porti in laboratorio.</div>
    <input type="number" class="form-control ui-maxw-170" id="svCampioni" aria-describedby="svCampioniAiuto" name="numero_campioni" min="1" max="9999" inputmode="numeric" required value="<?php echo $d->valCampioni; ?>">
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
    // La quantità si vede solo per le voci spuntate (senza JS si vede sempre); quando compare, il cursore ci va sopra
    function quantita(r, fuoco) {
        var q = r.querySelector('.sv-qta-box'); if (!q) return;
        q.hidden = !r.querySelector('.sv-casella').checked;
        if (fuoco && !q.hidden) q.querySelector('.sv-qta').focus();
    }
    box.addEventListener('change', function (e) {
        // scrivere una quantità sceglie anche il servizio
        if (e.target.classList.contains('sv-qta') && e.target.value !== '') e.target.closest('.sv-riga').querySelector('.sv-casella').checked = true;
        if (e.target.classList.contains('sv-casella')) quantita(e.target.closest('.sv-riga'), false);
        aggiorna();
    });
    box.querySelectorAll('.sv-riga').forEach(function (r) { quantita(r, false); });
    aggiorna();
    // «Cerca un'analisi» (più di 8 voci): filtra mentre si scrive, senza badare a maiuscole e accenti; le voci spuntate non spariscono mai
    var cerca = document.getElementById('svCerca');
    if (cerca) {
        var nessuna = document.getElementById('svNessuna');
        var piano = function (t) { return (t || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase(); };
        cerca.closest('.sv-cerca').hidden = false;
        cerca.addEventListener('input', function () {
            var parole = piano(cerca.value).split(/\s+/).filter(Boolean), viste = 0;
            box.querySelectorAll('.sv-riga').forEach(function (r) {
                var testo = piano(r.textContent), si = r.querySelector('.sv-casella').checked || parole.every(function (p) { return testo.indexOf(p) >= 0; });
                r.hidden = !si; if (si) viste++;
            });
            nessuna.hidden = viste > 0;
        });
        // Invio nella casella di ricerca non manda il modulo
        cerca.addEventListener('keydown', function (e) { if (e.key === 'Enter') e.preventDefault(); });
    }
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
