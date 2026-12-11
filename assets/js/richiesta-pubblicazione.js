/*
 * richiesta-pubblicazione.js - la procedura a passi della richiesta di pubblicazione (richiesta_pubblicazione.php).
 * Il controllo vero dei dati è sul server (ServizioPubblicazioni::valida): qui il browser aiuta soltanto, con gli stessi messaggi.
 * Quali campi ci sono, quali sono obbligatori e come si chiamano NON è scritto qui: li passa la pagina nell'attributo data-campi del modulo
 * (ConfigurazioneCampi::regole(), scelti dall'amministratore in Amministrazione › Campi e colonne); un passo senza campi visibili non è nella pagina.
 * - un passo alla volta, con barra di avanzamento e Indietro / Avanti; si va avanti solo se il passo è compilato;
 * - i contatori di sottotitolo e contenuto contano come RegolePubblicazione::lunghezzaTesto (testo senza formattazione, entità come un carattere,
 *   a capo come spazio, spazi ai lati esclusi) e diventano rossi oltre il limite;
 * - il contenuto ha l'editor semplice (TinyMCE del portale: grassetto e corsivo);
 * - il riquadro del Public Engagement compare con «Cittadinanza»;
 * - il riepilogo dell'ultimo passo ha «Modifica» accanto a ogni sezione;
 * - «Dove vuoi che si pubblichi?»: con l'elenco delle pagine pieno sono caselle (pagine_scelte[]) più «Altra pagina del sito DiBEST», che deve stare su un host
 *   di unical.it con «dibest» nel nome (come RegolePubblicazione::indirizzoDibest); con l'elenco vuoto è un indirizzo libero;
 * - passo 5: la locandina (un file, sempre obbligatoria), gli altri allegati e le immagini (facoltativi);
 * - i social: ogni richiesta è per il sito e per i social (dal 09/12/2026 niente domanda Sì/No), quindi testo e copertina si chiedono e si controllano sempre;
 * - l'anteprima della copertina (dal file scelto o, se manca, dalla locandina) si disegna con lo stesso calcolo di CopertinaSocial::misure, nel passo 5 e
 *   nel riepilogo: è solo un disegno, il file vero lo fa sempre il server;
 * - locandina PDF e nessuna immagine scelta dal docente: il browser disegna la prima pagina con pdf.js (caricato solo allora, con isEvalSupported: false), ne fa un JPEG
 *   (lato lungo 2000 punti, fondo bianco), lo mostra nell'anteprima e lo mette nel campo social_copertina (DataTransfer): il server lo tratta come una copertina caricata
 *   a mano. Vale sempre l'ultima locandina scelta; l'immagine scelta dal docente vince, e se la toglie si torna alla locandina; «Avanti» e «Invia» premuti mentre il PDF
 *   si prepara aspettano. Il disegno ha un tempo massimo di 30 secondi e usa intent «print» (finisce anche con la scheda nascosta); un file con quel nome già nel campo all'apertura si svuota.
 *   Se il PDF non si legge (protetto, rovinato, troppo lento, browser senza DataTransfer) resta la richiesta di un'immagine e «Vuoi usare un'altra immagine?» si apre;
 * - «Parti dal contenuto» riempie il testo per i social con sottotitolo e contenuto senza formattazione, tagliati al limite a parola intera;
 * - i campi nuovi aggiunti dall'amministratore (x_<n>, contenitori con data-extra) si controllano e si riassumono come gli altri, ognuno nel suo passo
 *   (anche il primo e l'ultimo); messaggi uguali a quelli del server (LetturaRisposte, lo stesso codice di MyForms).
 * Senza JavaScript la pagina resta un modulo unico con i passi uno sotto l'altro.
 */
