<?php
// =========================================================================
// Prepara il portale LOCALE per provare la firma con U-Sign (pre-produzione) dalla scrivania delle firme. Solo ambiente locale.
//   C:\xampp\php\php.exe strumenti/locale/prepara_prova_usign.php prepara --email <email di Ateneo> [--utente <id>]
//   C:\xampp\php\php.exe strumenti/locale/prepara_prova_usign.php ripristina
// «prepara» dà all'account di prova l'email indicata (verificata) e due verbali «PROVA U-Sign» da firmare; «ripristina» rimette tutto com'era.
// I valori di prima stanno in cache/prova_usign_<computer>.json: il database è di ogni computer, la cartella su Drive no.
// Non chiama U-Sign, non scrive in .env.locale e non manda email.
// =========================================================================

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit;
}

const TITOLO = 'PROVA U-Sign';
const QUANTI = 2;
const COORDINATORE = 'coordinatore.prova@example.org';

function basta(string $messaggio): never
{
    fwrite(STDERR, $messaggio . "\n");
    exit(1);
}

// --- Solo locale: si legge .env.locale e basta (il .env del server non viene mai aperto) ----------------------------------------------------------
$radice = (string) realpath(__DIR__ . '/../..');
chdir($radice);
if (!is_file($radice . '/.env.locale')) {
    basta('Non è l\'ambiente locale: manca .env.locale (si crea con bash strumenti/locale/avvia.sh).');
}
define('RADICE_SITO', $radice);
define('AMBIENTE_LOCALE', true);
define('FILE_ENV', $radice . '/.env.locale');
require $radice . '/src/autoload.php';

use App\Auth\UtenteRepository;
use App\Core\App;
use App\Didattica\VerbaleFirmato;
use App\Firme\ScrivaniaFirme;
use App\Infrastructure\Mail\Mailer;
use App\Infrastructure\Pdf\Documento;
use App\Sistema\FileEnv;

$env = new FileEnv(FILE_ENV);
$host = (string) $env->valore('DB_HOST');
$nomeDb = (string) $env->valore('DB_NAME');
if (!in_array(strtolower($host), ['127.0.0.1', 'localhost', '::1'], true) || $nomeDb === '') {
    basta('Non è l\'ambiente locale: in .env.locale il database non è su questo computer.');
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    $conn = new mysqli($host, (string) $env->valore('DB_USER'), (string) $env->valore('DB_PASS'), $nomeDb);
} catch (mysqli_sql_exception $e) {
    basta('Database locale non raggiungibile (MariaDB è accesa?): ' . $e->getMessage());
}
$conn->set_charset('utf8mb4');

$c = App::avvia($conn);
$db = App::db($conn);
if ($db->valore('SELECT DATABASE()') !== $nomeDb) {
    basta('Il database collegato non è quello di .env.locale.');
}
foreach (['utenti', 'didattica_sedute', 'firma_remota_processi', 'firma_remota_file', 'firma_remota_utenti'] as $tabella) {
    if ($db->riga('SHOW TABLES LIKE \'' . $tabella . '\'') === null) {
        basta("Manca la tabella $tabella: avvia il portale locale e apri una pagina, poi riprova.");
    }
}
// Nessuna email: l'invio alla firma di un verbale ne preparerebbe una
$c->istanza(Mailer::class, new class () implements Mailer {
    public function invia(string $a, string $oggetto, string $corpoHtml, ?string $colore = null, array $allegati = []): bool
    {
        return true;
    }

    public function ultimoErrore(): string
    {
        return '';
    }
});

