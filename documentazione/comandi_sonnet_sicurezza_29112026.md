# Sicurezza del portale: comandi per Sonnet (29/11/2026)

Nasce dalla revisione di sicurezza di Opus del 29/11/2026: 9 falle (sigle **V1…V9**) e 6 funzionalità nuove (**N1…N6**).

**Metodo** (come per i passi S1-S17):
- **Una sessione Sonnet nuova per ogni passo**, in locale su questa cartella.
- In ogni sessione si incolla prima il **TESTO A**, poi il blocco del passo.
- Alla fine di ogni passo porti il resoconto di Sonnet nella chat di Opus. Opus dà il verdetto e, se serve, aggiunge righe al passo successivo.
- **Niente commit durante i passi.** Alla fine c'è un commit unico con il push, che fai tu. Solo dopo si carica sul server, tutto insieme: prima `mydibest_pp`, poi `mydibest`.
- I passi si fanno in ordine: P1-P4 sono le falle più gravi.

---

## Mappa

| Passo | Cosa | Sigle | Peso |
|-------|------|-------|------|
| **0** | Controlli sul server (tu) | V3, N4 | 15 min |
| **P1** | Niente SVG nei caricamenti + intestazioni di sicurezza su `uploads/` | V1 | piccolo |
| **P2** | Email di massa: controllo dell'area, token di sessione, registro e limite | V2, V8, N3 | medio |
| **P3** | Allegati delle prenotazioni chiusi al web (i link vecchi continuano a funzionare) | V3 | medio |
| **P4** | «Gestore» vale solo per le sue aree (attestati, ricevute, autorizzazioni) | V4 | medio |
| **P5** | Piccole correzioni: tentativi sui codici, CSP senza CDN, `basename`, somme, chiave dei cron | V5, V6, V9 | piccolo |
| **P6** | Sessione che scade dopo 2 ore di inattività | V7 | piccolo |
| **P7** | Prove automatiche di sicurezza + cartelle e segnalazioni CSP nella «Salute del sito» | N1, N6 | medio |
| **P8** | Revisione dei permessi ogni 6 mesi + avviso quando nasce un amministratore | N2 | medio |
| **P9** | Antivirus sui file caricati (ClamAV) | N4 | medio |
| **P10** | Pagina «I miei dati» (diritto di accesso GDPR) | N5 | grande |
| **F** | Giro completo delle prove, messaggio di commit, istruzioni per il server | — | medio |

**Scelte già fatte da Opus** (così Sonnet non si ferma; dimmi se ne vuoi cambiare una):
- **SVG:** non si caricano più da nessuna parte. I loghi SVG già caricati restano e continuano a vedersi.
- **Allegati delle prenotazioni:** gli indirizzi vecchi (`/uploads/allegati_prenotazioni/<file>`) non muoiono: Apache li rimanda alla nuova pagina che controlla chi li apre.
- **Gestore:** vede le ricevute, gli attestati e le autorizzazioni solo delle aree che gestisce (o delle attività per cui è abilitato). L'amministratore vede tutto.
- **Scadenza della sessione:** 2 ore senza fare niente, per tutti. Il controllo automatico dei messaggi (`admin/api_unread.php`, push) non conta come attività, altrimenti la sessione non scadrebbe mai.
- **Email di massa:** al massimo **5 invii al giorno per persona**. Prima di partire chiede conferma con il numero dei destinatari. Ogni invio va nel registro delle operazioni.
- **Revisione dei permessi:** ogni 6 mesi, senza cambiare lo schema (la data sta nelle impostazioni di sistema).
- **Antivirus:** se nel `.env` non c'è `ANTIVIRUS`, non si controlla niente (come oggi). Se c'è e il controllo dice «virus», il file è rifiutato. Se l'antivirus non risponde, il file è accettato e la cosa finisce nel registro degli errori (il portale non deve fermarsi).
- **Nessun cambio di schema in tutto il lavoro.** Se un passo sembra averne bisogno, Sonnet si ferma e chiede.

---

## Passo 0: controlli sul server (li fai tu, prima di P3 e P9)

1. **Allegati con il nome vecchio (V3).** Questi nomi si possono indovinare. Sul server lancia:
   ```bash
   ls /opt/lampp/htdocs/mydibest/uploads/allegati_prenotazioni/ | grep -v -E '^[a-f0-9]{32}\.[a-z0-9]+$' | head -20; ls /opt/lampp/htdocs/mydibest/uploads/allegati_prenotazioni/ | wc -l
   ```
   Incolla l'esito nella chat di Opus.
2. **Il modulo `headers` di Apache serve a P1.** Controlla che ci sia:
   ```bash
   apache2ctl -M 2>/dev/null | grep -E "headers|rewrite"
   ```
3. **ClamAV (N4, per P9).** Se vuoi l'antivirus:
   ```bash
   sudo apt install clamav-daemon && sudo systemctl enable --now clamav-daemon && clamdscan --version
   ```
   Se non lo vuoi installare, salta P9.

---

## TESTO A (da incollare sempre per primo)

