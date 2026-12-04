<?php if (!($d ?? null) instanceof \App\Http\DatiVista) { exit; } // Dati: nome, email, campo, valore, senzaAccount, amministratore, nonVerificata, senzaAnagrafe, nuova, dagliUffici, campoCsrf (HTML), azione, indietro, moduli ?>
<div class="mb-3">
    <a class="small fw-bold" href="<?php echo $d->indietro; ?>"><i class="fa fa-arrow-left me-1" aria-hidden="true"></i>Chi gestisce cosa</a>
    <h1 class="pn-titolo"><i class="fa fa-user-check me-2" aria-hidden="true"></i><?php echo $d->nuova !== '' ? 'Persona esterna' : $d->nome; ?></h1>
    <p class="pn-aiuto"><?php echo $d->nuova !== '' ? 'Scrivi nome ed email, spunta cosa può gestire e salva.' : $d->email; ?></p>
    <?php if ($d->dagliUffici !== ''): ?><p class="small mb-2"><strong>Dagli uffici:</strong> <?php echo $d->dagliUffici; ?></p><?php endif; ?>
    <?php if ($d->senzaAccount !== '' && $d->nuova === ''): ?><div class="alert alert-info small mb-0">Non è ancora entrato nel portale: quello che spunti vale dal primo accesso con questa email.</div><?php endif; ?>
    <?php if ($d->nonVerificata !== ''): ?><div class="alert alert-warning small mb-0">L'email di questo account è stata scritta a mano e mai confermata: controlla che sia davvero la persona che cerchi.</div><?php endif; ?>
</div>

<?php if ($d->amministratore !== ''): ?>
    <div class="alert alert-light border"><i class="fa fa-user-shield me-2" aria-hidden="true"></i>È amministratore: può già tutto.</div>
