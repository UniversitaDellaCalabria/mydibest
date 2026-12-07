<?php

declare(strict_types=1);

namespace App\Portale\Pagine;

use App\Auth\Csrf;
use App\Auth\Flash;
use App\Auth\Sessione;
use App\Auth\UtenteRepository;
use App\Core\IndirizzoClient;
use App\Didattica\HtmlCampi;
use App\Http\Pagina;
use App\Http\Richiesta;
use App\Http\Risposta;
use App\Http\Vista;
use App\Infrastructure\Audit\AuditLog;
use App\Portale\Instradamento\SincronizzaAccesso;
use App\Risorse\Prenotazioni;
use App\Risorse\ServizioDiarioBordo;
use App\Risorse\ServizioMezzo;
use App\Risorse\ServizioSchedaPrenotazione;

/**
 * La SCHEDA DEL VIAGGIO (prenotazione_mezzo.php?c=CODICE): una sola pagina per ogni prenotazione di una risorsa con il diario di bordo acceso e per ogni mezzo «dal… al…».
 * Dall'alto: a che punto è (da ritirare, in corso, da riconsegnare, riconsegnato) con i pulsanti «Ho ritirato il mezzo» e «Ho riconsegnato il mezzo» (km del
 * contachilometri, già proposti dall'ultima tratta; solo per i mezzi con l'interruttore «Ritiro e riconsegna» acceso, v170; con il diario acceso e nessuna tratta
 * il modulo chiede anche la prima tratta e il pulsante diventa «Riconsegna e compila il diario», D2), poi LE TRATTE del diario (elenco con totali e modulo «Aggiungi una tratta», si cambia
 * o si toglie la propria), poi i campi personalizzati della testata e «Verifica» per chi gestisce la risorsa. diario_bordo.php (nelle email) porta qui con un 302.
 * Per chi decide sul mezzo (chi gestisce l'area, il referente abilitato) ci sono anche Approva, Rifiuta (con il motivo) e Annulla, le stesse della scheda delle altre
 * prenotazioni (ServizioSchedaPrenotazione, R9); prenotazione_risorsa.php?c= di un mezzo rimanda qui.
 * La vedono e ci operano chi ha prenotato, un altro conducente indicato (email verificata) e chi gestisce la risorsa; chiunque altro, o un codice che non c'è o non è
 * di un mezzo né di una risorsa con il diario, trova lo stesso 403 (non si scopre quali prenotazioni esistono). Non collegato = login SSO e ritorno qui.
 * Il token CSRF di ogni POST lo controlla il Nucleo; permessi e regole (ritiro da 1 ora prima dell'inizio, km, una sola riconsegna, controlli delle tratte, tratte
 * di altri, diario verificato) si ricontrollano a ogni richiesta nei servizi (ServizioMezzo, ServizioDiarioBordo), anche per un POST fatto a mano. Ogni azione resta nel
 * registro delle operazioni. Il disegno è in viste/pubblico/prenotazione_mezzo.php.
 */
final class PaginaMezzo implements Pagina
{
    public function __construct(
        private readonly ServizioMezzo $servizio,
        private readonly UtenteRepository $utenti,
        private readonly Sessione $sessione,
        private readonly Csrf $csrf,
        private readonly Flash $flash,
        private readonly SincronizzaAccesso $sincronizza,
        private readonly AuditLog $registro,
        private readonly IndirizzoClient $indirizzo,
        private readonly ServizioDiarioBordo $diario,
        private readonly HtmlCampi $htmlCampi,
        private readonly ServizioSchedaPrenotazione $scheda,
        private readonly PartiSchedaPrenotazione $parti,
    ) {
    }

    /** Quello che era scritto nel modulo di modifica o nel messaggio rifiutati, e i loro errori (R10): la scheda si riapre con le stesse parole. @var array<string, mixed> */
    private array $parteScritta = [];

    /** @var list<string> */
    private array $erroriParte = [];

    /** Quello che era scritto nel modulo di una decisione rifiutata (azione, motivo, tutta_serie): la scheda si riapre con le stesse parole. @var array<string, mixed> */
    private array $decisioneScritta = [];

    public static function url(string $codice): string
    {
        return 'prenotazione_mezzo.php?c=' . rawurlencode($codice);
    }

