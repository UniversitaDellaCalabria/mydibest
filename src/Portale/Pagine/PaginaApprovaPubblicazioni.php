<?php

declare(strict_types=1);

namespace App\Portale\Pagine;

use App\Auth\Csrf;
use App\Auth\Flash;
use App\Auth\Sessione;
use App\Auth\UtenteRepository;
use App\Http\Pagina;
use App\Http\Richiesta;
use App\Http\Risposta;
use App\Http\Vista;
use App\Portale\Instradamento\SincronizzaAccesso;
use App\Pubblicazioni\ApprovazionePubblicazioni;
use App\Pubblicazioni\ConfigurazioneCampi;
use App\Portale\Vista\Testi;
use App\Pubblicazioni\Costanti;
use App\Pubblicazioni\CorrezionePubblicazione;
use App\Pubblicazioni\DecisionePubblicazione;
use App\Pubblicazioni\ImpostazioniPubblicazioni;
use App\Pubblicazioni\NotifichePubblicazioni;
use App\Pubblicazioni\PubblicazioniRepository;
use App\Pubblicazioni\RegistroModifiche;
use App\Pubblicazioni\RiepilogoRichiesta;
use App\Pubblicazioni\ServizioPubblicazioni;
use App\Pubblicazioni\VistaRichiesta;

/**
 * La pagina di chi approva le richieste di pubblicazione (approva_pubblicazioni.php), per tutti e due i passaggi: chi controlla, Direttore. La apre anche chi è informato all'invio, che legge e basta. NON sta nel pannello:
 * il Direttore non ha il modulo Amministrazione, e l'accesso non è un permesso del pannello ma l'avere un ruolo in uno dei due passaggi, o tra gli informati all'invio, con un account collegato
 * (ApprovazionePubblicazioni::puoLeggere, per persona_id e mai per email).
 *
 * L'accesso a una pagina pubblica non lo decide il Nucleo (vedi AccessoPortale), quindi lo decide questa classe, PRIMA di tutto: non collegato = login SSO e ritorno qui;
 * collegato ma senza ruolo = 403. Il token CSRF di ogni POST lo controlla il Nucleo prima di costruire la classe.
 *
 *  - elenco (nessun ?id): «Da approvare», le sole richieste che QUELLA persona può decidere adesso (titolo, passaggio, chi, data dell'evento, inviata il, miniatura della locandina) e
 *    «Decise di recente» con CHI ha deciso e QUANDO;
 *  - richiesta aperta (?id=N): in alto i passaggi (chi ha fatto cosa e quando), poi il riepilogo con i file scaricabili e i pulsanti grandi per il passaggio in cui sta la richiesta
 *    (Approva · Salva e approva · Approva e manda all'ufficio, e Respingi, che chiede il motivo). Chi è informato all'invio non ha pulsanti e apre solo le richieste con una delle sue voci (ServizioPubblicazioni::puoVedere);
 *  - chi controlla (primo passaggio, richiesta «da_rivedere» arrivata dal modulo) trova i testi in un modulo da correggere: «Salva le correzioni» e «Salva e approva» (CorrezionePubblicazione:
 *    i file non si toccano). Se il salvataggio non riesce (un campo da sistemare, un'altra persona ha corretto prima) la pagina si ridisegna col testo scritto, senza redirect;
 *  - chi ha corretto lascia il registro: chiunque apra la richiesta legge «Testi rivisti da X: titolo, contenuto» e può aprire com'era prima;
 *  - POST: approva / respingi / correggi, con il passaggio che la persona ha visto (campo «fase»). Se un altro ha già fatto quel passaggio, o la richiesta è andata avanti, un messaggio chiaro e si
 *    torna alla richiesta, che mostra chi ha deciso.
 * Dopo una decisione partono le email del passaggio dopo e degli altri dello stesso passaggio (NotifichePubblicazioni::richiestaDecisa); un errore di invio non cambia mai l'esito.
 * Il disegno è in viste/pubblico/approva_pubblicazioni.php.
 */
