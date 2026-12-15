<?php if (!($d ?? null) instanceof \App\Http\DatiVista) { exit; } // «Notifiche». Dati: csrfToken, nonLette, avvisi (id, titolo, testo, categoria, quando, letta) ?>
<style>
.nt-riga { display: block; width: 100%; padding: 14px 16px; border: 1px solid var(--ui-bordo); border-radius: 14px; background: var(--ui-card); color: var(--ui-testo); text-align: left; overflow-wrap: anywhere; }
.nt-riga.nuova { border-left: 6px solid var(--ui-rosso); }
.nt-riga.nuova .nt-titolo { font-weight: 700; }
.nt-titolo, .nt-testo { display: block; }
.nt-testo, .nt-dove { color: var(--ui-testo-2); font-size: .9rem; }
</style>
<div class="container my-4" style="max-width: 760px;">
    <nav aria-label="Percorso" class="mb-3 small"><a href="area_personale.php">Area personale</a> <span class="text-secondary mx-1">/</span> Notifiche</nav>
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <h1 class="h2 fw-bold mb-0">Notifiche</h1>
        <?php if ((int) $d->grezzo('nonLette') > 0): ?>
            <form method="post" action="notifiche.php"><input type="hidden" name="csrf_token" value="<?php echo $d->csrfToken; ?>">
                <button class="btn btn-outline-secondary btn-sm" name="azione" value="tutte">Segna tutte come lette (<?php echo (int) $d->grezzo('nonLette'); ?>)</button></form>
        <?php endif; ?>
    </div>
    <?php $avvisi = $d->elenco('avvisi'); if (!$avvisi): ?>
        <div class="alert alert-light border">Non hai ancora ricevuto notifiche.</div>
    <?php else: ?>
        <form method="post" action="notifiche.php" class="d-grid gap-2"><input type="hidden" name="csrf_token" value="<?php echo $d->csrfToken; ?>">
            <?php foreach ($avvisi as $a): $nuova = (int) $a->grezzo('letta') === 0; ?>
                <button class="nt-riga<?php echo $nuova ? ' nuova' : ''; ?>" name="id" value="<?php echo $a->id; ?>">
                    <span class="nt-dove"><?php echo $a->categoria; ?> · <?php echo $a->quando; ?><?php if ($nuova): ?><span class="visually-hidden"> · da leggere</span><?php endif; ?></span>
                    <span class="nt-titolo"><?php echo $a->titolo; ?></span>
                    <?php if ($a->testo !== ''): ?><span class="nt-testo"><?php echo $a->testo; ?></span><?php endif; ?>
                </button>
            <?php endforeach; ?>
        </form>
        <p class="small text-secondary mt-3">Qui restano gli avvisi degli ultimi 90 giorni (al massimo 50). Per riceverli sul telefono, attiva <a href="profilo.php#avvisi-dispositivo">le notifiche dal profilo</a>.</p>
    <?php endif; ?>
</div>
