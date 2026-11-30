# php-usign

Connettore **PHP** per la **firma digitale remota asincrona** di **U-Sign** (Cineca), tramite la sua API REST. La tua applicazione
crea il processo di firma e ci carica i file; la persona firma **sul portale U-Sign** con PIN e OTP; l'applicazione chiede lo stato e
scarica i file firmati. PIN e OTP non passano mai dai tuoi server. Non dipende da nessun framework né da un database.

## Cosa fa

- crea il processo (`createProcess`, sempre asincrono), carica uno o più file, lo assegna a chi deve firmare e ne dà il link;
- legge lo stato di uno o più processi, riportandolo a pochi valori (`IN_CORSO`, `FIRMATO`, `RIFIUTATO`, `SCADUTO`, `ELIMINATO`,
  `SCONOSCIUTO`) e conservando quello ricevuto e i motivi dei rifiuti;
- elenca i file del processo e scarica quelli firmati;
- cancella un processo, chiede a U-Sign di avvisare per email chi deve firmare, dice se un indirizzo ha un certificato valido;
- traduce in italiano gli errori del servizio.

## Cosa NON fa

- la **firma sincrona** (`sendOtp`, `signProcess`, la libreria JavaScript di U-Sign): PIN e OTP passerebbero dalla tua applicazione;
- il **libro firma** (`createMultiProcess`);
- le notifiche su **AppIO**;
- la **FEA** (firma elettronica avanzata);
- la **gestione dei certificati** e degli utenti (elenchi, creazione, autorizzazioni);
- la posizione della firma grafica, le note allegate, l'inoltro e il rifiuto di un processo.

Non controlla le firme dei file scaricati: se ti serve, fallo con una libreria che legge le firme.

## Requisiti e installazione

PHP 8.2 o superiore, con le estensioni `curl` e `json`.

Senza Composer: copia la cartella dove vuoi e carica l'autoloader.

```php
require '/percorso/php-usign/autoload.php';
```

Con Composer, da una cartella locale:

```json
{
    "repositories": [{ "type": "path", "url": "../php-usign" }],
    "require": { "unical/php-usign": "*" }
}
```

## Configurazione

Serve un'**utenza applicativa** per l'API, rilasciata da chi gestisce il servizio. La password si passa a parte, non fa parte della
configurazione. Non scrivere le credenziali nel codice.

```php
use Unical\USign\{ClienteHttpUSign, ConfigUSign};

$config = new ConfigUSign(urlBase: 'https://<server-usign>/my-web-firma/', utente: '<utente>');
// oppure ConfigUSign::daArray(['url' => '…', 'utente' => '…'])
// oppure ConfigUSign::daAmbiente()   // USIGN_URL, USIGN_UTENTE, USIGN_NOME

$cliente = new ClienteHttpUSign($config, getenv('USIGN_PASSWORD'));
```

L'indirizzo deve essere `https`. Il certificato del server è sempre verificato (su Windows può servire impostare `curl.cainfo` nel
`php.ini`) e i redirect non vengono seguiti.

## Esempio d'uso

```php
use Unical\USign\{ErroreUSign, FileDaFirmare, RichiestaProcesso, ServizioFirmaAsincrona, StatoProcesso};

$firma = new ServizioFirmaAsincrona($cliente);

// Chi firma ha un certificato valido?
if (!$cliente->utente('<email di chi firma>')?->puoFirmare()) {
    exit('Questo indirizzo non può firmare con U-Sign.');
}

try {
    $avviato = $firma->avvia(
        new RichiestaProcesso(nome: 'Verbale del consiglio', email: '<email di chi firma>', mittente: 'Il mio programma'),
        [new FileDaFirmare('verbale.pdf', file_get_contents('verbale.pdf'))],   // PADES invisibile, senza marca temporale
    );
} catch (ErroreUSign $e) {
    exit($e->getMessage());   // in italiano; se il processo era già stato creato è stato cancellato
}

// Conserva $avviato->token e $avviato->fileIds, poi manda la persona su $avviato->link.
// $avviato->avvisi segnala i file che U-Sign potrebbe non riuscire a firmare (PDF_LOCKED, PDF_ENCRYPTED).

// Più tardi (al ritorno della persona, o da un cron):
$raccolta = $firma->raccogli($avviato->token);
if ($raccolta->stato->valore === StatoProcesso::FIRMATO) {
    foreach ($raccolta->firmati as $file) {
        file_put_contents('firmato_' . $file->fileId . '.pdf', $file->dati);
    }
} elseif ($raccolta->stato->valore === StatoProcesso::RIFIUTATO) {
    echo $raccolta->stato->rifiuti[0]['motivo'] ?? 'Firma rifiutata';
}
```

## Provare il collegamento

`esempi/prova_servizio.php` prova il servizio da riga di comando, prima di scrivere codice. Legge `USIGN_URL`, `USIGN_UTENTE` e
`USIGN_PASSWORD` dalle variabili d'ambiente; lanciato senza, spiega come impostarle. Usa l'**ambiente di collaudo**: `avvia` crea un
processo di firma vero.

```bash
php esempi/prova_servizio.php utente <email>                              # esiste? certificato valido?
php esempi/prova_servizio.php avvia <email> <file.pdf> [<file2.pdf> ...]  # crea e assegna; dà token e link
php esempi/prova_servizio.php stato <token>                               # stato e rifiuti
php esempi/prova_servizio.php file <token>                                # file del processo e loro passo
php esempi/prova_servizio.php raccogli <token> <cartella>                 # salva i PDF firmati
php esempi/prova_servizio.php elimina <token>
```

Con `--grezzo` ogni comando mostra anche, per ogni chiamata, metodo, percorso, stato HTTP, `Content-Type` e risposta (dei file solo
dimensione e primi byte). Lì token ed email sono mascherati e le credenziali non compaiono: è l'uscita da allegare a una richiesta
d'aiuto (restano nomi, cognomi e gli altri dati che il servizio restituisce: rileggila). `avvia` stampa comunque in chiaro il token e
il link, che servono ai comandi successivi: **non condividerli**.

La stessa registrazione si può usare nella tua applicazione con `TrasportoRegistrato`:

```php
$cliente = new ClienteHttpUSign($config, $password, new TrasportoRegistrato(new TrasportoCurl(), error_log(...)));
```

## Il token è un segreto

Con il token di un processo **si scaricano i suoi file senza password**. Conservalo come una password: non metterlo nelle pagine, nei
log o negli indirizzi della tua applicazione. La libreria nei messaggi d'errore ne lascia solo i primi 4 caratteri.

## Prove

Per le prove della tua applicazione c'è `ClienteFintoUSign`: tiene tutto in memoria, e con `firma($token)`,
`rifiuta($token, $motivo)`, `scade($token)` fai la parte di chi firma. Restituisce come «firmato» lo stesso file ricevuto.

Le prove della libreria non usano né Composer né la rete:

```bash
php tests/esegui.php
```

## Avvertenze

La libreria è scritta sulle guide pubbliche dell'API, che in alcuni punti non sono concordi: prova nell'ambiente di collaudo prima
di usarla in produzione. È distribuita così com'è: **l'assistenza non è garantita**, e non è un prodotto di Cineca.

## Licenza

GNU Affero General Public License 3.0 o successiva: vedi il file [LICENSE](LICENSE).
