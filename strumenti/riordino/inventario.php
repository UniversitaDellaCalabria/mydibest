<?php
// =========================================================================
// strumenti/riordino/inventario.php - Passo R0 del riordino della radice (documentazione/piano_riordino_radice.md):
// l'inventario dei .php della radice, SENZA toccare nessun file del portale. Scrive strumenti/riordino/elenco.txt.
//   php strumenti/riordino/inventario.php
//
// Una riga per file, colonne separate da tabulazioni:
//   nome | tipo | guscio | __DIR__ | __FILE__ | PHP_SELF/SCRIPT_NAME/SCRIPT_FILENAME | incluso da
// - «resta»    = i file della tabella «Cosa resta nella radice» del piano (costante RESTA);
// - «parziale» = non resta, ma un file DEL PORTALE (radice, admin/, inc/, src/, viste/) lo include: va guardato a mano, non spostato;
// - «pagina»   = tutto il resto. Un file incluso solo da tests/ o strumenti/ resta «pagina» (l'inclusione è elencata lo stesso).
// I conteggi leggono i token di PHP (non il testo): commenti e HTML fuori da <?php non contano.
//
// Gli include si risolvono come li risolverebbe PHP, con due semplificazioni dichiarate:
// - __DIR__, dirname(__FILE__), dirname(__DIR__[, n]), RADICE_SITO, $SITO, $radice, $root si calcolano; ogni altra variabile o
//   funzione rende l'include «calcolato» (finisce in DA CONTROLLARE se nomina un file della radice);
// - un percorso relativo si cerca prima nella cartella del file che include, poi nella radice (la cartella di lavoro delle pagine).
//
// In fondo: i totali e la sezione «DA CONTROLLARE» (percorsi verso la radice in tests/ e strumenti/prove/, percorsi relativi nelle
// pagine, include calcolati, slug delle aree che coincidono con il nome di una pagina, letti dal database di .env.locale se acceso).
// =========================================================================
if (PHP_SAPI !== 'cli') {
    exit;
}
$SITO = str_replace('\\', '/', (string) realpath(__DIR__ . '/../..'));
$USCITA = __DIR__ . '/elenco.txt';

/**
 * I file che restano nella radice (tabella «Cosa resta nella radice» del piano; ingresso.php non esiste ancora).
 * area.php, calendario_area.php e accesso_richiesto.php aggiunti dopo la revisione di R0: area.php riceve le riscritture degli slug,
 * calendario_area.php è un parziale di master_template.php, accesso_richiesto.php è incluso senza percorso da tre pagine.
 * sitemap.php e robots.php aggiunti dopo la revisione di R3: sono le destinazioni delle riscritture sitemap.xml/robots.txt del
 * .htaccess; da pagine/ passerebbero per ingresso.php, che leggerebbe «sitemap.xml» dall'indirizzo e darebbe 404.
 */
const RESTA = ['index.php', 'ingresso.php', 'nucleo.php', 'config.php', 'functions.php', 'header.php', 'footer.php', 'middleware.php',
    'master_template.php', 'master_archivio.php', 'cron_attestati.php', 'cron_background.php', 'install.php',
    'area.php', 'calendario_area.php', 'accesso_richiesto.php', 'sitemap.php', 'robots.php'];

/** Le cartelle in cui si cercano gli include (oltre ai .php della radice). */
const CARTELLE = ['admin', 'inc', 'src', 'viste', 'tests', 'strumenti'];

/** Le cartelle del portale: chi include da qui rende un file «parziale». */
const PORTALE = ['', 'admin', 'inc', 'src', 'viste'];

// ---------------------------------------------------------------------------------------------------------------------------------
// Utilità

/** Percorso normalizzato con «/», senza «.» e «..» (non tocca il disco). */
function normalizza(string $p): string
{
    $p = str_replace('\\', '/', $p);
    $prefisso = '';
    if (preg_match('#^[A-Za-z]:/#', $p)) {
        $prefisso = substr($p, 0, 3);
        $p = substr($p, 3);
    } elseif (str_starts_with($p, '/')) {
        $prefisso = '/';
        $p = substr($p, 1);
    }
    $out = [];
    foreach (explode('/', $p) as $pezzo) {
        if ($pezzo === '' || $pezzo === '.') {
            continue;
        }
        if ($pezzo === '..') {
            array_pop($out);
            continue;
        }
        $out[] = $pezzo;
    }
    return $prefisso . implode('/', $out);
}

