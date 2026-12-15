<?php if (!($d ?? null) instanceof \App\Http\DatiVista) { exit; } // Pagina di chi approva. Dati: quale (elenco | richiesta | mancante), avvisoHtml e temaHtml (HTML già preparato), e per ogni «quale»: vedi la classe PaginaApprovaPubblicazioni ?>
<?php echo $d->grezzo('temaHtml'); ?>
<div class="container my-4 ui-maxw-960" id="approva-pubblicazioni">
    <?php echo $d->grezzo('avvisoHtml'); ?>
<?php if ((string) $d->grezzo('quale') === 'elenco'): ?>
    <?php $approva = (int) $d->grezzo('approva') === 1; $da = $approva ? $d->elenco('da') : $d->elenco('conoscenza'); $decise = $d->elenco('decise'); ?>
    <header class="ui-pagina-testa">
        <a href="area_personale.php" class="ui-indietro"><i class="fa fa-arrow-left me-1" aria-hidden="true"></i>Area personale</a>
        <?php if ($approva): ?>
        <h1>Richieste di pubblicazione da approvare</h1>
        <p>Le richieste passano in due passaggi: controllo e Direttore. Per ogni passaggio basta una persona sola: chi arriva dopo vede chi ha deciso e quando.</p>
        <?php else: ?>
        <h1>Richieste di pubblicazione per conoscenza</h1>
        <p>Le ricevi solo per conoscenza: puoi leggerle e aprire i file, ma non devi fare niente. Le controlla l'incaricato, poi le approva il Direttore.</p>
        <?php endif; ?>
    </header>

    <h2 class="ui-sezione mb-2"><?php echo $approva ? 'Da approvare' : 'In attesa di approvazione'; ?> (<?php echo count($da); ?>)</h2>
    <?php if (!$da): ?>
        <div class="ap-vuoto"><i class="fa fa-circle-check" aria-hidden="true"></i><div><strong><?php echo $approva ? 'Non c\'è niente da approvare.' : 'Nessuna richiesta in attesa.'; ?></strong><br>Quando arriva una richiesta nuova ricevi una email.</div></div>
    <?php endif; ?>
    <div class="d-flex flex-column gap-3 mb-4">
    <?php foreach ($da as $p): ?>
        <div class="ap-scheda">
            <?php if ($p->locandina !== ''): ?>
                <img src="<?php echo $p->locandina; ?>" alt="Locandina di «<?php echo $p->titolo; ?>»" class="ap-miniatura" loading="lazy" data-nascondi-errore>
            <?php else: ?>
                <span class="ap-miniatura ap-miniatura-vuota" aria-hidden="true"><i class="fa fa-file-lines"></i></span>
            <?php endif; ?>
            <div class="ap-scheda-corpo">
                <h3 class="ap-titolo"><a href="<?php echo $p->href; ?>"><?php echo $p->titolo; ?></a></h3>
                <div class="ap-meta"><i class="fa fa-user" aria-hidden="true"></i> <?php echo $p->richiedente; ?> <span class="ap-sep">·</span> <i class="fa fa-stamp" aria-hidden="true"></i> <?php echo $p->passaggio; ?></div>
                <div class="ap-meta"><i class="fa fa-calendar-day" aria-hidden="true"></i> Evento il <?php echo $p->dataEvento; ?> <span class="ap-sep">·</span> <i class="fa fa-paper-plane" aria-hidden="true"></i> inviata il <?php echo $p->inviata; ?></div>
            </div>
            <a href="<?php echo $p->href; ?>" class="btn <?php echo $approva ? 'btn-danger' : 'btn-outline-secondary'; ?> fw-bold ap-apri"><?php echo $p->azione; ?></a>
        </div>
    <?php endforeach; ?>
    </div>

    <h2 class="ui-sezione mb-2">Decise di recente</h2>
    <?php if (!$decise): ?>
        <p class="text-secondary">Ancora nessuna richiesta decisa.</p>
    <?php endif; ?>
    <div class="d-flex flex-column gap-2">
    <?php foreach ($decise as $x): ?>
        <a href="<?php echo $x->href; ?>" class="ap-decisa">
            <span class="ui-stato <?php echo (int) $x->grezzo('approvata') === 1 ? 'ok' : 'azione'; ?>"><i class="fa <?php echo (int) $x->grezzo('approvata') === 1 ? 'fa-check' : 'fa-xmark'; ?>" aria-hidden="true"></i><?php echo (int) $x->grezzo('approvata') === 1 ? 'Approvata' : 'Respinta'; ?></span>
            <span class="ap-decisa-testo"><strong><?php echo $x->titolo; ?></strong> <span class="ap-sep">·</span> <?php echo $x->richiedente; ?><br>
                <span class="text-secondary">da <?php echo $x->chi; ?> il <?php echo $x->quando; ?></span><?php if ($x->motivo !== ''): ?><br><span class="text-secondary">Motivo: <?php echo $x->motivo; ?></span><?php endif; ?></span>
        </a>
    <?php endforeach; ?>
    </div>

