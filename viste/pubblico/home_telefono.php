<?php if (!($d ?? null) instanceof \App\Http\DatiVista) { exit; } // la Home sul telefono (index.php, widget «telefono»). Dati: vedi App\Portale\HomeTelefono::dati() ?>
<section class="ui-home-tel" id="cosa-vuoi-fare" aria-labelledby="homeTelTitolo">
    <div class="ui-home-tel-testa">
        <div>
            <h2 id="homeTelTitolo">Cosa vuoi fare?</h2>
            <?php if ((int) $d->grezzo('entrato') === 1): ?><p>Ciao<?php echo $d->nome !== '' ? ', ' . $d->nome : ''; ?></p><?php endif; ?>
        </div>
        <?php if ((int) $d->grezzo('entrato') === 1): $n = (int) $d->grezzo('nonLette'); ?>
            <a class="ui-home-tel-campana" href="notifiche.php" aria-label="Notifiche<?php echo $n > 0 ? ': ' . $n . ' da leggere' : ''; ?>"><i class="fa fa-bell" aria-hidden="true"></i><?php if ($n > 0): ?><span class="ui-badge-rosso" aria-hidden="true"><?php echo $n > 99 ? '99+' : $n; ?></span><?php endif; ?></a>
        <?php endif; ?>
    </div>
    <?php if ((int) $d->grezzo('entrato') === 0): ?>
        <a class="ui-home-tel-accedi" href="area_personale.php">Accedi</a>
        <p class="ui-home-tel-nota">Entra per vedere le tue cose da fare, i tuoi eventi e le prenotazioni.</p>
        <div class="ui-home-tel-sono" role="group" aria-label="Sono">
            <span>Sono:</span>
            <?php foreach ($d->elenco('scelte') as $s): $attiva = (int) $s->grezzo('attiva') === 1; ?>
                <a href="<?php echo $s->url; ?>"<?php echo $attiva ? ' aria-current="true"' : ''; ?>><?php echo $s->nome; ?></a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
    <ul class="ui-home-tel-azioni">
        <?php foreach ($d->elenco('azioni') as $a): ?>
            <li><a href="<?php echo $a->link; ?>"><i class="fa <?php echo $a->icona; ?>" aria-hidden="true"></i><span><?php echo $a->titolo; ?></span><?php if ((int) $a->grezzo('accesso') === 1): ?><small>serve l'accesso</small><?php endif; ?></a></li>
        <?php endforeach; ?>
    </ul>
    <?php if ($d->grezzo('passo') !== null): $p = $d->passo; ?>
        <a class="ui-home-tel-passo" href="<?php echo $p->link; ?>">
            <span class="et">Il prossimo passo · <?php echo $p->gruppo; ?></span>
            <strong><?php echo $p->titolo; ?></strong>
            <span class="dett"><?php echo $p->sottotitolo; ?></span>
            <?php if ($p->scadenza !== ''): ?><span class="scad"><?php echo $p->scadenza; ?></span><?php endif; ?>
        </a>
    <?php endif; ?>
    <?php if ($d->elenco('cose')): ?>
        <h3>Da fare (<?php echo (int) $d->grezzo('totale'); ?>)</h3>
        <ul class="ui-home-tel-cose">
            <?php foreach ($d->elenco('cose') as $c): ?>
                <li><a href="<?php echo $c->link; ?>"><strong><?php echo $c->titolo; ?></strong><span class="dett"><?php echo $c->sottotitolo; ?></span><?php if ($c->scadenza !== ''): ?><span class="scad"><?php echo $c->scadenza; ?></span><?php endif; ?></a></li>
            <?php endforeach; ?>
        </ul>
        <p class="ui-home-tel-tutte"><a href="da_fare.php">Vedi tutte</a></p>
    <?php endif; ?>
</section>