$stato = $radice . '/cache/prova_usign_' . preg_replace('/[^A-Za-z0-9_-]/', '_', (string) gethostname()) . '.json';
$leggiStato = static function () use ($stato, $nomeDb): ?array {
    if (!is_file($stato)) {
        return null;
    }
    $s = json_decode((string) file_get_contents($stato), true);
    if (!is_array($s) || !isset($s['utente_id'], $s['prima'], $s['documenti'], $s['database'])) {
        basta("Il file $stato è rovinato: non tocco niente. Controllalo a mano.");
    }
    if ($s['database'] !== $nomeDb) {
        basta("La prova è stata preparata sul database «{$s['database']}», ora .env.locale indica «$nomeDb»: non tocco niente.");
    }

    return $s;
};
$salvaStato = static function (array $s) use ($stato): void {
    $json = (string) json_encode($s, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    if (!is_dir(dirname($stato))) {
        mkdir(dirname($stato), 0755, true);
    }
    if (file_put_contents($stato, $json, LOCK_EX) !== strlen($json)) {
        basta("Non riesco a scrivere $stato: non vado avanti.");
    }
};
$leggiUtente = static fn (int $id): ?array => $db->riga('SELECT * FROM utenti WHERE id = ?', [$id]);
$fileVerbale = static fn (int $id): array => array_map('basename', glob($radice . '/' . \App\Didattica\Costanti::DIR_VERBALI . 'verbale_' . $id . '_*.pdf') ?: []);

// --- Argomenti ------------------------------------------------------------------------------------------------------------------------------------
$comando = $argv[1] ?? '';
$opzioni = [];
for ($i = 2; $i < count($argv); $i++) {
    if (!preg_match('/^--(email|utente)(?:=(.*))?$/', $argv[$i], $m)) {
        basta('Argomento non riconosciuto: ' . $argv[$i]);
    }
    $opzioni[$m[1]] = $m[2] ?? (string) ($argv[++$i] ?? '');
}
if (!in_array($comando, ['prepara', 'ripristina'], true)) {
    basta("Uso:\n  prepara_prova_usign.php prepara --email <email di Ateneo> [--utente <id>]\n  prepara_prova_usign.php ripristina");
}

// =========================================================================
if ($comando === 'ripristina') {
    $s = $leggiStato() ?? exit("Niente da ripristinare: non risulta nessuna prova preparata su questo computer.\n");
    $uid = (int) $s['utente_id'];

    // Richieste di firma dell'account: copie dei PDF non registrati, poi le righe
    $aperte = (int) $db->valore("SELECT COUNT(*) FROM firma_remota_processi WHERE utente_id = ? AND stato IN ('aperto', 'in_raccolta', 'rifiutato')", [$uid]);
    $file = $db->righe('SELECT f.processo_id, f.nome_file FROM firma_remota_file f JOIN firma_remota_processi p ON p.id = f.processo_id WHERE p.utente_id = ?', [$uid]);
    foreach ($file as $f) {
        $cartella = $radice . '/' . \App\Firme\FirmaRemota::DIR . (int) $f['processo_id'];
        $copia = $cartella . '/' . basename((string) $f['nome_file']);
        if (is_file($copia)) {
            unlink($copia);
        }
        if (is_dir($cartella) && array_diff((array) scandir($cartella), ['.', '..', 'desktop.ini']) === []) {
            @rmdir($cartella);
        }
    }
    $db->esegui('DELETE f FROM firma_remota_file f JOIN firma_remota_processi p ON p.id = f.processo_id WHERE p.utente_id = ?', [$uid]);
    $processi = $db->esegui('DELETE FROM firma_remota_processi WHERE utente_id = ?', [$uid]);
    $db->esegui('DELETE FROM firma_remota_utenti WHERE utente_id = ?', [$uid]);

    // I verbali di prova e i loro PDF (solo se la riga è ancora la nostra: un database ricreato riusa i numeri)
    $tolti = 0;
    $pdf = 0;
    foreach ($s['documenti'] as $d) {
        $id = (int) $d['id'];
        $organo = $db->valore('SELECT organo FROM didattica_sedute WHERE id = ?', [$id]);
        if ($organo !== null && !str_starts_with((string) $organo, TITOLO)) {
            continue;
        }
        $tolti += max(0, $db->esegui('DELETE FROM didattica_sedute WHERE id = ?', [$id]));
        foreach (array_diff($fileVerbale($id), $d['file_di_prima']) as $nome) {
            $pdf += (int) unlink($radice . '/' . \App\Didattica\Costanti::DIR_VERBALI . $nome);
        }
    }

    $p = $s['prima'];
    $db->esegui('UPDATE utenti SET email = ?, email_personalizzata = ?, email_verificata_il = ? WHERE id = ?', [$p['email'], $p['email_personalizzata'], $p['email_verificata_il'], $uid]);
    unlink($stato);

    echo "Ripristinato.\n";
    echo "  Account $uid: email, email_personalizzata ed email_verificata_il come prima.\n";
    echo "  Tolti $tolti verbali di prova, $pdf PDF, $processi richieste di firma (con la cache U-Sign dell'account).\n";
    if ($aperte > 0) {
        echo "  Attenzione: $aperte richieste non erano concluse; su U-Sign di pre-produzione possono essere ancora lì.\n";
    }
    echo "Le righe USIGN_* in .env.locale le togli tu.\n";
    exit(0);
}

// =========================================================================
$email = strtolower(trim($opzioni['email'] ?? ''));
if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
    basta('Indica l\'email di Ateneo: prepara --email <email>');
}
$s = $leggiStato();
$chiesto = isset($opzioni['utente']) ? (int) $opzioni['utente'] : null;

