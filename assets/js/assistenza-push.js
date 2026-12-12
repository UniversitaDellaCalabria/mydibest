/* assistenza-push.js - Iscrive questo browser alle notifiche a finestrella dell'assistenza (Web Push).
   Espone window.AssistenzaPush: dallApp(), supportato(), stato(), iscrivi(chiavePubblica), disiscrivi(togliDalServer) e persona(url, csrf), gli avvisi
   personali di chi è collegato. L'iscrizione la decide sempre la pagina.
   Con data-url e data-csrf sul tag (inc/push_dispositivo.php: chi è collegato) fa anche seguire il recapito alla persona: all'accesso toglie dal
   dispositivo gli avvisi di chi c'era prima. All'uscita non si toglie niente: sul proprio telefono si continua a ricevere gli avvisi. */
(function () {
    'use strict';

    function b64uInByte(testo) {
        var b = (testo + '==='.slice((testo.length + 3) % 4)).replace(/-/g, '+').replace(/_/g, '/');
        var raw = atob(b), out = new Uint8Array(raw.length);
        for (var i = 0; i < raw.length; i++) out[i] = raw.charCodeAt(i);
        return out;
    }

    // Il service worker sta alla radice del portale (…/sw.js): da una pagina in una cartella (admin/) si risale
    function percorsoSw() { return new URL(document.currentScript ? document.currentScript.src : location.href).pathname.replace(/assets\/js\/[^/]*$/, '') + 'sw.js'; }
    var SW = percorsoSw(), SCOPE = SW.replace(/sw\.js$/, '');

    function registrazione() {
        return navigator.serviceWorker.getRegistration(SCOPE).then(function (r) {
            return r || navigator.serviceWorker.register(SW, { scope: SCOPE });
        }).then(function () { return navigator.serviceWorker.ready; });
    }

    window.AssistenzaPush = {
        /**
         * La scheda è l'app Android? Lo dice l'indirizzo di avvio (?app=android) o, per i link e i QR aperti nell'app, la provenienza
         * (android-app://…). Si vede solo sulla prima pagina, quindi la scheda se lo ricorda. È l'unico posto che lo decide.
         */
        dallApp: function () {
            var si = /[?&]app=android(&|$)/.test(location.search) || (document.referrer || '').indexOf('android-app://it.unical.dibest.mydibest') === 0;
            try {
                if (si) sessionStorage.setItem('app_android', '1');
                else si = sessionStorage.getItem('app_android') === '1';
            } catch (e) {}
            return si;
        },

        /** Il browser sa fare notifiche push? (non su vecchi browser, né su iPhone senza l'app installata) */
        supportato: function () { return 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window; },

        /** @returns Promise<{permesso: string, sottoscrizione: PushSubscription|null}> */
        stato: function () {
            if (!this.supportato()) return Promise.resolve({ permesso: 'non_supportato', sottoscrizione: null });
            return registrazione().then(function (reg) { return reg.pushManager.getSubscription(); }).then(function (s) {
                return { permesso: Notification.permission, sottoscrizione: s };
            }).catch(function () { return { permesso: Notification.permission, sottoscrizione: null }; });
        },

        /** Chiede il permesso (se serve) e si iscrive. @returns Promise<PushSubscription> */
        iscrivi: function (chiavePubblica) {
            if (!this.supportato()) return Promise.reject(new Error('Questo browser non supporta le notifiche.'));
            var inizio = Date.now();
            return Notification.requestPermission().then(function (p) {
                if (p === 'granted') return registrazione();
                if (p === 'denied') throw new Error('Le notifiche sono bloccate per questo sito: clicca sul lucchetto accanto all\'indirizzo, metti «Notifiche: Consenti» e ricarica la pagina.');
                // 'default': la richiesta è stata chiusa, oppure il browser non l'ha nemmeno mostrata (risposta immediata):
                // succede dopo averla chiusa più volte (blocco automatico) o con le «richieste discrete» (campanella barrata nella barra dell'indirizzo)
                throw new Error(Date.now() - inizio < 500
                    ? 'Il browser non ha mostrato la richiesta (l\'ha bloccata da solo). Clicca sulla campanella barrata o sul lucchetto accanto all\'indirizzo, metti «Notifiche: Consenti» e ricarica la pagina.'
                    : 'Richiesta chiusa senza consentire. Riprova e scegli «Consenti»; se non compare, clicca sul lucchetto accanto all\'indirizzo e metti «Notifiche: Consenti».');
            }).then(function (reg) {
                return reg.pushManager.getSubscription().then(function (s) {
                    return s || reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: b64uInByte(chiavePubblica) });
                });
            });
        },

        /**
         * Toglie gli avvisi di un ruolo da questo browser. Prima il server (togliDalServer(indirizzo) → Promise della risposta {ok, altri}),
         * poi il browser, ma solo se non restano altri ruoli: l'iscrizione del browser è una sola e toglierla spegnerebbe anche quelli.
         */
        disiscrivi: function (togliDalServer) {
            return this.stato().then(function (st) {
                var s = st.sottoscrizione;
                if (!s) return;
                return togliDalServer(s.endpoint).then(function (j) {
                    if (!j || !j.ok) throw new Error((j && j.errore) || 'Non è stato possibile.');
                    if (!j.altri) return s.unsubscribe();
                });
            });
        }
    };
    window.AssistenzaPush.dallApp(); // su ogni pagina che carica il file: la provenienza dall'app va presa subito

    /**
     * Gli avvisi «persona» di questo browser (push_persona_ajax.php): li usano il profilo, l'invito in area personale e la pagina degli interventi SOS.
     * stato() va chiamato per primo (porta la chiave): attiva() deve partire subito da un tocco, altrimenti il browser non chiede il permesso.
     */
    window.AssistenzaPush.persona = function (url, csrf) {
        var P = window.AssistenzaPush, chiave = '';
        function json(r) { return r.json(); }
        function chiama(dati) {
            var corpo = new URLSearchParams(Object.assign({ csrf_token: csrf }, dati));
            return fetch(url, { method: 'POST', body: corpo, credentials: 'same-origin' }).then(json).then(function (j) {
                if (!j.ok) throw new Error(j.errore || 'Non è stato possibile.');
                return j;
            });
        }
        return {
            chiama: chiama,
            /** @returns Promise<{iscritto: boolean, permesso: string}> */
            stato: function () {
                return P.stato().then(function (s) {
                    var e = s.sottoscrizione ? s.sottoscrizione.endpoint : '';
                    return fetch(url + '?endpoint=' + encodeURIComponent(e), { credentials: 'same-origin' }).then(json).then(function (j) {
                        chiave = j.chiave || '';
                        return { iscritto: !!j.iscritto, permesso: s.permesso };
                    });
                });
            },
            attiva: function () {
                return P.iscrivi(chiave).then(function (s) { return chiama({ azione: 'iscrivi', sottoscrizione: JSON.stringify(s.toJSON()) }); });
            },
            disattiva: function () {
                return P.disiscrivi(function (e) { return chiama({ azione: 'disiscrivi', endpoint: e }); });
            }
        };
    };

    // Il recapito segue la persona (solo dal tag che porta data-url: le pagine che includono il file per iscriversi non fanno niente qui)
    var io = document.currentScript;
    if (!io || !io.dataset.url || !window.AssistenzaPush.supportato()) return;
    var URL_PERSONA = io.dataset.url, CSRF = io.dataset.csrf;

    // L'indirizzo del recapito che il browser ha già ('' se non ne ha): senza registrare il service worker e senza chiedere nulla
    function indirizzo() {
        return navigator.serviceWorker.getRegistration(SCOPE)
            .then(function (r) { return r ? r.pushManager.getSubscription() : null; })
            .then(function (s) { return s ? s.endpoint : ''; });
    }

    function manda(azione, endpoint) {
        var corpo = new URLSearchParams({ csrf_token: CSRF, azione: azione, endpoint: endpoint });
        return fetch(URL_PERSONA, { method: 'POST', body: corpo, credentials: 'same-origin', keepalive: true });
    }

    if (io.dataset.allinea === '1') {
        indirizzo().then(function (e) { if (e) return manda('entrato', e); }).catch(function () {});
    }
})();
