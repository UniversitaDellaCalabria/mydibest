<?php if (!($d ?? null) instanceof \App\Http\DatiVista) { exit; } // Dati: area, periodo, periodi (valore, nome, scelto), dal, al, acceso (0/1), primoGiorno ('' = nessuno), scarica, vuoto (HTML, '' se ci sono dati), pagine (titolo, righe[nome, valore, variazione, barra], nascoste, totale), pulsanti (nome, acceso, n, valore, variazione, barra), maiUsati, rapide (nome, valore, variazione, barra), dispositivi e gruppi (nome, valore, variazione, barra), moduli (nome, iniziati, inviati, varIniziati, varInviati, suCento, barra). Vedi PaginaUso ?>
<?php $area = (int) $d->area; ?>
<style>
    .uso-barra { display: block; height: 8px; border-radius: 4px; background: var(--dibest-bordo); overflow: hidden; margin-top: 4px; }
    .uso-barra > span { display: block; height: 100%; background: var(--dibest-blu-testo); }
    .uso-tabella { table-layout: fixed; width: 100%; }
    .uso-tabella th, .uso-tabella td { overflow-wrap: anywhere; vertical-align: top; }
    .uso-tabella th.uso-numero { width: 8.5rem; }
    .uso-var { display: block; font-size: .78rem; font-weight: 400; color: var(--dibest-testo-secondario); }
    @media (max-width: 575px) { .uso-tabella th.uso-numero { width: 6rem; } }
</style>
<ul class="nav nav-pills gap-1 mb-3 flex-wrap" style="--bs-nav-pills-link-active-bg:#1e293b;">
<?php foreach (\App\Portale\Pannello\MenuModuli::SCHEDE_SISTEMA as $file => [$ico, $nome]): $on = $file === 'uso.php'; ?>
    <li class="nav-item"><a class="nav-link fw-bold ui-fs-85<?php echo $on ? ' active' : ' bg-light text-dark'; ?>" href="<?php echo $file; ?>?p_id=<?php echo $area; ?>"<?php echo $on ? ' aria-current="page"' : ''; ?>><i class="fa <?php echo $ico; ?> me-1" aria-hidden="true"></i><?php echo $nome; ?></a></li>
<?php endforeach; ?>
</ul>

<div class="d-flex flex-wrap align-items-start justify-content-between gap-2 mb-3">
    <div><h1 class="pn-titolo"><i class="fa fa-chart-simple me-2" aria-hidden="true"></i>Uso del portale</h1>
        <p class="pn-aiuto">Il conteggio è <strong><?php echo (int) $d->acceso === 1 ? 'acceso' : 'spento'; ?></strong> (<a href="sistema.php?p_id=<?php echo $area; ?>#uso"><?php echo (int) $d->acceso === 1 ? 'si spegne dalla pagina Sistema' : 'si accende dalla pagina Sistema'; ?></a>).
            <?php echo $d->primoGiorno !== '' ? 'Ci sono dati dal ' . $d->primoGiorno . '.' : 'Non ci sono ancora dati.'; ?></p>
        <p class="pn-aiuto">Sono aperture, non persone. Le schermate proprie dell'app Android non sono contate.</p></div>
    <?php if ($d->vuoto === ''): ?><?php echo \App\Portale\Vista\Pannello::scarica((string) $d->grezzo('scarica')); ?><?php endif; ?>
</div>

<nav aria-label="Periodo" class="mb-3">
    <ul class="nav nav-pills gap-1 flex-wrap">
    <?php foreach ($d->elenco('periodi') as $p): $on = (int) $p->scelto === 1; ?>
        <li class="nav-item"><a class="nav-link py-1 fw-bold<?php echo $on ? ' active' : ' border'; ?>" href="uso.php?p_id=<?php echo $area; ?>&amp;periodo=<?php echo $p->valore; ?>"<?php echo $on ? ' aria-current="page"' : ''; ?>><?php echo $p->nome; ?></a></li>
    <?php endforeach; ?>
    </ul>
    <p class="small text-secondary mb-0 mt-1">Dal <?php echo $d->dal; ?> al <?php echo $d->al; ?>. Sotto ogni numero c'è la variazione sullo stesso numero di giorni subito prima.</p>
</nav>

<?php if ($d->vuoto !== ''): ?>
    <?php echo $d->grezzo('vuoto'); ?>
<?php else: ?>

<h2 class="h5 fw-bold">Le pagine più aperte</h2>
<div class="row g-3 mb-4">
<?php foreach ($d->elenco('pagine') as $blocco): $righe = $blocco->elenco('righe'); ?>
    <div class="col-xl-6"><div class="card border-0 shadow-sm h-100"><div class="card-body p-2">
        <h3 class="h6 fw-bold px-2 pt-2"><?php echo $blocco->titolo; ?></h3>
        <?php if (!$righe): ?><p class="small text-secondary px-2 mb-2">Nessuna apertura nel periodo.</p><?php else: ?>
        <table class="table mb-1 uso-tabella">
            <thead><tr><th scope="col">Pagina</th><th scope="col" class="text-end uso-numero">Aperture</th></tr></thead>
            <tbody>
            <?php foreach ($righe as $x): ?>
                <tr><td><?php echo $x->nome; ?><span class="uso-barra" aria-hidden="true"><span style="width:<?php echo (int) $x->barra; ?>%"></span></span></td>
                    <td class="text-end fw-bold"><?php echo $x->valore; ?><span class="uso-var"><?php echo $x->variazione; ?></span></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
        <?php if ((int) $blocco->nascoste > 0): ?><p class="small px-2 mb-2"><a href="uso.php?p_id=<?php echo $area; ?>&amp;periodo=<?php echo $d->periodo; ?>&amp;tutte=1">Mostra tutte (<?php echo $blocco->totale; ?>)</a></p><?php endif; ?>
    </div></div></div>
