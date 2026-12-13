<?php if (!($d ?? null) instanceof \App\Http\DatiVista) { exit; } // «Gestisci la risorsa». Dati: id, nome, tipo, luogo, area, attiva, calendarioHtml (stile e vista a calendario già composti: App\Risorse\Vista\Calendario), elenco (indisponibilità), coperte (prenotazioni coperte), chiusuraId, valDal/valAl/valDalle/valAlle/valMotivo, errore, campoCsrf, avvisoHtml, temaHtml, oggi; aPeriodo (un mezzo «dal… al…»), registro (solo se diarioAttivo: regDal, regAl, regRighe con data, conducente, partenza, arrivo, kmIniziali, kmFinali, percorsi, litri, codice, url, verificato, verificatoDa; regViaggi, regTratte, regKm, regLitri, regSenza con codice, quando, chi, url; regScarica con formato e url), richieste (solo se aRichiesta: gruppi con conteggio e filtro scelto, richieste: codice, inviata, chi, titolo, campioni, stato, classeStato, consegna, url, messaggi (quanti: il numero sul pulsante «Messaggi»), ritardo; richiesteNascoste), scheda (sch*, erroreScheda), regole (aRichiesta, durate, maxSlot, anticipo, maxGiorni, accessi, approvazione, ripetizione, chiedeMotivo), mezzo (solo se aMezzo: diarioObbligatorio, ritiroRiconsegna, i due interruttori della v170), righeOrari, campi, tipiCampo; aServizi, serviziRighe, serviziErrore, serviziMostraCampioni, serviziChiedeCampioni, serviziAltre (R8, i servizi e le analisi): vedi PaginaGestisciRisorsa ?>
<?php echo $d->grezzo('temaHtml'); ?>
<div class="container my-4 ui-maxw-960" id="risorsa-gestisci">
    <?php echo $d->grezzo('avvisoHtml'); ?>
    <header class="ui-pagina-testa">
        <a href="risorse_responsabile.php" class="ui-indietro"><i class="fa fa-arrow-left me-1" aria-hidden="true"></i>Le mie risorse</a>
        <h1>Gestisci: <?php echo $d->nome; ?></h1>
        <p><?php echo $d->tipo; ?><?php if ($d->luogo !== ''): ?> · <?php echo $d->luogo; ?><?php endif; ?><?php if ($d->area !== ''): ?> · <?php echo $d->area; ?><?php endif; ?></p>
    </header>
    <?php if ((int) $d->attiva !== 1): ?><div class="alert alert-secondary small py-2"><i class="fa fa-circle-info me-1" aria-hidden="true"></i>Questa risorsa al momento non è prenotabile.</div><?php endif; ?>

    <?php $ar = (int) $d->aRichiesta === 1;   // un laboratorio a campioni non ha orari né slot: Orari e le regole di durata non servono ?>
    <nav class="small mb-3 d-flex flex-wrap gap-3" aria-label="Sezioni della pagina">
        <a href="#calendario">Calendario</a><?php if ($ar): ?><a href="#richieste">Richieste</a><?php endif; ?><?php if ((int) $d->diarioAttivo === 1): ?><a href="#registro">Registro del mezzo</a><?php endif; ?><a href="#indisponibilita">Indisponibilità</a><a href="#scheda">Scheda</a><?php if (!$ar): ?><a href="#orari">Orari</a><?php endif; ?><a href="#regole">Regole</a><?php if ((int) $d->aServizi === 1): ?><a href="#servizi">Servizi e analisi</a><?php endif; ?><a href="#campi">Campi del modulo</a>
    </nav>

    <section id="calendario" class="mb-5" aria-labelledby="titolo-calendario">
        <h2 class="ui-sezione mb-2" id="titolo-calendario">Calendario</h2>
        <p class="text-secondary small">Le prenotazioni di questa risorsa, con i nomi di chi le ha fatte. Clicca un'ora libera per prenotare quell'ora, o una prenotazione per approvarla, rifiutarla o annullarla.</p>
        <div class="card border-0 shadow-sm"><div class="card-body"><?php echo $d->grezzo('calendarioHtml'); ?></div></div>
    </section>

    <?php if ($ar): ?>
    <section id="richieste" class="mb-5" aria-labelledby="titolo-richieste">
        <h2 class="ui-sezione mb-2" id="titolo-richieste">Richieste</h2>
        <p class="text-secondary small">Le richieste di campioni arrivate a questo laboratorio. Apri una richiesta per prenderla in carico (con la data di consegna stimata), scrivere a chi l'ha fatta, segnarla come pronta o respingerla.</p>
        <nav class="d-flex flex-wrap gap-2 mb-3" aria-label="Filtra le richieste">
            <?php foreach ($d->elenco('gruppi') as $g): ?>
                <a class="btn btn-sm <?php echo (int) $g->scelto === 1 ? 'btn-primary' : 'btn-outline-primary'; ?>" href="<?php echo $g->url; ?>"<?php echo (int) $g->scelto === 1 ? ' aria-current="true"' : ''; ?>><?php echo $g->nome; ?> <span class="badge <?php echo (int) $g->scelto === 1 ? 'text-bg-light' : 'text-bg-secondary'; ?>"><?php echo (int) $g->n; ?></span></a>
            <?php endforeach; ?>
        </nav>
        <?php $richieste = $d->elenco('richieste'); ?>
        <?php if (!$richieste): ?>
            <p class="text-secondary small mb-0">Nessuna richiesta in questo elenco.</p>
        <?php else: ?>
        <div class="card border-0 shadow-sm"><div class="table-responsive">
            <table class="table table-sm align-middle small mb-0">
                <thead class="table-light"><tr><th scope="col">Codice</th><th scope="col">Inviata il</th><th scope="col">Richiedente</th><th scope="col">Titolo</th><th scope="col" class="text-end">Campioni</th><th scope="col">Stato</th><th scope="col">Consegna stimata</th><th scope="col"><span class="visually-hidden">Apri e messaggi</span></th></tr></thead>
                <tbody>
                <?php foreach ($richieste as $q): ?>
                    <tr>
                        <td class="text-nowrap font-monospace"><?php echo $q->codice; ?></td>
                        <td class="text-nowrap"><?php echo $q->inviata; ?></td>
                        <td><?php echo $q->chi; ?></td>
                        <td><?php echo $q->titolo; ?></td>
                        <td class="text-end"><?php echo (int) $q->campioni; ?></td>
                        <td><span class="badge <?php echo $q->classeStato; ?>"><?php echo $q->stato; ?></span></td>
                        <td class="text-nowrap"><?php echo $q->consegna !== '' ? $q->consegna : '—'; ?><?php if ((int) $q->ritardo === 1): ?> <span class="badge text-bg-danger">in ritardo</span><?php endif; ?></td>
                        <td class="text-end text-nowrap"><a class="btn btn-sm btn-outline-primary" href="<?php echo $q->url; ?>">Apri<span class="visually-hidden"> la richiesta <?php echo $q->codice; ?></span></a>
                            <a class="btn btn-sm btn-outline-secondary" href="<?php echo $q->url; ?>#messaggi"><i class="fa fa-comments me-md-1" aria-hidden="true"></i><span class="d-none d-md-inline">Messaggi</span><span class="visually-hidden d-md-none">Messaggi</span><?php if ((int) $q->messaggi > 0): ?> <span class="badge text-bg-primary"><?php echo (int) $q->messaggi; ?></span><?php endif; ?><span class="visually-hidden"> della richiesta <?php echo $q->codice; ?></span></a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div></div>
        <?php if ((int) $d->richiesteNascoste > 0): ?><p class="text-secondary small mt-2 mb-0">Ci sono altre <?php echo (int) $d->richiesteNascoste; ?> richieste più vecchie: scegli un filtro per restringere l'elenco.</p><?php endif; ?>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <?php if ((int) $d->diarioAttivo === 1): ?>
    <section id="registro" class="mb-5" aria-labelledby="titolo-registro">
        <h2 class="ui-sezione mb-2" id="titolo-registro"><i class="fa fa-book-open me-1" aria-hidden="true"></i>Registro del mezzo</h2>
        <p class="text-secondary small">Tutte le tratte scritte nei diari dei viaggi di questo mezzo, nell'ordine in cui sono state fatte. Di partenza si vede il mese in corso: cambia le date per guardare un altro periodo. Lo stesso registro si scarica qui sotto, uguale per il pannello e per «Le mie risorse».</p>
        <form method="GET" action="risorsa_gestisci.php#registro" class="d-flex flex-wrap gap-2 align-items-end mb-3">
            <input type="hidden" name="id" value="<?php echo (int) $d->id; ?>">
            <div><label class="form-label small fw-bold mb-0" for="rg-dal">Dal</label><input type="date" class="form-control form-control-sm" id="rg-dal" name="rdal" value="<?php echo $d->regDal; ?>"></div>
            <div><label class="form-label small fw-bold mb-0" for="rg-al">Al</label><input type="date" class="form-control form-control-sm" id="rg-al" name="ral" value="<?php echo $d->regAl; ?>"></div>
            <button type="submit" class="btn btn-sm btn-primary fw-bold">Mostra</button>
            <span class="ms-auto small d-flex flex-wrap gap-2 align-items-center"><i class="fa fa-download text-secondary" aria-hidden="true"></i>Scarica:
                <?php foreach ($d->elenco('regScarica') as $f): ?><a class="btn btn-sm btn-outline-success py-0" data-risponde-file href="<?php echo $f->url; ?>"><?php echo $f->formato; ?></a><?php endforeach; ?></span>
        </form>
        <div class="alert alert-light border small py-2" id="registro-totali"><strong><?php echo (int) $d->regViaggi; ?> <?php echo (int) $d->regViaggi === 1 ? 'viaggio' : 'viaggi'; ?> · <?php echo (int) $d->regTratte; ?> <?php echo (int) $d->regTratte === 1 ? 'tratta' : 'tratte'; ?> · <?php echo $d->regKm; ?> km · <?php echo $d->regLitri; ?> litri</strong> nel periodo.</div>
        <?php $senza = $d->elenco('regSenza'); if ($senza): ?>
        <div class="alert alert-warning small py-2" id="registro-senza"><i class="fa fa-circle-exclamation me-1" aria-hidden="true"></i><strong><?php echo count($senza); ?> <?php echo count($senza) === 1 ? 'viaggio finito senza tratte' : 'viaggi finiti senza tratte'; ?>:</strong>
            <?php foreach ($senza as $m): ?><a href="<?php echo $m->url; ?>" class="ms-2 text-nowrap"><?php echo $m->quando; ?> <?php echo $m->chi; ?></a><?php endforeach; ?></div>
        <?php endif; ?>
        <?php $righeReg = $d->elenco('regRighe'); if (!$righeReg): ?>
        <p class="text-secondary small">Nessuna tratta nel periodo scelto.</p>
        <?php else: ?>
        <div class="table-responsive card border-0 shadow-sm"><table class="table table-sm align-middle small mb-0" id="registro-tabella">
            <thead class="table-light"><tr><th>Data</th><th>Conducente</th><th>Partenza</th><th>Arrivo</th><th class="text-end">Km iniziali</th><th class="text-end">Km finali</th><th class="text-end">Percorsi</th><th class="text-end">Litri</th><th>Viaggio</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($righeReg as $t): ?>
                <tr>
                    <td class="text-nowrap"><?php echo $t->data; ?></td><td><?php echo $t->conducente; ?></td><td><?php echo $t->partenza; ?></td><td><?php echo $t->arrivo; ?></td>
                    <td class="text-end"><?php echo $t->kmIniziali; ?></td><td class="text-end"><?php echo $t->kmFinali; ?></td><td class="text-end fw-bold"><?php echo $t->percorsi; ?></td><td class="text-end"><?php echo $t->litri; ?></td>
                    <td class="text-nowrap"><a href="<?php echo $t->url; ?>"><?php echo $t->codice; ?></a></td>
                    <td class="text-end text-nowrap"><?php if ((int) $t->verificato === 1): ?><span class="badge text-bg-success" title="Verificato da <?php echo $t->verificatoDa; ?>">verificato</span><?php else: ?><span class="badge text-bg-light border">da verificare</span><?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <section id="indisponibilita" aria-labelledby="titolo-indisponibilita">
        <h2 class="ui-sezione mb-2" id="titolo-indisponibilita">Indisponibilità</h2>
        <p class="text-secondary small">I giorni, o le ore, in cui la risorsa non si può prenotare (manutenzione, ferie, uno strumento fermo). Chi prenota vede quelle ore chiuse nel calendario e non può sceglierle. Le prenotazioni già fatte non si cancellano da sole: dopo aver salvato ti mostro quelle coperte e decidi tu quali annullare.</p>

        <?php $coperte = $d->elenco('coperte'); ?>
        <?php if ((int) $d->chiusuraId > 0): ?>
        <div id="coperte" class="mb-4">
            <?php if ($coperte): ?>
            <div class="alert alert-warning" role="status">
                <strong><i class="fa fa-triangle-exclamation me-1" aria-hidden="true"></i><?php echo count($coperte) === 1 ? 'C\'è già una prenotazione' : 'Ci sono già ' . count($coperte) . ' prenotazioni'; ?> dentro l'indisponibilità che hai appena inserito.</strong>
                Restano valide finché non le annulli: chi ha prenotato riceve l'email di annullamento; la nota che scrivi resta registrata sulla prenotazione.
            </div>
            <div class="table-responsive">
                <table class="table table-sm align-middle small">
                    <thead class="table-light"><tr><th scope="col">Quando</th><th scope="col">Chi</th><th scope="col">Motivo</th><th scope="col">Stato</th><th scope="col"><span class="visually-hidden">Annulla</span></th></tr></thead>
                    <tbody>
                    <?php foreach ($coperte as $p): ?>
                        <tr>
                            <td class="text-nowrap"><strong><?php echo $p->quando; ?></strong><div class="text-secondary"><?php echo $p->codice; ?></div></td>
                            <td><?php echo $p->chi; ?><div class="text-secondary"><?php echo $p->email; ?></div></td>
                            <td><?php echo $p->motivo; ?></td>
                            <td><span class="badge text-bg-<?php echo (int) $p->inAttesa === 1 ? 'warning' : 'success'; ?>"><?php echo $p->stato; ?></span></td>
                            <td class="text-end">
                                <form method="POST" action="risorsa_gestisci.php?id=<?php echo (int) $d->id; ?>" class="d-flex flex-wrap gap-1 justify-content-end m-0" data-conferma="Annullare la prenotazione di <?php echo $p->chi; ?>? Riceve un'email." data-conferma-pulsante="Sì, annulla" data-conferma-livello="pericolo">
                                    <?php echo $d->grezzo('campoCsrf'); ?>
                                    <input type="hidden" name="azione" value="annulla">
                                    <input type="hidden" name="id" value="<?php echo (int) $d->id; ?>">
                                    <input type="hidden" name="prenotazione" value="<?php echo (int) $p->id; ?>">
                                    <input type="hidden" name="chiusura" value="<?php echo (int) $d->chiusuraId; ?>">
                                    <input type="text" name="nota" class="form-control form-control-sm ui-maxw-260" maxlength="500" placeholder="Nota (facoltativa)" aria-label="Nota sulla prenotazione di <?php echo $p->chi; ?> (facoltativa)">
                                    <button type="submit" class="btn btn-sm btn-outline-danger">Annulla la prenotazione</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php else: ?>
            <div class="alert alert-success small py-2" role="status"><i class="fa fa-circle-check me-1" aria-hidden="true"></i>Dentro l'indisponibilità non ci sono (più) prenotazioni da annullare.</div>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <h3 class="h6 fw-bold mb-2">Quelle in programma</h3>
        <?php $elenco = $d->elenco('elenco'); ?>
        <?php if (!$elenco): ?>
            <p class="text-secondary small">Nessuna indisponibilità in programma: la risorsa è prenotabile negli orari di apertura.</p>
        <?php else: ?>
        <div class="table-responsive mb-4">
            <table class="table table-sm align-middle small">
                <thead class="table-light"><tr><th scope="col">Giorni</th><th scope="col">Ore</th><th scope="col">Motivo</th><th scope="col">Inserita da</th><th scope="col"><span class="visually-hidden">Togli</span></th></tr></thead>
                <tbody>
                <?php foreach ($elenco as $c): ?>
                    <tr>
                        <td class="text-nowrap"><strong><?php echo $c->quando; ?></strong></td>
                        <td><?php echo $c->ore; ?></td>
                        <td><?php echo $c->motivo !== '' ? $c->motivo : '—'; ?><?php if ((int) $c->dellArea === 1): ?> <span class="badge text-bg-secondary">tutta l'area</span><?php endif; ?><?php if ((int) $c->coperta === 1): ?> <span class="badge text-bg-warning">appena inserita</span><?php endif; ?></td>
                        <td><?php echo $c->chi !== '' ? $c->chi : '—'; ?></td>
                        <td class="text-end">
                            <?php if ((int) $c->dellArea !== 1): ?>
                            <form method="POST" action="risorsa_gestisci.php?id=<?php echo (int) $d->id; ?>" class="m-0" data-conferma="Togliere questa indisponibilità? La risorsa torna prenotabile in quel periodo." data-conferma-pulsante="Sì, toglila">
                                <?php echo $d->grezzo('campoCsrf'); ?>
                                <input type="hidden" name="azione" value="togli">
                                <input type="hidden" name="id" value="<?php echo (int) $d->id; ?>">
                                <input type="hidden" name="chiusura" value="<?php echo (int) $c->id; ?>">
                                <button type="submit" class="btn btn-sm btn-outline-secondary">Togli</button>
                            </form>
                            <?php else: ?><span class="text-secondary">la toglie chi gestisce l'area</span><?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>

        <form method="POST" action="risorsa_gestisci.php?id=<?php echo (int) $d->id; ?>#nuova" class="card border-0 shadow-sm" id="nuova">
            <?php echo $d->grezzo('campoCsrf'); ?>
            <input type="hidden" name="azione" value="aggiungi">
            <input type="hidden" name="id" value="<?php echo (int) $d->id; ?>">
            <div class="card-header bg-white fw-bold"><i class="fa fa-calendar-xmark me-1 text-danger" aria-hidden="true"></i>Aggiungi un'indisponibilità</div>
            <div class="card-body">
                <?php if ($d->errore !== ''): ?><div class="alert alert-danger small py-2" role="alert"><?php echo $d->errore; ?></div><?php endif; ?>
                <div class="row g-3">
                    <div class="col-6 col-md-3"><label class="form-label small fw-bold" for="gdDal">Dal giorno *</label><input type="date" class="form-control" id="gdDal" name="dal" required min="<?php echo $d->oggi; ?>" value="<?php echo $d->valDal; ?>"></div>
                    <div class="col-6 col-md-3"><label class="form-label small fw-bold" for="gdAl">Al giorno <span class="fw-normal text-secondary">(se è più di uno)</span></label><input type="date" class="form-control" id="gdAl" name="al" min="<?php echo $d->oggi; ?>" value="<?php echo $d->valAl; ?>"></div>
                    <div class="col-6 col-md-3"><label class="form-label small fw-bold" for="gdDalle">Dalle ore <span class="fw-normal text-secondary">(facoltativa)</span></label><input type="time" class="form-control" id="gdDalle" name="dalle" value="<?php echo $d->valDalle; ?>"></div>
                    <div class="col-6 col-md-3"><label class="form-label small fw-bold" for="gdAlle">Alle ore <span class="fw-normal text-secondary">(facoltativa)</span></label><input type="time" class="form-control" id="gdAlle" name="alle" value="<?php echo $d->valAlle; ?>"></div>
                    <div class="col-12">
                        <label class="form-label small fw-bold" for="gdMotivo">Motivo *</label>
                        <input type="text" class="form-control" id="gdMotivo" name="motivo" required maxlength="255" value="<?php echo $d->valMotivo; ?>" placeholder="es. Manutenzione dello strumento, chiusura per ferie">
                        <div class="form-text">Lo vede chi guarda il calendario. Senza le ore la risorsa è chiusa per i giorni interi; con le ore, di ogni giorno è chiusa solo da quell'ora a quell'ora e il resto resta prenotabile.</div>
                    </div>
                </div>
            </div>
            <div class="card-footer bg-white"><button type="submit" class="btn btn-danger fw-bold"><i class="fa fa-plus me-1" aria-hidden="true"></i>Aggiungi l'indisponibilità</button></div>
        </form>
    </section>

    <section id="scheda" class="mt-5" aria-labelledby="titolo-scheda">
        <h2 class="ui-sezione mb-2" id="titolo-scheda">Scheda</h2>
        <p class="text-secondary small">Come si presenta la risorsa a chi prenota. Area, tipo, referenti e indirizzi per le email li cambia chi gestisce l'area dal pannello.</p>
        <form method="POST" action="risorsa_gestisci.php?id=<?php echo (int) $d->id; ?>#scheda" class="card border-0 shadow-sm">
            <?php echo $d->grezzo('campoCsrf'); ?>
            <input type="hidden" name="azione" value="scheda">
            <input type="hidden" name="id" value="<?php echo (int) $d->id; ?>">
            <div class="card-body">
                <?php if ($d->erroreScheda !== ''): ?><div class="alert alert-danger small py-2" role="alert"><?php echo $d->erroreScheda; ?></div><?php endif; ?>
                <div class="row g-3">
                    <div class="col-md-6"><label class="form-label small fw-bold" for="gsNome">Nome *</label><input type="text" class="form-control" id="gsNome" name="nome" value="<?php echo $d->schNome; ?>" required maxlength="150"></div>
                    <div class="col-md-6"><label class="form-label small fw-bold" for="gsLuogo">Luogo</label><input type="text" class="form-control" id="gsLuogo" name="luogo" value="<?php echo $d->schLuogo; ?>" maxlength="255" placeholder="es. Cubo 4B, piano terra"></div>
                    <div class="col-md-6"><label class="form-label small fw-bold" for="gsDescr">Descrizione</label><textarea class="form-control" id="gsDescr" name="descrizione" rows="3" maxlength="3000" placeholder="Attrezzature, regole d'uso, cosa portare…"><?php echo $d->schDescrizione; ?></textarea></div>
                    <div class="col-6 col-md-2"><label class="form-label small fw-bold" for="gsCap">Capienza</label><input type="number" min="0" class="form-control" id="gsCap" name="capienza" value="<?php echo $d->schCapienza; ?>"></div>
                    <div class="col-6 col-md-4"><label class="form-label small fw-bold" for="gsCol">Colore nel calendario</label>
                        <div class="d-flex align-items-center gap-3">
                            <input type="color" class="form-control form-control-color flex-shrink-0" id="gsCol" name="colore" data-togli-spunta="#gsColNo" value="<?php echo $d->schColore; ?>">
                            <div class="form-check small m-0 text-nowrap"><input class="form-check-input" type="checkbox" name="colore_nessuno" value="1" id="gsColNo"<?php echo (int) $d->schSenzaColore === 1 ? ' checked' : ''; ?>><label class="form-check-label" for="gsColNo">nessun colore</label></div>
                        </div></div>
                    <div class="col-12"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="gsAtt" name="attiva"<?php echo (int) $d->schAttiva === 1 ? ' checked' : ''; ?>><label class="form-check-label small" for="gsAtt">Prenotabile (se lo spegni nessuno può prenotare, le prenotazioni già fatte restano)</label></div></div>
                </div>
            </div>
            <div class="card-footer bg-white"><button type="submit" class="btn btn-primary fw-bold"><i class="fa fa-save me-1" aria-hidden="true"></i>Salva la scheda</button></div>
        </form>
    </section>

    <?php if (!$ar): ?>
    <section id="orari" class="mt-5" aria-labelledby="titolo-orari">
        <h2 class="ui-sezione mb-2" id="titolo-orari">Orari</h2>
        <p class="text-secondary small">Fino a due fasce al giorno (per esempio mattina e pomeriggio); un giorno vuoto è chiuso. Le fasce sono divise in slot della durata scelta nelle regole. Una fascia con una sola ora, o con la fine prima dell'inizio, non viene salvata.<?php if ((int) $d->aPeriodo === 1): ?> Per un mezzo gli orari sono facoltativi: senza nessuna fascia si può prendere e riportare a qualunque ora.<?php endif; ?></p>
        <form method="POST" action="risorsa_gestisci.php?id=<?php echo (int) $d->id; ?>#orari" class="card border-0 shadow-sm">
            <?php echo $d->grezzo('campoCsrf'); ?>
            <input type="hidden" name="azione" value="orari">
            <input type="hidden" name="id" value="<?php echo (int) $d->id; ?>">
            <div class="card-body"><?php echo $d->parziale('pannello/_risorse_orari', ['righe' => $d->grezzo('righeOrari')]); ?></div>
            <div class="card-footer bg-white"><button type="submit" class="btn btn-primary fw-bold"><i class="fa fa-save me-1" aria-hidden="true"></i>Salva gli orari</button></div>
        </form>
    </section>
    <?php endif; ?>

    <section id="regole" class="mt-5" aria-labelledby="titolo-regole">
        <h2 class="ui-sezione mb-2" id="titolo-regole">Regole di prenotazione</h2>
        <p class="small mb-3"><strong>Come si prenota:</strong> <?php echo (int) $d->aRichiesta === 1 ? 'a richiesta (laboratorio a campioni): chi ha bisogno invia una richiesta e il laboratorio indica quando consegna.' : ((int) $d->aPeriodo === 1 ? 'dal… al… (auto e mezzi): chi prenota sceglie giorno e ora di inizio e di fine, anche su più giorni (ritiro e riconsegna si accendono in «Diario di bordo e ritiro», qui sotto). Senza orari il mezzo si prende e si riporta a qualunque ora.' : 'a orario: chi prenota sceglie uno slot nel calendario.'); ?>
            <span class="text-secondary">Lo cambia chi gestisce l'area, dal pannello.</span><?php if ($ar): ?> Per un laboratorio a richiesta non servono orari, durata dello slot, slot di fila, preavviso e giorni: restano qui solo le regole su chi può chiedere.<?php endif; ?></p>
        <form method="POST" action="risorsa_gestisci.php?id=<?php echo (int) $d->id; ?>#regole" class="card border-0 shadow-sm">
            <?php echo $d->grezzo('campoCsrf'); ?>
            <input type="hidden" name="azione" value="regole">
            <input type="hidden" name="id" value="<?php echo (int) $d->id; ?>">
            <div class="card-body">
                <div class="row g-3">
                    <div class="col-6 col-md-3<?php echo $ar ? ' d-none' : ''; ?>"><label class="form-label small fw-bold" for="grDur">Durata dello slot</label>
                        <select class="form-select" id="grDur" name="durata_slot"><?php foreach ($d->elenco('durate') as $m): ?><option value="<?php echo $m->valore; ?>"<?php echo (int) $m->scelta === 1 ? ' selected' : ''; ?>><?php echo $m->testo; ?></option><?php endforeach; ?></select></div>
                    <div class="col-6 col-md-3<?php echo $ar || (int) $d->aPeriodo === 1 ? ' d-none' : ''; ?>"><label class="form-label small fw-bold" for="grMax">Slot di fila per prenotazione</label><input type="number" min="1" max="12" class="form-control" id="grMax" name="max_slot" value="<?php echo (int) $d->maxSlot; ?>"></div>
                    <div class="col-6 col-md-3<?php echo $ar ? ' d-none' : ''; ?>"><label class="form-label small fw-bold" for="grAnt">Preavviso (ore)</label><input type="number" min="0" max="720" class="form-control" id="grAnt" name="anticipo_ore" value="<?php echo (int) $d->anticipo; ?>"></div>
                    <div class="col-6 col-md-3<?php echo $ar ? ' d-none' : ''; ?>"><label class="form-label small fw-bold" for="grGg">Prenotabile fino a (giorni da oggi)</label><input type="number" min="1" max="365" class="form-control" id="grGg" name="max_giorni" value="<?php echo (int) $d->maxGiorni; ?>"></div>
                    <div class="col-md-6"><label class="form-label small fw-bold" for="grAcc">Chi può prenotare</label>
                        <select class="form-select" id="grAcc" name="accesso"><?php foreach ($d->elenco('accessi') as $a): ?><option value="<?php echo $a->chiave; ?>"<?php echo (int) $a->scelta === 1 ? ' selected' : ''; ?>><?php echo $a->nome; ?></option><?php endforeach; ?></select>
                        <div class="form-text">Chi gestisce l'area può sempre prenotare.</div></div>
                    <div class="col-12 d-flex flex-wrap gap-4">
                        <div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="grAppr" name="approvazione"<?php echo (int) $d->approvazione === 1 ? ' checked' : ''; ?>><label class="form-check-label small" for="grAppr">Ogni richiesta va approvata</label></div>
                        <div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="grRip" name="ripetizione"<?php echo (int) $d->ripetizione === 1 ? ' checked' : ''; ?>><label class="form-check-label small" for="grRip">Consenti la ripetizione (per esempio un corso per tutto il semestre)</label></div>
                        <div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="grMot" name="chiede_motivo"<?php echo (int) $d->chiedeMotivo === 1 ? ' checked' : ''; ?>><label class="form-check-label small" for="grMot">Chiedi il motivo (obbligatorio)</label></div>
                    </div>
                </div>
            </div>
            <div class="card-footer bg-white"><button type="submit" class="btn btn-primary fw-bold"><i class="fa fa-save me-1" aria-hidden="true"></i>Salva le regole</button></div>
        </form>
    </section>

    <?php if ((int) $d->aMezzo === 1): ?>
    <section id="mezzo" class="mt-5" aria-labelledby="titolo-mezzo">
        <h2 class="ui-sezione mb-2" id="titolo-mezzo">Diario di bordo e ritiro</h2>
        <p class="text-secondary small">Due interruttori indipendenti: accendi solo quello che serve per questo mezzo. I campi del diario li cambia chi gestisce l'area, dal pannello.</p>
        <form method="POST" action="risorsa_gestisci.php?id=<?php echo (int) $d->id; ?>#mezzo" class="card border-0 shadow-sm">
            <?php echo $d->grezzo('campoCsrf'); ?>
            <input type="hidden" name="azione" value="mezzo">
            <input type="hidden" name="id" value="<?php echo (int) $d->id; ?>">
            <div class="card-body">
                <div class="row g-3">
                    <div class="col-md-6"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="gmDia" name="diario_attivo" value="1" aria-describedby="gmDiaAiuto"<?php echo (int) $d->diarioObbligatorio === 1 ? ' checked' : ''; ?>><label class="form-check-label fw-bold" for="gmDia">Diario di bordo obbligatorio</label></div>
                        <div class="form-text" id="gmDiaAiuto">Chi ha usato il mezzo deve compilarlo; finché non lo fa non può prenotare di nuovo e riceve un promemoria al giorno.</div></div>
                    <div class="col-md-6"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="gmRit" name="ritiro_riconsegna" value="1" aria-describedby="gmRitAiuto"<?php echo (int) $d->ritiroRiconsegna === 1 ? ' checked' : ''; ?>><label class="form-check-label fw-bold" for="gmRit">Ritiro e riconsegna</label></div>
                        <div class="form-text" id="gmRitAiuto">Chi prenota segna quando prende il mezzo e quando lo riporta, con i km.</div></div>
                </div>
            </div>
            <div class="card-footer bg-white"><button type="submit" class="btn btn-primary fw-bold"><i class="fa fa-save me-1" aria-hidden="true"></i>Salva diario e ritiro</button></div>
        </form>
    </section>
    <?php endif; ?>

    <?php if ((int) $d->aServizi === 1): ?>
    <section id="servizi" class="mt-5" aria-labelledby="titolo-servizi">
        <h2 class="ui-sezione mb-2" id="titolo-servizi">Servizi e analisi</h2>
        <p class="text-secondary small">Le analisi e i servizi che il laboratorio offre. Se ce ne sono, chi prenota o chiede ne sceglie almeno uno e indica la quantità (nei limiti che scrivi qui). I giorni lavorativi sono un tempo indicativo: chi sceglie vede il massimo tra le voci scelte, e quando prendi in carico una richiesta la data di consegna si propone da sola. Le scelte già fatte restano leggibili anche se poi cambi il nome o togli un servizio.</p>
        <div class="card border-0 shadow-sm"><div class="card-body">
            <?php echo $d->parziale('pannello/_risorse_servizi', ['righe' => $d->grezzo('serviziRighe'), 'mostraCampioni' => $d->grezzo('serviziMostraCampioni'), 'chiedeCampioni' => $d->grezzo('serviziChiedeCampioni'), 'errore' => $d->grezzo('serviziErrore'),
                'campoCsrf' => $d->grezzo('campoCsrf'), 'nascosti' => [['nome' => 'azione', 'valore' => 'servizi'], ['nome' => 'id', 'valore' => $d->grezzo('id')]],
                'azione' => 'risorsa_gestisci.php?id=' . (int) $d->id . '#servizi', 'pulsanteNome' => 'salva', 'pulsanteValore' => '1', 'altre' => $d->grezzo('serviziAltre'),
                'copiaNascosti' => [['nome' => 'azione', 'valore' => 'copia_servizi'], ['nome' => 'id', 'valore' => $d->grezzo('id')]], 'copiaPulsanteNome' => 'copia', 'copiaPulsanteValore' => '1']); ?>
        </div></div>
    </section>
    <?php endif; ?>

    <section id="campi" class="mt-5" aria-labelledby="titolo-campi">
        <h2 class="ui-sezione mb-2" id="titolo-campi">Campi del modulo</h2>
        <p class="text-secondary small">Le domande in più che chi prenota deve compilare (per esempio «Tipo di analisi» o «Dichiaro di aver letto il regolamento»). Le risposte arrivano a chi gestisce la risorsa, nell'email e nell'esportazione.</p>
        <div class="card border-0 shadow-sm"><div class="card-body">
            <?php echo $d->parziale('pannello/_risorse_campi', ['campi' => $d->grezzo('campi'), 'tipi' => $d->grezzo('tipiCampo'), 'campoCsrf' => $d->grezzo('campoCsrf'),
                'nascosti' => [['nome' => 'azione', 'valore' => 'campi'], ['nome' => 'id', 'valore' => $d->grezzo('id')]],
                'azione' => 'risorsa_gestisci.php?id=' . (int) $d->id . '#campi', 'pulsanteNome' => 'salva', 'pulsanteValore' => '1']); ?>
        </div></div>
    </section>
</div>
