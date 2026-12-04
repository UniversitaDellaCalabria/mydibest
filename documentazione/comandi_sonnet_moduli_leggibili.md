# Moduli più leggibili: comandi per Sonnet (04/12/2026)

Nasce dalla prova di Opus del 04/12/2026 sulla «Richiesta di pubblicazione». I campi si confondono tra loro perché Bootstrap Italia disegna
le caselle senza cornice (solo una riga sotto). In più l'aiuto sta sotto la riga e sembra l'etichetta del campo dopo, il bordo del
«Contenuto» quasi non si vede e il contatore «0 / 60» in grassetto sembra un titolo. Lo stesso disegno c'è nella modulistica studenti
e in MyForms.

**Metodo:**
- **Una sessione Sonnet nuova per ogni passo**, in locale su questa cartella. In ogni sessione si incolla prima il **TESTO A**, poi il blocco del passo.
- Alla fine di ogni passo porti il resoconto di Sonnet nella chat di Opus, che dà il verdetto.
- **Niente commit durante i passi.** Alla fine c'è un commit unico, che fai tu, poi il pacchetto per il server (prima `mydibest_pp`, poi `mydibest`).
- **Prove essenziali e corte:** `php -l`, i test indicati nel passo lanciati da soli e un'occhiata nel browser. Niente suite intera.

---

## Mappa

| Passo | Cosa | Peso |
|-------|------|------|
| **M1** | Stile comune `ui-modulo` in `portale-ui.css` + Richiesta di pubblicazione (aiuto sopra la casella, contatore discreto) | medio |
| **M2** | Campi della modulistica e di MyForms (`HtmlCampi`): aiuto sopra la casella + `ui-modulo` su `modulo.php` e `form.php` | medio |
| **F** | Prove mirate, messaggio di commit, istruzioni per il server | piccolo |

**Scelte già fatte da Opus** (così Sonnet non si ferma; dimmi se ne vuoi cambiare una):
- **Lo stile vale solo dentro `.ui-modulo`**, una classe che si mette sul `<form>`. La testata (con la casella «Cerca nel portale»), il pannello e le altre pagine non cambiano.
- **Ordine fisso di ogni campo: etichetta, poi aiuto, poi casella, poi contatore ed errore.** L'aiuto si sposta **nel markup**, non con l'`order` del CSS: l'ordine visivo deve coincidere con quello letto dagli screen reader (WCAG 1.3.2). L'aiuto ha un `id` ed è collegato alla casella con `aria-describedby`.
- **Caselle con cornice completa:** bordo di 1px nel colore `var(--ui-testo-2)`. Non `--ui-bordo`, che è troppo chiaro: il bordo di una casella deve avere un contrasto di almeno 3:1 (WCAG 1.4.11). Angoli di 8px, altezza minima 44px, sfondo `var(--ui-card)`. Quando ci si clicca: bordo `var(--ui-rosso)` e alone di 3px semitrasparente. Le caselle in sola lettura hanno lo sfondo `var(--ui-lieve)`.
- **Etichette** a 1.05rem in grassetto. **Aiuti** a .9rem in `var(--ui-testo-2)`, attaccati all'etichetta (margine sotto 6px). **Fra un campo e l'altro** 1.6rem.
- **Contatore** («0 / 60») non in grassetto, .85rem, grigio, allineato a destra sotto la casella. Diventa rosso e in grassetto solo quando si supera il limite (la classe `.rp-oltre` esiste già).
- **Titolo del passo** con una riga sottile sotto. **Niente riquadro per ogni passo:** il modulo sta già in una scheda e i passi si vedono uno alla volta, quindi un riquadro dentro un altro riquadro sarebbe solo rumore.
- **Tema scuro e alto contrasto:** si usano solo le variabili `--ui-*` (quindi il tema scuro funziona da solo). Tutte le regole stanno sotto `body:not(.high-contrast) .ui-modulo`: in alto contrasto restano le regole di oggi.
- Nessun cambio di schema (oggi `Migrazioni::VERSIONE` = 161), nessuna dipendenza, nessun file PHP spostato o rinominato.

Prova visiva di riferimento: Opus ha messo lo stile nel browser in locale (Richiesta di pubblicazione, passo 3 «I testi»). Il risultato
atteso è: «Titolo», poi sotto la sua spiegazione in grigio, poi una casella con cornice; lo stesso per «Sottotitolo», con «0 / 60» piccolo a destra.

---

## TESTO A (da incollare sempre per primo)