/** Il percorso relativo al portale («admin/x.php»), per le righe dell'elenco. */
function relativo(string $assoluto, string $sito): string
{
    return ltrim(substr($assoluto, strlen($sito)), '/');
}

/** @return list<array{0:int|string,1:string,2:int}> token senza spazi e commenti */
function token_utili(string $codice): array
{
    $out = [];
    foreach (token_get_all($codice) as $t) {
        if (is_array($t) && in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }
        $out[] = is_array($t) ? $t : [$t, $t, 0];
    }
    return $out;
}

/** Il valore di una stringa PHP tra apici semplici o doppi (senza variabili dentro). */
function letterale(string $s): string
{
    $q = $s[0] ?? '';
    $dentro = substr($s, 1, -1);
    return $q === "'" ? str_replace(["\\'", '\\\\'], ["'", '\\'], $dentro) : stripcslashes($dentro);
}

/**
 * Calcola il percorso di un include a partire dai suoi token (dopo require/include, fino a «;»).
 * Restituisce null se dentro c'è qualcosa che non si sa calcolare (variabili, funzioni, costanti diverse da RADICE_SITO).
 *
 * @param list<array{0:int|string,1:string,2:int}> $t
 */
function calcola(array $t, string $file, string $sito): ?string
{
    $i = 0;
    $termine = null;
    $termine = static function () use (&$t, &$i, $file, $sito, &$termine, &$espressione): ?string {
        $x = $t[$i] ?? null;
        if ($x === null) {
            return null;
        }
        $i++;
        if ($x[0] === '(') {
            $v = $espressione();
            if (($t[$i][0] ?? null) !== ')') {
                return null;
            }
            $i++;
            return $v;
        }
        if ($x[0] === T_CONSTANT_ENCAPSED_STRING) {
            return letterale($x[1]);
        }
        if ($x[0] === T_DIR) {
            return dirname($file);
        }
        if ($x[0] === T_FILE) {
            return $file;
        }
        if ($x[0] === T_STRING && $x[1] === 'RADICE_SITO') {
            return $sito;
        }
        if ($x[0] === T_VARIABLE && in_array($x[1], ['$SITO', '$radice', '$root'], true)) {
            return $sito;
        }
        if ($x[0] === T_STRING && strtolower($x[1]) === 'dirname' && ($t[$i][0] ?? null) === '(') {
            $i++;
            $v = $espressione();
            $livelli = 1;
            if (($t[$i][0] ?? null) === ',' && ($t[$i + 1][0] ?? null) === T_LNUMBER) {
                $livelli = (int) $t[$i + 1][1];
                $i += 2;
            }
            if ($v === null || ($t[$i][0] ?? null) !== ')') {
                return null;
            }
            $i++;
            return dirname($v, $livelli);
        }
        return null;
    };
    $espressione = static function () use (&$t, &$i, &$termine): ?string {
        $v = $termine();
        while (($t[$i][0] ?? null) === '.') {
            $i++;
            $w = $termine();
            $v = ($v === null || $w === null) ? null : $v . $w;
        }
        return $v;
    };
    $v = $espressione();
    return ($v === null || $i < count($t)) ? null : $v;
}

/** Dove porta un percorso di include calcolato (assoluto, oppure relativo: prima la cartella del file, poi la radice). */
function risolvi(string $percorso, string $file, string $sito): string
{
    $percorso = str_replace('\\', '/', $percorso);
    if (preg_match('#^([A-Za-z]:)?/#', $percorso)) {
        return normalizza($percorso);
    }
    $vicino = normalizza(dirname($file) . '/' . $percorso);
    if (is_file($vicino) || str_starts_with($percorso, './') || str_starts_with($percorso, '../')) {
        return $vicino;
    }
    return normalizza($sito . '/' . $percorso);
}