    public function __invoke(Richiesta $r): Risposta
    {
        ($this->sincronizza)($r);
        $codice = (string) $r->query('c', $r->post('c', ''));
        $uid = (int) $this->sessione->leggi('utente_id');
        $utente = $uid > 0 ? $this->utenti->perId($uid) : null;
        if ($utente === null) {
            return Risposta::vai('saml_login.php?redirect=' . urlencode(self::url($codice)), 302);
        }
        $p = $this->servizio->perCodice($codice);
        if ($p === null || !$this->servizio->puoOperare($utente, $p)) {
            return Risposta::negata('Questa prenotazione è riservata a chi l\'ha fatta, agli altri conducenti indicati e a chi gestisce il mezzo.', self::pagina('Accesso negato'));
        }
        if (!$r->eUnPost()) {
            return $this->mostra($p, $utente, '', '', 200, [], (int) $r->query('tratta', 0));
        }

        $azione = (string) $r->post('azione', '');
        $ip = (string) ($this->indirizzo->ip() ?? '');
        if (in_array($azione, PartiSchedaPrenotazione::AZIONI, true)) {
            // R10: chi gestisce modifica il viaggio (dal… al…, motivo, campi); chi ha prenotato e chi gestisce si scrivono
            [$this->erroriParte, $this->parteScritta] = $this->parti->esegui($r, $utente, $codice, $azione);
            if ($this->erroriParte !== []) {
                return $this->mostra($p, $utente, '', '', 422);
            }

            return Risposta::vai(self::url($codice) . ($azione === 'messaggio' ? '#messaggi' : ''));
        }
        if (isset(ServizioSchedaPrenotazione::AZIONI[$azione])) {
            // Approva, Rifiuta (motivo obbligatorio) e Annulla: la stessa regola della scheda delle prenotazioni a orario (R9), qui per i mezzi
            $this->decisioneScritta = ['azione' => $azione, 'motivo' => (string) $r->post('motivo', ''), 'tutta_serie' => (string) $r->post('tutta_serie', '')];
            [$errore, $fatte] = $this->scheda->esegui($utente, $codice, $azione, $this->decisioneScritta['motivo'], $this->decisioneScritta['tutta_serie'] === '1', $ip);
            if ($errore !== null) {
                return $this->mostra($p, $utente, $errore, '', 422);
            }
            $this->flash->imposta(PaginaPrenotazioneRisorsa::messaggio($azione, $fatte), 'success');

            return Risposta::vai(self::url($codice));
        }
        if ($azione === 'ritira') {
            $errore = $this->servizio->ritira($utente, $codice);
            if ($errore !== null) {
                return $this->mostra($p, $utente, $errore, '', 422);
            }
            $this->registro->registra((int) $utente['id'], 'Mezzo: ritiro segnato', ['Mezzo' => $p['risorsa_nome'], 'Codice' => $codice], $ip);
            $this->flash->imposta('Ritiro segnato: buon viaggio. Quando riporti il mezzo torna qui e scrivi i km del contachilometri.', 'success');

            return Risposta::vai(self::url($codice));
        }
        if ($azione === 'riconsegna') {
            // D2: con diario e ritiro accesi e nessuna tratta, la riconsegna porta anche la prima tratta del diario (tutte e due o niente)
            $km = (string) $r->post('km', '');
            $conTratta = $this->servizio->chiedeTratta($p);
            $dati = $r->datiModulo();
            [$errore, $avviso] = $this->servizio->riconsegna($utente, $codice, $km, $conTratta ? $dati : []);
            if ($errore !== null) {
                return $this->mostra($p, $utente, $errore, $km, 422, $dati, 0, 'riconsegna');
            }
            $this->registro->registra((int) $utente['id'], 'Mezzo: riconsegna segnata', ['Mezzo' => $p['risorsa_nome'], 'Codice' => $codice, 'Km' => $km] + ($conTratta ? ['Diario' => 'prima tratta scritta con la riconsegna'] : []), $ip);
            $this->flash->imposta(($conTratta ? 'Riconsegna segnata e diario di bordo compilato, grazie.' : 'Riconsegna segnata, grazie.') . ($avviso !== null ? ' ' . $avviso : ''), $avviso !== null ? 'warning' : 'success');

            return Risposta::vai(self::url($codice));
        }

        if (in_array($azione, ['tratta_aggiungi', 'tratta_modifica', 'tratta_togli', 'testata', 'verifica'], true)) {
            return $this->azioneDiario($r, $utente, $p, $azione, $ip);
        }

        return $this->mostra($p, $utente, 'Azione non riconosciuta.', '', 422);
    }

