<?php if (!($d ?? null) instanceof \App\Http\DatiVista) { exit; } // Il modulo con cui chi gestisce la risorsa modifica una prenotazione (il primo pulsante di «Cosa puoi fare», _decisione_prenotazione: chiuso, aperto solo dopo un errore): quando (giorno, ora, slot oppure inizio e fine per un mezzo), motivo, servizi, campioni, campi e una nota. Dati: pagina (il file che riceve il modulo), codice, periodo (0/1), valGiorno, valOra, valSlot, maxSlot, minutiSlot, valInizio, valFine, chiedeMotivo, valMotivo, chiedeDescrizione, valDescrizione, serviziHtml, campiHtml, valNota, errori, aperto, campoCsrf: vedi PartiSchedaPrenotazione ?>
<div class="mb-3" id="modifica">
    <details class="card border-0 shadow-sm"<?php echo (int) $d->aperto === 1 ? ' open' : ''; ?>>
        <summary class="card-body fw-bold" id="pr-modifica"><i class="fa fa-pen-to-square me-1" aria-hidden="true"></i>Modifica la prenotazione <span class="fw-normal text-secondary small">· chi l'ha fatta riceve un'email con il prima e il dopo</span></summary>
        <form method="POST" action="<?php echo $d->pagina; ?>?c=<?php echo $d->codice; ?>#modifica" class="card-body border-top ui-modulo" id="pr-modulo-modifica">
            <?php echo $d->grezzo('campoCsrf'); ?>
            <input type="hidden" name="c" value="<?php echo $d->codice; ?>">
            <input type="hidden" name="azione" value="modifica">
            <?php $errori = $d->elenco('errori'); if ($errori): ?>
            <div class="alert alert-danger" role="alert">
                <strong><i class="fa fa-triangle-exclamation me-1" aria-hidden="true"></i>La prenotazione non è stata modificata:</strong>
                <ul class="mb-0"><?php foreach ($errori as $e): ?><li><?php echo $e; ?></li><?php endforeach; ?></ul>
            </div>
            <?php endif; ?>

            <?php if ((int) $d->periodo === 1): ?>
            <div class="row g-3 mb-3">
                <div class="col-md-6">
                    <label class="form-label fw-bold" for="mdInizio">Dal *</label>
                    <input type="datetime-local" class="form-control" id="mdInizio" name="inizio" required value="<?php echo $d->valInizio; ?>">
                </div>
                <div class="col-md-6">
                    <label class="form-label fw-bold" for="mdFine">Al *</label>
                    <input type="datetime-local" class="form-control" id="mdFine" name="fine" required value="<?php echo $d->valFine; ?>">
                </div>
            </div>
            <?php else: ?>
            <div class="row g-3 mb-3">
                <div class="col-sm-4">
                    <label class="form-label fw-bold" for="mdGiorno">Giorno *</label>
                    <input type="date" class="form-control" id="mdGiorno" name="giorno" required value="<?php echo $d->valGiorno; ?>">
                </div>
                <div class="col-sm-4">
                    <label class="form-label fw-bold" for="mdOra">Ora di inizio *</label>
                    <input type="time" class="form-control" id="mdOra" name="ora" required value="<?php echo $d->valOra; ?>">
                </div>
                <div class="col-sm-4">
                    <label class="form-label fw-bold" for="mdSlot">Durata (in slot da <?php echo (int) $d->minutiSlot; ?> minuti) *</label>
                    <input type="number" class="form-control" id="mdSlot" name="slot" min="1" max="<?php echo (int) $d->maxSlot; ?>" inputmode="numeric" required value="<?php echo $d->valSlot; ?>">
                    <div class="form-text">Da 1 a <?php echo (int) $d->maxSlot; ?>.</div>
                </div>
            </div>
            <?php endif; ?>

            <div class="mb-3">
                <label class="form-label fw-bold" for="mdMotivo">Motivo<?php echo (int) $d->chiedeMotivo === 1 ? ' *' : ''; ?></label>
                <input type="text" class="form-control" id="mdMotivo" name="motivo" maxlength="500"<?php echo (int) $d->chiedeMotivo === 1 ? ' required' : ''; ?> value="<?php echo $d->valMotivo; ?>">
            </div>

            <?php if ((int) $d->chiedeDescrizione === 1): ?>
            <div class="mb-3">
                <label class="form-label fw-bold" for="mdDescrizione">Descrizione <span class="fw-normal text-secondary">(facoltativa)</span></label>
                <textarea class="form-control" id="mdDescrizione" name="descrizione" rows="3" maxlength="5000"><?php echo $d->valDescrizione; ?></textarea>
            </div>
            <?php endif; ?>

            <?php if ($d->serviziHtml !== ''): ?><div class="mb-3"><?php echo $d->grezzo('serviziHtml'); ?></div><?php endif; ?>
            <?php if ($d->campiHtml !== ''): ?><div class="mb-3"><?php echo $d->grezzo('campiHtml'); ?></div><?php endif; ?>

            <div class="mb-3">
                <label class="form-label fw-bold" for="mdNota">Nota per chi ha prenotato <span class="fw-normal text-secondary">(facoltativa)</span></label>
                <div class="form-text mb-1">Per esempio perché hai cambiato l'orario: va nell'email e nella cronologia.</div>
                <input type="text" class="form-control" id="mdNota" name="nota" maxlength="500" value="<?php echo $d->valNota; ?>">
            </div>
            <button type="submit" class="btn btn-primary fw-bold"><i class="fa fa-floppy-disk me-1" aria-hidden="true"></i>Salva le modifiche</button>
        </form>
    </details>
</div>