<?php elseif ((string) $d->grezzo('quale') === 'richiesta'): ?>
    <?php $puoDecidere = (int) $d->grezzo('puoDecidere') === 1; $puoCorreggere = (int) $d->grezzo('puoCorreggere') === 1; $attesa = (int) $d->grezzo('attesa') === 1; ?>
    <header class="ui-pagina-testa">
        <a href="<?php echo $d->hrefElenco; ?>" class="ui-indietro"><i class="fa fa-arrow-left me-1" aria-hidden="true"></i>Tutte le richieste</a>
        <h1><?php echo $d->titolo; ?></h1>
        <p>Inviata da <?php echo $d->richiedente; ?> il <?php echo $d->inviata; ?></p>
    </header>

    <?php echo $d->grezzo('passiHtml'); ?>

    <?php if ($d->erroreModulo !== ''): ?>
        <div class="ap-esito azione" role="alert" id="cr-errore"><i class="fa fa-triangle-exclamation" aria-hidden="true"></i><div><strong><?php echo $d->erroreModulo; ?></strong><br><a href="#cr-modulo">Vai ai campi da sistemare</a></div></div>
    <?php endif; ?>

    <?php if ((int) $d->grezzo('decisa') === 1): ?>
        <div class="ap-esito <?php echo (int) $d->grezzo('decisaApprovata') === 1 ? 'ok' : 'azione'; ?>" role="status">
            <i class="fa <?php echo (int) $d->grezzo('decisaApprovata') === 1 ? 'fa-circle-check' : 'fa-circle-xmark'; ?>" aria-hidden="true"></i>
            <div><?php if ((int) $d->grezzo('decisaDaMe') === 1): ?><strong>L'hai <?php echo (int) $d->grezzo('decisaApprovata') === 1 ? 'approvata' : 'respinta'; ?> tu il <?php echo $d->decisaIl; ?>.</strong><?php else: ?><strong>Questa richiesta è già stata <?php echo (int) $d->grezzo('decisaApprovata') === 1 ? 'approvata' : 'respinta'; ?> da <?php echo $d->decisaDa; ?> il <?php echo $d->decisaIl; ?>.</strong><br>Non devi fare niente.<?php endif; ?><?php if ($d->decisaMotivo !== ''): ?><br>Motivo: <?php echo $d->decisaMotivo; ?><?php endif; ?></div>
        </div>
    <?php elseif (!$attesa): ?>
        <div class="ap-esito info" role="status"><i class="fa fa-circle-info" aria-hidden="true"></i><div><strong>Questa richiesta non è in attesa di approvazione</strong> (è «<?php echo $d->statoTesto; ?>»). Non devi fare niente.</div></div>
    <?php elseif ((int) $d->grezzo('perConoscenza') === 1): ?>
        <div class="ap-esito info" role="status"><i class="fa fa-eye" aria-hidden="true"></i><div><strong>La ricevi per conoscenza</strong> (la richiesta è «<?php echo $d->statoTesto; ?>»). Non devi fare niente.</div></div>
    <?php elseif (!$puoDecidere): ?>
        <div class="ap-esito info" role="status"><i class="fa fa-hourglass-half" aria-hidden="true"></i><div><strong>Adesso non tocca a te</strong> (la richiesta è «<?php echo $d->statoTesto; ?>»). Non devi fare niente.</div></div>
    <?php else: ?>
        <div class="ap-esito azione" role="status"><i class="fa fa-hand-point-right" aria-hidden="true"></i><div><strong>Tocca a te.</strong> <?php echo $puoCorreggere ? 'Controlla i testi, correggili se serve, poi approva.' : 'Leggi la richiesta, poi approva o respingi.'; ?><br><?php echo $d->dopoApprova; ?></div></div>
    <?php endif; ?>

    <?php if ($d->grezzo('rivisti') !== []): ?>
        <?php $rivisti = $d->rivisti; ?>
        <div class="ap-esito info cr-rivisti" role="status"><i class="fa fa-pen-to-square" aria-hidden="true"></i><div>
            <strong>Testi rivisti da <?php echo $rivisti->chi; ?>: <?php echo $rivisti->campi; ?>.</strong>
            <details class="mt-1"><summary>Com'era scritto prima</summary>
                <dl class="cr-prima mb-0">
                <?php foreach ($rivisti->elenco('dettagli') as $v): ?>
                    <dt><?php echo $v->etichetta; ?></dt>
                    <dd><?php echo $v->grezzo('prima'); ?></dd>
                <?php endforeach; ?>
                </dl>
            </details>
        </div></div>
    <?php endif; ?>

    <?php if ($d->grezzo('righe') !== []): ?>
    <h2 class="ui-sezione mb-2"><?php echo $puoCorreggere ? 'Da guardare (non si cambiano)' : 'La richiesta'; ?></h2>
    <div class="ap-riepilogo">
        <dl class="ap-righe">
        <?php foreach ($d->elenco('righe') as $riga): ?>
            <dt><?php echo $riga->etichetta; ?></dt>
            <dd><?php echo $riga->grezzo('valore'); ?></dd>
        <?php endforeach; ?>
        </dl>
    </div>
    <?php endif; ?>

    <?php if ($puoCorreggere): ?>
        <?php $cfg = $d->configJs; ?>
        <h2 class="ui-sezione mb-2 mt-4">Da controllare e correggere</h2>
        <form method="POST" action="approva_pubblicazioni.php?id=<?php echo (int) $d->grezzo('id'); ?>" class="ap-riepilogo ui-modulo cr-modulo" id="cr-modulo" novalidate
              data-tinymce-base="<?php echo $cfg->tinymceBase; ?>" data-tinymce-it="<?php echo $cfg->tinymceIt; ?>"
              data-max-contenuto="<?php echo $cfg->maxContenuto; ?>" data-max-sottotitolo="<?php echo $cfg->maxSottotitolo; ?>" data-max-social-testo="<?php echo $cfg->maxSocialTesto; ?>">
            <?php echo $d->grezzo('campoCsrf'); ?>
            <input type="hidden" name="id" value="<?php echo (int) $d->grezzo('id'); ?>">
            <input type="hidden" name="fase" value="<?php echo $d->fase; ?>">
            <input type="hidden" name="versione" value="<?php echo $d->versione; ?>">
            <p class="small text-secondary mt-3 mb-0">Cambia solo quello che è sbagliato. I file (locandina, copertina, allegati) qui sopra non si modificano.</p>
            <?php foreach ($d->elenco('campi') as $c): ?>
                <div class="cr-campo<?php echo $c->errore !== '' ? ' cr-con-errore' : ''; ?>" data-campo="<?php echo $c->chiave; ?>">
                <?php if ((string) $c->grezzo('tipo') === 'scelta' || (string) $c->grezzo('tipo') === 'multi'): ?>
                    <fieldset>
                        <legend class="form-label fw-bold"><?php echo $c->etichetta; ?><?php if ((int) $c->grezzo('obbligatorio') === 1): ?> <span class="text-danger" aria-hidden="true">*</span><?php endif; ?></legend>
                        <?php foreach ($c->elenco('opzioni') as $o): ?>
                            <div class="form-check<?php echo (string) $c->grezzo('tipo') === 'scelta' ? ' form-check-inline' : ''; ?>">
                                <input class="form-check-input" type="<?php echo (string) $c->grezzo('tipo') === 'scelta' ? 'radio' : 'checkbox'; ?>" name="<?php echo $o->nome; ?>" id="<?php echo $o->id; ?>" value="<?php echo $o->valore; ?>"<?php echo (int) $o->grezzo('spuntato') === 1 ? ' checked' : ''; ?>>
                                <label class="form-check-label" for="<?php echo $o->id; ?>"><?php echo $o->etichetta; ?></label>
                            </div>
                        <?php endforeach; ?>
                        <?php if ((int) $c->grezzo('haAltra') === 1): ?>
                            <div class="mt-2">
                                <label class="form-label" for="cr-altra-pagina">Altra pagina del sito DiBEST <span class="fw-normal text-secondary">(facoltativo)</span></label>
                                <input type="text" class="form-control" name="altra_pagina" id="cr-altra-pagina" value="<?php echo $c->altra; ?>" placeholder="https://dibest.unical.it/…">
                            </div>
                        <?php endif; ?>
                    </fieldset>
                <?php elseif ((string) $c->grezzo('tipo') === 'spunta'): ?>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="<?php echo $c->chiave; ?>" id="<?php echo $c->id; ?>" value="1"<?php echo (int) $c->grezzo('spuntato') === 1 ? ' checked' : ''; ?>>
                        <label class="form-check-label fw-bold" for="<?php echo $c->id; ?>"><?php echo $c->etichetta; ?></label>
                    </div>
                <?php else: ?>
                    <label class="form-label fw-bold" for="<?php echo $c->id; ?>"><?php echo $c->etichetta; ?><?php if ((int) $c->grezzo('obbligatorio') === 1): ?> <span class="text-danger" aria-hidden="true">*</span><?php endif; ?></label>
                    <?php if ((string) $c->grezzo('tipo') === 'area' || (string) $c->grezzo('tipo') === 'editor'): ?>
                        <textarea class="form-control<?php echo (string) $c->grezzo('tipo') === 'editor' ? ' cr-editor' : ''; ?>" name="<?php echo $c->chiave; ?>" id="<?php echo $c->id; ?>" rows="<?php echo (int) $c->grezzo('righe'); ?>"><?php echo $c->valore; ?></textarea>
                    <?php else: ?>
                        <input type="<?php echo $c->tipoHtml; ?>" class="form-control<?php echo in_array((string) $c->grezzo('tipoHtml'), ['date', 'number'], true) ? ' cr-corto' : ''; ?>" name="<?php echo $c->chiave; ?>" id="<?php echo $c->id; ?>" value="<?php echo $c->valore; ?>"<?php echo (int) $c->grezzo('maxlength') > 0 ? ' maxlength="' . (int) $c->grezzo('maxlength') . '"' : ''; ?><?php echo (string) $c->grezzo('tipoHtml') === 'number' ? ' step="any"' : ''; ?>>
                    <?php endif; ?>
                    <?php if ((int) $c->grezzo('max') > 0): ?>
                        <div class="ui-contatore" id="cr-conta-<?php echo $c->chiave; ?>" data-max="<?php echo (int) $c->grezzo('max'); ?>" aria-live="polite"><span class="cr-n"></span> / <?php echo (int) $c->grezzo('max'); ?> caratteri</div>
                    <?php endif; ?>
                <?php endif; ?>
                <?php if ($c->errore !== ''): ?><div class="cr-errore" role="alert"><i class="fa fa-circle-exclamation me-1" aria-hidden="true"></i><?php echo $c->errore; ?></div><?php endif; ?>
                <?php if ((int) $c->grezzo('cambiato') === 1): ?>
                    <details class="cr-adesso"><summary>Com'è salvato adesso</summary><div><?php echo $c->grezzo('prima'); ?></div></details>
                <?php endif; ?>
                </div>
            <?php endforeach; ?>
            <noscript><p class="small text-secondary mt-3">Il contenuto è scritto con pochi segni (&lt;p&gt;, &lt;strong&gt;, &lt;em&gt;): lasciali dove sono.</p></noscript>
            <p class="cr-sporco" id="cr-sporco" role="status" hidden><i class="fa fa-pen me-1" aria-hidden="true"></i>Hai delle correzioni non salvate: premi «Salva le correzioni» o «<?php echo $d->etichettaApprova; ?>».</p>
            <div class="ap-azioni mb-3">
                <button type="submit" name="correggi" value="salva" class="btn btn-outline-primary btn-lg fw-bold ap-grande"><i class="fa fa-floppy-disk me-2" aria-hidden="true"></i>Salva le correzioni</button>
                <button type="submit" name="correggi" value="approva" class="btn btn-success btn-lg fw-bold ap-grande" data-conferma="<?php echo $d->confermaApprova; ?>"><i class="fa fa-check me-2" aria-hidden="true"></i><?php echo $d->etichettaApprova; ?></button>
            </div>
            <p class="small text-secondary mb-3"><?php echo $d->dopoApprova; ?> «Salva le correzioni» tiene la richiesta qui, ancora da controllare.</p>
        </form>
        <script src="<?php echo $d->tinymceJs; ?>"></script>
        <script src="assets/js/approva-pubblicazioni.js?v=2"></script>
    <?php endif; ?>

    <?php if ($attesa && $puoDecidere): ?>
        <div class="ap-azioni">
            <?php if (!$puoCorreggere): ?>
            <form method="POST" action="approva_pubblicazioni.php?id=<?php echo (int) $d->grezzo('id'); ?>" class="ap-form-approva" data-conferma="<?php echo $d->confermaApprova; ?>">
                <?php echo $d->grezzo('campoCsrf'); ?>
                <input type="hidden" name="id" value="<?php echo (int) $d->grezzo('id'); ?>">
                <input type="hidden" name="fase" value="<?php echo $d->fase; ?>">
                <button type="submit" name="approva" value="1" class="btn btn-success btn-lg fw-bold ap-grande">
                    <i class="fa fa-check me-2" aria-hidden="true"></i><?php echo $d->etichettaApprova; ?>
                </button>
            </form>
            <?php endif; ?>
            <details class="ap-respingi"<?php if ((int) $d->grezzo('apriRespingi') === 1): ?> open<?php endif; ?>>
                <summary class="btn btn-outline-danger btn-lg fw-bold ap-grande"><i class="fa fa-xmark me-2" aria-hidden="true"></i>Respingi</summary>
                <form method="POST" action="approva_pubblicazioni.php?id=<?php echo (int) $d->grezzo('id'); ?>" class="ap-motivo" data-conferma="Respingere la richiesta «<?php echo $d->titolo; ?>»? Il motivo che hai scritto arriva a chi l'ha inviata.<?php echo $puoCorreggere ? ' Le correzioni che hai scritto e non hai salvato NON vengono salvate.' : ''; ?>" data-conferma-livello="pericolo" data-conferma-pulsante="Sì, respingi">
                    <?php echo $d->grezzo('campoCsrf'); ?>
                    <input type="hidden" name="id" value="<?php echo (int) $d->grezzo('id'); ?>">
                    <input type="hidden" name="fase" value="<?php echo $d->fase; ?>">
                    <?php if ($puoCorreggere): ?>
                        <p class="ap-avviso"><i class="fa fa-triangle-exclamation me-1" aria-hidden="true"></i><strong>Attenzione:</strong> se hai scritto delle correzioni e non le hai salvate, respingendo non vengono salvate. Per tenerle, premi prima «Salva le correzioni».</p>
                    <?php endif; ?>
                    <label for="ap-motivo-testo" class="form-label fw-bold">Perché la respingi? Lo leggerà chi ha inviato la richiesta.</label>
                    <textarea id="ap-motivo-testo" name="motivo" class="form-control" rows="4" maxlength="<?php echo (int) $d->grezzo('maxMotivo'); ?>" required></textarea>
                    <button type="submit" name="respingi" value="1" class="btn btn-danger btn-lg fw-bold ap-grande mt-3">
                        <i class="fa fa-xmark me-2" aria-hidden="true"></i>Respingi con questo motivo
                    </button>
                </form>
            </details>
        </div>
        <?php if (!$puoCorreggere): ?><p class="small text-secondary"><?php echo $d->dopoApprova; ?></p><?php endif; ?>
    <?php endif; ?>

<?php else: ?>
    <header class="ui-pagina-testa">
        <a href="approva_pubblicazioni.php" class="ui-indietro"><i class="fa fa-arrow-left me-1" aria-hidden="true"></i>Tutte le richieste</a>
        <h1>Richiesta non trovata</h1>
        <p>Questa richiesta non esiste più. Torna all'elenco per vedere quelle da approvare.</p>
    </header>
<?php endif; ?>
</div>
