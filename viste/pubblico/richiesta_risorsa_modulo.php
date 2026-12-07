<?php if (!($d ?? null) instanceof \App\Http\DatiVista) { exit; } // «Invia una richiesta» a un laboratorio a campioni. Dati: id, nome, luogo, area, descrizione, indietro, errori, campoCsrf, avvisoHtml, temaHtml, campiHtml (i campi della risorsa, già disegnati), serviziHtml (la scelta dei servizi e delle analisi, già disegnata: viste/pubblico/_servizi_scelta, vuota se la risorsa non ne ha), valTitolo, valCampioni, valDescrizione, accept, estensioni, maxFile, maxAllegati: vedi PaginaRichiestaRisorsa ?>
<?php echo $d->grezzo('temaHtml'); ?>
<div class="container my-4 ui-maxw-760" id="richiesta-risorsa">
    <?php echo $d->grezzo('avvisoHtml'); ?>
    <header class="ui-pagina-testa">
        <a href="<?php echo $d->indietro; ?>" class="ui-indietro"><i class="fa fa-arrow-left me-1" aria-hidden="true"></i><?php echo $d->nome; ?></a>
        <h1>Invia una richiesta: <?php echo $d->nome; ?></h1>
        <p><?php echo $d->area; ?><?php if ($d->luogo !== ''): ?> · <?php echo $d->luogo; ?><?php endif; ?></p>
    </header>

    <div class="alert alert-light border small" role="note">
        <i class="fa fa-circle-info me-1" aria-hidden="true"></i><strong>Come funziona.</strong> Il laboratorio lavora i campioni in ordine di arrivo: dopo l'invio ti dirà quando pensa di consegnare.
        Ti scriviamo per email a ogni passo (presa in carico, lavorazione, pronto) e dalla pagina della richiesta puoi scrivere al laboratorio.
    </div>
    <?php if ($d->descrizione !== ''): ?><p class="small"><?php echo nl2br($d->descrizione); ?></p><?php endif; ?>

    <?php $errori = $d->elenco('errori'); if ($errori): ?>
    <div class="alert alert-danger" role="alert">
        <strong><i class="fa fa-triangle-exclamation me-1" aria-hidden="true"></i>La richiesta non è stata inviata:</strong>
        <ul class="mb-0"><?php foreach ($errori as $e): ?><li><?php echo $e; ?></li><?php endforeach; ?></ul>
    </div>
    <?php endif; ?>

    <form method="POST" action="richiesta_risorsa.php?risorsa=<?php echo (int) $d->id; ?>" enctype="multipart/form-data" class="card border-0 shadow-sm ui-modulo">
        <?php echo $d->grezzo('campoCsrf'); ?>
        <input type="hidden" name="risorsa" value="<?php echo (int) $d->id; ?>">
        <div class="card-body">
            <div class="row g-3">
                <div class="col-md-9">
                    <label class="form-label fw-bold" for="rqTitolo">Cosa chiedi, in breve *</label>
                    <div class="form-text mb-1">Per esempio «Analisi XRF di 6 campioni di roccia».</div>
                    <input type="text" class="form-control" id="rqTitolo" name="titolo" maxlength="200" required value="<?php echo $d->valTitolo; ?>">
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-bold" for="rqCampioni">Quanti campioni *</label>
                    <div class="form-text mb-1" id="rqCampioniAiuto">Quanti campioni porti in laboratorio.</div>
                    <input type="number" class="form-control" id="rqCampioni" aria-describedby="rqCampioniAiuto" name="numero_campioni" min="1" max="9999" inputmode="numeric" required value="<?php echo $d->valCampioni; ?>">
                </div>
                <div class="col-12">
                    <label class="form-label fw-bold" for="rqDescr">Descrizione</label>
                    <div class="form-text mb-1">Che tipo di campioni sono, che cosa ti serve sapere, eventuali urgenze.</div>
                    <textarea class="form-control" id="rqDescr" name="descrizione" rows="4" maxlength="5000"><?php echo $d->valDescrizione; ?></textarea>
                </div>
                <?php $serviziHtml = (string) $d->grezzo('serviziHtml'); if (trim($serviziHtml) !== ''): ?>
                <div class="col-12"><?php echo $serviziHtml; ?></div>
                <?php endif; ?>
                <?php $campiHtml = (string) $d->grezzo('campiHtml'); if ($campiHtml !== ''): ?>
                <div class="col-12"><div class="row g-2"><?php echo $campiHtml; ?></div></div>
                <?php endif; ?>
                <div class="col-12">
                    <label class="form-label fw-bold" for="rqFile">Allegati</label>
                    <div class="form-text mb-1">Fino a <?php echo (int) $d->maxAllegati; ?> file (<?php echo $d->estensioni; ?>), al massimo <?php echo $d->maxFile; ?> l'uno. Altri li potrai mandare dopo, nei messaggi.</div>
                    <input type="file" class="form-control" id="rqFile" name="allegati[]" multiple accept="<?php echo $d->accept; ?>">
                </div>
            </div>
        </div>
        <div class="card-footer bg-white d-flex flex-wrap gap-2">
            <button type="submit" class="btn btn-primary fw-bold"><i class="fa fa-paper-plane me-1" aria-hidden="true"></i>Invia la richiesta</button>
            <a href="<?php echo $d->indietro; ?>" class="btn btn-outline-secondary">Annulla</a>
        </div>
    </form>
</div>
