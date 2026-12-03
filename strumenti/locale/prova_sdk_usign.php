<?php

declare(strict_types=1);

/*
 * Prova U8a — come si comporta l'SDK JavaScript di Cineca (firma «sincrona» dentro una pagina nostra).
 * STRUMENTO SOLO LOCALE, non fa parte del portale e non va mai sul server:
 *  - si raggiunge dal server di strumenti/locale/avvia.sh (php -S) su http://127.0.0.1:8080/__prova_sdk_usign (vedi router.php);
 *  - risponde 404 se il server non è il php -S locale, se la richiesta non arriva da 127.0.0.1/::1 o se l'indirizzo
 *    usato non è 127.0.0.1/localhost;
 *  - le credenziali sono solo le variabili d'ambiente USIGN_URL, USIGN_UTENTE, USIGN_PASSWORD della finestra che ha lanciato
 *    avvia.sh, e l'indirizzo deve essere di pre-produzione (…pp.cineca.it);
 *  - niente database e niente sessione del portale: usa solo la libreria firma/php-usign e una sessione PHP propria;
 *  - NESSUNA Content-Security-Policy (è una prova locale: il portale vero ne avrà una restrittiva e dovrà ammettere il server
 *    U-Sign in script-src, frame-src e connect-src). La pagina manda solo Cache-Control: no-store.
 */

use Unical\USign\ClienteHttpUSign;
use Unical\USign\ConfigUSign;
use Unical\USign\ErroreUSign;
use Unical\USign\FileDaFirmare;
use Unical\USign\RichiestaProcesso;
use Unical\USign\StatoProcesso;
use Unical\USign\TrasportoRegistrato;

