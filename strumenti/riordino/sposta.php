<?php
// =========================================================================
// strumenti/riordino/sposta.php - Passo R3 del riordino della radice (documentazione/piano_riordino_radice.md):
// sposta in pagine/ le righe «pagina» di strumenti/riordino/elenco.txt. Gli indirizzi non cambiano (ingresso.php, regola 2 del .htaccess).
//   php strumenti/riordino/sposta.php              sposta e riscrive
//   php strumenti/riordino/sposta.php --a-secco    stampa soltanto cosa farebbe
// Si può rilanciare: una pagina già in pagine/ non si sposta di nuovo e le sostituzioni già fatte non si ripetono.
//
// Per ogni pagina:
// a. git mv <nome>.php pagine/<nome>.php (la storia del file resta);
// b. nella pagina spostata __DIR__ . '/…' → dirname(__DIR__) . '/…' e dirname(__FILE__) → dirname(__DIR__); più i casi scritti a mano in
//    CASI_A_MANO (un __DIR__ che vuol dire «la radice» senza «. '/…'»). Ogni altro __DIR__ rimasto si SEGNALA e non si cambia: potrebbe
//    servire davvero alla cartella della pagina. __FILE__ resta com'è (gusci: Nucleo::serviFile(__FILE__); privacy.php: filemtime);
// c. in src/Portale/Instradamento/Rotte.php il file dei gusci diventa 'pagine/<nome>.php';
// d. chi include una pagina spostata (colonna «incluso da» di elenco.txt): il percorso dell'include punta a pagine/.
// Le righe «parziale» non si spostano: si elencano soltanto.
// =========================================================================
if (PHP_SAPI !== 'cli') {
    exit;
}
$SITO = str_replace('\\', '/', (string) realpath(__DIR__ . '/../..'));
chdir($SITO);
$secco = in_array('--a-secco', $argv, true);

// Un __DIR__ che indica la radice senza essere seguito da «. '/…'»: [file della pagina, testo di prima, testo di dopo]
const CASI_A_MANO = [
    ['esci.php', 'new \App\Core\Sito(__DIR__,', 'new \App\Core\Sito(dirname(__DIR__),'],
];

// ------------------------------------------------------------------ l'elenco
$pagine = [];
$parziali = [];
foreach (file($SITO . '/strumenti/riordino/elenco.txt', FILE_IGNORE_NEW_LINES) ?: [] as $riga) {
    $c = explode("\t", $riga);
    if (count($c) < 7 || !preg_match('~^[a-zA-Z0-9_-]+\.php$~', $c[0])) {
        continue;   // intestazioni, totali, sezione «DA CONTROLLARE»
    }
    $inclusoDa = $c[6] === '—' ? [] : array_map('trim', explode(',', $c[6]));
    if ($c[1] === 'pagina') {
        $pagine[$c[0]] = ['guscio' => $c[2] === 'sì', 'incluso_da' => $inclusoDa];
    } elseif ($c[1] === 'parziale') {
        $parziali[$c[0]] = $inclusoDa;
    }
}
if ($pagine === []) {
    fwrite(STDERR, "Nessuna riga «pagina» in strumenti/riordino/elenco.txt\n");
    exit(1);
}

$spostati = [];
$giaSpostati = [];
$sostituzioni = [];   // file => [descrizione => quante]
$segnalazioni = [];
$errori = [];

/** Scrive il file solo se è cambiato (e non a secco); conta le sostituzioni. */
$riscrivi = static function (string $file, string $prima, string $dopo) use ($SITO, $secco): void {
    if ($prima !== $dopo && !$secco) {
        file_put_contents($SITO . '/' . $file, $dopo);
    }
};

// ------------------------------------------------------------------ a. lo spostamento
if (!is_dir($SITO . '/pagine')) {
    $errori[] = 'manca la cartella pagine/ (passo R2)';
}
foreach ($pagine as $nome => $info) {
    $inRadice = is_file($SITO . '/' . $nome);
    $inPagine = is_file($SITO . '/pagine/' . $nome);
    if ($inPagine && !$inRadice) {
        $giaSpostati[] = $nome;
        continue;
    }
    if ($inPagine && $inRadice) {
        $errori[] = "$nome è sia nella radice sia in pagine/: controlla a mano";
        continue;
    }
    if (!$inRadice) {
        $errori[] = "$nome non c'è né nella radice né in pagine/";
        continue;
    }
    if (!$secco) {
        $uscita = [];
        exec('git mv ' . escapeshellarg($nome) . ' ' . escapeshellarg('pagine/' . $nome) . ' 2>&1', $uscita, $codice);
        if ($codice !== 0) {
            $errori[] = "git mv $nome: " . implode(' ', $uscita);
            continue;
        }
    }
    $spostati[] = $nome;
}

