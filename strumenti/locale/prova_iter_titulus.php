<?php
// =========================================================================
// Passo I2 di documentazione/piano_iter_approva_firma.md: prova A MANO dell'iter «approva e firma» nel Titulus di PRE-PRODUZIONE.
// Non tocca il portale: non legge il database né il file .env, non scrive registri. Usa il connettore protocollo/php-titulus-utility.
//
//   php -d extension=soap strumenti/locale/prova_iter_titulus.php avvia --pdf=<file> --tipo=arrivo|partenza --classif=<es. 05/06>
//        [--repertorio=ConvTSP|RCDIBEST] [--fascicolo=<numero> --anno=<aaaa> --rpa=<matricola>] [--rpa-nome="Cognome Nome"]
//        [--esterno="<nome>" --pec=<indirizzo>] [--cf=<codice fiscale o partita IVA>] [--uo=<codice UOR, es. 2014 o 2014.2>]
//        [--oggetto="…"] [--voce="Iter Approva e Firma"]
//        Documento in BOZZA con la voce d'indice e avvio dell'iter. Prima di scrivere mostra che cosa manda e chiede «sì».
//   … prova_iter_titulus.php leggi <nrecord> [--cartella=<dove salvare gli XML>]
//        Tutto ciò che Titulus dice del documento (getRecordInfos e loadDocument). Solo lettura.
//   … prova_iter_titulus.php scarica <nrecord> --cartella=<dove salvare i file> [--inviato=<il PDF mandato con «avvia»>]
//        Scarica i file del documento e ne controlla le firme. Solo lettura.
//
// Le cartelle di --cartella devono stare FUORI dal progetto e da Google Drive.
// Credenziali SOLO da variabili d'ambiente: TITULUS_URL_WS, TITULUS_USERNAME, TITULUS_PASSWORD, TITULUS_AOO (e, se serve, TITULUS_AUTORE).
// Non si scrivono su file e non si stampano. Qualunque indirizzo che non sia di pre-produzione (.pp.cineca.it) viene rifiutato.
// Esce con 0 se è andato a buon fine, 1 se no, 2 se il comando è scritto male.
// =========================================================================
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit;
}

$radiceProgetto = dirname(__DIR__, 2);
require_once $radiceProgetto . '/protocollo/php-titulus-utility/autoload.php';
require_once $radiceProgetto . '/src/autoload.php';

use App\Core\Ambiente;
use App\Infrastructure\Pdf\FirmePades;
use App\Infrastructure\Pdf\MessaggiFirma;
use App\Protocollo\ServizioProtocollo;
use App\Tutorato\VerificaPdfFirmato;
use Unical\Titulus\AllegatoTitulus;
use Unical\Titulus\CatalogoTitulus;
use Unical\Titulus\ConfigTitulus;
use Unical\Titulus\DocumentoDaProtocollare;
use Unical\Titulus\FabbricaClienteSoap;
use Unical\Titulus\FabbricaClienteTitulus;
use Unical\Titulus\ParametriProtocollo;
use Unical\Titulus\ServizioTitulus;

/** I tre comandi. La fabbrica del collegamento e i flussi di ingresso e uscita arrivano da fuori, così si prova con un Titulus finto. */
final class ProvaIterTitulus
{
    private const VOCE = 'Iter Approva e Firma';
    private const OPZIONI = [
        'avvia' => ['pdf', 'tipo', 'classif', 'repertorio', 'fascicolo', 'anno', 'rpa', 'rpa-nome', 'esterno', 'pec', 'cf', 'uo', 'voce', 'oggetto'],
        'leggi' => ['cartella'],
        'scarica' => ['cartella', 'inviato'],
    ];
    /** Le voci di Titulus che il passo I2 deve trovare: titolo => ciò che si cerca nel percorso (elementi e attributi). */
    private const ARGOMENTI = [
        'Numeri e repertorio' => 'num_prot|nrecord|repertorio|num_rep|numero_rep',
        'Stato dell\'iter' => 'bozza|iter|workflow|\bwf|_wf|actionflow|stato|status|task|attivit|step',
        'Classificazione e voce d\'indice' => 'classif|voce_indice',
        'Fascicolo' => 'fascicol|folder',
        'Destinatari e uffici' => 'rif_estern|rif_intern|destinatar|mittente',
        'Rifiuto e motivo' => 'rifiut|respin|respint|reject|motiv|annull|restitu',
        'PEC e invii' => 'pec|interop|segnatura|spedi|invio|inviat|email|ricevut|messagg|mail',
        'Firme e file' => 'firma|sign|:file|/file',
        'Storia' => 'storia|history|log',
    ];

