<?php

declare(strict_types=1);

namespace App\Portale\Pagine;

use App\Auth\Csrf;
use App\Auth\Flash;
use App\Auth\Sessione;
use App\Auth\UtenteRepository;
use App\Core\IndirizzoClient;
use App\Http\Pagina;
use App\Http\Richiesta;
use App\Http\Risposta;
use App\Http\Vista;
use App\Portale\Instradamento\SincronizzaAccesso;
use App\Risorse\Prenotazioni;
use App\Risorse\ServizioDiarioBordo;
use App\Risorse\ServizioSchedaPrenotazione;

/**
 * La SCHEDA DI UNA PRENOTAZIONE a orario (prenotazione_risorsa.php?c=CODICE, R9): chi, quando, motivo, descrizione (laboratori, R12; i file allegati stanno nella cronologia), numero di campioni, servizi e analisi scelti, risposte ai campi,
 * stato con la nota di chi ha deciso, cronologia, e i pulsanti delle sole azioni permesse a chi guarda: Approva, Rifiuta (con il motivo, obbligatorio) e Annulla per chi
 * gestisce la risorsa; Annulla per chi ha prenotato. È l'UNICO posto dove si approva, si rifiuta e si annulla per conto di altri: negli elenchi (pannello, «Le mie
 * risorse»), nelle email e in «Cose da fare» c'è «Apri», che porta qui.
 * R10: chi gestisce la risorsa può anche MODIFICARE la prenotazione (modulo in PartiSchedaPrenotazione), e chi ha prenotato e chi gestisce si scrivono dalla cronologia
 * (messaggi con un file facoltativo, email all'altra parte).
 * R13: l'ordine della pagina è la prenotazione (stato in cima, poi i dati), «Cosa puoi fare» (Modifica, Approva, Rifiuta, Annulla) e in fondo «Messaggi» (id="messaggi":
 * gli elenchi hanno un pulsante «Messaggi» che porta a scheda#messaggi).
 * La vedono chi ha prenotato, un altro conducente indicato (email verificata) e chi gestisce la risorsa; chiunque altro, o un codice che non c'è, trova lo stesso 403
 * (non si scopre quali prenotazioni esistono). Una prenotazione di un mezzo «dal… al…» rimanda (302) alla scheda del viaggio, prenotazione_mezzo.php, che ha gli stessi
 * pulsanti. Non collegato = login SSO e ritorno qui.
 * Il token CSRF di ogni POST lo controlla il Nucleo; chi può fare che cosa e lo stato della prenotazione si ricontrollano a ogni richiesta, nel servizio
 * (ServizioSchedaPrenotazione), anche per un POST fatto a mano; l'azione resta nel registro delle operazioni e di lì torna nella cronologia. Il disegno è in
 * viste/pubblico/prenotazione_risorsa.php e _decisione_prenotazione.php.
 */
final class PaginaPrenotazioneRisorsa implements Pagina
{
    public function __construct(
        private readonly ServizioSchedaPrenotazione $servizio,
        private readonly UtenteRepository $utenti,
        private readonly Sessione $sessione,
        private readonly Csrf $csrf,
        private readonly Flash $flash,
        private readonly SincronizzaAccesso $sincronizza,
        private readonly IndirizzoClient $indirizzo,
        private readonly PartiSchedaPrenotazione $parti,
    ) {
    }

    public static function url(string $codice): string
    {
        return 'prenotazione_risorsa.php?c=' . rawurlencode($codice);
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
        if ($p === null || !$this->servizio->puoVedere($utente, $p)) {
            return Risposta::negata('Questa prenotazione è riservata a chi l\'ha fatta, agli altri conducenti indicati e a chi gestisce la risorsa.', self::pagina('Accesso negato'));
        }
        if ($this->servizio->eMezzo($p)) {
            return Risposta::vai(PaginaMezzo::url((string) $p['codice']), 302);
        }
        if (!$r->eUnPost()) {
            return $this->mostra($utente, $p, [], '');
        }

        $azione = (string) $r->post('azione', '');
        if (in_array($azione, PartiSchedaPrenotazione::AZIONI, true)) {
            // R10: chi gestisce modifica la prenotazione; chi ha prenotato e chi gestisce si scrivono
            [$errori, $parte] = $this->parti->esegui($r, $utente, $codice, $azione);
            if ($errori !== []) {
                return $this->mostra($utente, $p, [], '', 422, $parte, $errori);
            }

            return Risposta::vai(self::url($codice) . ($azione === 'messaggio' ? '#messaggi' : ''));
        }
        $dati = ['azione' => $azione, 'motivo' => (string) $r->post('motivo', ''), 'tutta_serie' => (string) $r->post('tutta_serie', '')];
        [$errore, $fatte] = $this->servizio->esegui($utente, $codice, $azione, $dati['motivo'], $dati['tutta_serie'] === '1', (string) ($this->indirizzo->ip() ?? ''));
        if ($errore !== null) {
            return $this->mostra($utente, $p, $dati, $errore, 422);
        }
        $this->flash->imposta(self::messaggio($azione, $fatte), 'success');

        return Risposta::vai(self::url($codice));
    }

    /** «Prenotazione approvata: chi l'ha fatta è stato avvisato.» e simili. */
    public static function messaggio(string $azione, int $fatte): string
    {
        $fatto = ['approva' => 'approvata', 'rifiuta' => 'rifiutata', 'annulla' => 'annullata'][$azione] ?? 'aggiornata';

        return $fatte > 1 ? "$fatte prenotazioni della serie $fatto: abbiamo avvisato chi le ha fatte." : "Prenotazione $fatto: abbiamo avvisato chi l'ha fatta.";
    }

