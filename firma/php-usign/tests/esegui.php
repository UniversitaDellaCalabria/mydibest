<?php

declare(strict_types=1);

// Prove del pacchetto, senza Composer e senza rete: `php tests/esegui.php`. Le risposte sono quelle delle guide dell'API.
require __DIR__ . '/../autoload.php';

use Unical\USign\ClienteFintoUSign;
use Unical\USign\ClienteHttpUSign;
use Unical\USign\ConfigUSign;
use Unical\USign\ErroreUSign;
use Unical\USign\FileCaricato;
use Unical\USign\FileDaFirmare;
use Unical\USign\MessaggiErrore;
use Unical\USign\RichiestaProcesso;
use Unical\USign\RispostaHttp;
use Unical\USign\ServizioFirmaAsincrona;
use Unical\USign\StatoProcesso;
use Unical\USign\TrasportoCurl;
use Unical\USign\TrasportoFinto;
use Unical\USign\TrasportoRegistrato;
use Unical\USign\UtenteUSign;

error_reporting(E_ALL);
set_error_handler(static function (int $n, string $testo, string $file, int $riga): bool {
    throw new ErrorException($testo, 0, $n, $file, $riga);
});
// Perché la prova «il token non compare nella traccia» provi davvero qualcosa
ini_set('zend.exception_ignore_args', '0');
ini_set('zend.exception_string_param_max_len', '1000000');

$ok = 0;
$ko = 0;
function prova(bool $condizione, string $nome): void
{
    global $ok, $ko;
    if ($condizione) {
        $ok++;
        echo "  ok  $nome\n";
    } else {
        $ko++;
        echo "  KO  $nome\n";
    }
}
function sezione(string $t): void
{
    echo "\n== $t ==\n";
}
/** L'ErroreUSign lanciato da $fn, null se non lo lancia */
function errore(Closure $fn): ?ErroreUSign
{
    try {
        $fn();
    } catch (ErroreUSign $e) {
        return $e;
    }

    return null;
}
/** @return array{ClienteHttpUSign, TrasportoFinto} */
function cliente(): array
{
    $t = new TrasportoFinto();
    $config = new ConfigUSign('https://firma.example.org/my-web-firma', 'utenza-di-prova');

    return [new ClienteHttpUSign($config, 'segreto-di-prova', $t), $t];
}
/** @return array<string, mixed> il corpo JSON dell'ultima richiesta */
function corpoJson(TrasportoFinto $t): array
{
    return json_decode((string) $t->richieste[count($t->richieste) - 1]['corpo'], true);
}
function ultima(TrasportoFinto $t): string
{
    $r = $t->richieste[count($t->richieste) - 1];

    return $r['metodo'] . ' ' . $r['url'];
}

$base = 'https://firma.example.org/my-web-firma/api/public/';
$auth = 'Authorization: Basic ' . base64_encode('utenza-di-prova:segreto-di-prova');
$token = '68cd2c21-5fcf-4a1b-9c3e-405e26a1d7d9';
$tokenGuida = '1234-qwerty-5678';
$pdf = "%PDF-1.7\n\x00\x01\x02 prova\n%%EOF";
$spring401 = [
    'timestamp' => 1615218661315, 'status' => 401, 'error' => 'Unauthorized',
    'message' => 'Authorization header missing', 'path' => '/my-web-firma/api/public/signatureFields/1111',
];
$richiesta = new RichiestaProcesso(
    nome: 'processo firma asincrona test',
    email: 'mario.rossi@test.it',
    descrizione: 'test di firma asincrona',
    mittente: 'PAOLO VERDI',
);

sezione('Configurazione');
$c = ConfigUSign::daArray(['url' => 'https://firma.example.org/my-web-firma', 'utente' => 'u', 'nome' => 'prova']);
prova($c->urlBase === 'https://firma.example.org/my-web-firma/' && $c->incompleta() === null, 'completa, con la barra finale');
prova((new ConfigUSign('', 'u'))->incompleta() !== null, 'senza indirizzo è incompleta');
prova((new ConfigUSign('http://firma.example.org/', 'u'))->incompleta() !== null, 'http non è accettato');
prova((new ConfigUSign('https://firma.example.org/', ''))->incompleta() !== null, 'senza utente è incompleta');
putenv('PROVA_USIGN_URL=https://a.example.org/x/');
putenv('PROVA_USIGN_UTENTE=tizio');
$c = ConfigUSign::daAmbiente('PROVA_USIGN_');
prova($c->urlBase === 'https://a.example.org/x/' && $c->utente === 'tizio', 'daAmbiente');
prova(!property_exists(ConfigUSign::class, 'password'), 'la password non sta nella configurazione');
prova(errore(fn () => new ClienteHttpUSign($c, '')) !== null, 'senza password il cliente non nasce');
[$cl] = cliente();
prova(!str_contains(print_r($cl, true), 'segreto-di-prova'), 'la password non compare in un print_r del cliente');

