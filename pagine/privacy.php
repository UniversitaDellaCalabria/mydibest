<?php
// privacy.php - Informativa sul trattamento dei dati personali (art. 13 GDPR) e sui cookie del portale.
// Le durate di conservazione sono lette dal file .env e dal codice: la pagina descrive ciò che il sistema fa davvero.
// Testo da far validare al Responsabile della Protezione dei Dati dell'Ateneo (rpd@unical.it).
require_once 'config.php';
require_once 'functions.php';

$mesi_log    = max(1, (int)(env_valore('CONSERVAZIONE_LOG_MESI') ?? 12));
$mesi_audit  = max(1, (int)(env_valore('CONSERVAZIONE_AUDIT_MESI') ?? 24));
$mesi_pren   = max(0, (int)(env_valore('CONSERVAZIONE_PRENOTAZIONI_MESI') ?? 0));
$mesi_utenti = max(0, (int)(env_valore('CONSERVAZIONE_UTENTI_MESI') ?? 0));
$mesi_inc    = max(0, (int)(env_valore('CONSERVAZIONE_INCARICHI_MESI') ?? 0));
$mesi_conv   = max(0, (int)(env_valore('CONSERVAZIONE_CONVOCAZIONI_MESI') ?? 12));
$giorni_nas  = max(1, (int)(env_valore('BACKUP_NAS_GIORNI') ?? 30));
$mesi_stud   = (int)MESI_CONSERVAZIONE_STUDENTI;
$mesi_assistenza = max(0, (int)(env_valore('CONSERVAZIONE_ASSISTENZA_MESI') ?? 12)); // 0 = il cron non cancella le chat
$aggiornata  = date('d/m/Y', filemtime(__FILE__));

