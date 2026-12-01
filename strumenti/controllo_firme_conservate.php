<?php
// =========================================================================
// strumenti/controllo_firme_conservate.php - Da lanciare sul server PRIMA di caricare il pacchetto che toglie la firma remota Aruba:
// dice quante firme del Direttore «conservate» (fatte ma non ancora registrate) stanno in uploads/firme_conservate/. Con il codice nuovo
// nessuno le registra più: se non sono 0 si registrano a mano (si carica il PDF dalla pagina di firma) prima di aggiornare. SOLA LETTURA.
//
//   php strumenti/controllo_firme_conservate.php [cartella del portale]
//
// Sta in piedi da solo (nessuna classe del portale, né .env né database): si può copiare sul server così com'è e indicargli la cartella.
// Stampa una riga. Esce con 0 se si può aggiornare, 1 se ci sono firme da registrare, 2 se non ha potuto controllare (mai uno «0» falso).
// =========================================================================
if (PHP_SAPI !== 'cli') {
    exit;
}
$radice = rtrim($argv[1] ?? dirname(__DIR__), '/\\');
if (!is_file($radice . '/config.php') || !is_dir($radice . '/uploads')) {
    echo "NON CONTROLLATO: $radice non è la cartella del portale (indicala: php controllo_firme_conservate.php /percorso/del/portale).\n";
    exit(2);
}
$cartella = $radice . '/uploads/firme_conservate';
$file = [];
if (file_exists($cartella)) {
    $file = is_readable($cartella) ? @scandir($cartella) : false;
    if ($file === false) {
        echo "NON CONTROLLATO: $cartella non si legge con questo utente (rilancia con sudo).\n";
        exit(2);
    }
}
// Una firma conservata è una coppia .pdf + .json con lo stesso nome: conta anche se ne è rimasto uno solo
$firme = [];
foreach ($file as $f) {
    if (preg_match('/^((fsl|tesi)_(\d+)_[a-f0-9]{12}_[a-f0-9]{12})\.(pdf|json)$/', $f, $m)) {
        $firme[$m[1]] = ($m[2] === 'fsl' ? 'convenzione FSL, compilazione ' : 'convenzione di tesi ') . $m[3];
    }
}
if ($firme === []) {
    echo "Firme conservate non registrate: 0 (si può aggiornare).\n";
    exit(0);
}
echo 'Firme conservate non registrate: ' . count($firme) . ' - NON aggiornare: registrale prima (' . implode('; ', $firme) . ") in $cartella\n";
exit(1);
