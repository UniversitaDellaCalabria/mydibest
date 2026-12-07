<?php
// =========================================================================
// strumenti/riordino/confronta.php - Passo R1 del riordino della radice (documentazione/piano_riordino_radice.md):
// la fotografia di come risponde il portale, da ospite, per confrontare «prima» e «dopo» lo spostamento delle pagine.
//   php strumenti/riordino/confronta.php --salva C:/Temp/riordino/prima.json       fotografa e salva
//   php strumenti/riordino/confronta.php --confronta C:/Temp/riordino/prima.json   fotografa di nuovo, stampa SOLO le differenze
//                                                                                  (esce con 1 se ce ne sono, 0 se no)
//   --base http://127.0.0.1:8080/mydibest/   indirizzo del portale (predefinito: il server locale di strumenti/locale/avvia.sh)
//   --accesso   (passo R2) da utente collegato: entra come amministratore con l'accesso di prova /__accesso del router locale
//               e riusa il cookie. Da ospite più di cento pagine rispondono solo «vai al login», quindi un require rotto non si
//               vedrebbe. In questa modalità l'impronta del corpo NON si confronta (troppe parti variabili): si registrano codice,
//               Location, Content-Type e quali segni di errore PHP compaiono nel corpo (vedi ERRORI_PHP). Dopo /esci.php si rientra.
//               php strumenti/riordino/confronta.php --accesso --salva C:/Temp/riordino/prima_accesso.json
//
// Indirizzi chiamati (senza cookie, senza seguire i rimandi):
// - per ogni riga «pagina» di strumenti/riordino/elenco.txt: /<nome>.php e /<nome>;
// - i casi di controllo: /pagine/agenda.php, /ingresso.php, /un_nome_che_non_esiste.php, una risorsa vera in assets/, /admin/,
//   /sitemap.xml e /robots.txt (con /sitemap.php, /sitemap, /robots.php, /robots: restano nella radice);
// - gli indirizzi delle aree: /<slug> e /<slug>.php per ogni slug della tabella pagine_eventi del database di .env.locale,
//   più /agenda e /orientamento (che includono area.php).
// Per ciascuno: codice HTTP, Location, Content-Type e l'impronta (sha1) del corpo con le parti variabili mascherate
// (vedi maschera()). Accanto al JSON, nella cartella <file>.corpi/, i corpi mascherati: --confronta li usa per mostrare
// la prima riga diversa.
// =========================================================================
if (PHP_SAPI !== 'cli') {
    exit;
}
$SITO = str_replace('\\', '/', (string) realpath(__DIR__ . '/../..'));

$opz = getopt('', ['salva:', 'confronta:', 'base:', 'accesso']);
$base = rtrim((string) ($opz['base'] ?? 'http://127.0.0.1:8080/mydibest/'), '/') . '/';
$accesso = isset($opz['accesso']);
if (isset($opz['salva']) === isset($opz['confronta'])) {
    fwrite(STDERR, "Uso: php strumenti/riordino/confronta.php [--accesso] --salva <file.json> | --confronta <file.json> [--base <indirizzo>]\n");
    exit(2);
}

/** Con --accesso: i segni di un errore PHP nel corpo (display_errors o messaggio di eccezione non presa). */
const ERRORI_PHP = ['Fatal error', 'Warning:', 'Notice:', 'Deprecated:', 'Uncaught'];
/** Con --accesso: l'utente di prova con cui si entra (1 = Super Amministratore del database di prova) e le pagine che chiudono la sessione. */
const UTENTE_ACCESSO = 1;
const PAGINE_USCITA = ['esci.php', 'esci'];

// ---------------------------------------------------------------------------------------------------------------------------------
// La maschera delle parti variabili

/**
 * Toglie dal testo ciò che cambia da una chiamata all'altra senza che cambi la pagina.
 * Ogni sostituzione ha un segnaposto riconoscibile ({NONCE}, {CSRF}…), così una differenza vera resta leggibile.
 */
