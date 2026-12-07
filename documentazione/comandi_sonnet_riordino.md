# Riordino della radice: i comandi per Sonnet, un passo alla volta

Piano: `documentazione/piano_riordino_radice.md` (approvato il 06/12/2026). Metodo: Sonnet esegue **un solo passo**, scrive il
resoconto e si ferma; l'utente lo porta alla chat di revisione (Opus), che approva o chiede correzioni e poi dà il passo dopo.

## Regole comuni (valgono per ogni passo)

- Leggi `CLAUDE.md` e `documentazione/piano_riordino_radice.md` prima di cominciare. Fai **solo** il passo indicato.
- **Mai `git stash`** (la cartella è su Google Drive). **Niente commit**: il commit lo decide l'utente alla fine.
- Niente dipendenze nuove. Commenti e messaggi in italiano, come il resto del codice.
- **Prove essenziali**: solo quelle scritte nel passo. Niente suite intera prima del passo R6, niente giri ripetuti. Se una prova
  è rossa, o la correggi o spieghi perché nel resoconto: mai lasciarla «per dopo».
- File riscritti da uno script e più grandi di 32 KB: prima di dire «fatto», confronta `git hash-object <file>` con l'hash
  calcolato in Python sui byte del file. Se non coincidono, Git sta leggendo una copia vecchia da Drive: riprova e segnalalo.
- Se qualcosa nel piano non torna con il codice, **non inventare**: fermati e scrivilo nel resoconto come domanda.

### Formato del resoconto (alla fine di ogni passo)

```
PASSO Rn — resoconto
1. File creati / modificati / spostati (con una riga ciascuno su cosa cambia)
2. Prove lanciate: comando esatto → esito (verdi/rosse/saltate, con numeri)
3. Differenze dal piano e perché
4. Domande aperte per la revisione
```

Poi fermati e non cominciare il passo successivo.

---

## R0 — Inventario (nessuna modifica al codice)

```
Leggi le «Regole comuni» in documentazione/comandi_sonnet_riordino.md e il piano documentazione/piano_riordino_radice.md.
Esegui SOLO il passo R0 (Inventario). Non modificare nessun file del portale.

1. Crea strumenti/riordino/inventario.php (CLI, php strumenti/riordino/inventario.php). Per ogni .php della radice scrive una riga
   in strumenti/riordino/elenco.txt, separata da tabulazioni:
   nome | tipo (pagina / parziale / resta) | guscio (sì se contiene serviFile) | usa __DIR__ | usa __FILE__ o dirname(__FILE__) |
   usa PHP_SELF/SCRIPT_NAME/SCRIPT_FILENAME | incluso da (elenco dei file che lo includono con require/include, cercando in radice,
   admin/, inc/, src/, viste/, tests/, strumenti/)
   - «resta» = i 13 file della tabella «Cosa resta nella radice» del piano (index, config, functions, header, footer, middleware,
     master_template, master_archivio, nucleo, cron_attestati, cron_background, install; ingresso.php non esiste ancora).
   - «parziale» = un file che non è nella lista «resta» ma che qualche altro file include: va segnalato, NON spostato alla cieca.
   - «pagina» = tutto il resto.
   In fondo all'elenco: i totali per tipo.
2. Cerca a parte e scrivi in fondo a elenco.txt, sezione «DA CONTROLLARE»:
   - i punti di tests/ e strumenti/prove/ che puntano a un .php della radice per percorso (almeno RegolaNucleoTest.php,
     MezzoRitiroRiconsegnaTest.php, DiarioTratteTest.php, esegui.php, oop/pagine_nucleo.php), con file:riga;
   - le pagine che leggono o scrivono file con percorsi relativi non legati a __DIR__ (es. 'uploads/…', fopen('cache/…'));
   - gli slug di area (tabella delle aree nel database locale, se acceso) che coincidono col nome di una pagina.
3. Scrivi nel resoconto i comandi da dare sul server per verificare i cron (crontab -l di root e di daemon/www-data, grep dei .php
   della radice in /etc/cron*): NON lanciarli, li darà l'utente.

Prova essenziale: php -l strumenti/riordino/inventario.php e un giro dello script. Confronta i totali con il piano (circa 117 pagine
piene + 15 gusci, 13 che restano): se non tornano, spiega la differenza.
Alla fine il resoconto nel formato delle Regole comuni, poi fermati.
```

---

## R1 — Lo script di confronto «prima/dopo»