sezione('Trasporto curl');
$opz = (new TrasportoCurl())->opzioni('GET', 'https://firma.example.org/', [$auth], null);
prova($opz[CURLOPT_SSL_VERIFYPEER] === true && $opz[CURLOPT_SSL_VERIFYHOST] === 2, 'certificato verificato');
prova($opz[CURLOPT_FOLLOWLOCATION] === false, 'nessun redirect seguito');
prova($opz[CURLOPT_TIMEOUT] === 30, 'timeout 30 s');
prova(in_array($auth, $opz[CURLOPT_HTTPHEADER], true) && !isset($opz[CURLOPT_POSTFIELDS]), 'intestazioni passate, nessun corpo nel GET');
$vero = new ClienteHttpUSign(new ConfigUSign('https://127.0.0.1:1/', 'u'), 'p', new TrasportoCurl(3));
$e = errore(fn () => $vero->stato($token));
prova($e !== null && $e->codiceHttp === 0 && str_starts_with($e->getMessage(), 'Impossibile contattare U-Sign'), 'servizio irraggiungibile: errore in italiano');
prova($e !== null && !str_contains((string) $e, $token), 'il token non compare nemmeno nella traccia dell\'errore di rete');

sezione('Creazione del processo');
[$cl, $t] = cliente();
$t->accodaJson(['code' => 200, 'message' => $tokenGuida]);
prova($cl->creaProcesso($richiesta) === $tokenGuida, 'restituisce il token');
prova(ultima($t) === 'POST ' . $base . 'createProcess', 'POST createProcess');
prova(in_array($auth, $t->richieste[0]['intestazioni'], true), 'Basic Auth');
prova(in_array('Content-Type: application/json', $t->richieste[0]['intestazioni'], true), 'Content-Type JSON');
$j = corpoJson($t);
prova(
    $j['async'] === true && $j['process_name'] === 'processo firma asincrona test' && $j['assignee_name'] === 'PAOLO VERDI'
    && $j['process_description'] === 'test di firma asincrona' && $j['document_type'] === 'ALTRO' && $j['email'] === 'mario.rossi@test.it'
    && !isset($j['username']),
    'corpo: async true, i campi delle guide, niente username vuoto',
);
$sincrona = (new RichiestaProcesso(nome: 'p', email: 'a@b.it', asincrono: false))->perJson();
prova(array_key_exists('async', $sincrona) && $sincrona['async'] === false, 'asincrono: false arriva nel JSON come async false');
$ko1 = false;
try {
    new RichiestaProcesso('x');
} catch (InvalidArgumentException) {
    $ko1 = true;
}
prova($ko1, 'senza email né username la richiesta non nasce');

$errori = [
    'utente non abilitato' => [
        ['code' => 500, 'message' => 'Unable to create process', 'description' => 'User test@mail.com is not enabled'], 500, 'non è abilitato',
    ],
    'utente non definito' => [
        ['code' => 500, 'message' => 'Authentication error', 'description' => 'User test@mail.com is not defined in U-Sign'], 200, 'non esiste su U-Sign',
    ],
    'senza certificato' => [
        ['code' => '500', 'message' => 'Unable to create process', 'description' => 'User test@mail.com doesn\'t have a certificate'], 200, 'non ha un certificato',
    ],
    '401 della guida' => [
        ['code' => 401, 'message' => 'Unable to create process', 'description' => 'Authentication required'], 401, 'utente e password',
    ],
    '401 di Spring' => [$spring401, 401, 'utente e password'],
    '401 di Spring con HTTP 200' => [$spring401, 200, 'utente e password'],
    'CONFIRMA_ERROR_50' => [['code' => 500, 'message' => 'CONFIRMA_ERROR_50'], 500, 'certificato di firma non è valido'],
    'message oggetto' => [['code' => 500, 'message' => ['errore' => 'boh']], 500, 'boh'],
    'message elenco' => [['code' => '500', 'message' => ['primo', 'secondo']], 200, 'secondo'],
    'HTTP 500 con pagina HTML' => ['<html>errore</html>', 500, 'codice 500'],
    'HTTP 200 con pagina HTML' => ['<html>accedi</html>', 200, 'non riconosciuta'],
    'redirect' => ['', 302, 'codice 302'],
    'token assente' => [['code' => 200, 'message' => ''], 200, 'token'],
];
foreach ($errori as $nome => [$corpo, $http, $atteso]) {
    [$cl, $t] = cliente();
    $t->accodaJson($corpo, $http);
    $e = errore(fn () => $cl->creaProcesso($richiesta));
    prova($e !== null && str_contains($e->getMessage(), $atteso), "errore: $nome" . ($e ? " → {$e->getMessage()}" : ''));
}
[$cl, $t] = cliente();
$t->accodaJson(['code' => '500', 'message' => 'Unable to create process', 'description' => 'User test@mail.com is not enabled']);
$e = errore(fn () => $cl->creaProcesso($richiesta));
prova(
    $e?->codiceHttp === 500 && $e->messaggio === 'Unable to create process' && $e->descrizione === 'User test@mail.com is not enabled'
    && $e->codiceConfirma === null,
    'HTTP 200 con code "500" nel corpo: codice, message e description conservati',
);
prova(MessaggiErrore::codiceConfirma('x CONFIRMA_SEND_OTP_ERROR y') === 'CONFIRMA_SEND_OTP_ERROR', 'riconosce il codice CONFIRMA');
$tutti = true;
foreach (MessaggiErrore::CONFIRMA as $codice => $frase) {
    $tutti = $tutti && MessaggiErrore::traduci(500, $codice) === $frase;
}
prova($tutti && count(MessaggiErrore::CONFIRMA) === 20, 'tutti i 20 codici della guida hanno la loro frase');
prova(str_contains(MessaggiErrore::traduci(500, 'x', 'User associated with the process is not defined in u-sign'), 'non esiste su U-Sign'), '«not defined in u-sign» in minuscolo');