```
Lavori sul portale MyDiBEST (PHP 8.2 in locale, 8.4 sul server; MariaDB) nella cartella corrente.
Leggi prima CLAUDE.md, documentazione/nucleo.md e documentazione/comandi_sonnet_sicurezza_29112026.md (la mappa con le scelte già fatte): fai SOLO il passo indicato sotto.

Regole del progetto:
- NESSUN cambio di schema (oggi Migrazioni::VERSIONE = 148). Se il passo sembra averne bisogno, fermati e chiedimi.
- Codice nuovo in src/<Modulo>/ (classi con declare(strict_types=1), dipendenze nel costruttore, registrate nel contenitore come le altre). Pagine nuove col nucleo (CLAUDE.md, «Una pagina nuova»). Non ridefinire funzioni già presenti in functions.php o inc/. Riusa quello che c'è: check_rate_limit / registra_tentativo_fallito / limite_superato, csrf_verify / csrf_field, flash_set, url_base_sito, App\Infrastructure\Storage\Upload, App\Infrastructure\Audit\AuditLog, App\Sistema\ImpostazioniSistemaRepository, App\Sistema\SaluteSito.
- Gli URL vecchi non muoiono mai: un file .php esistente resta dov'è, i link già mandati per email continuano a funzionare.
- La testata del sito non si tocca. Ogni <script> in linea col nonce, nessun onclick= (si usa data-on-*).
- Escape di tutto l'output. Ogni POST con controllo del token e dei permessi lato server, sempre letti dal database e non dalla sessione.
- File PHP senza BOM, fine riga LF: modifica con lo strumento Edit; alla fine git ls-files --eol <file> deve dire w/lf. Sintassi: C:\xampp\php\php.exe -l su ogni file PHP toccato.
- Prove SOLO essenziali e corte: php -l sui file toccati + i test nuovi chiesti dal passo, lanciati da soli (--filter o il singolo file). Niente cartelle intere, niente suite, niente esegui.php se il passo non lo chiede, niente giro «prima/dopo», niente indagini su prove rosse che non riguardano il tuo cambio. Browser solo se il passo lo chiede. Nel resoconto scrivi cosa NON hai lanciato. Una prova rossa che riguarda il tuo cambio non si lascia: o la correggi o mi dici perché.
- MAI git stash (la cartella è su Google Drive). NON fare commit, push o altri comandi git che modificano qualcosa. AGGIUNGI in fondo a documentazione/commit_sicurezza.txt (crealo se manca) un paragrafo con il nome del passo e cosa è cambiato, in italiano, senza righe Co-Authored-By né riferimenti a Claude.
- Se una cosa da fare sul server (Apache, .env, crontab) serve al passo, AGGIUNGILA in fondo a documentazione/istruzioni_aggiornamento_sicurezza.txt (crealo se manca) con il comando esatto.
- Testi per gli utenti in italiano semplice, niente gergo tecnico.
- Se una scelta non è scritta nel passo o nella mappa, fermati e chiedimi; non inventare.

Alla fine scrivimi un resoconto breve: file creati/modificati, cosa fa, prove lanciate ed esito, dubbi aperti, cosa devo provare io nel browser.
```

---

## Passo P1: niente SVG nei caricamenti (V1)

```
PASSO P1: niente SVG nei caricamenti + intestazioni di sicurezza su uploads/.

Il problema: admin/impostazioni_area.php:131 (logo dell'attestato) accetta file .svg e li salva in uploads/, che Apache serve senza la CSP del portale.
Un SVG può contenere JavaScript: chi gestisce UNA area carica un SVG, manda il link diretto a un amministratore e lo script gira nel portale con i permessi dell'amministratore.
Lo stesso in admin/testata.php:163, 170, 176 (logo, logo per il telefono, favicon: solo amministratori).

Da fare:
1. Togli 'svg' e 'image/svg+xml' dagli elenchi ammessi in admin/impostazioni_area.php e admin/testata.php. Cerca in tutto il progetto (escluso tests/) altri caricamenti
   che ammettono svg, html, htm, xhtml, xml o js e toglili; elencameli nel resoconto. Il testo vicino al campo che dice quali formati si possono caricare va aggiornato.
   I loghi SVG già caricati restano nel database e continuano a vedersi: non toccarli.
2. In App\Infrastructure\Storage\Upload::salva rifiuta SEMPRE (qualunque elenco passi il chiamante) le estensioni svg, svgz, html, htm, xhtml, xml, js, php, phtml, phar
   e i tipi MIME image/svg+xml, text/html, application/xhtml+xml, text/xml, application/xml, application/javascript. Una costante VIETATE con un commento che spiega perché.
3. uploads/.htaccess (è nel repository): aggiungi, dentro <IfModule mod_headers.c>:
   - per tutti i file: Header set X-Content-Type-Options "nosniff"
   - per svg, svgz, html, htm, xhtml, xml: Header set Content-Security-Policy "default-src 'none'; style-src 'unsafe-inline'; img-src data:; sandbox"
     e Header set Content-Disposition "attachment"
   NON mettere la CSP sandbox sui PDF e sulle immagini normali (alcuni browser poi non mostrano più i PDF).
   Attenzione: crea_pacchetto.sh esclude uploads/: scrivi in istruzioni_aggiornamento_sicurezza.txt il comando per copiare uploads/.htaccess sul server (in mydibest_pp e in mydibest).
4. Test: in tests/Unit (o nella cartella dove stanno i test di Upload) una prova che Upload::salva rifiuta un file .svg anche se il chiamante ammette 'svg', e uno .html
   rinominato .png (il tipo vero è text/html).
```

---

## Passo P2: email di massa nel pannello iscritti (V2, V8, N3)