function maschera(string $s): string
{
    $regole = [
        // nonce degli script (attributo e intestazione CSP)
        '/(nonce=["\']?)[A-Za-z0-9+\/=_-]{8,}/' => '$1{NONCE}',
        "/('nonce-)[A-Za-z0-9+\\/=_-]{8,}'/" => '$1{NONCE}\'',
        // token CSRF nei campi nascosti, nei meta e negli attributi data-
        '/(name=["\'](?:csrf_token|_csrf|csrf|token)["\'][^>]*?value=["\'])[^"\']*/i' => '$1{CSRF}',
        '/(value=["\'])[^"\']*(["\'][^>]*?name=["\'](?:csrf_token|_csrf|csrf|token)["\'])/i' => '$1{CSRF}$2',
        '/(<meta[^>]+name=["\']csrf[-_]token["\'][^>]*content=["\'])[^"\']*/i' => '$1{CSRF}',
        '/(data-csrf(?:-token)?=["\'])[^"\']*/i' => '$1{CSRF}',
        '/((?:csrf_token|csrfToken|CSRF_TOKEN|_csrf)["\']?\s*[:=,]\s*["\'])[^"\']*/' => '$1{CSRF}',
        // parametri con un segreto negli indirizzi (?token=…, &t=…, firma=…)
        '/([?&](?:amp;)?(?:token|t|csrf|csrf_token|firma|sig|k|chiave)=)[A-Za-z0-9%._~+\/=-]+/i' => '$1{TOKEN}',
        // id di sessione
        '/(PHPSESSID|MYDIBEST[A-Z_]*|session_id)(["\']?\s*[=:]\s*["\']?)[A-Za-z0-9,-]{16,}/i' => '$1$2{SESSIONE}',
        // domanda anti-robot («Quanto fa 3 + 8?») e id casuali dei campi scuola (id="scu_361b1726")
        '/(Quanto fa )\d+ \+ \d+\?/' => '$1{CAPTCHA}?',
        '/\bscu_[0-9a-f]{8}(?![0-9a-f])/' => 'scu_{CASUALE}',     // anche dentro «scu_b4d6f251_lista»
        // data e ora (ISO, italiane, orari, iCalendar come DTSTAMP:20261207T150809Z)
        '/\b\d{8}T\d{6}Z?\b/' => '{DATAORA}',
        '/\b\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(?::\d{2})?(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})?/' => '{DATAORA}',
        '/\b\d{4}-\d{2}-\d{2}\b/' => '{DATA}',
        '/\b\d{1,2}\/\d{1,2}\/\d{4}\b/' => '{DATA}',
        '/\b\d{1,2}:\d{2}(?::\d{2})?\b/' => '{ORA}',
        // numeri lunghi da orologio (timestamp Unix in secondi o millisecondi: 2001-2286)
        '/\b1[0-9]{9}(?:[0-9]{3})?\b/' => '{TEMPO}',
        // valori casuali lunghi (esadecimali da 16 in su, base64 da 32 in su) rimasti fuori dalle regole sopra
        '/\b[a-f0-9]{16,}\b/i' => '{CASUALE}',
    ];
    foreach ($regole as $re => $con) {
        $s = (string) preg_replace($re, $con, $s);
    }
    return $s;
}

/** La Location senza la parte variabile (stessa maschera del corpo) e senza l'origine (http://127.0.0.1:8080). */
function maschera_location(string $l, string $base): string
{
    $origine = (string) preg_replace('#^(https?://[^/]+).*$#', '$1', $base);
    if (str_starts_with($l, $origine)) {
        $l = substr($l, strlen($origine));
    }
    return maschera($l);
}

// ---------------------------------------------------------------------------------------------------------------------------------
// Gli indirizzi