sezione('Caricamento dei file');
[$cl, $t] = cliente();
$t->accodaJson(['code' => 200, 'message' => '1234-qwerty-5678']);
$f = $cl->caricaFile($tokenGuida, new FileDaFirmare('C:\\cartella\\verbale è.pdf', $pdf));
prova($f->fileId === '1234-qwerty-5678' && $f->avviso === null, 'restituisce l\'identificativo');
prova(ultima($t) === 'POST ' . $base . 'upload/' . $tokenGuida, 'POST upload/{token}');
$m = $t->richieste[0]['corpo'];
prova(is_array($m) && array_keys($m) === ['file', 'typeFirma', 'isChild', 'flMarcaTemporale'], 'multipart con i quattro campi');
prova($m['typeFirma'] === 'PADES' && $m['isChild'] === 'false' && $m['flMarcaTemporale'] === 'false', 'PADES, non figlio, senza marca temporale');
prova(
    $m['file'] instanceof CURLStringFile && $m['file']->data === $pdf && $m['file']->postname === 'verbale è.pdf'
    && $m['file']->mime === 'application/pdf',
    'file: contenuto binario, solo il nome, tipo PDF',
);
prova(in_array($auth, $t->richieste[0]['intestazioni'], true), 'Basic Auth anche sull\'upload');
prova(!preg_grep('/^Content-Type:/i', $t->richieste[0]['intestazioni']), 'il Content-Type multipart lo mette curl');
$t->accodaJson(['code' => 200, 'message' => 56789]);
$cl->caricaFile($tokenGuida, new FileDaFirmare('a.p7m', 'x', 'CADES', marcaTemporale: true, figlio: true));
$m = $t->richieste[1]['corpo'];
prova($m['typeFirma'] === 'CADES' && $m['isChild'] === 'true' && $m['flMarcaTemporale'] === 'true', 'CADES, figlio, con marca');
foreach ([FileCaricato::PDF_BLOCCATO, FileCaricato::PDF_CIFRATO] as $avviso) {
    $t->accodaJson(['code' => 200, 'message' => '1234-qwerty-5678', 'description' => $avviso]);
    prova($cl->caricaFile($tokenGuida, new FileDaFirmare('a.pdf', $pdf))->avviso === $avviso, "avviso $avviso (non è un errore)");
}
$t->accodaJson(['code' => 200, 'message' => [56789]]);
prova($cl->caricaFile($tokenGuida, new FileDaFirmare('a.pdf', $pdf))->fileId === '56789', 'identificativo numerico dentro un elenco');
$t->accodaJson([
    'code' => 500, 'message' => 'Unable to upload file',
    'description' => "process associated with token `1234-qwerty-5678' doesn't\n exists",
]);
$e = errore(fn () => $cl->caricaFile($tokenGuida, new FileDaFirmare('a.pdf', $pdf)));
prova($e?->getMessage() === 'Il processo di firma non esiste più su U-Sign.', 'upload su un processo inesistente');
foreach ([['', 'x', 'PADES'], ['a.pdf', '', 'PADES'], ['a.pdf', 'x', 'pades']] as [$n, $d, $tipo]) {
    $rifiutato = false;
    try {
        new FileDaFirmare($n, $d, $tipo);
    } catch (InvalidArgumentException) {
        $rifiutato = true;
    }
    prova($rifiutato, "file non valido rifiutato (nome «{$n}», " . strlen($d) . " byte, tipo $tipo)");
}

sezione('Assegnazione, link, avviso, cancellazione');
[$cl, $t] = cliente();
$t->accodaJson(['code' => 200, 'message' => 'Workflow state successfully changed to [sent-to-user]']);
$cl->assegna($token);
prova(ultima($t) === 'PUT ' . $base . 'process/step/' . $token && corpoJson($t) === ['step' => 'sent-to-user'], 'PUT process/step con sent-to-user');
$link = 'https://cineca.webfirma.cineca.it/my-web-firma/tenant/cineca-it/signRequest/42';
$t->accodaJson(['message' => $link, 'code' => 200]);
prova($cl->link($token) === $link && ultima($t) === 'GET ' . $base . 'process/link/' . $token, 'GET process/link');
// Forma vera della pre-produzione (30/11/2026): code stringa e link in «description»
$t->accodaJson(['code' => '200', 'description' => $link]);
prova($cl->link($token) === $link, 'GET process/link: link in «description» con code "200"');
foreach (['javascript:alert(1)', 'http://firma.example.org/x', ''] as $brutto) {
    $t->accodaJson(['message' => $brutto, 'code' => 200]);
    prova(errore(fn () => $cl->link($token)) !== null, "link rifiutato: «{$brutto}»");
}
$t->accodaJson(['code' => 200, 'message' => 'User [Liberato Pratola] has been notified']);
$cl->notifica($token);
prova(ultima($t) === 'POST ' . $base . 'process/notifyAssignedUser' && corpoJson($t) === ['token' => $token], 'notifyAssignedUser');
$t->accodaJson(['code' => 500, 'message' => 'Process not found', 'description' => "Any process was found for token [$token]"]);
$e = errore(fn () => $cl->notifica($token));
prova($e?->getMessage() === 'Il processo di firma non esiste più su U-Sign.' && !str_contains($e->descrizione, $token), 'avviso su processo inesistente');
$t->accodaJson(['code' => 200, 'message' => "Process identified by token [$tokenGuida] deleted"]);
$cl->elimina($tokenGuida);
prova(ultima($t) === 'DELETE ' . $base . 'process/' . $tokenGuida, 'DELETE process/{token}');
$t->accodaJson(['code' => 500, 'message' => "Unable to delete process identified by token `$tokenGuida'", 'description' => 'process not found']);
prova(errore(fn () => $cl->elimina($tokenGuida)) !== null, 'cancellazione: errore');
$prima = count($t->richieste);
prova(errore(fn () => $cl->elimina('  ')) !== null && count($t->richieste) === $prima, 'token vuoto: nessuna chiamata');
$tutteAutenticate = true;
foreach ($t->richieste as $r) {
    $tutteAutenticate = $tutteAutenticate && in_array($auth, $r['intestazioni'], true);
}
prova($tutteAutenticate, 'Basic Auth su ogni chiamata');