```
Leggi le «Regole comuni» in documentazione/comandi_sonnet_riordino.md e il piano. Esegui SOLO il passo R1.

0. Revisione di R0 approvata: area.php, calendario_area.php e accesso_richiesto.php RESTANO nella radice (motivi nella tabella
   «Cosa resta nella radice» del piano). Aggiorna la lista «resta» di strumenti/riordino/inventario.php e rigenera elenco.txt:
   deve dare 118 pagine (103 + 15 gusci), 0 parziali, 15 che restano.
1. Crea strumenti/riordino/confronta.php (CLI). Per ogni nome di tipo «pagina» in strumenti/riordino/elenco.txt chiama, sul server
   locale (strumenti/locale/avvia.sh, http://127.0.0.1:8080/mydibest/), due indirizzi: /<nome>.php e /<nome> (senza estensione),
   da ospite, senza seguire i rimandi. Registra per ciascuno: codice HTTP, Location (senza la query di ritorno se contiene token),
   Content-Type e un'impronta del corpo con le parti variabili mascherate (nonce, token CSRF, data/ora, id di sessione).
   Aggiungi i casi di controllo: /pagine/agenda.php (oggi 404, dopo 403), /ingresso.php, /un_nome_che_non_esiste.php (va ad area.php),
   /assets/ (una risorsa vera), /admin/ , e GLI INDIRIZZI DELLE AREE: per ogni slug della tabella delle aree del database locale
   /<slug> e /<slug>.php (sono il punto fragile trovato in R0: devono continuare ad arrivare ad area.php), più /agenda e
   /orientamento, che includono area.php.
   Scrive il risultato in un file JSON passato come argomento: php strumenti/riordino/confronta.php --salva prima.json
   e con --confronta prima.json stampa SOLO le differenze ed esce con 1 se ce ne sono.
2. Il file di «prima» va in C:/Temp/riordino/prima.json (fuori da Drive e fuori dal repository).

Prova essenziale: due giri di --salva su HEAD così com'è, poi --confronta tra i due: zero differenze (se ce ne sono, la maschera è
incompleta: correggila). Un giro deve durare al massimo un paio di minuti; se è più lento, dimmelo.
Alla fine il resoconto, poi fermati.
```

---

## R2 — `ingresso.php`, la regola e il router, con zero pagine spostate

```
Leggi le «Regole comuni» in documentazione/comandi_sonnet_riordino.md e il piano (sezioni «Come funziona, in concreto» e R2).
Esegui SOLO il passo R2. Nessuna pagina va ancora spostata: pagine/ resta vuota (con un .htaccess «Require all denied»).

0. PRIMA di toccare qualsiasi cosa, una seconda fotografia «da utente collegato»: aggiungi a confronta.php l'opzione --accesso
   (entra con l'accesso di prova /__accesso del router locale, come amministratore, e riusa il cookie). In questa modalità NON si
   confronta l'impronta del corpo (troppe parti variabili): si registrano solo codice, Location, Content-Type e se il corpo contiene
   «Fatal error», «Warning:», «Notice:», «Deprecated:» o «Uncaught». Salva C:/Temp/riordino/prima_accesso.json e verifica con un
   secondo giro che dia 0 differenze. Serve a R3: da ospite 102 pagine rispondono solo «vai al login», quindi senza questa
   fotografia non vedremmo un require rotto.
1. ingresso.php nella radice, come descritto nel piano (circa 20 righe, commento d'intestazione nello stile di nucleo.php):
   nome dall'indirizzo (REQUEST_URI senza query, senza .php), controllo [a-zA-Z0-9_-]+ e is_file(pagine/<nome>.php), altrimenti 404
   semplice (text/plain, come nucleo.php: niente config né database). 404 anche se il percorso dell'indirizzo contiene «ingresso.php»
   (chiamata diretta, compreso /ingresso.php/agenda.php con PATH_INFO): ingresso.php si raggiunge solo tramite la riscrittura.
   chdir(__DIR__); SCRIPT_NAME e PHP_SELF = cartella del portale + '/<nome>.php'; SCRIPT_FILENAME = file vero in pagine/;
   require della pagina.
2. .htaccess: la regola «2. LE PAGINE IN pagine/» del piano, dopo la regola 1 e prima della 3, con un commento come le altre.
3. strumenti/locale/router.php: la stessa logica, prima del ramo nucleo.php e del ramo area.php; /pagine/… dà 403.
4. App\Core\Sito::cartellaDaScript(): togli il pezzo «/pagine» dal percorso del file prima del confronto con SCRIPT_NAME.
   Prova unitaria nuova in tests/Unit (cerca dove sono già le prove di Sito; se non ci sono, crea SitoCartellaTest.php).
5. Prova unitaria della regola, sul modello di tests/Unit/Portale/Instradamento/RegolaNucleoTest.php: legge il .htaccess e
   verifica la regola nuova (pagina → ingresso.php; assets/, admin/, nomi con / → no; pagine/x.php → 403).

Prove essenziali:
- php -l sui file toccati;
- le due prove unitarie nuove + RegolaNucleoTest (solo quei file, non tutta tests/Unit);
- prova di ingresso.php: nome non valido → 404, «../» → 404, pagina che non c'è → 404, /ingresso.php e /ingresso.php/agenda.php → 404
  (con una pagina finta messa per un attimo in pagine/ e poi tolta: pagine/ deve restare vuota alla fine);
- php strumenti/riordino/confronta.php --confronta C:/Temp/riordino/prima.json → differenze ammesse SOLO:
  /pagine/agenda.php (404 → 403) e /ingresso.php (resta 404, cambiano corpo e Content-Type). Qualunque altra va spiegata o corretta;
- php strumenti/riordino/confronta.php --accesso --confronta C:/Temp/riordino/prima_accesso.json → stesse due sole differenze.
Non toccare avvia.sh: i 2-3 minuti a giro vanno bene.
Alla fine il resoconto, poi fermati.
```