```
Lavori sul portale MyDiBEST (PHP 8.2 in locale, 8.4 sul server; MariaDB) nella cartella corrente.
Leggi prima CLAUDE.md e documentazione/comandi_sonnet_moduli_leggibili.md (la mappa con le scelte già fatte): fai SOLO il passo indicato sotto.

Regole del progetto:
- Lavoro SOLO di aspetto: niente cambi di schema, di logica, di nomi dei campi (name=, id= esistenti restano uguali: li usano il JavaScript e le prove).
- Lo stile nuovo sta in assets/css/portale-ui.css, in UN blocco commentato «Moduli leggibili (ui-modulo)», tutto sotto body:not(.high-contrast) .ui-modulo
  e solo con le variabili --ui-*. Niente !important salvo dove serve davvero a battere Bootstrap Italia (scrivi accanto perché). Niente style= nuovi.
- La testata del sito non si tocca. Ogni <script> in linea col nonce, nessun onclick=. Escape di tutto l'output.
- Gli URL vecchi non muoiono mai: nessun file .php spostato o rinominato.
- File senza BOM, fine riga LF: modifica con lo strumento Edit; alla fine git ls-files --eol <file> deve dire w/lf. C:\xampp\php\php.exe -l su ogni file PHP toccato.
- Prove SOLO essenziali e corte: php -l + i test indicati nel passo, lanciati da soli (--filter o il singolo file). Niente cartelle intere, niente suite,
  niente esegui.php. Nel resoconto scrivi cosa NON hai lanciato. Una prova rossa che riguarda il tuo cambio non si lascia: o la correggi o mi dici perché.
- Browser: ambiente locale (preview «portale-locale», accesso di prova da http://localhost:8080/__accesso). Una schermata del prima e una del dopo
  in documentazione/schermate_moduli_leggibili/, in tema chiaro e in tema scuro. Niente giri lunghi.
- MAI git stash (la cartella è su Google Drive). NON fare commit, push o altri comandi git che modificano qualcosa. AGGIUNGI in fondo a
  documentazione/commit_moduli_leggibili.txt (crealo se manca) un paragrafo con il nome del passo e cosa è cambiato, in italiano, senza righe
  Co-Authored-By né riferimenti a Claude.
- Se una scelta non è scritta nel passo o nella mappa, fermati e chiedimi; non inventare.

Alla fine scrivimi un resoconto breve: file modificati, cosa fa, prove lanciate ed esito, dubbi aperti, cosa devo guardare io nel browser.
```

---

## Passo M1: stile comune + Richiesta di pubblicazione

