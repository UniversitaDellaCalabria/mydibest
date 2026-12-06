<?php if (!($d ?? null) instanceof \App\Http\DatiVista) { exit; } // La scheda di una richiesta a un laboratorio a campioni, in quest'ordine (R13): la richiesta (in cima lo stato, poi i dati, i servizi, le risposte e i file), «Cosa puoi fare» (Modifica, poi Prendi in carico / Consegna…, Respingi, Annulla) e in fondo «Messaggi» (id="messaggi": con …#messaggi il cursore va nella casella). Dati: codice, titolo, risorsa, area, richiedente, emailRichiedente, campioni, descrizione, inviata, stato, classeStato, coloreStato, consegna, presoDa, motivoRifiuto, chiusa, finale, ruolo, risposte (domanda, risposta), allegati (nome, url, quando, autore), cronologia (sistema, ruolo, autore, quando, testo, stato, allegato, urlAllegato), servizi (nome, quantita, giorni), tempo, azioni (azione, testo, conData, conMotivo, conferma, pericolo, valConsegna, proposta, valMotivo, valNota), puoModificare (0/1, R10), serviziModificaHtml, valConsegnaModifica, valNotaModifica, erroriModifica (il modulo di modifica del referente), puoScrivere, valTesto, errore, oggi, indietro, testoIndietro, campoCsrf, avvisoHtml, temaHtml, accept, estensioni, maxFile: vedi PaginaRichiestaRisorsa ?>
<?php echo $d->grezzo('temaHtml'); ?>
<div class="container my-4 ui-maxw-960" id="richiesta-scheda">
    <?php echo $d->grezzo('avvisoHtml'); ?>
    <header class="ui-pagina-testa">
        <a href="<?php echo $d->indietro; ?>" class="ui-indietro"><i class="fa fa-arrow-left me-1" aria-hidden="true"></i><?php echo $d->testoIndietro; ?></a>
        <h1><?php echo $d->titolo; ?></h1>
        <p><?php echo $d->risorsa; ?><?php if ($d->area !== ''): ?> · <?php echo $d->area; ?><?php endif; ?> · richiesta <strong><?php echo $d->codice; ?></strong></p>
    </header>

    <?php if ($d->errore !== ''): ?>
    <div class="alert alert-danger" role="alert"><i class="fa fa-triangle-exclamation me-1" aria-hidden="true"></i><?php echo $d->errore; ?></div>
    <?php endif; ?>

    <section class="card border-0 shadow-sm mb-4" aria-labelledby="titolo-dati" style="border-left: 5px solid <?php echo $d->coloreStato; ?> !important;">
        <div class="card-body">
            <h2 class="ui-sezione mb-2" id="titolo-dati">La richiesta</h2>
            <div class="d-flex flex-wrap align-items-center gap-2 mb-2" id="titolo-stato">
                <span class="badge fs-6 <?php echo $d->classeStato; ?>"><?php echo $d->stato; ?></span>
                <?php if ($d->consegna !== ''): ?><span><i class="fa fa-calendar-check me-1" aria-hidden="true"></i>Consegna stimata: <strong><?php echo $d->consegna; ?></strong></span><?php endif; ?>
            </div>
            <?php if ($d->presoDa !== ''): ?><div class="small text-secondary">Presa in carico da <?php echo $d->presoDa; ?>.</div><?php endif; ?>
            <?php if ($d->motivoRifiuto !== ''): ?><div class="alert alert-danger small mt-2 mb-0"><strong>Motivo del rifiuto:</strong> <?php echo $d->motivoRifiuto; ?></div><?php endif; ?>
            <?php if ((int) $d->finale === 1 && $d->chiusa !== ''): ?><div class="small text-secondary">Conclusa il <?php echo $d->chiusa; ?>.</div><?php endif; ?>
            <div class="small text-secondary mt-2 mb-3"><?php echo $d->ruolo; ?></div>
            <dl class="row small mb-0">
                <dt class="col-sm-3">Inviata</dt><dd class="col-sm-9"><?php echo $d->inviata; ?> da <?php echo $d->richiedente; ?> (<?php echo $d->emailRichiedente; ?>)</dd>
                <dt class="col-sm-3">Campioni</dt><dd class="col-sm-9"><?php echo (int) $d->campioni; ?></dd>
                <?php $servizi = $d->elenco('servizi'); if ($servizi): ?>
                <dt class="col-sm-3">Servizi e analisi</dt><dd class="col-sm-9" id="richiesta-servizi">
                    <ul class="list-unstyled mb-0"><?php foreach ($servizi as $sv): ?><li><?php echo $sv->nome; ?> <span class="text-secondary">×<?php echo (int) $sv->quantita; ?></span><?php if ($sv->giorni !== ''): ?> <span class="text-secondary small">· circa <?php echo $sv->giorni; ?> giorni lavorativi</span><?php endif; ?></li><?php endforeach; ?></ul>
                    <?php if ($d->tempo !== ''): ?><div class="fw-semibold mt-1"><i class="fa fa-hourglass-half me-1" aria-hidden="true"></i>Tempo indicativo: <?php echo $d->tempo; ?></div><?php endif; ?>
                </dd>
                <?php endif; ?>
                <?php if ($d->descrizione !== ''): ?><dt class="col-sm-3">Descrizione</dt><dd class="col-sm-9"><?php echo nl2br($d->descrizione); ?></dd><?php endif; ?>
                <?php foreach ($d->elenco('risposte') as $r): ?><dt class="col-sm-3"><?php echo $r->domanda; ?></dt><dd class="col-sm-9"><?php echo nl2br($r->risposta); ?></dd><?php endforeach; ?>
            </dl>
            <?php $allegati = $d->elenco('allegati'); if ($allegati): ?>
            <h3 class="h6 fw-bold mt-3 mb-1">Allegati</h3>
            <ul class="list-unstyled small mb-0">
                <?php foreach ($allegati as $f): ?><li><i class="fa fa-paperclip me-1" aria-hidden="true"></i><a href="<?php echo $f->url; ?>"><?php echo $f->nome; ?></a> <span class="text-secondary">· <?php echo $f->autore; ?>, <?php echo $f->quando; ?></span></li><?php endforeach; ?>
            </ul>
            <?php endif; ?>
        </div>
    </section>

    <?php $azioni = $d->elenco('azioni'); if ($azioni || (int) $d->puoModificare === 1): ?>
    <section class="mb-4" id="azioni" aria-labelledby="titolo-azioni">
        <h2 class="ui-sezione mb-2" id="titolo-azioni">Cosa puoi fare</h2>
        <?php if ((int) $d->puoModificare === 1): ?>
        <div class="mb-3" id="modifica">
            <details class="card border-0 shadow-sm"<?php echo $d->elenco('erroriModifica') ? ' open' : ''; ?>>
                <summary class="card-body fw-bold" id="titolo-modifica"><i class="fa fa-pen-to-square me-1" aria-hidden="true"></i>Modifica la richiesta <span class="fw-normal text-secondary small">· chi l'ha fatta riceve un'email con il prima e il dopo</span></summary>
                <form method="POST" action="richiesta_risorsa.php?c=<?php echo $d->codice; ?>#modifica" class="card-body border-top ui-modulo" id="rq-modulo-modifica">
                    <?php echo $d->grezzo('campoCsrf'); ?>
                    <input type="hidden" name="c" value="<?php echo $d->codice; ?>">
                    <input type="hidden" name="azione" value="modifica">
                    <?php $erroriModifica = $d->elenco('erroriModifica'); if ($erroriModifica): ?>
                    <div class="alert alert-danger" role="alert">
                        <strong><i class="fa fa-triangle-exclamation me-1" aria-hidden="true"></i>La richiesta non è stata modificata:</strong>
                        <ul class="mb-0"><?php foreach ($erroriModifica as $e): ?><li><?php echo $e; ?></li><?php endforeach; ?></ul>
                    </div>
                    <?php endif; ?>
                    <div class="mb-3"><?php echo $d->grezzo('serviziModificaHtml'); ?></div>
                    <div class="mb-3">
                        <label class="form-label fw-bold" for="rqModConsegna">Consegna stimata <span class="fw-normal text-secondary">(vuota = non cambia)</span></label>
                        <input type="date" class="form-control ui-maxw-170" id="rqModConsegna" name="consegna" min="<?php echo $d->oggi; ?>" value="<?php echo $d->valConsegnaModifica; ?>">
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold" for="rqModNota">Nota per chi ha chiesto <span class="fw-normal text-secondary">(facoltativa)</span></label>
                        <div class="form-text mb-1">Per esempio perché hai cambiato le analisi: va nell'email e nella cronologia.</div>
                        <input type="text" class="form-control" id="rqModNota" name="nota" maxlength="1000" value="<?php echo $d->valNotaModifica; ?>">
                    </div>
                    <button type="submit" class="btn btn-primary fw-bold"><i class="fa fa-floppy-disk me-1" aria-hidden="true"></i>Salva le modifiche</button>
                </form>
            </details>
        </div>
        <?php endif; ?>
        <?php if ($azioni): ?>
        <div class="row g-3">
        <?php foreach ($azioni as $a): ?>
            <div class="col-md-6">
                <form method="POST" action="richiesta_risorsa.php?c=<?php echo $d->codice; ?>" class="card border-0 shadow-sm h-100 m-0"<?php if ((int) $a->conferma === 1): ?> data-conferma="<?php echo (int) $a->pericolo === 1 ? 'Annullare la richiesta? Il laboratorio ne sarà avvisato e non si potrà riaprire.' : 'Chiudere la richiesta? Poi non si potrà più cambiare.'; ?>" data-conferma-pulsante="Sì, <?php echo (int) $a->pericolo === 1 ? 'annulla' : 'chiudi'; ?>"<?php if ((int) $a->pericolo === 1): ?> data-conferma-livello="pericolo"<?php endif; ?><?php endif; ?>>
                    <?php echo $d->grezzo('campoCsrf'); ?>
                    <input type="hidden" name="c" value="<?php echo $d->codice; ?>">
                    <input type="hidden" name="azione" value="<?php echo $a->azione; ?>">
                    <div class="card-body">
                        <h3 class="h6 fw-bold"><?php echo $a->testo; ?></h3>
                        <?php if ((int) $a->conData === 1): ?>
                        <label class="form-label small fw-bold" for="az-<?php echo $a->azione; ?>-data">Consegna stimata *</label>
                        <input type="date" class="form-control mb-2" id="az-<?php echo $a->azione; ?>-data" name="consegna" min="<?php echo $d->oggi; ?>" required value="<?php echo $a->valConsegna; ?>">
                        <?php if ((int) $a->proposta === 1): ?><div class="form-text mb-2" id="az-<?php echo $a->azione; ?>-proposta"><i class="fa fa-wand-magic-sparkles me-1" aria-hidden="true"></i>Data proposta dai servizi scelti (oggi più i giorni lavorativi indicati): cambiala se serve.</div><?php endif; ?>
                        <?php endif; ?>
                        <?php if ((int) $a->conMotivo === 1): ?>
                        <label class="form-label small fw-bold" for="az-<?php echo $a->azione; ?>-motivo">Motivo * <span class="fw-normal text-secondary">(lo legge chi ha chiesto)</span></label>
                        <textarea class="form-control mb-2" id="az-<?php echo $a->azione; ?>-motivo" name="motivo" rows="3" maxlength="500" required><?php echo $a->valMotivo; ?></textarea>
                        <?php elseif ((int) $a->pericolo !== 1 && (int) $a->conferma !== 1): ?>
                        <label class="form-label small fw-bold" for="az-<?php echo $a->azione; ?>-nota">Nota <span class="fw-normal text-secondary">(facoltativa)</span></label>
                        <input type="text" class="form-control mb-2" id="az-<?php echo $a->azione; ?>-nota" name="nota" maxlength="1000" value="<?php echo $a->valNota; ?>">
                        <?php endif; ?>
                    </div>
                    <div class="card-footer bg-white">
                        <button type="submit" class="btn btn-sm fw-bold <?php echo (int) $a->pericolo === 1 ? 'btn-outline-danger' : 'btn-primary'; ?>"><?php echo $a->testo; ?></button>
                    </div>
                </form>
            </div>
        <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <section class="mb-4" id="messaggi" aria-labelledby="titolo-messaggi">
        <h2 class="ui-sezione mb-2" id="titolo-messaggi">Messaggi</h2>
        <ol class="list-unstyled mb-3">
        <?php foreach ($d->elenco('cronologia') as $m): ?>
            <?php if ((int) $m->sistema === 1): ?>
            <li class="small text-secondary border-start border-3 ps-3 py-1 mb-2">
                <i class="fa fa-circle-info me-1" aria-hidden="true"></i><?php echo $m->testo; ?>
                <span class="ms-1">· <?php echo $m->quando; ?></span>
            </li>
            <?php else: ?>
            <li class="card border-0 shadow-sm mb-2">
                <div class="card-body py-2">
                    <div class="mb-1"><strong><?php echo $m->autore; ?></strong> <span class="small text-secondary">· <?php echo $m->ruolo; ?> · <?php echo $m->quando; ?></span></div>
                    <?php if ($m->testo !== ''): ?><div><?php echo nl2br($m->testo); ?></div><?php endif; ?>
                    <?php if ($m->allegato !== ''): ?><div class="small"><i class="fa fa-paperclip me-1" aria-hidden="true"></i><a href="<?php echo $m->urlAllegato; ?>"><?php echo $m->allegato; ?></a></div><?php endif; ?>
                </div>
            </li>
            <?php endif; ?>
        <?php endforeach; ?>
        </ol>

        <?php if ((int) $d->puoScrivere === 1): ?>
        <form method="POST" action="richiesta_risorsa.php?c=<?php echo $d->codice; ?>#messaggi" enctype="multipart/form-data" class="card border-0 shadow-sm ui-modulo">
            <?php echo $d->grezzo('campoCsrf'); ?>
            <input type="hidden" name="c" value="<?php echo $d->codice; ?>">
            <input type="hidden" name="azione" value="messaggio">
            <div class="card-body">
                <label class="form-label fw-bold" for="rqTesto">Scrivi un messaggio</label>
                <div class="form-text mb-1">Lo legge l'altra parte, che riceve anche un'email.</div>
                <textarea class="form-control mb-3" id="rqTesto" name="testo" rows="3" maxlength="3000"><?php echo $d->valTesto; ?></textarea>
                <label class="form-label fw-bold" for="rqAllegato">Allega un file <span class="fw-normal text-secondary">(facoltativo)</span></label>
                <div class="form-text mb-1">Un solo file (<?php echo $d->estensioni; ?>), al massimo <?php echo $d->maxFile; ?>.</div>
                <input type="file" class="form-control" id="rqAllegato" name="allegato" accept="<?php echo $d->accept; ?>">
            </div>
            <div class="card-footer bg-white"><button type="submit" class="btn btn-primary fw-bold"><i class="fa fa-paper-plane me-1" aria-hidden="true"></i>Invia il messaggio</button></div>
        </form>
        <script nonce="<?php echo csp_nonce(); ?>">
        (function () {
            function vai() { var t = document.getElementById('rqTesto'); if (t && location.hash === '#messaggi') { t.focus(); } }
            vai(); window.addEventListener('hashchange', vai);
        })();
        </script>
        <?php else: ?>
        <p class="small text-secondary">La richiesta è conclusa: non si possono più aggiungere messaggi.</p>
        <?php endif; ?>
    </section>
</div>