---

## R3 — Lo spostamento

```
Leggi le «Regole comuni» in documentazione/comandi_sonnet_riordino.md e il piano (R3). Esegui SOLO il passo R3.

PRIMA DI TUTTO: git status --short. Se ci sono file .php della radice modificati e non committati (lavoro di un'altra sessione,
es. risorse_responsabile.php), FERMATI e dillo: lo spostamento si fa solo con la radice pulita, altrimenti git mv e le modifiche
dell'altra sessione si pestano i piedi.

1. strumenti/riordino/sposta.php (CLI, rilanciabile: se un file è già in pagine/ non fa niente) che legge strumenti/riordino/elenco.txt
   e per ogni riga di tipo «pagina»:
   a. git mv <nome>.php pagine/<nome>.php
   b. nella pagina spostata: __DIR__ . '/…' → dirname(__DIR__) . '/…' e dirname(__FILE__) → dirname(__DIR__) (attenzione ai casi
      in cui __DIR__ serve per davvero alla cartella della pagina: segnalali, non cambiarli alla cieca);
   c. in src/Portale/Instradamento/Rotte.php la colonna del file dei gusci spostati diventa 'pagine/<nome>.php';
   d. i file elencati come «incluso da» in elenco.txt che includono una pagina spostata: percorso corretto.
   Le righe di tipo «parziale» NON si spostano: elencale nel resoconto con la tua proposta.
   Stampa un riepilogo (spostati, file riscritti, sostituzioni per file).
2. Aggiorna i punti «DA CONTROLLARE» di tests/ e strumenti/prove/ trovati in R0 perché puntino a pagine/ (ricontrolla i numeri di
   riga, possono essere cambiati): MezzoRitiroRiconsegnaTest.php:394, DiarioTratteTest.php:339, SchedaPrenotazioneTest.php:282,
   esegui.php:165, VistaTest.php:899/904, il foreach di PaginaRichiestaRisorsaTest su richiesta_risorsa/richiesta_allegato.
   Lancia SOLO questi test toccati (e RotteTest), non le cartelle intere.
   Nelle pagine spostate: __FILE__ resta com'è (gusci e privacy.php:17); agenda.php:8 e orientamento.php:8 diventano
   dirname(__DIR__) . '/area.php' (area.php resta nella radice).
3. Controllo hash-object/Python sui file riscritti più grandi di 32 KB (Regole comuni).

Prove essenziali:
- php -l su ogni file toccato (con un ciclo, stampando solo gli errori);
- php strumenti/avanzamento_nucleo.php --controlla (se segnala gusci mancanti perché cerca nella radice, annotalo: si sistema in R4);
- php strumenti/riordino/confronta.php --confronta C:/Temp/riordino/prima.json e lo stesso con --accesso su prima_accesso.json
  → solo le due differenze ammesse in R2 (nessun «Fatal error»/«Warning:» nuovo da collegato). risorse_responsabile.php dà 500
  da amministratore già nella fotografia di «prima»: è un difetto a parte, non correggerlo qui; per quella pagina controlla a mano
  che dopo lo spostamento il 500 sia lo stesso (stesso messaggio nel registro degli errori del server locale), non uno nuovo.
Alla fine il resoconto (con il numero esatto di file spostati e la radice che resta: ls *.php), poi fermati.
```

---

## R3b — Correzioni dalla revisione di R3

