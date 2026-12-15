# Passo: «Resta collegato per 12 mesi» anche nel sito aperto dal browser del telefono

Scritto il 15/12/2026 in ufficio. Da fare a casa con Opus. **Stato: FATTO IN LOCALE e provato su un telefono Android il 15/12/2026; nessun pacchetto ancora** (vedi in fondo).
Deciso dall'utente: sì sui telefoni, **mai sui computer**. Prima di iniziare leggere anche `CLAUDE.md`.

## A che punto è il resto
- Ultimo commit: `e10aa25` («Cosa vuoi fare?» nella home da computer). In ufficio, il 15/12, risulta già inviato al remoto `tutti`.
- Il suo pacchetto sta in `C:\Temp\mydibest_cosa_vuoi_fare` **sul PC dell'ufficio**; istruzioni in
  `documentazione/istruzioni_aggiornamento_cosa_vuoi_fare.txt`. Chiedere all'utente se l'ha già caricato su pp e sul sito vero.
- `bcb2637` (sito da telefono come l'app) risulta caricato in pp e sul sito vero.

## Com'è oggi (la funzione c'è già, ma solo nell'app)
- La sessione scade dopo 2 ore per tutti (`src/Auth/ScadenzaSessione.php`): **non si tocca**. Con «Resta collegato» il telefono tiene un gettone
  di 12 mesi (tabella `sessioni_ricordate`) e si rientra con la passkey: impronta, volto, PIN o sequenza.
- Codice: `src/Auth/Passkey/`, `conferma_identita.php`, `collega_telefono.php`, `inc/rientro_app.php`, `inc/scadenza_sessione.php`.
- Il server non distingue app e browser: chi ha un gettone valido viene mandato alla conferma comunque.
- **Il blocco è in un punto solo**: `assets/js/passkey.js`, `avviaRiquadro()`: `if (!P || !P.dallApp() || !window.PublicKeyCredential) return;`
- I riquadri sono `inc/ricorda_invito.php` (area personale) e `inc/ricorda_telefoni.php` (profilo): nascosti finché passkey.js non li accende.

## Cosa fare
1. In `passkey.js` mostrare il riquadro nell'app (come oggi) **oppure** su un telefono o tablet:
   - Android o iPhone dallo User-Agent; iPad anche quando si presenta come Mac (`Macintosh` con `navigator.maxTouchPoints > 1`);
   - mai su Windows, Linux, Mac, Chromebook, nemmeno se hanno lo schermo a tocco;
   - nel browser solo se `PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable()` risponde sì (c'è un blocco schermo utilizzabile).
     Nell'app non aggiungere questo controllo: lì funziona già, non va rischiato.
2. `AssistenzaPush.dallApp()` **non si cambia**: la usano anche le notifiche.
3. Il limite ai telefoni messo solo nel JavaScript è una scelta di interfaccia, non una protezione. Valutare un rifiuto anche in
   `PaginaTelefonoCollegato` (azioni prepara, attiva, prepara_riuso, riusa) per gli User-Agent da computer, senza rompere l'iPad che si dice Mac.
4. Alzare `passkey.js?v=1` a `v=2` nei tre posti: `inc/ricorda_invito.php`, `inc/ricorda_telefoni.php`, `viste/pubblico/conferma_identita.php`.
   Controllare che `sw.js` non continui a servire il file vecchio.
5. Aggiornare i commenti che dicono «solo dentro l'app» e i testi, se serve: «questo telefono» nel browser vale per **questo browser**.
   Guardare se l'informativa (`pagine/privacy.php`) parla del cookie di 12 mesi; se no, proporre una frase all'utente.

## App e browser sullo stesso telefono: si lascia com'è (deciso dall'utente il 15/12)
Chi ha l'app usa l'app. `TelefoniCollegati::attiva()` toglie i gettoni della stessa passkey, quindi attivare in Chrome può scollegare l'app:
**va bene così, non cambiare quel codice**. Al massimo la persona rientra una volta con le credenziali e riattiva.

## Altri punti da controllare
- iPhone: Safari può rifiutare la richiesta automatica che parte senza tocco (`conferma()` all'apertura di conferma_identita.php). Deve restare il
  pulsante «Conferma», con un messaggio che non sembri un guasto.
- iPhone: l'icona sulla schermata Home può avere cookie suoi, separati da Safari: lì si riattiva.
- «Esci» scollega solo questo browser. «Entra come…» non crea e non usa gettoni: deve restare così.
- Toccare una notifica SOS a sessione scaduta: conferma, poi la segnalazione giusta.

## Prove
- Mirate: `tests/Unit/Auth/Passkey`, `tests/Integration/Auth/Passkey`, `tests/Unit/Http/VistaTest.php`. Niente suite intera se non serve:
  se si ritiene necessaria, dirlo all'utente prima.
- Browser da computer: il riquadro non deve comparire né in area personale né nel profilo.

### Sul telefono vero (Samsung S24 Ultra, collegato via USB)
L'utente: cavo, «Debug USB» acceso, conferma sul telefono; mette l'impronta quando viene chiesta. Claude fa il resto con `adb`
(sul PC di casa c'è il necessario per compilare l'app; se `adb` non è nel PATH cercarlo nell'SDK Android).

1. Prova in locale, senza toccare i server: `adb reverse tcp:8080 tcp:8080`, poi in Chrome del telefono `http://localhost:8080/mydibest/`.
   Usare **`localhost`, non `127.0.0.1`**: le passkey non accettano un indirizzo IP. L'indirizzo del portale in locale (`URL_SITO`) deve quindi
   essere `http://localhost:8080/mydibest` durante la prova; dopo si rimette com'era.
   Accesso di prova senza password: `http://localhost:8080/__accesso`. «Sito desktop» di Chrome deve essere spento.
2. Giro da fare: invito → «Sì» → impronta → «Fatto»; sessione scaduta (in locale si può togliere il cookie di sessione, non quello del gettone)
   → «Conferma che sei tu» → si torna alla pagina voluta; «No grazie»; scollega dal profilo; «Esci».
3. Schermate in `documentazione/schermate_resta_collegato_browser/`, senza nomi di altre persone.
4. iPhone: serve un iPhone vero. Se non c'è, dirlo chiaramente all'utente e non dare la cosa per provata.

## Alla fine
Niente database e niente schema, salvo motivo vero da spiegare prima. Commit **solo dopo il sì dell'utente**, in italiano, senza attribuzioni a Claude,
senza includere i file estranei già modificati. Poi, se lo chiede, pacchetto come i precedenti (controllo prima, copia di sicurezza, caricamento,
controllo dopo, ritorno indietro): prima pp, poi sito vero. Segnare qui sotto com'è andata.

## Com'è andata
Fatto a casa il 15/12/2026. **Nessun pacchetto, server non toccati.** Niente database né schema.

### Cosa è cambiato
- `assets/js/passkey.js`: il riquadro si accende nell'app come prima, oppure nel browser di un telefono o tablet (`eUnTelefono()`) se c'è un blocco
  schermo utilizzabile. Mai sui computer.
- `conferma_identita.php`, richiesta automatica rifiutata o chiusa: «Premi «Conferma» per rientrare, oppure entra con le credenziali di Ateneo.»
  «Conferma non riuscita…» resta solo dopo aver premuto il pulsante. Vale anche nell'app.
- `passkey.js?v=2` nei tre posti. `sw.js` non si tocca: la sua copia è legata all'indirizzo con la versione, quindi prende il file nuovo.
- Profilo: aggiunto «Vale per l'app o il browser in cui lo attivi.» Aggiornati i commenti che dicevano «solo nell'app».
- **Rifiuto sul server per i computer: non messo.** Si aggira cambiando lo User-Agent, e un iPad che si dice Mac non si distingue da un Mac vero.

### Prove fatte
- Mirate, tutte verdi: Unit Passkey 36, Integration Passkey 34, VistaTest 23. La suite intera **non** è stata lanciata.
- Simulazione di 9 dispositivi (solo la logica di `passkey.js`): riquadro sì per Android, iPhone, iPad che si dice Mac e app; no per Android senza
  blocco schermo, Mac, Windows a tocco, Linux, Chromebook.
- Browser vero su Windows: riquadro nascosto in area personale e nel profilo.
- Telefono vero, Chrome 159: **Samsung SM-F971B (pieghevole, Android 17, schermo esterno)**, non l'S24 Ultra previsto. Utente finto Marco Referente:
  «No grazie» (resta nascosto dopo la ricarica); «Sì» + impronta → «Fatto»; sessione tolta → conferma → calendario, la pagina voluta;
  richiesta annullata → messaggio giusto; «Esci» toglie il gettone e tiene la passkey; riattivazione con la stessa passkey; «Scollega» dal profilo.
- Schermate in `documentazione/schermate_resta_collegato_browser/`.

### Da sapere
- Il gesto «Indietro» con la richiesta aperta riporta alla pagina di prima, che chiede di nuovo la conferma: è il comportamento di Chrome.
- In locale **non usare Anna Verdi o Mario Bianchi**: la loro scheda di Ateneo è «non attiva» e dopo il primo rientro il portale scollega il telefono
  (giusto così).
- La configurazione locale non è stata cambiata: senza `URL_SITO` in `.env.locale` l'indirizzo è quello aperto, quindi basta usare `localhost`.

### Non provato
- **iPhone e iPad veri**: non ce n'erano. Safari non è da dare per funzionante.
- Schermo interno aperto del pieghevole e tablet: Chrome lì può chiedere il «sito desktop», e in quel caso il riquadro non compare.
- App Android con il file nuovo (la sua strada nel codice è la stessa di prima), scadenza vera dopo 2 ore, notifica SOS a sessione scaduta,
  «Entra come…» sul telefono (coperto dalle prove automatiche).

### Deciso dall'utente il 15/12
- Informativa (`pagine/privacy.php`): non parlava del cookie di 12 mesi. Aggiunta la riga alla tabella dei cookie: `portale_ricorda` · cookie tecnico ·
  «Solo se scegli «Resta collegato»: riconosce il telefono, così rientri con impronta, volto, PIN o sequenza» · 12 mesi, o fino a «Esci» o «Scollega».
- Commit fatto dopo il sì dell'utente. Pacchetto ancora da fare: prima pp, poi sito vero.