    /**
     * Le azioni sul diario: aggiungi, cambia o togli una tratta, salva i campi della testata, verifica. Chi non può riceve l'errore del servizio.
     *
     * @param array<string, mixed> $utente
     * @param array<string, mixed> $p prenotazione con risorsa_riga
     */
    private function azioneDiario(Richiesta $r, array $utente, array $p, string $azione, string $ip): Risposta
    {
        $codice = (string) $p['codice'];
        $dati = $r->datiModulo();
        $trattaId = (int) $r->post('tratta', 0);
        $avviso = null;
        $errore = null;
        if ($azione === 'tratta_aggiungi') {
            [$errore, $avviso] = $this->diario->aggiungiTratta($p, $utente, $dati);
            $fatto = 'Tratta aggiunta al diario.';
            $registro = 'Diario di bordo: tratta aggiunta';
        } elseif ($azione === 'tratta_modifica') {
            [$errore, $avviso] = $this->diario->modificaTratta($p, $utente, $trattaId, $dati);
            $fatto = 'Tratta corretta.';
            $registro = 'Diario di bordo: tratta corretta';
        } elseif ($azione === 'tratta_togli') {
            $errore = $this->diario->eliminaTratta($p, $utente, $trattaId);
            $fatto = 'Tratta tolta dal diario.';
            $registro = 'Diario di bordo: tratta tolta';
        } elseif ($azione === 'testata') {
            $errore = $this->diario->salva($p, $utente, $dati);
            $fatto = 'Diario di bordo salvato. Grazie!';
            $registro = 'Diario di bordo: campi salvati';
        } else {
            $errore = $this->diario->verifica($p, $utente);
            $fatto = 'Diario verificato.';
            $registro = 'Diario di bordo: verificato';
        }
        if ($errore !== null) {
            // niente si salva: la scheda si riapre con quello che era scritto (non si perde il lavoro)
            return $this->mostra($p, $utente, $errore, '', 422, $dati, $azione === 'tratta_modifica' ? $trattaId : 0, $azione);
        }
        $this->registro->registra((int) $utente['id'], $registro, ['Mezzo' => $p['risorsa_nome'], 'Codice' => $codice, 'Tratta' => $trattaId > 0 ? $trattaId : ''], $ip);
        $this->flash->imposta($fatto . ($avviso !== null ? ' ' . $avviso : ''), $avviso !== null ? 'warning' : 'success');

        return Risposta::vai(self::url($codice) . '#' . ($azione === 'testata' || $azione === 'verifica' ? 'diario-altro' : 'tratte'));
    }