```
PASSO P2: email di massa e ricerca utenti in admin/iscritti.php.

Prima tre ritocchi rimasti da P1 (rivisto da Opus):
0a. .gitignore: subito dopo la riga «uploads/*» aggiungi «!uploads/.htaccess», così il file entra nel commit. Non toccare le altre righe (c'è già una modifica dell'utente).
0b. admin/testata.php: il campo favicon deve proporre solo ICO e PNG (accept="image/x-icon,image/vnd.microsoft.icon,image/png,.ico"), come accetta il server.
0c. Upload::VIETATE: aggiungi anche il tipo 'text/javascript'.

I problemi:
a) admin/iscritti.php:9-58 (ajax_action start/process) controlla solo che la persona abbia il ruolo 1 o 2 LETTO DALLA SESSIONE, poi prende p_id e turno_id dalla richiesta.
   Chiunque gestisca una sola area può mandare un'email in HTML, dall'indirizzo del portale, a tutti gli iscritti di QUALUNQUE area.
   Chi è abilitato solo ad alcune attività (non ha il ruolo 2) invece non può usarla neanche nella sua area.
b) Il token CSRF di questo AJAX è un cookie (_ev_csrf) da confrontare con il campo inviato: un altro sito *.unical.it può impostare quel cookie e aggirarlo.
c) admin/iscritti.php:63-74 (ajax_cerca_utenti): stessi controlli deboli, restituisce nome, email e matricola di tutti gli utenti.

Da fare:
1. Permessi presi come fa admin/admin_header.php:18-19 e 111-138: $r = \App\Http\Richiesta::daGlobali(); $ctx = App::get(\App\Portale\Pannello\ContestoPannello::class);
   ATTENZIONE: ContestoPannello::area() ripiega sulla prima area della persona se p_id non è tra le sue. Quindi controlla ESPLICITAMENTE che $ctx->area($r) === (int) p_id chiesto,
   e che $ctx->permessi($r)?->gestisceIscritti() sia vero. Se la persona non gestisce tutta l'area (né amministratore né gestoreArea()), il turno_id deve essere di un'attività
   in permessi->attivitaPermesse(), e con turno_id = 0 i destinatari sono solo quelli delle sue attività (passa il filtro a IscrittiRepository::destinatariEmailMassiva
   come parametro tipizzato list<int>, NON come pezzo di SQL). Risposta «Accesso negato.» (403) altrimenti.
2. Il token: usa il token di sessione (csrf_verify / App\Auth\Csrf) al posto di _ev_csrf, anche nel JavaScript della pagina (riga ~965: _csrfToken). Togli la creazione del cookie
   _ev_csrf (righe ~80-86). Togli la riga del cookie da privacy.php:117.
3. Limite: al massimo 5 invii al giorno per persona (check_rate_limit con chiave 'email_massiva_' . id utente, finestra 86400), controllato su «start».
   Messaggio chiaro se superato.
4. Conferma: prima di partire, la pagina chiede «Stai per scrivere a N persone. Confermi?», con N preso da una chiamata ajax_action=conta (stessi controlli del punto 1),
   usando la conferma unica del portale (assets/js/conferma.js), non window.confirm.
5. Registro: a ogni «start» una riga con AuditLog (chi, area, turno, oggetto, numero di destinatari). Il testo dell'email non va nel registro.
6. ajax_cerca_utenti: stessi controlli del punto 1 sull'area aperta (basta gestisceIscritti() nell'area p_id), permessi letti dal database.
7. Prova via HTTP in strumenti/prove/esegui.php (guarda come sono fatte le altre del pannello): un gestore dell'area A che chiede l'email di massa per l'area B riceve 403
   e non parte niente; lo stesso gestore sull'area A riceve il numero giusto di destinatari. Lancia solo quel file o il gruppo di prove di iscritti.php.
```

---

## Passo P3: allegati delle prenotazioni chiusi al web (V3)

```
PASSO P3: uploads/allegati_prenotazioni/ chiusa al web.

Prima un ritocco rimasto da P2 (rivisto da Opus):
0. Email di massa: oggi N conta le prenotazioni, non le persone, e chi ha due prenotazioni riceve due email uguali. In IscrittiRepository::destinatariEmailMassiva togli i doppioni
   per email (senza distinguere maiuscole e minuscole, tenendo la prima riga), così conteggio e invio coincidono. Aggiorna la prova HTTP di P2 con due prenotazioni della stessa email.

Il problema: i file che gli iscritti caricano nei campi «file» dei moduli di prenotazione (src/Iscrizioni/ServizioPrenotazioni.php:284-308) stanno in
uploads/allegati_prenotazioni/, che NON ha .htaccess: chiunque abbia l'indirizzo li apre, senza accesso e per sempre. Gli indirizzi viaggiano nelle email
(src/Iscrizioni/Vista/RiepilogoPrenotazione.php:59). Ci sono anche file vecchi con il nome prevedibile «allegato_<orario>_<4 cifre>.pdf».

Da fare:
1. Pagina nuova col nucleo: allegato_prenotazione.php?f=<nome del file> (rotta in src/Portale/Instradamento/Rotte.php, guscio, classe in src/Portale/Pagine/ o src/Iscrizioni/).
   - Chi non ha fatto l'accesso va al login e poi torna lì (come le altre pagine protette).
   - Il nome si accetta solo con [A-Za-z0-9_.-]+, senza «..»; il file si cerca SOLO dentro uploads/allegati_prenotazioni/ con realpath (modello: allegato_pratica.php:56-58).
   - La prenotazione si trova cercando 'uploads/allegati_prenotazioni/<nome>' dentro prenotazioni.dati_custom_json (query con parametro).
   - Possono aprirlo: il titolare della prenotazione (utente_id, o email VERIFICATA: UtenteRepository::emailVerificata), un amministratore, chi gestisce gli iscritti
     di quell'area o di quell'attività (stesse regole di Permessi usate dal pannello, lette dal database). A tutti gli altri «File non trovato.» (404, non 403).
   - Intestazioni come in allegato_pratica.php:61-67 (tipo, nosniff, inline solo per pdf/jpg/png).
2. Link: tutti i posti che scrivono o mostrano 'uploads/allegati_prenotazioni/...' (RiepilogoPrenotazione.php, miei_eventi.php:512, il pannello iscritti, l'export) mostrano
   d'ora in poi il link a allegato_prenotazione.php?f=<nome>. Nel database resta salvato il percorso di sempre (non cambiarlo: ServizioCron.php:266 lo usa per la pulizia;
   allarga solo quella regex perché accetti anche i nomi vecchi).
3. I link vecchi non muoiono: un .htaccess in uploads/allegati_prenotazioni/ con
   RewriteEngine On
   RewriteCond %{REQUEST_URI} ^(.*)/uploads/allegati_prenotazioni/([A-Za-z0-9_.-]+)$
   RewriteRule ^ %1/allegato_prenotazione.php?f=%2 [R=302,L]
   RewriteRule ^ - [F]
   (la seconda regola nega tutto il resto). NIENTE «Require all denied»: in Apache il controllo d'accesso viene PRIMA della riscrittura di una cartella, quindi
   fermerebbe anche il rimando dei link vecchi. Il file deve nascere dal codice, perché uploads/ non è nel pacchetto: aggiungi a App\Infrastructure\Storage\Upload un metodo
   cartellaRimandata(string $cartella, string $contenuto) (o simile) chiamato da salvaAllegati prima di salvare; e scrivi in istruzioni_aggiornamento_sicurezza.txt il comando
   per crearlo subito sul server, in mydibest_pp e in mydibest.
4. Prova: integrazione con Richiesta::finta() (modello tests/Integration/Portale/PaginaContattiTest.php): titolare → 200, altro utente → 404, nome con «..» → 404.
   Poi prova a mano con il server PHP integrato o Apache di XAMPP: un indirizzo vecchio /uploads/allegati_prenotazioni/<file> porta alla pagina nuova.
```