```
Leggi le «Regole comuni» in documentazione/comandi_sonnet_riordino.md e il piano (tabella «Cosa resta nella radice», aggiornata).
Revisione di R3: approvato, con queste correzioni. Esegui SOLO questo passo.

1. sitemap.php e robots.php RESTANO nella radice (sono destinazioni di riscritture interne, come area.php): aggiungili alla lista
   «resta» di inventario.php con il motivo, rigenera elenco.txt (116 pagine, 18 che restano), riportali indietro con git mv e annulla
   la riga 9 di strumenti/prove/oop/indicizzazione_e_chiusure.php. Se usano __DIR__ cambiato da sposta.php, rimettilo com'era.
2. Due controlli «esiste una pagina con questo nome?» guardano solo la radice: devono guardare anche pagine/.
   - admin/nuova_area.php (riga ~62): uno slug d'area uguale al nome di una pagina in pagine/ va rifiutato come oggi.
   - src/Risorse/LibreBooking/ImportaLibreBooking.php (riga ~273): stessa cosa per lo slug «occupato».
   Senza questo si potrebbe creare l'area «contatti»: /contatti andrebbe sempre alla pagina e l'area non si aprirebbe mai.
   Una prova mirata: se c'è già un test di nuova_area o di ImportaLibreBooking sullo slug occupato, aggiungi il caso di una pagina in
   pagine/; altrimenti una prova in strumenti/prove/oop/ (nuova_area con slug «contatti» → rifiutato).
3. strumenti/riordino/confronta.php: aggiungi /sitemap.xml e /robots.txt ai casi di controllo. Il router locale non li gestisce:
   aggiungi a strumenti/locale/router.php le stesse due riscritture del .htaccess (righe 55-56), così le prove le vedono.
   Poiché «prima» non li conteneva, registra il loro esito con HEAD (worktree C:/Temp/mydibest_prima, come nelle Regole comuni)
   oppure controlla a mano che rispondano 200 con il Content-Type giusto, e scrivilo nel resoconto.
4. testIGusciPubbliciStannoInPagine resta. Rotta::indirizzi() che non contiene più «contatti.php»: va bene così, niente alias
   (l'indirizzo vecchio lo serve ingresso.php → serviFile; src/Http non deve conoscere pagine/).

Prove essenziali: php -l sui file toccati; la prova del punto 2; inventario.php (116/18); confronta.php --confronta su prima.json
→ solo le due differenze ammesse; /sitemap.xml e /robots.txt → 200.
Alla fine il resoconto, poi fermati.
```

---

## R4 — Strumenti, pacchetto e documentazione

```
Leggi le «Regole comuni» in documentazione/comandi_sonnet_riordino.md e il piano (R4). Esegui SOLO il passo R4.

1. strumenti/avanzamento_nucleo.php: «pagine» = pagine/*.php + admin/*.php (primo livello); --controlla di nuovo verde.
   Aggiorna anche strumenti/prove/apache_nucleo.sh: alla riga ~41 crea copie finte dei gusci nella radice (trovato in R0),
   devono andare in pagine/.
2. strumenti/riordino/file_tolti.txt: l'elenco dei file non più nella radice (le 116 pagine di elenco.txt, NON sitemap.php e
   robots.php), uno per riga, generato dall'elenco e non a mano.
3. strumenti/crea_pacchetto.sh: file_tolti.txt entra nel pacchetto.
4. strumenti/crea_ambiente_prova.sh, comando aggiorna-codice: dopo l'estrazione del pacchetto cancella dalla radice della copia i file
   elencati in strumenti/riordino/file_tolti.txt (solo nomi semplici *.php, mai percorsi con / o ..; stampa cosa cancella).
5. strumenti/modello_istruzioni_aggiornamento.txt: aggiungi il comando per la produzione che, dopo il backup e l'estrazione, cancella
   gli stessi file (con un controllo che rifiuta nomi con / o ..).
6. CLAUDE.md: «Gli URL vecchi non muoiono mai … un file .php esistente resta dov'è» → «un indirizzo esistente risponde sempre, dal file
   della radice o da pagine/ (ingresso.php)»; nel punto 2 di «Una pagina nuova» il guscio va in pagine/file.php e la Rotta ha
   'pagine/file.php'. Stesse correzioni in documentazione/nucleo.md. Aggiungi in CLAUDE.md, in «Cosa NON si fa», una riga:
   una pagina che è la destinazione di una riscrittura del .htaccess (area.php, sitemap.php, robots.php) resta nella radice, e un
   controllo «esiste una pagina con questo nome?» guarda sia la radice sia pagine/.

Prove essenziali: php strumenti/avanzamento_nucleo.php --controlla; bash -n sui due .sh toccati; la funzione di cancellazione di
aggiorna-codice provata a secco su una cartella finta in C:/Temp (con un nome con «../» che deve essere rifiutato).
Alla fine il resoconto, poi fermati.
```