final class PaginaApprovaPubblicazioni implements Pagina
{
    /** Quante richieste decise si mostrano nell'elenco. */
    private const DECISE_RECENTI = 10;

    public function __construct(
        private readonly ApprovazionePubblicazioni $approvazione,
        private readonly PubblicazioniRepository $repo,
        private readonly NotifichePubblicazioni $notifiche,
        private readonly ConfigurazioneCampi $config,
        private readonly UtenteRepository $utenti,
        private readonly Sessione $sessione,
        private readonly Csrf $csrf,
        private readonly Flash $flash,
        private readonly SincronizzaAccesso $sincronizza,
        private readonly ServizioPubblicazioni $servizio,
        private readonly CorrezionePubblicazione $correzione,
        private readonly RegistroModifiche $registro,
        private readonly ImpostazioniPubblicazioni $impostazioni,
        private readonly DecisionePubblicazione $decisione,
    ) {
    }

    public function __invoke(Richiesta $r): Risposta
    {
        ($this->sincronizza)($r);
        $uid = (int) $this->sessione->leggi('utente_id');
        if ($uid <= 0) {
            return Risposta::vai('saml_login.php?redirect=' . urlencode(self::url((int) $r->query('id', 0))), 302);
        }
        $utente = $this->utenti->perId($uid);
        if ($utente === null || !$this->approvazione->puoLeggere($utente)) {
            return $this->negata('Questa pagina è riservata a chi approva le richieste di pubblicazione e a chi le riceve per conoscenza.');
        }
        $id = (int) $r->query('id', 0);
        if ($r->eUnPost()) {
            return $this->decidi($r, $utente);
        }

        return $id > 0 ? $this->richiesta($id, $utente, $r->query('respingi') !== null) : $this->elenco($utente);
    }

    public static function url(int $id = 0): string
    {
        return 'approva_pubblicazioni.php' . ($id > 0 ? '?id=' . $id : '');
    }

    // ───────────────────────────── Elenco ─────────────────────────────

    /** @param array<string, mixed> $utente */
    private function elenco(array $utente): Risposta
    {
        return $this->pagina('elenco', $this->elencoDati($utente));
    }

    /**
     * Quello che mostra l'elenco: da approvare (o, per chi è solo informato, da leggere) e decise di recente. Lo usa anche l'app (PaginaAppPubblicazioni).
     *
     * @param array<string, mixed> $utente
     * @return array{approva: bool, da: list<array<string, mixed>>, conoscenza: list<array<string, mixed>>, decise: list<array<string, mixed>>}
     */
    public function elencoDati(array $utente): array
    {
        $voce = fn (array $p): array => [
                'id' => (int) $p['id'], 'titolo' => (string) $p['titolo'], 'richiedente' => (string) $p['richiedente'], 'dataEvento' => RiepilogoRichiesta::data((string) $p['data_evento']),
                'inviata' => self::quando((string) $p['inviata_il']), 'href' => self::url((int) $p['id']),
                'locandina' => $this->miniatura((int) $p['id']),
                'passaggio' => Costanti::STATI[(string) $p['stato']] ?? (string) $p['stato'],
                'azione' => (string) $p['stato'] === 'da_rivedere' ? 'Apri e controlla' : 'Apri e approva',
            ];
        $decise = [];
        foreach ($this->approvazione->decise($utente, self::DECISE_RECENTI) as $x) {
            $decise[] = [
                'id' => (int) $x['id'], 'titolo' => $x['titolo'], 'richiedente' => $x['richiedente'], 'approvata' => $x['approvata'], 'chi' => $x['chi'], 'quando' => self::quando($x['quando']),
                'motivo' => $x['motivo'], 'href' => self::url($x['id']),
            ];
        }

        return [
            'approva' => $this->approvazione->puoApprovare($utente),
            'da' => array_map($voce, $this->approvazione->daFare($utente)),
            'conoscenza' => array_map(static fn (array $p): array => ['azione' => 'Leggi'] + $voce($p), $this->approvazione->perConoscenza($utente)),
            'decise' => $decise,
        ];
    }

