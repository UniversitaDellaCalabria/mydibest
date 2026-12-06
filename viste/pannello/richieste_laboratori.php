<?php if (!($d ?? null) instanceof \App\Http\DatiVista) { exit; } // «Richieste ai laboratori» del pannello (scheda di admin/prenotazioni_risorse.php, solo per le aree con un laboratorio a richiesta). Dati: pid, filtri (stato, risorsa, dal, al, q), stati (valore, testo, scelto), laboratori (id, nome, scelto), filtrato (1 se c'è un filtro), scaricaHtml (il menu Scarica, già pronto), totale, voci (codice, url, messaggi (quanti: il numero sul pulsante «Messaggi»), inviata, chi, email, laboratorio, titolo, campioni, servizi, stato, classeStato, consegna, ritardo, presoDa, chiusa, risposte: domanda, risposta): vedi ElencoRichieste::voci ?>
<form method="GET" action="prenotazioni_risorse.php" class="card border-0 shadow-sm mb-3">
    <input type="hidden" name="p_id" value="<?php echo (int) $d->pid; ?>"><input type="hidden" name="modo" value="richieste">
    <div class="card-body row g-2 align-items-end">
        <div class="col-6 col-md-2"><label class="form-label small fw-bold mb-0" for="rqSt">Stato</label>
            <select class="form-select form-select-sm" id="rqSt" name="stato"><option value="">Tutti</option><?php foreach ($d->elenco('stati') as $s): ?><option value="<?php echo $s->valore; ?>"<?php echo (int) $s->scelto === 1 ? ' selected' : ''; ?>><?php echo $s->testo; ?></option><?php endforeach; ?></select></div>
        <div class="col-6 col-md-3"><label class="form-label small fw-bold mb-0" for="rqRis">Laboratorio</label>
            <select class="form-select form-select-sm" id="rqRis" name="risorsa"><option value="0">Tutti</option><?php foreach ($d->elenco('laboratori') as $l): ?><option value="<?php echo (int) $l->id; ?>"<?php echo (int) $l->scelto === 1 ? ' selected' : ''; ?>><?php echo $l->nome; ?></option><?php endforeach; ?></select></div>
        <div class="col-6 col-md-2"><label class="form-label small fw-bold mb-0" for="rqDal">Inviate dal</label><input type="date" class="form-control form-control-sm" id="rqDal" name="dal" value="<?php echo $d->filtri->dal; ?>"></div>
        <div class="col-6 col-md-2"><label class="form-label small fw-bold mb-0" for="rqAl">al</label><input type="date" class="form-control form-control-sm" id="rqAl" name="al" value="<?php echo $d->filtri->al; ?>"></div>
        <div class="col-md-3"><label class="form-label small fw-bold mb-0" for="rqQ">Cerca</label><input type="search" class="form-control form-control-sm" id="rqQ" name="q" maxlength="80" value="<?php echo $d->filtri->q; ?>" placeholder="Titolo, richiedente, email, codice"></div>
        <div class="col-12 d-flex flex-wrap gap-2">
            <button type="submit" class="btn btn-sm btn-primary fw-bold"><i class="fa fa-filter me-1" aria-hidden="true"></i>Filtra</button>
            <?php if ((int) $d->filtrato === 1): ?><a class="btn btn-sm btn-outline-secondary" href="prenotazioni_risorse.php?p_id=<?php echo (int) $d->pid; ?>&amp;modo=richieste">Togli i filtri</a><?php endif; ?>
            <?php echo $d->grezzo('scaricaHtml'); ?>
            <span class="small text-secondary align-self-center ms-auto"><?php echo (int) $d->totale; ?> <?php echo (int) $d->totale === 1 ? 'richiesta' : 'richieste'; ?></span>
        </div>
    </div>
</form>

<div class="card border-0 shadow-sm">
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0 small" id="tabella-richieste">
            <thead class="table-light"><tr><th scope="col">Codice</th><th scope="col">Inviata il</th><th scope="col">Richiedente</th><th scope="col">Laboratorio</th><th scope="col">Titolo</th><th scope="col" class="text-end">Campioni</th><th scope="col">Stato</th><th scope="col">Consegna stimata</th><th scope="col">Presa in carico da</th><th scope="col">Chiusa il</th><th scope="col"><span class="visually-hidden">Apri e messaggi</span></th></tr></thead>
            <tbody>
            <?php $voci = $d->elenco('voci'); if (!$voci): ?><tr><td colspan="11" class="text-center text-muted py-4">Nessuna richiesta con questi filtri.</td></tr><?php endif; ?>
            <?php foreach ($voci as $q): ?>
                <tr>
                    <td class="text-nowrap font-monospace"><a href="<?php echo $q->url; ?>" class="text-decoration-none"><?php echo $q->codice; ?></a></td>
                    <td class="text-nowrap"><?php echo $q->inviata; ?></td>
                    <td><?php echo $q->chi; ?><div><a href="mailto:<?php echo $q->email; ?>" class="text-decoration-none"><?php echo $q->email; ?></a></div></td>
                    <td><?php echo $q->laboratorio; ?></td>
                    <td class="ui-maxw-260"><?php echo $q->titolo; ?><?php if ($q->servizi !== ''): ?><div class="small"><span class="text-secondary">Servizi:</span> <strong><?php echo $q->servizi; ?></strong></div><?php endif; ?><?php foreach ($q->elenco('risposte') as $r): ?><div class="small"><span class="text-secondary"><?php echo $r->domanda; ?>:</span> <strong><?php echo $r->risposta; ?></strong></div><?php endforeach; ?></td>
                    <td class="text-end"><?php echo (int) $q->campioni; ?></td>
                    <td><span class="badge <?php echo $q->classeStato; ?>"><?php echo $q->stato; ?></span></td>
                    <td class="text-nowrap"><?php echo $q->consegna !== '' ? $q->consegna : '—'; ?><?php if ((int) $q->ritardo === 1): ?> <span class="badge text-bg-danger">in ritardo</span><?php endif; ?></td>
                    <td><?php echo $q->presoDa !== '' ? $q->presoDa : '—'; ?></td>
                    <td class="text-nowrap"><?php echo $q->chiusa !== '' ? $q->chiusa : '—'; ?></td>
                    <td class="text-end text-nowrap">
                        <a class="btn btn-sm btn-outline-primary" href="<?php echo $q->url; ?>"><i class="fa fa-folder-open me-1" aria-hidden="true"></i>Apri<span class="visually-hidden"> la richiesta <?php echo $q->codice; ?></span></a>
                        <a class="btn btn-sm btn-outline-secondary" href="<?php echo $q->url; ?>#messaggi"><i class="fa fa-comments me-md-1" aria-hidden="true"></i><span class="d-none d-md-inline">Messaggi</span><span class="visually-hidden d-md-none">Messaggi</span><?php if ((int) $q->messaggi > 0): ?> <span class="badge text-bg-primary"><?php echo (int) $q->messaggi; ?></span><?php endif; ?><span class="visually-hidden"> della richiesta <?php echo $q->codice; ?></span></a>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
