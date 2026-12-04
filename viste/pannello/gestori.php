<?php if (!($d ?? null) instanceof \App\Http\DatiVista) { exit; } // Dati: solo (nome del modulo o vuoto), tutti, campoCsrf (HTML), filtro, modulo, ricerca (HTML), vai, nuova, cerca, trovati, amministratori, schede, attese ?>
<?php $solo = $d->solo !== ''; $trovati = $d->elenco('trovati'); $amministratori = $d->elenco('amministratori'); $attese = $d->elenco('attese'); ?>
<div class="mb-3">
    <?php if ($solo): ?><a class="small fw-bold" href="<?php echo $d->tutti; ?>"><i class="fa fa-arrow-left me-1" aria-hidden="true"></i>Tutti i moduli</a><?php endif; ?>
    <h1 class="pn-titolo"><i class="fa fa-user-check me-2" aria-hidden="true"></i><?php echo $solo ? 'Chi gestisce «' . $d->solo . '»' : 'Chi gestisce cosa'; ?></h1>
    <p class="pn-aiuto">Cerca una persona, spunta cosa può gestire e salva.</p>
</div>

<section class="card border-0 shadow-sm mb-4" aria-labelledby="gstCerca"><div class="card-body">
    <h2 class="h5 fw-bold mb-3" id="gstCerca"><?php echo $solo ? 'Aggiungi persona' : 'Cerca una persona'; ?></h2>
    <div data-gst-vai="<?php echo $d->vai; ?>"><?php echo $d->grezzo('ricerca'); ?></div>
    <form method="GET" action="gestori.php" class="d-flex flex-wrap gap-2 align-items-center">
        <input type="hidden" name="p_id" value="<?php echo $d->filtro; ?>">
        <?php if ($solo): ?><input type="hidden" name="modulo" value="<?php echo $d->modulo; ?>"><?php endif; ?>
        <label class="small fw-bold" for="gstQ">Oppure tra chi è già entrato nel portale:</label>
        <input type="search" name="cerca" id="gstQ" class="form-control form-control-sm w-auto" minlength="2" maxlength="80" placeholder="Nome, cognome o email" value="<?php echo $d->cerca; ?>">
        <button type="submit" class="btn btn-sm btn-outline-secondary fw-bold">Cerca</button>
    </form>
    <p class="small mt-2 mb-0"><a href="<?php echo $d->nuova; ?>">Non la trovi? Scrivi nome ed email</a></p>
    <?php if ($d->cerca !== ''): ?>
        <?php if (!$trovati): ?>
            <p class="small text-secondary mt-2 mb-0">Nessun account trovato. Cercala nell'anagrafe di Ateneo: si abilita anche chi non è mai entrato.</p>
        <?php else: ?>
            <ul class="list-group mt-2">
            <?php foreach ($trovati as $t): ?>
                <li class="list-group-item d-flex flex-wrap align-items-center gap-2">
                    <span class="flex-grow-1"><strong><?php echo $t->nome; ?></strong> <span class="text-secondary small"><?php echo $t->email; ?></span>
                        <?php if ($t->nonVerificata !== ''): ?> <?php echo \App\Portale\Vista\Pannello::stato('email non verificata', 'attesa', 'fa-triangle-exclamation'); ?><?php endif; ?></span>
                    <a class="btn btn-sm btn-azione fw-bold" href="<?php echo $t->url; ?>" aria-label="Scegli <?php echo $t->nome; ?>">Scegli</a>
                </li>
            <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    <?php endif; ?>
</div></section>

<?php if ($amministratori): ?>
<section class="card border-0 shadow-sm mb-3" aria-labelledby="gstAdmin"><div class="card-body">
    <h2 class="h6 fw-bold mb-2" id="gstAdmin"><i class="fa fa-user-shield me-2" aria-hidden="true"></i>Amministratori <span class="text-secondary fw-normal">· possono tutto</span></h2>
    <div class="d-flex flex-wrap gap-3 small"><?php foreach ($amministratori as $a): ?><a href="<?php echo $a->url; ?>"><?php echo $a->nome; ?></a><?php endforeach; ?></div>
</div></section>
<?php endif; ?>