    /** L'indirizzo della locandina se è un'immagine (la miniatura nell'elenco), vuoto se è un PDF o non c'è: allegato_pubblicazione.php ricontrolla il permesso. */
    private function miniatura(int $id): string
    {
        foreach ($this->repo->allegati($id) as $a) {
            if (($a['tipo'] ?? '') === 'locandina' && preg_match('/\.(jpe?g|png)$/i', (string) ($a['nome_originale'] ?? '')) === 1) {
                return 'allegato_pubblicazione.php?p=' . $id . '&a=' . (int) $a['id'];
            }
        }

        return '';
    }

    // ───────────────────────────── Richiesta aperta ─────────────────────────────

    /**
     * @param array<string, mixed> $utente
     * @param array{post: array<string, mixed>, errori: array<string, string>, messaggio: string, conflitto: bool}|null $rimando quello che la persona aveva scritto e perché non si è salvato:
     *   la pagina si ridisegna con i suoi valori (senza perderli) e gli errori accanto ai campi
     */
    private function richiesta(int $id, array $utente, bool $apriRespingi, ?array $rimando = null): Risposta
    {
        $uid = (int) $utente['id'];
        $p = $this->repo->perId($id);
        if ($p === null) {
            return $this->pagina('mancante', [], 404);
        }
        // chi è informato all'invio apre solo le richieste con una delle sue voci: il permesso è del servizio, qui si chiede soltanto
        if (!$this->servizio->puoVedere($utente, $p)) {
            return $this->negata('Questa richiesta non è tra quelle che puoi vedere: è rivolta a persone per cui non sei tra gli informati.');
        }
        $situazione = $this->situazione($utente, $p);
        $puoCorreggere = $situazione['puoCorreggere'];

        $campi = [];
        $chiaviModulo = [];
        if ($puoCorreggere) {
            $post = $rimando['post'] ?? null;
            $cambi = $post !== null ? $this->correzione->esamina($p, $post)['cambi'] : [];
            $campi = $this->campiDelModulo($p, $post, $rimando['errori'] ?? [], $cambi);
            $chiaviModulo = array_column($this->correzione->campi(), 'chiave');
        }
        // il riepilogo a sola lettura: tutto quello che il modulo non mostra (i file, i campi nascosti); per chi non corregge, tutto
        $righe = [];
        foreach (VistaRichiesta::righeConChiave($p, $this->repo->allegati($id), '', $this->config) as [$chiave, $etichetta, $valore]) {
            if (in_array($chiave, $chiaviModulo, true)) {
                continue;
            }
            $righe[] = ['etichetta' => $etichetta, 'valore' => $valore];   // il valore è HTML già escapato da VistaRichiesta: la vista lo stampa grezzo
        }

        $titolo = (string) $p['titolo'];

        return $this->pagina('richiesta', [
            'id' => $id, 'titolo' => $titolo, 'richiedente' => (string) $p['richiedente'], 'inviata' => self::quando((string) $p['inviata_il']),
            'campoCsrf' => $this->csrf->campo(), 'righe' => $righe, 'hrefElenco' => self::url(),
            'passiHtml' => $this->passi($p),
            'maxMotivo' => Costanti::MAX_MOTIVO,
            'apriRespingi' => $apriRespingi ? 1 : 0,
            // la correzione dei testi (solo chi controlla)
            'campi' => $campi,
            'versione' => $puoCorreggere ? $this->correzione->versione($p) : '',
            'erroreModulo' => $rimando['messaggio'] ?? '',
            'conflitto' => ($rimando['conflitto'] ?? false) ? 1 : 0,
            'configJs' => $puoCorreggere ? $this->configurazioneJs() : [],
            'tinymceJs' => $puoCorreggere ? self::vendor('tinymce/8.10.2/tinymce.min.js') : '',
            // chi ha già corretto i testi: lo vede chiunque apra la richiesta
            'rivisti' => $this->testiRivisti($id),
        ] + $situazione);
    }

