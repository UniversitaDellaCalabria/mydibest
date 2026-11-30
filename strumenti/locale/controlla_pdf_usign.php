<?php

declare(strict_types=1);

// Strumento locale (non va sul server): un PDF scaricato da U-Sign passa i controlli che il portale fa oggi sui PDF firmati?
// Usa le stesse classi delle pagine di firma (FirmePades, VerificaPdfFirmato::verifica); non apre il database e non registra nulla.
// Uso: php strumenti/locale/controlla_pdf_usign.php <originale.pdf> <firmato.pdf>
// Esce con 0 se il firmato passa la verifica severa, 1 altrimenti.

use App\Infrastructure\Pdf\FirmePades;
use App\Infrastructure\Pdf\MessaggiFirma;
use App\Tutorato\VerificaPdfFirmato;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

if ($argc !== 3) {
    echo "Uso: php strumenti/locale/controlla_pdf_usign.php <originale.pdf> <firmato.pdf>\n\n",
        "  originale.pdf   il PDF come è stato caricato su U-Sign\n",
        "  firmato.pdf     quello scaricato da U-Sign dopo la firma\n\n",
        "Stampa le firme PAdES del firmato e l'esito del controllo «stesso PDF con una firma in più» delle pagine di firma.\n";
    exit(1);
}

require dirname(__DIR__, 2) . '/src/autoload.php';

$leggi = static function (string $percorso): string {
    $dati = is_file($percorso) ? file_get_contents($percorso) : false;
    if ($dati === false || $dati === '') {
        echo "Non riesco a leggere il file (o è vuoto): $percorso\n";
        exit(1);
    }

    return $dati;
};
$prima = $leggi($argv[1]);
$dopo = $leggi($argv[2]);

$firme = new FirmePades();
$verifica = new VerificaPdfFirmato($firme);
$siNo = static fn (bool $v): string => $v ? 'sì' : 'no';

$prime = $firme->firmePades($prima);
$trovate = $firme->firmePades($dopo);
echo 'Originale: ', strlen($prima), ' byte, firme PAdES: ', count(MessaggiFirma::senzaMarche($prime)), "\n";
echo 'Firmato:   ', strlen($dopo), ' byte, firme PAdES: ', count(MessaggiFirma::senzaMarche($trovate)),
    ', marche temporali: ', count($trovate) - count(MessaggiFirma::senzaMarche($trovate)), "\n";

foreach ($trovate as $n => $f) {
    echo "\nFirma ", $n + 1, $f['marca_temporale'] ? ' (marca temporale, non è una firma)' : '', $n >= count($prime) ? ' · nuova' : ' · c\'era già', "\n";
    echo '  formato: ', $f['subfilter'] ?: '(sconosciuto)', "\n";
    $data = DateTimeImmutable::createFromFormat('YmdHis', (string) $f['data']);
    echo '  data dichiarata nel PDF: ', $data ? $data->format('d/m/Y H:i:s') : '(assente)', "\n";
    echo '  struttura valida: ', $siNo($f['valida_struttura']), '; copre tutto il file: ', $siNo($f['copre_tutto']), "\n";
    if ($f['marca_temporale']) {
        continue;
    }
    // analizza() guarda l'ultima firma: per ciascuna le si dà il file com'era quando è stata apposta
    $info = $f['valida_struttura'] ? $verifica->analizza(substr($dopo, 0, (int) $f['fine'])) : ['integra' => null, 'nome' => '', 'emittente' => ''];
    echo '  firmatario: ', $info['nome'] ?: ($f['nome'] ?: '(non letto)'), $info['emittente'] !== '' ? ' (certificato di ' . $info['emittente'] . ')' : '', "\n";
    echo '  valida (integrità crittografica): ', $info['integra'] === null ? 'non controllabile' : $siNo($info['integra'] && $f['valida_struttura']), "\n";
}
if ($trovate === []) {
    echo "\nNel firmato non c'è nessuna firma PAdES leggibile.\n";
}

// Il motivo di un rifiuto il controllo lo scrive nel log: lo si raccoglie in un file temporaneo per mostrarlo
$log = (string) tempnam(sys_get_temp_dir(), 'cu');
ini_set('log_errors', '1');
ini_set('error_log', $log);

echo "\nControllo «stesso PDF con una firma in più» (VerificaPdfFirmato::verifica)\n";
$esito = 1;
foreach ([
    'Verifica severa (pratiche, verbali, lettere e dichiarazioni del tutorato)' => true,
    'Verifica larga (solo la firma del Direttore sulle convenzioni FSL e di tesi)' => false,
] as $titolo => $severo) {
    file_put_contents($log, '');
    [$errore, $info] = $verifica->verifica($prima, $dopo, '', $severo);
    echo "\n$titolo\n  esito: ", $errore === null ? 'SUPERATA' : 'RIFIUTATA: ' . $errore, "\n";
    if (($info['avviso'] ?? '') !== '') {
        echo '  avviso per l\'ufficio: ', $info['avviso'], "\n";
    }
    if ($errore !== null && preg_match('/motivo=.*$/m', (string) file_get_contents($log), $m)) {
        echo '  ', rtrim($m[0]), "\n";
    }
    if ($severo && $errore === null) {
        $esito = 0;
    }
}
@unlink($log);

exit($esito);
