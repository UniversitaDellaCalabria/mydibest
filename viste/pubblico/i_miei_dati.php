<?php if (!($d ?? null) instanceof \App\Http\DatiVista) { exit; } // aperto direttamente: niente. Dati: sezioni, errore, massimo, campoCsrf, dipartimento, contatto, contattoEmail ?>
<style>
.md-sezione { border: 1px solid #e2e8f0; border-radius: 12px; background: #fff; margin-bottom: 10px; }
.md-sezione > summary { cursor: pointer; padding: 12px 16px; font-weight: 700; }
.md-corpo { padding: 0 16px 14px; }
.md-voce { border-top: 1px solid #e2e8f0; padding: 10px 0; margin: 0; }
.md-voce dt { font-weight: 600; font-size: .85rem; color: #475569; }
.md-voce dd { margin: 0 0 6px; overflow-wrap: anywhere; }
</style>
<div class="container my-4" style="max-width: 900px;">
    <nav aria-label="Percorso" class="mb-3 small"><a href="area_personale.php">Area personale</a> <span class="text-secondary mx-1">/</span> I miei dati</nav>
    <h1 class="fw-bold mb-1">I miei dati</h1>
    <p class="text-secondary">I dati che il portale ha su di te, divisi per argomento, e per quanto tempo si conservano. Non ci sono i dati di altre persone (nomi degli operatori, dei partecipanti di un gruppo, note interne). <a href="privacy.php">Privacy e cookie</a>.</p>

    <?php if ($d->errore !== ''): ?><div class="alert alert-warning" role="alert"><?php echo $d->errore; ?></div><?php endif; ?>

    <div class="card border-0 bg-light p-3 mb-4">
        <h2 class="h5 fw-bold mb-1">Scarica i miei dati</h2>
        <p class="small text-secondary mb-2">Il file JSON si può leggere con un altro programma; il PDF è da leggere e stampare. Contengono tutto quello che vedi in questa pagina. Al massimo <?php echo $d->massimo; ?> scaricamenti al giorno.</p>
        <form data-risponde-file method="post" action="i_miei_dati.php" class="d-flex flex-wrap gap-2">
            <?php echo $d->grezzo('campoCsrf'); ?>
            <button type="submit" name="formato" value="json" class="btn btn-primary fw-bold"><i class="fa fa-file-code me-1" aria-hidden="true"></i>Scarica (JSON)</button>
            <button type="submit" name="formato" value="pdf" class="btn btn-outline-primary fw-bold"><i class="fa fa-file-pdf me-1" aria-hidden="true"></i>Scarica il riepilogo (PDF)</button>
        </form>
    </div>

    <?php foreach ($d->elenco('sezioni') as $s): ?>
    <details class="md-sezione">
        <summary><?php echo $s->titolo; ?> <span class="badge bg-secondary ms-1"><?php echo $s->quanti; ?></span></summary>
        <div class="md-corpo">
            <p class="small mb-2"><strong>Conservazione:</strong> <?php echo $s->conservazione; ?></p>
            <?php if ($s->link !== ''): ?><p class="small mb-2"><a href="<?php echo $s->link; ?>">Aprili in «<?php echo $s->link_testo; ?>»</a></p><?php endif; ?>
            <?php $elementi = $s->elenco('elementi'); if (!$elementi): ?><p class="text-secondary mb-0">Nessun dato.</p><?php endif; ?>
            <?php foreach ($elementi as $e): ?>
            <dl class="md-voce">
                <?php foreach ($e->elenco('righe') as $riga): ?>
                <dt><?php echo $riga->etichetta; ?></dt>
                <dd><?php echo nl2br($riga->valore); ?></dd>
                <?php endforeach; ?>
            </dl>
            <?php endforeach; ?>
        </div>
    </details>
    <?php endforeach; ?>

    <div class="card p-3 mt-4">
        <h2 class="h5 fw-bold mb-2">Vuoi correggere o cancellare dei dati?</h2>
        <p class="mb-2">Alcuni li cambi tu da <a href="profilo.php">Il mio profilo</a>. Per il resto, o per dati che non trovi qui, scrivi al Dipartimento<?php if ($d->dipartimento !== ''): ?> (<?php echo $d->dipartimento; ?>)<?php endif; ?>.</p>
        <?php if ($d->contatto !== ''): ?>
            <p class="mb-2 fw-semibold"><?php echo $d->contatto; ?></p>
            <?php if ($d->contattoEmail !== ''): ?><p class="mb-2"><a class="btn btn-sm btn-outline-secondary fw-bold" href="mailto:<?php echo $d->contattoEmail; ?>"><i class="fa fa-envelope me-1" aria-hidden="true"></i>Scrivi un'email</a></p><?php endif; ?>
        <?php else: ?>
            <p class="mb-2"><a href="contatti.php">Chi contattare per cosa</a></p>
        <?php endif; ?>
        <p class="small text-secondary mb-0">I tuoi diritti e il Responsabile della protezione dei dati sono indicati nell'<a href="privacy.php#diritti">informativa sulla privacy</a>.</p>
    </div>
</div>