---

## Passo P4: «gestore» solo per le sue aree (V4)

```
PASSO P4: il ruolo 2 («gestore») non vale più come staff di tutto il portale.

Il problema: in diversi punti chi ha il ruolo 2 (o 2 tra i gruppi secondari) è trattato come amministratore, mentre nel pannello gestisce solo le sue aree.
In più il ruolo è letto dalla SESSIONE: chi lo perde lo tiene fino al prossimo accesso. Punti trovati:
- src/Attestati/Accesso.php:11-34 (eStaff, puoVedere): usato da stampa_attestato.php, attestati_gruppo.php, autorizzazione_scuola.php (via inc/attestati.php:176)
  → un gestore vede attestati e autorizzazioni delle scuole di QUALUNQUE area, se ha il codice.
- src/Portale/Pagine/PaginaStampaRicevuta.php:53-62 → vede le ricevute di qualunque area e NON ha il limite di tentativi sui codici.
- cerca anche gli altri (grep di «== 2», «=== 2», in_array('2'…) fuori da src/Auth/Permessi.php: src/Portale/Visitatore.php, header.php, middleware.php,
  admin/cerca_personale.php) e dimmi per ciascuno se serve cambiarlo. NON cambiare quelli che decidono solo cosa mostrare nel menu.

Da fare:
1. Una regola unica, in una classe nuova (es. src/Iscrizioni/AccessoPrenotazione.php): «questa persona può vedere questa prenotazione» = titolare (utente_id o email
   VERIFICATA) OPPURE amministratore (Permessi::eAmministratoreDa) OPPURE gestisce gli iscritti dell'area della prenotazione e (gestoreArea() o l'attività è tra
   attivitaPermesse()). La regola esiste già, scritta in P3, in src/Portale/Pagine/PaginaAllegatoPrenotazione.php::puoAprire (PermessiFabbrica::per($utente, $area)):
   spostala nella classe nuova e falla usare anche da lì (sono tre usi veri: allegati, attestati, ricevute). Metodi separati per «titolare» e «staff», perché
   attestati_gruppo.php distingue i due casi.
2. Attestati\Accesso::puoVedere e PaginaStampaRicevuta la usano al posto del ruolo in sessione. Il titolare vede sempre la sua (come oggi).
3. PaginaStampaRicevuta: il limite dei tentativi falliti vale per tutti tranne gli amministratori.
4. attestati_gruppo.php: $is_staff con la stessa regola.
5. Test: aggiorna/aggiungi i test di Attestati\Accesso e di PaginaStampaRicevuta: gestore dell'area A con una prenotazione dell'area B → negato; con una dell'area A → ammesso;
   amministratore → ammesso; titolare → ammesso. Lancia solo quei test (e la cartella tests/Integration/Attestati se servono il database).
```

---

## Passo P5: piccole correzioni (V5, V6, V9)

