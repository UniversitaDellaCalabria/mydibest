<?php

declare(strict_types=1);

// Per provare il collegamento con U-Sign da riga di comando (vedi «Provare il collegamento» nel README).
// Le credenziali si leggono solo dalle variabili d'ambiente USIGN_URL, USIGN_UTENTE e USIGN_PASSWORD e non si stampano mai.

use Unical\USign\ClienteHttpUSign;
use Unical\USign\ConfigUSign;
use Unical\USign\ErroreUSign;
use Unical\USign\FileDaFirmare;
use Unical\USign\RichiestaProcesso;
use Unical\USign\ServizioFirmaAsincrona;
use Unical\USign\StatoProcesso;
use Unical\USign\TrasportoCurl;
use Unical\USign\TrasportoRegistrato;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../autoload.php';

exit(principale(array_slice($argv, 1)));

/** @param list<string> $argomenti */
function principale(array $argomenti): int
{
    $grezzo = in_array('--grezzo', $argomenti, true);
    $argomenti = array_values(array_filter($argomenti, static fn (string $a): bool => $a !== '--grezzo'));

    $config = ConfigUSign::daAmbiente();
    $password = (string) (getenv('USIGN_PASSWORD') ?: '');
    $mancanti = array_keys(array_filter([
        'USIGN_URL' => $config->urlBase === '',
        'USIGN_UTENTE' => trim($config->utente) === '',
        'USIGN_PASSWORD' => $password === '',
    ]));
    if ($mancanti !== []) {
        echo 'Mancano le variabili d\'ambiente: ', implode(', ', $mancanti), ".\n\n", comeImpostare(), "\n", uso();

        return 1;
    }
    if (($problema = $config->incompleta()) !== null) {
        echo $problema, "\n";

        return 1;
    }

    // comando => [argomenti minimi, massimi]
    $comandi = ['utente' => [1, 1], 'avvia' => [2, PHP_INT_MAX], 'stato' => [1, 1], 'file' => [1, 1], 'raccogli' => [2, 2], 'elimina' => [1, 1]];
    $comando = array_shift($argomenti) ?? '';
    if (!isset($comandi[$comando]) || count($argomenti) < $comandi[$comando][0] || count($argomenti) > $comandi[$comando][1]
        || preg_grep('/^--/', $argomenti)) {
        echo uso();

        return 1;
    }

    echo 'Server: ', (string) parse_url($config->urlBase, PHP_URL_HOST), "\n\n";

    $registro = $grezzo ? new TrasportoRegistrato(new TrasportoCurl()) : null;
    try {
        $cliente = new ClienteHttpUSign($config, $password, $registro);

        return match ($comando) {
            'utente' => comandoUtente($cliente, $argomenti[0]),
            'avvia' => comandoAvvia($cliente, $argomenti[0], array_slice($argomenti, 1)),
            'stato' => comandoStato($cliente, $argomenti[0]),
            'file' => comandoFile($cliente, $argomenti[0]),
            'raccogli' => comandoRaccogli($cliente, $argomenti[0], $argomenti[1]),
            'elimina' => comandoElimina($cliente, $argomenti[0]),
        };
    } catch (ErroreUSign $e) {
        echo "\nErrore", $e->codiceHttp > 0 ? ' ' . $e->codiceHttp : '', ': ', TrasportoRegistrato::mascheraEmail($e->getMessage()), "\n";
        if ($e->codiceHttp === 0 && preg_match('/\bSSL\b|certificate/i', $e->getMessage()) === 1) {
            echo "Sembra un problema con il certificato del server: controlla che nel php.ini (`php --ini` dice quale si usa) curl.cainfo\n",
                "indichi un elenco aggiornato di certificati (cacert.pem). La verifica del certificato non va disattivata.\n";
        }
    } catch (\Throwable $e) {
        // Mai la traccia: potrebbe contenere gli argomenti delle chiamate
        echo "\nErrore: ", TrasportoRegistrato::mascheraEmail(ErroreUSign::maschera($e->getMessage())), "\n";
    }

    return 1;
}

function comandoUtente(ClienteHttpUSign $cliente, string $email): int
{
    $u = $cliente->utente($email);
    if ($u === null) {
        echo "U-Sign non conosce questo indirizzo.\n";

        return 1;
    }
    echo 'Nome: ', trim($u->nome . ' ' . $u->cognome) ?: '(non indicato)', "\n";
    echo 'Stato del certificato: ', $u->statoCertificato ?: '(nessun certificato)', "\n";
    echo 'Scadenza del certificato: ', $u->scadenzaCertificato?->format('d/m/Y') ?? '(non indicata)', "\n";
    echo 'Utente eliminato: ', $u->eliminato ? 'sì' : 'no', "\n";
    echo 'puoFirmare(): ', $u->puoFirmare() ? 'sì' : 'no', "\n";

    return 0;
}

