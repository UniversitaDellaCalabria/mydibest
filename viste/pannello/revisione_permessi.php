<?php if (!($d ?? null) instanceof \App\Http\DatiVista) { exit; } // Dati: area, campoCsrf (HTML), ultima (data o vuota), daFare (0/1), persone, fermi, confermati (numeri), righe (ancora, chiave, persona, email, permesso, dal, ultimo, togli, fermo, confermato) ?>
<?php $area = (int) $d->area; $righe = $d->elenco('righe'); ?>
<ul class="nav nav-pills gap-1 mb-3 flex-wrap" style="--bs-nav-pills-link-active-bg:#1e293b;">
<?php foreach (\App\Portale\Pannello\MenuModuli::SCHEDE_SISTEMA as $file => [$ico, $nome]): $on = $file === 'revisione_permessi.php'; ?>
    <li class="nav-item"><a class="nav-link fw-bold ui-fs-85<?php echo $on ? ' active' : ' bg-light text-dark'; ?>" href="<?php echo $file; ?>?p_id=<?php echo $area; ?>"<?php echo $on ? ' aria-current="page"' : ''; ?>><i class="fa <?php echo $ico; ?> me-1" aria-hidden="true"></i><?php echo $nome; ?></a></li>
<?php endforeach; ?>
</ul>

<div class="d-flex flex-wrap align-items-start justify-content-between gap-2 mb-3">
    <div><h1 class="pn-titolo"><i class="fa fa-user-shield me-2" aria-hidden="true"></i>Revisione dei permessi</h1>
        <p class="pn-aiuto">Chi può fare più di un utente normale. Ogni sei mesi conferma o togli ogni permesso, poi premi «Revisione finita».
            In giallo chi non accede da più di 12 mesi (o non ha mai fatto l'accesso).</p></div>
    <?php echo \App\Portale\Vista\Pannello::scarica('revisione_permessi.php?p_id=' . $area, 'Scarica', true); ?>
</div>

<p class="mb-3">
    <?php echo $d->ultima !== '' ? 'Ultima revisione: <strong>' . $d->ultima . '</strong>.' : 'Nessuna revisione registrata.'; ?>
    <?php if ((int) $d->daFare === 1) { echo \App\Portale\Vista\Pannello::stato('Da fare', 'attesa', 'fa-clock'); } ?>
    <span class="text-secondary">· Permessi: <?php echo count($righe); ?> · persone: <?php echo $d->persone; ?> · in giallo: <?php echo $d->fermi; ?> · confermati: <?php echo $d->confermati; ?></span>
</p>

<?php if (!$righe): ?>
    <?php echo \App\Portale\Vista\Pannello::vuoto('Nessun permesso oltre a quelli di un utente normale.', 'fa-user-shield'); ?>
<?php else: ?>
<div class="card border-0 shadow-sm mb-3"><div class="table-responsive"><table class="table align-middle mb-0">
    <thead><tr><th scope="col">Persona</th><th scope="col">Può fare</th><th scope="col">Da quando</th><th scope="col">Ultimo accesso</th><th scope="col"><span class="visually-hidden">Azioni</span></th></tr></thead>
    <tbody>
    <?php foreach ($righe as $x): ?>
        <tr id="<?php echo $x->ancora; ?>"<?php echo (int) $x->fermo === 1 ? ' class="table-warning"' : ''; ?>>
            <td><strong><?php echo $x->persona; ?></strong><?php if ($x->email !== ''): ?><div class="small text-secondary"><?php echo $x->email; ?></div><?php endif; ?></td>
            <td><?php echo $x->permesso; ?></td>
            <td class="text-nowrap"><?php echo $x->dal; ?></td>
            <td class="text-nowrap"><?php echo $x->ultimo; ?></td>
            <td><div class="d-flex flex-wrap gap-2 justify-content-end align-items-center">
                <?php if ((int) $x->confermato === 1): ?>
                    <?php echo \App\Portale\Vista\Pannello::stato('Confermato', 'ok', 'fa-check'); ?>
                <?php else: ?>
                    <form method="POST" class="m-0"><?php echo $d->grezzo('campoCsrf'); ?><button type="submit" name="conferma" value="<?php echo $x->chiave; ?>" class="btn btn-sm btn-outline-secondary fw-bold" aria-label="Confermo: <?php echo $x->persona; ?>, <?php echo $x->permesso; ?>">Confermo</button></form>
                <?php endif; ?>
                <?php if ((int) $x->togli === 1): ?>
                <form method="POST" class="m-0"><?php echo $d->grezzo('campoCsrf'); ?><button type="submit" name="togli" value="<?php echo $x->chiave; ?>" class="btn btn-sm btn-outline-danger fw-bold" data-conferma="Togliere a <?php echo $x->persona; ?>: <?php echo $x->permesso; ?>?" data-conferma-livello="pericolo" data-conferma-pulsante="Sì, togli" aria-label="Togli: <?php echo $x->persona; ?>, <?php echo $x->permesso; ?>">Togli</button></form>
                <?php endif; ?>
            </div></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table></div></div>
<?php endif; ?>

<form method="POST" class="m-0"><?php echo $d->grezzo('campoCsrf'); ?>
    <button type="submit" name="finita" value="1" class="btn btn-azione fw-bold" data-conferma="Registrare oggi come data dell'ultima revisione dei permessi?"><i class="fa fa-check-double me-1" aria-hidden="true"></i>Revisione finita</button>
</form>
