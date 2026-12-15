<?php if (!($d ?? null) instanceof \App\Http\DatiVista) { exit; } // aperto direttamente: niente. Nessun dato: la pagina è tutta testo ?>
<style>
.ip-passo { display: flex; gap: 14px; align-items: flex-start; }
.ip-num { flex: 0 0 38px; height: 38px; border-radius: 50%; background: var(--dibest-rosso-scuro-testo, #990000); color: #fff; font-weight: 700; display: flex; align-items: center; justify-content: center; }
.ip-passo h2 { font-size: 1.1rem; font-weight: 700; margin: 0 0 4px; }
.ip-passo p { margin: 0 0 6px; }
.ip-passo p:last-child { margin-bottom: 0; }
.ip-tasto { display: inline-flex; align-items: center; gap: 6px; border: 1px solid currentColor; border-radius: 8px; padding: 1px 8px; font-weight: 600; white-space: nowrap; }
.ip-nota { border-left: 4px solid var(--dibest-rosso-scuro-testo, #990000); padding: 6px 12px; margin-top: 8px; font-size: .95rem; }
.ip-faq details { border: 1px solid rgba(128,128,128,.35); border-radius: 10px; padding: 10px 14px; margin-bottom: 8px; }
.ip-faq summary { font-weight: 700; cursor: pointer; }
.ip-faq details p, .ip-faq details ul { margin: 8px 0 0; }
</style>
<div class="container my-4" style="max-width: 820px;">
    <nav aria-label="Percorso" class="mb-3 small"><a href="index.php">Home</a> <span class="text-secondary mx-1">/</span> Usa MyDiBEST sul tuo iPhone</nav>
    <h1 class="fw-bold mb-1">Usa MyDiBEST sul tuo iPhone</h1>
    <p class="text-secondary">Su iPhone MyDiBEST non è nell'App Store: si aggiunge alla schermata Home direttamente da Safari. Ci vogliono pochi minuti, si fa una volta sola e non costa niente. Questa guida spiega ogni passaggio, anche per chi non l'ha mai fatto.</p>

    <div id="ipStato" class="alert alert-light border d-none" role="status" aria-live="polite"></div>

    <div class="card border-0 shadow-sm mb-3"><div class="card-body">
        <h2 class="h5 fw-bold">Cosa ottieni</h2>
        <ul class="mb-0">
            <li>Un'<strong>icona rossa MyDiBEST</strong> nella schermata Home, accanto alle altre app.</li>
            <li>Il portale a <strong>schermo intero</strong>, senza la barra di Safari: sembra e si usa come un'app.</li>
            <li>Le <strong>notifiche</strong> sul telefono: promemoria delle cose da fare, novità sulle tue prenotazioni e sugli eventi, anche con il portale chiuso.</li>
            <li>L'accesso rapido a Home, notifiche, prenotazioni, eventi con il QR da mostrare all'ingresso, e il resto del portale.</li>
        </ul>
    </div></div>

    <div class="card border-0 shadow-sm mb-4"><div class="card-body">
        <h2 class="h5 fw-bold">Prima di cominciare, controlla tre cose</h2>
        <ol class="mb-0">
            <li><strong>Il tuo iPhone ha iOS 16.4 o più recente.</strong> Apri Impostazioni → Generali → Info e guarda «Versione iOS». Se è più vecchia, aggiorna da Impostazioni → Generali → Aggiornamento software: senza, le notifiche non funzionano.</li>
            <li><strong>Hai Safari</strong> (l'icona con la bussola azzurra). L'installazione si fa da lì.</li>
            <li><strong>Hai a portata di mano le credenziali di Ateneo</strong> (o la CIE): dopo l'installazione dovrai accedere di nuovo, come spiegato al passo 6.</li>
        </ol>
    </div></div>

    <div class="d-grid gap-3">
        <div class="card border-0 shadow-sm"><div class="card-body ip-passo">
            <div class="ip-num" aria-hidden="true">1</div>
            <div><h2>Apri il portale con Safari</h2>
            <p>Apri Safari e vai su <a href="index.php">la Home di MyDiBEST</a>. Non serve ancora accedere.</p>
            <div class="ip-nota">Se hai aperto il link da WhatsApp, da un'email o da un social, la pagina si apre dentro quell'app e non in Safari: in quel caso cerca «Apri in Safari» (di solito nel menu in basso o in alto a destra) oppure copia l'indirizzo e incollalo in Safari.</div></div>
        </div></div>

        <div class="card border-0 shadow-sm"><div class="card-body ip-passo">
            <div class="ip-num" aria-hidden="true">2</div>
            <div><h2>Tocca «Condividi»</h2>
            <p>È l'icona con un <strong>quadrato e una freccia verso l'alto</strong>, nella barra in basso di Safari (su iPad in alto a destra). <span class="ip-tasto"><i class="fa fa-arrow-up-from-bracket" aria-hidden="true"></i> Condividi</span></p>
            <p>Si apre un menu a metà schermo con le cose che puoi fare con la pagina.</p>
            <div class="ip-nota">Se la barra in basso non si vede, tocca un attimo il fondo dello schermo, oppure fai scorrere la pagina verso l'alto: la barra riappare. Se ti serve più spazio, trascina il menu verso l'alto.</div></div>
        </div></div>

        <div class="card border-0 shadow-sm"><div class="card-body ip-passo">
            <div class="ip-num" aria-hidden="true">3</div>
            <div><h2>Scegli «Aggiungi alla schermata Home»</h2>
            <p>Scorri l'elenco verso l'alto fino a trovare <span class="ip-tasto"><i class="fa fa-square-plus" aria-hidden="true"></i> Aggiungi alla schermata Home</span> (ha l'icona di un quadrato con un «+»). Toccala.</p>
            <div class="ip-nota">Non la vedi? In fondo all'elenco tocca <strong>«Altro»</strong> o <strong>«Mostra altro»</strong>: la voce può essere lì. Se non c'è proprio, stai probabilmente usando un browser diverso da Safari: torna al passo 1.</div></div>
        </div></div>

        <div class="card border-0 shadow-sm"><div class="card-body ip-passo">
            <div class="ip-num" aria-hidden="true">4</div>
            <div><h2>Controlla il nome e tocca «Aggiungi»</h2>
            <p>Compare una schermata con il nome dell'app, che dovrebbe essere <strong>MyDiBEST</strong>: lascialo così.</p>
            <p>Se vedi un interruttore <strong>«Apri come app web»</strong>, <strong>lascialo acceso</strong>: è quello che fa aprire il portale a schermo intero. Poi tocca <strong>Aggiungi</strong> in alto a destra.</p></div>
        </div></div>

        <div class="card border-0 shadow-sm"><div class="card-body ip-passo">
            <div class="ip-num" aria-hidden="true">5</div>
            <div><h2>Apri MyDiBEST dall'icona</h2>
            <p>Esci da Safari (torna alla schermata Home) e cerca l'icona rossa <strong>MyDiBEST</strong>: se non la trovi subito, può essere nell'ultima pagina della schermata Home o nella Libreria app. Toccala.</p>
            <div class="ip-nota"><strong>Da qui in poi apri sempre il portale da quell'icona.</strong> Le notifiche funzionano solo così, non dalle schede di Safari.</div></div>
        </div></div>

        <div class="card border-0 shadow-sm"><div class="card-body ip-passo">
            <div class="ip-num" aria-hidden="true">6</div>
            <div><h2>Accedi</h2>
            <p>L'app dell'icona è separata da Safari: <strong>devi accedere di nuovo, anche se in Safari eri già dentro</strong>. Usa le credenziali di Ateneo, oppure la CIE.</p>
            <p>Dopo l'accesso, nell'area personale può comparire la striscia <strong>«Resta collegato su questo telefono per 12 mesi»</strong>: se tocchi <strong>Sì</strong>, la prossima volta rientri con Face ID, Touch ID o il codice del telefono, senza riscrivere le credenziali.</p></div>
        </div></div>

        <div class="card border-0 shadow-sm"><div class="card-body ip-passo">
            <div class="ip-num" aria-hidden="true">7</div>
            <div><h2>Attiva le notifiche</h2>
            <p>Dall'icona, nella tua <a href="area_personale.php">area personale</a> compare in alto la striscia <strong>«Ricevi le notifiche su questo dispositivo»</strong>. Tocca <strong>Attiva</strong>.</p>
            <p>iOS ti chiede se vuoi ricevere notifiche da MyDiBEST: tocca <strong>Consenti</strong>.</p>
            <p>Per controllare che funzioni, apri <a href="profilo.php#avvisi-dispositivo">il tuo profilo</a>, vai su <strong>«Notifiche su questo dispositivo»</strong> e tocca <strong>«Manda una prova»</strong>: dopo pochi secondi deve arrivare una notifica. Lì sotto puoi anche scegliere <strong>quali notifiche ricevere</strong>, accendendo o spegnendo ogni categoria.</p>
            <div class="ip-nota">Sullo schermo bloccato non compaiono dati personali: la notifica dice solo che c'è una novità, e toccandola si apre il portale.</div></div>
        </div></div>
    </div>

    <h2 class="h5 fw-bold mt-4">Problemi più comuni</h2>
    <div class="ip-faq mb-4">
        <details><summary>Non compare la striscia «Ricevi le notifiche» oppure leggo «Questo browser non supporta le notifiche»</summary>
            <p>Succede quando il portale è aperto da Safari invece che dall'icona, oppure quando iOS è precedente alla 16.4. Chiudi Safari, apri MyDiBEST dall'icona nella schermata Home e riprova. Se il problema resta, controlla la versione di iOS (vedi «Prima di cominciare»).</p></details>
        <details><summary>Ho toccato «Non consentire» per sbaglio</summary>
            <p>Apri Impostazioni → Notifiche → <strong>MyDiBEST</strong> e attiva «Consenti notifiche». Poi torna nell'app e tocca di nuovo «Attiva» nel profilo.</p></details>
        <details><summary>Le notifiche non arrivano</summary>
            <ul>
                <li>In Impostazioni → Notifiche → MyDiBEST controlla che siano consentite e che siano attivi almeno i «Banner» o i «Blocco schermo».</li>
                <li>Controlla che una <strong>Concentrazione</strong> (Non disturbare, Lavoro, Sonno…) non le stia silenziando.</li>
                <li>Nel profilo, in «Quali notifiche ricevere», controlla che la categoria che ti interessa sia accesa.</li>
                <li>Prova «Manda una prova» nel profilo: se arriva, il telefono è a posto e la categoria era spenta.</li>
                <li>Se hai tolto e rimesso l'icona, riattiva le notifiche dal profilo: ogni installazione è un dispositivo nuovo.</li>
            </ul></details>
        <details><summary>L'app mi chiede di accedere ogni volta</summary>
            <p>Accendi «Resta collegato su questo telefono per 12 mesi» (striscia nell'area personale oppure nel profilo): il telefono ricorderà l'accesso con Face ID, Touch ID o il codice. Se avevi toccato «No grazie», puoi riattivarlo dal tuo profilo.</p></details>
        <details><summary>Posso entrare con la CIE?</summary>
            <p>Sì, ma su iPhone dopo l'identificazione con l'app CieID potresti ritrovarti in Safari invece che nell'icona. Se succede, torna all'icona MyDiBEST e ripeti l'accesso: se non riesce, entra con le credenziali di Ateneo oppure scrivi all'assistenza.</p></details>
        <details><summary>Come si aggiorna?</summary>
            <p>Non devi fare niente: il portale si aggiorna da solo, ogni volta che lo apri hai la versione più recente.</p></details>
        <details><summary>Come si toglie?</summary>
            <p>Tieni premuta l'icona MyDiBEST, tocca <strong>«Rimuovi app»</strong> e poi <strong>«Elimina app»</strong>. Se vuoi tornare ad avere le notifiche dovrai ripetere l'installazione.</p></details>
        <details><summary>Ho più di un iPhone o un iPad</summary>
            <p>Su ogni dispositivo si ripete l'installazione: l'accesso e le notifiche si attivano separatamente per ciascuno.</p></details>
    </div>

    <p class="small text-secondary">Hai un telefono Android? Leggi la guida per <a href="installa_android.php">Android</a>.</p>

    <div class="card border-0 shadow-sm" style="border-radius:14px;"><div class="card-body d-flex flex-wrap align-items-center gap-3">
        <i class="fa fa-headset fs-3 text-danger" aria-hidden="true"></i>
        <div class="flex-grow-1"><strong>Qualcosa non va?</strong><div class="small text-secondary">Scrivi all'assistenza e dì che stai usando un iPhone, con la versione di iOS: ti aiutiamo passo per passo.</div></div>
        <a class="btn btn-danger fw-bold" href="assistenza.php">Chiedi all'assistenza</a>
    </div></div>
</div>
<script nonce="<?php echo csp_nonce(); ?>">
(function () {
    var box = document.getElementById('ipStato');
    if (!box) return;
    var ua = navigator.userAgent || '';
    var iphone = /iPhone|iPad|iPod/.test(ua) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    var app = (window.navigator.standalone === true) || (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches);
    var altroBrowser = /CriOS|FxiOS|EdgiOS|OPiOS/.test(ua);
    var testo = '';
    if (app) {
        testo = '<strong>Stai già usando MyDiBEST come app.</strong> Ti manca solo il passo 7, se non hai ancora attivato le notifiche.';
    } else if (iphone && altroBrowser) {
        testo = '<strong>Stai usando un browser diverso da Safari.</strong> Apri questa pagina con Safari prima di cominciare.';
    } else if (!iphone) {
        testo = '<strong>Questa guida è per iPhone e iPad.</strong> Da questo dispositivo apri la pagina con il telefono: puoi inviarti il link a questa pagina.';
    }
    if (testo) { box.innerHTML = testo; box.classList.remove('d-none'); }
})();
</script>