```
PASSO M1: stile «ui-modulo» e Richiesta di pubblicazione.

1. assets/css/portale-ui.css: aggiungi il blocco «Moduli leggibili (ui-modulo)» con le scelte della mappa. Regole minime:
   - .ui-modulo .form-control, .ui-modulo .form-select (Bootstrap Italia mette solo il bordo sotto: serve il bordo su tutti e quattro i lati, gli angoli,
     il padding .6rem .8rem, min-height 44px, height auto, lo sfondo var(--ui-card), box-shadow none); :focus; [readonly] e :disabled;
   - textarea.form-control: stessa cornice (oggi il bordo quasi non si vede);
   - .ui-modulo .form-label e legend.form-label: 1.05rem, grassetto, margine sotto 2px, colore var(--ui-testo);
   - .ui-modulo .form-text: .9rem, var(--ui-testo-2), margine 0 0 6px (sta SOPRA la casella);
   - .ui-modulo .ui-campo (classe nuova del contenitore di un campo): margine sotto 1.6rem;
   - .ui-modulo .ui-contatore: .85rem, peso normale, var(--ui-testo-2), text-align right, margine sopra 4px;
   - controlla anche i radio e le caselle di spunta (.form-check-input) dentro .ui-modulo: in Bootstrap Italia a volte sembrano «spenti»
     (Opus ha visto «Modalità di svolgimento» grigia nel passo 2: verifica se è solo un'animazione all'apertura del passo; se è uno stile, correggilo
     nel blocco ui-modulo e dimmelo).
   Controlla il tema scuro: le regole html[data-tema="scuro"] body.ui-scuro-ok ... (righe ~132-140) devono restare coerenti con le tue;
   se servono, aggiungi lì le righe per ui-modulo.

2. richiesta_pubblicazione.php:
   - <form ...> prende la classe ui-modulo; ogni div/fieldset .rp-campo prende anche la classe ui-campo (rp-campo resta: la usa il JS).
   - In OGNI campo sposta il <div class="form-text"> subito dopo la <label>/<legend> e prima della casella. Ogni aiuto ha un id
     (aiuto-<chiave>, alcuni ce l'hanno già) e la casella ha aria-describedby con quell'id (più il contatore dove c'è, come oggi).
     Attenzione: alcuni aiuti si stampano solo se non vuoti (if $aiuto_rp(...) !== ''): l'aria-describedby si mette solo quando l'aiuto c'è.
   - I contatori (#conta-sottotitolo, #conta-contenuto, #conta-social_testo): togli fw-bold e small, metti la classe ui-contatore.
     Controlla in assets/js/richiesta-pubblicazione.js che il JS non dipenda da fw-bold o small (cerca i selettori) e che .rp-oltre resti visibile.
   - I titoli dei passi (h2 di ogni section.rp-passo): una riga sottile sotto (border-bottom var(--ui-bordo), padding-bottom), nel blocco CSS
     (.ui-modulo .rp-passo > h2), non con style=. Niente riquadro per passo.
   - Lo <style> in linea della pagina (righe ~90-105): .rp-campo { margin-bottom } ora lo fa .ui-campo: toglilo da lì.
   - Il blocco «Altra pagina del sito DiBEST» dentro il fieldset rp-pagine: stesso ordine (etichetta, aiuto, casella).
   - Senza JavaScript i passi si vedono uno sotto l'altro: controlla che resti leggibile.

3. Prove:
   - php -l richiesta_pubblicazione.php
   - nessuna prova PHPUnit apre questa pagina: la prova è il browser qui sotto (più php -l). Cerca solo con grep se strumenti/prove/esegui.php
     o strumenti/prove/oop/*.php controllano pezzi di HTML della pagina che hai spostato (form-text, conta-, fw-bold): se sì aggiorna la stringa, NON lanciarlo, dimmelo.
   - browser: Richiesta di pubblicazione da amministratore (u=1), passi 2, 3 e 5, tema chiaro e scuro, e una schermata a 375px di larghezza
     (resize_window preset mobile). Schermate in documentazione/schermate_moduli_leggibili/ (M1_prima_*.png, M1_dopo_*.png). Controlla anche che la
     casella «Cerca nel portale» della testata sia IDENTICA a prima.
```

---

## Passo M2: modulistica studenti e MyForms

```
PASSO M2: campi della modulistica e di MyForms (HtmlCampi) con lo stesso stile di M1 (già fatto: il blocco ui-modulo in portale-ui.css c'è).

1. src/Didattica/HtmlCampi.php, metodo interno():
   - $aiuto si stampa subito DOPO $et (etichetta) o la <legend> e PRIMA della casella, in tutti i case (text, textarea, select, corso_studio,
     anno_accademico, codice_fiscale, multicheck, radio, file, ecc.). Per checkbox singola (form-check) l'aiuto resta sotto la riga della spunta:
     lì l'etichetta sta a destra della casella e l'aiuto sotto è giusto.
   - L'aiuto ha id="aiuto_<id del campo>" e la casella aria-describedby="aiuto_<id del campo>" (solo se l'aiuto non è vuoto). Per radio e multicheck
     l'aria-describedby va sul <fieldset>.
   - I contenitori <div class="mb-3"> / <fieldset class="mb-3"> prendono anche la classe ui-campo (mb-3 resta per le pagine senza ui-modulo,
     per esempio il pannello).
   - NON cambiare i case 'titolo' e 'info', né cella() e risposta().
   Questo cambia l'ordine ovunque si usa html_campo_pratica (anche nel pannello e in calendario_area.php e diario_bordo.php): va bene, è voluto.
   Guarda in fretta una pagina del pannello che usa i campi (admin/didattica_pratiche.php o l'anteprima di un modulo) per essere sicuro che non si rompa niente.

2. Classe ui-modulo sul <form> di:
   - modulo.php (compilazione di un modulo della modulistica)
   - form.php (MyForms, riga ~168)
   Nient'altro. Se in queste due pagine ci sono campi scritti a mano (fuori da HtmlCampi) con l'aiuto sotto la casella (per esempio form.php
   righe ~190-200, la domanda per chi non ha fatto l'accesso), sistemali con lo stesso ordine.

3. tests/Integration/Didattica/ModuliTest.php riga ~147 controlla '<div class="form-text">Scrivi</div>': aggiornala con l'id nuovo e aggiungi
   un controllo che l'aiuto venga PRIMA dell'<input> (strpos dell'aiuto < strpos di '<input') e che l'input abbia aria-describedby.
   Se strumenti/prove/esegui.php o strumenti/prove/oop/didattica.php cercano la stringa vecchia, aggiorna la stringa ma NON lanciare esegui.php: dimmelo.

4. Prove:
   - php -l src/Didattica/HtmlCampi.php modulo.php form.php
   - php -d extension=zip phpunit-9.6.phar --bootstrap bootstrap.php --no-configuration tests/Integration/Didattica/ModuliTest.php
   - php -d extension=zip phpunit-9.6.phar --bootstrap bootstrap.php --no-configuration tests/Unit/Didattica
   - browser: in locale non ci sono moduli pubblicati. Crea un modulo di prova dal pannello (Didattica › Moduli) con un campo testo con aiuto, un
     textarea, una scelta e un caricamento, pubblicalo, aprilo da studente (u=6) e fai le schermate (chiaro, scuro, telefono). Poi CANCELLA il modulo
     di prova (è un database locale, ma non lasciare dati finti). Fai lo stesso con un modulo MyForms se serve meno di 5 minuti; altrimenti salta e dimmelo.
```