    /** @var list<string> */
    private array $segreti = [];
    private string $utente = '';

    /**
     * @param resource $ingresso
     * @param resource $uscita
     */
    public function __construct(private FabbricaClienteTitulus $fabbrica, private $ingresso, private $uscita, private string $radice)
    {
    }

    /** @param list<string> $argomenti senza il nome dello script */
    public function esegui(array $argomenti): int
    {
        $comando = (string) array_shift($argomenti);
        if (!isset(self::OPZIONI[$comando])) {
            $this->riga('Uso: php -d extension=soap strumenti/locale/prova_iter_titulus.php avvia|leggi|scarica … (le opzioni sono nell\'intestazione del file).');

            return 2;
        }
        $opzioni = [];
        $posizionali = [];
        foreach ($argomenti as $a) {
            if (preg_match('/^--([a-z-]+)=(.*)$/su', $a, $m) === 1 && in_array($m[1], self::OPZIONI[$comando], true)) {
                $opzioni[$m[1]] = trim($m[2]);
            } elseif (!str_starts_with($a, '--')) {
                $posizionali[] = trim($a);
            } else {
                $this->riga("Opzione non riconosciuta per «{$comando}»: " . mb_substr($a, 0, 60) . ' (si scrive --nome=valore).');

                return 2;
            }
        }
        if ($comando === 'avvia' ? $posizionali !== [] : (count($posizionali) !== 1 || preg_match('/^[A-Za-z0-9._\/-]{1,100}$/', $posizionali[0]) !== 1)) {
            $this->riga($comando === 'avvia' ? 'C\'è un argomento di troppo: ' . mb_substr($posizionali[0], 0, 60) . ' (un valore con spazi va tra virgolette).'
                : "«{$comando}» vuole un solo numero di record (nrecord).");

            return 2;
        }

        // --- Credenziali e blocco sulla pre-produzione, prima di qualsiasi altra cosa ------------------------------------------
        $config = ConfigTitulus::daAmbiente();
        $password = (string) (getenv('TITULUS_PASSWORD') ?: '');
        $mancanti = array_filter(['TITULUS_URL_WS' => $config->urlWs, 'TITULUS_USERNAME' => $config->username, 'TITULUS_PASSWORD' => $password, 'TITULUS_AOO' => $config->aoo], static fn (string $v): bool => trim($v) === '');
        if ($mancanti !== []) {
            $this->riga('Mancano le variabili d\'ambiente: ' . implode(', ', array_keys($mancanti)) . '.');

            return 2;
        }
        $this->segreti = [$password, base64_encode($config->username . ':' . $password)];
        $this->utente = $config->username;
        if ((new Ambiente(true))->titulusVietato($config->urlWs) !== null) {
            $this->riga('Rifiuto: l\'indirizzo in TITULUS_URL_WS non è di pre-produzione (il nome del server deve finire con «' . Ambiente::SEGNO_TITULUS_PREPROD . '»). Non ho fatto nessuna chiamata.');

            return 1;
        }
        $this->riga('Titulus di PRE-PRODUZIONE: ' . (string) parse_url($config->urlWs, PHP_URL_HOST) . ' — AOO ' . $config->aoo);
        $titulus = new ServizioTitulus($config, $password, $this->fabbrica);

        return match ($comando) {
            'avvia' => $this->avvia($titulus, $config, $opzioni),
            'leggi' => $this->leggi($titulus, $config, $password, $posizionali[0], $opzioni),
            'scarica' => $this->scarica($titulus, $posizionali[0], $opzioni),
        };
    }