// ---------------------------------------------------------------------------------------------------------------------------------
// 1. I .php della radice e i file in cui cercare gli include

// Dopo R3 le pagine stanno in pagine/: contano come file della radice (stesso nome, stesso indirizzo), così l'elenco resta completo.
$radice = [];
foreach (array_merge(glob($SITO . '/*.php') ?: [], glob($SITO . '/pagine/*.php') ?: []) as $f) {
    $radice[basename($f)] = str_replace('\\', '/', $f);
}
ksort($radice, SORT_STRING);

$daLeggere = array_values($radice);
foreach (CARTELLE as $c) {
    if (!is_dir($SITO . '/' . $c)) {
        continue;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($SITO . '/' . $c, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if ($f->isFile() && strtolower($f->getExtension()) === 'php') {
            $daLeggere[] = str_replace('\\', '/', $f->getPathname());
        }
    }
}

// ---------------------------------------------------------------------------------------------------------------------------------
// 2. Gli include di ogni file e i conteggi dei file della radice

/** @var array<string, list<string>> $inclusoDa nome della radice => file che lo includono */
$inclusoDa = array_fill_keys(array_keys($radice), []);
/** @var array<string, bool> $daPortale nome della radice => incluso da un file del portale */
$daPortale = array_fill_keys(array_keys($radice), false);
/** @var list<string> $calcolati include che non si sanno calcolare e nominano un file della radice */
$calcolati = [];
/** @var array<string, array<string, mixed>> $uso nome della radice => conteggi */
$uso = [];

foreach ($daLeggere as $file) {
    $codice = (string) file_get_contents($file);
    $t = token_utili($codice);
    $rel = relativo($file, $SITO);
    $cartella = str_contains($rel, '/') ? explode('/', $rel)[0] : '';
    if ($cartella === 'pagine') {
        $cartella = '';
    }
    $nTok = count($t);

    if ($cartella === '') {
        $nome = basename($file);
        $server = [];
        $dir = $fil = 0;
        $guscio = false;
        foreach ($t as $x) {
            if ($x[0] === T_DIR) {
                $dir++;
            } elseif ($x[0] === T_FILE) {
                $fil++;
            } elseif ($x[0] === T_STRING && $x[1] === 'serviFile') {
                $guscio = true;
            }
            if (in_array($x[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_STRING], true)
                && preg_match_all('/\b(PHP_SELF|SCRIPT_NAME|SCRIPT_FILENAME)\b/', $x[1], $m)) {
                foreach ($m[1] as $chiave) {
                    $server[$chiave] = ($server[$chiave] ?? 0) + 1;
                }
            }
        }
        $uso[$nome] = ['guscio' => $guscio, 'dir' => $dir, 'file' => $fil, 'server' => $server];
    }

    for ($k = 0; $k < $nTok; $k++) {
        if (!in_array($t[$k][0], [T_REQUIRE, T_REQUIRE_ONCE, T_INCLUDE, T_INCLUDE_ONCE], true)) {
            continue;
        }
        $riga = $t[$k][2];
        $espr = [];
        $prof = 0;
        for ($j = $k + 1; $j < $nTok; $j++) {
            $s = $t[$j][0];
            if ($prof === 0 && ($s === ';' || $s === T_CLOSE_TAG || $s === ',' || $s === ')' || $s === T_LOGICAL_OR || $s === '?' || $s === T_BOOLEAN_OR)) {
                break;
            }
            $prof += ($s === '(' ? 1 : 0) - ($s === ')' ? 1 : 0);
            $espr[] = $t[$j];
        }
        $percorso = calcola($espr, $file, $SITO);
        if ($percorso === null) {
            $testo = implode('', array_map(static fn ($x) => $x[1], $espr));
            if (preg_match_all('/([A-Za-z0-9_-]+\.php)\b/', $testo, $m)) {
                foreach (array_unique($m[1]) as $n) {
                    if (isset($radice[$n])) {
                        $calcolati[] = "{$rel}:{$riga}\tinclude calcolato che nomina {$n}: " . trim($testo);
                    }
                }
            }
            continue;
        }
        $dove = risolvi($percorso, $file, $SITO);
        $n = basename($dove);
        if (!in_array(dirname($dove), [$SITO, $SITO . '/pagine'], true) || ($radice[$n] ?? null) !== $dove || $dove === $file) {
            continue;
        }
        $voce = "{$rel}:{$riga}";
        $inclusoDa[$n][] = $voce;
        if (in_array($cartella, PORTALE, true)) {
            $daPortale[$n] = true;
        }
    }
}

// ---------------------------------------------------------------------------------------------------------------------------------
// 3. Le righe dell'elenco

$tipi = [];
$righe = ["# Inventario dei .php della radice (passo R0 di documentazione/piano_riordino_radice.md), generato il " . date('d/m/Y H:i')
    . " da strumenti/riordino/inventario.php",
    "# tipo: resta = tabella del piano; parziale = incluso da un file del portale (radice, admin/, inc/, src/, viste/); pagina = il resto",
    "# colonne __DIR__ / __FILE__ / server: numero di occorrenze nel codice (0 = mai); «incluso da» = file:riga dell'include",
    implode("\t", ['nome', 'tipo', 'guscio', '__DIR__', '__FILE__', 'PHP_SELF/SCRIPT_NAME/SCRIPT_FILENAME', 'incluso da'])];
foreach ($radice as $nome => $percorso) {
    $tipo = in_array($nome, RESTA, true) ? 'resta' : ($daPortale[$nome] ? 'parziale' : 'pagina');
    $tipi[$nome] = $tipo;
    $u = $uso[$nome];
    $server = [];
    foreach ($u['server'] as $chiave => $quante) {
        $server[] = "{$chiave}({$quante})";
    }
    $righe[] = implode("\t", [
        $nome,
        $tipo,
        $u['guscio'] ? 'sì' : 'no',
        (string) $u['dir'],
        (string) $u['file'],
        $server === [] ? '0' : implode(' ', $server),
        $inclusoDa[$nome] === [] ? '—' : implode(', ', $inclusoDa[$nome]),
    ]);
}

$conta = array_count_values($tipi);
$gusci = count(array_filter(array_keys($tipi), static fn ($n) => $tipi[$n] === 'pagina' && $uso[$n]['guscio']));
$righe[] = '';
$righe[] = '# TOTALI';
$righe[] = 'file .php nella radice e in pagine/: ' . count($radice);
$righe[] = 'pagina: ' . ($conta['pagina'] ?? 0) . ' (' . (($conta['pagina'] ?? 0) - $gusci) . " piene + {$gusci} gusci del nucleo)";
$righe[] = 'parziale: ' . ($conta['parziale'] ?? 0);
$righe[] = 'resta: ' . ($conta['resta'] ?? 0) . ' (della tabella del piano mancano: '
    . (implode(', ', array_diff(RESTA, array_keys($radice))) ?: 'nessuno') . ')';
$righe[] = 'pagine con __DIR__: ' . count(array_filter(array_keys($tipi), static fn ($n) => $tipi[$n] !== 'resta' && $uso[$n]['dir'] > 0))
    . '; con __FILE__: ' . count(array_filter(array_keys($tipi), static fn ($n) => $tipi[$n] !== 'resta' && $uso[$n]['file'] > 0))
    . ' (contando pagine e parziali)';

// ---------------------------------------------------------------------------------------------------------------------------------
// 4. DA CONTROLLARE

$righe[] = '';
$righe[] = '# DA CONTROLLARE';

$siSposta = array_keys(array_filter($tipi, static fn ($t) => $t !== 'resta'));

// 4a. tests/ e strumenti/prove/: righe che arrivano a un file della radice per PERCORSO (non per indirizzo)
$righe[] = '';
$righe[] = '## 4a. tests/ e strumenti/prove/ che puntano a un .php della radice per percorso (solo i file che si spostano)';
$righe[] = '# segni di percorso sulla riga: RADICE_SITO, $SITO, $radice, __DIR__, dirname(, file_get_contents, is_file, file_exists, glob,';
$righe[] = '# realpath, filemtime, $SITO/ o $RADICE/ negli script .sh. Un indirizzo («/mydibest/x.php», Richiesta::finta) non cambia: non è qui.';
$segni = '/RADICE_SITO|\$SITO|\$radice|__DIR__|dirname\(|file_get_contents|is_file|file_exists|glob\(|realpath|filemtime|\$\{?SITO\}?\/|\$\{?RADICE\}?\//';
$nomi = implode('|', array_map(static fn ($n) => preg_quote($n, '/'), $siSposta));
$daProve = [];
foreach (['tests', 'strumenti/prove'] as $c) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($SITO . '/' . $c, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (!$f->isFile() || !in_array(strtolower($f->getExtension()), ['php', 'sh'], true)) {
            continue;
        }
        $rel = relativo(str_replace('\\', '/', $f->getPathname()), $SITO);
        $linee = file($f->getPathname()) ?: [];
        $haCalcolati = false;
        foreach ($linee as $i => $l) {
            $dinamico = preg_match('/(RADICE_SITO|\$SITO|\$radice)\s*\.\s*[\'"]\/[\'"]\s*\.\s*\$/', $l) === 1;
            $conNome = preg_match('/(?<![A-Za-z0-9_\/-])(' . $nomi . ')\b/', $l, $m) === 1
                || preg_match('/(?<![A-Za-z0-9_-])\/(' . $nomi . ')\b/', $l, $m) === 1;
            if (($conNome && preg_match($segni, $l)) || $dinamico) {
                $haCalcolati = $haCalcolati || !$conNome;
                $daProve[] = $rel . ':' . ($i + 1) . "\t" . ($conNome ? $m[1] : '(nome calcolato)') . "\t" . trim(mb_strimwidth(trim($l), 0, 170, '…'));
            }
        }
        // Se il nome è calcolato, può venire da un elenco scritto nello stesso file: le stringhe 'x.php' usate come chiave di un array
        // ('x.php' => …) o in un foreach ([…]). Gli 'x.php' dentro link e testi (href, Location, str_contains) sono indirizzi: non qui.
        if ($haCalcolati) {
            foreach ($linee as $i => $l) {
                $elenco = preg_match('/foreach\s*\(\s*\[/', $l) ? '[\'"](' . $nomi . ')[\'"]' : '[\'"](' . $nomi . ')[\'"]\s*=>';
                if (preg_match_all('/' . $elenco . '/', $l, $mm) && !preg_match($segni, $l)) {
                    $daProve[] = $rel . ':' . ($i + 1) . "\t" . implode(' ', array_unique($mm[1])) . "\t(nome in un elenco dello stesso file) "
                        . trim(mb_strimwidth(trim($l), 0, 150, '…'));
                }
            }
        }
    }
}
$righe = array_merge($righe, $daProve === [] ? ['(nessuno)'] : $daProve);

