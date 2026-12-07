<?php

declare(strict_types=1);

namespace App\Portale\Pagine;

use App\Auth\Csrf;
use App\Auth\Flash;
use App\Auth\Sessione;
use App\Auth\UtenteRepository;
use App\Core\IndirizzoClient;
use App\Core\Orologio;
use App\Http\Pagina;
use App\Http\Richiesta;
use App\Http\Risposta;
use App\Http\Vista;
use App\Infrastructure\Audit\AuditLog;
use App\Infrastructure\Documenti\TabellaEsportabile;
use App\Portale\Instradamento\SincronizzaAccesso;
use App\Risorse\Chiusure;
use App\Risorse\Costanti;
use App\Risorse\PermessiRisorsa;
use App\Risorse\Prenotazioni;
use App\Risorse\RichiestaRisorsaRepository;
use App\Risorse\RisorsaRepository;
use App\Risorse\ServizioCampiRisorsa;
use App\Risorse\ServizioDiarioBordo;
use App\Risorse\ServizioGestioneRisorse;
use App\Risorse\ServizioMezzo;
use App\Risorse\ServizioRichieste;
use App\Risorse\ServizioRisorse;
use App\Risorse\ServizioServiziRisorsa;
use App\Risorse\StatiRichiesta;
use App\Risorse\Vista\Calendario;

/**
 * «Gestisci la risorsa» (risorsa_gestisci.php?id=N): la pagina di chi gestisce una risorsa senza passare dal pannello. Entra chi la gestisce
 * secondo PermessiRisorsa::puoGestire (amministratore, gestore dell'area, referente); chiunque altro, o una risorsa che non c'è, trova lo stesso
 * 403 (non si scopre quali risorse esistono). Non collegato = login SSO e ritorno qui. Il token CSRF di ogni POST lo controlla il Nucleo.
 * L'accesso si ricontrolla a ogni richiesta, anche per i POST: nascondere un pulsante non basta.
 *
 * Sezioni (ognuna con la sua àncora; altre arrivano nei passi dopo):
 *  - «Calendario» (in cima): la settimana (o il giorno, la settimana condensata, il mese: ?vista=&data=) della sola risorsa, con la STESSA vista
 *    degli altri calendari (App\Risorse\Vista\Calendario). Chi gestisce la risorsa ci vede i nomi (PermessiRisorsa::vedeNomi); un'ora libera porta
 *    alla prenotazione di quell'ora dalla pagina dell'area, una prenotazione alla sua scheda dove si approva, rifiuta o annulla: l'elenco del pannello
 *    per chi gestisce l'area, «Le mie risorse» per il referente;
 *  - «Richieste» (solo per un laboratorio a campioni, risorsa «su richiesta»), subito sotto il calendario: i conteggi per stato come filtri (?gruppo=: aperte,
 *    inviate, in carico, in lavorazione, pronte, chiuse/respinte/annullate, tutte) e l'elenco con codice, data, richiedente, titolo, campioni, stato e consegna
 *    stimata, ognuna col collegamento alla sua scheda (richiesta_risorsa.php). Per una risorsa a richiesta le sezioni «Orari» e le regole di durata (slot,
 *    slot di fila, preavviso, giorni) non servono e non si vedono: i loro valori restano com'erano (i campi sono solo nascosti) e restano le regole di accesso;
 *  - «Registro del mezzo» (solo con il diario di bordo acceso), sotto le richieste: le tratte di tutti i viaggi del mezzo con il filtro dal/al (?rdal=&ral=, di partenza il
 *    mese in corso), i totali (viaggi, tratte, km, litri), l'elenco dei viaggi finiti senza tratte e lo stesso registro da scaricare in Excel, PDF e CSV (?scarica=):
 *    la tabella è UNA, ServizioDiarioBordo::tabellaRegistro, la stessa del pannello e di «Le mie risorse»;
 *  - «Indisponibilità»: elenco di quelle che non sono ancora finite (della risorsa e di tutta l'area), con giorno intero o ore, motivo e chi l'ha
 *    messa; modulo per aggiungerne una (dal/al, ore facoltative, motivo obbligatorio) e pulsante per toglierle (quelle di tutta l'area sono del
 *    gestore); dopo il salvataggio, le prenotazioni già fatte che la nuova indisponibilità copre: nessuna si cancella da sola, ognuna si annulla dal
 *    suo pulsante con una nota (ServizioGestioneRisorse::annullaPrenotazione, l'annullamento del gestore di sempre, con la sua email);
 *  - «Servizi e analisi» (R8, non per un mezzo): l'elenco dei servizi del laboratorio (nome, descrizione breve, quantità massima, giorni lavorativi indicativi, attivo,
 *    ordine) che chi prenota o chiede sceglie nel modulo, con «Copia i servizi da» un'altra risorsa dell'area e, per le risorse a orario, l'interruttore «Chiedi anche
 *    quanti campioni» (ServizioServiziRisorsa: la stessa validazione del pannello; se non è valido non si scrive niente e la sezione si riapre con quello che era scritto);
 *  - «Scheda» (nome, descrizione, luogo, capienza, colore, prenotabile), «Orari» (due fasce per giorno), «Regole» (slot, anticipo, giorni, chi può
 *    prenotare, approvazione, ripetizione, motivo) e «Campi del modulo»: un solo salvataggio per sezione, con le stesse regole del pannello
 *    (ServizioGestioneRisorse::salvaSezione, ServizioCampiRisorsa);
 *  - «Diario di bordo e ritiro» (solo per un mezzo: ServizioMezzo::eUnMezzo), dopo le regole: i due interruttori indipendenti «Diario di bordo obbligatorio» e
 *    «Ritiro e riconsegna» (v170), gli stessi del pannello; i campi del diario restano del pannello. NON si cambiano da qui area, tipo, referenti e uffici, email di notifica,
 *    docente dello sportello né l'eliminazione: restano del pannello, e un POST con quei campi non li tocca.
 * Ogni azione resta nel registro delle operazioni. Il disegno è in viste/pubblico/risorsa_gestisci.php (orari e campi: viste/pannello/_risorse_*.php,
 * gli stessi del pannello).
 */
