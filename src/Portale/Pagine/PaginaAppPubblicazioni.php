<?php

declare(strict_types=1);

namespace App\Portale\Pagine;

use App\Auth\Sessione;
use App\Auth\UtenteRepository;
use App\Http\Pagina;
use App\Http\Richiesta;
use App\Http\Risposta;
use App\Pubblicazioni\ApprovazionePubblicazioni;
use App\Pubblicazioni\ConfigurazioneCampi;
use App\Pubblicazioni\CorrezionePubblicazione;
use App\Pubblicazioni\Costanti;
use App\Pubblicazioni\DecisionePubblicazione;
use App\Pubblicazioni\ImpostazioniPubblicazioni;
use App\Pubblicazioni\PubblicazioniRepository;
use App\Pubblicazioni\RiepilogoRichiesta;
use App\Pubblicazioni\ServizioPubblicazioni;
use App\Pubblicazioni\VistaRichiesta;

/**
 * API dell'app Android per le richieste di pubblicazione:
 *  - GET api/app/v1/pubblicazioni → {ok, puo_approvare, da_approvare, decise, mie, nuova, chiusa, email_ufficio}: le proprie richieste (come nella tessera
 *    dell'area personale) e, per chi approva, quelle che deve decidere adesso (come approva_pubblicazioni.php);
 *  - GET api/app/v1/pubblicazioni?id=N → {ok, …}: la scheda di chi approva (o di chi la riceve per conoscenza, senza pulsanti), con i file da aprire e i passaggi;
 *  - POST api/app/v1/pubblicazioni (id, azione = approva | respingi, fase, motivo, versione) → {ok, messaggio} o {ok: false, errore}: gli stessi
 *    passaggi, email e file Excel della pagina (DecisionePubblicazione). Il token CSRF lo controlla il Nucleo.
 * Scrivere una richiesta nuova e correggere i testi restano nelle pagine del portale.
 */
final class PaginaAppPubblicazioni implements Pagina
{
    /** I campi che nella scheda dell'app non sono righe di testo ma file da aprire. */
    private const FILE = ['locandina' => 'Locandina', 'social' => 'Copertina per i social', 'immagine' => 'Immagine', 'allegato' => 'Allegato'];
    private const RIGHE_DEI_FILE = ['locandina' => 'locandina', 'social_copertina' => 'social', 'immagini' => 'immagine', 'allegati' => 'allegato'];

    public function __construct(
        private readonly Sessione $sessione,
        private readonly UtenteRepository $utenti,
        private readonly ApprovazionePubblicazioni $approvazione,
        private readonly CorrezionePubblicazione $correzione,
        private readonly DecisionePubblicazione $decisione,
        private readonly PubblicazioniRepository $repo,
        private readonly ServizioPubblicazioni $servizio,
        private readonly ImpostazioniPubblicazioni $impostazioni,
        private readonly ConfigurazioneCampi $config,
        private readonly PaginaApprovaPubblicazioni $pagina,
    ) {
    }

    public function __invoke(Richiesta $r): Risposta
    {
        if ($r->metodo() !== 'GET' && !$r->eUnPost()) {
            return Risposta::json(['ok' => false, 'errore' => 'Azione non valida.'], 405);
        }
        $uid = (int) $this->sessione->leggi('utente_id');
        $utente = $uid > 0 ? $this->utenti->perId($uid) : null;
        if (!$utente) {
            return Risposta::json(['ok' => false, 'errore' => 'Non sei collegato.'], 401);
        }
        $id = max(0, (int) ($r->eUnPost() ? $r->post('id', 0) : $r->query('id', 0)));
        if (!$r->eUnPost() && $id === 0) {
            return $this->elenco($utente);
        }

        // la scheda è di chi approva e di chi è informato all'invio, la decisione solo di chi approva, con le regole di approva_pubblicazioni.php
        if (!($r->eUnPost() ? $this->approvazione->puoApprovare($utente) : $this->approvazione->puoLeggere($utente))) {
            return Risposta::json(['ok' => false, 'errore' => 'Questa parte è riservata a chi approva le richieste di pubblicazione.'], 403);
        }
        $p = $id > 0 ? $this->repo->perId($id) : null;
        if ($p === null) {
            return Risposta::json(['ok' => false, 'errore' => 'Questa richiesta non esiste più.'], 404);
        }
        if (!$this->servizio->puoVedere($utente, $p)) {
            return Risposta::json(['ok' => false, 'errore' => 'Questa richiesta non è tra quelle che puoi vedere: è rivolta a persone per cui non sei tra gli informati.'], 403);
        }

        return $r->eUnPost() ? $this->decidi($r, $utente, $id) : $this->scheda($utente, $p);
    }

