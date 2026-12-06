<?php if (!($d ?? null) instanceof \App\Http\DatiVista) { exit; } // La pagina «Prenotazioni»: i collegamenti personali e le aree prenotabili divise per tipo. Dati: collegato (1/0), mie (titolo, testo, url, icona, colore), gruppi (titolo, icona, colore, aree: titolo, sottotitolo, url, risorse, nascosta), accedi (indirizzo dell'accesso), temaHtml: vedi PaginaPrenotazioni ?>
<?php echo $d->grezzo('temaHtml'); ?>
<div class="container my-4 ui-maxw-960" id="prenotazioni">
    <header class="ui-pagina-testa">
        <h1>Prenotazioni</h1>
        <p>Aule, laboratori e parco auto del Dipartimento: scegli quello che ti serve e prenota o invia la richiesta.</p>
    </header>

    <?php $mie = $d->elenco('mie'); if ($mie): ?>
    <section class="mb-4" aria-labelledby="pn-mie">
        <h2 class="ui-sezione mb-2" id="pn-mie">Per te</h2>
        <div class="row g-3">
            <?php foreach ($mie as $m): ?>
            <div class="col-md-6"><div class="ui-tessera" style="--tc:<?php echo $m->colore; ?>;">
                <span class="ui-tessera-icona" aria-hidden="true"><i class="fa <?php echo $m->icona; ?>"></i></span>
                <div class="ui-tessera-corpo">
                    <a href="<?php echo $m->url; ?>" class="ui-tessera-titolo stretched-link"><?php echo $m->titolo; ?></a>
                    <div class="ui-tessera-testo"><?php echo $m->testo; ?></div>
                </div>
            </div></div>
            <?php endforeach; ?>
        </div>
    </section>
    <?php elseif ((int) $d->collegato !== 1): ?>
    <div class="alert alert-light border small"><i class="fa fa-circle-info me-1" aria-hidden="true"></i>Per prenotare e per vedere le tue prenotazioni <a href="<?php echo $d->accedi; ?>">accedi con le credenziali di Ateneo</a>.</div>
    <?php endif; ?>

    <?php $gruppi = $d->elenco('gruppi'); if (!$gruppi): ?>
    <div class="alert alert-light border" id="pn-vuoto">Non ci sono ancora aule, laboratori o mezzi da prenotare qui.</div>
    <?php endif; ?>

    <?php foreach ($gruppi as $g): ?>
    <section class="mb-4" aria-labelledby="pn-<?php echo $g->chiave; ?>" id="gruppo-<?php echo $g->chiave; ?>">
        <h2 class="ui-sezione mb-2" id="pn-<?php echo $g->chiave; ?>"><i class="fa <?php echo $g->icona; ?> me-1" aria-hidden="true"></i><?php echo $g->titolo; ?></h2>
        <div class="row g-3">
            <?php foreach ($g->elenco('aree') as $a): ?>
            <div class="col-md-6"><div class="ui-tessera" style="--tc:<?php echo $g->colore; ?>;">
                <span class="ui-tessera-icona" aria-hidden="true"><i class="fa <?php echo $g->icona; ?>"></i></span>
                <div class="ui-tessera-corpo">
                    <a href="<?php echo $a->url; ?>" class="ui-tessera-titolo stretched-link"><?php echo $a->titolo; ?></a>
                    <?php if ((int) $a->nascosta === 1): ?><span class="badge text-bg-secondary ms-1">Nascosta</span><?php endif; ?>
                    <?php if ($a->sottotitolo !== ''): ?><div class="ui-tessera-testo"><?php echo $a->sottotitolo; ?></div><?php endif; ?>
                    <div class="ui-tessera-testo"><?php echo $a->risorse; ?><?php if ((int) $a->nascosta === 1): ?> · non è pubblica: la vedi perché la gestisci<?php endif; ?></div>
                </div>
            </div></div>
            <?php endforeach; ?>
        </div>
    </section>
    <?php endforeach; ?>
</div>