/** @param list<string> $percorsi */
function comandoAvvia(ClienteHttpUSign $cliente, string $email, array $percorsi): int
{
    $file = [];
    foreach ($percorsi as $percorso) {
        $dati = is_file($percorso) && is_readable($percorso) ? file_get_contents($percorso) : false;
        if ($dati === false || $dati === '') {
            echo 'Non riesco a leggere il file (o è vuoto): ', $percorso, "\n";

            return 1;
        }
        $file[] = new FileDaFirmare(basename($percorso), $dati);
    }

    $avviato = (new ServizioFirmaAsincrona($cliente))->avvia(
        new RichiestaProcesso(nome: 'Prova php-usign', email: $email, descrizione: 'Processo di prova della libreria', mittente: 'Prova php-usign'),
        $file,
    );

    echo "\nProcesso creato e assegnato.\n";
    echo 'Token: ', $avviato->token, "\n";
    echo 'Link per firmare: ', $avviato->link, "\n";
    echo "File caricati (fileId, nome):\n";
    foreach ($avviato->fileIds as $i => $id) {
        echo '  ', $id, '  ', $file[$i]->nome, isset($avviato->avvisi[$id]) ? '  AVVISO: ' . $avviato->avvisi[$id] : '', "\n";
    }
    echo 'Avvisi: ', $avviato->avvisi === [] ? 'nessuno' : (string) count($avviato->avvisi), "\n";
    echo "\nATTENZIONE: con il token si scaricano i file senza password. Non incollare in chat le righe «Token» e «Link».\n";

    return 0;
}

function comandoStato(ClienteHttpUSign $cliente, string $token): int
{
    $stato = $cliente->stato($token);
    echo 'Stato: ', $stato->valore, "\n";
    echo 'Valore ricevuto: ', $stato->grezzo !== '' ? $stato->grezzo : '(vuoto)', "\n";
    echo 'Rifiuti: ', $stato->rifiuti === [] ? 'nessuno' : (string) count($stato->rifiuti), "\n";
    foreach ($stato->rifiuti as $r) {
        echo '  ', $r['id'], '  ', $r['data'], '  ', TrasportoRegistrato::mascheraEmail($r['motivo']), "\n";
    }

    return 0;
}

function comandoFile(ClienteHttpUSign $cliente, string $token): int
{
    stampaFile($cliente->file($token));

    return 0;
}

/** @param list<\Unical\USign\FileProcesso> $file */
function stampaFile(array $file): void
{
    echo 'File del processo: ', count($file), "\n";
    foreach ($file as $f) {
        echo '  fileId ', $f->fileId, '  ', $f->nome, "\n";
        echo '    work-flow-file-step: ', $f->passo !== '' ? $f->passo : '(assente)', "\n";
        echo '    firmato: ', $f->firmato ? 'sì' : 'no', $f->firmatari !== [] ? '  (' . implode(', ', $f->firmatari) . ')' : '', "\n";
    }
}

function comandoRaccogli(ClienteHttpUSign $cliente, string $token, string $cartella): int
{
    if (!is_dir($cartella) && !@mkdir($cartella, 0700, true)) {
        echo 'Non riesco a creare la cartella: ', $cartella, "\n";

        return 1;
    }
    $raccolta = (new ServizioFirmaAsincrona($cliente))->raccogli($token);
    echo 'Stato: ', $raccolta->stato->valore, ' (valore ricevuto: ', $raccolta->stato->grezzo, ")\n";
    if ($raccolta->stato->valore !== StatoProcesso::FIRMATO) {
        echo "Il processo non risulta firmato: non c'è nulla da scaricare.\n";

        return 0;
    }
    stampaFile($raccolta->file);
    $esito = 0;
    foreach ($raccolta->firmati as $f) {
        $percorso = rtrim($cartella, '/\\') . DIRECTORY_SEPARATOR . nomeSulDisco($f->fileId, $f->nome);
        if (@file_put_contents($percorso, $f->dati) !== strlen($f->dati)) {
            echo 'Non riesco a salvare: ', $percorso, "\n";
            $esito = 1;
            continue;
        }
        echo 'Salvato: ', $percorso, ' (', strlen($f->dati), " byte)\n";
    }

    return $esito;
}

/** «fileId_nome»: il nome arriva da fuori, quindi niente percorsi né caratteri che il file system non accetta. */
function nomeSulDisco(string $fileId, string $nome): string
{
    $pulisci = static function (string $s): string {
        $pezzi = preg_split('~[/\\\\]~', $s) ?: [''];

        return trim((string) preg_replace('/[^\p{L}\p{N}._ ()-]+/u', '_', (string) end($pezzi)), ' .');
    };

    return ($pulisci($fileId) ?: 'senza-id') . '_' . ($pulisci($nome) ?: 'file.pdf');
}

function comandoElimina(ClienteHttpUSign $cliente, string $token): int
{
    $cliente->elimina($token);
    echo "Processo eliminato.\n";

    return 0;
}

function uso(): string
{
    return <<<'TESTO'
    Uso: php esempi/prova_servizio.php <comando> [--grezzo]

      utente <email>                              l'utente esiste? ha un certificato valido?
      avvia <email> <file.pdf> [<file2.pdf> ...]  crea un processo di firma vero e lo assegna a <email>
      stato <token>                               stato del processo e rifiuti
      file <token>                                file del processo e a che passo sono
      raccogli <token> <cartella>                 se è firmato, salva i PDF firmati nella cartella
      elimina <token>                             cancella il processo

      --grezzo   mostra anche le risposte del servizio, con token ed email mascherati

    TESTO;
}

function comeImpostare(): string
{
    return <<<'TESTO'
    Impostale nella finestra da cui lanci lo strumento (valgono finché resta aperta; non scriverle in file del progetto).

    PowerShell:
      $env:USIGN_URL = '<indirizzo https di base, finisce con /my-web-firma/>'
      $env:USIGN_UTENTE = '<utenza applicativa>'
      $env:USIGN_PASSWORD = [Net.NetworkCredential]::new('', (Read-Host 'Password' -AsSecureString)).Password

    bash:
      export USIGN_URL='<indirizzo https di base, finisce con /my-web-firma/>'
      export USIGN_UTENTE='<utenza applicativa>'
      read -rsp 'Password: ' USIGN_PASSWORD; echo; export USIGN_PASSWORD

    TESTO;
}