    // --- avvia ----------------------------------------------------------------------------------------------------------------

    /** @param array<string, string> $o */
    private function avvia(ServizioTitulus $titulus, ConfigTitulus $config, array $o): int
    {
        $tipo = strtolower($o['tipo'] ?? '');
        if (!in_array($tipo, ['arrivo', 'partenza'], true)) {
            $this->riga('Serve --tipo=arrivo oppure --tipo=partenza.');

            return 2;
        }
        if (preg_match('#^0*(\d{1,2})[/.-]0*(\d{1,2})$#', $o['classif'] ?? '', $m) !== 1) {
            $this->riga('Serve --classif, per esempio --classif=05/06.');

            return 2;
        }
        $classif = $m[1] . '/' . $m[2]; // la forma del catalogo, la stessa che manda il portale
        $voceClassif = '';
        foreach (CatalogoTitulus::TITOLARIO as $gruppo) {
            $voceClassif = $gruppo[$classif] ?? $voceClassif;
        }
        $file = $o['pdf'] ?? '';
        if ($file === '' || !is_file($file) || (int) filesize($file) > ServizioProtocollo::MAX_BYTE_FILE) {
            $this->riga('Serve --pdf con un file che esiste e non supera 30 MB.');

            return 2;
        }
        $pdf = (string) file_get_contents($file);
        if (!str_starts_with($pdf, '%PDF-')) {
            $this->riga('Il file di --pdf non è un PDF.');

            return 2;
        }
        $fascicolo = $o['fascicolo'] ?? '';
        $anno = $o['anno'] ?? '';
        if ($anno !== '' && ($fascicolo === '' || preg_match('/^\d{4}$/', $anno) !== 1 || (preg_match('/^(\d{4})-/', $fascicolo, $a) === 1 && $a[1] !== $anno))) {
            $this->riga('--anno vale solo insieme a --fascicolo, deve avere quattro cifre ed essere lo stesso anno scritto nel numero del fascicolo.');

            return 2;
        }
        $uo = ($o['uo'] ?? '') !== '' ? $o['uo'] : '2014';
        $nomeEsterno = ($o['esterno'] ?? '') !== '' ? $o['esterno'] : 'Destinatario di prova MyDiBEST';
        $cf = ($o['cf'] ?? '') !== '' ? $o['cf'] : ($tipo === 'partenza' ? '00000000000' : '');
        $pec = $o['pec'] ?? '';
        if ($pec !== '' && filter_var($pec, FILTER_VALIDATE_EMAIL) === false) {
            $this->riga('--pec non è un indirizzo email valido.');

            return 2;
        }
        $oggetto = ($o['oggetto'] ?? '') !== '' ? $o['oggetto'] : 'PROVA iter approva e firma MyDiBEST - documento non valido - ' . date('d/m/Y H:i');
        $voce = ($o['voce'] ?? '') !== '' ? $o['voce'] : self::VOCE;
        $parametri = new ParametriProtocollo(
            tipo: $tipo,
            uo: $uo,
            codTitolario: $classif,
            rpaNome: $o['rpa-nome'] ?? '',
            azione: 'iter',
            rpaMatricola: $o['rpa'] ?? '',
            voceIndice: $voce,
            codRepertorio: $o['repertorio'] ?? '',
            fascicoloNumero: $fascicolo,
        );
        try {
            $allegato = AllegatoTitulus::crea(basename($file), $pdf);
        } catch (InvalidArgumentException $e) {
            $this->riga($e->getMessage());

            return 2;
        }
        $documento = new DocumentoDaProtocollare($oggetto, $allegato, esterno: ['nome' => $nomeEsterno, 'codice_fiscale' => $cf, 'email' => $pec]);
        $errore = $parametri->controlla($documento);
        if ($errore !== null) {
            $this->riga($errore);

            return 2;
        }
        $firme = MessaggiFirma::senzaMarche((new FirmePades())->firmePades($pdf));

        $this->riga();
        $this->riga('== Che cosa mando (documento in BOZZA + avvio dell\'iter) ==');
        foreach ([
            'verso' => $tipo,
            'voce d\'indice' => $voce,
            'repertorio' => $parametri->codRepertorio !== '' ? $parametri->codRepertorio : '(nessuno)',
            'classificazione' => $classif . ($voceClassif !== '' ? ' — ' . $voceClassif : ' — ATTENZIONE: non è nel catalogo del connettore') . ' (scritta «' . $o['classif'] . '»)',
            'ufficio (UOR)' => $uo . ' — ' . $parametri->nomeUfficio(),
            'RPA' => $parametri->rpaNome === '' && $parametri->rpaMatricola === '' ? '(non indicato: Titulus potrebbe rifiutare; usa --rpa-nome e --rpa)'
                : trim(($parametri->rpaNome !== '' ? $parametri->rpaNome : '(senza nome)') . ($parametri->rpaMatricola !== '' ? ', matricola ' . $parametri->rpaMatricola : ', senza matricola')),
            'fascicolo' => $fascicolo !== '' ? $fascicolo . ' (inserimento dopo il salvataggio; l\'anno non si manda, è nel numero)' : '(nessuno)',
            $tipo === 'arrivo' ? 'mittente' : 'destinatario' => $nomeEsterno . (($o['esterno'] ?? '') === '' ? ' (predefinito)' : ''),
            'codice fiscale' => $cf !== '' ? $cf . (($o['cf'] ?? '') === '' ? ' (finto, predefinito)' : '') : '(nessuno)',
            'email / PEC' => $pec !== '' ? $pec : '(nessuna)',
            'oggetto' => mb_strtoupper($oggetto),
            'file' => $allegato->nomeFile . ' — ' . number_format(strlen($pdf), 0, ',', '.') . ' byte, ' . count($firme) . ' firme',
            'SHA-256 del file' => hash('sha256', $pdf),
        ] as $nome => $valore) {
            $this->riga(sprintf('  %-18s %s', $nome, $valore));
        }
        if ($firme === []) {
            $this->riga('  ATTENZIONE: nel PDF non c\'è nessuna firma. La prova serve con un PDF già firmato da una persona.');
        }
        $this->riga();
        $this->scrivi('Scrivo in Titulus di pre-produzione? Scrivi «sì» (va bene anche «si») per continuare: ');
        $risposta = mb_strtolower(trim((string) fgets($this->ingresso), " \t\r\n"), '8bit');
        // «ì» arriva diversa secondo la console (UTF-8, CP850): si accetta qualunque lettera accentata dopo la «s»
        if (preg_match('/^s(i|[\x80-\xFF]{1,3})$/', $risposta) !== 1) {
            $this->riga('Non confermato: non ho mandato niente.');

            return 1;
        }

        $esito = $titulus->avviaIter($documento, $parametri);
        $this->riga();
        $this->riga('== Risposta di Titulus ==');
        $this->riga('  esito:      ' . ($esito->ok ? 'riuscito' : ($esito->incerto ? 'INCERTO' : 'NON riuscito')));
        $this->riga('  messaggio:  ' . $esito->messaggio);
        $this->riga('  nrecord:    ' . ($esito->nrecord !== '' ? $esito->nrecord : '(nessuno)'));
        $this->riga('  num_prot:   ' . ($esito->numProt !== '' ? $esito->numProt : '(nessuno, com\'è giusto per una bozza)'));
        $this->riga('  indirizzo:  ' . ($esito->url !== '' ? $esito->url : '(nessuno)'));
        if ($esito->ok) {
            $this->riga();
            $this->riga('Annota il nrecord. Poi: leggi ' . $esito->nrecord);
        } elseif ($esito->incerto) {
            $this->riga('Controlla in Titulus se la bozza c\'è PRIMA di riprovare.');
        }

        return $esito->ok ? 0 : 1;
    }

