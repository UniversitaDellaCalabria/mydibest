<?php

declare(strict_types=1);

namespace App\Portale\Pagine;

use App\Auth\Sessione;
use App\Auth\UtenteRepository;
use App\Http\Pagina;
use App\Http\Richiesta;
use App\Http\Risposta;
use App\SosAule\CodaInterventi;
use App\SosAule\Costanti;
use App\SosAule\ImpostazioniSos;
use App\SosAule\PersoneSos;
use App\SosAule\SegnalazioniRepository;
use App\SosAule\TipiRepository;

/**
 * API dell'app Android per chi interviene (referenti, riserva, studenti in servizio), come sos_interventi.php:
 *  - GET api/app/v1/sos/interventi[?id=N][&auto=1] → {ok, sottotitolo, da_fare, in_corso, chiuse, scelta}: le card delle schede (CodaInterventi) con i
 *    pulsanti ammessi, calcolati da PaginaSosInterventi::card; con `id` anche quella segnalazione con la cronologia;
 *  - POST api/app/v1/sos/interventi (id, azione, studente, esito, nota, a_chi, minuti) → {ok, messaggio} o {ok: false, errore}: il pulsante
 *    (AzioniIntervento, gli stessi passaggi e avvisi della pagina). Il token CSRF lo controlla il Nucleo.
 * Chi vede cosa è deciso come nella pagina.
 */
final class PaginaAppSosInterventi implements Pagina
{
    public function __construct(
        private readonly Sessione $sessione,
        private readonly UtenteRepository $utenti,
        private readonly CodaInterventi $coda,
        private readonly SegnalazioniRepository $segnalazioni,
        private readonly PersoneSos $persone,
        private readonly TipiRepository $tipi,
        private readonly ImpostazioniSos $impostazioni,
        private readonly PaginaSosInterventi $pagina,
        private readonly \App\SosAule\AzioniIntervento $azioni,
    ) {
    }

    public function __invoke(Richiesta $r): Risposta
    {
        if ($r->metodo() !== 'GET' && !$r->eUnPost()) {
            return Risposta::json(['ok' => false, 'errore' => 'Azione non valida.'], 405);
        }
        $utente = $this->utente();
        if (!$utente) {
            return Risposta::json(['ok' => false, 'errore' => 'Non sei collegato.'], 401);
        }
        if (!$this->coda->ammesso($utente)) {
            return Risposta::json(['ok' => false, 'errore' => 'Questa pagina è per chi interviene in aula: referenti, responsabili di riserva e studenti in servizio.'], 403);
        }
        $id = max(0, (int) ($r->eUnPost() ? $r->post('id', 0) : $r->query('id', 0)));
        $selezionata = $id > 0 ? $this->segnalazioni->perId($id) : null;
        if (($id > 0 || $r->eUnPost()) && $selezionata === null) {
            return Risposta::json(['ok' => false, 'errore' => 'La segnalazione non esiste.'], 404);
        }
        $studente = $this->persone->studenteDi($utente) !== null;
        // lo studente arrivato tardi passa: ServizioSos gli risponde chi l'ha già presa
        if ($selezionata !== null && $this->pagina->ruoli($utente, $selezionata) === [] && !($r->eUnPost() && $studente)) {
            return Risposta::json(['ok' => false, 'errore' => $studente && !$this->persone->eReferente($utente)
                ? 'Questa segnalazione l\'ha già presa qualcun altro, oppure non è più affidata a te: non serve che tu vada.'
                : 'Non puoi vedere questa segnalazione: non è di un\'aula che segui e non è affidata a te (forse è stata ripresa o passata a un altro).'], 403);
        }
        if ($r->eUnPost()) {
            $esito = $this->azioni->esegui($utente, $selezionata, $r->datiModulo());

            return Risposta::json($esito->riuscito ? ['ok' => true, 'messaggio' => $esito->messaggio] : ['ok' => false, 'errore' => $esito->messaggio]);
        }

        $schede = $this->coda->schede($utente);
        if (!$this->impostazioni->aperto() && $selezionata === null && $schede['da_fare'] === [] && $schede['in_corso'] === []) {
            return Risposta::json(['ok' => false, 'errore' => 'Il servizio SOS aule non è attivo.']);
        }
        $studenti = $this->persone->studentiAttiviOggi();
        $esiti = $this->tipi->elenco(TipiRepository::ESITI);
        $card = fn (array $s, bool $aperta): array => self::card($this->pagina->card($utente, $s, $aperta, $studenti, $esiti));
        $aule = $this->persone->auleDelReferente($utente);

        return Risposta::json([
            'ok' => true,
            'sottotitolo' => $aule === null ? 'Le segnalazioni di tutte le aule.' : ($aule !== [] ? 'Le segnalazioni delle tue aule.' : 'Le richieste che nessuno ha ancora preso e gli interventi affidati a te.'),
            'da_fare' => array_map(static fn (array $s): array => $card($s, false), $schede['da_fare']),
            'in_corso' => array_map(static fn (array $s): array => $card($s, false), $schede['in_corso']),
            'chiuse' => array_map(static fn (array $s): array => $card($s, false), $schede['chiuse']),
            'scelta' => $selezionata === null ? null : $card($selezionata, true),
            'solo_studente' => $studente && !$this->persone->eReferente($utente),
        ]);
    }