<?php else: ?>
<form method="POST" action="<?php echo $d->azione; ?>" id="gstScheda">
    <?php echo $d->grezzo('campoCsrf'); ?>
    <input type="hidden" name="<?php echo $d->campo; ?>" value="<?php echo $d->valore; ?>">
    <?php if ($d->nuova !== ''): ?>
        <div class="card border-0 shadow-sm mb-3"><div class="card-body row g-2">
            <div class="col-md-6"><label class="form-label small fw-bold" for="gstNome">Nome e cognome</label><input type="text" name="nome" id="gstNome" class="form-control" maxlength="200" required autocomplete="off"></div>
            <div class="col-md-6"><label class="form-label small fw-bold" for="gstEmail">Email</label><input type="email" name="email" id="gstEmail" class="form-control" maxlength="150" required autocomplete="off"></div>
            <div class="col-12 small text-secondary">Vale dal primo accesso al portale con questa email. Se c'è già un account o un'abilitazione in attesa con questa email, si apre quella scheda senza salvare.</div>
        </div></div>
    <?php endif; ?>
    <div class="row g-3">
    <?php foreach ($d->elenco('moduli') as $m): $k = $m->chiave; $aree = $m->elenco('aree'); ?>
        <div class="col-12">
            <fieldset class="card shadow-sm pn-gst-modulo<?php echo $m->scelto !== '' ? ' pn-gst-scelto' : ''; ?>" style="--mc: <?php echo $m->colore; ?>;">
                <legend class="visually-hidden"><?php echo $m->nome; ?></legend>
                <div class="card-body">
                <h2 class="h5 fw-bold mb-2"><i class="fa <?php echo $m->icona; ?> me-2 pn-mc-testo" aria-hidden="true"></i><?php echo $m->nome; ?></h2>
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" name="modulo[]" value="<?php echo $k; ?>" id="m_<?php echo $k; ?>"<?php echo $m->intero !== '' ? ' checked' : ''; ?><?php echo $m->scelto !== '' ? ' autofocus' : ''; ?>>
                    <label class="form-check-label fw-bold" for="m_<?php echo $k; ?>">Tutto il modulo</label>
                    <?php if ($m->nota !== ''): ?><div class="small text-secondary"><?php echo $m->nota; ?></div><?php endif; ?>
                </div>
                <?php foreach ($m->elenco('funzioni') as $f): ?>
                    <div class="form-check mt-1">
                        <input class="form-check-input" type="checkbox" name="funzione[]" value="<?php echo $f->chiave; ?>" id="f_<?php echo $f->chiave; ?>"<?php echo $f->spuntata !== '' ? ' checked' : ''; ?>>
                        <label class="form-check-label" for="f_<?php echo $f->chiave; ?>"><?php echo $f->nome; ?></label>
                        <div class="small text-secondary"><?php echo $f->descrizione; ?><?php if ($f->nota !== ''): ?> <em><?php echo $f->nota; ?></em><?php endif; ?></div>
                    </div>
                <?php endforeach; ?>
                <?php if ($aree): ?>
                    <details class="mt-2"<?php echo $m->aperte !== '' ? ' open' : ''; ?>>
                        <summary class="fw-bold small">Solo alcune aree<?php echo (int) $m->assegnate > 0 ? ' (' . $m->assegnate . ')' : ''; ?></summary>
                        <?php foreach ($aree as $a): $n = 'area[' . $a->id . ']'; ?>
                            <div class="pn-gst-area border-top py-2">
                                <div class="d-flex flex-wrap align-items-center gap-3" role="radiogroup" aria-label="<?php echo $a->titolo; ?>">
                                    <span class="fw-bold pn-gst-nome"><?php echo $a->titolo; ?></span>
                                    <label class="form-check m-0"><input class="form-check-input" type="radio" name="<?php echo $n; ?>[scelta]" value="niente"<?php echo $a->come === 'niente' ? ' checked' : ''; ?>> niente</label>
                                    <label class="form-check m-0"><input class="form-check-input pn-gst-tutta" type="radio" name="<?php echo $n; ?>[scelta]" value="tutta"<?php echo $a->come === 'tutta' ? ' checked' : ''; ?>> tutta l'area</label>
                                    <label class="form-check m-0"><input class="form-check-input pn-gst-parte" type="radio" name="<?php echo $n; ?>[scelta]" value="parte"<?php echo $a->come === 'parte' ? ' checked' : ''; ?>> solo una parte</label>
                                </div>
                                <div class="pn-gst-avviso alert alert-danger small py-1 px-2 mt-2 mb-0" role="alert" hidden>Hai scelto «solo una parte»: spunta almeno una cosa qui sotto, oppure scegli «niente».</div>
                                <div class="pn-gst-parte-corpo ms-3 mt-2">
                                    <label class="form-check"><input class="form-check-input" type="checkbox" name="<?php echo $n; ?>[tipi][]" value="progetti"<?php echo $a->progetti !== '' ? ' checked' : ''; ?>> tutti i progetti</label>
                                    <label class="form-check"><input class="form-check-input" type="checkbox" name="<?php echo $n; ?>[tipi][]" value="eventi"<?php echo $a->eventi !== '' ? ' checked' : ''; ?>> tutti gli eventi</label>
                                    <?php $gruppi = $a->elenco('gruppi'); if ($gruppi): ?>
                                        <div class="small fw-bold mt-2">Attività scelte</div>
                                        <div class="pn-gst-elenco border rounded p-2">
                                        <?php foreach ($gruppi as $g): ?>
                                            <div class="small text-secondary text-uppercase"><?php echo $g->titolo; ?></div>
                                            <?php foreach ($g->elenco('attivita') as $x): ?>
                                                <label class="form-check small"><input class="form-check-input" type="checkbox" name="<?php echo $n; ?>[attivita][]" value="<?php echo $x->id; ?>"<?php echo $x->spuntata !== '' ? ' checked' : ''; ?>> <?php echo $x->titolo; ?><?php echo $x->archiviata !== '' ? ' (archiviata)' : ''; ?></label>
                                            <?php endforeach; ?>
                                        <?php endforeach; ?>
                                        </div>
                                    <?php endif; ?>
                                </div>
                                <?php if ($a->chiediEmail !== ''): ?>
                                    <label class="form-check small mt-1 ms-3 pn-gst-email"><input class="form-check-input" type="checkbox" name="<?php echo $n; ?>[email]" value="1"<?php echo $a->riceve !== '' ? ' checked' : ''; ?>> riceve le email delle prenotazioni</label>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </details>
                <?php endif; ?>
                </div>
            </fieldset>
        </div>
    <?php endforeach; ?>
    </div>
    <div class="pn-gst-salva"><button type="submit" name="salva" value="1" class="btn btn-azione fw-bold px-5"><i class="fa fa-check me-1" aria-hidden="true"></i>Salva</button></div>
</form>
<script nonce="<?php echo csp_nonce(); ?>">
// «Solo una parte» senza spunte: si avvisa accanto all'area prima di inviare, così le spunte già messe non si perdono (il server ricontrolla)
(function () {
    var scheda = document.getElementById('gstScheda');
    function vuota(area) {
        return area.querySelector('.pn-gst-parte').checked && !area.querySelector('.pn-gst-parte-corpo input:checked');
    }
    scheda.addEventListener('submit', function (e) {
        var prima = null;
        scheda.querySelectorAll('.pn-gst-area').forEach(function (area) {
            var manca = vuota(area);
            area.querySelector('.pn-gst-avviso').hidden = !manca;
            if (!manca) return;
            area.closest('details').open = true;
            prima = prima || area;
        });
        if (!prima) return;
        e.preventDefault();
        prima.querySelector('.pn-gst-parte').focus();
        prima.scrollIntoView({ block: 'center' });
    });
    scheda.addEventListener('change', function (e) {
        var area = e.target.closest('.pn-gst-area');
        if (area && !vuota(area)) area.querySelector('.pn-gst-avviso').hidden = true;
    });
})();
</script>
<?php endif; ?>