// ---- 1. Solo qui: server locale, indirizzo locale -------------------------------------------------------------------------
$host = strtolower((string) preg_replace('~:\d+$~', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));
if (PHP_SAPI !== 'cli-server'
    || !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)
    || !in_array($host, ['127.0.0.1', 'localhost', '[::1]'], true)) {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../../firma/php-usign/autoload.php';

header('Cache-Control: no-store, max-age=0');
header('Pragma: no-cache');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex');

$h = static fn (mixed $s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$cartella = dirname(__DIR__, 2) . '/cache/prova_sdk_usign';
$indirizzo = '/__prova_sdk_usign';

// ---- 2. Sessione propria della pagina ---------------------------------------------------------------------------------------
session_name('PROVA_SDK_USIGN');
session_set_cookie_params(['path' => '/', 'httponly' => true, 'samesite' => 'Strict']);
session_start();
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
}

/** La testata di ogni schermata: testi grandi, un passo per volta. */
function testa(string $titolo, string $passo): void
{
    echo '<!doctype html><html lang="it"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">',
        '<title>Prova SDK U-Sign · locale</title><style>',
        'body{font-family:system-ui,Segoe UI,sans-serif;font-size:20px;line-height:1.5;max-width:900px;margin:1.5rem auto;padding:0 18px;color:#1e293b}',
        'h1{font-size:1.5rem;margin:0 0 .2rem}.passo{color:#64748b;font-size:1rem;margin:0 0 1.2rem}',
        'label{display:block;margin:1rem 0 .3rem;font-weight:600}input[type=email],input[type=file],select{font-size:1.1rem;padding:.5rem;width:100%;box-sizing:border-box}',
        'button{font-size:1.2rem;padding:.7rem 1.4rem;margin:.5rem .5rem .5rem 0;border:0;border-radius:8px;background:#0b5cad;color:#fff;cursor:pointer}',
        'button.rosso{background:#b30000}button.grigio{background:#475569}',
        '.avviso{background:#fff7ed;border:2px solid #fb923c;padding:.8rem 1rem;border-radius:8px;margin:1rem 0}',
        '.ok{background:#f0fdf4;border:2px solid #4ade80;padding:.8rem 1rem;border-radius:8px;margin:1rem 0}',
        '.errore{background:#fef2f2;border:2px solid #f87171;padding:.8rem 1rem;border-radius:8px;margin:1rem 0}',
        'pre{background:#0f172a;color:#e2e8f0;padding:.8rem 1rem;border-radius:8px;overflow:auto;font-size:.85rem;white-space:pre-wrap;word-break:break-word}',
        'code{background:#e2e8f0;padding:0 .3rem;border-radius:4px}',
        '#sdk-riquadro{margin:1rem 0}#sdk-riquadro iframe{width:100%;height:640px;border:2px solid #94a3b8;border-radius:8px}',
        '</style></head><body><h1>', htmlspecialchars($titolo, ENT_QUOTES, 'UTF-8'), '</h1><p class="passo">',
        htmlspecialchars($passo, ENT_QUOTES, 'UTF-8'), ' · prova locale, pre-produzione</p>';
}

function piede(): void
{
    echo '</body></html>';
}

/** I pulsanti sempre presenti quando c'è un processo. */
function azioni(string $indirizzo, string $csrf, array $quali): void
{
    $etichette = [
        'firma' => ['Firma qui', ''],
        'controlla' => ['Controlla', 'grigio'],
        'elimina' => ['Elimina il processo', 'rosso'],
    ];
    foreach ($quali as $a) {
        [$testo, $classe] = $etichette[$a];
        echo '<form method="post" action="', htmlspecialchars($indirizzo, ENT_QUOTES, 'UTF-8'), '" style="display:inline">',
            '<input type="hidden" name="csrf" value="', htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'), '">',
            '<input type="hidden" name="azione" value="', $a, '"><button class="', $classe, '">', $testo, '</button></form>';
    }
}

function fermati(string $titolo, string $testoHtml): never
{
    testa($titolo, 'Non posso partire');
    echo '<div class="errore">', $testoHtml, '</div>';
    piede();
    exit;
}

// ---- 3. Credenziali dall'ambiente, solo pre-produzione ------------------------------------------------------------------
$config = ConfigUSign::daAmbiente();
$password = (string) (getenv('USIGN_PASSWORD') ?: '');
$mancanti = array_keys(array_filter([
    'USIGN_URL' => $config->urlBase === '',
    'USIGN_UTENTE' => trim($config->utente) === '',
    'USIGN_PASSWORD' => $password === '',
]));
if ($mancanti !== []) {
    fermati('Mancano le credenziali', '<p><b>Mancano le variabili d\'ambiente: ' . $h(implode(', ', $mancanti)) . '.</b></p>'
        . '<p>Vanno impostate nella finestra PowerShell <u>da cui lanci avvia.sh</u> (non si scrivono in nessun file). '
        . 'I comandi sono nella sezione «Prova U8a» di <code>documentazione/piano_firma_usign.md</code>. Poi riavvia il server.</p>');
}
if (($problema = $config->incompleta()) !== null) {
    fermati('Indirizzo non valido', '<p>' . $h($problema) . '</p>');
}
$hostUSign = strtolower((string) parse_url($config->urlBase, PHP_URL_HOST));
if (!str_ends_with($hostUSign, '.pp.cineca.it')) {
    fermati('Solo pre-produzione', '<p>L\'indirizzo configurato (<code>' . $h($hostUSign) . '</code>) non è di pre-produzione: '
        . 'questa prova accetta solo indirizzi che finiscono con <code>.pp.cineca.it</code>.</p>');
}
$base = rtrim($config->urlBase, '/');   // senza la barra finale: l'SDK la vuole così

$p = $_SESSION['p'] ?? null;   // il processo in corso (token compreso: resta solo qui, mai in URL né in log)
$azione = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf'], (string) ($_POST['csrf'] ?? ''))) {
        http_response_code(400);
        fermati('Richiesta non valida', '<p>Ricarica la pagina e riprova.</p>');
    }
    $azione = (string) ($_POST['azione'] ?? '');
}

$mascheraErrore = static fn (\Throwable $e, ?string $token): string => TrasportoRegistrato::mascheraEmail(
    ErroreUSign::maschera($e->getMessage(), $token !== null ? [$token] : []),
);