<div class="row g-3">
<?php foreach ($d->elenco('schede') as $s): $persone = $s->elenco('persone'); $uffici = $s->elenco('uffici'); ?>
    <div class="<?php echo $solo ? 'col-12' : 'col-xl-6'; ?>">
        <section class="card shadow-sm h-100 pn-gst-modulo" style="--mc: <?php echo $s->colore; ?>;" aria-labelledby="gstM_<?php echo $s->chiave; ?>"><div class="card-body">
            <h2 class="h5 fw-bold mb-2" id="gstM_<?php echo $s->chiave; ?>"><i class="fa <?php echo $s->icona; ?> me-2 pn-mc-testo" aria-hidden="true"></i><?php if ($solo): ?><?php echo $s->nome; ?><?php else: ?><a href="<?php echo $s->url; ?>"><?php echo $s->nome; ?></a><?php endif; ?></h2>
            <?php if ($s->nota !== ''): ?><p class="small text-secondary mb-2"><?php echo $s->nota; ?></p><?php endif; ?>
            <?php if (!$persone && !$uffici): ?>
                <p class="small text-secondary mb-0">Nessuno, oltre agli amministratori.</p>
            <?php endif; ?>
            <ul class="list-unstyled mb-0">
            <?php foreach ($persone as $p): ?>
                <li class="py-1 border-top"><a class="fw-bold" href="<?php echo $p->url; ?>"><?php echo $p->nome; ?></a>
                    <?php if ($p->attesa !== ''): ?> <?php echo \App\Portale\Vista\Pannello::stato('al primo accesso', 'attesa', 'fa-clock'); ?><?php endif; ?>
                    <div class="small text-secondary"><?php echo $p->testo; ?></div></li>
            <?php endforeach; ?>
            <?php foreach ($uffici as $u): ?>
                <li class="py-1 border-top"><span class="fw-bold"><?php echo $u->nome; ?></span>
                    <div class="small text-secondary"><?php echo $u->testo; ?> · <a href="uffici.php?p_id=<?php echo $d->filtro; ?>">dall'ufficio «<?php echo $u->ufficio; ?>»</a></div></li>
            <?php endforeach; ?>
            </ul>
            <?php if ((int) $s->altri > 0): ?><p class="small mt-2 mb-0"><a href="<?php echo $s->url; ?>">Dagli uffici: <?php echo $s->altri; ?></a></p><?php endif; ?>
        </div></section>
    </div>
<?php endforeach; ?>
</div>

<?php if ($attese): ?>
<section class="card border-0 shadow-sm mt-3" aria-labelledby="gstAttesa"><div class="card-body">
    <h2 class="h5 fw-bold mb-1" id="gstAttesa">In attesa del primo accesso</h2>
    <p class="small text-secondary">Vale da quando la persona entra nel portale con quell'email.</p>
    <ul class="list-unstyled mb-0">
    <?php foreach ($attese as $a): ?>
        <li class="py-2 border-top d-flex flex-wrap align-items-center gap-2">
            <span class="flex-grow-1"><strong><?php echo $a->nome; ?></strong> <span class="small text-secondary"><?php echo $a->email; ?></span><div class="small"><?php echo $a->testo; ?></div></span>
            <a class="btn btn-sm btn-outline-secondary fw-bold" href="<?php echo $a->url; ?>" aria-label="Cambia: <?php echo $a->nome; ?>">Cambia</a>
            <form method="POST" class="m-0"><?php echo $d->grezzo('campoCsrf'); ?><button type="submit" name="annulla_attesa" value="<?php echo $a->id; ?>" class="btn btn-sm btn-outline-danger fw-bold" data-conferma="Annullare l'abilitazione in attesa di <?php echo $a->nome; ?>?" aria-label="Annulla: <?php echo $a->nome; ?>">Annulla</button></form>
        </li>
    <?php endforeach; ?>
    </ul>
</div></section>
<?php endif; ?>

<script nonce="<?php echo csp_nonce(); ?>">
// Scelta la persona nell'anagrafe, si apre la sua scheda
document.querySelectorAll('[data-gst-vai]').forEach(function (box) {
    box.addEventListener('persona-scelta', function (e) { window.location.href = box.dataset.gstVai + encodeURIComponent(e.detail.id); });
});
</script>