    /** @param array<string, mixed> $utente */
    private function elenco(array $utente): Risposta
    {
        $approva = $this->approvazione->puoApprovare($utente);
        $elenco = $approva ? $this->pagina->elencoDati($utente) : ['da' => [], 'decise' => []];
        $mie = [];
        foreach ($this->repo->delUtente((int) $utente['id']) as $p) {
            $mie[] = [
                'id' => (int) $p['id'],
                'titolo' => trim((string) $p['titolo']) !== '' ? (string) $p['titolo'] : 'Senza titolo',
                'data_evento' => RiepilogoRichiesta::data((string) $p['data_evento']),
            ] + ServizioPubblicazioni::perChiHaInviato($p);
        }
        $aperta = $this->impostazioni->aperta();

        return Risposta::json([
            'ok' => true,
            'puo_approvare' => $approva,
            'da_approvare' => array_map(static fn (array $x): array => [
                'id' => $x['id'], 'titolo' => $x['titolo'], 'richiedente' => $x['richiedente'], 'data_evento' => $x['dataEvento'], 'inviata' => $x['inviata'],
                'passaggio' => $x['passaggio'], 'azione' => $x['azione'], 'locandina' => $x['locandina'],
            ], $elenco['da']),
            'decise' => array_map(static fn (array $x): array => [
                'id' => $x['id'], 'titolo' => $x['titolo'], 'richiedente' => $x['richiedente'], 'approvata' => $x['approvata'], 'chi' => $x['chi'],
                'quando' => $x['quando'], 'motivo' => $x['motivo'],
            ], $elenco['decise']),
            'mie' => $mie,
            'nuova' => $aperta && $this->servizio->puoInviare($utente),
            'chiusa' => $aperta ? '' : $this->impostazioni->messaggioChiusa(),
            'email_ufficio' => Costanti::EMAIL_PREDEFINITA,
        ]);
    }