```
PASSO P5: cinque correzioni piccole, più due rimaste da P4.

Prima i due punti rimasti da P4 (rivisto da Opus):
0a. inc/sistema.php consenti_esecuzione_cron: i ruoli si leggono dalla riga di utenti nel database (UtenteRepository::perId), non da $_SESSION. Il resto non cambia.
    cron_attestati.php resta aperto a [1, 2]: il pulsante in Iscritti anticipa soltanto l'invio che il cron farebbe comunque, alle stesse regole.
0b. admin/cerca_personale.php:9-11: «è amministratore / gestore» dal database (Permessi::eAmministratoreDa e il ruolo della riga di utenti), non dalla sessione.
    Il resto della logica (utente_ha_abilitazioni…) resta com'è.

1. convenzione_precompilata.php:7. Oggi «!$pr || !check_rate_limit(...)» conta i tentativi SOLO quando il codice è giusto: i codici sbagliati si possono provare senza limite.
   Usa limite_superato('convenzione_precompilata', 30, 3600) prima della ricerca, registra_tentativo_fallito('convenzione_precompilata') quando il codice non c'è.
   Controlla le altre pagine pubbliche che accettano un codice (?code=, ?c=, ?t=, ?k=) e dimmi se qualcun'altra ha lo stesso errore; correggi quelle con lo stesso schema.
2. CSP: in config.php togli cdn.jsdelivr.net e cdnjs.cloudflare.com da script-src, style-src e font-src. Da jsdelivr si può caricare qualunque pacchetto: chi riuscisse a inserire
   HTML aggirerebbe la CSP. Le librerie sono già in assets/vendor/. In src/Attestati/Vista/Librerie.php togli il ripiego su CDN (riga ~40) e cerca nel progetto ogni altro
   riferimento a quei due domini fuori da assets/vendor (pagine, viste, CSS con @import, font). Se ne trovi uno con la libreria non presente in locale, fermati e dimmelo.
   Controlla nel browser UNA pagina: un attestato con il QR (è l'unica che usava il ripiego su CDN), console senza violazioni CSP.
3. comunicazione_file.php:29 e didacticus_file.php:52: il nome del file letto dal database ($a['f']) si accetta solo se basename($a['f']) === $a['f'] e rispetta
   /^[A-Za-z0-9_.-]+$/; altrimenti 404.
4. strumenti/crea_pacchetto.sh: SHA256SUMS_pacchetto.txt va dentro inc/ (cartella chiusa al web), non nella radice. I percorsi dentro il file restano relativi alla radice:
   sul server si controlla con «sha256sum -c inc/SHA256SUMS_pacchetto.txt» dalla cartella del portale. Aggiorna i modelli di istruzioni che citano quel file
   (strumenti/modello_istruzioni_*.txt, strumenti/apache_ubuntu, crea_ambiente_prova.sh se lo usano). Togli anche SHA256SUMS_checkin.txt dalla radice del repository se non
   serve più a niente (dimmi prima chi lo usa).
5. Chiave dei cron (src/Sistema/AccessoCron.php): accetta la chiave anche dall'intestazione X-Cron-Key, oltre che da ?key= (che resta, per non rompere il crontab di oggi).
   In istruzioni_aggiornamento_sicurezza.txt scrivi le righe nuove del crontab con curl -H "X-Cron-Key: ..." (la chiave nell'indirizzo finisce nei log di Apache).
Prove: php -l, i test che esistono già per AccessoCron e Librerie.
```

---

## Passo P6: scadenza della sessione (V7)

```
PASSO P6: la sessione scade dopo 2 ore senza attività.

Prima tre punti rimasti da P5 (rivisto da Opus):
0a. stampa_attestato.php: chi non ha fatto l'accesso va al login PRIMA di cercare il codice (come attestati_gruppo.php:8), così senza accesso la risposta non dice più
    se il codice esiste. Dopo l'accesso: limite_superato('stampa_attestato', 30, 3600) prima della ricerca e registra_tentativo_fallito quando il codice non c'è
    (stesso schema di convenzione_precompilata.php). Il link dell'attestato nelle email continua a funzionare (dopo il login si torna lì).
0b. Cancella SHA256SUMS_checkin.txt dalla radice (non lo usa nessuno e finisce leggibile nel pacchetto). Solo il file: niente comandi git.
0c. Solo da elencare, NON correggere: i token dei link personali (convenzione_online ?t=, convenzione_tesi, giustifica ?t=, sondaggio_pratica ?t=, assistenza ?t=,
    form ?c=, verbali, firme…) con quanti byte casuali nascono. Nel resoconto una tabella pagina → generatore → bit casuali; segna quelli sotto 96 bit.

Oggi la sessione resta aperta finché il browser non si chiude: su un PC di laboratorio la persona dopo resta collegata.

Da fare:
1. Una guardia inc/scadenza_sessione.php come inc/simulazione_guardia.php (caricata da config.php subito dopo session_start, prima della guardia della simulazione),
   che chiama la logica pura del punto 4 (una classe piccola in src/Auth/, l'autoload è già attivo a quel punto):
   - chiave $_SESSION['ultima_attivita']; se ci sono utente_id e ultima_attivita è più vecchia di 7200 secondi: svuota le chiavi d'identità (le stesse di
     SimulazioneAccesso::CHIAVI_IDENTITA, più 'simula' e 'accesso_sso_loggato'), session_regenerate_id(true), e imposta il cookie «uscito» come fa esci.php
     (COOKIE_USCITO), così l'accesso automatico SSO non riapre subito la sessione. La persona rientra con «Accedi».
   - a ogni richiesta aggiorna ultima_attivita, TRANNE gli script di controllo automatico: admin/api_unread.php, admin/push_ajax.php e push_persona_ajax.php
     quando chiamati in GET, admin/assistenza_ajax.php e assistenza_ajax.php quando l'azione è solo di lettura (controlla quali sono) e csp_report.php.
     Elenco in una costante con un commento.
   - la durata in una costante (7200), niente opzione nel .env.
2. Alla scadenza la pagina successiva mostra un avviso semplice («Per sicurezza sei uscito dopo 2 ore senza attività. Accedi di nuovo.») con flash_set.
3. Le pagine con il link personale (verbali.php, convenzione_online.php, convenzione_tesi.php…) hanno già le loro regole: non cambiarle.
4. Test unitario della guardia (estrai la logica pura in una funzione o classe che riceve $_SESSION, ora e nome dello script e restituisce cosa fare):
   2h e 1 secondo → scaduta; 1h59 → no; api_unread.php non aggiorna l'ora.
```