<?php endforeach; ?>
</div>

<h2 class="h5 fw-bold">I pulsanti «Cosa vuoi fare?»</h2>
<?php if ($d->maiUsati !== ''): ?>
    <div class="alert alert-warning small" role="note"><i class="fa fa-triangle-exclamation me-1" aria-hidden="true"></i><strong>Accesi e mai usati in questo periodo:</strong> <?php echo $d->maiUsati; ?>.</div>
<?php endif; ?>
<div class="card border-0 shadow-sm mb-4"><div class="card-body p-2">
    <table class="table mb-0 uso-tabella">
        <thead><tr><th scope="col">Pulsante</th><th scope="col" class="text-end uso-numero">Volte premuto</th></tr></thead>
        <tbody>
        <?php foreach ($d->elenco('pulsanti') as $x): ?>
            <tr><td><?php echo $x->nome; ?><?php if (!(int) $x->acceso): ?> <span class="badge text-bg-secondary">spento</span><?php endif; ?><?php if ((int) $x->n === 0): ?> <span class="badge text-bg-warning">mai usato</span><?php endif; ?>
                    <span class="uso-barra" aria-hidden="true"><span style="width:<?php echo (int) $x->barra; ?>%"></span></span></td>
                <td class="text-end fw-bold"><?php echo $x->valore; ?><span class="uso-var"><?php echo $x->variazione; ?></span></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div></div>

<h2 class="h5 fw-bold">Azioni rapide</h2>
<p class="small text-secondary">I pulsanti «Fai subito» sotto le tessere di «Il mio lavoro».</p>
<div class="card border-0 shadow-sm mb-4"><div class="card-body p-2">
    <table class="table mb-0 uso-tabella">
        <thead><tr><th scope="col">Azione</th><th scope="col" class="text-end uso-numero">Volte premuto</th></tr></thead>
        <tbody>
        <?php foreach ($d->elenco('rapide') as $x): ?>
            <tr><td><?php echo $x->nome; ?><span class="uso-barra" aria-hidden="true"><span style="width:<?php echo (int) $x->barra; ?>%"></span></span></td>
                <td class="text-end fw-bold"><?php echo $x->valore; ?><span class="uso-var"><?php echo $x->variazione; ?></span></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div></div>

<h2 class="h5 fw-bold">Da che cosa e chi</h2>
<p class="small text-secondary">Aperture di pagina. Per gruppo di persone i numeri da 1 a 4 non si mostrano.</p>
<div class="row g-3 mb-4">
<?php foreach (['dispositivi' => ['Dispositivo', 'Telefono, computer e app'], 'gruppi' => ['Gruppo', 'Gruppi di persone']] as $quali => [$colonna, $titolo]): ?>
    <div class="col-xl-6"><div class="card border-0 shadow-sm h-100"><div class="card-body p-2">
        <h3 class="h6 fw-bold px-2 pt-2"><?php echo $titolo; ?></h3>
        <table class="table mb-0 uso-tabella">
            <thead><tr><th scope="col"><?php echo $colonna; ?></th><th scope="col" class="text-end uso-numero">Aperture</th></tr></thead>
            <tbody>
            <?php foreach ($d->elenco($quali) as $x): ?>
                <tr><td><?php echo $x->nome; ?><span class="uso-barra" aria-hidden="true"><span style="width:<?php echo (int) $x->barra; ?>%"></span></span></td>
                    <td class="text-end fw-bold"><?php echo $x->valore; ?><span class="uso-var"><?php echo $x->variazione; ?></span></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div></div></div>
<?php endforeach; ?>
</div>

<h2 class="h5 fw-bold">I moduli: iniziati e inviati</h2>
<p class="small text-secondary">«Iniziato» = qualcuno ha cominciato a compilare; «inviato» = la richiesta è stata salvata. La barra è la quota che arriva in fondo.</p>
<div class="card border-0 shadow-sm mb-3"><div class="card-body p-2">
    <table class="table mb-0 uso-tabella">
        <thead><tr><th scope="col">Modulo</th><th scope="col" class="text-end uso-numero">Iniziati</th><th scope="col" class="text-end uso-numero">Inviati</th></tr></thead>
        <tbody>
        <?php foreach ($d->elenco('moduli') as $x): ?>
            <tr><td><?php echo $x->nome; ?><span class="uso-var">Su 100 iniziati arrivano in fondo: <strong><?php echo $x->suCento; ?></strong></span>
                    <span class="uso-barra" aria-hidden="true"><span style="width:<?php echo (int) $x->barra; ?>%"></span></span></td>
                <td class="text-end fw-bold"><?php echo $x->iniziati; ?><span class="uso-var"><?php echo $x->varIniziati; ?></span></td>
                <td class="text-end fw-bold"><?php echo $x->inviati; ?><span class="uso-var"><?php echo $x->varInviati; ?></span></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div></div>
<?php endif; ?>