    /**
     * Dove sta la richiesta per la persona che la guarda: cosa può fare, i testi delle conferme e chi ha già deciso. La usa anche l'app.
     *
     * @param array<string, mixed> $utente
     * @param array<string, mixed> $p la riga di pubblicazioni
     * @param bool $conModulo se chi controlla ha davanti il modulo per correggere (la pagina) o no (l'app)
     * @return array<string, mixed>
     */
    public function situazione(array $utente, array $p, bool $conModulo = true): array
    {
        $uid = (int) $utente['id'];
        $stato = (string) $p['stato'];
        $attesa = in_array($stato, Costanti::STATI_DI_ATTESA, true);
        $puoDecidere = $attesa && $this->approvazione->puoDecidere($utente, $p);
        $puoCorreggere = $puoDecidere && $this->correzione->puoCorreggere($utente, $p);
        $decisione = $attesa ? null : $this->approvazione->decisione((int) $p['id']);
        $prossimo = $attesa ? $this->approvazione->prossimoStato($stato) : '';
        $dopo = match ($prossimo) {
            'da_decidere' => 'Dopo il controllo la richiesta passa al Direttore.',
            'ricevuta' => 'Approvandola entra nel file Excel, arriva all\'ufficio comunicazione e chi l\'ha inviata lo sa.',
            default => '',
        };
        $titolo = (string) $p['titolo'];
        $modulo = $puoCorreggere && $conModulo;

        return [
            // i pulsanti solo a chi può decidere il passaggio in cui sta la richiesta; fase = quello che la persona ha visto, lo rimanda il modulo
            'attesa' => $attesa, 'puoDecidere' => $puoDecidere, 'puoCorreggere' => $puoCorreggere, 'fase' => $stato,
            'perConoscenza' => !$this->approvazione->puoApprovare($utente),   // legge e basta: non gli tocca mai
            'confermaApprova' => match ($stato) {
                'da_rivedere' => 'Approvare il controllo della richiesta «' . $titolo . '»? ' . ($modulo ? 'Le correzioni che hai scritto si salvano e la richiesta passa al Direttore.' : $dopo),
                default => 'Approvare la richiesta «' . $titolo . '»? ' . $dopo,
            },
            'etichettaApprova' => $stato === 'da_decidere' ? 'Approva e manda all\'ufficio' : ($modulo ? 'Salva e approva' : 'Approva'),
            'dopoApprova' => $dopo,
            'decisa' => $decisione !== null,
            'decisaApprovata' => $decisione !== null && $decisione['approvata'],
            'decisaDaMe' => $decisione !== null && (int) ($p['decisa_da'] ?? 0) === $uid,   // chi ha deciso legge «L'hai approvata tu»
            'decisaDa' => $decisione['chi'] ?? '',
            'decisaIl' => $decisione !== null ? self::quando($decisione['quando']) : '',
            'decisaMotivo' => $decisione['motivo'] ?? '',
            'statoTesto' => Costanti::STATI[$stato] ?? $stato,
        ];
    }

    /**
     * I passaggi in alto (chi e quando), come ui_passi: fatto con nome e data, quello in corso, quelli che verranno.
     *
     * @param array<string, mixed> $p
     */
    private function passi(array $p): string
    {
        if (!function_exists('ui_passi')) {
            require_once dirname(__DIR__, 3) . '/inc/ui.php';
        }
        return ui_passi($this->passiDati($p), -1, 'normale', 'I passaggi dell\'approvazione');
    }

    /**
     * Gli stessi passaggi, senza HTML (anche per l'app).
     *
     * @param array<string, mixed> $p
     * @return list<array{titolo: string, stato: string, nota: string}>
     */
    public function passiDati(array $p): array
    {
        $passi = [];
        foreach ($this->approvazione->storia($p) as $s) {
            [$stato, $nota] = match ($s['esito']) {
                'fatto' => ['fatto', $s['chi'] . ', ' . self::quando($s['quando'])],
                'attesa' => ['corrente', 'adesso: ' . (Costanti::PASSAGGI[$s['passo']][1] ?? '')],
                'da_fare' => ['da_fare', 'verrà dopo'],
                'non_fatto' => ['fermo', 'non approvata'],
                default => ['fermo', 'non c\'è stato'],   // «saltato»: nessuno con un account poteva farlo, quindi niente segno verde
            };
            $passi[] = ['titolo' => $s['titolo'], 'stato' => $stato, 'nota' => $nota];
        }

        return $passi;
    }