final class PaginaGestisciRisorsa implements Pagina
{
    public function __construct(
        private readonly PermessiRisorsa $permessi,
        private readonly RisorsaRepository $risorse,
        private readonly ServizioGestioneRisorse $gestione,
        private readonly ServizioCampiRisorsa $campi,
        private readonly UtenteRepository $utenti,
        private readonly Sessione $sessione,
        private readonly Csrf $csrf,
        private readonly Flash $flash,
        private readonly SincronizzaAccesso $sincronizza,
        private readonly AuditLog $registro,
        private readonly IndirizzoClient $indirizzo,
        private readonly Orologio $orologio,
        private readonly Calendario $calendario,
        private readonly ServizioRisorse $servizio,
        private readonly ServizioRichieste $richieste,
        private readonly ServizioDiarioBordo $diario,
        private readonly ServizioServiziRisorsa $servizi,
        private readonly RichiestaRisorsaRepository $repoRichieste,
    ) {
    }

    /** Chi ha aperto la pagina e quale vista del calendario ha chiesto: si fissano a ogni richiesta, prima di decidere l'accesso. @var array<string, mixed>|null */
    private ?array $chi = null;
    /** @var array{vista: string, data: string} */
    private array $vistaCalendario = ['vista' => 'settimana', 'data' => ''];
    /** Il filtro dell'elenco delle richieste (StatiRichiesta::GRUPPI). */
    private string $gruppo = 'aperte';
    /** Il periodo del registro del mezzo (date «Y-m-d» o vuote = senza limite); di partenza il mese in corso. @var array{0: string, 1: string} */
    private array $periodoRegistro = ['', ''];

    /** Quante richieste al massimo si elencano a schermo (il resto si restringe con i filtri). */
    private const MAX_RICHIESTE = 200;

    public static function url(int $id, int $chiusura = 0): string
    {
        return 'risorsa_gestisci.php?id=' . $id . ($chiusura > 0 ? '&chiusura=' . $chiusura . '#coperte' : '');
    }

    public function __invoke(Richiesta $r): Risposta
    {
        ($this->sincronizza)($r);
        $id = (int) $r->query('id', $r->post('id', 0));
        $vista = (string) $r->query('vista', '');
        $data = (string) $r->query('data', '');
        $this->gruppo = StatiRichiesta::gruppo((string) $r->query('gruppo', ''));
        $this->vistaCalendario = [
            'vista' => isset(Calendario::VISTE[$vista]) ? $vista : 'settimana',
            'data' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $data) === 1 && strtotime($data) !== false ? $data : '',
        ];
        $this->chi = null;
        $data_ = static fn (mixed $v): string => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1 && strtotime($v) !== false && date('Y-m-d', (int) strtotime($v)) === $v ? $v : '';
        // senza «rdal» e «ral» nell'indirizzo vale il mese in corso; scritti ma vuoti = tutto il periodo
        $this->periodoRegistro = $r->query('rdal') === null && $r->query('ral') === null
            ? $this->diario->meseCorrente()
            : [$data_($r->query('rdal', '')), $data_($r->query('ral', ''))];
        $uid = (int) $this->sessione->leggi('utente_id');
        if ($uid <= 0) {
            return Risposta::vai('saml_login.php?redirect=' . urlencode(self::url($id)), 302);
        }
        $utente = $this->utenti->perId($uid);
        $risorsa = $id > 0 ? $this->risorse->perId($id) : null;
        if ($utente === null || $risorsa === null || !$this->permessi->puoGestire($utente, $risorsa)) {
            return Risposta::negata('Questa pagina è riservata a chi gestisce la risorsa.', static fn (string $messaggio): string => Vista::pagina(
                'Accesso negato',
                '<div class="container my-4 ui-maxw-760"><div class="alert alert-danger fw-bold shadow-sm"><i class="fa fa-ban me-2" aria-hidden="true"></i>' . htmlspecialchars($messaggio, ENT_QUOTES, 'UTF-8') . '</div></div>',
            ));
        }
        $this->chi = $utente;
        if ($r->eUnPost()) {
            return $this->azione($r, $utente, $risorsa);
        }
        if ((string) $r->query('scarica', '') !== '') {
            return $this->esportaRegistro($risorsa, (string) $r->query('scarica', ''));
        }

