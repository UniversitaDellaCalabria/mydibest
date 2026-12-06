<?php if (!($d ?? null) instanceof \App\Http\DatiVista) { exit; } // «Messaggi», in fondo alla scheda di una prenotazione (R13): i messaggi e le righe automatiche in una sola lista, con i file, poi la casella per scrivere all'altra parte. Con l'indirizzo …#messaggi la pagina arriva qui e mette il cursore nella casella (senza JS basta l'ancora). Dati: pagina (il file che riceve il modulo), codice, cronologia (sistema, autore, ruolo, quando, testo, allegato, urlAllegato), puoScrivere, siLegge (0/1: chi guarda può solo leggere), scriviA, valTesto, errore, accept, estensioni, maxFile, campoCsrf: vedi PartiSchedaPrenotazione ?>
<section class="mb-4" id="messaggi" aria-labelledby="pr-messaggi">
    <h2 class="ui-sezione mb-2" id="pr-messaggi">Messaggi</h2>
    <ol class="list-unstyled mb-3">
    <?php foreach ($d->elenco('cronologia') as $m): ?>
        <?php if ((int) $m->sistema === 1): ?>
        <li class="small text-secondary border-start border-3 ps-3 py-1 mb-2"><i class="fa fa-circle-info me-1" aria-hidden="true"></i><?php echo $m->testo; ?> <span class="ms-1">· <?php echo $m->quando; ?></span></li>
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

    <?php if ($d->errore !== ''): ?>
    <div class="alert alert-danger" role="alert"><i class="fa fa-triangle-exclamation me-1" aria-hidden="true"></i><?php echo $d->errore; ?></div>
    <?php endif; ?>
    <?php if ((int) $d->puoScrivere === 1): ?>
    <form method="POST" action="<?php echo $d->pagina; ?>?c=<?php echo $d->codice; ?>#messaggi" enctype="multipart/form-data" class="card border-0 shadow-sm ui-modulo" id="pr-messaggio">
        <?php echo $d->grezzo('campoCsrf'); ?>
        <input type="hidden" name="c" value="<?php echo $d->codice; ?>">
        <input type="hidden" name="azione" value="messaggio">
        <div class="card-body">
            <label class="form-label fw-bold" for="prTesto"><?php echo $d->scriviA; ?></label>
            <div class="form-text mb-1">Lo legge l'altra parte, che riceve anche un'email.</div>
            <textarea class="form-control mb-3" id="prTesto" name="testo" rows="3" maxlength="3000"><?php echo $d->valTesto; ?></textarea>
            <label class="form-label fw-bold" for="prAllegato">Allega un file <span class="fw-normal text-secondary">(facoltativo)</span></label>
            <div class="form-text mb-1">Un solo file (<?php echo $d->estensioni; ?>), al massimo <?php echo $d->maxFile; ?>.</div>
            <input type="file" class="form-control" id="prAllegato" name="allegato" accept="<?php echo $d->accept; ?>">
        </div>
        <div class="card-footer bg-white"><button type="submit" class="btn btn-primary fw-bold"><i class="fa fa-paper-plane me-1" aria-hidden="true"></i>Invia il messaggio</button></div>
    </form>
    <script nonce="<?php echo csp_nonce(); ?>">
    (function () {
        function vai() { var t = document.getElementById('prTesto'); if (t && location.hash === '#messaggi') { t.focus(); } }
        vai(); window.addEventListener('hashchange', vai);
    })();
    </script>
    <?php elseif ((int) $d->siLegge === 1): ?>
    <p class="small text-secondary mb-0">I messaggi sono tra chi ha prenotato e chi gestisce la risorsa: tu puoi leggerli.</p>
    <?php else: ?>
    <p class="small text-secondary mb-0">La prenotazione è finita o non è più attiva: non si possono più aggiungere messaggi.</p>
    <?php endif; ?>
</section>