    /**
     * @param array<string, mixed> $utente
     * @param array<string, mixed> $p
     */
    private function scheda(array $utente, array $p): Risposta
    {
        $id = (int) $p['id'];
        $s = $this->pagina->situazione($utente, $p, false);
        $allegati = $this->repo->allegati($id);

        $tipi = array_column($allegati, 'tipo');
        $righe = [];
        foreach (VistaRichiesta::righeConChiave($p, $allegati, '', $this->config) as [$chiave, $etichetta, $valore]) {
            // i file si aprono dal loro elenco; la riga resta solo se spiega perché il file non c'è
            if (isset(self::RIGHE_DEI_FILE[$chiave]) && in_array(self::RIGHE_DEI_FILE[$chiave], $tipi, true)) {
                continue;
            }
            $righe[] = ['etichetta' => $etichetta, 'html' => $valore];   // HTML già pulito da VistaRichiesta, lo stesso della pagina
        }
        $file = [];
        foreach (self::FILE as $tipo => $nome) {
            foreach ($allegati as $a) {
                if (($a['tipo'] ?? '') === $tipo) {
                    $file[] = [
                        'etichetta' => $nome, 'nome' => (string) $a['nome_originale'], 'dimensione' => RiepilogoRichiesta::dimensione((int) ($a['dimensione'] ?? 0)),
                        'url' => 'allegato_pubblicazione.php?p=' . $id . '&a=' . (int) $a['id'],
                        'immagine' => preg_match('/\.(jpe?g|png)$/i', (string) $a['nome_originale']) === 1,
                    ];
                }
            }
        }
        $rivisti = $this->pagina->testiRivisti($id);

        return Risposta::json([
            'ok' => true,
            'id' => $id,
            'titolo' => (string) $p['titolo'],
            'richiedente' => (string) $p['richiedente'],
            'inviata' => date('d/m/Y \a\l\l\e H:i', (int) strtotime((string) $p['inviata_il'])),
            'messaggio' => self::messaggio($s),
            'tocca_a_te' => $s['puoDecidere'],
            'passi' => $this->pagina->passiDati($p),
            'rivisti' => $rivisti === [] ? null : $rivisti,
            'righe' => $righe,
            'file' => $file,
            'puo_decidere' => $s['puoDecidere'],
            'puo_correggere' => $s['puoCorreggere'],
            'fase' => $s['fase'],
            // chi controlla approva quello che ha letto: se intanto un altro corregge, non passa
            'versione' => $s['puoCorreggere'] ? $this->correzione->versione($p) : '',
            'approva' => $s['etichettaApprova'],
            'conferma_approva' => $s['confermaApprova'],
            'conferma_respingi' => 'Respingere la richiesta «' . $p['titolo'] . '»? Il motivo che hai scritto arriva a chi l\'ha inviata.',
            'dopo' => $s['puoDecidere'] ? $s['dopoApprova'] : '',
            'max_motivo' => Costanti::MAX_MOTIVO,
            'link' => PaginaApprovaPubblicazioni::url($id),
        ]);
    }

    /** La riga in alto della pagina: cosa c'è da fare, o chi ha già deciso. @param array<string, mixed> $s PaginaApprovaPubblicazioni::situazione */
    private static function messaggio(array $s): string
    {
        if ($s['decisa']) {
            $come = $s['decisaApprovata'] ? 'approvata' : 'respinta';
            $testo = $s['decisaDaMe']
                ? 'L\'hai ' . $come . ' tu il ' . $s['decisaIl'] . '.'
                : 'Questa richiesta è già stata ' . $come . ' da ' . $s['decisaDa'] . ' il ' . $s['decisaIl'] . '. Non devi fare niente.';

            return $s['decisaMotivo'] !== '' ? $testo . "\nMotivo: " . $s['decisaMotivo'] : $testo;
        }
        if (!$s['attesa']) {
            return 'Questa richiesta non è in attesa di approvazione (è «' . $s['statoTesto'] . '»). Non devi fare niente.';
        }
        if ($s['perConoscenza']) {
            return 'La ricevi per conoscenza (la richiesta è «' . $s['statoTesto'] . '»). Non devi fare niente.';
        }
        if (!$s['puoDecidere']) {
            return 'Adesso non tocca a te (la richiesta è «' . $s['statoTesto'] . '»). Non devi fare niente.';
        }

        return 'Tocca a te. ' . ($s['puoCorreggere'] ? 'Controlla i testi, correggili se serve, poi approva.' : 'Leggi la richiesta, poi approva o respingi.');
    }

    /** @param array<string, mixed> $utente */
    private function decidi(Richiesta $r, array $utente, int $id): Risposta
    {
        $azione = (string) $r->post('azione', '');
        if ($azione !== 'approva' && $azione !== 'respingi') {
            return Risposta::json(['ok' => false, 'errore' => 'Azione non valida.'], 422);
        }
        $esito = $this->decisione->esegui($id, $utente, $azione === 'respingi', (string) $r->post('motivo', ''), (string) $r->post('fase', ''), (string) $r->post('versione', ''));

        return Risposta::json($esito->riuscito ? ['ok' => true, 'messaggio' => $esito->messaggio] : ['ok' => false, 'errore' => $esito->messaggio]);
    }
}