(function () {
    'use strict';
    var form = document.getElementById('rp-form');
    if (!form) { return; }

    var passi = Array.prototype.slice.call(form.querySelectorAll('.rp-passo'));
    var TOTALE = passi.length;
    var cfg = form.dataset;
    var corrente = 0;
    // I testi formattati del passo 3: chiave del campo => altezza dell'editor
    var FORMATTATI = { contenuto: 300 };
    var editor = {};
    var editorInAvvio = {};

    // Le regole dei campi come le ha scelte l'amministratore: {chiave: {visibile, obbligatorio, etichetta}}. Senza, vale tutto com'era.
    var campi = {};
    try { campi = JSON.parse(cfg.campi || '{}') || {}; } catch (x) { campi = {}; }
    function vis(k) { return !campi[k] || campi[k].visibile !== false; }
    function obb(k) { return vis(k) && (!campi[k] || campi[k].obbligatorio !== false); }
    function etichetta(k, predefinita) { return campi[k] && campi[k].etichetta ? campi[k].etichetta : predefinita; }

    function el(id) { return document.getElementById(id); }
    function valore(nome) { var e = form.elements[nome]; return e ? String(e.value || '').trim() : ''; }
    function numeroPasso(i) { return parseInt(passi[i].dataset.passo, 10); }
    // Posizione (0, 1, …) del passo con quel numero tra i passi della pagina: i passi senza campi visibili mancano
    function indicePasso(numero) {
        for (var i = 0; i < passi.length; i++) { if (numeroPasso(i) === numero) { return i; } }
        return 0;
    }

    // ── Conteggio dei caratteri: lo stesso del server (RegolePubblicazione::lunghezzaTesto) ──
    var SPAZI_AI_LATI = /^[ \t\n\r\0\x0B ]+|[ \t\n\r\0\x0B ]+$/g;
    function decodifica(s) {
        // come html_entity_decode: solo le entità scritte per intero (con il punto e virgola); le altre «&» restano com'è
        var t = document.createElement('textarea');
        t.innerHTML = s.replace(/&(?!#\d+;|#x[0-9a-f]+;|[a-z][a-z0-9]*;)/gi, '&amp;');
        return t.value;
    }
    function togliTag(s) { return s.replace(/<!--[\s\S]*?-->|<\?[\s\S]*?\?>|<\/?[a-zA-Z][^>]*>?/g, ''); }
    function lunghezzaTesto(html) {
        html = html.replace(/<br\s*\/?>|<\/p>\s*<p[^>]*>/gi, ' ');
        return Array.from(decodifica(togliTag(html)).replace(SPAZI_AI_LATI, '')).length;
    }
    // il sottotitolo sul server prima perde i tag e ha gli spazi ridotti a uno (RegolePubblicazione::normalizza)
    function lunghezzaSottotitolo(s) { return lunghezzaTesto(togliTag(s).replace(/\s+/g, ' ').trim()); }
    // il testo per i social è testo semplice: si contano i caratteri, senza gli spazi ai lati (come mb_strlen sul server)
    function lunghezzaSocial() {
        var c = form.elements.social_testo;
        return c ? Array.from(c.value.replace(/\r\n/g, '\n').replace(SPAZI_AI_LATI, '')).length : 0;
    }
    function htmlDi(k) {
        if (editor[k]) { return editor[k].getContent(); }
        return form.elements[k] ? form.elements[k].value : '';
    }

    // ── Anteprima della copertina per i social: lo stesso calcolo del server (CopertinaSocial). Solo un disegno: non si invia niente ──
    var COPERTINA = { l: parseInt(cfg.copertinaL, 10), a: parseInt(cfg.copertinaA, 10), maxPunti: parseInt(cfg.copertinaMaxPunti, 10) };
    // come CopertinaSocial::misure: tutta dentro, più grande possibile, proporzioni uguali, centrata
    function misureCopertina(l, a) {
        l = Math.max(1, l);
        a = Math.max(1, a);
        var scala = Math.min(COPERTINA.l / l, COPERTINA.a / a);
        var nl = Math.max(1, Math.min(COPERTINA.l, Math.round(l * scala + 1e-9))); // il + 1e-9: un mezzo esatto va in su come con round() di PHP
        var na = Math.max(1, Math.min(COPERTINA.a, Math.round(a * scala + 1e-9)));
        return { x: Math.floor((COPERTINA.l - nl) / 2), y: Math.floor((COPERTINA.a - na) / 2), l: nl, a: na };
    }
    // ── Copertina dalla locandina PDF: il browser disegna la prima pagina (pdf.js, caricato solo al primo PDF), ne fa un JPEG e lo mette nel campo social_copertina ──
    // Il server la tratta come una copertina caricata a mano (le sue regole non cambiano). `auto` ricorda quello che il browser ha fatto per la locandina di adesso:
    // {stato: 'attesa'|'pronta'|'errore', giro, jpeg: File, messaggio, nelCampo: true se il file nel campo l'ha messo il codice, fine: Promise che si risolve sempre}.
    // La scelta del docente vince: un file scelto da lui nel campo si riconosce perché `nelCampo` è falso.
    var PUNTI_PDF = 2000; // lato lungo dell'immagine fatta dal PDF
    var TEMPO_MASSIMO = 30000; // millisecondi: oltre, il PDF vale come «non leggibile»
    var DA_LOCANDINA = 'La prepara il portale dalla locandina: non devi caricare niente.';
    var auto = null;
    var giroPdf = 0; // ogni nuova scelta della locandina lo alza: il lavoro di un PDF vecchio che finisce tardi non conta
    var promessaPdfjs = null;
    var copertinaCampo = el('social_copertina');
    function proprio() { return !!copertinaCampo && copertinaCampo.files.length > 0 && !(auto && auto.nelCampo); }
    function puoDataTransfer() {
        try { var dt = new DataTransfer(); return !!dt && 'files' in dt && 'files' in HTMLInputElement.prototype; } catch (x) { return false; }
    }
    function mettiNelCampo(file) {
        var dt = new DataTransfer();
        dt.items.add(file);
        copertinaCampo.files = dt.files; // l'assegnazione non lancia l'evento «change»: quello è solo di chi sceglie un file
        if (copertinaCampo.files.length !== 1) { throw new Error('campo'); }
    }
    function svuotaCampo() {
        try { copertinaCampo.files = new DataTransfer().files; } catch (x) { copertinaCampo.value = ''; }
    }
    function caricaPdfjs() {
        if (window.pdfjsLib) { return Promise.resolve(window.pdfjsLib); }
        if (!promessaPdfjs) {
            promessaPdfjs = new Promise(function (ok, no) {
                var s = document.createElement('script');
                s.src = cfg.pdfjs;
                s.onload = function () {
                    if (!window.pdfjsLib) { promessaPdfjs = null; no(new Error('pdfjs')); return; }
                    window.pdfjsLib.GlobalWorkerOptions.workerSrc = cfg.pdfjsWorker;
                    ok(window.pdfjsLib);
                };
                s.onerror = function () { promessaPdfjs = null; no(new Error('pdfjs')); };
                document.head.appendChild(s);
            });
        }
        return promessaPdfjs;
    }
    function leggiByte(file) {
        return new Promise(function (ok, no) {
            var r = new FileReader();
            r.onload = function () { ok(new Uint8Array(r.result)); };
            r.onerror = function () { no(new Error('lettura')); };
            r.readAsArrayBuffer(file);
        });
    }
    // La prima pagina del PDF come JPEG su fondo bianco, lato lungo PUNTI_PDF (solo questa funzione parla con pdf.js)
    // Un PDF che non finisce mai lascerebbe «Avanti» e «Invia» bloccati: dopo TEMPO_MASSIMO vale come «PDF non leggibile» e il lavoro si annulla.
    function jpegDaPdf(file) {
        var compito = null, disegno = null, timer = null;
        var lavoro = jpegDaPdfSenzaLimite(file, function (c) { compito = c; }, function (d) { disegno = d; });
        var limite = new Promise(function (ok, no) {
            timer = window.setTimeout(function () {
                try { if (disegno) { disegno.cancel(); } } catch (x) { /* già finito */ }
                try { if (compito) { compito.destroy(); } } catch (x) { /* già chiuso */ }
                no(new Error('tempo'));
            }, TEMPO_MASSIMO);
        });
        function pulisci() { window.clearTimeout(timer); }
        lavoro.then(pulisci, pulisci);
        lavoro.catch(function () { /* se ha vinto il tempo, l'errore del lavoro annullato non serve a nessuno */ });
        return Promise.race([lavoro, limite]);
    }
    function jpegDaPdfSenzaLimite(file, ricordaCompito, ricordaDisegno) {
        var compito = null;
        return Promise.all([leggiByte(file), caricaPdfjs()]).then(function (r) {
            compito = r[1].getDocument({ data: r[0], isEvalSupported: false }); // isEvalSupported: false (CVE-2024-4367, e la CSP non ha unsafe-eval)
            ricordaCompito(compito);
            return compito.promise;
        }).then(function (pdf) {
            return pdf.getPage(1);
        }).then(function (pagina) {
            var v1 = pagina.getViewport({ scale: 1 });
            var vp = pagina.getViewport({ scale: PUNTI_PDF / Math.max(v1.width, v1.height, 1) });
            var tela = document.createElement('canvas');
            tela.width = Math.max(1, Math.floor(vp.width));
            tela.height = Math.max(1, Math.floor(vp.height));
            var c = tela.getContext('2d');
            c.fillStyle = '#fff';
            c.fillRect(0, 0, tela.width, tela.height);
            // intent «print»: pdf.js non aspetta requestAnimationFrame, quindi il disegno finisce anche se il docente passa a un'altra scheda del browser
            var disegno = pagina.render({ canvasContext: c, viewport: vp, background: '#fff', intent: 'print' });
            ricordaDisegno(disegno);
            return disegno.promise.then(function () { return tela; });
        }).then(function (tela) {
            // se per qualche motivo supera il peso massimo di un file si abbassa la qualità
            return new Promise(function (ok, no) {
                var qualita = [0.9, 0.8, 0.7, 0.55, 0.4];
                (function prova(i) {
                    tela.toBlob(function (b) {
                        if (!b) { no(new Error('jpeg')); return; }
                        if (b.size > parseInt(cfg.maxByte, 10) && i + 1 < qualita.length) { prova(i + 1); return; }
                        if (b.size > parseInt(cfg.maxByte, 10)) { no(new Error('jpeg')); return; }
                        ok(new File([b], 'copertina-dalla-locandina.jpg', { type: 'image/jpeg' }));
                    }, 'image/jpeg', qualita[i]);
                })(0);
            });
        }).then(function (jpeg) {
            if (compito) { compito.destroy(); }
            return jpeg;
        }, function (x) {
            if (compito) { compito.destroy(); }
            throw x;
        });
    }
    function messaggioPdfNonLeggibile(x) {
        if (x && x.message === 'pdfjs') { return 'Il programma che legge i PDF non è disponibile in questo momento. Apri «Vuoi usare un\'altra immagine?» e carica una JPG o PNG della locandina.'; }
        if (x && x.message === 'tempo') { return 'Il PDF ci mette troppo a essere letto per farne la copertina. Apri «Vuoi usare un\'altra immagine?» e carica una JPG o PNG della locandina.'; }
        if (x && x.name === 'PasswordException') { return 'Il PDF è protetto da password, quindi non riesco a farne la copertina. Apri «Vuoi usare un\'altra immagine?» e carica una JPG o PNG della locandina.'; }
        return 'Non riesco a leggere questo PDF per farne la copertina (forse è rovinato o troppo particolare). Apri «Vuoi usare un\'altra immagine?» e carica una JPG o PNG della locandina.';
    }
    // La locandina di adesso, se è un PDF (che si può provare a leggere): File, altrimenti null
    function locandinaPdf() {
        var loc = el('locandina') ? el('locandina').files : [];
        if (loc.length !== 1 || estensione(loc[0].name) !== 'pdf') { return null; }
        return errorePerFile(loc, ['pdf'], 'PDF', 1, '') ? null : loc[0];
    }
    // Parte il lavoro per la locandina PDF di adesso, se serve (nessuna immagine scelta dal docente, PDF leggibile come file, browser con DataTransfer)
    function avviaCopertinaDaPdf() {
        var pdf = locandinaPdf();
        if (!pdf || !copertinaCampo || proprio() || auto || !puoDataTransfer()) { return; }
        var mio = ++giroPdf;
        var a = auto = { stato: 'attesa', giro: mio, jpeg: null, messaggio: '', nelCampo: false, fine: null };
        a.fine = jpegDaPdf(pdf).then(function (jpeg) {
            if (mio !== giroPdf) { return; } // nel frattempo è stata scelta un'altra locandina
            a.jpeg = jpeg;
            if (!proprio()) { mettiNelCampo(jpeg); a.nelCampo = true; } // se il docente ha scelto una sua immagine, vince la sua
            a.stato = 'pronta';
        }).catch(function (x) {
            if (mio !== giroPdf) { return; }
            if (a.nelCampo) { svuotaCampo(); a.nelCampo = false; }
            a.stato = 'errore';
            a.messaggio = messaggioPdfNonLeggibile(x);
        }).then(function () {
            if (mio !== giroPdf) { return; }
            if (a.stato === 'errore') { apriAltraImmagine(); }
            aggiornaStatoCopertina();
            anteprima();
        });
    }
    // Scelta una locandina nuova: il lavoro del PDF di prima non vale più
    function nuovaLocandina() {
        giroPdf++;
        if (auto && auto.nelCampo) { svuotaCampo(); }
        auto = null;
        avviaCopertinaDaPdf();
    }
    // Il docente ha scelto (o tolto) un file nel campo della copertina: se l'ha tolto si torna alla locandina
    function nuovaCopertinaScelta() {
        if (auto) { auto.nelCampo = false; }
        if (!proprio()) {
            if (auto && auto.stato === 'pronta') { try { mettiNelCampo(auto.jpeg); auto.nelCampo = true; } catch (x) { auto = null; } }
            else if (!auto) { avviaCopertinaDaPdf(); }
        }
        aggiornaStatoCopertina();
    }
    function apriAltraImmagine() { var d = el('rp-altra-immagine'); if (d) { d.open = true; } }
    // Le due righe sotto il campo: cosa c'è dentro e, se l'ha scelta il docente, come toglierla
    function aggiornaStatoCopertina() {
        var stato = el('rp-copertina-stato'), togli = el('rp-copertina-togli');
        if (!stato || !togli) { return; }
        var mia = proprio();
        togli.hidden = !mia;
        if (auto && auto.nelCampo) {
            stato.textContent = 'Qui c\'è l\'immagine fatta dal portale dalla locandina, non l\'hai scelta tu: non serve cambiarla. Scegli un altro file solo se ne vuoi usare uno tuo.';
        } else if (mia) {
            stato.textContent = 'Hai scelto una tua immagine: vale questa, al posto di quella della locandina.';
        } else {
            stato.textContent = '';
        }
    }
    // Quando il PDF si sta ancora preparando e il docente va avanti o invia: si aspetta, poi si rifà quello che aveva chiesto.
    // `azione` è l'ultima richiesta in attesa; chi torna indietro la annulla.
    var azioneInAttesa = 0;
    function pdfInPreparazione() { return !!auto && auto.stato === 'attesa' && !proprio(); }
    function dopoIlPdf(bottone, azione) {
        if (!pdfInPreparazione()) { return false; }
        var id = ++azioneInAttesa;
        var testoPrima = bottone.innerHTML;
        bottone.disabled = true;
        bottone.textContent = 'Preparo l\'anteprima…';
        auto.fine.then(function () {
            bottone.disabled = false;
            bottone.innerHTML = testoPrima;
            if (id === azioneInAttesa) { azione(); } // se nel frattempo ha fatto altro, non si ripete
        });
        return true;
    }

    // Da cosa si fa la copertina, come sul server: quella scelta apposta, altrimenti la locandina (immagine, o prima pagina del PDF).
    // {file, da} se c'è l'immagine, {attesa: true} se il PDF si sta preparando, altrimenti {messaggio}
    function sorgenteCopertina() {
        var cop = copertinaCampo ? copertinaCampo.files : [];
        if (proprio()) {
            var ec = errorePerFile(cop, ['jpg', 'jpeg', 'png'], 'JPG o PNG', 1, 'La copertina è un file solo.');
            return ec ? { messaggio: ec } : { file: cop[0], da: 'Dall\'immagine che hai scelto qui. La copertina vera la prepara il portale quando invii.' };
        }
        var loc = el('locandina') ? el('locandina').files : [];
        if (loc.length === 0) { return { messaggio: 'Scegli la locandina: qui vedi come viene la copertina.' }; }
        var el_ = errorePerFile(loc, ['pdf', 'jpg', 'jpeg', 'png'], 'PDF, JPG o PNG', 1, 'La locandina è un file solo.');
        if (el_) { return { messaggio: el_ }; }
        if (estensione(loc[0].name) === 'pdf') {
            if (!auto) { return { messaggio: cfg.messaggioPdf }; } // browser senza DataTransfer
            if (auto.stato === 'attesa') { return { attesa: true }; }
            if (auto.stato === 'errore') { return { messaggio: auto.messaggio }; }
            return { file: auto.jpeg, da: DA_LOCANDINA };
        }
        return { file: loc[0], da: DA_LOCANDINA };
    }
    // L'immagine aperta dal browser (una volta per file); l'orientamento scritto dal telefono (EXIF) lo rispetta il browser, come fa il server
    var aperta = null;
    function apri(file) {
        if (!aperta || aperta.file !== file) {
            aperta = { file: file, promessa: new Promise(function (ok, no) {
                var indirizzo = URL.createObjectURL(file);
                var img = new Image();
                var illeggibile = 'Non riesco a leggere l\'immagine: salvala di nuovo come JPG o PNG.';
                img.onload = function () {
                    URL.revokeObjectURL(indirizzo);
                    var l = img.naturalWidth, a = img.naturalHeight;
                    if (!l || !a) { no(illeggibile); return; }
                    if (l * a > COPERTINA.maxPunti) { no('L\'immagine è troppo grande (' + l + ' × ' + a + ' punti): caricane una più piccola, bastano ' + COPERTINA.l + ' × ' + COPERTINA.a + '.'); return; }
                    ok(img);
                };
                img.onerror = function () { URL.revokeObjectURL(indirizzo); no(illeggibile); };
                img.src = indirizzo;
            }) };
        }
        return aperta.promessa;
    }
    function disegnaCopertina(tela, img) {
        var c = tela.getContext('2d');
        var p = misureCopertina(img.naturalWidth, img.naturalHeight);
        c.setTransform(tela.width / COPERTINA.l, 0, 0, tela.height / COPERTINA.a, 0, 0); // si disegna con le misure vere (1080 × 1350), la tela è più piccola
        c.fillStyle = '#fff';
        c.fillRect(0, 0, COPERTINA.l, COPERTINA.a);
        c.imageSmoothingQuality = 'high';
        c.drawImage(img, p.x, p.y, p.l, p.a);
    }
    var giro = 0; // vale solo l'ultima scelta: un'immagine grande può finire di aprirsi dopo quella scelta dopo
    function anteprima() {
        var box = el('rp-anteprima');
        if (!box) { return; }
        var mio = ++giro;
        var tela = el('rp-anteprima-tela'), testo = el('rp-anteprima-testo');
        box.hidden = false;
        function soloTesto(m) {
            tela.hidden = true;
            // la stessa frase già scritta in rosso accanto al campo non si ripete
            var rosso = form.querySelector('[data-errore-per="social_copertina"]');
            testo.textContent = rosso && rosso.textContent === m ? '' : m;
        }
        var s = sorgenteCopertina();
        if (s.attesa) { soloTesto('Preparo l\'anteprima…'); box.setAttribute('aria-busy', 'true'); return; }
        box.removeAttribute('aria-busy');
        if (!s.file) { soloTesto(s.messaggio); return; }
        apri(s.file).then(function (img) {
            if (mio !== giro) { return; }
            disegnaCopertina(tela, img);
            tela.hidden = false;
            testo.textContent = s.da;
        }, function (m) {
            if (mio === giro) { soloTesto(m); }
        });
    }
    // Scelto un altro file (copertina o locandina), l'errore scritto sulla copertina non vale più: si toglie, poi si ridisegna
    function nuovaSceltaCopertina() {
        var rosso = form.querySelector('[data-errore-per="social_copertina"]');
        if (rosso) { rosso.textContent = ''; }
        if (copertinaCampo) { copertinaCampo.classList.remove('rp-invalido'); }
        aggiornaStatoCopertina();
        anteprima();
    }
    // La stessa anteprima, più piccola, in una riga del riepilogo
    function anteprimaNelRiepilogo(dd) {
        var s = sorgenteCopertina();
        if (s.attesa) {
            // il PDF si sta ancora preparando (si è arrivati qui da «Modifica»): si aspetta e poi si ridisegna
            var attesa = document.createElement('div');
            attesa.className = 'small text-secondary';
            attesa.textContent = 'Preparo l\'anteprima…';
            dd.appendChild(attesa);
            auto.fine.then(function () {
                if (attesa.parentNode !== dd) { return; } // il riepilogo nel frattempo è stato rifatto
                dd.removeChild(attesa);
                anteprimaNelRiepilogo(dd);
            });
            return;
        }
        if (!s.file) {
            if (s.messaggio) {
                var avv = document.createElement('div');
                avv.className = 'rp-errore';
                avv.textContent = s.messaggio;
                dd.appendChild(avv);
            }
            return;
        }
        var tela = document.createElement('canvas');
        tela.width = Math.floor(COPERTINA.l / 4);
        tela.height = Math.floor(COPERTINA.a / 4);
        tela.className = 'rp-copertina rp-copertina-piccola';
        tela.setAttribute('role', 'img');
        tela.setAttribute('aria-label', 'Anteprima della copertina per i social');
        tela.hidden = true;
        dd.appendChild(tela);
        apri(s.file).then(function (img) { disegnaCopertina(tela, img); tela.hidden = false; }, function (m) {
            var avviso = document.createElement('div');
            avviso.className = 'rp-errore';
            avviso.textContent = m;
            dd.appendChild(avviso);
        });
    }

    // ── «Parti dal contenuto»: sottotitolo e contenuto senza formattazione nel testo per i social ──
    function testoSenzaFormattazione(html) {
        html = html.replace(/<br\s*\/?>[ \t\r\n]*/gi, '\n').replace(/<\/p>\s*<p[^>]*>/gi, '\n');
        return decodifica(togliTag(html)).replace(/\r\n/g, '\n').replace(/[ \t\u00A0]+/g, ' ').replace(/ ?\n ?/g, '\n').replace(/\n{3,}/g, '\n\n').trim();
    }
    // Al più max caratteri (contati come il server), tagliando dopo l'ultima parola intera
    function tagliaAParola(testo, max) {
        var lettere = Array.from(testo);
        if (lettere.length <= max) { return testo; }
        // un carattere in più: se è uno spazio, l'ultima parola ci sta intera
        var m = /^([\s\S]*)\s/.exec(lettere.slice(0, max + 1).join(''));
        return (m && m[1].trim() !== '' ? m[1] : lettere.slice(0, max).join('')).trim();
    }
    function partiDalContenuto() {
        var campo = form.elements.social_testo, esito = el('rp-dal-contenuto-esito');
        var pezzi = [];
        if (form.elements.sottotitolo) { pezzi.push(form.elements.sottotitolo.value.replace(/\s+/g, ' ').trim()); }
        if (form.elements.contenuto) { pezzi.push(testoSenzaFormattazione(htmlDi('contenuto'))); }
        var tutto = pezzi.filter(Boolean).join('\n\n');
        if (tutto === '') { esito.textContent = 'Prima scrivi il sottotitolo o il contenuto.'; return; }
        function riempi() {
            var max = parseInt(cfg.maxSocialTesto, 10);
            campo.value = tagliaAParola(tutto, max);
            esito.textContent = Array.from(tutto).length > max ? 'Testo tagliato a ' + max + ' caratteri: rileggilo e sistemalo.' : 'Testo copiato: rileggilo e accorcialo a piacere.';
            campo.classList.remove('rp-invalido');
            var rosso = form.querySelector('[data-errore-per="social_testo"]');
            if (rosso) { rosso.textContent = ''; }
            aggiornaContatori();
            campo.focus();
        }
        if (campo.value.trim() === '') { riempi(); return; }
        var domanda = 'Sostituire il testo per i social che hai già scritto con sottotitolo e contenuto?';
        if (window.pnConferma) { window.pnConferma(domanda, riempi, { pulsante: 'Sì, sostituisci' }); } else if (window.confirm(domanda)) { riempi(); }
    }

    function aggiornaContatore(id, n, max) {
        var box = el(id);
        if (!box) { return; }
        box.hidden = false;
        box.querySelector('.rp-n').textContent = String(n);
        box.classList.toggle('rp-oltre', n > max);
    }
    function aggiornaContatori() {
        if (form.elements.sottotitolo) { aggiornaContatore('conta-sottotitolo', lunghezzaSottotitolo(form.elements.sottotitolo.value), parseInt(cfg.maxSottotitolo, 10)); }
        if (form.elements.contenuto) { aggiornaContatore('conta-contenuto', lunghezzaTesto(htmlDi('contenuto')), parseInt(cfg.maxContenuto, 10)); }
        if (form.elements.social_testo) { aggiornaContatore('conta-social_testo', lunghezzaSocial(), parseInt(cfg.maxSocialTesto, 10)); }
    }

    // ── Editor semplice del contenuto (TinyMCE del portale, solo grassetto e corsivo): parte quando si arriva al passo dei testi ──
    function avviaEditor() {
        if (typeof window.tinymce === 'undefined') { return; }
        Object.keys(FORMATTATI).forEach(function (k) {
            if (editor[k] || editorInAvvio[k] || !form.elements[k]) { return; }
            editorInAvvio[k] = true;
            window.tinymce.init({
                target: form.elements[k], license_key: 'gpl', language: 'it', language_url: cfg.tinymceIt, base_url: cfg.tinymceBase, suffix: '.min',
                menubar: false, statusbar: false, height: FORMATTATI[k], branding: false, promotion: false, plugins: '',
                toolbar: 'undo redo | bold italic | removeformat', valid_elements: 'strong/b,em/i,br,p',
                setup: function (ed) {
                    ed.on('init', function () { editor[k] = ed; editorInAvvio[k] = false; aggiornaContatori(); });
                    ed.on('input change keyup SetContent', aggiornaContatori);
                }
            }).catch(function () { editorInAvvio[k] = false; });
        });
    }

    // ── Controlli del singolo passo (stessi messaggi del server): solo i campi visibili; quelli facoltativi si controllano se compilati ──
    function urlOk(u) { return /^https?:\/\/[^\s\/?#]+[^\s]*$/i.test(u); }
    // come RegolePubblicazione::indirizzoDibest: host sotto unical.it con «dibest» nel nome
    function indirizzoDibest(u) {
        var m = /^https?:\/\/([^\s\/?#:]+)/i.exec(u);
        if (!m) { return false; }
        var host = m[1].toLowerCase().replace(/\.$/, '');
        return /\.unical\.it$/.test(host) && host.indexOf('dibest') >= 0;
    }
    function dataOk(d) {
        if (!/^\d{4}-\d{2}-\d{2}$/.test(d)) { return false; }
        var x = new Date(d + 'T00:00:00Z'); // in UTC: con l'ora locale, in Italia toISOString() darebbe il giorno prima
        return !isNaN(x.getTime()) && x.toISOString().slice(0, 10) === d;
    }
    function estensione(nome) { var m = /\.([^.]+)$/.exec(nome); return m ? m[1].toLowerCase() : ''; }
    function maxFile() { var mb = parseInt(cfg.maxByte, 10) / 1048576; return (Math.floor(mb) === mb ? mb : mb.toFixed(1).replace('.', ',')) + ' MB'; }
    function errorePerFile(files, ammessi, etichettaFile, massimo, fraseMassimo) {
        if (files.length > massimo) { return fraseMassimo; }
        for (var i = 0; i < files.length; i++) {
            if (files[i].size > parseInt(cfg.maxByte, 10)) { return '«' + files[i].name + '»: il file è troppo grande (massimo ' + maxFile() + ').'; }
            if (ammessi.indexOf(estensione(files[i].name)) < 0) { return '«' + files[i].name + '»: sono ammessi solo file ' + etichettaFile + '.'; }
        }
        return null;
    }

    // ── Campi nuovi dell'amministratore (x_<n>): ogni campo sta in un contenitore con data-extra e data-tipo ──
    function valoriExtra(box) {
        var k = box.dataset.extra, tipo = box.dataset.tipo;
        function etichettaDi(inp) { var l = form.querySelector('label[for="' + inp.id + '"]'); return l ? l.textContent.trim() : inp.value; }
        if (tipo === 'multicheck') { return Array.prototype.map.call(box.querySelectorAll('input[type="checkbox"]:checked'), etichettaDi); }
        if (tipo === 'radio') { var r = box.querySelector('input[type="radio"]:checked'); return r ? [r.value] : []; }
        if (tipo === 'checkbox') { var c = box.querySelector('input[type="checkbox"]'); return c && c.checked ? ['Sì'] : []; }
        var campo = form.elements[k];
        var v = campo ? String(campo.value || '').trim() : '';
        return v === '' ? [] : [v];
    }
    function erroreExtra(box) {
        var k = box.dataset.extra, tipo = box.dataset.tipo;
        var nome = (campi[k] && campi[k].etichetta) || k;
        var v = valoriExtra(box);
        if (v.length === 0) { return obb(k) ? nome + ': campo obbligatorio' : null; }
        if (tipo === 'url') { return urlOk(/^https?:\/\//i.test(v[0]) ? v[0] : 'https://' + v[0]) ? null : nome + ': indirizzo web non valido'; }
        if (tipo === 'date') { return dataOk(v[0]) ? null : nome + ': data non valida'; }
        if (tipo === 'number') { return isNaN(Number(v[0].replace(',', '.'))) ? nome + ': scrivi un numero' : null; }
        return null;
    }
    function controlliExtra(passo, e) {
        passo.querySelectorAll('[data-extra]').forEach(function (box) {
            var k = box.dataset.extra;
            if (!vis(k)) { return; }
            var m = erroreExtra(box);
            if (m) { e[k] = m; }
        });
    }

    var controlli = {
        1: function (e) {
            if (!form.elements.ho_letto.checked) { e.ho_letto = 'Per continuare spunta «Ho letto le note operative».'; }
        },
        2: function (e) {
            var d = valore('data_evento');
            if (d === '') { e.data_evento = 'Indica la data dell\'evento.'; } else if (!dataOk(d)) { e.data_evento = 'La data dell\'evento non è valida.'; }
            if (vis('modalita') && obb('modalita') && !form.querySelector('input[name="modalita"]:checked')) { e.modalita = 'Scegli la modalità di svolgimento: in presenza, online o mista.'; }
            if (vis('url_docente') && form.elements.url_docente) {
                var u = valore('url_docente');
                if (u === '') { if (obb('url_docente')) { e.url_docente = 'Indica l\'indirizzo (URL) della pagina.'; } } else if (!urlOk(u)) { e.url_docente = 'L\'indirizzo deve essere completo e iniziare con http:// o https://.'; }
            } else if (vis('url_docente') && el('rp-pagine')) {
                var altra = valore('altra_pagina');
                if (altra === '') {
                    if (obb('url_docente') && !form.querySelector('.rp-pagina:checked')) { e.url_docente = 'Scegli almeno una pagina dove pubblicare.'; }
                } else if (!urlOk(altra)) { e.url_docente = 'L\'indirizzo «' + altra + '» deve essere completo e iniziare con http:// o https://.';
                } else if (!indirizzoDibest(altra)) { e.url_docente = 'Scegli una pagina del DiBEST: l\'indirizzo deve stare su dibest.unical.it o su un sito di Unical con «dibest» nel nome (per esempio didattica.dibest.unical.it).'; }
            }
            if (vis('altri_link_docente')) {
                var altri = valore('altri_link_docente').split(/\s+/).filter(Boolean);
                for (var i = 0; i < altri.length; i++) {
                    if (!urlOk(altri[i])) { e.altri_link_docente = 'Questo link non è valido: «' + altri[i] + '». Ogni link deve essere completo e iniziare con http:// o https:// (uno per riga).'; break; }
                }
            }
        },
        3: function (e) {
            var t = valore('titolo');
            if (t === '') { e.titolo = 'Scrivi il titolo.'; } else if (Array.from(t).length > parseInt(cfg.maxTitolo, 10)) { e.titolo = 'Il titolo è troppo lungo (massimo ' + cfg.maxTitolo + ' caratteri).'; }
            if (vis('sottotitolo')) {
                var s = lunghezzaSottotitolo(form.elements.sottotitolo.value);
                if (s === 0) { if (obb('sottotitolo')) { e.sottotitolo = 'Scrivi il sottotitolo.'; } } else if (s > parseInt(cfg.maxSottotitolo, 10)) { e.sottotitolo = 'Il sottotitolo ha ' + s + ' caratteri: al massimo ' + cfg.maxSottotitolo + ', spazi inclusi.'; }
            }
            if (vis('contenuto') && form.elements.contenuto) {
                var c = lunghezzaTesto(htmlDi('contenuto'));
                if (c === 0) { if (obb('contenuto')) { e.contenuto = 'Scrivi il contenuto.'; } } else if (c > parseInt(cfg.maxContenuto, 10)) { e.contenuto = 'Il contenuto ha ' + c + ' caratteri: al massimo ' + cfg.maxContenuto + ', spazi inclusi.'; }
            }
        },
        4: function (e) {
            if (vis('destinatari') && !form.querySelector('.rp-destinatario:checked')) { e.destinatari = 'Indica almeno un destinatario dell\'evento.'; }
        },
        5: function (e) {
            // «almeno un allegato» e i numeri massimi vengono dalle impostazioni (attributi data-* del modulo, scritti dalla pagina)
            if (el('locandina')) {
                var l = el('locandina').files;
                if (l.length === 0) { e.locandina = 'Carica la locandina (un file PDF, JPG o PNG).'; } else {
                    var el_ = errorePerFile(l, ['pdf', 'jpg', 'jpeg', 'png'], 'PDF, JPG o PNG', 1, 'La locandina è un file solo: gli altri file vanno negli altri allegati.');
                    if (el_) { e.locandina = el_; }
                }
            }
            if (form.elements.social_testo) {
                var n = lunghezzaSocial();
                if (n === 0) { e.social_testo = 'Scrivi il testo per i social.'; } else if (n > parseInt(cfg.maxSocialTesto, 10)) { e.social_testo = 'Il testo per i social ha ' + n + ' caratteri: al massimo ' + cfg.maxSocialTesto + ', spazi inclusi.'; }
                var cop = copertinaCampo ? copertinaCampo.files : [];
                if (cop.length > 0) {
                    var ec = errorePerFile(cop, ['jpg', 'jpeg', 'png'], 'JPG o PNG', 1, 'La copertina è un file solo.');
                    if (ec) { e.social_copertina = ec; }
                } else if (!e.locandina && locandinaPdf()) {
                    // PDF senza copertina nel campo: il browser non ci è riuscito (o non può). Se sta ancora lavorando, prima si aspetta (dopoIlPdf), qui non è un errore
                    if (!pdfInPreparazione()) { e.social_copertina = auto && auto.stato === 'errore' ? auto.messaggio : cfg.messaggioPdf; }
                }
            }
            if (vis('allegati') && el('allegati')) {
                var a = el('allegati').files;
                if (a.length === 0) { if (cfg.allegatiObbligatori !== '0') { e.allegati = 'Carica almeno un altro allegato, oltre alla locandina (PDF, JPG o PNG).'; } } else {
                    var ea = errorePerFile(a, ['pdf', 'jpg', 'jpeg', 'png'], 'PDF, JPG o PNG', parseInt(cfg.maxAllegati, 10), 'Puoi caricare al massimo ' + cfg.maxAllegati + ' allegati.');
                    if (ea) { e.allegati = ea; }
                }
            }
            if (vis('immagini') && el('immagini')) {
                var ei = errorePerFile(el('immagini').files, ['jpg', 'jpeg', 'png'], 'JPG o PNG', parseInt(cfg.maxImmagini, 10), 'Puoi caricare al massimo ' + cfg.maxImmagini + ' immagini.');
                if (ei) { e.immagini = ei; }
            }
        },
        6: function (e) {
            if (vis('tag') && obb('tag') && valore('tag') === '') { e.tag = 'Scrivi almeno un tag.'; }
            if (vis('data_inizio_pubblicazione')) {
                var d = valore('data_inizio_pubblicazione');
                if (d === '') { if (obb('data_inizio_pubblicazione')) { e.data_inizio_pubblicazione = 'Indica da quando pubblicare la notizia.'; } } else if (!dataOk(d)) { e.data_inizio_pubblicazione = 'La data di inizio pubblicazione non è valida.'; } else if (d < (cfg.primaInizio || cfg.oggi)) { e.data_inizio_pubblicazione = cfg.messaggioInizio || 'La data di inizio pubblicazione non può essere nel passato.'; }
            }
            if (vis('note') && obb('note') && valore('note') === '') { e.note = 'Scrivi le note (se non ce ne sono, scrivi «nessuna»).'; }
        }
    };

    function campoDi(nome) {
        if (nome === 'destinatari') { return el('per_cittadinanza'); }
        if (nome === 'url_docente' && el('rp-pagine')) { return form.querySelector('.rp-pagina') || el('altra_pagina'); }
        if (nome === 'locandina') { return el('locandina'); }
        if (nome === 'allegati') { return el('allegati'); }
        if (nome === 'immagini') { return el('immagini'); }
        if (nome === 'modalita') { return form.querySelector('input[name="modalita"]'); }
        if (/^x_\d+$/.test(nome)) { return form.querySelector('[data-extra="' + nome + '"] input, [data-extra="' + nome + '"] textarea'); }
        return form.elements[nome] || null;
    }

    // Toglie gli errori del passo e mette quelli nuovi; ritorna il primo campo con errore (null se tutto a posto)
    function mostraErrori(passo, errori) {
        passo.querySelectorAll('[data-errore-per]').forEach(function (box) { box.textContent = ''; });
        passo.querySelectorAll('.rp-invalido').forEach(function (c) { c.classList.remove('rp-invalido'); });
        var primo = null;
        Object.keys(errori).forEach(function (nome) {
            var box = passo.querySelector('[data-errore-per="' + nome + '"]');
            if (box) { box.textContent = errori[nome]; }
            if (nome === 'social_copertina') { apriAltraImmagine(); } // il campo sta nel riquadro chiuso: si apre prima di portarci il cursore
            var c = campoDi(nome);
            if (c && c.classList) { c.classList.add('rp-invalido'); }
            if (primo === null && c) { primo = c; }
        });
        if (passo.querySelector('#rp-anteprima')) { anteprima(); }
        return primo;
    }
    function controllaPasso(i) {
        var errori = {};
        var n = numeroPasso(i);
        if (controlli[n]) { controlli[n](errori); }
        controlliExtra(passi[i], errori);
        var primo = mostraErrori(passi[i], errori);
        return { ok: Object.keys(errori).length === 0, primo: primo };
    }
    function focalizza(c) {
        if (!c) { return; }
        try { c.scrollIntoView({ block: 'center' }); if (c.focus) { c.focus(); } } catch (x) { /* nessun problema: resta l'errore scritto */ }
    }

    // ── Riepilogo dell'ultimo passo (tutto con textContent; il contenuto solo con grassetto, corsivo, a capo) ──
    function dataIt(d) { var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(d); return m ? m[3] + '/' + m[2] + '/' + m[1] : d; }
    function aggiungiHtmlSicuro(dest, html) {
        var doc = new DOMParser().parseFromString('<body>' + html + '</body>', 'text/html');
        var consentiti = { STRONG: 'strong', B: 'strong', EM: 'em', I: 'em', U: 'u', BR: 'br', P: 'p' };
        (function visita(nodo, genitore) {
            Array.prototype.forEach.call(nodo.childNodes, function (n) {
                if (n.nodeType === 3) { genitore.appendChild(document.createTextNode(n.textContent)); return; }
                if (n.nodeType !== 1) { return; }
                var tag = consentiti[n.tagName];
                if (tag) { var x = document.createElement(tag); genitore.appendChild(x); if (tag !== 'br') { visita(n, x); } } else { visita(n, genitore); }
            });
        })(doc.body, dest);
    }
    function nomiFile(lista) {
        return Array.prototype.map.call(lista, function (f) { return f.name; }).join('\n');
    }
    // Le pagine scelte (nomi delle caselle e, se c'è, l'altra pagina) o l'indirizzo libero
    function pagineScelte() {
        if (!el('rp-pagine')) { return valore('url_docente'); }
        var nomi = Array.prototype.map.call(form.querySelectorAll('.rp-pagina:checked'), function (c) { return form.querySelector('label[for="' + c.id + '"]').textContent.trim(); });
        if (valore('altra_pagina') !== '') { nomi.push(valore('altra_pagina')); }
        return nomi.join('\n');
    }
    // Le righe del riepilogo sui social: testo e copertina, sempre
    function righeSocial() {
        if (!form.elements.social_testo) { return []; }
        // il file messo nel campo dal portale (dalla locandina PDF) non si presenta come scelto dal docente: resta «La prepara il portale dalla locandina»
        var cop = proprio() ? nomiFile(copertinaCampo.files) : '';
        return [['social_testo', valore('social_testo'), 'Testo per i social'],
            ['social_copertina', { copertina: cop === '' ? 'La prepara il portale dalla locandina' : cop }, 'Copertina per i social']];
    }
    function riepilogo() {
        var box = el('rp-riepilogo');
        box.textContent = '';
        var modalita = form.querySelector('input[name="modalita"]:checked');
        var etichettaModalita = modalita ? form.querySelector('label[for="' + modalita.id + '"]').textContent.trim() : '';
        var destinatari = Array.prototype.map.call(form.querySelectorAll('.rp-destinatario:checked'), function (c) { return form.querySelector('label[for="' + c.id + '"]').textContent.trim(); }).join(', ');
        // per ogni passo le righe (chiave del campo, valore): i campi nascosti non ci sono; l'etichetta è quella scelta
        var righeDi = {
            2: [['richiedente', function () { return el('richiedente') ? el('richiedente').value : ''; }, 'Richiedente'], ['data_evento', function () { return dataIt(valore('data_evento')); }, 'Data dell\'evento'],
                ['modalita', function () { return etichettaModalita; }, 'Modalità di svolgimento'], ['url_docente', pagineScelte, 'URL'],
                ['altri_link_docente', function () { return valore('altri_link_docente').split(/\s+/).filter(Boolean).join('\n'); }, 'URL/Link ad altre pagine']],
            3: [['titolo', function () { return valore('titolo'); }, 'Titolo'], ['sottotitolo', function () { return valore('sottotitolo'); }, 'Sottotitolo'],
                ['contenuto', function () { return { html: htmlDi('contenuto') }; }, 'Contenuto']],
            4: [['destinatari', function () { return destinatari; }, 'Evento rivolto a']],
            5: [['locandina', function () { return el('locandina') ? nomiFile(el('locandina').files) : ''; }, 'Locandina']].concat(righeSocial(), [['allegati', function () { return el('allegati') ? nomiFile(el('allegati').files) : ''; }, 'Altri allegati'], ['immagini', function () { return el('immagini') ? nomiFile(el('immagini').files) : ''; }, 'Ulteriori immagini']]),
            6: [['tag', function () { return valore('tag'); }, 'Tag'], ['data_inizio_pubblicazione', function () { return dataIt(valore('data_inizio_pubblicazione')); }, 'Data inizio pubblicazione'],
                ['note', function () { return valore('note'); }, 'Note']]
        };
        // le righe dei campi nuovi di un passo (nell'ordine della pagina): [etichetta, valore]
        function righeExtra(n) {
            var righe = [];
            var passo = form.querySelector('.rp-passo[data-passo="' + n + '"]');
            if (!passo) { return righe; }
            passo.querySelectorAll('[data-extra]').forEach(function (box) {
                var k = box.dataset.extra;
                if (!vis(k)) { return; }
                var v = valoriExtra(box).join(', ');
                if (box.dataset.tipo === 'date') { v = dataIt(v); }
                righe.push([etichetta(k, k), v]);
            });
            return righe;
        }
        var sezioni = [{ passo: 1, titolo: 'Note operative', righe: [['Note operative', form.elements.ho_letto.checked ? 'Lette' : '']].concat(righeExtra(1)) }];
        [2, 3, 4, 5, 6].forEach(function (n) {
            // il passo è nella pagina solo se ha campi visibili
            if (!form.querySelector('.rp-passo[data-passo="' + n + '"]')) { return; }
            var righe = [];
            righeDi[n].forEach(function (r) {
                if (!vis(r[0])) { return; }
                var nome = r[0] === 'url_docente' && el('rp-pagine') ? el('rp-pagine').dataset.etichetta : etichetta(r[0], r[2]);
                righe.push([nome, typeof r[1] === 'function' ? r[1]() : r[1]]);
            });
            righeExtra(n).forEach(function (r) { righe.push(r); });
            if (righe.length) { sezioni.push({ passo: n, titolo: passi[indicePasso(n)].dataset.titolo, righe: righe }); }
        });
        sezioni.forEach(function (s) {
            var sez = document.createElement('div'); sez.className = 'rp-riep-sezione';
            var testa = document.createElement('div'); testa.className = 'd-flex justify-content-between align-items-center mb-1';
            var h = document.createElement('strong'); h.textContent = (indicePasso(s.passo) + 1) + '. ' + s.titolo; testa.appendChild(h);
            var b = document.createElement('button'); b.type = 'button'; b.className = 'btn btn-sm btn-outline-primary fw-bold'; b.textContent = 'Modifica';
            b.setAttribute('aria-label', 'Modifica: ' + s.titolo);
            b.addEventListener('click', function () { vai(indicePasso(s.passo)); });
            testa.appendChild(b); sez.appendChild(testa);
            var dl = document.createElement('dl'); dl.className = 'mb-0';
            s.righe.forEach(function (r) {
                var dt = document.createElement('dt'); dt.textContent = r[0]; dl.appendChild(dt);
                var dd = document.createElement('dd');
                var v = typeof r[1] === 'function' ? r[1]() : r[1];
                if (v && v.html !== undefined) {
                    if (v.html.replace(/<[^>]*>/g, '').trim() === '') { dd.textContent = '—'; } else { aggiungiHtmlSicuro(dd, v.html); }
                } else if (v && v.copertina !== undefined) {
                    v.copertina.split('\n').forEach(function (riga) { dd.appendChild(document.createTextNode(riga)); });
                    dd.appendChild(document.createElement('br'));
                    anteprimaNelRiepilogo(dd);
                } else if (v === '' || v === undefined) {
                    dd.textContent = '—';
                } else {
                    String(v).split('\n').forEach(function (riga, k) { if (k > 0) { dd.appendChild(document.createElement('br')); } dd.appendChild(document.createTextNode(riga)); });
                }
                dl.appendChild(dd);
            });
            sez.appendChild(dl); box.appendChild(sez);
        });
    }

    // ── Passi ──
    function vai(i, senzaScorrere) {
        corrente = Math.max(0, Math.min(TOTALE - 1, i));
        passi.forEach(function (p, k) { p.hidden = k !== corrente; });
        el('rp-avanz-testo').textContent = 'Passo ' + (corrente + 1) + ' di ' + TOTALE;
        el('rp-avanz-titolo').textContent = passi[corrente].dataset.titolo;
        el('rp-barra').style.width = Math.round(((corrente + 1) / TOTALE) * 100) + '%';
        el('rp-avanzamento').querySelector('[role="progressbar"]').setAttribute('aria-valuenow', String(corrente + 1));
        el('rp-indietro').hidden = corrente === 0;
        el('rp-avanti').hidden = corrente === TOTALE - 1;
        if (numeroPasso(corrente) === 3) { avviaEditor(); }
        if (corrente === TOTALE - 1) { riepilogo(); }
        if (!senzaScorrere) { form.scrollIntoView({ block: 'start' }); }
    }

    function cittadinanza() { if (el('rp-pe') && el('per_cittadinanza')) { el('rp-pe').hidden = !el('per_cittadinanza').checked; } }

    // ── Avvio: da qui i passi diventano uno alla volta ──
    form.noValidate = true; // i controlli li fa questo file, con le frasi del portale
    el('rp-avanzamento').hidden = false;
    el('rp-nav').hidden = false;
    form.classList.add('rp-con-passi');

    el('rp-avanti').addEventListener('click', function () {
        // PDF ancora in preparazione: si aspetta e si rifà il clic (senza dare l'errore del PDF)
        if (dopoIlPdf(el('rp-avanti'), function () { el('rp-avanti').click(); })) { return; }
        var r = controllaPasso(corrente);
        if (!r.ok) { focalizza(r.primo); return; }
        vai(corrente + 1);
    });
    el('rp-indietro').addEventListener('click', function () { azioneInAttesa++; vai(corrente - 1); });
    // Invio dentro un campo di testo = Avanti (non deve inviare la richiesta a metà strada)
    form.addEventListener('keydown', function (ev) {
        if (ev.key === 'Enter' && ev.target.tagName === 'INPUT' && ev.target.type !== 'submit' && ev.target.type !== 'button') {
            ev.preventDefault();
            if (corrente < TOTALE - 1) { el('rp-avanti').click(); }
        }
    });
    form.addEventListener('submit', function (ev) {
        // PDF ancora in preparazione: l'invio parte da solo appena è pronto
        if (pdfInPreparazione()) { ev.preventDefault(); dopoIlPdf(el('rp-invia'), function () { el('rp-invia').click(); }); return; }
        Object.keys(editor).forEach(function (k) { editor[k].save(); });
        for (var i = 0; i < TOTALE; i++) { // anche l'ultimo passo: può avere campi nuovi da compilare
            var r = controllaPasso(i);
            if (!r.ok) { ev.preventDefault(); vai(i, true); focalizza(r.primo); return; }
        }
        // un solo invio: il pulsante si spegne dopo che il browser ha raccolto i dati
        var invia = el('rp-invia');
        window.setTimeout(function () { invia.disabled = true; invia.textContent = 'Invio in corso…'; }, 0);
    });
    if (form.elements.sottotitolo) { form.elements.sottotitolo.addEventListener('input', aggiornaContatori); }
    Object.keys(FORMATTATI).forEach(function (k) { if (form.elements[k]) { form.elements[k].addEventListener('input', aggiornaContatori); } });
    form.querySelectorAll('.rp-destinatario').forEach(function (c) { c.addEventListener('change', cittadinanza); });
    cittadinanza();
    if (form.elements.social_testo) { form.elements.social_testo.addEventListener('input', aggiornaContatori); }
    if (el('locandina')) { el('locandina').addEventListener('change', function () { nuovaLocandina(); nuovaSceltaCopertina(); }); }
    if (copertinaCampo) { copertinaCampo.addEventListener('change', function () { nuovaCopertinaScelta(); nuovaSceltaCopertina(); }); }
    if (el('rp-copertina-togli')) {
        el('rp-copertina-togli').addEventListener('click', function () {
            copertinaCampo.value = ''; // vuoto il campo (non lancia «change»): si torna alla locandina
            nuovaCopertinaScelta();
            nuovaSceltaCopertina();
        });
    }
    // il riquadro «Vuoi usare un'altra immagine?» si apre solo con un errore sulla copertina (anche quello del server): senza JavaScript la pagina lo lascia aperto
    if (el('rp-altra-immagine')) {
        var rossoCop = form.querySelector('[data-errore-per="social_copertina"]');
        el('rp-altra-immagine').open = !!(rossoCop && rossoCop.textContent !== '');
    }
    // Firefox, dopo un ricarica, rimette nel campo anche il file fatto dal portale: non l'ha scelto il docente, e se resta lì passerebbe per una sua immagine
    // e vincerebbe su una locandina nuova. Si svuota prima di ripartire dalla locandina.
    if (copertinaCampo && copertinaCampo.files.length === 1 && copertinaCampo.files[0].name === 'copertina-dalla-locandina.jpg') { svuotaCampo(); }
    nuovaLocandina(); // un browser che rimette i file scelti dopo un ricarica: si prepara la copertina anche per quelli
    if (el('rp-dal-contenuto') && (form.elements.sottotitolo || form.elements.contenuto)) {
        el('rp-dal-contenuto').hidden = false;
        el('rp-dal-contenuto').addEventListener('click', partiDalContenuto);
    }
    anteprima();
    aggiornaContatori();

    var iniziale = indicePasso(parseInt(cfg.passoIniziale, 10) || 1);
    vai(iniziale, true);
    // dopo un errore del server: gli errori accanto ai campi sono già scritti; si porta il browser sul primo campo sbagliato
    if (el('rp-errori-server')) {
        var primoErrore = passi[iniziale].querySelector('.rp-errore:not(:empty)');
        if (primoErrore) { primoErrore.scrollIntoView({ block: 'center' }); } else { form.scrollIntoView({ block: 'start' }); }
    }
})();