    /**
     * Cosa hanno cambiato chi ha controllato: «Testi rivisti da X: titolo, contenuto», e per ogni campo com'era prima (già sicuro da stampare).
     *
     * @return array{chi: string, campi: string, dettagli: list<array{etichetta: string, prima: string}>}|array{}
     */
    public function testiRivisti(int $id): array
    {
        $riassunto = RegistroModifiche::riassuntoCorrezioni($this->registro->correzioni($id));
        if ($riassunto['campi'] === []) {
            return [];
        }
        $tipi = array_column($this->config->campiExtra(), 'tipo', 'chiave');
        $dettagli = [];
        $nomi = [];
        foreach ($riassunto['campi'] as $c) {
            $nome = RegistroModifiche::nomeCampo($c['chiave'], $this->config);
            $nomi[] = mb_strtolower($nome);
            $dettagli[] = ['etichetta' => $nome, 'prima' => self::valoreSicuro($c['chiave'], $tipi[$c['chiave']] ?? '', $c['da'])];
        }

        return ['chi' => self::elencoNomi($riassunto['chi']), 'campi' => implode(', ', $nomi), 'dettagli' => $dettagli];
    }

    /** «A», «A e B», «A, B e C». @param list<string> $nomi */
    private static function elencoNomi(array $nomi): string
    {
        if (count($nomi) <= 1) {
            return $nomi[0] ?? '';
        }
        $ultimo = array_pop($nomi);

        return implode(', ', $nomi) . ' e ' . $ultimo;
    }

    /**
     * Un valore salvato, pronto da stampare senza altro escape e senza mai HTML non pulito: il contenuto passa dalla pulizia del modulo, tutto il resto è testo con gli a capo.
     *
     * @param string $tipoExtra il tipo se il campo è uno di quelli nuovi dell'amministratore, altrimenti ''
     */
    private static function valoreSicuro(string $chiave, string $tipoExtra, string $valore): string
    {
        $valore = trim($valore);
        if ($valore === '') {
            return '<span class="text-secondary">(vuoto)</span>';
        }
        if ($chiave === 'contenuto') {
            return Testi::pulisciHtmlSemplice($valore);
        }
        if ($chiave === 'modalita') {
            $valore = Costanti::MODALITA[$valore] ?? $valore;
        } elseif (in_array($chiave, ['data_evento', 'data_inizio_pubblicazione'], true) || $tipoExtra === 'date') {
            $valore = RiepilogoRichiesta::data($valore);
        }

        return nl2br(htmlspecialchars($valore, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), false);
    }

    // ───────────────────────────── Il modulo di correzione ─────────────────────────────

    /** Quello che il modulo di correzione passa al JavaScript (stesse misure del modulo di chi invia): TinyMCE, contatori. @return array<string, string|int> */
    private function configurazioneJs(): array
    {
        $l = $this->impostazioni->limiti();

        return [
            'tinymceBase' => self::vendor('tinymce/8.10.2'), 'tinymceIt' => self::vendor('tinymce/8.10.2/langs/it.js'),
            'maxContenuto' => (int) $l['max_contenuto'], 'maxSottotitolo' => (int) $l['max_sottotitolo'], 'maxSocialTesto' => (int) $l['max_social_testo'], 'maxTitolo' => Costanti::MAX_TITOLO,
        ];
    }

    private static function vendor(string $percorso): string
    {
        return function_exists('url_vendor') ? url_vendor($percorso) : 'assets/vendor/' . $percorso;
    }

