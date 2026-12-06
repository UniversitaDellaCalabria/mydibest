<?php if (!($d ?? null) instanceof \App\Http\DatiVista) { exit; } // Griglia degli orari settimanali di una risorsa (due fasce al giorno): la usano il pannello (admin/risorse.php) e «Gestisci la risorsa». Dati: righe (giorno, nome, dalle1, alle1, dalle2, alle2: vedi ServizioGestioneRisorse::righeOrari) ?>
<div class="table-responsive">
    <table class="table table-sm align-middle mb-0 ui-maxw-640">
        <thead class="small table-light"><tr><th>Giorno</th><th>Dalle</th><th>Alle</th><th>Dalle</th><th>Alle</th></tr></thead>
        <tbody>
        <?php foreach ($d->elenco('righe') as $r): ?>
            <tr><th class="small fw-bold"><?php echo $r->nome; ?></th>
                <td><input type="time" class="form-control form-control-sm" name="dalle_<?php echo $r->giorno; ?>_1" value="<?php echo $r->dalle1; ?>" aria-label="<?php echo $r->nome; ?>, fascia 1, dalle"></td>
                <td><input type="time" class="form-control form-control-sm" name="alle_<?php echo $r->giorno; ?>_1" value="<?php echo $r->alle1; ?>" aria-label="<?php echo $r->nome; ?>, fascia 1, alle"></td>
                <td><input type="time" class="form-control form-control-sm" name="dalle_<?php echo $r->giorno; ?>_2" value="<?php echo $r->dalle2; ?>" aria-label="<?php echo $r->nome; ?>, fascia 2, dalle"></td>
                <td><input type="time" class="form-control form-control-sm" name="alle_<?php echo $r->giorno; ?>_2" value="<?php echo $r->alle2; ?>" aria-label="<?php echo $r->nome; ?>, fascia 2, alle"></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