try {
    $cliente = new ClienteHttpUSign($config, $password);

    // ---- 4. Azioni ---------------------------------------------------------------------------------------------------------
    if ($azione === 'ricomincia') {
        unset($_SESSION['p']);
        $p = null;
        $azione = '';
    }

    // b) Crea il processo
    if ($azione === 'crea') {
        $email = trim((string) ($_POST['email'] ?? ''));
        $asincrono = ($_POST['async'] ?? '') === 'true';
        $assegna = ($_POST['assegna'] ?? '') === 'si';
        // Uno o più PDF: più PDF = un solo processo e una sola firma con OTP, come «Firma con U-Sign» della scrivania
        $scelti = [];
        $f = $_FILES['pdf'] ?? null;
        foreach (is_array($f) && is_array($f['tmp_name'] ?? null) ? array_keys($f['tmp_name']) : [] as $i) {
            if (($f['error'][$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $f['tmp_name'][$i])) {
                continue;
            }
            $contenuto = (string) file_get_contents((string) $f['tmp_name'][$i]);
            if (!str_starts_with($contenuto, '%PDF')) {
                $scelti = [];
                break;
            }
            $nomeScelto = trim((string) preg_replace('/[^\p{L}\p{N}._ ()-]+/u', '_', basename((string) $f['name'][$i])), ' .') ?: 'prova.pdf';
            $scelti[] = [$nomeScelto, $contenuto];
        }
        $problema = match (true) {
            filter_var($email, FILTER_VALIDATE_EMAIL) === false => 'L\'email del firmatario non è valida.',
            $scelti === [] => 'Scegli uno o più file PDF dal computer (solo PDF).',
            count($scelti) > 5 => 'Per la prova bastano al massimo 5 PDF.',
            default => null,
        };
        if ($problema !== null) {
            $azione = '';
            $messaggio = ['errore', $problema];
        } else {
            if (!is_dir($cartella) && !@mkdir($cartella, 0700, true)) {
                throw new \RuntimeException('Non riesco a creare la cartella ' . $cartella);
            }
            $originali = [];
            foreach ($scelti as $i => [, $contenuto]) {
                $originali[$i] = $cartella . '/originale_' . date('Ymd_His') . '_' . ($i + 1) . '.pdf';
                file_put_contents($originali[$i], $contenuto);
            }

            $utente = $cliente->utente($email);
            if ($utente === null) {
                throw new ErroreUSign('U-Sign non conosce l\'indirizzo ' . $email . '.');
            }
            $token = $cliente->creaProcesso(new RichiestaProcesso(
                nome: 'Prova SDK U8a',
                email: $email,
                descrizione: 'Prova locale dell\'SDK JavaScript',
                mittente: 'Prova SDK U8a',
                asincrono: $asincrono,
            ));
            try {
                $caricati = [];
                foreach ($scelti as [$nomeScelto, $contenuto]) {
                    $caricati[] = $cliente->caricaFile($token, new FileDaFirmare($nomeScelto, $contenuto));
                }
                if ($assegna) {
                    $cliente->assegna($token);
                }
            } catch (\Throwable $e) {
                try {
                    $cliente->elimina($token);
                } catch (\Throwable) {
                    // conta di più il motivo per cui è fallito
                }
                throw $e;
            }
            $p = $_SESSION['p'] = [
                'token' => $token,
                'email' => $email,
                'async' => $asincrono,
                'assegna' => $assegna,
                // fileId => PDF originale salvato, per il comando di controllo dopo la firma
                'originali' => array_combine(array_map(static fn ($c): string => $c->fileId, $caricati), $originali),
                'nome' => implode(', ', array_column($scelti, 0)),
                'fileId' => implode(', ', array_map(static fn ($c): string => $c->fileId, $caricati)),
                'avviso' => implode(' · ', array_filter(array_map(static fn ($c): ?string => $c->avviso, $caricati))) ?: null,
                'certificato' => $utente->statoCertificato,
                'puoFirmare' => $utente->puoFirmare(),
            ];
        }
    }

    // ---- 5. Schermate ----------------------------------------------------------------------------------------------------
    if ($p === null) {
        // a) modulo
        testa('Prova dell\'SDK di firma', 'Passo 1 di 4 · i dati');
        if (isset($messaggio)) {
            echo '<div class="', $messaggio[0], '">', $h($messaggio[1]), '</div>';
        }
        echo '<div class="avviso">Server U-Sign: <b>', $h($hostUSign), '</b> (pre-produzione). Utenza: <b>', $h($config->utente), '</b>.</div>',
            '<form method="post" action="', $h($indirizzo), '" enctype="multipart/form-data">',
            '<input type="hidden" name="csrf" value="', $h($_SESSION['csrf']), '"><input type="hidden" name="azione" value="crea">',
            '<label for="email">Email del firmatario (censito su U-Sign)</label><input type="email" id="email" name="email" required>',
            '<label for="pdf">File PDF (dal computer): uno, oppure più di uno insieme (Ctrl+clic)</label><input type="file" id="pdf" name="pdf[]" accept="application/pdf,.pdf" multiple required>',
            '<label for="async">Come si crea il processo</label><select id="async" name="async">',
            '<option value="false">async = false (sincrono: la prima prova)</option><option value="true">async = true (come oggi)</option></select>',
            '<label for="assegna">Assegna il processo a chi firma</label><select id="assegna" name="assegna">',
            '<option value="no">No, non assegnare (la prima prova)</option><option value="si">Sì, con lo step «sent-to-user» (assegna)</option></select>',
            '<p><button>Crea il processo</button></p></form>';
        piede();
        exit;
    }

    $token = $p['token'];
    $riga = static fn (string $k, string $v): string => '<tr><td style="padding:.15rem 1rem .15rem 0;color:#475569">' . $k . '</td><td><b>' . $v . '</b></td></tr>';
    $riassunto = '<table>' . $riga('Firmatario', $h($p['email'])) . $riga('async', $p['async'] ? 'true' : 'false')
        . $riga('Assegnato (sent-to-user)', $p['assegna'] ? 'sì' : 'no') . $riga(count($p['originali']) > 1 ? 'File (' . count($p['originali']) . ')' : 'File', $h($p['nome']))
        . $riga('fileId', $h($p['fileId'])) . $riga('Certificato del firmatario', $h($p['certificato'] ?: '(nessuno)') . ($p['puoFirmare'] ? '' : ' — NON può firmare'))
        . $riga('Avvisi del caricamento', $p['avviso'] !== null ? $h($p['avviso']) : 'nessuno') . '</table>';

    if ($azione === 'elimina') {
        // e) elimina
        $cliente->elimina($token);
        unset($_SESSION['p']);
        testa('Processo eliminato', 'Passo 4 di 4 · fine');
        echo '<div class="ok">Il processo è stato eliminato da U-Sign. I PDF originali restano in <code>', $h($cartella), '</code>.</div>';
        azioni($indirizzo, $_SESSION['csrf'], []);
        echo '<form method="post" action="', $h($indirizzo), '"><input type="hidden" name="csrf" value="', $h($_SESSION['csrf']),
            '"><input type="hidden" name="azione" value="ricomincia"><button>Nuova prova</button></form>';
        piede();
        exit;
    }

    if ($azione === 'controlla') {
        // d) controlla
        testa('Che cosa risulta su U-Sign', 'Passo 4 di 4 · controllo');
        $stato = $cliente->stato($token);
        $file = $cliente->file($token);
        echo '<pre>Stato: ', $h($stato->valore), "\nValore ricevuto: ", $h($stato->grezzo !== '' ? $stato->grezzo : '(vuoto)'),
            "\nRifiuti: ", $stato->rifiuti === [] ? 'nessuno' : (string) count($stato->rifiuti);
        foreach ($stato->rifiuti as $r) {
            echo "\n  ", $h($r['data']), '  ', $h(TrasportoRegistrato::mascheraEmail($r['motivo']));
        }
        echo "\nFile del processo: ", count($file);
        foreach ($file as $f) {
            echo "\n  fileId ", $h($f->fileId), '  ', $h($f->nome), "\n    work-flow-file-step: ", $h($f->passo !== '' ? $f->passo : '(assente)'),
                "\n    firmato: ", $f->firmato ? 'sì' : 'no', $f->firmatari !== [] ? '  (' . $h(implode(', ', $f->firmatari)) . ')' : '';
        }
        echo '</pre>';
        if ($stato->valore === StatoProcesso::FIRMATO) {
            $salvati = [];
            foreach ($file as $f) {
                if ($f->firmato) {
                    $dati = $cliente->scarica($token, $f->fileId);
                    $nomeFile = trim((string) preg_replace('/[^\p{L}\p{N}._ ()-]+/u', '_', basename($f->nome)), ' .') ?: 'file.pdf';
                    $percorso = $cartella . '/firmato_' . date('Ymd_His') . '_' . preg_replace('/\W+/', '', $f->fileId) . '_' . $nomeFile;
                    if (@file_put_contents($percorso, $dati) !== strlen($dati)) {
                        throw new \RuntimeException('Non riesco a salvare ' . $percorso);
                    }
                    $salvati[] = [$percorso, strlen($dati), (string) ($p['originali'][$f->fileId] ?? '')];
                }
            }
            if ($salvati === []) {
                echo '<div class="avviso">Il processo risulta firmato ma nessun file è indicato come firmato.</div>';
            }
            foreach ($salvati as [$percorso, $byte, $originale]) {
                echo '<div class="ok">PDF firmato salvato (', $byte, ' byte):<br><code>', $h($percorso), '</code><br><br>Per controllarlo, dalla cartella del progetto:'
                    , '<pre>C:\\xampp\\php\\php.exe strumenti/locale/controlla_pdf_usign.php "', $h($originale !== '' ? $originale : '(originale non trovato)'), '" "', $h($percorso), '"</pre></div>';
            }
        } else {
            echo '<div class="avviso">Non risulta firmato (stato ', $h($stato->valore), '): non c\'è ancora nulla da scaricare.</div>';
        }
        azioni($indirizzo, $_SESSION['csrf'], ['firma', 'controlla', 'elimina']);
        piede();
        exit;
    }

    if ($azione === 'firma') {
        // c) Firma qui: l'SDK di Cineca nel riquadro
        testa('Firma qui', 'Passo 3 di 4 · la firma');
        echo '<p>Il riquadro qui sotto lo serve Cineca: il PIN e il codice si scrivono lì dentro.</p><div id="sdk-riquadro"></div>',
            '<h2 style="font-size:1.1rem">Che cosa ha risposto l\'SDK (callback)</h2><pre id="esito-sdk">(ancora nulla)</pre>',
            '<h2 style="font-size:1.1rem">Messaggi dell\'SDK (solo i nomi, mai i valori)</h2><pre id="messaggi-sdk">(ancora nulla)</pre>';
        azioni($indirizzo, $_SESSION['csrf'], ['firma', 'controlla', 'elimina']);
        $dati = ['token' => $token, 'base' => $base, 'origine' => 'https://' . $hostUSign];
        echo '<script type="application/json" id="dati-prova">',
            json_encode($dati, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR), '</script>';
        // L'SDK, nel suo body.onload, usa $("#otpForm").hide() (jQuery) e window.initAsync(): senza jQuery bastano questi due segnaposto.
        echo '<script>window.$ = function () { return { hide: function () {}, show: function () {} }; }; window.initAsync = function () {};</script>';
        echo '<script src="', $h($base), '/sdk/api-client-lib.js" id="sdk-script"></script>';
        echo <<<'JS'
        <script>
        (function () {
            var P = JSON.parse(document.getElementById('dati-prova').textContent);
            var mascherato = function (v) {
                var s;
                try { s = typeof v === 'string' ? v : JSON.stringify(v, null, 2); } catch (e) { s = String(v); }
                return String(s).split(P.token).join('«token»');
            };
            var scrivi = function (id, testo) {
                var el = document.getElementById(id);
                if (el.getAttribute('data-vuoto') !== '0') { el.textContent = ''; el.setAttribute('data-vuoto', '0'); }
                el.textContent += new Date().toLocaleTimeString() + '  ' + testo + '\n';
            };

            // Solo i NOMI di ciò che l'SDK si scambia con il riquadro: nei messaggi del flusso Aruba SMS/chiamata può esserci il PIN.
            window.addEventListener('message', function (ev) {
                if (ev.origin !== P.origine) { return; }
                var d = ev.data;
                if (typeof d === 'string') { try { d = JSON.parse(d); } catch (e) { scrivi('messaggi-sdk', '(testo non JSON, ' + d.length + ' caratteri)'); return; } }
                if (!d || typeof d !== 'object') { return; }
                var dati = d.data;
                scrivi('messaggi-sdk', JSON.stringify({
                    callback: d.callback || null, op: d.op || null, provider: d.provider || null, otpType: d.otpType || null,
                    data: dati && typeof dati === 'object' ? 'chiavi: ' + Object.keys(dati).join(',') : typeof dati
                }));
            });

            function parti() {
                if (!window.SDK) { scrivi('esito-sdk', 'ERRORE: l\'SDK non si è caricato da ' + P.base + '/sdk/api-client-lib.js (guarda la console e la rete del browser).'); return; }
                if (SDK.config.BASE_URL !== P.base) {
                    scrivi('esito-sdk', 'ATTENZIONE: l\'SDK ha dentro l\'indirizzo ' + SDK.config.BASE_URL + ' e USIGN_URL è ' + P.base + '.');
                }
                var config = { iframe: true, iframeParent: 'sdk-riquadro', language: 'IT' };   // iframeParent è l'ID dell'elemento, non l'elemento
                try {
                    SDK.init({ BASE_URL: P.base, iframe: true, iframeParent: 'sdk-riquadro', language: 'IT' });
                    SDK.requestAndProcessOTP({ token: P.token }, config,
                        function (risposta) { scrivi('esito-sdk', 'SUCCESSO:\n' + mascherato(risposta)); },
                        function (errore) { scrivi('esito-sdk', 'ERRORE:\n' + mascherato(errore)); });
                    scrivi('esito-sdk', 'requestAndProcessOTP chiamata: aspetta il riquadro (e il codice dall\'app).');
                } catch (e) {
                    scrivi('esito-sdk', 'ECCEZIONE: ' + mascherato(e && e.message ? e.message : e));
                }
            }
            if (document.readyState === 'complete') { parti(); } else { window.addEventListener('load', parti); }
        })();
        </script>
        JS;
        piede();
        exit;
    }

    // b) processo creato (o rientro dopo un'altra schermata)
    testa('Processo creato', 'Passo 2 di 4 · pronto per firmare');
    echo '<div class="ok">Il processo è stato creato e il PDF caricato.</div>', $riassunto;
    if (!$p['puoFirmare']) {
        echo '<div class="avviso">Attenzione: per U-Sign questo utente non può firmare (certificato non VALID).</div>';
    }
    azioni($indirizzo, $_SESSION['csrf'], ['firma', 'controlla', 'elimina']);
    piede();
} catch (ErroreUSign $e) {
    http_response_code(200);
    testa('U-Sign ha risposto con un errore', 'Errore');
    echo '<div class="errore">', $h($mascheraErrore($e, $p['token'] ?? null)), $e->codiceHttp > 0 ? ' (HTTP ' . $e->codiceHttp . ')' : '', '</div>';
    echo '<form method="post" action="', $h($indirizzo), '"><input type="hidden" name="csrf" value="', $h($_SESSION['csrf']),
        '"><input type="hidden" name="azione" value="', isset($_SESSION['p']) ? 'controlla' : 'ricomincia', '"><button class="grigio">',
        isset($_SESSION['p']) ? 'Controlla' : 'Ricomincia', '</button></form>';
    if (isset($_SESSION['p'])) {
        azioni($indirizzo, $_SESSION['csrf'], ['elimina']);
    }
    piede();
} catch (\Throwable $e) {
    // Mai la traccia: potrebbe contenere token o credenziali
    testa('Errore', 'Errore');
    echo '<div class="errore">', $h($mascheraErrore($e, $p['token'] ?? null)), '</div>';
    piede();
}
