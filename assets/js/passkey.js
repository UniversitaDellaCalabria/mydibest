/* passkey.js - «Resta collegato su questo telefono»: parla con la passkey del telefono (navigator.credentials) e con il portale. Due usi, riconosciuti
   dai contrassegni nella pagina:
   - [data-resta-collegato data-url data-csrf]: la striscia in area personale e il riquadro del profilo (collega_telefono.php). Si vede
     nell'app (AssistenzaPush.dallApp, assets/js/assistenza-push.js) e nel browser di un telefono o tablet col blocco schermo, mai sui computer.
     «No grazie» ([data-no]) la nasconde 30 giorni.
   - [data-conferma-identita data-url data-csrf]: la pagina «Conferma che sei tu» (conferma_identita.php).
   Il server manda i byte in base64url e li rivuole così. */
(function () {
    'use strict';

    var SERVE_BLOCCO = 'Per restare collegato serve il blocco schermo del telefono (impronta, volto, PIN o sequenza).';
    var CHIAVE_NO = 'resta_collegato_no', GIORNI_NO = 30;

    function inByte(testo) {
        var b = (testo + '==='.slice((testo.length + 3) % 4)).replace(/-/g, '+').replace(/_/g, '/');
        var raw = atob(b), out = new Uint8Array(raw.length);
        for (var i = 0; i < raw.length; i++) out[i] = raw.charCodeAt(i);
        return out;
    }

    function inTesto(buffer) {
        var b = new Uint8Array(buffer), s = '';
        for (var i = 0; i < b.length; i++) s += String.fromCharCode(b[i]);
        return btoa(s).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
    }

    function credenziali(elenco) {
        return (elenco || []).map(function (c) { return { type: c.type, id: inByte(c.id) }; });
    }

    /** create(): nuova passkey nel telefono. */
    function crea(o) {
        o.challenge = inByte(o.challenge);
        o.user.id = inByte(o.user.id);
        o.excludeCredentials = credenziali(o.excludeCredentials);
        return navigator.credentials.create({ publicKey: o }).then(function (c) {
            return { clientDataJSON: inTesto(c.response.clientDataJSON), attestationObject: inTesto(c.response.attestationObject) };
        });
    }

    /** get(): la firma con la passkey che il telefono ha già. */
    function firma(o) {
        o.challenge = inByte(o.challenge);
        o.allowCredentials = credenziali(o.allowCredentials);
        return navigator.credentials.get({ publicKey: o }).then(function (c) {
            return {
                id: inTesto(c.rawId), clientDataJSON: inTesto(c.response.clientDataJSON),
                authenticatorData: inTesto(c.response.authenticatorData), signature: inTesto(c.response.signature)
            };
        });
    }

    function chiamante(url, csrf) {
        return function (dati) {
            var corpo = new URLSearchParams(Object.assign({ csrf_token: csrf }, dati));
            return fetch(url, { method: 'POST', body: corpo, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
                .then(function (r) { return r.json(); })
                .catch(function () { throw new Error('Il portale non ha risposto: ricarica la pagina e riprova.'); })
                .then(function (j) {
                    if (!j.ok) throw new Error(j.errore || 'Non è stato possibile.');
                    return j;
                });
        };
    }

    function modello() {
        var u = navigator.userAgentData;
        if (!u || !u.getHighEntropyValues) return Promise.resolve('');
        return u.getHighEntropyValues(['model']).then(function (x) { return x.model || ''; }).catch(function () { return ''; });
    }

    /** Un errore del telefono (annullato, nessun blocco schermo…) diventa la frase per la persona; quelli del portale restano come sono. */
    function errore(e, frase) {
        return e && e.name && e.name !== 'Error' ? new Error(frase) : e;
    }

    function attiva(chiama) {
        var nome = '';
        return modello().then(function (m) { nome = m; return chiama({ azione: 'prepara' }); }).then(function (j) {
            return crea(j.opzioni).then(function (risposta) {
                return chiama({ azione: 'attiva', risposta: JSON.stringify(risposta), modello: nome });
            }, function (e) {
                if (!e || e.name !== 'InvalidStateError') throw e;
                // il telefono ha già la passkey di questo account (per esempio dopo «Esci»): si usa quella
                return chiama({ azione: 'prepara_riuso' }).then(function (k) { return firma(k.opzioni); }).then(function (risposta) {
                    return chiama({ azione: 'riusa', risposta: JSON.stringify(risposta), modello: nome });
                });
            });
        }).catch(function (e) { throw errore(e, SERVE_BLOCCO); });
    }

    function diceNo() {
        try { return Date.now() - Number(localStorage.getItem(CHIAVE_NO) || 0) < GIORNI_NO * 86400000; } catch (e) { return false; }
    }

    /** Telefono o tablet? Mai un computer, nemmeno con lo schermo a tocco. L'iPad si presenta come un Mac, ma i Mac non hanno lo schermo a tocco. */
    function eUnTelefono() {
        var u = navigator.userAgent;
        return /Android|iPhone|iPad|iPod/.test(u) || /Macintosh/.test(u) && navigator.maxTouchPoints > 1;
    }

    function avviaRiquadro(box) {
        var P = window.AssistenzaPush, K = window.PublicKeyCredential;
        if (!P || !K) return;
        if (P.dallApp()) { accendiRiquadro(box); return; }
        if (!eUnTelefono() || !K.isUserVerifyingPlatformAuthenticatorAvailable) return;
        K.isUserVerifyingPlatformAuthenticatorAvailable().then(function (si) { if (si) accendiRiquadro(box); }).catch(function () {});
    }

    function accendiRiquadro(box) {
        var striscia = box.hasAttribute('data-striscia');
        if (striscia && diceNo()) return;

        var si = box.querySelector('[data-attiva]'), no = box.querySelector('[data-no]'), stato = box.querySelector('[data-stato]');
        var chiama = chiamante(box.dataset.url, box.dataset.csrf);
        box.classList.remove('d-none');
        var scheda = box.closest('[data-telefoni]');
        if (scheda) scheda.classList.remove('d-none');

        if (no) no.addEventListener('click', function () {
            try { localStorage.setItem(CHIAVE_NO, String(Date.now())); } catch (e) {}
            box.classList.add('d-none');
        });
        si.addEventListener('click', function () {
            si.disabled = true;
            stato.textContent = 'Conferma sul telefono…';
            attiva(chiama).then(function () {
                stato.textContent = 'Fatto: questo telefono resta collegato per 12 mesi.';
                si.classList.add('d-none');
                if (no) no.classList.add('d-none');
                if (box.hasAttribute('data-ricarica')) location.reload();
            }).catch(function (e) {
                stato.textContent = e.message || SERVE_BLOCCO;
                si.disabled = false;
            });
        });
    }

    function avviaConferma(box) {
        var bottone = box.querySelector('[data-conferma-ora]'), stato = box.querySelector('[data-stato]');
        var torna = box.querySelector('[data-torna]').value;
        var chiama = chiamante(box.dataset.url, box.dataset.csrf);
        var ANNULLATA = 'Conferma non riuscita. Premi «Conferma» per riprovare, oppure entra con le credenziali di Ateneo.';
        // iPhone può rifiutare la richiesta partita senza un tocco: non è un guasto, basta premere il pulsante
        var DA_PREMERE = 'Premi «Conferma» per rientrare, oppure entra con le credenziali di Ateneo.';

        function conferma(frase) {
            if (!window.PublicKeyCredential) {
                stato.textContent = 'Questo browser non conosce le passkey: entra con le credenziali di Ateneo.';
                bottone.hidden = true;
                return;
            }
            bottone.disabled = true;
            stato.textContent = 'Conferma sul telefono…';
            chiama({ azione: 'opzioni' })
                .then(function (j) { return firma(j.opzioni); })
                .then(function (risposta) { return chiama({ azione: 'verifica', risposta: JSON.stringify(risposta), torna: torna }); })
                .then(function (j) { stato.textContent = 'Fatto.'; location.replace(j.vai); })
                .catch(function (e) {
                    stato.textContent = errore(e, frase).message;
                    bottone.disabled = false;
                });
        }

        bottone.addEventListener('click', function () { conferma(ANNULLATA); });
        conferma(DA_PREMERE); // si chiede subito, come le app della banca; se la si chiude resta il pulsante
    }

    Array.prototype.forEach.call(document.querySelectorAll('[data-resta-collegato]'), avviaRiquadro);
    var pagina = document.querySelector('[data-conferma-identita]');
    if (pagina) avviaConferma(pagina);
})();