    // --- leggi ----------------------------------------------------------------------------------------------------------------

    /** @param array<string, string> $o */
    private function leggi(ServizioTitulus $titulus, ConfigTitulus $config, string $password, string $nrecord, array $o): int
    {
        $cartella = null;
        if (($o['cartella'] ?? '') !== '' && ($cartella = $this->cartella($o['cartella'])) === null) {
            return 2;
        }
        $cliente = $this->fabbrica->crea($config, $password);
        $riuscite = 0;
        $this->riga();
        $this->riga("== infoRecord $nrecord (gli attributi che il portale legge) ==");
        try {
            $info = $cliente->infoRecord($nrecord);
            foreach ($info as $k => $v) {
                $this->riga("  $k = $v");
            }
            if ($info === []) {
                $this->riga('  (nessun attributo)');
            }
        } catch (Throwable $e) {
            $this->riga('  non riuscito: ' . $e->getMessage());
        }

        $nomi = ['record' => 'getRecordInfos', 'documento' => 'loadDocument'];
        foreach ($titulus->xmlCompleti($nrecord) as $quale => $r) {
            $this->riga();
            $this->riga("================ {$nomi[$quale]} ($quale) ================");
            if (!$r['ok']) {
                $this->riga('  non riuscito: ' . $r['messaggio']);
                continue;
            }
            $riuscite++;
            $dom = $this->dom($r['xml']);
            if ($dom === null) {
                $this->riga('  La risposta non è un XML leggibile (o ha un DOCTYPE). Testo così com\'è:');
                $this->riga($r['xml']);
            } else {
                $this->voci($dom);
                $this->riga();
                $this->riga('-- XML completo --');
                $this->riga((string) $dom->saveXML());
            }
            if ($cartella !== null) {
                $nome = 'titulus_' . $this->sicuro($nrecord) . '_' . $quale . '_' . date('Ymd_His') . '.xml';
                $this->riga($this->salva($cartella, $nome, $this->maschera($r['xml'])));
            }
        }

        $this->riga();
        try {
            $this->riga('getDocumentURL: ' . ((string) $cliente->urlDocumento($nrecord) ?: '(nessun indirizzo)'));
        } catch (Throwable $e) {
            $this->riga('getDocumentURL non riuscito: ' . $e->getMessage());
        }

        return $riuscite > 0 ? 0 : 1;
    }