if ($s !== null) {
    $uid = (int) $s['utente_id'];
    if ($chiesto !== null && $chiesto !== $uid) {
        basta("La prova è già preparata sull'account $uid: prima lancia «ripristina».");
    }
} else {
    // Senza il file con i valori di prima, un account già cambiato verrebbe preso per l'originale
    if ((int) $db->valore('SELECT COUNT(*) FROM didattica_sedute WHERE organo LIKE ?', [TITOLO . '%']) > 0) {
        basta('Ci sono già verbali «' . TITOLO . "» ma manca $stato: non so quali erano i valori di prima. Sistema a mano (o ricrea il database: avvia.sh --nuovo).");
    }
    if ($chiesto !== null) {
        $uid = $chiesto;
    } else {
        // In locale si entra da /__accesso: di norma l'account è l'amministratore di prova
        $admin = $db->righe("SELECT id, nome, cognome, email FROM utenti WHERE ruolo_id = 1 OR FIND_IN_SET('1', ruoli_secondari) > 0 ORDER BY id");
        if (count($admin) !== 1) {
            foreach ($admin ?: $db->righe('SELECT id, nome, cognome, email FROM utenti ORDER BY ruolo_id, id') as $u) {
                echo "  {$u['id']}  {$u['nome']} {$u['cognome']}  {$u['email']}\n";
            }
            basta('Scegli l\'account con --utente <id>.');
        }
        $uid = (int) $admin[0]['id'];
    }
}
$utente = $leggiUtente($uid) ?? basta("L'account $uid non esiste in $nomeDb.");
if ($c->get(UtenteRepository::class)->emailUsataDaAltri($email, $uid)) {
    basta('Un altro account locale ha già questa email: scegli quello con --utente (o toglila a lui).');
}

if ($s === null) {
    $s = [
        'database' => $nomeDb,
        'utente_id' => $uid,
        'prima' => ['email' => $utente['email'], 'email_personalizzata' => $utente['email_personalizzata'], 'email_verificata_il' => $utente['email_verificata_il']],
        'documenti' => [],
    ];
    $salvaStato($s);   // prima di cambiare qualunque cosa
}
$db->esegui('UPDATE utenti SET email = ?, email_personalizzata = 1, email_verificata_il = NOW() WHERE id = ?', [$email, $uid]);
$utente = (array) $leggiUtente($uid);
if (UtenteRepository::emailVerificata($utente) !== $email) {
    basta('L\'email non risulta verificata dopo il cambio: lancia «ripristina».');
}
$db->esegui('DELETE FROM firma_remota_utenti WHERE utente_id = ?', [$uid]);