sezione('Stato');
foreach ([
    'active' => StatoProcesso::IN_CORSO, 'upload' => StatoProcesso::IN_CORSO, 'confirm' => StatoProcesso::IN_CORSO,
    'sent-to-user' => StatoProcesso::IN_CORSO, 'Sent-to-user' => StatoProcesso::IN_CORSO, 'otp' => StatoProcesso::IN_CORSO,
    'success' => StatoProcesso::FIRMATO, 'completed' => StatoProcesso::FIRMATO, 'Completed' => StatoProcesso::FIRMATO,
    'expired' => StatoProcesso::SCADUTO, 'deleted' => StatoProcesso::ELIMINATO, 'refused' => StatoProcesso::RIFIUTATO,
    'rejected' => StatoProcesso::RIFIUTATO, 'REFUSE' => StatoProcesso::RIFIUTATO, 'boh' => StatoProcesso::SCONOSCIUTO,
    '' => StatoProcesso::SCONOSCIUTO,
] as $grezzo => $atteso) {
    prova(StatoProcesso::normalizza($grezzo) === $atteso, "«{$grezzo}» → $atteso");
}
[$cl, $t] = cliente();
$t->accodaJson([
    'rejections' => [['id' => 1376, 'reason' => 'documentazione incompleta', 'date' => '2017-06-23T14:31:49.636+02:00']],
    'message' => 'active', 'token' => $token, 'status' => 'active', 'code' => 200,
]);
$s = $cl->stato($token);
prova($s->valore === StatoProcesso::IN_CORSO && $s->grezzo === 'active' && !$s->chiuso(), 'stato con valore grezzo');
prova($s->rifiuti === [['id' => '1376', 'motivo' => 'documentazione incompleta', 'data' => '2017-06-23T14:31:49.636+02:00']], 'rifiuti conservati');
prova(ultima($t) === 'GET ' . $base . 'process/status/' . $token, 'GET process/status/{token}');
$t->accodaJson(['code' => '200', 'message' => 'expired when process was active', 'status' => 'expired', 'token' => $token, 'rejections' => []]);
$s = $cl->stato($token);
prova($s->valore === StatoProcesso::SCADUTO && $s->rifiuti === [] && $s->chiuso(), 'scaduto, code stringa "200"');
$t->accodaJson(['code' => 500, 'message' => "Unable to get status for process identified by token `$token'", 'description' => 'process not found']);
$e = errore(fn () => $cl->stato($token));
prova($e?->getMessage() === 'Il processo di firma non esiste più su U-Sign.', 'process not found');
$t->accodaJson(['code' => 200]);
prova(errore(fn () => $cl->stato($token)) !== null, 'risposta senza status: errore');

sezione('Stati di più processi');
[$cl, $t] = cliente();
$voce = static fn (string $tk, string $st, array $rif = []): array
    => ['rejections' => $rif, 'message' => $st, 'token' => $tk, 'status' => $st, 'code' => 200];
$t->accodaJson(['code' => 200, 'statuses' => [
    $voce('aaaa-1', 'deleted', [['id' => 1371, 'reason' => 'documento mancante', 'date' => '2017-06-22T16:26:37.506+02:00']]),
    ['message' => 'Unable to get status for process identified by [bbbb-2]', 'description' => 'Process not found', 'code' => '500'],
    $voce('cccc-3', 'success'),
    $voce('dddd-4', 'active'),
]]);
$s = $cl->stati(['aaaa-1', 'bbbb-2', 'cccc-3', 'dddd-4']);
prova(array_keys($s) === ['aaaa-1', 'bbbb-2', 'cccc-3', 'dddd-4'], 'uno stato per ogni token chiesto');
prova(
    $s['aaaa-1']->valore === StatoProcesso::ELIMINATO && $s['bbbb-2']->valore === StatoProcesso::SCONOSCIUTO
    && $s['cccc-3']->valore === StatoProcesso::FIRMATO && $s['dddd-4']->valore === StatoProcesso::IN_CORSO,
    'una voce in errore non fa fallire le altre',
);
prova($s['aaaa-1']->rifiuti[0]['motivo'] === 'documento mancante', 'rifiuti per processo');
prova(ultima($t) === 'POST ' . $base . 'process/status' && corpoJson($t) === ['tokens' => ['aaaa-1', 'bbbb-2', 'cccc-3', 'dddd-4']], 'POST process/status con i token');
prova($cl->stati([]) === [] && count($t->richieste) === 1, 'elenco vuoto: nessuna chiamata');

