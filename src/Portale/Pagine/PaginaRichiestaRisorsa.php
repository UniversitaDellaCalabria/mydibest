<?php

declare(strict_types=1);

namespace App\Portale\Pagine;

use App\Auth\Csrf;
use App\Auth\Flash;
use App\Auth\LimiteRichieste;
use App\Auth\Sessione;
use App\Auth\UtenteRepository;
use App\Core\IndirizzoClient;
use App\Core\Orologio;
use App\Didattica\HtmlCampi;
use App\Http\Pagina;
use App\Http\Richiesta;
use App\Http\Risposta;
use App\Http\Vista;
use App\Infrastructure\Audit\AuditLog;
use App\Portale\Instradamento\SincronizzaAccesso;
use App\Pubblicazioni\LimitiCaricamento;
use App\Risorse\AllegatiRichieste;
use App\Risorse\RisorsaRepository;
use App\Risorse\ServizioCampiRisorsa;
use App\Risorse\ServizioRichieste;
use App\Risorse\ServizioServiziRisorsa;
use App\Risorse\StatiRichiesta;

/**
 * Le richieste ai laboratori a campioni (richiesta_risorsa.php): due pagine in una, perché il modulo e la scheda parlano della stessa richiesta.
 *
 *  - `?risorsa=N` — il MODULO per inviare una richiesta (titolo, numero di campioni, descrizione, i servizi e le analisi del laboratorio con la quantità e il tempo
 *    indicativo (R8: se la risorsa ne ha, se ne sceglie almeno uno), i campi personalizzati della risorsa, fino a 5 file).
 *    Serve una risorsa attiva con modalità «a richiesta», dell'area visibile (o gestita da chi guarda), aperta a chi guarda (accesso della risorsa): tutto
 *    il resto è un 404 («Questa risorsa non riceve richieste.») o, se la risorsa c'è ma non è aperta a chi guarda, un 403. Dopo l'invio si va alla scheda;
 *  - `?c=CODICE` — la SCHEDA: dati, risposte, allegati, cronologia (messaggi e cambi di stato), casella per scrivere, e i pulsanti delle sole azioni permesse
 *    a chi guarda in quello stato (StatiRichiesta); mostra anche i servizi scelti con il tempo indicativo, e a chi prende in carico propone la data di consegna
 *    (oggi più il massimo dei giorni lavorativi dei servizi scelti). La vedono solo chi l'ha inviata e chi gestisce la risorsa; chiunque altro, o un codice che non c'è, trova
 *    lo stesso 403 (non si scopre quali richieste esistono).
 * Non collegato = login SSO e ritorno qui. Il token CSRF di ogni POST lo controlla il Nucleo; permessi e regole degli stati si ricontrollano a ogni richiesta, nel
 * servizio (ServizioRichieste), anche per un POST fatto a mano. Ogni azione resta nel registro delle operazioni. Il disegno è in viste/pubblico/richiesta_risorsa_*.php.
 */
final class PaginaRichiestaRisorsa implements Pagina
{
    /** Invii del modulo: al massimo 10 ogni 10 minuti per persona. */
    private const LIMITE = 'richiesta_risorsa';
    private const MAX_INVII = 10;
    private const FINESTRA_INVII = 600;

    public function __construct(
        private readonly RisorsaRepository $risorse,
        private readonly ServizioRichieste $servizio,
        private readonly ServizioCampiRisorsa $campi,
        private readonly HtmlCampi $htmlCampi,
        private readonly UtenteRepository $utenti,
        private readonly Sessione $sessione,
        private readonly Csrf $csrf,
        private readonly Flash $flash,
        private readonly SincronizzaAccesso $sincronizza,
        private readonly AuditLog $registro,
        private readonly IndirizzoClient $indirizzo,
        private readonly LimiteRichieste $limite,
        private readonly Orologio $orologio,
    ) {
    }

    public static function url(string $codice): string
    {
        return 'richiesta_risorsa.php?c=' . rawurlencode($codice);
    }

    public static function urlModulo(int $risorsaId): string
    {
        return 'richiesta_risorsa.php?risorsa=' . $risorsaId;
    }