    /**
     * I campi del modulo di correzione, già pronti per la vista: com'è salvato (o quello che la persona aveva scritto, se il salvataggio non è riuscito), gli errori accanto al campo
     * e, per i campi che la persona ha cambiato, com'è salvato adesso.
     *
     * @param array<string, mixed> $p la riga com'è adesso
     * @param array<string, mixed>|null $post quello che la persona aveva scritto; null = si apre il modulo la prima volta
     * @param array<string, string> $errori
     * @param array<string, array{da: string, a: string}> $cambi
     * @return list<array<string, mixed>>
     */
    private function campiDelModulo(array $p, ?array $post, array $errori, array $cambi): array
    {
        $salvati = $this->correzione->valoriSalvati($p);
        $pagine = $this->impostazioni->pagine();
        $l = $this->impostazioni->limiti();
        $testo = static fn (string $n): string => is_scalar($post[$n] ?? '') ? (string) ($post[$n] ?? '') : '';
        $valore = static fn (string $n): string => $post !== null ? $testo($n) : (string) ($salvati[$n] ?? '');
        $out = [];
        foreach ($this->correzione->campi() as $c) {
            $k = (string) $c['chiave'];
            $extra = !empty($c['extra']);
            $tipo = $extra ? (string) $c['tipo'] : '';
            $campo = [
                'chiave' => $k, 'id' => 'cr-' . $k, 'etichetta' => (string) $c['etichetta'], 'aiuto' => (string) $c['aiuto'], 'obbligatorio' => $c['obbligatorio'] ? 1 : 0,
                'tipo' => 'campo', 'haAltra' => 0, 'valore' => $valore($k), 'righe' => 3, 'max' => 0, 'maxlength' => 0, 'opzioni' => [], 'altra' => '', 'errore' => (string) ($errori[$k] ?? ''),
                'cambiato' => isset($cambi[$k]) ? 1 : 0, 'prima' => isset($cambi[$k]) ? self::valoreSicuro($k, $tipo, $cambi[$k]['da']) : '',
            ];
            if ($extra) {
                $campo += ['tipoHtml' => 'text'];
                switch ($tipo) {
                    case 'textarea':
                        $campo['tipo'] = 'area';
                        break;
                    case 'date':
                    case 'number':
                    case 'url':
                        $campo['tipo'] = 'campo';
                        $campo['tipoHtml'] = $tipo;
                        break;
                    case 'checkbox':
                        $campo['tipo'] = 'spunta';
                        $campo['spuntato'] = $valore($k) !== '' ? 1 : 0;
                        break;
                    case 'radio':
                    case 'multicheck':
                        $campo['tipo'] = $tipo === 'radio' ? 'scelta' : 'multi';
                        $scelti = $tipo === 'radio'
                            ? [$valore($k)]
                            : ($post !== null ? array_values(array_filter((array) ($post[$k] ?? []), 'is_string')) : array_map('trim', explode(',', $valore($k))));
                        foreach (array_values((array) $c['opzioni']) as $i => $o) {
                            $campo['opzioni'][] = ['nome' => $k . ($tipo === 'radio' ? '' : '[]'), 'id' => $k . '_' . ($i + 1), 'valore' => (string) $o, 'etichetta' => (string) $o, 'spuntato' => in_array((string) $o, $scelti, true) ? 1 : 0];
                        }
                        // una scelta di chi ha inviato che oggi non è più nell'elenco si mostra lo stesso, già spuntata: salvando senza toccarla resta com'è
                        $oggi = array_map('strval', array_values((array) $c['opzioni']));
                        $vecchie = array_values(array_diff(array_filter(array_map('trim', explode(',', (string) ($salvati[$k] ?? ''))), static fn (string $s): bool => $s !== ''), $oggi));
                        foreach ($vecchie as $j => $o) {
                            $campo['opzioni'][] = ['nome' => $k . ($tipo === 'radio' ? '' : '[]'), 'id' => $k . '_v' . ($j + 1), 'valore' => $o, 'etichetta' => $o . ' (scelta di chi ha inviato, non più nell\'elenco)', 'spuntato' => in_array($o, $scelti, true) ? 1 : 0];
                        }
                        break;
                    default:
                        $campo['tipo'] = 'campo';
                }
                $out[] = $campo + ['tipoHtml' => 'text', 'spuntato' => 0];
                continue;
            }
            $campo += ['tipoHtml' => 'text', 'spuntato' => 0];
            switch ($k) {
                case 'data_evento':
                case 'data_inizio_pubblicazione':
                    $campo['tipo'] = 'campo';
                    $campo['tipoHtml'] = 'date';
                    break;
                case 'modalita':
                    $campo['tipo'] = 'scelta';
                    foreach (Costanti::MODALITA as $chiave => $nome) {
                        $campo['opzioni'][] = ['nome' => 'modalita', 'id' => 'cr-modalita-' . $chiave, 'valore' => $chiave, 'etichetta' => $nome, 'spuntato' => $valore('modalita') === $chiave ? 1 : 0];
                    }
                    break;
                case 'url_docente':
                    if ($pagine === []) {
                        $campo['tipo'] = 'campo';
                        $campo['tipoHtml'] = 'url';
                        break;
                    }
                    $campo['tipo'] = 'multi';
                    $campo['haAltra'] = 1;
                    $indirizzi = $post !== null ? array_values(array_filter((array) ($post['pagine_scelte'] ?? []), 'is_string')) : (preg_split('/\s+/u', $valore('url_docente'), -1, PREG_SPLIT_NO_EMPTY) ?: []);
                    $elenco = array_column($pagine, 'indirizzo');
                    foreach ($pagine as $i => $pg) {
                        $campo['opzioni'][] = ['nome' => 'pagine_scelte[]', 'id' => 'cr-pagina-' . $i, 'valore' => $pg['indirizzo'], 'etichetta' => $pg['nome'], 'spuntato' => in_array($pg['indirizzo'], $indirizzi, true) ? 1 : 0];
                    }
                    // le pagine che non sono nell'elenco (scritte a mano da chi ha inviato) stanno in «Altra pagina», una dopo l'altra
                    $campo['altra'] = $post !== null ? $testo('altra_pagina') : implode(' ', array_values(array_diff($indirizzi, $elenco)));
                    break;
                case 'altri_link_docente':
                    $campo['tipo'] = 'area';
                    break;
                case 'note':
                    $campo['tipo'] = 'area';
                    break;
                case 'titolo':
                    $campo['maxlength'] = Costanti::MAX_TITOLO;
                    break;
                case 'sottotitolo':
                    $campo['tipo'] = 'area';
                    $campo['righe'] = 2;
                    $campo['max'] = (int) $l['max_sottotitolo'];
                    break;
                case 'contenuto':
                    $campo['tipo'] = 'editor';
                    $campo['righe'] = 10;
                    $campo['max'] = (int) $l['max_contenuto'];
                    $campo['valore'] = $post !== null ? $testo('contenuto') : Testi::pulisciHtmlSemplice($valore('contenuto'));
                    break;
                case 'social_testo':
                    $campo['tipo'] = 'area';
                    $campo['righe'] = 4;
                    $campo['max'] = (int) $l['max_social_testo'];
                    break;
                case 'destinatari':
                    $campo['tipo'] = 'multi';
                    foreach (Costanti::DESTINATARI as $chiave => $d) {
                        $spuntato = $post !== null ? !empty($post[$chiave]) : ($salvati[$chiave] ?? '') === '1';
                        $campo['opzioni'][] = ['nome' => $chiave, 'id' => 'cr-' . $chiave, 'valore' => '1', 'etichetta' => $d[0], 'spuntato' => $spuntato ? 1 : 0];
                    }
                    break;
                default:
                    break;
            }
            $out[] = $campo;
        }

        return $out;
    }

