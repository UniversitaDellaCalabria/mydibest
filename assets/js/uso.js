// Statistiche d'uso (App\Sistema\ContaUso): dice al server che si è aperta una pagina, premuto un pulsante con data-uso o iniziato un modulo con
// data-uso-modulo. Manda solo il tipo e la chiave, mai il contenuto dei campi; niente cookie propri e niente memoria del browser. Si carica solo quando
// il conteggio è acceso (pagina Sistema).
(function () {
    var script = document.currentScript;
    if (!script || !navigator.sendBeacon) return;
    var indirizzo = script.getAttribute('data-indirizzo');

    function conta(tipo, chiave) {
        if (chiave) navigator.sendBeacon(indirizzo, new URLSearchParams({ tipo: tipo, chiave: chiave }));
    }

    conta('pagina', script.getAttribute('data-pagina'));
    document.addEventListener('click', function (e) {
        var el = e.target.closest ? e.target.closest('[data-uso]') : null;
        if (el) conta('pulsante', el.getAttribute('data-uso'));
    }, true);

    // Modulo iniziato: la prima modifica di un campo fatta dalla persona (non quelle degli script), o l'invio se non c'è stata. Una volta per chiave.
    var iniziati = {};
    function iniziato(e) {
        if (!e.isTrusted || !e.target) return;
        var f = e.target.form || (e.target.closest ? e.target.closest('form') : null);
        var chiave = f ? f.getAttribute('data-uso-modulo') : null;
        if (!chiave || iniziati[chiave]) return;
        iniziati[chiave] = true;
        conta('modulo', chiave);
    }
    ['input', 'change', 'submit'].forEach(function (tipo) { document.addEventListener(tipo, iniziato, true); });
})();
