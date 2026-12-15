<?php if (!($d ?? null) instanceof \App\Http\DatiVista) { exit; } // aperto direttamente: niente. Dati: 'versione', 'apk' (indirizzo del file), 'dimensione', 'elenco_versioni' (indirizzi https fissi scritti dalla pagina) ?>
<style>
.ia-passo { display: flex; gap: 14px; align-items: flex-start; }
.ia-num { flex: 0 0 38px; height: 38px; border-radius: 50%; background: var(--dibest-rosso-scuro-testo, #990000); color: #fff; font-weight: 700; display: flex; align-items: center; justify-content: center; }
.ia-passo h2 { font-size: 1.1rem; font-weight: 700; margin: 0 0 4px; }
.ia-passo p { margin: 0 0 6px; }
.ia-passo p:last-child { margin-bottom: 0; }
.ia-tasto { display: inline-flex; align-items: center; gap: 6px; border: 1px solid currentColor; border-radius: 8px; padding: 1px 8px; font-weight: 600; white-space: nowrap; }
.ia-nota { border-left: 4px solid var(--dibest-rosso-scuro-testo, #990000); padding: 6px 12px; margin-top: 8px; font-size: .95rem; }
.ia-faq details { border: 1px solid rgba(128,128,128,.35); border-radius: 10px; padding: 10px 14px; margin-bottom: 8px; }
.ia-faq summary { font-weight: 700; cursor: pointer; }
.ia-faq details p, .ia-faq details ul { margin: 8px 0 0; }
</style>
<div class="container my-4" style="max-width: 820px;">
    <nav aria-label="Percorso" class="mb-3 small"><a href="index.php">Home</a> <span class="text-secondary mx-1">/</span> Usa MyDiBEST sul tuo Android</nav>
    <h1 class="fw-bold mb-1">Usa MyDiBEST sul tuo Android</h1>
    <p class="text-secondary">L'app MyDiBEST per Android si scarica da qui, è gratuita e si installa in pochi minuti. È l'app completa: notifiche, accesso rapido con impronta o volto, schermate dedicate per eventi, prenotazioni e SOS aule.</p>

    <div id="iaStato" class="alert alert-light border d-none" role="status" aria-live="polite"></div>

    <div class="card border-0 shadow-sm mb-3" style="border-radius:14px;"><div class="card-body d-flex flex-wrap align-items-center gap-3">
        <i class="fa fa-download fs-2 text-danger" aria-hidden="true"></i>
        <div class="flex-grow-1">
            <strong class="fs-5">MyDiBEST <?php echo $d->versione; ?> per Android</strong>
            <div class="small text-secondary">File APK, circa <?php echo $d->dimensione; ?>. Pubblicato dal Dipartimento DiBEST sul repository dell'Università della Calabria (GitHub).</div>
        </div>
        <a class="btn btn-danger btn-lg fw-bold" href="<?php echo $d->apk; ?>" rel="noopener noreferrer"><i class="fa fa-download me-2" aria-hidden="true"></i>Scarica l'app</a>
    </div></div>
    <p class="small text-secondary">Tutte le versioni: <a href="<?php echo $d->elenco_versioni; ?>" target="_blank" rel="noopener noreferrer">elenco su GitHub<span class="visually-hidden"> (si apre in una nuova scheda)</span></a>. Scarica solo da questa pagina o da quel repository: non installare file con lo stesso nome ricevuti da altre persone.</p>

    <div class="card border-0 shadow-sm mb-3"><div class="card-body">
        <h2 class="h5 fw-bold">Perché non è su Google Play?</h2>
        <p class="mb-0">L'app è in fase di prova su Google Play e sarà presto disponibile anche lì. Nel frattempo si scarica da questa pagina. Il file è firmato con la stessa chiave dell'app che arriverà sul Play Store: quando sarà pubblicata, potrai aggiornarla da lì senza perdere niente.</p>
    </div></div>

    <h2 class="h5 fw-bold mt-4 mb-3">Come si installa</h2>
    <div class="d-grid gap-3">
        <div class="card border-0 shadow-sm"><div class="card-body ia-passo">
            <div class="ia-num" aria-hidden="true">1</div>
            <div><h2>Scarica il file</h2>
            <p>Dal telefono, tocca il pulsante <strong>«Scarica l'app»</strong> qui sopra. Il file <strong>MyDiBEST-<?php echo $d->versione; ?>.apk</strong> viene scaricato nella cartella «Download».</p>
            <div class="ia-nota">Chrome può avvisare che <em>«questo tipo di file può danneggiare il dispositivo»</em>: è un avviso generico per tutti gli APK. Tocca <strong>«Scarica comunque»</strong> (o «OK»).</div></div>
        </div></div>

        <div class="card border-0 shadow-sm"><div class="card-body ia-passo">
            <div class="ia-num" aria-hidden="true">2</div>
            <div><h2>Apri il file scaricato</h2>
            <p>Quando lo scaricamento finisce, tocca <strong>«Apri»</strong> nella notifica o nella barra di Chrome. Se non la vedi, apri l'app <strong>File</strong> (o «I miei file») → <strong>Download</strong> e tocca <strong>MyDiBEST-<?php echo $d->versione; ?>.apk</strong>.</p></div>
        </div></div>

        <div class="card border-0 shadow-sm"><div class="card-body ia-passo">
            <div class="ia-num" aria-hidden="true">3</div>
            <div><h2>Consenti l'installazione da questa fonte</h2>
            <p>Android, per sicurezza, chiede il permesso di installare app che non vengono dal Play Store. Compare un messaggio tipo <em>«Per la tua sicurezza, il telefono non può installare app sconosciute da questa fonte»</em>.</p>
            <p>Tocca <strong>«Impostazioni»</strong>, attiva <strong>«Consenti da questa fonte»</strong> (la fonte è Chrome, o l'app File che hai usato) e torna indietro con la freccia.</p>
            <div class="ia-nota">Il permesso vale solo per quella fonte. Finita l'installazione puoi spegnerlo di nuovo dalle stesse impostazioni.</div></div>
        </div></div>

        <div class="card border-0 shadow-sm"><div class="card-body ia-passo">
            <div class="ia-num" aria-hidden="true">4</div>
            <div><h2>Tocca «Installa»</h2>
            <p>Compare la schermata di installazione di MyDiBEST: tocca <span class="ia-tasto"><i class="fa fa-check" aria-hidden="true"></i> Installa</span>.</p>
            <p>Se Google Play Protect mostra un avviso come <em>«App non verificata»</em> o propone di scansionare l'app, è perché l'app non è ancora sul Play Store: tocca <strong>«Più dettagli»</strong> e poi <strong>«Installa comunque»</strong> (oppure «Scansiona l'app» e poi «Installa»).</p></div>
        </div></div>

        <div class="card border-0 shadow-sm"><div class="card-body ia-passo">
            <div class="ia-num" aria-hidden="true">5</div>
            <div><h2>Apri MyDiBEST e accedi</h2>
            <p>A fine installazione tocca <strong>«Apri»</strong>. L'icona rossa <strong>MyDiBEST</strong> resta anche nell'elenco delle app. Accedi con le credenziali di Ateneo oppure con la <strong>CIE</strong> (per la CIE serve l'app CieID sul telefono).</p>
            <p>Dopo l'accesso, nell'area personale può comparire la striscia <strong>«Resta collegato su questo telefono per 12 mesi»</strong>: tocca <strong>Sì</strong> e la prossima volta rientri con impronta, volto, PIN o sequenza, senza riscrivere le credenziali.</p></div>
        </div></div>

        <div class="card border-0 shadow-sm"><div class="card-body ia-passo">
            <div class="ia-num" aria-hidden="true">6</div>
            <div><h2>Attiva le notifiche</h2>
            <p>Android 13 e successivi chiedono <strong>«Consentire a MyDiBEST di inviarti notifiche?»</strong>: tocca <strong>Consenti</strong>. Poi, nella tua <a href="area_personale.php">area personale</a>, se compare la striscia <strong>«Ricevi le notifiche su questo dispositivo»</strong> tocca <strong>Attiva</strong>.</p>
            <p>Per controllare, apri <a href="profilo.php#avvisi-dispositivo">il tuo profilo</a>, vai su <strong>«Notifiche su questo dispositivo»</strong> e tocca <strong>«Manda una prova»</strong>: dopo pochi secondi arriva una notifica. Lì sotto scegli anche <strong>quali notifiche ricevere</strong>, categoria per categoria.</p>
            <div class="ia-nota">Sullo schermo bloccato non compaiono dati personali: la notifica dice solo che c'è una novità, e toccandola si apre l'app.</div></div>
        </div></div>
    </div>

    <h2 class="h5 fw-bold mt-4">Problemi più comuni</h2>
    <div class="ia-faq mb-4">
        <details><summary>Non riesco a scaricare, o il file è bloccato</summary>
            <p>Controlla di essere collegato a internet e riprova dal pulsante qui sopra. Se Chrome blocca il file, tocca i tre puntini nella finestra dello scaricamento e scegli «Mantieni». Se usi un altro browser (Samsung Internet, Firefox) prova con Chrome.</p></details>
        <details><summary>Android dice «Analisi non riuscita» o «App non installata»</summary>
            <p>Di solito il file è incompleto: cancellalo dalla cartella Download e scaricalo di nuovo. Se avevi già installato un'altra copia di MyDiBEST da una fonte diversa, disinstallala prima e riprova.</p></details>
        <details><summary>Le notifiche non arrivano</summary>
            <ul>
                <li>Apri Impostazioni → App → <strong>MyDiBEST</strong> → Notifiche e controlla che siano attive.</li>
                <li>Controlla che il <strong>risparmio energetico</strong> o l'ottimizzazione batteria non limitino l'app: Impostazioni → App → MyDiBEST → Batteria → «Senza restrizioni».</li>
                <li>Controlla che la modalità <strong>Non disturbare</strong> non le stia silenziando.</li>
                <li>Nel profilo, in «Quali notifiche ricevere», controlla che la categoria sia accesa, e prova «Manda una prova».</li>
            </ul></details>
        <details><summary>L'app mi chiede di accedere ogni volta</summary>
            <p>Accendi «Resta collegato su questo telefono per 12 mesi» (striscia nell'area personale oppure nel profilo): il telefono ricorderà l'accesso con impronta, volto, PIN o sequenza.</p></details>
        <details><summary>Come si aggiorna?</summary>
            <p>Il portale dentro l'app si aggiorna da solo. Per una <strong>nuova versione dell'app</strong> basta tornare a questa pagina, scaricare il file nuovo e installarlo: si aggiorna sopra quella che hai, senza perdere niente. Quando sarà su Google Play, si aggiornerà da sola.</p></details>
        <details><summary>Come si toglie?</summary>
            <p>Tieni premuta l'icona MyDiBEST e scegli «Disinstalla» (oppure Impostazioni → App → MyDiBEST → Disinstalla).</p></details>
        <details><summary>Preferisco non scaricare nessun file: si può?</summary>
            <p>Sì, con un'installazione più leggera da Chrome. Apri <a href="index.php">il portale</a> con <strong>Chrome</strong>, tocca i <strong>tre puntini</strong> in alto a destra e poi <strong>«Installa app»</strong> (su alcuni telefoni «Aggiungi a schermata Home») e conferma. Il portale si apre a schermo intero dall'icona e puoi attivare le notifiche come al passo 6; mancano però le schermate dedicate dell'app completa.</p></details>
    </div>

    <p class="small text-secondary">Hai un iPhone? Leggi la guida per <a href="installa_iphone.php">iPhone</a>.</p>

    <div class="card border-0 shadow-sm" style="border-radius:14px;"><div class="card-body d-flex flex-wrap align-items-center gap-3">
        <i class="fa fa-headset fs-3 text-danger" aria-hidden="true"></i>
        <div class="flex-grow-1"><strong>Qualcosa non va?</strong><div class="small text-secondary">Scrivi all'assistenza e dì che stai usando un Android, con il modello del telefono: ti aiutiamo passo per passo.</div></div>
        <a class="btn btn-danger fw-bold" href="assistenza.php">Chiedi all'assistenza</a>
    </div></div>
</div>
<script nonce="<?php echo csp_nonce(); ?>">
(function () {
    var box = document.getElementById('iaStato');
    if (!box) return;
    var ua = navigator.userAgent || '';
    var android = /Android/.test(ua);
    var iphone = /iPhone|iPad|iPod/.test(ua);
    var app = (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches) || /MyDiBEST/i.test(ua);
    var testo = '';
    if (app) {
        testo = '<strong>Stai già usando MyDiBEST come app.</strong> Se non lo hai ancora fatto, attiva le notifiche dal passo 6.';
    } else if (iphone) {
        testo = '<strong>Questa guida è per Android.</strong> Per iPhone e iPad leggi la <a href="installa_iphone.php">guida per iPhone</a>.';
    } else if (!android) {
        testo = '<strong>Questa guida è per i telefoni Android.</strong> Da questo dispositivo apri la pagina con il telefono: puoi inviarti il link a questa pagina.';
    }
    if (testo) { box.innerHTML = testo; box.classList.remove('d-none'); }
})();
</script>