/** @return array<string, string> indirizzo relativo alla base => gruppo */
function indirizzi(string $sito): array
{
    $out = [];
    $elenco = $sito . '/strumenti/riordino/elenco.txt';
    if (!is_file($elenco)) {
        fwrite(STDERR, "Manca {$elenco}: lancia prima php strumenti/riordino/inventario.php\n");
        exit(2);
    }
    foreach (file($elenco, FILE_IGNORE_NEW_LINES) ?: [] as $riga) {
        $c = explode("\t", $riga);
        if (($c[1] ?? '') === 'pagina' && str_ends_with($c[0], '.php')) {
            $nome = substr($c[0], 0, -4);
            $out[$nome . '.php'] = 'pagina';
            $out[$nome] = 'pagina';
        }
    }
    if ($out === []) {
        fwrite(STDERR, "Nessuna riga «pagina» in {$elenco}\n");
        exit(2);
    }

    // Casi di controllo
    $risorsa = 'assets/css/dibest-colori.css';
    // sitemap.php e robots.php restano nella radice (revisione di R3): non sono più righe «pagina» dell'elenco, ma i loro quattro
    // indirizzi erano nella fotografia di «prima» e si continuano a chiamare; in più gli indirizzi veri, sitemap.xml e robots.txt.
    foreach (['pagine/agenda.php', 'ingresso.php', 'un_nome_che_non_esiste.php', $risorsa, 'admin/',
        'sitemap.php', 'sitemap', 'robots.php', 'robots', 'sitemap.xml', 'robots.txt'] as $u) {
        $out[$u] = 'controllo';
    }

    // Aree: /<slug> e /<slug>.php, più /agenda e /orientamento (includono area.php)
    $env = is_file($sito . '/.env.locale')
        ? (parse_ini_string((string) preg_replace('/^\s*[#;].*$/m', '', (string) file_get_contents($sito . '/.env.locale'))) ?: []) : [];
    mysqli_report(MYSQLI_REPORT_OFF);
    $db = @mysqli_connect($env['DB_HOST'] ?? '127.0.0.1', $env['DB_USER'] ?? 'root', $env['DB_PASS'] ?? '', $env['DB_NAME'] ?? 'eventi_locale');
    if (!$db) {
        fwrite(STDERR, "Database locale spento: senza gli slug delle aree la fotografia sarebbe incompleta. Accendi MariaDB.\n");
        exit(2);
    }
    $res = mysqli_query($db, 'SELECT slug FROM pagine_eventi ORDER BY id');
    foreach ($res ? mysqli_fetch_all($res, MYSQLI_ASSOC) : [] as $r) {
        $s = (string) $r['slug'];
        if ($s === '') {
            continue;
        }
        $out[$s] = 'area';
        $out[$s . '.php'] = 'area';
    }
    mysqli_close($db);
    $out['agenda'] = 'area';
    $out['orientamento'] = 'area';
    return $out;
}

// ---------------------------------------------------------------------------------------------------------------------------------
// La fotografia

/**
 * Con --accesso: entra come UTENTE_ACCESSO con /__accesso del router locale, sullo stesso gestore curl (che da lì in poi rimanda il
 * cookie di sessione). Se l'accesso non riesce si ferma: una fotografia «da collegato» fatta da ospite non servirebbe a niente.
 */
function entra(CurlHandle $ch, string $base): void
{
    $origine = (string) preg_replace('#^(https?://[^/]+).*$#', '$1', $base);
    curl_setopt_array($ch, [
        CURLOPT_URL => $origine . '/__accesso?u=' . UTENTE_ACCESSO,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_HEADERFUNCTION => static fn ($ch, string $h): int => strlen($h),
    ]);
    curl_exec($ch);
    $codice = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $cookie = curl_getinfo($ch, CURLINFO_COOKIELIST);
    if ($codice !== 302 || !is_array($cookie) || $cookie === []) {
        fwrite(STDERR, "Accesso di prova non riuscito (/__accesso?u=" . UTENTE_ACCESSO . " ha risposto {$codice}): il server locale è quello di avvia.sh?\n");
        exit(2);
    }
}