    /**
     * @param array<string, mixed> $utente
     * @param array<string, mixed> $p prenotazione con risorsa_riga
     * @param array<string, mixed> $scritto quello che era scritto (dopo un errore): azione, motivo, tutta_serie
     * @param array<string, mixed> $parte quello che era scritto nel modulo di modifica o nel messaggio (PartiSchedaPrenotazione::esegui), con i suoi $erroriParte
     * @param list<string> $erroriParte
     */
    private function mostra(array $utente, array $p, array $scritto, string $errore, int $codice = 200, array $parte = [], array $erroriParte = []): Risposta
    {
        $this->caricaIncludi();
        $stato = (string) $p['stato'];
        $titoli = [
            'da_approvare' => ['Da approvare', 'bg-warning text-dark', '#d97706'], 'confermata' => ['Confermata', 'bg-success', '#16a34a'],
            'annullata' => ['Annullata', 'bg-secondary', '#64748b'], 'rifiutata' => ['Rifiutata', 'bg-danger', '#dc2626'],
        ];
        $t = $titoli[$stato] ?? [$stato, 'bg-secondary', '#64748b'];
        $gestisce = $this->servizio->gestisce($utente, $p);
        $contenuto = $this->servizio->contenuto($p);
        $conducenti = implode(', ', array_filter(array_map(static fn (array $c): string => (string) ($c['nome'] ?? ''), ServizioDiarioBordo::coConducenti($p))));
        $slug = (string) ($p['area_slug'] ?? '');
        if ($this->servizio->gestisceLArea($utente, $p)) {
            [$indietro, $testoIndietro] = ['admin/prenotazioni_risorse.php?p_id=' . (int) $p['pagina_id'] . '&modo=elenco', 'Prenotazioni dell\'area'];
        } elseif ($gestisce) {
            [$indietro, $testoIndietro] = ['risorse_responsabile.php#ris' . (int) $p['risorsa_id'], 'Le mie risorse'];
        } else {
            [$indietro, $testoIndietro] = [$slug !== '' ? $slug . '.php?risorsa=' . (int) $p['risorsa_id'] : 'area_personale.php', 'La risorsa'];
        }
        $moduli = $this->servizio->moduli($utente, $p, $scritto);

        return Risposta::html(Vista::pagina('Prenotazione ' . $p['codice'], Vista::rendi('pubblico/prenotazione_risorsa', [
            'codice' => (string) $p['codice'],
            'risorsa' => (string) $p['risorsa_nome'],
            'luogo' => (string) ($p['luogo'] ?? ''),
            'area' => (string) ($p['area_titolo'] ?? ''),
            'chi' => trim($p['nome'] . ' ' . $p['cognome']),
            'emailChi' => $gestisce ? (string) $p['email'] : '',
            'quando' => Prenotazioni::quando($p),
            'motivo' => (string) ($p['motivo'] ?? ''),
            'descrizione' => trim((string) ($p['descrizione'] ?? '')),
            'stato' => $t[0], 'classeStato' => $t[1], 'coloreStato' => $t[2],
            'nota' => trim((string) ($p['nota_gestore'] ?? '')),
            'inviata' => !empty($p['creata_il']) ? date('d/m/Y H:i', (int) strtotime((string) $p['creata_il'])) : '',
            'serie' => !empty($p['serie']) ? 1 : 0,
            'conducenti' => $conducenti,
            'campioni' => $contenuto['campioni'], 'servizi' => $contenuto['servizi'], 'tempo' => $contenuto['tempo'], 'quantita' => $contenuto['quantita'], 'risposte' => $contenuto['risposte'],
            'cronologiaHtml' => $this->parti->cronologiaHtml($utente, $p, 'prenotazione_risorsa.php', $this->servizio->cronologia($p), $parte, $erroriParte),
            'diarioUrl' => (int) ($p['risorsa_riga']['diario_attivo'] ?? 0) === 1 ? PaginaMezzo::url((string) $p['codice']) : '',
            'ruolo' => $this->servizio->puoDecidere($utente, $p) ? 'Stai guardando la prenotazione come chi la gestisce.' : ($gestisce ? 'Gestisci questa risorsa, ma l\'approvazione la fa un altro responsabile.' : ($this->servizio->eChiHaPrenotato($utente, $p) ? 'Questa è una tua prenotazione.' : 'Sei uno dei conducenti indicati in questa prenotazione.')),
            // R13: «Cosa puoi fare» dopo i dati: per primo Modifica (il modulo, chiuso), poi Approva, Rifiuta, Annulla
            'decisioneHtml' => Vista::rendi('pubblico/_decisione_prenotazione', ['modificaHtml' => $this->parti->modificaHtml($utente, $p, 'prenotazione_risorsa.php', $parte, $erroriParte),
                'pagina' => 'prenotazione_risorsa.php', 'codice' => (string) $p['codice'], 'azioni' => $moduli, 'campoCsrf' => $this->csrf->campo()]),
            'errore' => $errore,
            'indietro' => $indietro, 'testoIndietro' => $testoIndietro,
            'avvisoHtml' => $this->flash->html(),
            'temaHtml' => ui_tema_script(),
        ])), $codice);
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
