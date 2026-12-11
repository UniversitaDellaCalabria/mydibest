/*
 * approva-pubblicazioni.js - la pagina di chi approva le richieste di pubblicazione (approva_pubblicazioni.php?id=N), solo il modulo di correzione di chi controlla.
 * Aiuta soltanto: il server controlla tutto di nuovo (CorrezionePubblicazione) e la pagina funziona anche senza JavaScript.
 *
 * - il contenuto ha lo stesso editor semplice del modulo di chi invia (TinyMCE del portale: grassetto e corsivo);
 * - i contatori di sottotitolo, contenuto e testo per i social contano come RegolePubblicazione::lunghezzaTesto (testo senza formattazione, entità come un carattere,
 *   a capo come spazio, spazi ai lati esclusi) e diventano rossi oltre il limite;
 * - appena si scrive qualcosa compare «Hai delle correzioni non salvate» e l'avviso di «Respingi» diventa evidente: respingendo le correzioni non si salvano.
 * La configurazione (indirizzi di TinyMCE, limiti) arriva dagli attributi data-* del modulo #cr-modulo.
 */
(function () {
    'use strict';
    var form = document.getElementById('cr-modulo');
    if (!form) { return; }
    var cfg = {
        base: form.getAttribute('data-tinymce-base') || '', it: form.getAttribute('data-tinymce-it') || '',
        contenuto: parseInt(form.getAttribute('data-max-contenuto'), 10) || 0,
        sottotitolo: parseInt(form.getAttribute('data-max-sottotitolo'), 10) || 0,
        social_testo: parseInt(form.getAttribute('data-max-social-testo'), 10) || 0
    };
    var editor = null;

    // ── Conteggio dei caratteri: lo stesso del server (RegolePubblicazione::lunghezzaTesto) e del modulo di chi invia ──
    var SPAZI_AI_LATI = /^[ \t\n\r\0\x0B ]+|[ \t\n\r\0\x0B ]+$/g;
    function decodifica(s) {
        var t = document.createElement('textarea');
        t.innerHTML = s.replace(/&(?!#\d+;|#x[0-9a-f]+;|[a-z][a-z0-9]*;)/gi, '&amp;');
        return t.value;
    }
    function togliTag(s) { return s.replace(/<!--[\s\S]*?-->|<\?[\s\S]*?\?>|<\/?[a-zA-Z][^>]*>?/g, ''); }
    function lunghezzaTesto(html) {
        html = html.replace(/<br\s*\/?>|<\/p>\s*<p[^>]*>/gi, ' ');
        return Array.from(decodifica(togliTag(html)).replace(SPAZI_AI_LATI, '')).length;
    }
    function lunghezzaSottotitolo(s) { return lunghezzaTesto(togliTag(s).replace(/\s+/g, ' ').trim()); }
    function lunghezzaSocial(s) { return Array.from(s.replace(/\r\n/g, '\n').replace(SPAZI_AI_LATI, '')).length; }

    function aggiornaUno(chiave, n) {
        var box = document.getElementById('cr-conta-' + chiave);
        if (!box) { return; }
        var max = parseInt(box.getAttribute('data-max'), 10) || cfg[chiave] || 0;
        box.querySelector('.cr-n').textContent = String(n);
        box.classList.toggle('rp-oltre', max > 0 && n > max);
    }
    function aggiornaContatori() {
        var e = form.elements;
        if (e.sottotitolo) { aggiornaUno('sottotitolo', lunghezzaSottotitolo(e.sottotitolo.value)); }
        if (e.contenuto) { aggiornaUno('contenuto', lunghezzaTesto(editor ? editor.getContent() : e.contenuto.value)); }
        if (e.social_testo) { aggiornaUno('social_testo', lunghezzaSocial(e.social_testo.value)); }
    }

    // ── Correzioni non salvate ──
    var sporco = false;
    function segnaSporco() {
        if (sporco) { return; }
        sporco = true;
        var nota = document.getElementById('cr-sporco');
        if (nota) { nota.hidden = false; }
        document.body.classList.add('cr-ha-modifiche');
    }

    // ── Editor semplice del contenuto: gli stessi limiti del modulo di chi invia ──
    function avviaEditor() {
        if (typeof window.tinymce === 'undefined' || !form.elements.contenuto) { return; }
        window.tinymce.init({
            target: form.elements.contenuto, license_key: 'gpl', language: 'it', language_url: cfg.it, base_url: cfg.base, suffix: '.min',
            menubar: false, statusbar: false, height: 320, branding: false, promotion: false, plugins: '',
            toolbar: 'undo redo | bold italic | removeformat', valid_elements: 'strong/b,em/i,br,p',
            setup: function (ed) {
                ed.on('init', function () { editor = ed; aggiornaContatori(); });
                ed.on('input change keyup SetContent', function (ev) { aggiornaContatori(); if (ev.type !== 'SetContent' && ed.isDirty()) { segnaSporco(); } });
            }
        }).catch(function () { editor = null; });
    }

    form.addEventListener('input', function (ev) { aggiornaContatori(); if (ev.target && ev.target.id !== 'cr-contenuto') { segnaSporco(); } });
    form.addEventListener('change', function (ev) { if (ev.target && ev.target.id !== 'cr-contenuto') { segnaSporco(); } });
    aggiornaContatori();
    avviaEditor();
    // il salvataggio non è riuscito: si porta la persona al primo campo da sistemare
    var errore = form.querySelector('.cr-con-errore');
    if (errore && errore.scrollIntoView) { errore.scrollIntoView({ block: 'center' }); }
})();