    /**
     * @param array<string, mixed> $p prenotazione con risorsa_riga
     * @param array<string, mixed> $utente
     * @param array<string, mixed> $scritto quello che era scritto nel modulo (dopo un errore)
     * @param int $modificaId la tratta che si sta correggendo (0 = si aggiunge); $azioneErrore l'azione che non è riuscita (per riaprire il modulo giusto)
     */
    private function mostra(array $p, array $utente, string $errore, string $valKm, int $codice = 200, array $scritto = [], int $modificaId = 0, string $azioneErrore = ''): Risposta
    {
        $this->caricaIncludi();
        $punto = $this->servizio->punto($p);
        $quando = static fn (?string $d): string => $d !== null && $d !== '' && strtotime($d) !== false ? date('d/m/Y H:i', (int) strtotime($d)) : '';
        $riga = (array) $p['risorsa_riga'];
        // ritiro e riconsegna (a che punto è, pulsanti, km) solo con l'interruttore del mezzo acceso (v170): spento, la scheda è diario e messaggi
        $ritiro = $this->servizio->haRitiro($p);
        $diarioAttivo = (int) ($riga['diario_attivo'] ?? 0) === 1;
        $ultimi = $this->servizio->ultimiKm($p);
        $titoliPunto = [
            'in_approvazione' => ['In attesa di approvazione', 'bg-warning text-dark'],
            'annullata' => ['Non attiva (annullata o rifiutata)', 'bg-secondary'],
            'da_ritirare' => ['Da ritirare', 'bg-primary'],
            'in_corso' => ['In corso: il mezzo è con te', 'bg-success'],
            'da_riconsegnare' => ['Da riconsegnare', 'bg-danger'],
            'riconsegnata' => ['Riconsegnato', 'bg-secondary'],
        ];
        $slug = (string) ($p['area_slug'] ?? '');
        // I km proposti alla riconsegna: quelli dell'ultima tratta del viaggio
        $kmProposti = $this->servizio->kmProposti($p);
        // D2: senza tratte (e con diario e ritiro accesi) la riconsegna chiede anche la tratta; i km iniziali proposti sono gli ultimi noti del mezzo
        $chiedeTratta = $ritiro && $this->servizio->chiedeTratta($p);
        // D3 punto 0: «Chi guidava» proposto con chi HA PRENOTATO (non con chi apre la scheda: se riconsegna il referente, la tratta non porta il suo nome)
        $rt = ['conducente' => $this->servizio->conducentePrenotazione($p), 'partenza_luogo' => '', 'arrivo_luogo' => '', 'km_iniziali' => $ultimi !== null ? (string) $ultimi : '', 'litri' => '', 'note' => ''];
        if ($azioneErrore === 'riconsegna') {
            foreach (array_keys($rt) as $k) {
                $rt[$k] = (string) ($scritto['t_' . $k] ?? '');
            }
        }
        $dati = $this->datiDiario($p, $utente, $riga, $diarioAttivo, $scritto, $modificaId, $azioneErrore, $errore);

        return Risposta::html(Vista::pagina('Prenotazione ' . $p['codice'], Vista::rendi('pubblico/prenotazione_mezzo', [
            'codice' => (string) $p['codice'],
            'risorsa' => (string) $p['risorsa_nome'],
            'luogo' => (string) ($p['luogo'] ?? ''),
            'area' => (string) ($p['area_titolo'] ?? ''),
            'chi' => trim($p['nome'] . ' ' . $p['cognome']),
            'quando' => Prenotazioni::quando($p),
            'motivo' => (string) ($p['motivo'] ?? ''),
            'ritiro' => $ritiro ? 1 : 0,
            'punto' => $titoliPunto[$punto][0],
            'classePunto' => $titoliPunto[$punto][1],
            'ritirata' => $quando($p['ritirata_il'] ?? null),
            'riconsegnata' => $quando($p['riconsegnata_il'] ?? null),
            'fineOriginale' => $quando($p['fine_originale'] ?? null),
            'km' => ($p['km_riconsegna'] ?? null) !== null ? number_format((int) $p['km_riconsegna'], 0, ',', '.') : '',
            'ultimiKm' => $ultimi !== null ? number_format($ultimi, 0, ',', '.') : '',
            'kmProposti' => $kmProposti !== null ? number_format($kmProposti, 0, ',', '.') : '',
            'puoRitirare' => $ritiro && $this->servizio->puoRitirare($p) ? 1 : 0,
            'puoRiconsegnare' => $ritiro && $this->servizio->puoRiconsegnare($p) ? 1 : 0,
            'aspettaRitiro' => $ritiro && $punto === 'da_ritirare' && !$this->servizio->puoRitirare($p) ? 1 : 0,
            'errore' => in_array($azioneErrore, ['', 'riconsegna'], true) ? $errore : '',
            'chiedeTratta' => $chiedeTratta ? 1 : 0,
            'rt' => $rt,
            'nominativi' => $chiedeTratta && $this->servizio->puoRiconsegnare($p) ? $this->diario->nominativi() : [],
            'nota' => trim((string) ($p['nota_gestore'] ?? '')),
            // R13: «Cosa puoi fare» dopo i dati: per primo Modifica (il modulo, chiuso), poi Approva, Rifiuta, Annulla
            'decisioneHtml' => Vista::rendi('pubblico/_decisione_prenotazione', ['modificaHtml' => $this->parti->modificaHtml($utente, $p, 'prenotazione_mezzo.php', $this->parteScritta, $this->erroriParte),
                'pagina' => 'prenotazione_mezzo.php', 'codice' => (string) $p['codice'], 'azioni' => $this->scheda->moduli($utente, $p, $this->decisioneScritta), 'campoCsrf' => $this->csrf->campo()]),
            'cronologiaHtml' => $this->parti->cronologiaHtml($utente, $p, 'prenotazione_mezzo.php', $this->scheda->cronologia($p), $this->parteScritta, $this->erroriParte),
            'valKm' => $valKm !== '' ? $valKm : ($kmProposti !== null ? (string) $kmProposti : ''),
            'campoCsrf' => $this->csrf->campo(),
            'avvisoHtml' => $this->flash->html(),
            'temaHtml' => ui_tema_script(),
            'indietro' => $slug !== '' ? $slug . '.php?risorsa=' . (int) $p['risorsa_id'] : 'area_personale.php',
            'testoIndietro' => 'Il mezzo',
        ] + $dati)), $codice);
    }