$page_cfg['titolo'] = "Privacy e cookie";
require_once 'header.php';
?>
<style>
.pv h2 { font-size: 1.25rem; font-weight: 700; margin-top: 2rem; margin-bottom: .75rem; scroll-margin-top: 90px; }
.pv h3 { font-size: 1.05rem; font-weight: 700; margin-top: 1.1rem; }
.pv p, .pv li { line-height: 1.6; }
.pv .indice a { text-decoration: none; }
.pv table { font-size: .92rem; }
</style>
<div class="container my-4 pv" style="max-width: 900px;">
    <h1 class="fw-bold mb-1"><i class="fa fa-user-shield me-2 text-danger" aria-hidden="true"></i>Privacy e cookie</h1>
    <p class="text-secondary">Informativa sul trattamento dei dati personali del portale <strong>MyDiBEST</strong> (art. 13 del Regolamento UE 2016/679) · aggiornata al <?php echo $aggiornata; ?></p>

    <nav class="indice card border-0 bg-light p-3 mb-4" aria-label="Indice">
        <ol class="mb-0 small">
            <li><a href="#titolare">Titolare e Responsabile della protezione dei dati</a></li>
            <li><a href="#dati">Quali dati trattiamo</a></li>
            <li><a href="#finalita">Perché li trattiamo e base giuridica</a></li>
            <li><a href="#destinatari">Chi può vedere i dati</a></li>
            <li><a href="#conservazione">Per quanto tempo li conserviamo</a></li>
            <li><a href="#diritti">Esercizio dei diritti degli interessati</a></li>
            <li><a href="#cookie">Cookie e altri strumenti</a></li>
        </ol>
    </nav>

    <h2 id="titolare">1. Titolare e Responsabile della protezione dei dati</h2>
    <p><strong>Titolare del trattamento</strong> è l'Università della Calabria, via Pietro Bucci, 87036 Arcavacata di Rende (CS), tel. 0984 4911. Il portale è gestito dal Dipartimento di Biologia, Ecologia e Scienze della Terra (DiBEST).</p>
    <p><strong>Responsabile della Protezione dei Dati (RPD)</strong>: via Pietro Bucci, Cubo 7/11, 87036 Arcavacata di Rende (CS) · email <a href="mailto:rpd@unical.it">rpd@unical.it</a> · PEC <a href="mailto:rpd@pec.unical.it">rpd@pec.unical.it</a> · tel. 0984 493918.</p>

    <h2 id="dati">2. Quali dati trattiamo</h2>
    <h3>Chi visita il portale</h3>
    <p>Dati tecnici necessari al funzionamento e alla sicurezza (indirizzo IP, data e ora, pagina richiesta). Per limitare i tentativi ripetuti l'indirizzo IP viene salvato solo in forma cifrata (hash) e cancellato dopo un giorno. Non usiamo strumenti di analisi o di profilazione.</p>
    <h3>Chi accede con SPID, CIE o credenziali Unical</h3>
    <p>Dal sistema di autenticazione riceviamo nome, cognome, codice fiscale, indirizzo email e, se presenti, matricola di studente o di dipendente. Registriamo la data dell'ultimo accesso e, in un registro degli accessi, data, indirizzo IP e tipo di browser.</p>
    <h3>Chi si prenota o iscrive</h3>
    <p>Nome, cognome, email, matricola (se richiesta), le risposte ai campi aggiuntivi del modulo dell'attività e gli eventuali allegati, la presenza registrata con il check-in, i messaggi scambiati con la segreteria e, se compilati, le risposte ai questionari di gradimento. Per chi si prenota senza accesso, il modulo contiene una domanda di controllo anti-robot gestita interamente dal portale.</p>
    <h3>Scuole (Formazione Scuola Lavoro, OpenLab e attività per le classi)</h3>
    <p>Il docente referente fornisce i propri dati, il numero di studenti e, se l'attività prevede gli attestati, <strong>cognome e nome degli studenti</strong>. Non raccogliamo altri dati degli studenti. È la scuola a informare studenti e famiglie della comunicazione dei nominativi all'Università per il rilascio degli attestati.</p>
    <p>Per le attività di Formazione Scuola Lavoro il Dipartimento conserva le <strong>convenzioni</strong> stipulate con le scuole e i relativi Allegati A, con il periodo di validità e nome ed email dei <strong>docenti di riferimento</strong> indicati dalla scuola: servono a verificare che ogni attività sia coperta da una convenzione valida e sono consultabili solo dagli amministratori del portale. Prima dell'attività il docente che ha prenotato carica anche l'<strong>elenco degli studenti</strong> (cognome e nome) e l'<strong>autorizzazione della scuola</strong> alla partecipazione (PDF): sono visibili solo a chi ha prenotato e a chi gestisce l'attività e vengono cancellati con gli altri dati della prenotazione.</p>
    <p>A fine attività il docente può compilare la <strong>scheda di valutazione della struttura ospitante</strong> prevista dalla convenzione: le risposte sono collegate alla prenotazione e alla scuola, con il nome di chi la compila, e servono al Dipartimento per valutare e migliorare i percorsi.</p>

    <h3>Chi chiede assistenza (chat e Diby)</h3>
    <p>Chi scrive dal pulsante «Serve aiuto?» fornisce l'argomento e il testo dei messaggi e, se non ha effettuato l'accesso, nome ed email; l'indirizzo IP è usato solo per limitare gli abusi. Se la richiesta parte da una pratica o da una prenotazione, il portale le collega alla chat. Le prime risposte le dà <strong>Diby</strong>, un assistente virtuale <?php if (function_exists('env_valore') && trim((string) env_valore('LLM_URL')) !== ''): ?>che confronta la domanda con una raccolta di risposte scritte dal Dipartimento e, quando non ne trova una adatta, usa un modello di <strong>intelligenza artificiale generativa</strong> <?php if (function_exists('env_valore') && trim((string) env_valore('LLM_CHIAVE')) !== ''): ?>fornito da un servizio esterno a pagamento (Google Gemini): gli viene inviato <strong>solo il testo della domanda</strong>, ripulito da indirizzi email, codici fiscali e numeri lunghi, insieme ai brani delle fonti pubbliche; non vengono inviati né il nome, né l'email, né altri dati della persona, né le conversazioni precedenti. Il fornitore, con il piano a pagamento, non usa questi contenuti per migliorare i propri prodotti<?php else: ?>che funziona sul server dell'Ateneo (nessun dato è inviato a servizi esterni)<?php endif; ?> per preparare una risposta basandosi <strong>solo</strong> sulla raccolta e su pagine pubbliche del sito di Ateneo; queste risposte sono segnalate come «preparate automaticamente» e vanno verificate, e chi lo desidera può sempre parlare con una persona.<?php else: ?><strong>che non usa intelligenza artificiale generativa né servizi esterni</strong>: confronta la domanda con una raccolta di risposte scritte dal Dipartimento, sul server dell'Ateneo.<?php endif; ?> Se non basta, la chat passa alle persone dell'ufficio «Assistenza». Chi lo desidera può ricevere avvisi sul proprio browser (<em>notifiche push</em>): servono solo l'indirizzo che il browser stesso fornisce e non contengono il testo delle risposte. Si consiglia di non scrivere password, codici fiscali o dati bancari.</p>

    <h3>Personale dell'Ateneo</h3>
    <p>Per docenti e personale delle strutture che organizzano le attività il portale riprende dal portale pubblico dell'Università della Calabria nome, ruolo, struttura, settore disciplinare, recapiti di ufficio e, per chi è indicato come referente di un'attività, foto, curriculum e orari di ricevimento già pubblicati dall'Ateneo. Servono a indicare i referenti, a riconoscere al login il personale (per email) e a gestire le abilitazioni. I dati si aggiornano ogni settimana e chi non compare più nel portale di Ateneo viene cancellato dopo 12 mesi.</p>

    <h2 id="finalita">3. Perché li trattiamo e base giuridica</h2>
    <ul>
        <li>gestire prenotazioni, iscrizioni e liste d'attesa;</li>
        <li>inviare comunicazioni di servizio (conferme, promemoria, variazioni, posti liberati);</li>
        <li>registrare le presenze e rilasciare gli <strong>attestati di partecipazione</strong>, verificabili con il codice stampato;</li>
        <li>produrre statistiche in forma aggregata sulle attività;</li>
        <li>rispondere alle richieste di <strong>assistenza</strong> di studenti, personale ed esterni e migliorare il servizio con statistiche non identificative;</li>
        <li>garantire la sicurezza del portale e prevenire usi impropri.</li>
    </ul>
    <p>Il trattamento è necessario per lo svolgimento dei <strong>compiti di interesse pubblico</strong> dell'Ateneo, come didattica, orientamento e attività per le scuole e il territorio (art. 6, par. 1, lett. e, del Regolamento). Non si basa sul consenso. Il conferimento dei dati richiesti è necessario per prenotarsi: senza, la prenotazione non può essere registrata. Non effettuiamo decisioni automatizzate né profilazione e non usiamo i dati a fini commerciali.</p>

    <h2 id="destinatari">4. Chi può vedere i dati</h2>
    <ul>
        <li>il personale dell'Ateneo autorizzato a gestire l'area o l'attività (gestori e segreteria), ciascuno solo per le attività di sua competenza;</li>
        <li>i referenti indicati per l'attività, che ricevono il riepilogo delle prenotazioni;</li>
        <li>il docente che ha prenotato per la classe, per l'elenco dei propri studenti e i relativi attestati;</li>
        <li>chi possiede il codice di un attestato può verificarne la validità: vede nome, attività e periodo.</li>
    </ul>
    <p>I dati sono conservati sui server dell'Ateneo e le email partono dal servizio di posta dell'Ateneo. Non vengono diffusi né trasferiti fuori dall'Unione Europea.</p>

    <h2 id="conservazione">5. Per quanto tempo li conserviamo</h2>
    <ul>
        <li><strong>Registro degli accessi</strong> (IP e browser) e <strong>registro delle email inviate</strong>: <?php echo $mesi_log; ?> mesi, poi cancellati automaticamente.</li>
        <li><strong>Registro delle operazioni amministrative</strong>: <?php echo $mesi_audit; ?> mesi.</li>
        <li><strong>Nomi degli studenti</strong> forniti dalle scuole: ridotti alle iniziali <?php echo $mesi_stud; ?> mesi dopo la fine dell'attività; cancellati subito se l'iscrizione viene annullata prima dell'emissione degli attestati. I codici degli attestati restano verificabili.</li>
        <li><strong>Prenotazioni</strong>: <?php echo $mesi_pren > 0
            ? $mesi_pren . " mesi dopo l'attività nome e cognome vengono ridotti alle iniziali ed email, matricola, risposte al modulo, allegati e messaggi vengono cancellati. Restano, in forma non identificativa, i dati per le statistiche e per la verifica degli attestati."
            : "per il tempo necessario alla gestione delle attività, al rilascio e alla verifica degli attestati e agli obblighi di documentazione dell'Ateneo."; ?></li>
        <li><strong>Lettere di incarico di tutorato</strong> (dati del vincitore, conferma con SPID/CIE, firme, registro delle attività, UNILAV e dichiarazione individuale con i dati per il pagamento: l'IBAN è conservato cifrato e visibile solo al tutor e all'ufficio pagamenti, con registro degli accessi): <?php echo $mesi_inc > 0 ? "$mesi_inc mesi dopo il protocollo restano solo nome, ore, compenso e numeri di protocollo; dati personali, PDF e registro vengono cancellati (gli originali firmati sono nel protocollo di Ateneo)." : "per il tempo necessario agli adempimenti amministrativi e contabili dell'incarico; gli originali firmati sono conservati nel protocollo di Ateneo."; ?></li>
        <li><strong>Chat di assistenza</strong> (messaggi, nome, email, indirizzo IP, pratica collegata, recapiti delle notifiche e domande senza risposta di Diby): <?php echo $mesi_assistenza > 0
            ? "$mesi_assistenza mesi dopo l'ultimo messaggio; poi i messaggi si cancellano e restano solo argomento, tempi e valutazione, senza dati identificativi."
            : "fino alla richiesta di cancellazione."; ?></li>
        <li><strong>Convocazioni delle sedute dei consigli</strong> (link personali e motivi delle assenze giustificate): <?php echo $mesi_conv; ?> mesi dopo la seduta; le presenze restano nel verbale.</li>
        <li><strong>Avvisi dei nuovi eventi</strong> (email e argomenti scelti): finché non ti cancelli dal link in ogni email o da <a href="avvisi.php">avvisi.php</a>; le iscrizioni non confermate si cancellano dopo 30 giorni.</li>
        <li><strong>Account</strong>: <?php echo $mesi_utenti > 0 ? "eliminati dopo $mesi_utenti mesi senza accessi." : "finché l'utente utilizza il servizio; su richiesta vengono eliminati."; ?></li>
        <li><strong>Copie di sicurezza</strong> (backup): 7 giorni sul server e <?php echo $giorni_nas; ?> giorni sull'archivio dell'Ateneo.</li>
    </ul>

    <h2 id="diritti">6. Esercizio dei diritti degli interessati</h2>
    <p>Fatte salve le limitazioni all’esercizio dei diritti degli interessati di cui agli artt. 2-undecies e 2-duodecies del d.lgs. 196/2003 s.m.i. (“Codice in materia di protezione dei dati personali”), l’interessato può esercitare i propri diritti ai sensi e nei limiti degli artt. 15-21 RGPD, tra cui il diritto di chiedere al titolare l’accesso ai Suoi dati personali, la rettifica o la cancellazione degli stessi, nonché la limitazione del trattamento dei dati che La riguarda, l’opposizione al trattamento e la portabilità dei Suoi dati. Infine, l’interessato ha il diritto di proporre reclamo a un’autorità di controllo competente, ai sensi dell’art. 77, par. 1, RGPD. Lei può esercitare i diritti sopra indicati inviando una comunicazione scritta presso la sede del Titolare o all’indirizzo di posta elettronica <a href="mailto:rpd@unical.it">rpd@unical.it</a>.</p>
    <p>Molti dati si possono consultare e correggere direttamente nell'<a href="area_personale.php">Area personale</a>; chi ha fatto l'accesso può vederli tutti insieme e scaricarli dalla pagina <a href="i_miei_dati.php">I miei dati</a>. Per i minorenni i diritti sono esercitati dai genitori o da chi ne fa le veci. L'autorità di controllo in Italia è il <a href="https://www.garanteprivacy.it" target="_blank" rel="noopener">Garante per la protezione dei dati personali</a>.</p>
    <p class="small text-secondary">Informazioni generali sulla protezione dei dati in Ateneo: <a href="https://www.unical.it/privacy/" target="_blank" rel="noopener">unical.it/privacy</a>.</p>

    <h2 id="cookie">7. Cookie e altri strumenti</h2>
    <p>Il portale usa <strong>solo cookie tecnici</strong> e memorie locali del browser necessari al funzionamento o scelti da te. Non usa cookie di profilazione, di analisi o di terze parti. Per questo non serve il consenso (Linee guida del Garante del 10 giugno 2021): il banner ha solo scopo informativo.</p>
    <p>Il portale può contare quante volte al giorno si aprono le pagine, si premono i pulsanti principali e si iniziano o si inviano i moduli. Salva solo numeri complessivi, divisi per tipo di dispositivo e per gruppo generale di utenti (per esempio studenti, personale o scuole), per 24 mesi. Non salva nelle statistiche nomi, email, indirizzi IP o contenuti dei moduli, non usa cookie per farlo e non comunica nulla a servizi esterni.</p>
    <div class="table-responsive">
        <table class="table table-sm align-middle">
            <thead class="table-light"><tr><th>Nome</th><th>Tipo</th><th>A cosa serve</th><th>Durata</th></tr></thead>
            <tbody>
                <tr><td class="font-monospace">PHPSESSID</td><td>cookie tecnico</td><td>Mantiene la sessione di navigazione e di accesso</td><td>fino alla chiusura del browser</td></tr>
                <tr><td class="font-monospace">SimpleSAML</td><td>cookie tecnico</td><td>Accesso con SPID, CIE o credenziali Unical (sistema di autenticazione dell'Ateneo)</td><td>fino alla chiusura del browser</td></tr>
                <tr><td class="font-monospace">dibest_uscito</td><td>cookie tecnico</td><td>Ricorda che sei uscito, per non riaccedere in automatico</td><td>30 giorni</td></tr>
                <tr><td class="font-monospace">portale_ricorda</td><td>cookie tecnico</td><td>Solo se scegli «Resta collegato»: riconosce il telefono, così rientri con impronta, volto, PIN o sequenza</td><td>12 mesi, o fino a «Esci» o «Scollega»</td></tr>
                <tr><td class="font-monospace">cookie_dibest_accepted</td><td>memoria locale</td><td>Ricorda che hai chiuso il banner informativo</td><td>finché non la cancelli</td></tr>
                <tr><td class="font-monospace">zoom_dibest, hc_dibest</td><td>memoria locale</td><td>Preferenze di accessibilità: dimensione del testo e alto contrasto</td><td>finché non la cancelli</td></tr>
                <tr><td class="font-monospace">barra_gestore_chiusa, adminTheme</td><td>memoria locale</td><td>Solo per i gestori: barra di gestione ridotta e tema del pannello</td><td>finché non la cancelli</td></tr>
                <tr><td class="font-monospace">assistenza_t</td><td>memoria locale</td><td>Solo per chi scrive all'assistenza senza accesso: ricorda il link personale per ritrovare la propria chat</td><td>finché non la cancelli</td></tr>
                <tr><td>Service worker</td><td>cache del browser</td><td>Rende più veloce il caricamento di stili e icone e mostra una pagina di cortesia offline; non contiene dati personali</td><td>fino all'aggiornamento del portale</td></tr>
            </tbody>
        </table>
    </div>
    <p>Caratteri, stili e librerie del portale sono serviti dai server dell'Ateneo: aprendo le pagine il tuo browser non si collega a servizi di terzi. I collegamenti esterni (per esempio Google Maps o "Aggiungi a Google Calendar") si aprono solo se li scegli; da quel momento vale l'informativa del sito di destinazione.</p>
    <p>Puoi cancellare cookie e memorie locali dalle impostazioni del browser: dovrai solo accedere di nuovo e reimpostare le preferenze.</p>
</div>
<?php require_once 'footer.php'; ?>