// Verbali che aspettano la firma del segretario (l'account), come nelle prove di tests/Integration/Firme
$verbali = $c->get(VerbaleFirmato::class);
for ($n = 0; $n < QUANTI; $n++) {
    $titolo = TITOLO . ' ' . ($n + 1);
    $id = (int) ($s['documenti'][$n]['id'] ?? 0);
    $riga = $id > 0 ? $db->riga('SELECT * FROM didattica_sedute WHERE id = ? AND organo = ?', [$id, $titolo]) : null;
    if ($riga !== null && $riga['verbale_stato'] === 'segretario' && $riga['segretario_email'] === $email && $verbali->percorso($riga) !== null) {
        continue;   // c'è già e aspetta la firma
    }
    if ($riga === null) {
        $id = $db->inserisci('INSERT INTO didattica_sedute (organo, data) VALUES (?, CURDATE())', [$titolo]);
        $s['documenti'][$n] = ['id' => $id, 'file_di_prima' => $fileVerbale($id)];
        $salvaStato($s);
    }
    $pdf = new Documento(['pdfa' => true, 'piede' => 'Documento di prova: nessun valore', 'info' => ['Title' => $titolo, 'Author' => 'MyDiBEST', 'Creator' => 'MyDiBEST']]);
    $pdf->fascia($titolo, ['al' => 'centro', 'sz' => 13, 'dopo' => 12]);
    $pdf->paragrafo('Documento generato il ' . date('d/m/Y \a\l\l\e H:i') . ' dal portale locale per provare la firma remota U-Sign di pre-produzione. Non è un verbale e non ha alcun valore.');
    // già firmato (o rifirmato con un'altra email): la stessa seduta torna alla firma, senza doppioni
    $errore = $verbali->inviaAllaFirma($id, $pdf->pdf(), $email, COORDINATORE);
    if ($errore !== null) {
        basta("$titolo: $errore (lancia «ripristina»)");
    }
}

$mie = array_column($s['documenti'], 'id');
$inScrivania = array_filter(
    $c->get(ScrivaniaFirme::class)->documenti($utente),
    static fn ($d): bool => $d->tipo === 'verbale' && in_array($d->id, $mie, true)
);
if (count($inScrivania) !== QUANTI) {
    basta('I documenti di prova non compaiono nella scrivania dell\'account: lancia «ripristina».');
}

$porta = getenv('PORTA') ?: '8080';
echo "Pronto sul database $nomeDb.\n";
echo "Account: $uid  {$utente['nome']} {$utente['cognome']}  <$email> (prima: {$s['prima']['email']})\n";
echo "Documenti in attesa della sua firma:\n";
foreach ($inScrivania as $d) {
    echo "  - seduta {$d->id}: {$d->titolo}\n";
}
echo "\nOra tocca a te:\n";
echo "1. Aggiungi a .env.locale (valori tuoi, la password tra virgolette):\n";
echo "     USIGN_URL=https://unical.webfirma.pp.cineca.it/my-web-firma/\n";
echo "     USIGN_UTENTE=\n";
echo "     USIGN_PASSWORD=\n";
echo "2. Avvia il portale (PowerShell):  & \"C:\\Program Files\\Git\\bin\\bash.exe\" strumenti/locale/avvia.sh\n";
echo "3. Entra e vai alle firme:  http://127.0.0.1:$porta/__accesso?u=$uid&vai=/mydibest/firme.php\n";
echo "     (poi: http://127.0.0.1:$porta/mydibest/firme.php)\n";
echo "4. Alla fine:  C:\\xampp\\php\\php.exe strumenti/locale/prepara_prova_usign.php ripristina\n";
echo "Se il pulsante «Firma con U-Sign» non compare, rilancia «prepara»: svuota la risposta di U-Sign tenuta per 24 ore.\n";