sezione('File del processo e scarico');
[$cl, $t] = cliente();
$fileGuida = [
    'dateSigned' => null, 'typeFirma' => 'PADES', 'timestamp' => false, 'filesignParent' => null,
    'firmaFilesignDetailss' => [['id' => 1234, 'dataFirma' => 1468504588000, 'ente_certificatore' => 'InfoCert', 'nome_comune' => 'Mario Rossi']],
    'file-id' => 56789, 'filename' => 'nome-file.pdf', 'filesize' => 557994, 'mime-type' => 'application/pdf',
    'url' => './api/download/56789', 'work-flow-file-step' => 'signed', 'user' => ['id' => 61000, 'username' => 'mario_rossi'],
];
$t->accodaJson(['code' => 200, 'message' => [$fileGuida]]);
$f = $cl->file($token);
prova(
    count($f) === 1 && $f[0]->fileId === '56789' && $f[0]->nome === 'nome-file.pdf' && $f[0]->passo === 'signed' && $f[0]->firmato
    && $f[0]->firmatari === ['Mario Rossi'],
    'elenco dei file',
);
prova(ultima($t) === 'GET ' . $base . 'process/files/' . $token, 'GET process/files/{token}');
$t->accoda(new RispostaHttp(200, $pdf, ['content-type' => 'application/octet-stream']));
prova($cl->scarica($token, '56789') === $pdf, 'scarico binario, byte per byte');
prova(ultima($t) === 'GET ' . $base . 'downloadFile/' . $token . '?fileId=56789', 'GET downloadFile/{token}?fileId=');
prova(in_array($auth, $t->richieste[1]['intestazioni'], true), 'Basic Auth anche sullo scarico');
$erroreScarico = ['message' => 'Unable to download file with id [92332849]', 'description' => 'File with id 92332849 doesn\'t exists', 'code' => '500'];
foreach ([200, 500] as $http) {
    $t->accodaJson($erroreScarico, $http);
    $e = errore(fn () => $cl->scarica($token, '92332849'));
    prova($e?->getMessage() === 'Il file richiesto non esiste su U-Sign.' && $e->codiceHttp === 500, "errore di scarico con HTTP $http");
}
$t->accoda(new RispostaHttp(404, '<html>404</html>', ['content-type' => 'text/html']));
prova(errore(fn () => $cl->scarica($token, '1')) !== null, 'HTTP 404');
$t->accoda(new RispostaHttp(200, '<html>accedi</html>', ['content-type' => 'text/html;charset=UTF-8']));
prova(errore(fn () => $cl->scarica($token, '1')) !== null, 'una pagina web non è il file');
$t->accoda(new RispostaHttp(200, ''));
prova(errore(fn () => $cl->scarica($token, '1')) !== null, 'file vuoto');
$t->accoda(new RispostaHttp(302, '', ['location' => 'https://altrove.example.org/']));
prova(errore(fn () => $cl->scarica($token, '1')) !== null, 'redirect: errore');

sezione('Utente');
[$cl, $t] = cliente();
$utente = [
    'id' => 132050, 'username' => 'utente@cineca.it', 'firstName' => 'NomeUtente', 'lastName' => 'CognomeUtente',
    'mail' => 'utente@cineca.it', 'tenant' => ['id' => 1, 'code' => 'cineca-it'], 'isDeleted' => false,
    'certificate' => [
        'id' => 163881024, 'aliasCertificato' => 'CINECA_CODICE_FISCALE', 'dataDiRevoca' => null,
        'dtInizioVldt' => 1716463266000, 'dtFineVldt' => 1811030400000, 'tipoOtp' => 'TSMS', 'status' => 'VALID',
    ],
];
// La guida non dice dove stanno i dati: in «message», come testo JSON o accanto a «code»
foreach ([
    'in message' => ['code' => 200, 'message' => $utente],
    'message testo JSON' => ['code' => 200, 'message' => json_encode($utente)],
    'accanto a code' => ['code' => 200] + $utente,
] as $nome => $corpo) {
    $t->accodaJson($corpo);
    $u = $cl->utente('utente@cineca.it');
    prova(
        $u?->puoFirmare() === true && $u->email === 'utente@cineca.it' && $u->nome === 'NomeUtente' && $u->cognome === 'CognomeUtente'
        && $u->statoCertificato === 'VALID' && $u->scadenzaCertificato?->format('Y') === '2027',
        "certificato VALID ($nome)",
    );
}
prova(ultima($t) === 'GET ' . $base . 'users/userInfo/utente%40cineca.it', 'GET users/userInfo/{email}');
$t->accodaJson(['code' => 200, 'message' => array_replace($utente, ['certificate' => null])]);
prova($cl->utente('utente@cineca.it')?->puoFirmare() === false, 'senza certificato non può firmare');
$t->accodaJson(['code' => 200, 'message' => array_replace($utente, ['certificate' => ['status' => 'EXPIRED']])]);
prova($cl->utente('utente@cineca.it')?->puoFirmare() === false, 'certificato non VALID');
$t->accodaJson(['code' => 200, 'message' => array_replace($utente, ['isDeleted' => true])]);
prova($cl->utente('utente@cineca.it')?->puoFirmare() === false, 'utente eliminato');
$t->accodaJson(['code' => 404], 404);
prova($cl->utente('chi@example.org') === null, '404 → null');
$t->accodaJson(['code' => '404']);
prova($cl->utente('chi@example.org') === null, 'HTTP 200 con code 404 → null');
$t->accoda(new RispostaHttp(404, ''));
prova($cl->utente('chi@example.org') === null, '404 senza corpo → null');
$t->accodaJson(['timestamp' => 1, 'status' => 404, 'error' => 'Not Found', 'path' => '/sbagliato'], 404);
prova(errore(fn () => $cl->utente('chi@example.org')) !== null, '404 di Spring (indirizzo sbagliato): errore, non «non esiste»');
$t->accoda(new RispostaHttp(404, '<html>404</html>'));
prova(errore(fn () => $cl->utente('chi@example.org')) !== null, '404 di Tomcat: errore');
$t->accodaJson($spring401, 401);
prova(errore(fn () => $cl->utente('chi@example.org'))?->codiceHttp === 401, '401: errore');
$t->accodaJson(['code' => 500], 500);
prova(errore(fn () => $cl->utente('chi@example.org'))?->codiceHttp === 500, '500: errore');