/** @return array{0: array<string, array<string, mixed>>, 1: array<string, string>} risultati e corpi mascherati */
function fotografa(string $base, array $indirizzi, bool $accesso = false): array
{
    $risultati = [];
    $corpi = [];
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_COOKIEFILE, '');   // il motore dei cookie di curl: da ospite si svuota a ogni chiamata, da collegato tiene la sessione
    if ($accesso) {
        entra($ch, $base);
    }
    foreach ($indirizzi as $u => $gruppo) {
        $intestazioni = [];
        curl_setopt_array($ch, [
            CURLOPT_URL => $base . $u,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_HTTPHEADER => ['Connection: close'],
            CURLOPT_HEADERFUNCTION => static function ($ch, string $h) use (&$intestazioni): int {
                $p = strpos($h, ':');
                if ($p !== false) {
                    $intestazioni[strtolower(trim(substr($h, 0, $p)))] = trim(substr($h, $p + 1));
                }
                return strlen($h);
            },
        ]);
        if (!$accesso) {
            curl_setopt($ch, CURLOPT_COOKIELIST, 'ALL');   // niente cookie da una chiamata all'altra: sempre ospite
        }
        $t0 = microtime(true);
        $corpo = curl_exec($ch);
        $ms = (int) round((microtime(true) - $t0) * 1000);
        if ($corpo === false) {
            fwrite(STDERR, "Errore su {$u}: " . curl_error($ch) . "\n");
            $risultati[$u] = ['gruppo' => $gruppo, 'codice' => 0, 'location' => '', 'tipo' => '', 'impronta' => '', 'byte' => 0, 'errori' => []];
            continue;
        }
        $m = maschera((string) $corpo);
        $corpi[$u] = $m;
        $risultati[$u] = [
            'gruppo' => $gruppo,
            'codice' => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
            'location' => maschera_location($intestazioni['location'] ?? '', $base),
            'tipo' => $intestazioni['content-type'] ?? '',
            'impronta' => $accesso ? '' : sha1($m),   // da collegato l'impronta non si confronta
            'byte' => strlen($m),
            'errori' => array_values(array_filter(ERRORI_PHP, static fn (string $e): bool => str_contains((string) $corpo, $e))),
            'ms' => $ms,                       // solo informativo: non entra nel confronto
        ];
        if ($accesso && in_array($u, PAGINE_USCITA, true)) {
            entra($ch, $base);                 // /esci.php ha chiuso la sessione: si rientra, così le pagine dopo restano «da collegato»
        }
    }
    curl_close($ch);
    return [$risultati, $corpi];
}

/** Nome di file per il corpo di un indirizzo (pagine/agenda.php → pagine~agenda.php.txt). */
function file_corpo(string $u): string
{
    return str_replace('/', '~', $u === '' ? '_radice' : $u) . '.txt';
}

$inizio = microtime(true);
$lista = indirizzi($SITO);
[$adesso, $corpi] = fotografa($base, $lista, $accesso);
$durata = round(microtime(true) - $inizio, 1);