---

## R5+R6 — Correzioni dalla revisione di R4, confronto finale e suite intera (una volta sola)

```
Leggi le «Regole comuni» in documentazione/comandi_sonnet_riordino.md e il piano (R5, R6). Esegui SOLO questo passo.
Revisione di R4: approvato, con le correzioni del punto 0.

0. Correzioni (prima delle prove):
   a. .htaccess della radice: sposta «RewriteRule ^pagine(/|$) - [F,L,NC]» PRIMA della regola 1 (subito dopo la riga del vendor,
      ~58), con il commento: pagine/ è chiusa anche se pagine/.htaccess mancasse o AllowOverride non lo leggesse. Il resto della
      regola 2 resta dov'è. Aggiorna RegolaIngressoTest (ordine delle regole) e il commento in apache_nucleo.sh se lo descrive.
   b. cancella_file_tolti (crea_ambiente_prova.sh) e il passo C2 delle istruzioni: se l'elenco contiene ANCHE UN SOLO nome non valido
      (con / o .., o non «nome.php»), non si cancella NIENTE e ci si ferma con un messaggio: un elenco sbagliato è un pacchetto rotto.
      Resta il controllo «la pagina nuova c'è in pagine/» per ogni nome. Rifai la prova a secco di R4 con un nome «../» nell'elenco:
      nessun file deve sparire.
   c. Il .htaccess della radice non è nel pacchetto: va bene, ma nelle istruzioni del punto 3 deve essere il PRIMO passo, sia in
      pre-produzione sia in produzione, con il controllo grep -c ingresso.php prima di cancellare (già nel modello: riprendilo).
Accendi MariaDB (comando in CLAUDE.md). Svuota rate_limit_attempts prima di esegui.php.

1. php strumenti/riordino/confronta.php --confronta C:/Temp/riordino/prima.json e --accesso --confronta prima_accesso.json →
   solo le differenze già ammesse (/pagine/agenda.php, /ingresso.php, risorse_responsabile.php 500→200, sitemap.xml/robots.txt nuovi).
2. Suite, UNA volta ciascuna:
   php -d extension=zip phpunit-9.6.phar --bootstrap bootstrap.php --no-configuration tests/Unit
   php -d extension=zip phpunit-9.6.phar --bootstrap bootstrap.php --no-configuration tests/Integration
   php -d extension=zip -d extension=gd -d extension=intl strumenti/prove/esegui.php
   bash strumenti/prove/apache_nucleo.sh
   Con l'Apache vero (quello di apache_nucleo.sh) prova in più, a mano: /agenda.php e /agenda → 200 come prima;
   /pagine/agenda.php e /Pagine/agenda.php → 403 ANCHE togliendo per un attimo pagine/.htaccess dalla cartella di prova (è il
   senso del punto 0a); /ingresso.php e /ingresso.php/agenda.php (PATH_INFO vero) → 404; un'area (/openlab e /openlab.php) → come
   prima; /sitemap.xml e /robots.txt → 200; un POST a una pagina spostata (es. il modulo di contatti) arriva con i suoi dati.
   Per ogni rossa: è nuova (causata dal riordino) o c'era già prima? Per saperlo NON rilanciare tutto su HEAD: guarda la prova e,
   se serve, lancia solo quella nel worktree C:/Temp/mydibest_prima (git worktree add --detach C:/Temp/mydibest_prima HEAD).
3. Prepara:
   - documentazione/commit_riordino_radice.txt: messaggio in italiano, nessuna attribuzione a Claude, e PRIMA del messaggio i
     comandi git add esatti dei file nuovi non tracciati del riordino (ingresso.php, pagine/.htaccess, strumenti/riordino/,
     le prove nuove come RegolaIngressoTest.php e oop/pagine_nuova_area_slug.php, …) presi da git status, SENZA gli altri file
     non tracciati della cartella che non c'entrano (documentazione/schermate_*, ecc.); poi git status per controllare che le 116
     pagine risultino «renamed».
   - documentazione/istruzioni_aggiornamento_riordino.txt: pre-produzione con aggiorna-codice, poi produzione: backup, .htaccess
     nuovo PER PRIMO (con il controllo), estrazione, cancellazione dei file di file_tolti.txt (passo C2), 5-6 indirizzi a campione
     + un QR + login SSO; come tornare indietro.
NON fare il commit.
Alla fine il resoconto (con i numeri esatti di ogni suite), poi fermati.
```