sezione('Il token non finisce negli errori');
foreach ([$token, $tokenGuida, 'BB2E0FEE10FC5C4845848A20CAA1633029741F72519796A'] as $tk) {
    [$cl, $t] = cliente();
    $t->accodaJson(['code' => 500, 'message' => "Errore strano sul processo `$tk'", 'description' => "token $tk non valido"]);
    $e = errore(fn () => $cl->stato($tk));
    $corto = substr($tk, 0, 4) . '…';
    prova(
        $e !== null && !str_contains($e->getMessage() . $e->messaggio . $e->descrizione, $tk) && str_contains($e->getMessage(), $corto),
        "mascherato in messaggio, message e description ($corto)",
    );
    prova($e !== null && !str_contains((string) $e, $tk), 'assente anche dalla traccia');
    $t->accoda(new RuntimeException("connessione caduta su {$base}process/$tk"));
    $e = errore(fn () => $cl->elimina($tk));
    prova($e !== null && !str_contains((string) $e, $tk) && $e->getPrevious() === null, 'assente dagli errori di trasporto');
}
prova(ErroreUSign::maschera('altro ' . $token . ' citato') === 'altro 68cd… citato', 'mascherato anche un token che non è della chiamata');

sezione('Avvio completo');
[$cl, $t] = cliente();
$servizio = new ServizioFirmaAsincrona($cl);
$t->accodaJson(['code' => 200, 'message' => $token])
    ->accodaJson(['code' => 200, 'message' => '11'])
    ->accodaJson(['code' => 200, 'message' => '12', 'description' => 'PDF_LOCKED'])
    ->accodaJson(['code' => 200, 'message' => 'Workflow state successfully changed to [sent-to-user]'])
    ->accodaJson(['code' => 200, 'message' => $link]);
$a = $servizio->avvia($richiesta, [new FileDaFirmare('a.pdf', $pdf, figlio: true), new FileDaFirmare('b.pdf', $pdf)]);
prova($a->token === $token && $a->link === $link && $a->fileIds === ['11', '12'], 'token, link e identificativi');
prova($a->avvisi === ['12' => 'PDF_LOCKED'], 'avvisi per file');
prova($t->richieste[1]['corpo']['isChild'] === 'false', 'il primo file non è mai figlio');
prova(
    array_map(static fn (array $r): string => $r['metodo'] . ' ' . str_replace([$base, $token], ['', 'T'], $r['url']), $t->richieste)
    === ['POST createProcess', 'POST upload/T', 'POST upload/T', 'PUT process/step/T', 'GET process/link/T'],
    'ordine delle chiamate',
);
$vuoto = false;
try {
    $servizio->avvia($richiesta, []);
} catch (InvalidArgumentException) {
    $vuoto = true;
}
prova($vuoto && count($t->richieste) === 5, 'senza file non si crea nulla');

$fallimento = ['code' => 500, 'message' => 'Unable to upload file', 'description' => "process associated with token `$token' doesn't exists"];
$passi = [
    'secondo upload' => [['code' => 200, 'message' => '11'], $fallimento],
    'step' => [['code' => 200, 'message' => '11'], ['code' => 200, 'message' => '12'], $fallimento],
    'link' => [['code' => 200, 'message' => '11'], ['code' => 200, 'message' => '12'], ['code' => 200, 'message' => 'ok'], $fallimento],
];
foreach ($passi as $nome => $risposte) {
    foreach ([['code' => 200, 'message' => 'deleted'], ['code' => 500, 'message' => 'Unable to delete', 'description' => 'altro guaio']] as $suDelete) {
        [$cl, $t] = cliente();
        $t->accodaJson(['code' => 200, 'message' => $token]);
        foreach ($risposte as $r) {
            $t->accodaJson($r);
        }
        $t->accodaJson($suDelete);
        $e = errore(fn () => (new ServizioFirmaAsincrona($cl))->avvia($richiesta, [new FileDaFirmare('a.pdf', $pdf), new FileDaFirmare('b.pdf', $pdf)]));
        prova(
            $e?->messaggio === 'Unable to upload file' && ultima($t) === 'DELETE ' . $base . 'process/' . $token
            && !str_contains((string) $e, $token),
            "fallisce al passo «{$nome}»: DELETE " . ($suDelete['code'] === 200 ? 'riuscito' : 'fallito') . ', rilanciato l\'errore originale',
        );
    }
}
[$cl, $t] = cliente();
$t->accodaJson(['code' => 500, 'message' => 'Unable to create process']);
errore(fn () => (new ServizioFirmaAsincrona($cl))->avvia($richiesta, [new FileDaFirmare('a.pdf', $pdf)]));
prova(count($t->richieste) === 1, 'se fallisce createProcess non c\'è nulla da cancellare');

