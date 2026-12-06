<?php

declare(strict_types=1);

namespace App\Portale\Pagine;

use App\Auth\Csrf;
use App\Auth\Flash;
use App\Core\IndirizzoClient;
use App\Didattica\HtmlCampi;
use App\Http\Richiesta;
use App\Http\Vista;
use App\Infrastructure\Audit\AuditLog;
use App\Pubblicazioni\LimitiCaricamento;
use App\Risorse\AllegatiRichieste;
use App\Risorse\ServizioCampiRisorsa;
use App\Risorse\ServizioMessaggiPrenotazione;
use App\Risorse\ServizioModificaPrenotazione;
use App\Risorse\ServizioRisorse;
use App\Risorse\ServizioServiziRisorsa;

/**
 * Le due parti della scheda di una prenotazione che stanno uguali nella scheda delle prenotazioni a orario (PaginaPrenotazioneRisorsa) e in quella dei mezzi (PaginaMezzo) (R10):
 * il modulo con cui chi gestisce MODIFICA la prenotazione e la cronologia con i messaggi tra chi ha prenotato e chi gestisce. Qui si leggono i POST `modifica` e `messaggio`
 * (le regole stanno nei servizi, che ricontrollano tutto: nascondere un modulo non basta) e si compongono i due pezzi di HTML per la vista della scheda.
 * Dopo un errore le pagine riaprono la scheda con quello che era scritto: lo ricordano i valori ritornati da esegui().
 */
final class PartiSchedaPrenotazione
{
    public const AZIONI = ['modifica', 'messaggio'];

    public function __construct(
        private readonly ServizioModificaPrenotazione $modifica,
        private readonly ServizioMessaggiPrenotazione $messaggi,
        private readonly ServizioServiziRisorsa $servizi,
        private readonly ServizioCampiRisorsa $campi,
        private readonly HtmlCampi $htmlCampi,
        private readonly Csrf $csrf,
        private readonly Flash $flash,
        private readonly AuditLog $registro,
        private readonly IndirizzoClient $indirizzo,
    ) {
    }

    /**
     * Esegue `modifica` o `messaggio` per l'utente. Ritorna [errori, scritto]: errori vuoto = fatto (con l'avviso in Flash), altrimenti `scritto` è quello che era scritto, per
     * riaprire il modulo giusto con gli stessi valori.
     *
     * @param array<string, mixed> $utente
     * @return array{0: list<string>, 1: array<string, mixed>}
     */
    public function esegui(Richiesta $r, array $utente, string $codice, string $azione): array
    {
        $ip = (string) ($this->indirizzo->ip() ?? '');
        if ($azione === 'modifica') {
            $post = $r->datiModulo();
            $errori = $this->modifica->modifica($utente, $codice, $post, $ip);
            if ($errori === []) {
                $this->flash->imposta('Prenotazione modificata: abbiamo avvisato chi l\'ha fatta.', 'success');
            }

            return [$errori, ['azione' => 'modifica', 'post' => $post]];
        }
        $testo = (string) $r->post('testo', '');
        $errore = $this->messaggi->scrivi($utente, $codice, $testo, AllegatiRichieste::elenco($r->file('allegato')));
        if ($errore === null) {
            $this->registro->registra((int) $utente['id'], 'Prenotazione risorsa: messaggio', ['Codice' => $codice], $ip);
            $this->flash->imposta('Messaggio inviato.', 'success');
        }

        return [$errore === null ? [] : [$errore], ['azione' => 'messaggio', 'testo' => $testo]];
    }

