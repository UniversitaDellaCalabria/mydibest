<?php if (!($d ?? null) instanceof \App\Http\DatiVista) { exit; } // La scheda di una prenotazione a orario: dati, servizi scelti, risposte, stato, pulsanti per decidere e cronologia. Dati: codice, risorsa, luogo, area, chi, emailChi, quando, motivo, descrizione (vuota se non scritta; i file allegati stanno nella cronologia), stato, classeStato, coloreStato, nota, inviata, serie, conducenti, campioni, servizi (nome, quantita, giorni), tempo, quantita, risposte (domanda, risposta), diarioUrl, ruolo, decisioneHtml, modificaHtml (il modulo di modifica, vuoto se non si può), cronologiaHtml (cronologia, messaggi e casella: _cronologia_prenotazione), errore, indietro, testoIndietro, avvisoHtml, temaHtml: vedi PaginaPrenotazioneRisorsa ?>
<?php echo $d->grezzo('temaHtml'); ?>
<div class="container my-4 ui-maxw-960" id="prenotazione-scheda">
    <?php echo $d->grezzo('avvisoHtml'); ?>
    <header class="ui-pagina-testa">
        <a href="<?php echo $d->indietro; ?>" class="ui-indietro"><i class="fa fa-arrow-left me-1" aria-hidden="true"></i><?php echo $d->testoIndietro; ?></a>
        <h1><?php echo $d->risorsa; ?></h1>
        <p><?php echo $d->area; ?><?php if ($d->luogo !== ''): ?> · <?php echo $d->luogo; ?><?php endif; ?> · prenotazione <strong><?php echo $d->codice; ?></strong></p>
    </header>

    <?php if ($d->errore !== ''): ?>
    <div class="alert alert-danger" role="alert"><i class="fa fa-triangle-exclamation me-1" aria-hidden="true"></i><?php echo $d->errore; ?></div>
    <?php endif; ?>

    <section class="card border-0 shadow-sm mb-4" aria-labelledby="pr-stato" style="border-left: 5px solid <?php echo $d->coloreStato; ?> !important;">
        <div class="card-body">
            <h2 class="ui-sezione mb-2" id="pr-stato">A che punto siamo</h2>
            <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                <span class="badge fs-6 <?php echo $d->classeStato; ?>"><?php echo $d->stato; ?></span>
                <span><i class="fa fa-calendar-check me-1" aria-hidden="true"></i><?php echo $d->quando; ?></span>
            </div>
            <?php if ($d->nota !== ''): ?><div class="alert alert-light border small mt-2 mb-0"><strong>Nota di chi gestisce la risorsa:</strong> <?php echo $d->nota; ?></div><?php endif; ?>
            <div class="small text-secondary mt-2"><?php echo $d->ruolo; ?></div>
        </div>
    </section>

    <?php echo $d->grezzo('decisioneHtml'); ?>
    <?php echo $d->grezzo('modificaHtml'); ?>

    <section class="card border-0 shadow-sm mb-4" aria-labelledby="pr-dati">
        <div class="card-body">
            <h2 class="ui-sezione mb-2" id="pr-dati">La prenotazione</h2>
            <dl class="row small mb-0">
                <dt class="col-sm-3">Prenotata da</dt><dd class="col-sm-9"><?php echo $d->chi; ?><?php if ($d->emailChi !== ''): ?> (<?php echo $d->emailChi; ?>)<?php endif; ?><?php if ($d->inviata !== ''): ?> <span class="text-secondary">· il <?php echo $d->inviata; ?></span><?php endif; ?></dd>
                <dt class="col-sm-3">Quando</dt><dd class="col-sm-9"><?php echo $d->quando; ?><?php if ((int) $d->serie === 1): ?> <span class="text-secondary">· fa parte di una serie settimanale</span><?php endif; ?></dd>
                <?php if ($d->motivo !== ''): ?><dt class="col-sm-3">Motivo</dt><dd class="col-sm-9"><?php echo $d->motivo; ?></dd><?php endif; ?>
                <?php if ($d->descrizione !== ''): ?><dt class="col-sm-3">Descrizione</dt><dd class="col-sm-9" id="pr-descrizione"><?php echo nl2br($d->descrizione); ?></dd><?php endif; ?>
                <?php if ($d->campioni !== ''): ?><dt class="col-sm-3">Campioni</dt><dd class="col-sm-9" id="pr-campioni"><?php echo $d->campioni; ?></dd><?php endif; ?>
                <?php $servizi = $d->elenco('servizi'); if ($servizi): ?>
                <dt class="col-sm-3">Servizi e analisi</dt><dd class="col-sm-9" id="pr-servizi">
                    <ul class="list-unstyled mb-0"><?php foreach ($servizi as $sv): ?><li><?php echo $sv->nome; ?> <span class="text-secondary">×<?php echo (int) $sv->quantita; ?></span><?php if ($sv->giorni !== ''): ?> <span class="text-secondary small">· circa <?php echo $sv->giorni; ?> giorni lavorativi</span><?php endif; ?></li><?php endforeach; ?></ul>
                    <?php if ($d->tempo !== ''): ?><div class="fw-semibold mt-1"><i class="fa fa-hourglass-half me-1" aria-hidden="true"></i>Tempo indicativo: <?php echo $d->tempo; ?></div><?php endif; ?>
                </dd>
                <?php endif; ?>
                <?php if ($d->quantita !== ''): ?><dt class="col-sm-3">Quantità</dt><dd class="col-sm-9"><?php echo $d->quantita; ?></dd><?php endif; ?>
                <?php if ($d->conducenti !== ''): ?><dt class="col-sm-3">Altri conducenti</dt><dd class="col-sm-9"><?php echo $d->conducenti; ?></dd><?php endif; ?>
                <?php foreach ($d->elenco('risposte') as $r): ?><dt class="col-sm-3"><?php echo $r->domanda; ?></dt><dd class="col-sm-9"><?php echo nl2br($r->risposta); ?></dd><?php endforeach; ?>
            </dl>
            <?php if ($d->diarioUrl !== ''): ?><p class="small mt-3 mb-0"><i class="fa fa-book-open me-1" aria-hidden="true"></i><a href="<?php echo $d->diarioUrl; ?>">Diario di bordo del viaggio</a></p><?php endif; ?>
        </div>
    </section>

    <?php echo $d->grezzo('cronologiaHtml'); ?>
</div>