// prepara(): firma sincrona, niente assegna e niente link
[$cl, $t] = cliente();
$t->accodaJson(['code' => 200, 'message' => $token])->accodaJson(['code' => 200, 'message' => '11'])->accodaJson(['code' => 200, 'message' => '12']);
$sincrona = new RichiestaProcesso(nome: 'qui', email: 'tizio@example.org', asincrono: false);
$a = (new ServizioFirmaAsincrona($cl))->prepara($sincrona, [new FileDaFirmare('a.pdf', $pdf), new FileDaFirmare('b.pdf', $pdf)]);
prova(
    $a->token === $token && $a->link === '' && $a->fileIds === ['11', '12']
    && array_map(static fn (array $r): string => $r['metodo'] . ' ' . str_replace([$base, $token], ['', 'T'], $r['url']), $t->richieste)
    === ['POST createProcess', 'POST upload/T', 'POST upload/T'],
    'prepara: crea e carica, senza assegna e senza link',
);
[$cl, $t] = cliente();
$t->accodaJson(['code' => 200, 'message' => $token])->accodaJson(['code' => 200, 'message' => '11'])->accodaJson($fallimento)->accodaJson(['code' => 200, 'message' => 'deleted']);
$e = errore(fn () => (new ServizioFirmaAsincrona($cl))->prepara($sincrona, [new FileDaFirmare('a.pdf', $pdf), new FileDaFirmare('b.pdf', $pdf)]));
prova($e?->messaggio === 'Unable to upload file' && ultima($t) === 'DELETE ' . $base . 'process/' . $token, 'prepara: se un caricamento fallisce il processo viene eliminato');

sezione('Raccolta');
[$cl, $t] = cliente();
$servizio = new ServizioFirmaAsincrona($cl);
$t->accodaJson($voce($token, 'active'));
$r = $servizio->raccogli($token);
prova($r->stato->valore === StatoProcesso::IN_CORSO && $r->firmati === [] && count($t->richieste) === 1, 'in corso: si chiede solo lo stato');
$nonFirmato = array_replace($fileGuida, ['file-id' => 2, 'work-flow-file-step' => 'upload']);
$t->accodaJson($voce($token, 'success'))
    ->accodaJson(['code' => 200, 'message' => [$fileGuida, $nonFirmato]])
    ->accoda(new RispostaHttp(200, $pdf));
$r = $servizio->raccogli($token);
prova(count($r->firmati) === 1 && $r->firmati[0]->fileId === '56789' && $r->firmati[0]->dati === $pdf && count($r->file) === 2, 'scaricati solo i file firmati');
$t->accodaJson($voce($token, 'completed'))->accodaJson(['code' => 200, 'message' => [$nonFirmato]]);
prova(errore(fn () => $servizio->raccogli($token)) !== null, 'firmato ma nessun file «signed»: errore, non una raccolta vuota');

sezione('Cliente finto');
$finto = new ClienteFintoUSign();
$servizio = new ServizioFirmaAsincrona($finto);
$a = $servizio->avvia($richiesta, [new FileDaFirmare('a.pdf', $pdf), new FileDaFirmare('b.pdf', $pdf . 'b')]);
prova(str_starts_with($a->link, 'https://') && count($a->fileIds) === 2, 'avvio');
prova($servizio->raccogli($a->token)->stato->valore === StatoProcesso::IN_CORSO, 'in corso');
$finto->firma($a->token);
$r = $servizio->raccogli($a->token);
prova($r->stato->valore === StatoProcesso::FIRMATO && $r->firmati[0]->dati === $pdf && $r->firmati[1]->dati === $pdf . 'b', 'firmato: torna lo stesso PDF');
$b = $servizio->avvia($richiesta, [new FileDaFirmare('a.pdf', $pdf)]);
$finto->rifiuta($b->token, 'manca un allegato');
$s = $finto->stato($b->token);
prova($s->valore === StatoProcesso::RIFIUTATO && $s->rifiuti[0]['motivo'] === 'manca un allegato', 'rifiutato con motivo');
$d = $servizio->avvia($richiesta, [new FileDaFirmare('a.pdf', $pdf)]);
$finto->scade($d->token);
prova($finto->stato($d->token)->valore === StatoProcesso::SCADUTO, 'scaduto');
$finto->elimina($d->token);
$s = $finto->stati([$d->token, 'ignoto']);
prova($s[$d->token]->valore === StatoProcesso::ELIMINATO && $s['ignoto']->valore === StatoProcesso::SCONOSCIUTO, 'eliminato e sconosciuto');
prova(errore(fn () => $finto->stato('ignoto')) !== null, 'processo inesistente');
$finto->guasta('assegna');
$quanti = count($finto->processi);
$e = errore(fn () => $servizio->avvia($richiesta, [new FileDaFirmare('a.pdf', $pdf)]));
$ultimo = array_values($finto->processi)[$quanti] ?? null;
prova($e !== null && $ultimo['stato'] === 'deleted', 'guasto simulato: il processo viene cancellato');
prova($finto->utente('a@example.org') === null, 'utente non registrato');
$finto->aggiungiUtente(new UtenteUSign('A@example.org', statoCertificato: 'VALID'));
prova($finto->utente('a@example.org')?->puoFirmare() === true, 'utente registrato');

sezione('Trasporto registrato');
$righe = [];
$finto = new TrasportoFinto();
$registrato = new TrasportoRegistrato($finto, static function (string $r) use (&$righe): void {
    $righe[] = $r;
});
$cl = new ClienteHttpUSign(new ConfigUSign('https://firma.example.org/my-web-firma', 'utenza-di-prova'), 'segreto-di-prova', $registrato);
$scritto = static function () use (&$righe): string {
    $tutto = implode("\n", $righe);
    $righe = [];

    return $tutto;
};
$visto = ''; // tutto ciò che è stato scritto, per il controllo finale sulle credenziali