if (isset($opz['salva'])) {
    $dest = (string) $opz['salva'];
    @mkdir(dirname($dest), 0777, true);
    $dirCorpi = $dest . '.corpi';
    @mkdir($dirCorpi, 0777, true);
    foreach (glob($dirCorpi . '/*.txt') ?: [] as $vecchio) {
        unlink($vecchio);
    }
    foreach ($corpi as $u => $c) {
        file_put_contents($dirCorpi . '/' . file_corpo($u), $c);
    }
    $dati = ['base' => $base, 'modalita' => $accesso ? 'accesso' : 'ospite', 'quando' => date('c'), 'secondi' => $durata, 'indirizzi' => $adesso];
    file_put_contents($dest, json_encode($dati, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    $codici = array_count_values(array_map(static fn ($r) => (string) $r['codice'], $adesso));
    ksort($codici);
    echo 'Salvati ' . count($adesso) . " indirizzi in {$dest} ({$durata} s). Codici: "
        . implode(', ', array_map(static fn ($c, $n) => "{$c}×{$n}", array_keys($codici), $codici)) . "\n";
    $lenti = array_map(static fn ($r) => $r['ms'], $adesso);
    arsort($lenti);
    echo 'I più lenti: ' . implode(', ', array_map(static fn ($u, $ms) => "/{$u} {$ms} ms", array_keys(array_slice($lenti, 0, 5, true)),
        array_slice($lenti, 0, 5, true))) . "\n";
    exit(0);
}

// --confronta
$src = (string) $opz['confronta'];
$prima = json_decode((string) @file_get_contents($src), true);
if (!is_array($prima) || !isset($prima['indirizzi'])) {
    fwrite(STDERR, "Non riesco a leggere {$src}\n");
    exit(2);
}
if (($prima['modalita'] ?? 'ospite') !== ($accesso ? 'accesso' : 'ospite')) {
    fwrite(STDERR, "{$src} è una fotografia «" . ($prima['modalita'] ?? 'ospite') . "»: confrontala con " . ($accesso ? 'senza' : 'con') . " --accesso\n");
    exit(2);
}
$differenze = 0;
$tutti = array_unique(array_merge(array_keys($prima['indirizzi']), array_keys($adesso)));
foreach ($tutti as $u) {
    $p = $prima['indirizzi'][$u] ?? null;
    $d = $adesso[$u] ?? null;
    if ($p === null || $d === null) {
        echo "/{$u}: " . ($p === null ? 'nuovo (non c\'era prima)' : 'non chiamato adesso (c\'era prima)') . "\n";
        $differenze++;
        continue;
    }
    $righe = [];
    foreach (['codice' => 'codice', 'location' => 'Location', 'tipo' => 'Content-Type'] as $k => $etichetta) {
        if ($p[$k] !== $d[$k]) {
            $righe[] = "  {$etichetta}: «{$p[$k]}» → «{$d[$k]}»";
        }
    }
    $errP = $p['errori'] ?? [];
    $errD = $d['errori'] ?? [];
    if ($accesso && $errP !== $errD) {   // da ospite basta l'impronta del corpo (e prima.json di R1 non ha questo campo)
        $riga = '  errori PHP nel corpo: «' . implode(', ', $errP) . '» → «' . implode(', ', $errD) . '»';
        foreach (explode("\n", $corpi[$u] ?? '') as $r) {
            foreach ($errD as $e) {
                if (str_contains($r, $e)) {
                    $riga .= "\n    adesso: " . mb_strimwidth(trim(strip_tags($r)), 0, 300, '…');
                    break 2;
                }
            }
        }
        $righe[] = $riga;
    }
    if (!$accesso && $p['impronta'] !== $d['impronta']) {
        $riga = "  corpo diverso ({$p['byte']} → {$d['byte']} byte)";
        $fileP = $src . '.corpi/' . file_corpo($u);
        if (is_file($fileP)) {
            $a = explode("\n", (string) file_get_contents($fileP));
            $b = explode("\n", $corpi[$u] ?? '');
            $n = max(count($a), count($b));
            for ($i = 0; $i < $n; $i++) {
                if (($a[$i] ?? null) !== ($b[$i] ?? null)) {
                    $riga .= ", prima riga diversa " . ($i + 1) . ":\n    prima: " . mb_strimwidth(trim($a[$i] ?? '(fine)'), 0, 200, '…')
                        . "\n    adesso: " . mb_strimwidth(trim($b[$i] ?? '(fine)'), 0, 200, '…');
                    break;
                }
            }
        }
        $righe[] = $riga;
    }
    if ($righe !== []) {
        echo "/{$u} ({$p['gruppo']}):\n" . implode("\n", $righe) . "\n";
        $differenze++;
    }
}
fwrite(STDERR, count($adesso) . " indirizzi in {$durata} s; differenze: {$differenze}\n");
exit($differenze > 0 ? 1 : 0);