    public function __invoke(Richiesta $r): Risposta
    {
        ($this->sincronizza)($r);
        $codice = (string) $r->query('c', $r->post('c', ''));
        $risorsaId = (int) $r->query('risorsa', $r->post('risorsa', 0));
        $ritorno = $codice !== '' ? self::url($codice) : self::urlModulo($risorsaId);
        $uid = (int) $this->sessione->leggi('utente_id');
        if ($uid <= 0) {
            return Risposta::vai('saml_login.php?redirect=' . urlencode($ritorno), 302);
        }
        $utente = $this->utenti->perId($uid);
        if ($utente === null) {
            return Risposta::vai('saml_login.php?redirect=' . urlencode($ritorno), 302);
        }
        if ($codice !== '') {
            return $this->scheda($r, $utente, $codice);
        }

        return $this->modulo($r, $utente, $risorsaId);
    }

    // ───────────────────────────── Il modulo ─────────────────────────────

    /** @param array<string, mixed> $utente */
    private function modulo(Richiesta $r, array $utente, int $risorsaId): Risposta
    {
        $risorsa = $risorsaId > 0 ? $this->risorse->perId($risorsaId) : null;
        $area = $risorsa !== null ? $this->risorse->area((int) $risorsa['pagina_id']) : null;
        if ($risorsa === null || !(int) $risorsa['attiva'] || (string) ($risorsa['modalita'] ?? 'orario') !== 'richiesta' || !$this->servizio->areaAperta($risorsa, $area, $utente)) {
            return Risposta::nonTrovata('Questa risorsa non riceve richieste.', self::pagina('Richiesta non possibile'));
        }
        if (!$this->servizio->puoInviare($risorsa, $utente)) {
            return Risposta::negata('Questa risorsa non è aperta a te: se pensi di averne diritto scrivi a chi gestisce l\'area.', self::pagina('Accesso negato'));
        }
        if (!$r->eUnPost()) {
            return $this->mostraModulo($risorsa, $area, []);
        }

        $post = $r->datiModulo();
        $chiave = 'utente:' . (int) $utente['id'];
        if ($this->limite->bloccato($chiave, self::LIMITE, self::MAX_INVII, self::FINESTRA_INVII)) {
            return $this->mostraModulo($risorsa, $area, $post, ['Hai inviato troppe richieste in pochi minuti: riprova tra qualche minuto.'], 429);
        }
        $esito = $this->servizio->crea($risorsa, $utente, $post, AllegatiRichieste::elenco($r->file('allegati')));
        if ($esito['codice'] === null) {
            return $this->mostraModulo($risorsa, $area, $post, $esito['errori'], 422);
        }
        $this->limite->registra($chiave, self::LIMITE);
        $this->registro->registra((int) $utente['id'], 'Richiesta a una risorsa: inviata', ['Risorsa' => $risorsa['nome'], 'Codice' => $esito['codice']], (string) ($this->indirizzo->ip() ?? ''));
        $this->flash->imposta('Richiesta inviata. Il laboratorio la prenderà in carico e ti dirà quando pensa di consegnare: ti scriviamo per email a ogni passo.', 'success');

        return Risposta::vai(self::url($esito['codice']));
    }

    /**
     * @param array<string, string|null> $risorsa
     * @param array<string, mixed> $area
     * @param array<string, mixed> $post quello che era scritto (dopo un errore)
     * @param list<string> $errori
     */
    private function mostraModulo(array $risorsa, array $area, array $post, array $errori = [], int $codice = 200): Risposta
    {
        $this->caricaIncludi();
        $campi = $this->campi->campi($risorsa);
        $html = $this->htmlCampi->datalist($campi);
        foreach ($campi as $c) {
            $html .= $this->htmlCampi->campo($c, $post !== [] ? $this->htmlCampi->valoriPostCampo($c, $post) : '', false, true);
        }
        $limiti = LimitiCaricamento::dalServer(AllegatiRichieste::MAX_ALLA_CREAZIONE);
        // I servizi e le analisi del laboratorio (R8): casella e quantità per ognuno; il numero di campioni sta già nel modulo
        $serviziHtml = Vista::rendi('pubblico/_servizi_scelta', ['righe' => $this->servizio->serviziDelModulo($risorsa, $post), 'mostraCampioni' => 0, 'valCampioni' => '']);

        return Risposta::html(Vista::pagina('Invia una richiesta', Vista::rendi('pubblico/richiesta_risorsa_modulo', [
            'id' => (int) $risorsa['id'],
            'nome' => (string) $risorsa['nome'],
            'luogo' => (string) $risorsa['luogo'],
            'area' => (string) ($risorsa['area_titolo'] ?? ''),
            'descrizione' => (string) ($risorsa['descrizione'] ?? ''),
            'indietro' => (string) ($risorsa['area_slug'] ?? '') . '.php?risorsa=' . (int) $risorsa['id'],
            'errori' => $errori,
            'campoCsrf' => $this->csrf->campo(),
            'avvisoHtml' => $this->flash->html(),
            'temaHtml' => ui_tema_script(),
            'campiHtml' => $html,
            'serviziHtml' => $serviziHtml,
            'valTitolo' => (string) ($post['titolo'] ?? ''),
            'valCampioni' => (string) ($post['numero_campioni'] ?? ''),
            'valDescrizione' => (string) ($post['descrizione'] ?? ''),
            'accept' => AllegatiRichieste::accept(),
            'estensioni' => AllegatiRichieste::estensioni(),
            'maxFile' => $limiti->fileMaxInParole(),
            'maxAllegati' => AllegatiRichieste::MAX_ALLA_CREAZIONE,
        ])), $codice);
    }

