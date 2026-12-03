/* firma-qui.js - La schermata «Firma qui» di firme.php (inc/firma_qui_vista.php): apre nel riquadro il modulo di Cineca con il loro SDK
 * JavaScript e, a firma fatta, avvisa il portale.
 *
 * Nel riquadro si scrive il PIN della firma (piano_firma_usign.md, «Revisione Opus di U8a»). Per questo qui non si ascoltano i messaggi del
 * riquadro, non si scrive niente in console e al server non si manda niente di quello che arriva da lì: solo il numero della richiesta.
 *
 * Va caricato PRIMA di <server U-Sign>/sdk/api-client-lib.js.
 */
(function () {
    'use strict';

    // L'SDK, mentre si carica, chiama $("#otpForm").hide()/show() e window.initAsync(): senza jQuery bastano due segnaposto
    if (!window.$) { window.$ = function () { return { hide: function () {}, show: function () {} }; }; }
    if (!window.initAsync) { window.initAsync = function () {}; }

    var PARTI = ['firma-qui-attiva', 'firma-qui-esito', 'firma-qui-errore', 'firma-qui-assente'];

    function mostra(quale) {
        PARTI.forEach(function (id) {
            var e = document.getElementById(id);
            if (e) { e.hidden = id !== quale; }
        });
    }

    function parti() {
        var blocco = document.getElementById('firma-qui-dati');
        if (!blocco) { return; }
        var dati;
        try { dati = JSON.parse(blocco.textContent); } catch (e) { mostra('firma-qui-assente'); return; }

        // L'SDK ha dentro il suo indirizzo (non si chiama SDK.init): se non è il nostro server U-Sign non si usa
        var sdk = window.SDK;
        if (!sdk || !sdk.config || sdk.config.BASE_URL !== dati.base) { mostra('firma-qui-assente'); return; }

        var firmata = false;
        function riuscita() {
            if (firmata) { return; }
            firmata = true;
            mostra('firma-qui-esito');
            document.getElementById('firma-qui-fatto').submit();
        }
        // Quello che l'SDK passa non si guarda e non si mostra
        function nonRiuscita() {
            if (!firmata) { mostra('firma-qui-errore'); }
        }

        try {
            sdk.requestAndProcessOTP({ token: dati.token }, { iframe: true, iframeParent: 'firma-qui-riquadro', language: 'IT' }, riuscita, nonRiuscita);
        } catch (e) {
            mostra('firma-qui-assente');
        }
    }

    if (document.readyState === 'complete') { parti(); } else { window.addEventListener('load', parti); }
})();
