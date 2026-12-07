<?php
// strumenti/riordino/file_tolti.php - Passo R4 del riordino della radice (documentazione/piano_riordino_radice.md).
// Legge strumenti/riordino/elenco.txt e scrive strumenti/riordino/file_tolti.txt: i nomi dei file che non stanno più nella radice
// (le righe di tipo «pagina»), uno per riga, nient'altro. Il file entra nel pacchetto: aggiorna-codice (crea_ambiente_prova.sh) e il
// comando per la produzione (modello_istruzioni_aggiornamento.txt) cancellano dalla radice del server proprio questi file, perché il .tgz
// aggiunge ma non toglie e una copia vecchia rimasta nella radice vincerebbe sulla pagina in pagine/ (regola 1 del .htaccess).
//   php strumenti/riordino/file_tolti.php
// Si rifiuta di scrivere se un nome non è un nome semplice «lettere_cifre-trattini.php» o se è uno dei file che restano nella radice.
if (PHP_SAPI !== 'cli') {
    exit;
}
$elenco = __DIR__ . '/elenco.txt';
$uscita = __DIR__ . '/file_tolti.txt';
$righe = file($elenco, FILE_IGNORE_NEW_LINES) ?: [];
$nomi = [];
$restano = [];
foreach ($righe as $riga) {
    $c = explode("\t", $riga);
    if (count($c) < 2) {
        continue;
    }
    if ($c[1] === 'pagina') {
        $nomi[] = $c[0];
    } elseif ($c[1] === 'resta') {
        $restano[] = $c[0];
    }
}
$errori = [];
foreach ($nomi as $n) {
    if (!preg_match('/^[a-zA-Z0-9_-]+\.php$/', $n)) {
        $errori[] = "nome non semplice: «{$n}»";
    }
    if (in_array($n, $restano, true)) {
        $errori[] = "{$n} è anche tra i file che restano nella radice";
    }
}
if ($nomi === []) {
    $errori[] = "nessuna pagina in {$elenco}";
}
if ($errori !== []) {
    fwrite(STDERR, "file_tolti.txt NON scritto:\n  - " . implode("\n  - ", $errori) . "\n");
    exit(1);
}
sort($nomi);
file_put_contents($uscita, implode("\n", $nomi) . "\n");
printf("%s: %d file (restano nella radice: %d)\n", $uscita, count($nomi), count($restano));