---

## Passo F: verifiche finali e pacchetto

```
PASSO F: prove mirate e preparazione del commit (niente commit).

1. Un solo giro corto (l'utente non vuole prove lunghe), MariaDB di XAMPP accesa:
   - php -d extension=zip phpunit-9.6.phar --bootstrap bootstrap.php --no-configuration tests/Integration/Didattica
   - php -d extension=zip phpunit-9.6.phar --bootstrap bootstrap.php --no-configuration tests/Integration/Pubblicazioni
   - php strumenti/avanzamento_nucleo.php --controlla
   Niente tests/Unit intera, niente Portale, niente esegui.php. Nel resoconto scrivi cosa NON è stato lanciato.
   Ogni rossa: correggila o spiega perché non dipende da questo lavoro (confronta con HEAD usando
   git worktree add --detach <cartella fuori da Drive> HEAD, MAI git stash).
2. git ls-files --eol su tutti i file toccati: tutti w/lf.
3. documentazione/commit_moduli_leggibili.txt: rileggilo e scrivi in cima i comandi git per l'utente:
   git add con l'elenco ESATTO dei file del lavoro (niente git add -A: nella cartella ci sono file non tracciati di altri lavori, comprese le schermate
   di altri passi; le schermate di questo lavoro sì), poi il messaggio di commit (titolo breve in italiano + elenco), senza Co-Authored-By né riferimenti a Claude.
   Prima del commit: controlla i file sopra 32 KB (portale-ui.css, richiesta_pubblicazione.php) confrontando git hash-object con l'hash calcolato
   da Python sul file su disco (Drive a volte fa leggere a git una versione vecchia).
4. documentazione/istruzioni_aggiornamento_moduli_leggibili.txt, sul modello di istruzioni_aggiornamento_gestori.txt ma breve:
   - nessun cambio di schema (resta v161), nessun comando SQL, nessun .env o crontab;
   - pacchetto da una copia pulita: git worktree add --detach C:\Temp\mydibest_moduli HEAD, poi bash /c/Temp/mydibest_moduli/strumenti/crea_pacchetto.sh,
     con il controllo tar tzf ... | grep -E 'portale-ui\.css|HtmlCampi\.php|richiesta_pubblicazione\.php';
   - prima mydibest_pp, poi mydibest; controllo con sha256sum -c inc/SHA256SUMS_pacchetto.txt;
   - cosa guardare dopo: Richiesta di pubblicazione e un modulo della modulistica, in tema chiaro e scuro e da telefono; la testata identica.
     Il CSS ha già ?v= con la data del file, quindi non serve svuotare la cache del browser.
   - in fondo: dove togliere la worktree temporanea (git worktree remove C:\Temp\mydibest_moduli).
5. Resoconto: numeri delle prove (verdi / rosse / saltate), file cambiati, cosa devo provare io nel browser.
```

---

## Dopo (non in questo lavoro)

Altri moduli pubblici con lo stesso disegno, da portare a `ui-modulo` uno alla volta quando capita: `viste/pubblico/_sos_form.php`,
`richiedi_convenzione_tesi.php`, `sono_una_scuola.php`, `assistenza.php`, `giustifica.php`, `inc/area_pubblica/campi_iscrizione.php`
(iscrizione agli eventi). Basta mettere `ui-modulo` sul `<form>` e l'aiuto sopra la casella.

Tema scuro in `modulo.php` e `form.php`: queste due pagine non chiamano `ui_tema_script()`, quindi lì il tema scuro non si accende mai
(le regole scure di `ui-modulo` sono pronte e provate forzando il tema). Da sistemare a parte, guardando come lo accende `richiesta_pubblicazione.php`.