    // ───────────────────────────── La scheda ─────────────────────────────

    /** @param array<string, mixed> $utente */
    private function scheda(Richiesta $r, array $utente, string $codice): Risposta
    {
        $q = $this->servizio->perCodice($codice);
        if ($q === null || !$this->servizio->puoVedere($utente, $q)) {
            return Risposta::negata('Questa richiesta è riservata a chi l\'ha inviata e a chi gestisce la risorsa.', self::pagina('Accesso negato'));
        }
        if (!$r->eUnPost()) {
            return $this->mostraScheda($utente, $q, [], '');
        }

        $azione = (string) $r->post('azione', '');
        $ip = (string) ($this->indirizzo->ip() ?? '');
        $id = (int) $q['id'];
        $dati = ['consegna' => (string) $r->post('consegna', ''), 'motivo' => (string) $r->post('motivo', ''), 'nota' => (string) $r->post('nota', '')];
        if ($azione === 'messaggio') {
            $errore = $this->servizio->messaggio($utente, $id, (string) $r->post('testo', ''), AllegatiRichieste::elenco($r->file('allegato')));
            if ($errore !== null) {
                return $this->mostraScheda($utente, $q, ['testo' => (string) $r->post('testo', '')], $errore, 422);
            }
            $this->registro->registra((int) $utente['id'], 'Richiesta a una risorsa: messaggio', ['Risorsa' => $q['risorsa_nome'], 'Codice' => $codice], $ip);
            $this->flash->imposta('Messaggio inviato.', 'success');

            return Risposta::vai(self::url($codice) . '#cronologia');
        }
        if ($azione === 'modifica') {
            // R10: chi gestisce la risorsa cambia servizi, quantità, campioni e consegna stimata in ogni stato non finito
            $post = $r->datiModulo();
            $errori = $this->servizio->modifica($utente, $id, $post);
            if ($errori !== []) {
                return $this->mostraScheda($utente, $q, ['azione' => 'modifica', 'post' => $post, 'errori' => $errori], '', 422);
            }
            $this->registro->registra((int) $utente['id'], 'Richiesta a una risorsa: modificata', ['Risorsa' => $q['risorsa_nome'], 'Codice' => $codice], $ip);
            $this->flash->imposta('Richiesta modificata: abbiamo avvisato chi l\'ha fatta.', 'success');

            return Risposta::vai(self::url($codice));
        }
        $errore = isset(StatiRichiesta::AZIONI[$azione]) ? $this->servizio->azione($utente, $id, $azione, $dati) : 'Azione non riconosciuta.';
        if ($errore !== null) {
            return $this->mostraScheda($utente, $q, $dati + ['azione' => $azione], $errore, 422);
        }
        $this->registro->registra((int) $utente['id'], 'Richiesta a una risorsa: ' . mb_strtolower(StatiRichiesta::testoPulsante($azione)), ['Risorsa' => $q['risorsa_nome'], 'Codice' => $codice], $ip);
        $this->flash->imposta('Fatto: ' . mb_strtolower(StatiRichiesta::testoPulsante($azione)) . '.', 'success');

        return Risposta::vai(self::url($codice));
    }