---

## Passo P7: prove di sicurezza e «Salute del sito» (N1, N6)

```
PASSO P7: prove automatiche che fermano le falle di P1-P3 se tornano, e due controlli nuovi nella «Salute del sito».

Prima due correzioni a P6 (rivisto da Opus):
0a. Rientro senza password: alla scadenza la sessione SimpleSAML resta viva, e saml_login.php farebbe rientrare la persona di prima senza password. Quindi alla scadenza
    la guardia (inc/scadenza_sessione.php), dopo aver tolto l'identità, fa l'uscita completa passando da esci.php, che chiude anche la sessione SAML (SLO):
    - richiesta normale (GET o POST di una pagina): Location verso <radice del portale>/esci.php?scaduta=1 ed exit. La radice si calcola come $_csp_radice in config.php
      (anche dalle pagine di admin/). Un POST non va ripetuto: si perde, ed è giusto così dopo 2 ore.
    - richiesta AJAX o JSON (X-Requested-With, o Accept con json, come in inc/simulazione_guardia.php): 401 con {"ok":false,"errore":"Sessione scaduta: ricarica la pagina."}.
    - esci.php con ?scaduta=1 passa il parametro all'indirizzo di ritorno (logout-success.php?scaduta=1, anche nel caso senza SimpleSAML). logout-success.php con
      ?scaduta=1 mostra in cima l'avviso «Per sicurezza sei uscito dopo 2 ore senza attività. Accedi di nuovo.». Il parametro è solo un sì/no: nessun testo dall'indirizzo.
0b. Togli le righe aggiunte in header.php (la testata non si tocca) e il flash dell'avviso nella guardia: l'avviso ora lo dà logout-success.php.
    Aggiorna il test di ScadenzaSessione se serve e prova a mano in locale: sessione invecchiata → si arriva a logout-success.php con l'avviso.

1. Prova PHPUnit nuova (tests/Unit/Sicurezza/ o dove stanno le prove che leggono i sorgenti, es. NucleoSenzaPortaleTest) che legge i file PHP del progetto (esclusi tests/,
   strumenti/, protocollo/, documentazione/) e fallisce se:
   a) una chiamata a secure_upload(...) o ->salva(... ) ha 'svg' o 'html' tra le estensioni ammesse;
   b) un file in admin/ legge $_POST['p_id'] o $_GET['p_id'] dentro un blocco AJAX (ajax_action, ajax_*) senza passare da ContestoPannello o Permessi (controllo semplice sul testo:
      va bene anche un elenco di eccezioni scritto nel test con il motivo);
   c) config.php ha cdn.jsdelivr.net o cdnjs.cloudflare.com nella CSP.
2. src/Sistema/SaluteSito.php (pagina Sistema del pannello): controllo «Cartelle dei file privati». Ogni cartella in ControlloSito::CARTELLE_SUL_NAS più comunicazioni,
   didacticus, sos, forms, pubblicazioni, protocollo_file deve avere il suo .htaccess (quella di P3 con la riscrittura). Semaforo rosso con l'elenco di quelle senza.
3. Segnalazioni CSP: csp_report.php oggi scrive solo nel registro degli errori. In più scrive una riga in cache/csp_segnalazioni.log (cache/ è chiusa al web), con al massimo
   1000 righe (le più vecchie si tolgono), e ha un limite per indirizzo (check_rate_limit 'csp_report', 60, 3600). SaluteSito mostra quante segnalazioni nelle ultime 24 ore
   e le 5 regole violate più spesso, con la pagina che le ha causate. Giallo sopra le 20 al giorno.
4. Test: la prova del punto 1 deve passare sul codice di oggi (dopo P1-P5); prova unitaria del conteggio delle segnalazioni da un file di esempio.
```

---

## Passo P8: revisione dei permessi (N2)