    /**
     * I dati del diario di bordo per la scheda: le tratte con i loro permessi, i totali, il modulo (da correggere, o nuovo con i valori proposti), i campi della testata
     * e la verifica.
     *
     * @param array<string, mixed> $p
     * @param array<string, mixed> $utente
     * @param array<string, mixed> $riga la risorsa
     * @param array<string, mixed> $scritto
     * @return array<string, mixed>
     */
    private function datiDiario(array $p, array $utente, array $riga, bool $attivo, array $scritto, int $modificaId, string $azioneErrore, string $errore): array
    {
        if (!$attivo) {
            return ['diarioAttivo' => 0, 'tratte' => [], 'nTratte' => 0, 'totKm' => '', 'totLitri' => '', 'puoScrivere' => 0, 'puoCambiareDiario' => 0, 'puoVerificare' => 0, 'verificato' => 0, 'verificatoDa' => '', 'verificatoIl' => '',
                'campiTestataHtml' => '', 'haCampiTestata' => 0, 'modificaId' => 0, 'erroreTratta' => '', 'erroreTestata' => '', 'erroreVerifica' => '', 'f' => [], 'dalGiorno' => '', 'alGiorno' => '', 'compilatoDa' => ''];
        }
        $puoScrivere = $this->diario->puoCompilare($p, $utente);
        $gestisce = $this->diario->eResponsabile($p, $utente);
        $testata = $this->diario->diarioDi((int) $p['id']);
        $verificato = $testata !== null && !empty($testata['verificato_il']);
        $ora = static fn (?string $o): string => $o !== null && $o !== '' ? substr($o, 0, 5) : '';
        $num = static fn (mixed $n): string => $n !== null && $n !== '' ? number_format((int) $n, 0, ',', '.') : '';
        $tratte = [];
        $km = 0;
        $litri = 0.0;
        $daCorreggere = null;
        foreach ($this->diario->tratte((int) $p['id']) as $t) {
            $perc = $t['km_iniziali'] !== null && $t['km_finali'] !== null ? (int) $t['km_finali'] - (int) $t['km_iniziali'] : null;
            $km += $perc ?? 0;
            $litri += (float) ($t['litri'] ?? 0);
            $puoCambiare = $puoScrivere && $this->diario->puoCambiare($p, $utente, $t) === null;
            if ($puoCambiare && (int) $t['id'] === $modificaId) {
                $daCorreggere = $t;
            }
            $tratte[] = [
                'id' => (int) $t['id'], 'data' => date('d/m/Y', (int) strtotime((string) $t['data'])), 'conducente' => (string) $t['conducente'],
                'partenza' => trim($t['partenza_luogo'] . ' ' . $ora($t['partenza_ora'])), 'arrivo' => trim($t['arrivo_luogo'] . ' ' . $ora($t['arrivo_ora'])),
                'kmIniziali' => $num($t['km_iniziali']), 'kmFinali' => $num($t['km_finali']), 'percorsi' => $perc !== null ? $num($perc) : '',
                'litri' => $t['litri'] !== null ? number_format((float) $t['litri'], 1, ',', '.') : '', 'note' => (string) $t['note'], 'autore' => (string) $t['inserita_da'],
                'puoCambiare' => $puoCambiare ? 1 : 0, 'inCorrezione' => $puoCambiare && (int) $t['id'] === $modificaId ? 1 : 0,
            ];
        }
        // Il modulo: quello che era scritto se l'ultimo salvataggio non è riuscito, i dati della tratta che si corregge, o i valori proposti
        $f = ['data' => '', 'conducente' => '', 'partenza_luogo' => '', 'partenza_ora' => '', 'arrivo_luogo' => '', 'arrivo_ora' => '', 'km_iniziali' => '', 'km_finali' => '', 'litri' => '', 'note' => ''];
        $modifica = $daCorreggere !== null ? (int) $daCorreggere['id'] : 0;
        if (in_array($azioneErrore, ['tratta_aggiungi', 'tratta_modifica'], true)) {
            foreach (array_keys($f) as $k) {
                $f[$k] = (string) ($scritto['t_' . $k] ?? '');
            }
        } elseif ($daCorreggere !== null) {
            foreach (array_keys($f) as $k) {
                $v = $daCorreggere[$k] ?? '';
                $f[$k] = in_array($k, ['partenza_ora', 'arrivo_ora'], true) ? $ora($v) : (string) $v;
            }
            $f['litri'] = $daCorreggere['litri'] !== null ? str_replace('.', ',', rtrim(rtrim((string) $daCorreggere['litri'], '0'), '.')) : '';
        } else {
            $f = array_merge($f, $this->diario->proposta($p, $utente));
        }
        // I campi personalizzati della testata
        $campi = $this->diario->campiTestata($riga);
        $html = '';
        if ($campi !== []) {
            $valori = $azioneErrore === 'testata' ? [] : $this->diario->valoriTestata($riga, (int) $p['id']);
            $html = $this->htmlCampi->datalist($campi);
            foreach ($campi as $c) {
                $html .= $this->htmlCampi->campo($c, $azioneErrore === 'testata' ? $this->htmlCampi->valoriPostCampo($c, $scritto) : ($valori[$c['nome']] ?? ''), false, true);
            }
        }
        [$dal, $al] = ServizioDiarioBordo::giorniDelViaggio($p);

        return [
            'diarioAttivo' => 1, 'tratte' => $tratte, 'nTratte' => count($tratte), 'totKm' => $num($km), 'totLitri' => number_format($litri, 1, ',', '.'),
            'puoScrivere' => $puoScrivere ? 1 : 0, 'puoVerificare' => $gestisce ? 1 : 0, 'verificato' => $verificato ? 1 : 0,
            'verificatoDa' => (string) ($testata['verificato_da'] ?? ''), 'verificatoIl' => $verificato ? date('d/m/Y H:i', (int) strtotime((string) $testata['verificato_il'])) : '',
            // il diario di un viaggio verificato lo cambia solo chi gestisce il mezzo: agli altri il modulo non si mostra
            'puoCambiareDiario' => $puoScrivere && ($gestisce || !$verificato) ? 1 : 0,
            'compilatoDa' => (string) ($testata['compilato_da'] ?? ''),
            'campiTestataHtml' => $html, 'haCampiTestata' => $campi !== [] ? 1 : 0,
            'modificaId' => $modifica, 'f' => $f, 'dalGiorno' => $dal, 'alGiorno' => $al,
            'erroreTratta' => in_array($azioneErrore, ['tratta_aggiungi', 'tratta_modifica', 'tratta_togli'], true) ? $errore : '',
            'erroreTestata' => $azioneErrore === 'testata' ? $errore : '', 'erroreVerifica' => $azioneErrore === 'verifica' ? $errore : '',
        ];
    }

    /** Il disegno si compone PRIMA della testata: stesse funzioni di «Gestisci la risorsa». */
    private function caricaIncludi(): void
    {
        if (!function_exists('ui_tema_script')) {
            require_once dirname(__DIR__, 3) . '/inc/ui.php';
        }
        if (!function_exists('csp_nonce')) {
            require_once dirname(__DIR__, 3) . '/inc/csp.php';
        }
    }

    /** La pagina di un errore (403): un avviso dentro la testata del sito. */
    private static function pagina(string $titolo): \Closure
    {
        return static fn (string $messaggio): string => Vista::pagina(
            $titolo,
            '<div class="container my-4 ui-maxw-760"><div class="alert alert-danger fw-bold shadow-sm"><i class="fa fa-ban me-2" aria-hidden="true"></i>' . htmlspecialchars($messaggio, ENT_QUOTES, 'UTF-8') . '</div></div>',
        );
    }
}