    /**
     * @param array<string, mixed> $utente
     * @param array<string, string|null> $q
     * @param array<string, mixed> $valori quello che era scritto (dopo un errore): testo, nota, consegna, motivo, azione; per `modifica` anche post (il modulo) ed errori
     */
    private function mostraScheda(array $utente, array $q, array $valori, string $errore, int $codice = 200): Risposta
    {
        $this->caricaIncludi();
        $id = (int) $q['id'];
        $stato = (string) $q['stato'];
        $ruoli = $this->servizio->ruoli($utente, $q);
        $referente = in_array(StatiRichiesta::REFERENTE, $ruoli, true);
        $data = static fn (?string $d): string => $d !== null && $d !== '' && strtotime($d) !== false ? date('d/m/Y', (int) strtotime($d)) : '';
        $quando = static fn (?string $d): string => $d !== null && strtotime($d) !== false ? date('d/m/Y H:i', (int) strtotime($d)) : '';

        $cronologia = [];
        $allegati = [];
        foreach ($this->servizio->cronologia($id) as $m) {
            $url = (string) $m['allegato_file'] !== '' ? 'richiesta_allegato.php?id=' . (int) $m['id'] : '';
            $cronologia[] = [
                'sistema' => $m['ruolo'] === 'sistema' ? 1 : 0,
                'ruolo' => $m['ruolo'] === StatiRichiesta::REFERENTE ? 'Laboratorio' : ($m['ruolo'] === StatiRichiesta::RICHIEDENTE ? 'Richiedente' : ''),
                'autore' => (string) $m['autore'],
                'quando' => $quando($m['creato_il']),
                'testo' => (string) $m['testo'],
                'stato' => (string) $m['stato_nuovo'] !== '' ? StatiRichiesta::etichetta((string) $m['stato_nuovo']) : '',
                'allegato' => (string) $m['allegato_nome'],
                'urlAllegato' => $url,
            ];
            if ($url !== '') {
                $allegati[] = ['nome' => (string) $m['allegato_nome'], 'url' => $url, 'quando' => $quando($m['creato_il']), 'autore' => (string) $m['autore']];
            }
        }

        // I servizi e le analisi scelti, con il tempo indicativo; a chi prende in carico si propone la consegna (oggi + il massimo dei giorni lavorativi)
        $scelte = $this->servizio->servizi($id);
        $giorni = ServizioServiziRisorsa::giorniMassimi($scelte);
        $proposta = $this->servizio->consegnaProposta($id);

        $azioni = [];
        foreach (StatiRichiesta::azioniPer($stato, $ruoli) as $a) {
            $azioni[] = [
                'azione' => $a, 'testo' => StatiRichiesta::testoPulsante($a), 'conData' => StatiRichiesta::chiedeLaData($a) ? 1 : 0, 'conMotivo' => StatiRichiesta::chiedeIlMotivo($a) ? 1 : 0,
                'conferma' => in_array($a, ['annulla', 'chiudi'], true) ? 1 : 0, 'pericolo' => in_array($a, ['annulla', 'respingi'], true) ? 1 : 0,
                'valConsegna' => ($valori['azione'] ?? '') === $a ? ($valori['consegna'] ?? '') : ((string) $q['consegna_stimata'] !== '' && $a === 'aggiorna_stima' ? (string) $q['consegna_stimata'] : ($a === 'prendi_in_carico' ? $proposta : '')),
                'proposta' => $a === 'prendi_in_carico' && $proposta !== '' && ($valori['azione'] ?? '') !== $a ? 1 : 0,
                'valMotivo' => ($valori['azione'] ?? '') === $a ? ($valori['motivo'] ?? '') : '',
                'valNota' => ($valori['azione'] ?? '') === $a ? ($valori['nota'] ?? '') : '',
            ];
        }

        // Il modulo di modifica (R10): solo per chi gestisce la risorsa, in ogni stato non finito; dopo un errore riparte da quello che era scritto
        $puoModificare = $this->servizio->puoModificare($utente, $q);
        $dopoErrore = ($valori['azione'] ?? '') === 'modifica';
        $postModifica = $dopoErrore ? (array) $valori['post'] : [];
        $serviziHtml = '';
        if ($puoModificare && ($risorsa = $this->risorse->perId((int) $q['risorsa_id'])) !== null) {
            $serviziHtml = Vista::rendi('pubblico/_servizi_scelta', [
                'righe' => $this->servizio->serviziDelModulo($risorsa, $dopoErrore ? $postModifica : ServizioServiziRisorsa::postDaScelte($scelte)),
                'mostraCampioni' => 1,
                'valCampioni' => $dopoErrore ? (string) ($postModifica['numero_campioni'] ?? '') : (string) (int) $q['numero_campioni'],
            ]);
        }

        $slug = (string) ($q['area_slug'] ?? '');

        return Risposta::html(Vista::pagina('Richiesta ' . $q['codice'], Vista::rendi('pubblico/richiesta_risorsa_scheda', [
            'puoModificare' => $puoModificare ? 1 : 0,
            'serviziModificaHtml' => $serviziHtml,
            'valConsegnaModifica' => $dopoErrore ? (string) ($postModifica['consegna'] ?? '') : (string) ($q['consegna_stimata'] ?? ''),
            'valNotaModifica' => $dopoErrore ? (string) ($postModifica['nota'] ?? '') : '',
            'erroriModifica' => $dopoErrore ? (array) ($valori['errori'] ?? []) : [],
            'codice' => (string) $q['codice'],
            'titolo' => (string) $q['titolo'],
            'risorsa' => (string) $q['risorsa_nome'],
            'area' => (string) ($q['area_titolo'] ?? ''),
            'richiedente' => trim($q['nome'] . ' ' . $q['cognome']),
            'emailRichiedente' => (string) $q['email'],
            'campioni' => (int) $q['numero_campioni'],
            'descrizione' => (string) $q['descrizione'],
            'inviata' => $quando($q['creata_il']),
            'stato' => StatiRichiesta::etichetta($stato),
            'classeStato' => StatiRichiesta::classeBadge($stato),
            'coloreStato' => StatiRichiesta::colore($stato),
            'consegna' => $data($q['consegna_stimata']),
            'presoDa' => (string) $q['preso_da'],
            'motivoRifiuto' => (string) $q['motivo_rifiuto'],
            'chiusa' => $quando($q['chiusa_il']),
            'finale' => StatiRichiesta::eFinale($stato) ? 1 : 0,
            'ruolo' => $referente ? 'Stai guardando la richiesta come referente del laboratorio.' : 'Questa è una tua richiesta.',
            'servizi' => array_map(static fn (array $s): array => ['nome' => $s['nome'], 'quantita' => $s['quantita'], 'giorni' => $s['giorni'] !== null ? (string) $s['giorni'] : ''], $scelte),
            'tempo' => $giorni !== null ? ServizioServiziRisorsa::testoTempo($giorni) : '',
            'risposte' => array_map(static fn (array $c): array => ['domanda' => $c[0], 'risposta' => $c[1]], ServizioCampiRisorsa::coppie($q['valori_json'])),
            'allegati' => $allegati,
            'cronologia' => $cronologia,
            'azioni' => $azioni,
            'puoScrivere' => StatiRichiesta::siPuoScrivere($stato) ? 1 : 0,
            'valTesto' => $valori['testo'] ?? '',
            'errore' => $errore,
            'oggi' => $this->orologio->adesso()->format('Y-m-d'),
            'indietro' => $referente ? 'risorsa_gestisci.php?id=' . (int) $q['risorsa_id'] : ($slug !== '' ? $slug . '.php?risorsa=' . (int) $q['risorsa_id'] : 'area_personale.php'),
            'testoIndietro' => $referente ? 'Gestisci la risorsa' : 'La risorsa',
            'campoCsrf' => $this->csrf->campo(),
            'avvisoHtml' => $this->flash->html(),
            'temaHtml' => ui_tema_script(),
            'accept' => AllegatiRichieste::accept(),
            'estensioni' => AllegatiRichieste::estensioni(),
            'maxFile' => LimitiCaricamento::dalServer(AllegatiRichieste::MAX_ALLA_CREAZIONE)->fileMaxInParole(),
        ])), $codice);
    }

    // ───────────────────────────── Piccole cose ─────────────────────────────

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

    /** La pagina di un errore (403, 404): un avviso dentro la testata del sito. */
    private static function pagina(string $titolo): \Closure
    {
        return static fn (string $messaggio): string => Vista::pagina(
            $titolo,
            '<div class="container my-4 ui-maxw-760"><div class="alert alert-danger fw-bold shadow-sm"><i class="fa fa-ban me-2" aria-hidden="true"></i>' . htmlspecialchars($messaggio, ENT_QUOTES, 'UTF-8') . '</div></div>',
        );
    }
}