// 4b. Percorsi relativi nelle pagine (letterali che cominciano con una cartella del portale, non attaccati a __DIR__)
$righe[] = '';
$righe[] = '## 4b. Pagine e parziali con percorsi relativi a una cartella del portale (stringhe che cominciano con «cartella/», non dopo un «.»)';
$righe[] = '# Con il chdir() di ingresso.php continuano a funzionare; qui per controllo. «file» = sulla riga c\'è una funzione dei file o un include;';
$righe[] = '# «link» = sembra un indirizzo per il browser (assets/, admin/, href/src/Location) e non cambia; «?» = da guardare.';
$cartelle = array_map('basename', glob($SITO . '/*', GLOB_ONLYDIR) ?: []);
$reCartella = '#^\.?/?(' . implode('|', array_map(static fn ($c) => preg_quote($c, '#'), $cartelle)) . ')/#';
$funzioniFile = '/\b(fopen|file_get_contents|file_put_contents|is_file|file_exists|is_dir|mkdir|unlink|rmdir|move_uploaded_file|readfile|'
    . 'filesize|filemtime|glob|scandir|opendir|realpath|copy|rename|tempnam|touch|is_readable|is_writable|SplFileObject|ZipArchive|'
    . 'require|require_once|include|include_once|Output|save|load)\b/i';