    /**
     * La card della pagina, senza quello che è HTML, con i pulsanti come elenco.
     *
     * @param array<string, mixed> $c PaginaSosInterventi::card
     * @return array<string, mixed>
     */
    private static function card(array $c): array
    {
        $pulsanti = [];
        $metti = static function (string $azione, string $testo, string $chiede = '', string $conferma = '') use (&$pulsanti): void {
            $pulsanti[] = ['azione' => $azione, 'testo' => $testo, 'chiede' => $chiede, 'conferma' => $conferma];
        };
        // lo stesso ordine della pagina (viste/pubblico/_sos_card.php)
        if ($c['ciPensoIo']) {
            $metti('ci_penso_io', 'Ci penso io');
        }
        if ($c['staAndando']) {
            $metti('sto_andando', 'Sto andando');
        }
        if ($c['risoltoStudente']) {
            $metti('risolta', 'Risolto', 'minuti');
        }
        if ($c['nonRisolto']) {
            $metti('non_risolta', 'Non risolto', 'esito');
        }
        if ($c['risolta']) {
            $metti('risolta', 'Risolta', '', 'Segni la segnalazione come risolta? Chi l\'ha inviata viene avvisato.');
        }
        if ($c['prendi'] !== '') {
            $metti((string) $c['prendiAzione'], (string) $c['prendi'], '', (string) $c['confermaPrendi']);
        }
        if ($c['affida'] !== '') {
            $metti('affida', (string) $c['affida'], 'studente', (string) $c['confermaAffida']);
        }
        if ($c['inoltra']) {
            $metti('inoltra', 'La inoltro a…', 'a_chi');
        }
        if ($c['chiudi']) {
            $metti('chiudi', 'Chiudo senza soluzione', 'nota');
        }
        $testi = ['aula', 'edificio', 'urgenza', 'daQuanto', 'stato', 'colore', 'tipo', 'descrizione', 'foto', 'docente', 'telefono', 'codice', 'ora',
            'nonRisoltaTitolo', 'nonRisoltaTesto', 'inMano', 'nessunoStudente'];
        $out = ['id' => (int) $c['id'], 'ferma' => (bool) $c['ferma']];
        foreach ($testi as $k) {
            $out[$k] = (string) $c[$k];
        }

        return $out + [
            'aggiunti' => $c['aggiunti'],
            'cronologia' => $c['cronologia'],
            'studenti' => $c['studenti'],
            'esiti' => array_map(static fn (array $e): array => ['id' => (int) $e['id'], 'nome' => (string) $e['nome']], $c['esiti']),
            'pulsanti' => $pulsanti,
        ];
    }

    /** @return array<string, mixed>|null */
    private function utente(): ?array
    {
        $id = (int) $this->sessione->leggi('utente_id');

        return $id > 0 ? $this->utenti->perId($id) : null;
    }
}