$finto->accodaJson(['code' => 200, 'message' => $tokenGuida]);
$ricevuto = $cl->creaProcesso($richiesta);
$out = $scritto();
$visto .= $out;
prova($ricevuto === $tokenGuida, 'la risposta arriva intatta a chi chiama');
prova(
    str_contains($out, '> POST /my-web-firma/api/public/createProcess') && str_contains($out, '< HTTP 200 · Content-Type: application/json')
    && !str_contains($out, 'firma.example.org'),
    'metodo, percorso senza server, stato e Content-Type',
);
prova(!str_contains($out, $tokenGuida) && str_contains($out, '"message":"1234…"'), 'token di createProcess mascherato anche se non è un UUID');
prova(!str_contains($out, 'mario.rossi'), 'il corpo inviato non si scrive');

$finto->accodaJson(['code' => 200, 'message' => '11']);
$cl->caricaFile($tokenGuida, new FileDaFirmare('segreto.pdf', $pdf . 'CONTENUTO-DEL-FILE'));
$out = $scritto();
$visto .= $out;
prova(str_contains($out, 'campi inviati (multipart): file, typeFirma, isChild, flMarcaTemporale'), 'nomi dei campi multipart');
prova(!str_contains($out, 'CONTENUTO-DEL-FILE') && !str_contains($out, 'segreto.pdf'), 'né contenuto né nome del file');
prova(str_contains($out, '/upload/1234…') && !str_contains($out, $tokenGuida), 'token mascherato nel percorso');

$finto->accodaJson(['code' => 500, 'message' => "Processo $tokenGuida di mario.rossi@test.it", 'description' => "altro $token, d'angelo@unical e x%40y.it"]);
errore(fn () => $cl->stato($token));
$out = $scritto();
$visto .= $out;
prova(!str_contains($out, $tokenGuida) && !str_contains($out, $token) && str_contains($out, '/process/status/68cd…'), 'token mascherati nel corpo e nel percorso');
prova(
    str_contains($out, 'ma…@test.it') && str_contains($out, "d'…@unical") && str_contains($out, 'x…@y.it')
    && !str_contains($out, 'mario.rossi') && !str_contains($out, 'angelo'),
    'email mascherate (anche senza il punto nel dominio e con %40)',
);

$finto->accodaJson(['code' => 404], 404);
$cl->utente('mario.rossi@test.it');
$out = $scritto();
$visto .= $out;
prova(str_contains($out, '/users/userInfo/ma…@test.it') && !str_contains($out, 'mario.rossi'), 'email mascherata nel percorso');

$finto->accoda(new RispostaHttp(200, $pdf, ['content-type' => 'application/octet-stream']));
prova($cl->scarica($token, '56789') === $pdf, 'binario intatto per chi chiama');
$out = $scritto();
$visto .= $out;
prova(
    str_contains($out, '(binario: ' . strlen($pdf) . ' byte; primi byte: 25 50 44 46') && !str_contains($out, 'prova')
    && str_contains($out, '/downloadFile/68cd…?fileId=56789'),
    'corpo binario: solo dimensione e primi byte',
);

// Il token sta a cavallo dei 4000 caratteri: tagliando prima di mascherare ne resterebbe un pezzo
$finto->accodaJson(str_repeat('a ', 1995) . $tokenGuida . str_repeat(' fine', 500));
errore(fn () => $cl->stato($tokenGuida));
$out = $scritto();
$visto .= $out;
prova(str_contains($out, '(tagliato; la risposta è di ') && !str_contains($out, '1234-q') && strlen($out) < 4300, 'corpo lungo: prima si maschera, poi si taglia');

$finto->accoda(new RuntimeException("connessione caduta su {$base}process/$tokenGuida"));
errore(fn () => $cl->elimina($tokenGuida));
$out = $scritto();
$visto .= $out;
prova(str_contains($out, '< nessuna risposta: connessione caduta') && !str_contains($out, $tokenGuida), 'errore di rete: scritto, mascherato e rilanciato');

prova(
    !str_contains($visto, 'Authorization') && !str_contains($visto, 'Basic ') && !str_contains($visto, 'segreto-di-prova')
    && !str_contains($visto, base64_encode('utenza-di-prova:segreto-di-prova')),
    'mai le intestazioni della richiesta né le credenziali',
);

sezione('TrasportoRegistrato: codice fiscale e redirect');
$cf = TrasportoRegistrato::mascheraCodiceFiscale('{"aliasCertificato":"CINECA_RSSMRA80A01H501U","fiscalCode":"rssmra80a01h501u"}');
prova(!str_contains(strtoupper($cf), 'RSSMRA80A01H501U') && str_contains($cf, 'CINECA_RSS…'), 'codice fiscale mascherato, anche minuscolo e dentro un alias');
prova(TrasportoRegistrato::mascheraCodiceFiscale('ALTRO e 1234-qwerty-5678') === 'ALTRO e 1234-qwerty-5678', 'il resto del testo non cambia');
$righe = [];
$finto = new TrasportoFinto();
$finto->accoda(new RispostaHttp(302, '', ['location' => 'https://idp.esempio/login?u=mario.rossi@esempio.it']));
(new TrasportoRegistrato($finto, static function (string $r) use (&$righe): void { $righe[] = $r; }))->richiesta('GET', 'https://servizio.esempio/my-web-firma/api/public/process/link/abc');
prova(str_contains(implode("\n", $righe), 'Location: https://idp.esempio/login?u=ma…@esempio.it'), 'redirect: si vede dove porta, con l\'email mascherata');

echo "\n$ok ok, $ko KO\n";
exit($ko === 0 ? 0 : 1);