$link = [];
foreach ($siSposta as $nome) {
    $codice = (string) file_get_contents($radice[$nome]);
    $linee = preg_split('/\r\n|\n|\r/', $codice) ?: [];   // non \R: senza /u prende anche il byte 0x85 dentro le lettere accentate
    $t = token_utili($codice);
    foreach ($t as $k => $x) {
        if (!in_array($x[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) {
            continue;
        }
        $valore = $x[0] === T_CONSTANT_ENCAPSED_STRING ? substr($x[1], 1) : $x[1];
        if (!preg_match($reCartella, $valore, $m) || (($t[$k - 1][0] ?? null) === '.')) {
            continue;
        }
        $l = trim($linee[$x[2] - 1] ?? '');
        $sembraLink = in_array($m[1], ['assets', 'admin'], true) || preg_match('/href|src=|Location|url\(|action=/i', $l);
        $tipo = preg_match($funzioniFile, $l) ? 'file' : ($sembraLink ? 'link' : '?');
        if ($tipo === 'link') {
            $link[$nome] = ($link[$nome] ?? 0) + 1;
            continue;
        }
        $righe[] = "{$nome}:{$x[2]}\t{$tipo}\t" . mb_strimwidth($l, 0, 170, '…');
    }
}
$righe[] = 'link (non cambiano), quanti per file: '
    . (implode(', ', array_map(static fn ($n, $q) => "{$n} {$q}", array_keys($link), $link)) ?: 'nessuno');

// 4c. Include calcolati che nominano un file della radice
$righe[] = '';
$righe[] = '## 4c. Include con un percorso calcolato (variabili, funzioni) che nominano un file della radice: chi include cosa, a mano';
$righe = array_merge($righe, $calcolati === [] ? ['(nessuno)'] : $calcolati);

// 4d. Slug delle aree che coincidono con il nome di una pagina
$righe[] = '';
$righe[] = '## 4d. Slug delle aree (tabella pagine_eventi del database locale) uguali al nome di un .php della radice';
$righe[] = '# Oggi /slug.php apre il file (regola 1) prima di area.php (regola 4); dopo, la pagina in pagine/ (regola 2) prima di area.php: stesso esito.';
$env = is_file($SITO . '/.env.locale') ? (parse_ini_string((string) preg_replace('/^\s*#.*$/m', '', (string) file_get_contents($SITO . '/.env.locale'))) ?: []) : [];
mysqli_report(MYSQLI_REPORT_OFF);
$db = @mysqli_connect($env['DB_HOST'] ?? '127.0.0.1', $env['DB_USER'] ?? 'root', $env['DB_PASS'] ?? '', $env['DB_NAME'] ?? 'eventi_locale');
if (!$db) {
    $righe[] = '(database locale spento o non raggiungibile: controllo NON fatto)';
} else {
    $res = mysqli_query($db, 'SELECT id, slug, visibile FROM pagine_eventi ORDER BY id');
    $uguali = [];
    $quanti = 0;
    foreach ($res ? mysqli_fetch_all($res, MYSQLI_ASSOC) : [] as $r) {
        $quanti++;
        foreach ([$r['slug'], $r['slug'] . '_archivio'] as $s) {
            if (isset($radice[$s . '.php'])) {
                $uguali[] = "slug «{$s}» (area id {$r['id']}, visibile {$r['visibile']}) = {$s}.php, tipo " . $tipi[$s . '.php'];
            }
        }
    }
    $righe[] = "database {$env['DB_NAME']}: {$quanti} aree lette";
    $righe = array_merge($righe, $uguali === [] ? ['(nessuno slug coincide con il nome di una pagina)'] : $uguali);
    mysqli_close($db);
}

file_put_contents($USCITA, implode("\n", $righe) . "\n");
echo 'Scritto ' . relativo(str_replace('\\', '/', $USCITA), $SITO) . ': ' . count($radice) . ' file; pagina ' . ($conta['pagina'] ?? 0)
    . " ({$gusci} gusci), parziale " . ($conta['parziale'] ?? 0) . ', resta ' . ($conta['resta'] ?? 0)
    . '; da controllare: ' . count($daProve) . ' righe nelle prove, ' . count($calcolati) . " include calcolati\n";
