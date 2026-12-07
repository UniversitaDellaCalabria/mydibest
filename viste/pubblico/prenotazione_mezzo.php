<?php if (!($d ?? null) instanceof \App\Http\DatiVista) { exit; } // La scheda del viaggio di una prenotazione, in quest'ordine (R13): la prenotazione (in cima a che punto è e la nota, poi i dati), «Cosa puoi fare» (Modifica, Approva, Rifiuta, Annulla), ritiro e riconsegna (solo con l'interruttore del mezzo acceso: ritiro = 1), il diario di bordo a tratte, le altre informazioni, la verifica e in fondo i messaggi. Dati: codice, risorsa, luogo, area, chi, quando, motivo, ritiro, punto, classePunto, ritirata, riconsegnata, fineOriginale, km, ultimiKm, kmProposti, puoRitirare, puoRiconsegnare, aspettaRitiro, errore, chiedeTratta e rt (partenza_luogo, arrivo_luogo, km_iniziali, litri, note: la riconsegna che chiede anche la prima tratta del diario, D2), nota, decisioneHtml («Cosa puoi fare» con il modulo di modifica di chi gestisce: _decisione_prenotazione), cronologiaHtml (messaggi, cronologia e casella: _cronologia_prenotazione), valKm, campoCsrf, avvisoHtml, temaHtml, indietro, testoIndietro; diario: diarioAttivo, tratte (id, data, conducente, partenza, arrivo, kmIniziali, kmFinali, percorsi, litri, note, autore, puoCambiare, inCorrezione), nTratte, totKm, totLitri, puoScrivere, puoCambiareDiario, puoVerificare, verificato, verificatoDa, verificatoIl, compilatoDa, campiTestataHtml, haCampiTestata, modificaId, f (data, conducente, partenza_luogo, partenza_ora, arrivo_luogo, arrivo_ora, km_iniziali, km_finali, litri, note), dalGiorno, alGiorno, erroreTratta, erroreTestata, erroreVerifica: vedi PaginaMezzo ?>
<?php echo $d->grezzo('temaHtml'); ?>
<?php $ritiro = (int) $d->ritiro === 1; $diario = (int) $d->diarioAttivo === 1; ?>
<div class="container my-4 ui-maxw-960" id="prenotazione-mezzo">
    <?php echo $d->grezzo('avvisoHtml'); ?>
    <header class="ui-pagina-testa">
        <a href="<?php echo $d->indietro; ?>" class="ui-indietro"><i class="fa fa-arrow-left me-1" aria-hidden="true"></i><?php echo $d->testoIndietro; ?></a>
        <h1><?php echo $d->risorsa; ?></h1>
        <p><?php echo $d->area; ?><?php if ($d->luogo !== ''): ?> · <?php echo $d->luogo; ?><?php endif; ?> · prenotazione <strong><?php echo $d->codice; ?></strong></p>
    </header>

    <?php if ($d->errore !== ''): ?>
    <div class="alert alert-danger" role="alert"><i class="fa fa-triangle-exclamation me-1" aria-hidden="true"></i><?php echo $d->errore; ?></div>
    <?php endif; ?>

    <section class="card border-0 shadow-sm mb-4" aria-labelledby="mz-punto">
        <div class="card-body">
            <h2 class="ui-sezione mb-2" id="mz-punto">La prenotazione</h2>
            <?php if ($ritiro): ?><div class="mb-2"><span class="badge fs-6 <?php echo $d->classePunto; ?>"><?php echo $d->punto; ?></span></div><?php endif; ?>
            <?php if ($d->nota !== ''): ?><div class="alert alert-light border small mb-3"><strong>Nota di chi gestisce il mezzo:</strong> <?php echo $d->nota; ?></div><?php endif; ?>
            <dl class="row small mb-0">
                <dt class="col-sm-4">Prenotata da</dt><dd class="col-sm-8"><?php echo $d->chi; ?></dd>
                <dt class="col-sm-4">Periodo</dt><dd class="col-sm-8"><?php echo $d->quando; ?></dd>
                <?php if ($d->fineOriginale !== ''): ?><dt class="col-sm-4">Fine prenotata</dt><dd class="col-sm-8"><?php echo $d->fineOriginale; ?> <span class="text-secondary">(riconsegnato prima: il mezzo è tornato libero)</span></dd><?php endif; ?>
                <?php if ($d->motivo !== ''): ?><dt class="col-sm-4">Motivo</dt><dd class="col-sm-8"><?php echo $d->motivo; ?></dd><?php endif; ?>
                <?php if ($d->ritirata !== ''): ?><dt class="col-sm-4">Ritirato il</dt><dd class="col-sm-8"><?php echo $d->ritirata; ?></dd><?php endif; ?>
                <?php if ($d->riconsegnata !== ''): ?><dt class="col-sm-4">Riconsegnato il</dt><dd class="col-sm-8"><?php echo $d->riconsegnata; ?><?php if ($d->km !== ''): ?> · <?php echo $d->km; ?> km<?php endif; ?></dd><?php endif; ?>
            </dl>
        </div>
    </section>

    <?php echo $d->grezzo('decisioneHtml'); ?>

    <?php if ((int) $d->puoRitirare === 1): ?>
    <section class="card border-0 shadow-sm mb-4" aria-labelledby="mz-ritiro">
        <form method="POST" action="prenotazione_mezzo.php?c=<?php echo $d->codice; ?>" class="m-0">
            <?php echo $d->grezzo('campoCsrf'); ?>
            <input type="hidden" name="c" value="<?php echo $d->codice; ?>">
            <input type="hidden" name="azione" value="ritira">
            <div class="card-body">
                <h2 class="ui-sezione mb-2" id="mz-ritiro">Ritiro</h2>
                <p class="small mb-0">Premi il pulsante quando prendi il mezzo: serve a sapere che è partito.</p>
            </div>
            <div class="card-footer bg-white"><button type="submit" class="btn btn-primary fw-bold"><i class="fa fa-key me-1" aria-hidden="true"></i>Ho ritirato il mezzo</button></div>
        </form>
    </section>
    <?php elseif ((int) $d->aspettaRitiro === 1): ?>
    <p class="small text-secondary"><i class="fa fa-clock me-1" aria-hidden="true"></i>Il ritiro si segna da 1 ora prima dell'inizio della prenotazione.</p>
    <?php endif; ?>

    <?php if ((int) $d->puoRiconsegnare === 1): ?>
    <section class="card border-0 shadow-sm mb-4" aria-labelledby="mz-riconsegna">
        <form method="POST" action="prenotazione_mezzo.php?c=<?php echo $d->codice; ?>" class="m-0 ui-modulo">
            <?php echo $d->grezzo('campoCsrf'); ?>
            <input type="hidden" name="c" value="<?php echo $d->codice; ?>">
            <input type="hidden" name="azione" value="riconsegna">
            <div class="card-body">
                <?php if ((int) $d->chiedeTratta === 1): ?>
                <h2 class="ui-sezione mb-2" id="mz-riconsegna">Riconsegna e diario di bordo</h2>
                <p class="small mb-3">Il diario di questo viaggio è ancora vuoto: scrivi da dove sei partito, dove sei arrivato e i km. Riconsegna e diario si salvano insieme.</p>
                <div class="row g-3">
                    <div class="col-md-6"><label class="form-label fw-bold" for="mz-cond">Chi guidava</label><div class="form-text mb-1">Cognome e nome di chi ha guidato (se lo lasci vuoto vale chi ha prenotato)</div><input type="text" class="form-control" id="mz-cond" name="t_conducente" maxlength="200" list="mz-dl-conducenti" autocomplete="off" value="<?php echo $d->rt->conducente; ?>"><datalist id="mz-dl-conducenti"><?php foreach ($d->elenco('nominativi') as $nom): ?><option value="<?php echo $nom; ?>"><?php endforeach; ?></datalist></div>
                    <div class="col-md-6 d-none d-md-block"></div>
                    <div class="col-md-6"><label class="form-label fw-bold" for="mz-pl">Luogo di partenza *</label><div class="form-text mb-1">Da dove sei partito con il mezzo</div><input type="text" class="form-control" id="mz-pl" name="t_partenza_luogo" required maxlength="200" value="<?php echo $d->rt->partenza_luogo; ?>"></div>
                    <div class="col-md-6"><label class="form-label fw-bold" for="mz-al">Luogo di arrivo *</label><div class="form-text mb-1">Dove sei arrivato (le altre tappe, se ci sono, nelle note)</div><input type="text" class="form-control" id="mz-al" name="t_arrivo_luogo" required maxlength="200" value="<?php echo $d->rt->arrivo_luogo; ?>"></div>
                    <div class="col-6 col-md-3"><label class="form-label fw-bold" for="mz-ki">Km iniziali *</label><div class="form-text mb-1">Al contachilometri, prima di partire<?php if ($d->ultimiKm !== ''): ?> (ultimi noti: <?php echo $d->ultimiKm; ?>)<?php endif; ?></div><input type="text" inputmode="numeric" pattern="[0-9]*" class="form-control" id="mz-ki" name="t_km_iniziali" required maxlength="7" value="<?php echo $d->rt->km_iniziali; ?>"></div>
                    <div class="col-6 col-md-3"><label class="form-label fw-bold" for="mz-km">Km finali *</label><div class="form-text mb-1">Al contachilometri, ora che riporti il mezzo</div><input type="text" inputmode="numeric" pattern="[0-9]*" class="form-control" id="mz-km" name="km" required maxlength="7" value="<?php echo $d->valKm; ?>"></div>
                    <div class="col-6 col-md-3"><label class="form-label fw-bold" for="mz-li">Rifornimento (litri)</label><div class="form-text mb-1">Solo se hai fatto rifornimento</div><input type="text" inputmode="decimal" class="form-control" id="mz-li" name="t_litri" maxlength="8" value="<?php echo $d->rt->litri; ?>"></div>
                    <div class="col-12"><label class="form-label fw-bold" for="mz-note">Note <span class="fw-normal text-secondary">(facoltative)</span></label><input type="text" class="form-control" id="mz-note" name="t_note" maxlength="500" value="<?php echo $d->rt->note; ?>"></div>
                </div>
                <p class="small text-secondary mt-2 mb-0">La tratta prende la data di oggi: se serve la correggi dopo, nel diario qui sotto. Se riporti il mezzo prima della fine prenotata, torna libero per gli altri.</p>
                <?php else: ?>
                <h2 class="ui-sezione mb-2" id="mz-riconsegna">Riconsegna</h2>
                <label class="form-label fw-bold" for="mz-km">Km al contachilometri *</label>
                <div class="form-text mb-1">Il numero che leggi sul cruscotto quando riporti il mezzo<?php if ($d->kmProposti !== ''): ?> (ti proponiamo i km finali dell'ultima tratta del diario: <?php echo $d->kmProposti; ?>)<?php elseif ($d->ultimiKm !== ''): ?> (gli ultimi km noti sono <?php echo $d->ultimiKm; ?>)<?php endif; ?>. Se riporti il mezzo prima della fine prenotata, torna libero per gli altri.</div>
                <input type="text" inputmode="numeric" pattern="[0-9]*" class="form-control ui-maxw-170" id="mz-km" name="km" required maxlength="7" value="<?php echo $d->valKm; ?>">
                <?php endif; ?>
            </div>
            <div class="card-footer bg-white"><button type="submit" class="btn btn-primary fw-bold"><i class="fa fa-flag-checkered me-1" aria-hidden="true"></i><?php echo (int) $d->chiedeTratta === 1 ? 'Riconsegna e compila il diario' : 'Ho riconsegnato il mezzo'; ?></button></div>
        </form>
    </section>
    <?php endif; ?>

    <?php if ($diario): ?>
    <section class="mb-4" id="tratte" aria-labelledby="mz-tratte">
        <h2 class="ui-sezione mb-2" id="mz-tratte"><i class="fa fa-book-open me-1" aria-hidden="true"></i>Diario di bordo: le tratte</h2>
        <?php if ((int) $d->verificato === 1): ?>
        <div class="alert alert-success small py-2"><i class="fa fa-circle-check me-1" aria-hidden="true"></i>Diario verificato da <strong><?php echo $d->verificatoDa; ?></strong> il <?php echo $d->verificatoIl; ?>.<?php if ((int) $d->puoVerificare !== 1): ?> Per cambiarlo scrivi a chi gestisce il mezzo.<?php endif; ?></div>
        <?php endif; ?>
        <?php if ((int) $d->nTratte === 0): ?>
        <p class="small text-secondary">Nessuna tratta scritta. Dopo ogni spostamento aggiungi una tratta: data, chi guida, da dove a dove e i km del contachilometri. Un viaggio con almeno una tratta conta come compilato.</p>
        <?php else: ?>
        <div class="card border-0 shadow-sm"><table class="table table-sm align-middle small mb-0 ui-tabella-carte" id="mz-tabella-tratte">
            <thead class="table-light"><tr><th>Data</th><th>Conducente</th><th>Partenza</th><th>Arrivo</th><th class="ui-num">Km iniziali</th><th class="ui-num">Km finali</th><th class="ui-num">Percorsi</th><th class="ui-num">Litri</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($d->elenco('tratte') as $t): ?>
                <tr<?php echo (int) $t->inCorrezione === 1 ? ' class="table-warning"' : ''; ?>>
                    <td class="text-nowrap" data-etichetta="Data"><?php echo $t->data; ?></td>
                    <td data-etichetta="Conducente"><?php echo $t->conducente; ?><?php if ($t->note !== ''): ?><div class="text-secondary"><?php echo $t->note; ?></div><?php endif; ?></td>
                    <td data-etichetta="Partenza"><?php echo $t->partenza; ?></td>
                    <td data-etichetta="Arrivo"><?php echo $t->arrivo; ?></td>
                    <td class="ui-num" data-etichetta="Km iniziali"><?php echo $t->kmIniziali; ?></td>
                    <td class="ui-num" data-etichetta="Km finali"><?php echo $t->kmFinali; ?></td>
                    <td class="ui-num fw-bold" data-etichetta="Percorsi"><?php echo $t->percorsi; ?></td>
                    <td class="ui-num" data-etichetta="Litri"><?php echo $t->litri; ?></td>
                    <td class="ui-num text-nowrap">
                        <?php if ((int) $t->puoCambiare === 1): ?>
                        <a class="btn btn-sm btn-outline-secondary py-0" href="prenotazione_mezzo.php?c=<?php echo $d->codice; ?>&amp;tratta=<?php echo (int) $t->id; ?>#tratta-modulo">Cambia</a>
                        <form method="POST" action="prenotazione_mezzo.php?c=<?php echo $d->codice; ?>" class="d-inline m-0">
                            <?php echo $d->grezzo('campoCsrf'); ?>
                            <input type="hidden" name="c" value="<?php echo $d->codice; ?>">
                            <input type="hidden" name="azione" value="tratta_togli">
                            <input type="hidden" name="tratta" value="<?php echo (int) $t->id; ?>">
                            <button type="submit" class="btn btn-sm btn-outline-danger py-0" data-conferma="Togliere questa tratta dal diario?">Togli</button>
                        </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
            <tfoot><tr class="fw-bold"><td colspan="6">Totale: <?php echo (int) $d->nTratte; ?> <?php echo (int) $d->nTratte === 1 ? 'tratta' : 'tratte'; ?></td><td class="ui-num" data-etichetta="Km percorsi"><?php echo $d->totKm; ?></td><td class="ui-num" data-etichetta="Litri"><?php echo $d->totLitri; ?></td><td></td></tr></tfoot>
        </table></div>
        <?php endif; ?>

        <?php if ((int) $d->puoCambiareDiario === 1): ?>
        <form method="POST" action="prenotazione_mezzo.php?c=<?php echo $d->codice; ?>#tratta-modulo" class="card border-0 shadow-sm mt-3 ui-modulo" id="tratta-modulo">
            <?php echo $d->grezzo('campoCsrf'); ?>
            <input type="hidden" name="c" value="<?php echo $d->codice; ?>">
            <input type="hidden" name="azione" value="<?php echo (int) $d->modificaId > 0 ? 'tratta_modifica' : 'tratta_aggiungi'; ?>">
            <?php if ((int) $d->modificaId > 0): ?><input type="hidden" name="tratta" value="<?php echo (int) $d->modificaId; ?>"><?php endif; ?>
            <div class="card-body">
                <h3 class="h6 fw-bold mb-2"><?php echo (int) $d->modificaId > 0 ? 'Correggi la tratta' : 'Aggiungi una tratta'; ?></h3>
                <?php if ($d->erroreTratta !== ''): ?><div class="alert alert-danger small py-2" role="alert"><?php echo $d->erroreTratta; ?></div><?php endif; ?>
                <?php if ($d->ultimiKm !== ''): ?><div class="alert alert-light border small py-2"><i class="fa fa-gauge-high me-1" aria-hidden="true"></i>Ultimi km noti del mezzo (altri viaggi): <strong><?php echo $d->ultimiKm; ?></strong>. I km iniziali di solito sono i km finali dell'ultima tratta.</div><?php endif; ?>
                <div class="row g-3">
                    <div class="col-6 col-md-3"><label class="form-label small fw-bold" for="tr-data">Data *</label><input type="date" class="form-control" id="tr-data" name="t_data" required min="<?php echo $d->dalGiorno; ?>" max="<?php echo $d->alGiorno; ?>" value="<?php echo $d->f->data; ?>"></div>
                    <div class="col-md-5"><label class="form-label small fw-bold" for="tr-cond">Chi guida *</label><input type="text" class="form-control" id="tr-cond" name="t_conducente" required maxlength="200" value="<?php echo $d->f->conducente; ?>"></div>
                    <div class="col-md-5"><label class="form-label small fw-bold" for="tr-pl">Luogo di partenza *</label><input type="text" class="form-control" id="tr-pl" name="t_partenza_luogo" required maxlength="200" value="<?php echo $d->f->partenza_luogo; ?>"></div>
                    <div class="col-6 col-md-2"><label class="form-label small fw-bold" for="tr-po">Ora <span class="fw-normal text-secondary">(facoltativa)</span></label><input type="time" class="form-control" id="tr-po" name="t_partenza_ora" value="<?php echo $d->f->partenza_ora; ?>"></div>
                    <div class="col-md-5"><label class="form-label small fw-bold" for="tr-al">Luogo di arrivo *</label><input type="text" class="form-control" id="tr-al" name="t_arrivo_luogo" required maxlength="200" value="<?php echo $d->f->arrivo_luogo; ?>"></div>
                    <div class="col-6 col-md-2"><label class="form-label small fw-bold" for="tr-ao">Ora <span class="fw-normal text-secondary">(facoltativa)</span></label><input type="time" class="form-control" id="tr-ao" name="t_arrivo_ora" value="<?php echo $d->f->arrivo_ora; ?>"></div>
                    <div class="col-6 col-md-3"><label class="form-label small fw-bold" for="tr-ki">Km iniziali *</label><input type="text" inputmode="numeric" pattern="[0-9]*" class="form-control" id="tr-ki" name="t_km_iniziali" required maxlength="7" value="<?php echo $d->f->km_iniziali; ?>"><div class="form-text">Dal contachilometri, prima di partire</div></div>
                    <div class="col-6 col-md-3"><label class="form-label small fw-bold" for="tr-kf">Km finali *</label><input type="text" inputmode="numeric" pattern="[0-9]*" class="form-control" id="tr-kf" name="t_km_finali" required maxlength="7" value="<?php echo $d->f->km_finali; ?>"><div class="form-text">Dal contachilometri, all'arrivo</div></div>
                    <div class="col-6 col-md-3"><label class="form-label small fw-bold" for="tr-li">Rifornimento (litri)</label><input type="text" inputmode="decimal" class="form-control" id="tr-li" name="t_litri" maxlength="8" value="<?php echo $d->f->litri; ?>"><div class="form-text">Solo se hai fatto rifornimento</div></div>
                    <div class="col-6 col-md-3 d-flex align-items-end"><div class="fw-bold pb-2" id="tr-percorsi" aria-live="polite"></div></div>
                    <div class="col-12"><label class="form-label small fw-bold" for="tr-note">Note <span class="fw-normal text-secondary">(facoltative)</span></label><input type="text" class="form-control" id="tr-note" name="t_note" maxlength="500" value="<?php echo $d->f->note; ?>"></div>
                </div>
            </div>
            <div class="card-footer bg-white d-flex flex-wrap gap-2">
                <button type="submit" class="btn btn-success fw-bold"><i class="fa fa-save me-1" aria-hidden="true"></i><?php echo (int) $d->modificaId > 0 ? 'Salva la correzione' : 'Aggiungi la tratta'; ?></button>
                <?php if ((int) $d->modificaId > 0): ?><a class="btn btn-outline-secondary" href="prenotazione_mezzo.php?c=<?php echo $d->codice; ?>#tratte">Lascia stare</a><?php endif; ?>
            </div>
        </form>
        <script nonce="<?php echo csp_nonce(); ?>">
        (function () {
            var ki = document.getElementById('tr-ki'), kf = document.getElementById('tr-kf'), out = document.getElementById('tr-percorsi');
            if (!ki || !kf || !out) { return; }
            function agg() {
                var a = parseInt(ki.value, 10), b = parseInt(kf.value, 10);
                out.innerHTML = (!isNaN(a) && !isNaN(b)) ? (b >= a ? '<i class="fa fa-road me-1" aria-hidden="true"></i>Km percorsi: ' + (b - a) : '<span class="text-danger">I km finali sono inferiori a quelli iniziali.</span>') : '';
            }
            ki.addEventListener('input', agg); kf.addEventListener('input', agg); agg();
        })();
        </script>
        <?php elseif ((int) $d->puoScrivere === 1): ?>
        <p class="small text-secondary mt-2 mb-0"><i class="fa fa-lock me-1" aria-hidden="true"></i>Il diario è verificato: per aggiungere o correggere una tratta scrivi a chi gestisce il mezzo.</p>
        <?php endif; ?>
    </section>

    <section class="mb-4" id="diario-altro" aria-labelledby="mz-altro">
        <?php if ((int) $d->haCampiTestata === 1 && ((int) $d->puoCambiareDiario === 1)): ?>
        <form method="POST" action="prenotazione_mezzo.php?c=<?php echo $d->codice; ?>#diario-altro" class="card border-0 shadow-sm mb-3 ui-modulo">
            <?php echo $d->grezzo('campoCsrf'); ?>
            <input type="hidden" name="c" value="<?php echo $d->codice; ?>">
            <input type="hidden" name="azione" value="testata">
            <div class="card-body">
                <h2 class="ui-sezione mb-2" id="mz-altro">Altre informazioni sul viaggio</h2>
                <?php if ($d->erroreTestata !== ''): ?><div class="alert alert-danger small py-2" role="alert"><?php echo $d->erroreTestata; ?></div><?php endif; ?>
                <?php if ($d->compilatoDa !== ''): ?><p class="small text-secondary">Ultimo salvataggio di <?php echo $d->compilatoDa; ?>.</p><?php endif; ?>
                <div class="row gx-4"><?php echo $d->grezzo('campiTestataHtml'); ?></div>
            </div>
            <div class="card-footer bg-white"><button type="submit" class="btn btn-success fw-bold"><i class="fa fa-save me-1" aria-hidden="true"></i>Salva</button></div>
        </form>
        <?php endif; ?>

        <?php if ((int) $d->puoVerificare === 1): ?>
        <div class="card border-0 shadow-sm"><div class="card-body d-flex flex-wrap gap-2 align-items-center">
            <div class="me-auto">
                <h2 class="ui-sezione mb-1" id="mz-verifica">Verifica</h2>
                <p class="small text-secondary mb-0"><?php echo (int) $d->verificato === 1 ? 'Il diario è verificato. Se qualcuno lo cambia torna da verificare.' : 'Quando il diario è giusto, verificalo: dopo la verifica chi ha prenotato non può più cambiarlo.'; ?></p>
            </div>
            <?php if ($d->erroreVerifica !== ''): ?><div class="alert alert-danger small py-2 w-100 mb-0" role="alert"><?php echo $d->erroreVerifica; ?></div><?php endif; ?>
            <?php if ((int) $d->verificato !== 1): ?>
            <form method="POST" action="prenotazione_mezzo.php?c=<?php echo $d->codice; ?>#diario-altro" class="m-0">
                <?php echo $d->grezzo('campoCsrf'); ?>
                <input type="hidden" name="c" value="<?php echo $d->codice; ?>">
                <input type="hidden" name="azione" value="verifica">
                <button type="submit" class="btn btn-outline-success fw-bold"<?php echo (int) $d->nTratte === 0 ? ' disabled' : ''; ?>><i class="fa fa-check-double me-1" aria-hidden="true"></i>Verifica il diario</button>
            </form>
            <?php endif; ?>
        </div></div>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <?php echo $d->grezzo('cronologiaHtml'); ?>
</div>