// ------------------------------------------------------------------ b. dentro le pagine spostate
foreach ($pagine as $nome => $info) {
    $file = 'pagine/' . $nome;
    $percorso = $SITO . '/' . ($secco && !is_file($SITO . '/' . $file) ? $nome : $file);
    if (!is_file($percorso)) {
        continue;
    }
    $prima = (string) file_get_contents($percorso);
    $dopo = $prima;

    $n = 0;
    $dopo = (string) preg_replace('~(?<!\w)(?<!dirname\()__DIR__(\s*\.\s*[\'"]/)~', 'dirname(__DIR__)$1', $dopo, -1, $n);
    if ($n) {
        $sostituzioni[$file]["__DIR__ . '/…' → dirname(__DIR__) . '/…'"] = $n;
    }
    $n = 0;
    $dopo = (string) preg_replace('~dirname\(\s*__FILE__\s*\)~', 'dirname(__DIR__)', $dopo, -1, $n);
    if ($n) {
        $sostituzioni[$file]['dirname(__FILE__) → dirname(__DIR__)'] = $n;
    }
    foreach (CASI_A_MANO as [$f, $da, $a]) {
        if ($f === $nome && ($n = substr_count($dopo, $da)) > 0) {
            $dopo = str_replace($da, $a, $dopo);
            $sostituzioni[$file]["$da → $a"] = $n;
        }
    }

    // Ogni __DIR__ che non è già dentro dirname(__DIR__) si segnala, non si cambia
    foreach (explode("\n", $dopo) as $i => $r) {
        if (preg_match('~(?<!dirname\()__DIR__~', $r)) {
            $segnalazioni[] = "$file:" . ($i + 1) . ': __DIR__ lasciato com\'è → ' . trim($r);
        }
    }
    $riscrivi($file, $prima, $dopo);
}

// ------------------------------------------------------------------ c. la tabella delle rotte
$fileRotte = 'src/Portale/Instradamento/Rotte.php';
$prima = (string) file_get_contents($SITO . '/' . $fileRotte);
$dopo = $prima;
foreach ($pagine as $nome => $info) {
    if (!$info['guscio']) {
        continue;
    }
    $n = 0;
    $dopo = (string) preg_replace("~'" . preg_quote($nome, '~') . "'~", "'pagine/$nome'", $dopo, -1, $n);
    if ($n === 1) {
        $sostituzioni[$fileRotte]['file dei gusci → pagine/…'] = ($sostituzioni[$fileRotte]['file dei gusci → pagine/…'] ?? 0) + 1;
    } elseif ($n > 1) {
        $errori[] = "$fileRotte: '$nome' compare $n volte, controlla a mano";
        $dopo = $prima;
        break;
    } elseif (!str_contains($dopo, "'pagine/$nome'")) {
        $errori[] = "$fileRotte: il guscio $nome non ha una rotta";
    }
}
$riscrivi($fileRotte, $prima, $dopo);

// ------------------------------------------------------------------ d. chi include una pagina spostata
foreach ($pagine as $nome => $info) {
    foreach ($info['incluso_da'] as $dove) {
        if (!preg_match('~^(.+):(\d+)$~', $dove, $m)) {
            continue;
        }
        [, $f, $riga] = $m;
        $f = isset($pagine[$f]) && !is_file($SITO . '/' . $f) ? 'pagine/' . $f : $f;   // anche chi include può essersi spostato
        $testo = (string) file_get_contents($SITO . '/' . $f);
        $righe = preg_split('~(?<=\n)~', $testo);
        $r = $righe[(int) $riga - 1] ?? '';
        $nuova = (string) preg_replace("~(['\"/])" . preg_quote($nome, '~') . "(['\"])~", '$1pagine/' . $nome . '$2', $r, 1, $n);
        if ($n === 1 && !str_contains($r, 'pagine/' . $nome)) {
            $righe[(int) $riga - 1] = $nuova;
            $riscrivi($f, $testo, implode('', $righe));
            $sostituzioni[$f]["include di $nome → pagine/$nome"] = 1;
        } elseif (!str_contains($r, 'pagine/' . $nome)) {
            $segnalazioni[] = "$f:$riga include $nome ma il percorso non si riconosce: correggilo a mano → " . trim($r);
        }
    }
}

// ------------------------------------------------------------------ riepilogo
echo $secco ? "A SECCO: nessun file è stato toccato\n\n" : '';
echo 'Pagine nell\'elenco: ' . count($pagine) . "\n";
echo 'Spostate ora: ' . count($spostati) . ', già in pagine/: ' . count($giaSpostati) . "\n";
echo 'File riscritti: ' . count($sostituzioni) . "\n";
foreach ($sostituzioni as $f => $tipi) {
    foreach ($tipi as $tipo => $n) {
        echo "  $f: $tipo ($n)\n";
    }
}
echo "\nParziali (non spostati): " . ($parziali === [] ? "nessuno\n" : "\n");
foreach ($parziali as $nome => $chi) {
    echo "  $nome, incluso da " . implode(', ', $chi) . "\n";
}
if ($segnalazioni !== []) {
    echo "\nDA GUARDARE A MANO:\n  " . implode("\n  ", $segnalazioni) . "\n";
}
if ($errori !== []) {
    echo "\nERRORI:\n  " . implode("\n  ", $errori) . "\n";
    exit(1);
}