    private function dom(string $xml): ?DOMDocument
    {
        if (strlen($xml) > 5_000_000 || preg_match('/<!\s*(DOCTYPE|ENTITY)/i', $xml) === 1) {
            return null;
        }
        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = false;
        $dom->formatOutput = true;
        $prima = libxml_use_internal_errors(true);
        $letto = $dom->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prima);

        return $letto ? $dom : null;
    }

    /** Le voci che interessano, raggruppate, con il percorso completo di ognuna. */
    private function voci(DOMDocument $dom): void
    {
        $voci = [];
        $visita = function (DOMElement $e, string $percorso) use (&$visita, &$voci): void {
            $percorso .= '/' . $e->nodeName;
            $testo = '';
            $figli = [];
            foreach ($e->childNodes as $n) {
                if ($n instanceof DOMElement) {
                    $figli[] = $n;
                } elseif ($n instanceof DOMText) {
                    $testo .= $n->textContent;
                }
            }
            $attributi = 0;
            foreach ($e->attributes ?? [] as $a) {
                $voci[] = [$percorso . '/@' . $a->nodeName, $a->nodeValue ?? ''];
                $attributi++;
            }
            if (trim($testo) !== '') {
                $voci[] = [$percorso, trim($testo)];
            } elseif ($attributi === 0 && $figli === []) {
                $voci[] = [$percorso, '(vuoto)'];
            }
            foreach ($figli as $f) {
                $visita($f, $percorso);
            }
        };
        if ($dom->documentElement !== null) {
            $visita($dom->documentElement, '');
        }
        foreach (self::ARGOMENTI as $titolo => $cerca) {
            $this->riga("-- $titolo --");
            $trovate = array_filter($voci, static fn (array $v): bool => preg_match('~' . $cerca . '~i', $v[0]) === 1);
            foreach ($trovate as [$p, $v]) {
                $v = (string) preg_replace('/\s+/', ' ', $v);
                $this->riga('  ' . $p . ' = ' . (mb_strlen($v) > 200 ? mb_substr($v, 0, 200) . '…' : $v));
            }
            if ($trovate === []) {
                $this->riga('  (niente)');
            }
        }
    }

    // --- scarica --------------------------------------------------------------------------------------------------------------

    /** @param array<string, string> $o */
    private function scarica(ServizioTitulus $titulus, string $nrecord, array $o): int
    {
        if (($o['cartella'] ?? '') === '') {
            $this->riga('Serve --cartella=<dove salvare i file>, fuori dal progetto e da Google Drive.');

            return 2;
        }
        $inviato = null;
        $nomeInviato = '';
        if (($o['inviato'] ?? '') !== '') {
            if (!is_file($o['inviato'])) {
                $this->riga('Il file di --inviato non c\'è.');

                return 2;
            }
            $inviato = (string) file_get_contents($o['inviato']);
            $nomeInviato = basename($o['inviato']);
        }
        if (($cartella = $this->cartella($o['cartella'])) === null) {
            return 2;
        }
        $elenco = $titulus->fileDelDocumento($nrecord);
        $this->riga();
        $this->riga($elenco['messaggio']);
        if (!$elenco['ok']) {
            return 1;
        }

        $segnati = array_values(array_filter($elenco['file'], static fn (array $f): bool => $f['principale']));
        $principale = count($segnati) === 1 ? $segnati[0] : (count($elenco['file']) === 1 ? $elenco['file'][0] : ServizioProtocollo::riconosciPrincipale($elenco['file'], $nomeInviato));
        if ($principale === null) {
            $this->riga('Non riesco a capire quale è il file principale: li scarico e li controllo tutti.');
        }
        if ($inviato !== null) {
            $this->riga('File inviato: ' . $nomeInviato . ' — ' . number_format(strlen($inviato), 0, ',', '.') . ' byte, '
                . count(MessaggiFirma::senzaMarche((new FirmePades())->firmePades($inviato))) . ' firme, SHA-256 ' . hash('sha256', $inviato));
        } else {
            $this->riga('Senza --inviato non posso confrontare con il file mandato.');
        }

        $guasti = 0;
        foreach ($elenco['file'] as $i => $f) {
            $this->riga();
            $this->riga('== [' . ($i + 1) . '] ' . $f['titolo'] . ($principale !== null && $f['fileId'] === $principale['fileId'] ? '  (FILE PRINCIPALE)' : '') . ' ==');
            $r = $titulus->scaricaFile($f['fileId']);
            if (!$r['ok']) {
                $this->riga('  non scaricato: ' . $r['messaggio']);
                $guasti++;
                continue;
            }
            $c = $r['contenuto'];
            $sha = hash('sha256', $c);
            $pdf = str_starts_with($c, '%PDF-');
            $p7m = !$pdf && (str_starts_with($c, "\x30\x80") || str_starts_with($c, "\x30\x82") || str_ends_with(strtolower($f['titolo']), '.p7m'));
            $this->riga('  byte:    ' . number_format(strlen($c), 0, ',', '.'));
            $this->riga('  SHA-256: ' . $sha);
            $this->riga('  impronta dichiarata da Titulus: ' . ($f['sha256'] === null ? 'assente' : ($f['sha256'] === $sha ? 'coincide' : 'DIVERSA (' . $f['sha256'] . ')')));
            $this->riga('  ' . $this->salva($cartella, 'titulus_' . $this->sicuro($nrecord) . '_' . ($i + 1) . '_' . substr($sha, 0, 10) . ($pdf ? '.pdf' : ($p7m ? '.p7m' : '.bin')), $c));
            if (!$pdf) {
                $this->riga('  formato: ' . ($p7m ? 'NON è un PDF: sembra un .p7m (firma CAdES)' : 'NON è un PDF'));
                continue;
            }
            $this->firme($c);
            if ($inviato !== null) {
                $this->confronto($inviato, $c);
            }
        }

        return $guasti === 0 ? 0 : 1;
    }

    /** Ogni firma del PDF, con l'integrità controllata sulla versione del file che finisce con quella firma. */
    private function firme(string $pdf): void
    {
        $lettore = new FirmePades();
        $verifica = new VerificaPdfFirmato($lettore);
        $voci = $lettore->firmePades($pdf);
        $vere = count(MessaggiFirma::senzaMarche($voci));
        $this->riga('  formato: PDF' . ($vere > 0 ? ' con firme PAdES' : ' senza firme') . ' — firme: ' . $vere . ', marche temporali: ' . (count($voci) - $vere));
        foreach ($voci as $n => $v) {
            $testa = '   ' . ($n + 1) . ') ' . ($v['marca_temporale'] ? 'marca temporale' : 'firma') . ', ' . ($v['subfilter'] ?: 'formato sconosciuto')
                . ($v['data'] !== '' ? ', ' . $v['data'] : '') . ', struttura ' . ($v['valida_struttura'] ? 'integra' : 'NON integra') . ', copre tutto il file: ' . ($v['copre_tutto'] ? 'sì' : 'no');
            $this->riga($testa);
            if ($v['marca_temporale'] || !$v['valida_struttura']) {
                continue;
            }
            $x = $verifica->analizza(substr($pdf, 0, (int) $v['fine']));
            $this->riga('      firmatario: ' . ($x['nome'] !== '' ? $x['nome'] : ($v['nome'] !== '' ? $v['nome'] . ' (dal PDF, non dal certificato)' : '(non leggibile)'))
                . ($x['cf'] !== '' ? ', codice fiscale nel certificato' : '') . ($x['emittente'] !== '' ? ', emesso da ' . $x['emittente'] : ''));
            $this->riga('      integrità: ' . match ($x['integra']) {
                true => 'integra (il contenuto firmato non è stato alterato)',
                false => 'NON verificata: il controllo crittografico non è riuscito',
                null => 'non verificabile da qui',
            });
        }
        if ($vere > 0 && ($avvisi = MessaggiFirma::avvisi($voci)) !== '') {
            $this->riga('  avvisi: ' . $avvisi);
        }
    }

    private function confronto(string $inviato, string $c): void
    {
        $lettore = new FirmePades();
        $prima = count(MessaggiFirma::senzaMarche($lettore->firmePades($inviato)));
        $dopo = count(MessaggiFirma::senzaMarche($lettore->firmePades($c)));
        if ($c === $inviato) {
            $this->riga('  rispetto al file inviato: IDENTICO (stessa SHA-256: nessuna firma aggiunta)');
        } elseif (strncmp($c, $inviato, strlen($inviato)) === 0) {
            $this->riga('  rispetto al file inviato: DIVERSO, ma comincia con gli stessi byte (aggiunta in coda: le firme di prima sono intatte); firme ' . $prima . ' → ' . $dopo);
        } else {
            $this->riga('  rispetto al file inviato: DIVERSO e RISCRITTO (non comincia con i byte inviati); firme ' . $prima . ' → ' . $dopo);
        }
        $verifica = new VerificaPdfFirmato($lettore);
        foreach (['larga (firma del Direttore)' => false, 'severa' => true] as $nome => $severo) {
            [$errore, $info] = $verifica->verifica($inviato, $c, '', $severo);
            $this->riga('  verifica ' . $nome . ': ' . ($errore !== null ? 'RIFIUTATO — ' . $errore : 'accettato' . (($info['avviso'] ?? '') !== '' ? ' con avviso: ' . $info['avviso'] : '')));
        }
    }

    // --- file e uscita --------------------------------------------------------------------------------------------------------

    /** La cartella indicata, creata se serve; null (con il motivo già scritto) se sta nel progetto o in Google Drive. */
    private function cartella(string $percorso): ?string
    {
        $percorso = rtrim($percorso, '/\\');
        $esiste = is_dir($percorso);
        $base = realpath($esiste ? $percorso : dirname($percorso));
        if ($percorso === '' || $base === false) {
            $this->riga('--cartella: la cartella che la deve contenere non esiste.');

            return null;
        }
        $assoluto = str_replace('\\', '/', $esiste ? $base : $base . '/' . basename($percorso));
        $progetto = str_replace('\\', '/', (string) realpath($this->radice));
        $nuvola = '~(^|/)(il mio drive|my drive|google drive|drive condivisi|shared drives|onedrive[^/]*|dropbox)(/|$)~iu';
        $dentro = stripos($assoluto . '/', rtrim($progetto, '/') . '/') === 0;
        // Il progetto sta su un disco di Google Drive (es. G:): tutto quel disco è Drive
        $stessoDisco = preg_match($nuvola, $progetto) === 1 && preg_match('/^[A-Za-z]:/', $progetto) === 1 && strncasecmp($assoluto, $progetto, 2) === 0;
        if ($dentro || $stessoDisco || preg_match($nuvola, $assoluto) === 1) {
            $this->riga('--cartella: scegli una cartella FUORI dal progetto e da Google Drive (per esempio C:\\prova_iter).');

            return null;
        }
        if (!$esiste && !@mkdir($assoluto, 0700) && !is_dir($assoluto)) {
            $this->riga('--cartella: non riesco a crearla.');

            return null;
        }

        return $assoluto;
    }

    /** Mai sopra un file che c'è già. */
    private function salva(string $cartella, string $nome, string $contenuto): string
    {
        $percorso = $cartella . '/' . $nome;
        if (file_exists($percorso)) {
            return 'c\'era già, non l\'ho toccato: ' . $percorso;
        }

        return @file_put_contents($percorso, $contenuto) === strlen($contenuto) ? 'salvato: ' . $percorso : 'NON salvato: non riesco a scrivere ' . $percorso;
    }

    private function sicuro(string $s): string
    {
        return (string) preg_replace('/[^A-Za-z0-9._-]/', '_', $s);
    }

    /** La password ovunque; l'utente solo quando sta da solo, così non si cancellano pezzi di parole o di nomi di file. */
    private function maschera(string $testo): string
    {
        $testo = str_replace($this->segreti, '***', $testo);

        return $this->utente === '' ? $testo : (string) preg_replace('/(?<![A-Za-z0-9_.-])' . preg_quote($this->utente, '/') . '(?![A-Za-z0-9_-]|\.[A-Za-z0-9])/', '***', $testo);
    }

    /** A schermo mai le credenziali né caratteri di controllo (i testi arrivano da fuori). */
    private function scrivi(string $testo): void
    {
        fwrite($this->uscita, (string) preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', '', $this->maschera($testo)));
    }

    private function riga(string $testo = ''): void
    {
        $this->scrivi($testo . "\n");
    }
}

// Chi vuole usare la classe con un Titulus finto definisce PROVA_ITER_SENZA_AVVIO prima di includere il file
if (!defined('PROVA_ITER_SENZA_AVVIO')) {
    error_reporting(E_ALL);
    ini_set('display_errors', 'stderr');
    ini_set('memory_limit', '512M');
    date_default_timezone_set('Europe/Rome');
    if (function_exists('sapi_windows_cp_set') && stream_isatty(STDOUT)) {
        sapi_windows_cp_set(65001);
    }
    exit((new ProvaIterTitulus(new FabbricaClienteSoap(), STDIN, STDOUT, $radiceProgetto))->esegui(array_slice($argv, 1)));
}
