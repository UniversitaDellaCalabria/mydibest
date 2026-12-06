<?php
// =========================================================================
// strumenti/importa_librebooking.php - Importazione da LibreBooking (PrenotaDiBEST) nel modulo Risorse (passo R6 di piano_prenotazioni_risorse.md).
//
//   php strumenti/importa_librebooking.php --db=prenotazioni                       PROVA A SECCO: fa tutto, non scrive niente
//   php strumenti/importa_librebooking.php --db=prenotazioni --esegui              importazione vera
//
// Opzioni:
//   --db=NOME                  database di LibreBooking (sullo stesso server: si legge con la connessione del portale, tabelle come `NOME`.resources).
//                              Sul server serve:  GRANT SELECT ON NOME.* TO portale_dibest@localhost;
//   --esegui                   senza, è una PROVA A SECCO: gli stessi passi, annullati alla fine di ogni area (i numeri sono quelli veri, non resta niente)
//   --storico-auto-dal=AAAA-MM-GG   le auto si importano dal giorno indicato in poi (default: 1 gennaio dell'anno scorso); il resto, solo le prenotazioni non finite
//   --file-lb=/percorso        la cartella dei file allegati di LibreBooking (uploads), per copiare gli allegati delle richieste dei laboratori a campioni
//   --anonimo                  il rapporto non contiene nomi né email, solo numeri (per incollarlo in una revisione)
//   --env=FILE                 un file .env diverso da quello del portale (in locale: --env=.env.locale)
//
// Ripetibile: una seconda esecuzione salta quello che c'è già (tabella librebooking_corrispondenze) e importa solo il nuovo: così la sera del passaggio si
// rilancia per prendere le prenotazioni arrivate nel frattempo. NESSUNA EMAIL parte. Il rapporto va a schermo e in cache/import_librebooking_<data>.txt
// (la cartella cache/ non va nel pacchetto e non va nel repository: il rapporto senza --anonimo contiene nomi ed email).
// Come funziona, passo per passo: la descrizione in testa a src/Risorse/LibreBooking/ImportaLibreBooking.php.
// =========================================================================
if (PHP_SAPI !== 'cli') {
    exit;
}
$radice = (string) realpath(__DIR__ . '/..');
chdir($radice);

$opzioni = ['db' => '', 'esegui' => false, 'storico_auto_dal' => '', 'file_lb' => null, 'anonimo' => false];
$fileEnv = null;
foreach (array_slice($argv, 1) as $a) {
    if (str_starts_with($a, '--db=')) {
        $opzioni['db'] = substr($a, 5);
    } elseif ($a === '--esegui') {
        $opzioni['esegui'] = true;
    } elseif (str_starts_with($a, '--storico-auto-dal=')) {
        $opzioni['storico_auto_dal'] = substr($a, 19);
    } elseif (str_starts_with($a, '--file-lb=')) {
        $opzioni['file_lb'] = substr($a, 10);
    } elseif ($a === '--anonimo') {
        $opzioni['anonimo'] = true;
    } elseif (str_starts_with($a, '--env=')) {
        $fileEnv = substr($a, 6);
    } else {
        fwrite(STDERR, "Opzione sconosciuta: $a\nVedi l'intestazione di questo file.\n");
        exit(2);
    }
}
if ($opzioni['db'] === '') {
    fwrite(STDERR, "Indica il database di LibreBooking: --db=prenotazioni (vedi l'intestazione di questo file).\n");
    exit(2);
}
if ($opzioni['storico_auto_dal'] !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $opzioni['storico_auto_dal']) !== 1) {
    fwrite(STDERR, "--storico-auto-dal vuole una data come 2025-01-01.\n");
    exit(2);
}
if ($opzioni['file_lb'] !== null && !is_dir((string) $opzioni['file_lb'])) {
    fwrite(STDERR, "--file-lb: la cartella «{$opzioni['file_lb']}» non esiste.\n");
    exit(2);
}
if ($fileEnv !== null) {
    $percorso = is_file($fileEnv) ? (string) realpath($fileEnv) : $radice . '/' . ltrim($fileEnv, '/\\');
    if (!is_file($percorso)) {
        fwrite(STDERR, "--env: il file «$fileEnv» non esiste.\n");
        exit(2);
    }
    define('FILE_ENV', $percorso);
    define('AMBIENTE_LOCALE', str_ends_with($percorso, '.env.locale'));
}

// L'ambiente del portale: connessione al database, schema aggiornato (anche la tabella delle corrispondenze, v166), contenitore dei servizi
require_once $radice . '/config.php';
require_once $radice . '/functions.php';

use App\Anagrafi\PersonaRepository;
use App\Core\App;
use App\Core\Database;
use App\Core\Orologio;
use App\Core\Sito;
use App\Eventi\AreaRepository;
use App\Infrastructure\Storage\Upload;
use App\Risorse\AllegatiRichieste;
use App\Risorse\DiarioBordoRepository;
use App\Risorse\LibreBooking\ImportaLibreBooking;
use App\Risorse\ResponsabileRisorsaRepository;
use App\Risorse\RichiestaRisorsaRepository;
use App\Risorse\RisorsaRepository;

/** @var mysqli $conn */
$c = App::per($conn);
$importa = new ImportaLibreBooking(
    $c->get(Database::class),
    $c->get(Orologio::class),
    $c->get(AreaRepository::class),
    $c->get(RisorsaRepository::class),
    $c->get(ResponsabileRisorsaRepository::class),
    $c->get(PersonaRepository::class),
    $c->get(DiarioBordoRepository::class),
    $c->get(RichiestaRisorsaRepository::class),
    // soloFileCaricati = false: i file di LibreBooking non arrivano da un modulo web, si copiano da una cartella
    new AllegatiRichieste($c->get(Upload::class), $c->get(Sito::class), false),
    $radice
);

try {
    $rapporto = $importa->importa($opzioni);
} catch (Throwable $e) {
    fwrite(STDERR, 'IMPORTAZIONE FERMATA: ' . $e->getMessage() . "\n");
    exit(1);
}

$testo = $rapporto->testo();
$cartellaCache = $radice . '/cache';
if (!is_dir($cartellaCache)) {
    \App\Core\File::creaCartella($cartellaCache, 0755);
}
$file = $cartellaCache . '/import_librebooking_' . date('Y-m-d_His') . ($opzioni['esegui'] ? '' : '_a_secco') . '.txt';
$scritto = file_put_contents($file, $testo) !== false;
while (ob_get_level() > 0) {
    ob_end_flush();
}
echo $testo;
echo $scritto ? "\nRapporto salvato in " . str_replace($radice . '/', '', $file) . "\n" : "\nATTENZIONE: non sono riuscito a salvare il rapporto in cache/.\n";
exit($rapporto->numero('aree non importate (errore)') > 0 ? 1 : 0);