    // ───────────────────────────── Decisione ─────────────────────────────

    /** @param array<string, mixed> $utente */
    private function decidi(Richiesta $r, array $utente): Risposta
    {
        $id = (int) $r->post('id', $r->query('id', 0));
        if ($id <= 0) {
            return Risposta::vai(self::url());
        }
        if ($r->post('correggi') !== null) {
            return $this->correggi($r, $utente, $id);
        }
        $respingi = $r->post('respingi') !== null;
        $fase = (string) $r->post('fase', ''); // il passaggio che la persona aveva davanti: il servizio non decide quello dopo per sbaglio
        $esito = $this->decisione->esegui($id, $utente, $respingi, (string) $r->post('motivo', ''), $fase);
        // un motivo mancante, o una richiesta già decisa da un altro, non sono errori tecnici (ambra): si legge il messaggio e si prosegue; solo un salvataggio fallito è rosso
        $tono = $esito->riuscito ? 'success' : (str_contains($esito->messaggio, 'Non è stato possibile') ? 'danger' : 'warning');
        $this->flash->imposta($esito->messaggio, $tono);

        // sia dopo una decisione sia dopo un errore («già approvata da X») si torna alla richiesta: mostra chi ha deciso e quando.
        // Un motivo mancante riapre il campo del motivo (?respingi=1) invece di chiuderlo.
        return Risposta::vai(self::url($id) . (!$esito->riuscito && $respingi && $tono === 'warning' && str_contains($esito->messaggio, 'motivo') ? '&respingi=1' : ''));
    }

