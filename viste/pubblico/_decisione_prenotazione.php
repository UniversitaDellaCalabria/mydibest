<?php if (!($d ?? null) instanceof \App\Http\DatiVista) { exit; } // «Cosa puoi fare» nella scheda di una prenotazione (R13: dopo i dati, prima dei messaggi): per primo «Modifica» (il modulo di modifica, chiuso; vuoto se chi guarda non può modificare), poi Approva, Rifiuta (motivo obbligatorio) e Annulla, solo quelli permessi a chi guarda. Un modulo per azione; senza niente da fare la sezione non c'è. Dati: modificaHtml (_modifica_prenotazione, già pronto), pagina (il file che riceve il modulo), codice, azioni (azione, testo, motivo: 0 niente / 1 obbligatorio / 2 facoltativo, pericolo, valMotivo, serie: quante altre prenotazioni della serie sono ancora aperte (0 = niente casella), valSerie), campoCsrf: vedi ServizioSchedaPrenotazione e PaginaPrenotazioneRisorsa ?>
<?php $azioni = $d->elenco('azioni'); if ($azioni || $d->modificaHtml !== ''): ?>
<section class="mb-4" id="azioni" aria-labelledby="titolo-azioni">
    <h2 class="ui-sezione mb-2" id="titolo-azioni">Cosa puoi fare</h2>
    <?php echo $d->grezzo('modificaHtml'); ?>
    <?php if ($azioni): ?>
    <div class="row g-3">
    <?php foreach ($azioni as $a): ?>
        <div class="col-md-6">
            <form method="POST" action="<?php echo $d->pagina; ?>?c=<?php echo $d->codice; ?>" class="card border-0 shadow-sm h-100 m-0"<?php if ($a->azione === 'annulla'): ?> data-conferma="Annullare la prenotazione? Chi l'ha fatta riceve un'email e non si può riaprire." data-conferma-pulsante="Sì, annulla" data-conferma-livello="pericolo"<?php endif; ?>>
                <?php echo $d->grezzo('campoCsrf'); ?>
                <input type="hidden" name="c" value="<?php echo $d->codice; ?>">
                <input type="hidden" name="azione" value="<?php echo $a->azione; ?>">
                <div class="card-body">
                    <h3 class="h6 fw-bold"><?php echo $a->testo; ?></h3>
                    <?php if ((int) $a->motivo === 1): ?>
                    <label class="form-label small fw-bold" for="az-<?php echo $a->azione; ?>-motivo">Motivo * <span class="fw-normal text-secondary">(lo legge chi ha prenotato)</span></label>
                    <textarea class="form-control mb-2" id="az-<?php echo $a->azione; ?>-motivo" name="motivo" rows="3" maxlength="500" required><?php echo $a->valMotivo; ?></textarea>
                    <?php elseif ((int) $a->motivo === 2): ?>
                    <label class="form-label small fw-bold" for="az-<?php echo $a->azione; ?>-motivo">Nota per chi ha prenotato <span class="fw-normal text-secondary">(facoltativa)</span></label>
                    <input type="text" class="form-control mb-2" id="az-<?php echo $a->azione; ?>-motivo" name="motivo" maxlength="500" value="<?php echo $a->valMotivo; ?>">
                    <?php endif; ?>
                    <?php if ((int) $a->serie > 0): ?>
                    <div class="form-check small">
                        <input class="form-check-input" type="checkbox" name="tutta_serie" value="1" id="az-<?php echo $a->azione; ?>-serie"<?php echo (int) $a->valSerie === 1 ? ' checked' : ''; ?>>
                        <label class="form-check-label" for="az-<?php echo $a->azione; ?>-serie">Vale per tutta la serie (ci sono altre <?php echo (int) $a->serie; ?> prenotazioni ancora aperte)</label>
                    </div>
                    <?php endif; ?>
                </div>
                <div class="card-footer bg-white">
                    <button type="submit" class="btn btn-sm fw-bold <?php echo (int) $a->pericolo === 1 ? 'btn-outline-danger' : 'btn-success'; ?>"><?php echo $a->testo; ?></button>
                </div>
            </form>
        </div>
    <?php endforeach; ?>
    </div>
    <?php endif; ?>
</section>
<?php endif; ?>
