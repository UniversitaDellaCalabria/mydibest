<?php if (!($d ?? null) instanceof \App\Http\DatiVista) { exit; } // Dati: area, anno, inCorso (0/1), scarica (indirizzo), anni (valore, scelto), eventi (area, eventi, turni, iscrizioni, presenze), altri (modulo, voce, valore) ?>
<?php $area = (int) $d->area; $eventi = $d->elenco('eventi'); $altri = $d->elenco('altri'); ?>
<ul class="nav nav-pills gap-1 mb-3 flex-wrap" style="--bs-nav-pills-link-active-bg:#1e293b;">
<?php foreach (\App\Portale\Pannello\MenuModuli::SCHEDE_SISTEMA as $file => [$ico, $nome]): $on = $file === 'rapporto_annuale.php'; ?>
    <li class="nav-item"><a class="nav-link fw-bold ui-fs-85<?php echo $on ? ' active' : ' bg-light text-dark'; ?>" href="<?php echo $file; ?>?p_id=<?php echo $area; ?>"<?php echo $on ? ' aria-current="page"' : ''; ?>><i class="fa <?php echo $ico; ?> me-1" aria-hidden="true"></i><?php echo $nome; ?></a></li>
<?php endforeach; ?>
</ul>

<div class="d-flex flex-wrap align-items-start justify-content-between gap-2 mb-3">
    <div><h1 class="pn-titolo"><i class="fa fa-chart-column me-2" aria-hidden="true"></i>Rapporto annuale <?php echo $d->anno; ?></h1>
        <p class="pn-aiuto">I numeri dell'anno solare presi dal portale, per le relazioni di fine anno e la terza missione.
            Gli eventi contano i turni che si tengono nell'anno; le iscrizioni sono quelle confermate.<?php echo (int) $d->inCorso === 1 ? ' L\'anno è in corso: i numeri crescono fino al 31 dicembre.' : ''; ?></p></div>
    <div class="d-flex flex-wrap gap-2 align-items-start">
        <form method="GET" class="d-flex gap-2 align-items-center m-0">
            <input type="hidden" name="p_id" value="<?php echo $area; ?>">
            <label class="small fw-bold" for="raAnno">Anno</label>
            <select class="form-select form-select-sm w-auto" id="raAnno" name="anno">
                <?php foreach ($d->elenco('anni') as $a): ?><option value="<?php echo $a->valore; ?>"<?php echo (int) $a->scelto === 1 ? ' selected' : ''; ?>><?php echo $a->valore; ?></option><?php endforeach; ?>
            </select>
            <button type="submit" class="btn btn-sm btn-outline-secondary fw-bold">Mostra</button>
        </form>
        <?php echo \App\Portale\Vista\Pannello::scarica((string) $d->grezzo('scarica')); ?>
    </div>
</div>

<h2 class="h5 fw-bold mt-2">Eventi, area per area</h2>
<?php if (!$eventi): ?>
    <?php echo \App\Portale\Vista\Pannello::vuoto('Nessun turno di evento in quest\'anno.', 'fa-calendar'); ?>
<?php else: ?>
<div class="card border-0 shadow-sm mb-4"><div class="table-responsive"><table class="table align-middle mb-0">
    <thead><tr><th scope="col">Area</th><th scope="col" class="text-end">Eventi</th><th scope="col" class="text-end">Turni</th><th scope="col" class="text-end">Iscrizioni</th><th scope="col" class="text-end">Presenze</th></tr></thead>
    <tbody>
    <?php foreach ($eventi as $e): $tot = $e->area === 'Totale'; ?>
        <tr<?php echo $tot ? ' class="fw-bold table-light"' : ''; ?>>
            <td><?php echo $e->area; ?></td>
            <td class="text-end"><?php echo $e->eventi; ?></td>
            <td class="text-end"><?php echo $e->turni; ?></td>
            <td class="text-end"><?php echo $e->iscrizioni; ?></td>
            <td class="text-end"><?php echo $e->presenze; ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table></div></div>
<?php endif; ?>

<h2 class="h5 fw-bold">Gli altri moduli</h2>
<div class="card border-0 shadow-sm mb-3"><div class="table-responsive"><table class="table align-middle mb-0">
    <thead><tr><th scope="col">Modulo</th><th scope="col">Voce</th><th scope="col" class="text-end">Numero</th></tr></thead>
    <tbody>
    <?php foreach ($altri as $x): ?>
        <tr><td><?php echo $x->modulo; ?></td><td><?php echo $x->voce; ?></td><td class="text-end fw-bold"><?php echo $x->valore; ?></td></tr>
    <?php endforeach; ?>
    </tbody>
</table></div></div>
<p class="small text-secondary">«—» vuol dire che il numero non si è potuto leggere (il modulo non è attivo su questa copia del portale).</p>
