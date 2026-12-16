<?php if (!($d ?? null) instanceof \App\Http\DatiVista) { exit; } // «Sono:» e i pulsanti, uguali sul telefono e sul computer. Dati: scelte, azioni (App\Portale\HomeTelefono::pulsanti()) ?>
<?php if ($d->elenco('scelte')): ?>
    <div class="ui-home-tel-sono" role="group" aria-label="Sono">
        <span>Sono:</span>
        <?php foreach ($d->elenco('scelte') as $s): $attiva = (int) $s->grezzo('attiva') === 1; ?>
            <a href="<?php echo $s->url; ?>"<?php echo $attiva ? ' aria-current="true"' : ''; ?>><?php echo $s->nome; ?></a>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
<ul class="ui-home-tel-azioni">
    <?php foreach ($d->elenco('azioni') as $a): ?>
        <li><a href="<?php echo $a->link; ?>" data-uso="<?php echo $a->chiave; ?>"><i class="fa <?php echo $a->icona; ?>" aria-hidden="true"></i><span><?php echo $a->titolo; ?></span><?php if ((int) $a->grezzo('accesso') === 1): ?><small>serve l'accesso</small><?php endif; ?></a></li>
    <?php endforeach; ?>
</ul>