```
PASSO P8: revisione dei permessi ogni 6 mesi e avviso quando nasce un amministratore.

Prima tre punti rimasti da P7 (rivisto da Opus):
0a. Durata delle sessioni PHP: se PHP cancella la sessione prima delle 2 ore (session.gc_maxlifetime di solito 1440 s), la guardia di P6 non scatta mai.
    In inc/ambiente.php (lo caricano per primi config.php ed esci.php), se la sessione non è ancora aperta: ini_set('session.gc_maxlifetime', '28800') (8 ore), con un
    commento che spiega il legame con ScadenzaSessione (la durata delle sessioni deve restare più lunga della scadenza per inattività). Controlla che gli altri
    session_start() del progetto (sono 11, fuori da tests/ e strumenti/) passino da inc/ambiente.php; elenca nel resoconto quelli che non ci passano, senza cambiarli.
    In istruzioni_aggiornamento_sicurezza.txt aggiungi il controllo sul server:
    grep -nE "^\s*session\.(gc_maxlifetime|gc_probability|gc_divisor|save_path)" /opt/php84/etc/php.ini
    con la nota: se save_path è condiviso con altre applicazioni che hanno un gc_maxlifetime più corto, le sessioni si possono perdere lo stesso: va detto a Opus.
0b. tests/Unit/Sicurezza/SorgentiSicureTest.php impiega 48 secondi: troppo (l'utente vuole prove corte). Portalo sotto i 5 secondi: leggi ogni file una volta sola,
    cerca prima con strpos le parole che interessano (secure_upload, ->salva(, ajax_) e analizza solo i file che le contengono; per la regola b) solo admin/*.php.
    Deve continuare a vedere le falle rimesse in memoria come ora.
0c. SaluteSito, «Cartelle dei file privati»: aggiungi uploads/firme_conservate all'elenco.

Niente cambio di schema: la data dell'ultima revisione sta in App\Sistema\ImpostazioniSistemaRepository (chiave 'revisione_permessi_il').

1. Avviso: quando in admin/utenti.php (o dovunque si assegnino i ruoli: cercalo) una persona diventa amministratore (ruolo 1 principale o tra i secondari) o lo smette,
   email a tutti gli amministratori (modello nuovo nel catalogo delle email, src/Email/CatalogoSistema.php, come gli altri) con chi l'ha fatto e quando, e riga in AuditLog.
2. Pagina del pannello «Revisione dei permessi» dentro Sistema (solo amministratori; nucleo, PermessiPagine): una tabella con tutte le persone che hanno qualcosa in più
   di un utente normale (amministratori, gestori, abilitazioni ad aree/attività/moduli, uffici, referenti), cosa possono fare, da quando, ultimo accesso (log_accessi).
   Per ogni riga: «Confermo» (niente da fare) o «Togli» (con la conferma unica, poi riga in AuditLog). In fondo «Revisione finita» salva la data.
   Esportabile in Excel/PDF/CSV come le altre tabelle (TabellaEsportabile).
3. Promemoria: cron_background.php, una volta al giorno, se l'ultima revisione è più vecchia di 182 giorni manda UNA email agli amministratori (non più di una ogni 7 giorni).
   Nella «Salute del sito» semaforo giallo «Revisione dei permessi da fare».
4. Chi non accede da più di 12 mesi ed ha permessi in più: evidenziato in giallo nella tabella.
5. Test: integrazione della raccolta dei permessi (un gestore, un abilitato, un amministratore compaiono; un utente normale no) e del promemoria (182 giorni → email; 100 → no).
```

---

## Passo P9: antivirus sui file caricati (N4); solo se al passo 0 hai installato ClamAV

```
PASSO P9: controllo antivirus dei file caricati.

Prima due ritocchi a P8 (rivisto da Opus):
0a. Revisione dei permessi: aggiungi alla pagina anche referenti di eventi e progetti, proprietari e co-gestori dei moduli MyForms, link con password ai verbali
    (con la scadenza; «Togli» = disattiva il link, come fa già il pannello della Didattica) e sostituzioni a tempo (con la fine). Restano fuori gli elenchi di sola
    notifica e gli incarichi di tutorato (non sono permessi). Per ogni tipo nuovo, «Togli» usa i metodi che esistono già: se per uno non c'è, mostralo senza «Togli» e dimmelo.
0b. Primo giro del cron: se non risulta nessuna revisione, il cron NON manda il promemoria. Scrive nel registro una riga «Revisione dei permessi: inizio del conteggio»
    e da lì contano i 182 giorni. Aggiorna il test del promemoria con questo caso.
I «Confermo» che restano solo nella sessione, e «Revisione finita» premibile sempre: vanno bene così.

1. Classe nuova src/Infrastructure/Sicurezza/Antivirus.php: se nel .env c'è ANTIVIRUS=<percorso di clamdscan> controlla il file con proc_open (argomenti in un array,
   niente shell: [<valore di ANTIVIRUS>, '--no-summary', '--fdpass', $percorso]). Attenzione: inc/sistema.php crea Upload con «new Upload()» (secure_upload):
   l'antivirus entra come parametro facoltativo del costruttore, e la facciata lo prende dal contenitore. Esito: pulito (codice 0), infetto (codice 1), non disponibile (altro, o timeout 30 s, o ANTIVIRUS vuoto).
2. App\Infrastructure\Storage\Upload::salva la chiama sul file temporaneo PRIMA di spostarlo: infetto → rifiutato (null) e riga nel registro degli errori «[Antivirus] ...»
   con nome del campo e IP, mai il contenuto; non disponibile → accettato e riga nel registro solo se ANTIVIRUS è impostato.
   Controlla che anche i caricamenti che NON passano da Upload::salva (file_get_contents($_FILES[...]) in admin/convenzioni_tesi.php, admin/didattica_pratiche.php,
   admin/didattica_sedute.php e simili: cercali) usino lo stesso controllo.
3. Chi carica un file infetto vede «Il file non è stato accettato: il controllo antivirus ha trovato un problema.».
4. SaluteSito: semaforo «Antivirus» (verde se risponde, giallo se ANTIVIRUS non è impostato, rosso se impostato ma non risponde).
5. In istruzioni_aggiornamento_sicurezza.txt: la riga ANTIVIRUS=/usr/bin/clamdscan da aggiungere ai due .env e il comando per dare all'utente di Apache il permesso
   di usare clamd (gruppo clamav o --fdpass).
6. Test con un finto antivirus (interfaccia o callable nel costruttore): infetto → rifiutato; non disponibile → accettato. Il file di prova EICAR NON va nel repository.
```

---

## Passo P10: pagina «I miei dati» (N5)

