<?php if (!($d ?? null) instanceof \App\Http\DatiVista) { exit; } // una riga di Pulsanti da telefono. Dati: v (PaginaPulsantiTelefono::riga), i (numero della riga nel modulo; l'ordine salvato è quello delle righe)
$v = $d->v; $i = $d->i; $mio = (int) $v->grezzo('aggiunto') === 1; $gruppi = $v->elenco('gruppi'); $nome = $v->titolo !== '' ? $v->titolo : ($mio ? 'Pulsante nuovo' : $v->nome); ?>
<div class="border rounded p-3 bg-body" data-pulsante>
    <input type="hidden" name="voci[<?php echo $i; ?>][chiave]" value="<?php echo $v->chiave; ?>">
    <div class="d-flex align-items-center gap-2">
        <div class="form-check form-switch m-0 flex-grow-1">
            <input class="form-check-input" type="checkbox" role="switch" id="pt-acceso-<?php echo $i; ?>" name="voci[<?php echo $i; ?>][acceso]" value="1"<?php echo (int) $v->grezzo('acceso') === 1 ? ' checked' : ''; ?>>
            <label class="form-check-label fw-bold" for="pt-acceso-<?php echo $i; ?>"><?php echo $nome; ?></label>
        </div>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-fai="su" aria-label="Sposta su «<?php echo $nome; ?>»"><i class="fa fa-arrow-up" aria-hidden="true"></i></button>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-fai="giu" aria-label="Sposta giù «<?php echo $nome; ?>»"><i class="fa fa-arrow-down" aria-hidden="true"></i></button>
    </div>
    <?php if ($v->nota !== ''): ?><div class="small text-secondary mt-1"><?php echo $v->nota; ?></div><?php endif; ?>
    <details class="mt-2">
        <summary class="small fw-bold"><?php echo $gruppi ? 'Nome e chi lo vede' : 'Nome'; ?></summary>
        <div class="row g-2 mt-1">
            <div class="col-md-6"><label class="form-label small mb-1" for="pt-titolo-<?php echo $i; ?>">Nome del pulsante</label>
                <input type="text" class="form-control form-control-sm" id="pt-titolo-<?php echo $i; ?>" name="voci[<?php echo $i; ?>][titolo]" maxlength="40" value="<?php echo $v->titolo; ?>" placeholder="<?php echo $v->nome; ?>"></div>
            <?php if ($mio): ?>
                <div class="col-md-6"><label class="form-label small mb-1" for="pt-icona-<?php echo $i; ?>">Icona</label>
                    <select class="form-select form-select-sm" id="pt-icona-<?php echo $i; ?>" name="voci[<?php echo $i; ?>][icona]">
                        <?php foreach ($v->elenco('icone') as $ic): ?><option value="<?php echo $ic->chiave; ?>"<?php echo (int) $ic->grezzo('scelta') === 1 ? ' selected' : ''; ?>><?php echo $ic->nome; ?></option><?php endforeach; ?>
                    </select></div>
                <div class="col-12"><label class="form-label small mb-1" for="pt-link-<?php echo $i; ?>">Dove porta: una pagina del portale (es. modulistica.php) o un indirizzo https://</label>
                    <input type="text" class="form-control form-control-sm" id="pt-link-<?php echo $i; ?>" name="voci[<?php echo $i; ?>][link]" maxlength="500" value="<?php echo $v->link; ?>"></div>
            <?php endif; ?>
            <?php if ($gruppi): ?>
                <fieldset class="col-12"><legend class="small mb-1 fs-6">Chi lo vede</legend>
                    <div class="d-flex flex-wrap gap-3">
                    <?php foreach ($gruppi as $g): ?>
                        <div class="form-check m-0"><input class="form-check-input" type="checkbox" id="pt-<?php echo $g->chiave; ?>-<?php echo $i; ?>" name="voci[<?php echo $i; ?>][chi][]" value="<?php echo $g->chiave; ?>"<?php echo (int) $g->grezzo('scelto') === 1 ? ' checked' : ''; ?>><label class="form-check-label small" for="pt-<?php echo $g->chiave; ?>-<?php echo $i; ?>"><?php echo $g->nome; ?></label></div>
                    <?php endforeach; ?>
                    </div></fieldset>
            <?php endif; ?>
            <?php if ($mio): ?><div class="col-12"><button type="button" class="btn btn-sm btn-outline-danger" data-fai="togli"><i class="fa fa-trash me-1" aria-hidden="true"></i>Togli questo pulsante</button></div><?php endif; ?>
        </div>
    </details>
</div>