    /**
     * «Salva le correzioni» e «Salva e approva»: il servizio salva (e approva) in una transazione sola, le email partono dopo. Se un campo non passa i controlli, o un'altra persona ha corretto
     * nel frattempo, non si va a un'altra pagina: la richiesta si ridisegna con quello che la persona aveva scritto.
     *
     * @param array<string, mixed> $utente
     */
    private function correggi(Richiesta $r, array $utente, int $id): Risposta
    {
        $approva = (string) $r->post('correggi') === 'approva';
        $post = $r->datiModulo();
        $esito = $this->correzione->salva($id, $utente, $post, $approva);
        if ($esito['riuscito']) {
            $this->flash->imposta($esito['messaggio'], $esito['cambiati'] > 0 || $approva ? 'success' : 'warning');
            if ($approva) {
                $this->notifiche->richiestaDecisa($id, $utente, CorrezionePubblicazione::FASE);
            }

            return Risposta::vai(self::url($id));
        }
        if ($esito['errori'] !== [] || $esito['conflitto']) {
            return $this->richiesta($id, $utente, false, ['post' => $post, 'errori' => $esito['errori'], 'messaggio' => $esito['messaggio'], 'conflitto' => $esito['conflitto']]);
        }
        $this->flash->imposta($esito['messaggio'], str_contains($esito['messaggio'], 'Non è stato possibile') ? 'danger' : 'warning');

        return Risposta::vai(self::url($id));
    }

    // ───────────────────────────── Disegno ─────────────────────────────

    private function negata(string $messaggio): Risposta
    {
        return Risposta::negata($messaggio, static fn (string $m): string => Vista::pagina(
            'Accesso negato',
            '<div class="container my-4 ui-maxw-760"><div class="alert alert-danger fw-bold shadow-sm"><i class="fa fa-ban me-2" aria-hidden="true"></i>' . htmlspecialchars($m, ENT_QUOTES, 'UTF-8') . '</div></div>',
        ));
    }

    /** @param array<string, mixed> $dati */
    private function pagina(string $quale, array $dati, int $codice = 200): Risposta
    {
        // La testata del sito non mostra da sola né il messaggio dopo il salvataggio né il tema scuro: li prepara la pagina (inc/ui.php si carica qui, come fa PaginaScuoleFsl
        // con ui_passi: il disegno si compone PRIMA della testata, che è dove di solito arriva).
        if (!function_exists('ui_tema_script')) {
            require_once dirname(__DIR__, 3) . '/inc/ui.php';
        }
        $dati += ['avvisoHtml' => $this->flash->html(), 'temaHtml' => ui_tema_script()];

        return Risposta::html(Vista::pagina('Richieste di pubblicazione da approvare', Vista::rendi('pubblico/approva_pubblicazioni', ['quale' => $quale] + $dati)), $codice);
    }

    /** «26/11/2026 alle 10:30». */
    private static function quando(string $data): string
    {
        $t = strtotime($data);

        return $t ? date('d/m/Y \a\l\l\e H:i', $t) : '';
    }
}