```
PASSO P10: «I miei dati», il diritto di accesso del GDPR (art. 15) per chi ha fatto l'accesso.

Prima un ritocco (rivisto da Opus): src/Iscritti/Vista/EsportaIscritti.php è stato toccato in P3 e nella cartella di lavoro ha le righe CRLF: riportalo a LF senza
cambiare il contenuto (git ls-files --eol deve dire w/lf).

1. Pagina nuova col nucleo i_miei_dati.php (rotta, guscio, classe in src/Portale/Pagine/, vista in viste/). Una voce nell'area personale (tessera o menu del profilo:
   guarda come sono fatte le altre) e un link dalla pagina privacy.php.
2. Mostra, per sezioni, i dati che il portale ha sulla persona: profilo (utenti), prenotazioni (per utente_id o email VERIFICATA), presenze e attestati, pratiche della didattica,
   risposte ai moduli MyForms non anonimi, richieste di pubblicazione, conversazioni dell'assistenza, segnalazioni SOS, incarichi di tutorato, accessi degli ultimi 12 mesi
   (log_accessi). Per ognuna: quanti elementi, il link alla pagina dove si vedono già (se c'è) e per quanto tempo si conservano (prendi i tempi dalla pagina privacy.php e
   dalle costanti di conservazione che esistono già, es. MESI_CONSERVAZIONE_STUDENTI; se un tempo non è scritto da nessuna parte, scrivi «fino alla richiesta di cancellazione»
   e dimmelo nel resoconto).
3. «Scarica i miei dati»: un file JSON (e un PDF di riepilogo con App\Infrastructure\Pdf) con tutto quello che c'è nelle sezioni, SENZA i dati di altre persone
   (es. nelle conversazioni solo i messaggi, senza le note interne degli operatori; nelle prenotazioni di gruppo senza i nomi degli altri partecipanti).
   Limite: 5 scaricamenti al giorno per persona (LimiteRichieste senza IP, chiave con l'id utente, come l'email di massa in P2). Riga in AuditLog.
4. Sotto: «Vuoi correggere o cancellare dei dati?» con il contatto del Dipartimento preso dalla configurazione (niente indirizzi scritti nel codice).
5. Durante «Entra come…» la pagina si vede ma lo scaricamento è bloccato (la guardia lo fa già per i POST: usa un POST).
6. Prova con Richiesta::finta(): la persona vede le sue prenotazioni e non quelle di un'altra con la stessa email NON verificata; il JSON non contiene i campi interni.
```

---

## Passo F: verifiche finali

```
PASSO F: giro completo delle prove e preparazione del commit (niente commit).

Prima un ritocco a P10 (rivisto da Opus):
0. privacy.php:16 con CONSERVAZIONE_ASSISTENZA_MESI=0 dice «12 mesi», ma il cron con 0 non cancella mai le chat. Allinea SOLO l'informativa al comportamento vero:
   con 0 deve dire che le conversazioni si conservano fino alla richiesta di cancellazione (stessa frase della pagina «I miei dati»). NON cambiare il cron: cancellare
   dati è una scelta dell'utente.

1. Un solo giro, il più corto che copre il lavoro (l'utente non vuole prove lunghe): MariaDB di XAMPP accesa (CLAUDE.md), poi
   - php -d extension=zip phpunit-9.6.phar --bootstrap bootstrap.php --no-configuration tests/Unit
   - tests/Integration SOLO nelle cartelle toccate dai passi (Attestati, Auth, Iscritti, Iscrizioni, Portale, Sistema, Infrastructure e quelle nuove), una alla volta
     (Portale da sola dura circa 11 minuti: lanciala in background e intanto fai i punti 2-4)
   - php strumenti/avanzamento_nucleo.php --controlla (rotte e gusci delle pagine nuove)
   - esegui.php solo per le prove di iscritti.php aggiunte in P2 (se il file permette di lanciarne un gruppo; altrimenti salta e dimmelo)
   Ogni rossa: correggila o spiega perché non dipende da questo lavoro (confronta con HEAD usando git worktree add --detach <cartella fuori da Drive> HEAD, MAI git stash).
   Nel resoconto scrivi cosa NON è stato lanciato.
2. git ls-files --eol su tutti i file toccati: tutti w/lf.
3. documentazione/commit_sicurezza.txt: oggi ha solo i paragrafi di P1, P7, P9 (e quelli dei passi dopo): aggiungi quelli mancanti di P2, P3, P4, P5, P6, P8
   (prendili da questo file e dal codice cambiato, git diff). Poi rileggilo e scrivi in cima il messaggio di commit (titolo breve in italiano + elenco), senza Co-Authored-By né riferimenti a Claude.
4. documentazione/istruzioni_aggiornamento_sicurezza.txt: in ordine, cosa fare sul server (prima mydibest_pp, poi mydibest): pacchetto, uploads/.htaccess,
   .htaccess di allegati_prenotazioni e delle altre cartelle private (firme_conservate, forms, convenzioni_tesi…), nuovo crea_ambiente_prova.sh, .env (ANTIVIRUS),
   crontab con X-Cron-Key, controllo con sha256sum -c inc/SHA256SUMS_pacchetto.txt, controllo di session.gc_maxlifetime, la migrazione 149 che parte da sola, e dopo:
   cosa guardare nella «Salute del sito» (cartelle private, antivirus, CSP, revisione dei permessi), la prova del rientro su mydibest_pp (fermo più di 2 ore → «Accedi» deve
   chiedere la password), il file EICAR sulla copia di prova. In fondo una nota per l'utente: chi ha il ruolo 2 senza aree assegnate non vede più ricevute, attestati
   ed elenchi delle altre aree. Riordina tutto il file in questo ordine, togliendo le ripetizioni.
5. Resoconto: numeri delle prove (verdi / rosse / saltate), file cambiati, cosa devo provare io nel browser.
```