    /**
     * Il modulo di modifica (vuoto se chi guarda non può modificare).
     *
     * @param array<string, mixed> $utente
     * @param array<string, mixed> $p prenotazione con risorsa_riga
     * @param array<string, mixed> $scritto il risultato di esegui() dopo un errore, altrimenti []
     * @param list<string> $errori
     */
    public function modificaHtml(array $utente, array $p, string $pagina, array $scritto = [], array $errori = []): string
    {
        if (!$this->modifica->puoModificare($utente, $p)) {
            return '';
        }
        $r = (array) $p['risorsa_riga'];
        $dopoErrore = ($scritto['azione'] ?? '') === 'modifica';
        $post = $dopoErrore ? (array) $scritto['post'] : [];
        $val = $this->modifica->valori($p, $r);
        $periodo = (string) ($r['modalita'] ?? 'orario') === 'periodo';
        $str = static fn (string $k, string $def): string => $dopoErrore && isset($post[$k]) && is_scalar($post[$k]) ? (string) $post[$k] : $def;

        // Servizi e analisi (e numero di campioni): le voci di adesso, o quelle appena scritte dopo un errore
        $serviziHtml = '';
        $conScelte = $this->servizi->attivi($r) !== [] || ServizioServiziRisorsa::chiedeCampioni($r);
        if ($conScelte) {
            $base = $dopoErrore ? $post : ServizioServiziRisorsa::postDaScelte($this->servizi->dellaPrenotazione((int) $p['id']));
            $serviziHtml = Vista::rendi('pubblico/_servizi_scelta', [
                'righe' => $this->servizi->righeModulo($r, $base),
                'mostraCampioni' => ServizioServiziRisorsa::chiedeCampioni($r) ? 1 : 0,
                'valCampioni' => $str('numero_campioni', $val['campioni']),
            ]);
        }

        // Risposte ai campi della risorsa
        $campiHtml = '';
        $definiti = $this->campi->campi($r);
        if ($definiti !== []) {
            $salvate = json_decode((string) ($p['risposte_json'] ?? ''), true);
            $iniziali = $dopoErrore ? [] : $this->htmlCampi->valoriIniziali($definiti, is_array($salvate) ? $salvate : []);
            $campiHtml = $this->htmlCampi->datalist($definiti);
            foreach ($definiti as $c) {
                $campiHtml .= $this->htmlCampi->campo($c, $dopoErrore ? $this->htmlCampi->valoriPostCampo($c, $post) : ($iniziali[$c['nome']] ?? ''), false, true);
            }
        }

        return Vista::rendi('pubblico/_modifica_prenotazione', [
            'pagina' => $pagina,
            'codice' => (string) $p['codice'],
            'periodo' => $periodo ? 1 : 0,
            'valGiorno' => $str('giorno', $val['giorno']),
            'valOra' => $str('ora', $val['ora']),
            'valSlot' => $str('slot', (string) $val['slot']),
            'maxSlot' => max(1, (int) ($r['max_slot'] ?? 1)),
            'minutiSlot' => max(5, (int) ($r['durata_slot'] ?? 60)),
            'valInizio' => $str('inizio', $val['inizio']),
            'valFine' => $str('fine', $val['fine']),
            'chiedeMotivo' => (int) ($r['chiede_motivo'] ?? 0) === 1 ? 1 : 0,
            'valMotivo' => $str('motivo', $val['motivo']),
            'chiedeDescrizione' => ServizioRisorse::chiedeDescrizioneEAllegati($r) ? 1 : 0,
            'valDescrizione' => $str('descrizione', $val['descrizione']),
            'serviziHtml' => $serviziHtml,
            'campiHtml' => $campiHtml,
            'valNota' => $str('nota', ''),
            'errori' => $dopoErrore ? $errori : [],
            'aperto' => $dopoErrore ? 1 : 0,
            'campoCsrf' => $this->csrf->campo(),
        ]);
    }

    /**
     * La cronologia con i messaggi e, se chi guarda può scrivere, la casella per scrivere all'altra parte.
     *
     * @param array<string, mixed> $utente
     * @param array<string, mixed> $p prenotazione
     * @param list<array<string, mixed>> $cronologia ServizioSchedaPrenotazione::cronologia
     * @param array<string, mixed> $scritto il risultato di esegui() dopo un errore, altrimenti []
     * @param list<string> $errori
     */
    public function cronologiaHtml(array $utente, array $p, string $pagina, array $cronologia, array $scritto = [], array $errori = []): string
    {
        $ruolo = $this->messaggi->ruolo($utente, $p);
        $dopoErrore = ($scritto['azione'] ?? '') === 'messaggio';

        return Vista::rendi('pubblico/_cronologia_prenotazione', [
            'pagina' => $pagina,
            'codice' => (string) $p['codice'],
            'cronologia' => $cronologia,
            'puoScrivere' => $this->messaggi->puoScrivere($utente, $p) ? 1 : 0,
            'siLegge' => $ruolo === null ? 1 : 0,
            'scriviA' => $ruolo === ServizioMessaggiPrenotazione::GESTORE ? 'Scrivi a chi ha prenotato' : 'Scrivi a chi gestisce la risorsa',
            'valTesto' => $dopoErrore ? (string) ($scritto['testo'] ?? '') : '',
            'errore' => $dopoErrore ? implode(' ', $errori) : '',
            'accept' => AllegatiRichieste::accept(),
            'estensioni' => AllegatiRichieste::estensioni(),
            'maxFile' => LimitiCaricamento::dalServer(AllegatiRichieste::MAX_ALLA_CREAZIONE)->fileMaxInParole(),
            'campoCsrf' => $this->csrf->campo(),
        ]);
    }
}