        return $this->mostra($risorsa, (int) $r->query('chiusura', 0));
    }

    // ───────────────────────────── Azioni ─────────────────────────────

    /**
     * @param array<string, mixed> $utente
     * @param array<string, string|null> $risorsa
     */
    private function azione(Richiesta $r, array $utente, array $risorsa): Risposta
    {
        $rid = (int) $risorsa['id'];
        $chi = trim($utente['nome'] . ' ' . $utente['cognome']);
        $ip = (string) ($this->indirizzo->ip() ?? '');
        $azione = (string) $r->post('azione', '');

        if ($azione === 'aggiungi') {
            $dal = (string) $r->post('dal', '');
            $al = (string) $r->post('al', '');
            $dalle = (string) $r->post('dalle', '');
            $alle = (string) $r->post('alle', '');
            $motivo = (string) $r->post('motivo', '');
            $esito = $this->gestione->aggiungiChiusura((int) $risorsa['pagina_id'], $rid, $dal, $al, $dalle, $alle, $motivo, $chi, true);
            if ($esito['errore'] !== null) {
                // niente da salvare: si riapre il modulo con quello che era stato scritto e il motivo dell'errore (non si perde il lavoro)
                return $this->mostra($risorsa, 0, ['dal' => $dal, 'al' => $al, 'dalle' => $dalle, 'alle' => $alle, 'motivo' => $motivo], $esito['errore'], 422);
            }
            $this->registro->registra((int) $utente['id'], 'Risorsa: indisponibilità aggiunta', [
                'Risorsa' => $risorsa['nome'], 'Dal' => $dal, 'Al' => $al !== '' ? $al : $dal, 'Ore' => $dalle !== '' ? $dalle . '–' . $alle : 'giorno intero', 'Motivo' => mb_substr(trim($motivo), 0, 255),
            ], $ip);
            $n = $esito['coperte'];
            $this->flash->imposta(
                'Indisponibilità aggiunta.' . ($n > 0 ? ($n === 1 ? ' C\'è già una prenotazione in quel periodo: la trovi qui sotto, annullala se serve.' : " Ci sono già $n prenotazioni in quel periodo: le trovi qui sotto, annullale se serve.") : ''),
                $n > 0 ? 'warning' : 'success'
            );

            return Risposta::vai(self::url($rid, $n > 0 ? $esito['id'] : 0));
        }
        if ($azione === 'togli') {
            $cid = (int) $r->post('chiusura', 0);
            if ($this->gestione->togliChiusura($rid, $cid)) {
                $this->registro->registra((int) $utente['id'], 'Risorsa: indisponibilità tolta', ['Risorsa' => $risorsa['nome'], 'Indisponibilità' => $cid], $ip);
                $this->flash->imposta('Indisponibilità tolta: la risorsa torna prenotabile in quel periodo.', 'success');
            } else {
                $this->flash->imposta('Indisponibilità non trovata: forse l\'avevi già tolta, o è di tutta l\'area (la toglie chi gestisce l\'area).', 'warning');
            }

            return Risposta::vai(self::url($rid));
        }
        if ($azione === 'annulla') {
            $pid = (int) $r->post('prenotazione', 0);
            $errore = $this->gestione->annullaPrenotazione($rid, $pid, (string) $r->post('nota', ''));
            if ($errore === null) {
                $this->registro->registra((int) $utente['id'], 'Risorsa: prenotazione annullata per un\'indisponibilità', ['Risorsa' => $risorsa['nome'], 'Prenotazione' => $pid], $ip);
            }
            $this->flash->imposta($errore ?? 'Prenotazione annullata: chi l\'aveva fatta è stato avvisato.', $errore === null ? 'success' : 'warning');

            return Risposta::vai(self::url($rid, (int) $r->post('chiusura', 0)));
        }

        if ($azione === 'servizi') {
            $post = $r->datiModulo();
            $errori = $this->servizi->salvaDaModulo($risorsa, $post);
            if ($errori !== []) {
                // niente da salvare: la sezione si riapre con quello che era scritto e il motivo (non si perde il lavoro)
                return $this->mostra($risorsa, 0, [], '', 422, [], '', ServizioServiziRisorsa::righeDalModulo($post), implode(' ', $errori), !empty($post['chiede_campioni']));
            }
            $this->registro->registra((int) $utente['id'], 'Risorsa: servizi e analisi salvati', ['Risorsa' => $risorsa['nome']], $ip);
            $this->flash->imposta('Servizi e analisi salvati: compaiono nel modulo di prenotazione.', 'success');

            return Risposta::vai(self::url($rid) . '#servizi');
        }
        if ($azione === 'copia_servizi') {
            $da = (int) $r->post('da_risorsa', 0);
            $altra = $da > 0 ? $this->risorse->perId($da) : null;
            $fatto = $altra !== null && (int) $altra['pagina_id'] === (int) $risorsa['pagina_id'] && (string) ($risorsa['modalita'] ?? 'orario') !== 'periodo' && $this->servizi->copiaDa($rid, $da);
            if ($fatto) {
                $this->registro->registra((int) $utente['id'], 'Risorsa: servizi copiati da un\'altra risorsa', ['Risorsa' => $risorsa['nome'], 'Da' => $altra['nome']], $ip);
            }
            $this->flash->imposta($fatto ? 'Servizi copiati: controllali e ritocca quello che cambia.' : 'L\'altra risorsa non ha servizi da copiare.', $fatto ? 'success' : 'warning');

            return Risposta::vai(self::url($rid) . '#servizi');
        }
        if ($azione === 'mezzo') {
            // I due interruttori del mezzo (v170), indipendenti: solo per un mezzo (ServizioMezzo::eUnMezzo), anche con un POST fatto a mano. I campi del diario restano del pannello
            if (!ServizioMezzo::eUnMezzo($risorsa)) {
                $this->flash->imposta('Diario di bordo e ritiro valgono solo per auto e mezzi.', 'warning');

                return Risposta::vai(self::url($rid));
            }
            $post = $r->datiModulo();
            $diario = !empty($post['diario_attivo']);
            $ritiro = !empty($post['ritiro_riconsegna']);
            $this->risorse->impostaInterruttoriMezzo($rid, $diario, $ritiro);
            $this->registro->registra((int) $utente['id'], 'Risorsa: diario di bordo e ritiro configurati', [
                'Risorsa' => $risorsa['nome'], 'Diario obbligatorio' => $diario ? 'sì' : 'no', 'Ritiro e riconsegna' => $ritiro ? 'sì' : 'no',
            ], $ip);
            $this->flash->imposta(($diario ? 'Diario di bordo acceso: chi usa il mezzo deve compilarlo, e finché non lo fa non prenota di nuovo.' : 'Diario di bordo spento.')
                . ($ritiro ? ' Ritiro e riconsegna accesi.' : ' Ritiro e riconsegna spenti.'), 'success');

            return Risposta::vai(self::url($rid) . '#mezzo');
        }
        if (isset(ServizioGestioneRisorse::SEZIONI[$azione]) || $azione === 'campi') {
            return $this->salvaSezione($r, $utente, $risorsa, $azione);
        }

        return Risposta::vai(self::url($rid));
    }

    /**
     * Scheda, orari, regole o campi: si salva solo la sezione inviata, e solo i campi di quella sezione (il resto del POST si ignora).
     *
     * @param array<string, mixed> $utente
     * @param array<string, string|null> $risorsa
     */
    private function salvaSezione(Richiesta $r, array $utente, array $risorsa, string $sezione): Risposta
    {
        $rid = (int) $risorsa['id'];
        $post = $r->datiModulo();
        $avvisi = [];
        if ($sezione === 'campi') {
            $this->campi->salva($rid, $post);
        } else {
            $esito = $this->gestione->salvaSezione($risorsa, $sezione, $post);
            if ($esito['errore'] !== null) {
                // niente da salvare: si riapre la pagina con quello che era scritto e il motivo (non si perde il lavoro)
                return $this->mostra($risorsa, 0, [], '', 422, $sezione === 'scheda' ? $post : [], $esito['errore']);
            }
            $avvisi = $esito['avvisi'];
        }
        $azioni = [
            'scheda' => ['Risorsa: scheda salvata', 'Scheda salvata.', 'scheda'],
            'orari' => ['Risorsa: orari salvati', 'Orari salvati.', 'orari'],
            'regole' => ['Risorsa: regole di prenotazione salvate', 'Regole di prenotazione salvate.', 'regole'],
            'campi' => ['Risorsa: campi della prenotazione salvati', 'Campi del modulo salvati: compaiono nel modulo di prenotazione.', 'campi'],
        ];
        [$registro, $messaggio, $ancora] = $azioni[$sezione];
        $this->registro->registra((int) $utente['id'], $registro, ['Risorsa' => $risorsa['nome']], (string) ($this->indirizzo->ip() ?? ''));
        $this->flash->imposta($messaggio . ServizioGestioneRisorse::testoAvvisiOrari($avvisi), $avvisi ? 'warning' : 'success');

        return Risposta::vai(self::url($rid) . '#' . $ancora);
    }

    /**
     * Il registro del mezzo da scaricare (?scarica=xlsx|pdf|csv): la tabella di ServizioDiarioBordo::tabellaRegistro per il periodo scelto. Solo con il diario acceso.
     *
     * @param array<string, string|null> $risorsa
     */
    private function esportaRegistro(array $risorsa, string $formato): Risposta
    {
        $rid = (int) $risorsa['id'];
        if ((int) $risorsa['diario_attivo'] !== 1 || !isset(TabellaEsportabile::FORMATI[$formato])) {
            $this->flash->imposta('Questo file non c\'è: la risorsa non ha il diario di bordo o il formato non è disponibile.', 'warning');

            return Risposta::vai(self::url($rid));
        }
        if ($formato === 'xlsx' && !class_exists(\ZipArchive::class)) {
            $this->flash->imposta('Su questo server il file Excel non si può creare: scarica il CSV, che si apre con Excel.', 'warning');

            return Risposta::vai(self::url($rid) . '#registro');
        }
        [$dal, $al] = $this->periodoRegistro;
        $tab = $this->diario->tabellaRegistro($risorsa, $dal !== '' ? $dal : null, $al !== '' ? $al : null);
        $nome = 'Registro_' . (preg_replace('/[^A-Za-z0-9]+/', '_', (string) $risorsa['nome']) ?: 'mezzo') . '_' . $this->orologio->adesso()->format('Ymd');
        $this->registro->registra((int) ($this->chi['id'] ?? 0), 'Registro del mezzo esportato', ['Risorsa' => $risorsa['nome'], 'Formato' => $formato, 'Dal' => $dal, 'Al' => $al], (string) ($this->indirizzo->ip() ?? ''));
        if ($formato === 'csv') {
            return Risposta::scaricabile($tab->csv(), $nome . '.csv', 'text/csv; charset=utf-8');
        }
        if ($formato === 'pdf') {
            return Risposta::scaricabile($tab->pdf(), $nome . '.pdf', 'application/pdf');
        }
        $tmp = $tab->xlsx();
        if ($tmp === null) {
            $this->flash->imposta('Il file Excel non si è potuto creare: scarica il CSV.', 'warning');

            return Risposta::vai(self::url($rid) . '#registro');
        }

        return Risposta::file($tmp, $nome . '.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', true);
    }

    /**
     * I dati del registro del mezzo per la vista (vuoti se la risorsa non ha il diario).
     *
     * @param array<string, string|null> $risorsa
     * @return array<string, mixed>
     */
    private function datiRegistro(array $risorsa): array
    {
        $rid = (int) $risorsa['id'];
        if ((int) $risorsa['diario_attivo'] !== 1) {
            return ['diarioAttivo' => 0, 'regDal' => '', 'regAl' => '', 'regRighe' => [], 'regViaggi' => 0, 'regTratte' => 0, 'regKm' => '', 'regLitri' => '', 'regSenza' => [], 'regScarica' => []];
        }
        [$dal, $al] = $this->periodoRegistro;
        $reg = $this->diario->registro($rid, $dal !== '' ? $dal : null, $al !== '' ? $al : null);
        $ora = static fn (?string $o): string => $o !== null && $o !== '' ? substr($o, 0, 5) : '';
        $num = static fn (mixed $n): string => $n !== null && $n !== '' ? number_format((int) $n, 0, ',', '.') : '';
        $righe = [];
        foreach ($reg['righe'] as $t) {
            $righe[] = [
                'data' => date('d/m/Y', (int) strtotime((string) $t['data'])), 'conducente' => (string) $t['conducente'],
                'partenza' => trim($t['partenza_luogo'] . ' ' . $ora($t['partenza_ora'])), 'arrivo' => trim($t['arrivo_luogo'] . ' ' . $ora($t['arrivo_ora'])),
                'kmIniziali' => $num($t['km_iniziali']), 'kmFinali' => $num($t['km_finali']),
                'percorsi' => $t['km_iniziali'] !== null && $t['km_finali'] !== null ? $num((int) $t['km_finali'] - (int) $t['km_iniziali']) : '',
                'litri' => $t['litri'] !== null ? number_format((float) $t['litri'], 1, ',', '.') : '', 'codice' => (string) $t['codice'], 'url' => PaginaMezzo::url((string) $t['codice']) . '#tratte',
                'verificato' => !empty($t['verificato_il']) ? 1 : 0, 'verificatoDa' => (string) ($t['verificato_da'] ?? ''),
            ];
        }
        $senza = [];
        foreach (array_slice($this->diario->mancanti($rid), 0, 30) as $m) {
            $senza[] = ['codice' => (string) $m['codice'], 'quando' => date('d/m/Y', (int) strtotime((string) $m['inizio'])), 'chi' => trim($m['nome'] . ' ' . $m['cognome']), 'url' => PaginaMezzo::url((string) $m['codice']) . '#tratte'];
        }
        $qs = static fn (array $extra): string => 'risorsa_gestisci.php?' . http_build_query(['id' => $rid, 'rdal' => $dal, 'ral' => $al] + $extra);
        $scarica = [];
        foreach (TabellaEsportabile::FORMATI as $k => $nome) {
            $scarica[] = ['formato' => $nome, 'url' => $qs(['scarica' => $k])];
        }

        return [
            'diarioAttivo' => 1, 'regDal' => $dal, 'regAl' => $al, 'regRighe' => $righe, 'regViaggi' => $reg['totali']['viaggi'], 'regTratte' => $reg['totali']['tratte'],
            'regKm' => $num($reg['totali']['km']), 'regLitri' => number_format($reg['totali']['litri'], 1, ',', '.'), 'regSenza' => $senza, 'regScarica' => $scarica,
        ];
    }

    // ───────────────────────────── Disegno ─────────────────────────────

    /**
     * Le opzioni della vista a calendario per la sola risorsa. I collegamenti di navigazione restano in questa pagina (àncora #calendario).
     *
     * @param array<string, string|null> $risorsa
     * @return array<string, mixed>
     */
    private function opzioniCalendario(array $risorsa): array
    {
        $rid = (int) $risorsa['id'];
        $pagina = (int) $risorsa['pagina_id'];
        $vista = $this->vistaCalendario['vista'];
        $data = $this->vistaCalendario['data'];
        $slug = (string) ($this->risorse->area($pagina)['slug'] ?? '');
        $chi = $this->chi;
        $gestisceLArea = $this->permessi->gestisceLArea($chi, $risorsa);
        $puoPrenotare = $chi !== null && (int) $risorsa['attiva'] === 1 && $this->servizio->puoPrenotare($risorsa, $chi);

        return [
            'vista' => $vista,
            'data' => $data !== '' ? $data : $this->orologio->adesso()->format('Y-m-d'),
            'uid' => (int) ($chi['id'] ?? 0),
            'vede_nomi' => $this->permessi->vedeNomi($chi),
            'senza_filtri' => true,
            'url' => static fn (array $cambia): string => 'risorsa_gestisci.php?' . http_build_query(array_filter(
                array_merge(['id' => $rid, 'vista' => $vista, 'data' => $data], $cambia),
                static fn ($v): bool => $v !== '' && $v !== null
            )) . '#calendario',
            // il nome della risorsa e una cella non libera aprono il giorno di questa stessa pagina
            'url_risorsa' => static fn (int $id, string $giorno): string => 'risorsa_gestisci.php?' . http_build_query(['id' => $id, 'vista' => 'giorno', 'data' => $giorno]) . '#calendario',
            'url_slot' => $puoPrenotare && $slug !== ''
                ? static fn (array $r, string $inizio): string => $slug . '.php?' . http_build_query(['risorsa' => $rid, 'dal' => substr($inizio, 0, 10), 'slot' => $inizio])
                : null,
            // una consegna stimata porta alla scheda della richiesta (la vedono chi gestisce la risorsa e chi l'ha fatta)
            'url_richiesta' => static fn (array $q, array $r): string => 'richiesta_risorsa.php?c=' . urlencode((string) $q['codice']),
            'url_prenotazione' => $gestisceLArea
                ? static fn (array $p, array $r): string => 'admin/prenotazioni_risorse.php?' . http_build_query(['p_id' => $pagina, 'modo' => 'elenco', 'periodo' => 'tutte', 'q' => (string) $p['codice']])
                : static fn (array $p, array $r): string => 'risorse_responsabile.php#ris' . $rid,
        ];
    }

    /**
     * @param array<string, string|null> $risorsa
     * @param array<string, string> $valori quello che era scritto nel modulo delle indisponibilità (dopo un errore)
     * @param array<string, mixed> $modulo quello che era scritto nella scheda (dopo un errore), vuoto = i dati della risorsa
     * @param list<array<string, mixed>>|null $righeServizi quello che era scritto nei servizi (dopo un errore), null = quelli salvati
     */
    private function mostra(array $risorsa, int $chiusuraId, array $valori = [], string $errore = '', int $codice = 200, array $modulo = [], string $erroreScheda = '', ?array $righeServizi = null, string $erroreServizi = '', ?bool $chiedeCampioni = null): Risposta
    {
        $rid = (int) $risorsa['id'];
        $pagina = (int) $risorsa['pagina_id'];
        $giorno = static fn (string $d): string => date('d/m/Y', (int) strtotime($d));
        $elenco = [];
        $evidenziata = null;
        foreach ($this->risorse->chiusureFutureConArea($rid, $pagina) as $c) {
            $dellArea = $c['risorsa_id'] === null;
            $elenco[] = [
                'id' => (int) $c['id'],
                'quando' => $giorno((string) $c['dal']) . ($c['al'] !== $c['dal'] ? ' – ' . $giorno((string) $c['al']) : ''),
                'ore' => Chiusure::testoOre($c),
                'motivo' => (string) $c['motivo'],
                'chi' => (string) ($c['creata_da'] ?? ''),
                'dellArea' => $dellArea ? 1 : 0,
                'coperta' => $chiusuraId === (int) $c['id'] ? 1 : 0,
            ];
            if ($chiusuraId === (int) $c['id']) {
                $evidenziata = $c;
            }
        }

        // Le prenotazioni già fatte che l'indisponibilità appena salvata copre (solo quelle che non sono ancora finite)
        $coperte = [];
        if ($evidenziata !== null) {
            $adesso = $this->orologio->adesso()->getTimestamp();
            $dalle = Chiusure::giornoIntero($evidenziata) ? null : (string) $evidenziata['dalle'];
            $alle = Chiusure::giornoIntero($evidenziata) ? null : (string) $evidenziata['alle'];
            foreach ($this->risorse->prenotazioniCoperte($pagina, $rid, (string) $evidenziata['dal'], (string) $evidenziata['al'], $dalle, $alle) as $p) {
                if ((int) strtotime((string) $p['fine']) < $adesso) {
                    continue;
                }
                $coperte[] = [
                    'id' => (int) $p['id'], 'quando' => Prenotazioni::quando($p), 'chi' => trim($p['nome'] . ' ' . $p['cognome']), 'email' => (string) $p['email'],
                    'motivo' => (string) $p['motivo'], 'codice' => (string) $p['codice'],
                    'stato' => $p['stato'] === 'da_approvare' ? 'Da approvare' : 'Confermata', 'inAttesa' => $p['stato'] === 'da_approvare' ? 1 : 0,
                ];
            }
        }

        if (!function_exists('ui_tema_script')) {
            require_once dirname(__DIR__, 3) . '/inc/ui.php';   // come PaginaApprovaPubblicazioni: il disegno si compone PRIMA della testata
        }
        if (!function_exists('csp_nonce')) {
            require_once dirname(__DIR__, 3) . '/inc/csp.php';   // lo stile e lo script della vista a calendario portano il nonce
        }

        // Le richieste (solo per un laboratorio a campioni): i filtri con i conteggi e l'elenco
        $aRichiesta = (string) ($risorsa['modalita'] ?? 'orario') === 'richiesta';
        $aPeriodo = (string) ($risorsa['modalita'] ?? 'orario') === 'periodo';
        $gruppi = [];
        $richieste = [];
        $altre = 0;
        if ($aRichiesta) {
            foreach ($this->richieste->gruppiConConteggi($rid) as $g) {
                $gruppi[] = ['chiave' => $g['chiave'], 'nome' => $g['nome'], 'n' => $g['n'], 'scelto' => $g['chiave'] === $this->gruppo ? 1 : 0, 'url' => 'risorsa_gestisci.php?id=' . $rid . '&gruppo=' . $g['chiave'] . '#richieste'];
            }
            $oggi = $this->orologio->adesso()->format('Y-m-d');
            $tutte = $this->richieste->dellaRisorsaNelGruppo($rid, $this->gruppo);
            $altre = max(0, count($tutte) - self::MAX_RICHIESTE);
            $mostrate = array_slice($tutte, 0, self::MAX_RICHIESTE);
            $messaggi = $this->repoRichieste->quantiMessaggi(array_map(static fn (array $q): int => (int) $q['id'], $mostrate));   // R13: il numero sul pulsante «Messaggi», una query
            foreach ($mostrate as $q) {
                $stato = (string) $q['stato'];
                $consegna = (string) $q['consegna_stimata'];
                $richieste[] = [
                    'codice' => (string) $q['codice'], 'inviata' => $giorno((string) $q['creata_il']), 'chi' => trim($q['nome'] . ' ' . $q['cognome']), 'titolo' => (string) $q['titolo'],
                    'campioni' => (int) $q['numero_campioni'], 'stato' => StatiRichiesta::etichetta($stato), 'classeStato' => StatiRichiesta::classeBadge($stato),
                    'consegna' => $consegna !== '' ? $giorno($consegna) : '', 'url' => 'richiesta_risorsa.php?c=' . urlencode((string) $q['codice']), 'messaggi' => $messaggi[(int) $q['id']] ?? 0,
                    'ritardo' => $consegna !== '' && $consegna < $oggi && in_array($stato, ['presa_in_carico', 'in_lavorazione'], true) ? 1 : 0,
                ];
            }
        }

        // Le sezioni di sola modifica: scheda (o quello che era scritto se l'ultimo salvataggio non è riuscito), regole, orari, campi
        $scheda = $modulo !== [] ? ServizioGestioneRisorse::datiDaModulo($modulo) : null;
        $colore = $scheda !== null ? ($scheda['colore'] ?? '') : (string) ($risorsa['colore'] ?? '');
        $durata = (int) $risorsa['durata_slot'];
        $accesso = (string) $risorsa['accesso'];

        // Servizi e analisi (non per un mezzo): le righe salvate o quelle appena scritte, e le altre risorse dell'area da cui copiare
        $altreServizi = [];
        if (!$aPeriodo) {
            foreach ($this->risorse->dellArea($pagina) as $x) {
                if ((int) $x['id'] !== $rid && (string) ($x['modalita'] ?? 'orario') !== 'periodo' && $this->servizi->quanti((int) $x['id']) > 0) {
                    $altreServizi[] = ['id' => (int) $x['id'], 'nome' => (string) $x['nome']];
                }
            }
        }

        return Risposta::html(Vista::pagina('Gestisci la risorsa', Vista::rendi('pubblico/risorsa_gestisci', [
            'id' => $rid,
            'nome' => (string) $risorsa['nome'],
            'tipo' => Costanti::TIPI[(string) $risorsa['tipo']][0] ?? '',
            'luogo' => (string) $risorsa['luogo'],
            'area' => (string) ($risorsa['area_titolo'] ?? ''),
            'attiva' => (int) $risorsa['attiva'],
            'elenco' => $elenco,
            'coperte' => $coperte,
            'chiusuraId' => $chiusuraId,
            'valDal' => $valori['dal'] ?? '', 'valAl' => $valori['al'] ?? '', 'valDalle' => $valori['dalle'] ?? '', 'valAlle' => $valori['alle'] ?? '', 'valMotivo' => $valori['motivo'] ?? '',
            'errore' => $errore,
            'campoCsrf' => $this->csrf->campo(),
            'avvisoHtml' => $this->flash->html(),
            'temaHtml' => ui_tema_script(),
            'calendarioHtml' => $this->calendario->css() . $this->calendario->html([$risorsa], $this->opzioniCalendario($risorsa)),
            'oggi' => $this->orologio->adesso()->format('Y-m-d'),
            // scheda
            'schNome' => $modulo !== [] ? (string) ($modulo['nome'] ?? '') : (string) $risorsa['nome'],
            'schDescrizione' => $modulo !== [] ? (string) ($modulo['descrizione'] ?? '') : (string) ($risorsa['descrizione'] ?? ''),
            'schLuogo' => $modulo !== [] ? (string) ($modulo['luogo'] ?? '') : (string) ($risorsa['luogo'] ?? ''),
            'schCapienza' => $modulo !== [] ? (string) ($modulo['capienza'] ?? '') : (string) ($risorsa['capienza'] ?? ''),
            'schColore' => $colore !== '' ? (string) $colore : '#e2e8f0',
            'schSenzaColore' => $colore === '' ? 1 : 0,
            'schAttiva' => $modulo !== [] ? (isset($modulo['attiva']) ? 1 : 0) : (int) $risorsa['attiva'],
            'erroreScheda' => $erroreScheda,
            // regole
            'durate' => array_map(static fn (int $m): array => ['valore' => $m, 'testo' => $m < 60 ? "$m min" : ($m / 60) . ' or' . ($m === 60 ? 'a' : 'e'), 'scelta' => $m === $durata ? 1 : 0], ServizioGestioneRisorse::DURATE),
            'aRichiesta' => $aRichiesta ? 1 : 0,
            'aPeriodo' => $aPeriodo ? 1 : 0,
            'gruppi' => $gruppi, 'richieste' => $richieste, 'richiesteNascoste' => $altre,   // la modalità la sceglie solo il pannello: qui si vede e basta
            'maxSlot' => (int) $risorsa['max_slot'], 'anticipo' => (int) $risorsa['anticipo_ore'], 'maxGiorni' => (int) $risorsa['max_giorni'],
            'accessi' => array_map(static fn (string $k, string $n): array => ['chiave' => $k, 'nome' => $n, 'scelta' => $k === $accesso ? 1 : 0], array_keys(Costanti::ACCESSI), Costanti::ACCESSI),
            'approvazione' => (int) $risorsa['approvazione'], 'ripetizione' => (int) $risorsa['ripetizione'], 'chiedeMotivo' => (int) $risorsa['chiede_motivo'],
            // diario di bordo e ritiro (solo per un mezzo)
            'aMezzo' => ServizioMezzo::eUnMezzo($risorsa) ? 1 : 0,
            'diarioObbligatorio' => (int) ($risorsa['diario_attivo'] ?? 0) === 1 ? 1 : 0,
            'ritiroRiconsegna' => (int) ($risorsa['ritiro_riconsegna'] ?? 0) === 1 ? 1 : 0,
            // orari e campi del modulo (stessi parziali del pannello)
            'righeOrari' => ServizioGestioneRisorse::righeOrari($this->risorse->orari($rid)),
            'campi' => $this->campi->righeEditor($risorsa),
            'tipiCampo' => ServizioCampiRisorsa::tipiEditor(),
            // servizi e analisi
            'aServizi' => $aPeriodo ? 0 : 1,
            'serviziRighe' => $righeServizi ?? $this->servizi->righeEditor($rid),
            'serviziErrore' => $erroreServizi,
            'serviziMostraCampioni' => $aRichiesta ? 0 : 1,
            'serviziChiedeCampioni' => ($chiedeCampioni ?? (int) ($risorsa['chiede_campioni'] ?? 0) === 1) ? 1 : 0,
            'serviziAltre' => $altreServizi,
        ] + $this->datiRegistro($risorsa))), $codice);
    }
}
