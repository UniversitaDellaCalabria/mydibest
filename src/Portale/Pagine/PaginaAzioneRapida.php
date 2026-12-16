<?php

declare(strict_types=1);

namespace App\Portale\Pagine;

use App\Assistenza\OperatoriAssistenza;
use App\Assistenza\ServizioAssistenza;
use App\Auth\Flash;
use App\Auth\Sessione;
use App\Auth\UtenteRepository;
use App\Core\Sito;
use App\Core\IndirizzoClient;
use App\Http\Pagina;
use App\Http\Richiesta;
use App\Http\Risposta;
use App\Iscritti\IscrittiRepository;
use App\Iscritti\Operatore;
use App\Iscritti\ServizioIscritti;
use App\Iscrizioni\AccessoPrenotazione;
use App\Portale\ContatoreDaFare;
use App\Risorse\RisorsaRepository;
use App\Risorse\ServizioSchedaPrenotazione;

/**
 * I pulsanti di «Fai subito» sotto le tessere di «Il mio lavoro» (azione_rapida.php): tre azioni soltanto, ognuna col suo permesso, ricontrollato qui
 * sulla riga scelta con le regole di sempre. Arrivano dal modulo solo l'azione e l'identificativo: tutto il resto si legge dal database. Il token CSRF
 * lo controlla il Nucleo; in «Entra come…» il POST lo ferma la guardia della simulazione. Risponde sempre con un 303 e un messaggio; chi chiede di una
 * cosa che non esiste o che non è sua riceve lo stesso messaggio, che non dice quale dei due.
 */
final class PaginaAzioneRapida implements Pagina
{
    public const AZIONI = ['approva_iscrizione', 'approva_risorsa', 'prendi_chat'];

    /** Il ritorno: «Il mio lavoro» nell'area personale, con il messaggio stampato lì (?lavoro=1). L'indirizzo non arriva mai dal modulo. */
    public const RITORNO = 'area_personale.php?lavoro=1#il-mio-lavoro';

    public const NON_TUA = 'Non è stato possibile: la richiesta non c\'è oppure non la puoi gestire tu.';
    public const GIA_GESTITA = 'Già gestita da un collega.';

    public function __construct(
        private readonly UtenteRepository $utenti,
        private readonly Sessione $sessione,
        private readonly Flash $flash,
        private readonly Sito $sito,
        private readonly IscrittiRepository $iscritti,
        private readonly AccessoPrenotazione $accesso,
        private readonly ServizioIscritti $servizioIscritti,
        private readonly RisorsaRepository $risorse,
        private readonly ServizioSchedaPrenotazione $scheda,
        private readonly ServizioAssistenza $assistenza,
        private readonly OperatoriAssistenza $operatori,
        private readonly ContatoreDaFare $daFare,
        private readonly IndirizzoClient $indirizzo,
    ) {
    }

    public function __invoke(Richiesta $r): Risposta
    {
        if (!$r->eUnPost()) {
            return Risposta::vai('area_personale.php');
        }
        $uid = (int) $this->sessione->leggi('utente_id');
        $utente = $uid > 0 ? $this->utenti->perId($uid) : null;
        if ($utente === null) {
            return Risposta::vai('saml_login.php?redirect=' . urlencode('area_personale.php'), 303);
        }
        $azione = $r->post('azione', '');
        $grezzo = $r->post('id', '');
        $id = is_string($grezzo) && ctype_digit($grezzo) ? (int) $grezzo : 0;
        if (!is_string($azione) || !in_array($azione, self::AZIONI, true)) {
            return $this->torna('Azione non riconosciuta.', 'danger');
        }
        if ($id <= 0) {
            return $this->torna(self::NON_TUA, 'danger');
        }

        return match ($azione) {
            'approva_iscrizione' => $this->iscrizione($utente, $id),
            'approva_risorsa' => $this->risorsa($utente, $id),
            default => $this->chat($utente, $id),
        };
    }

    /** @param array<string, mixed> $utente */
    private function iscrizione(array $utente, int $id): Risposta
    {
        // evento e area vengono dal database, mai dal modulo
        $p = $this->iscritti->prenotazioneConTurnoEvento($id);
        if ($p === null || !$this->accesso->staff($utente, $p)) {
            return $this->torna(self::NON_TUA, 'danger');
        }
        if (($p['stato'] ?? '') !== 'da_approvare') {
            return $this->giaGestita();
        }
        $pagina = 'admin/iscritti.php?p_id=' . (int) $p['pagina_id'] . '&f_cerca=' . urlencode((string) $p['codice_prenotazione']);
        if (!empty($p['evento_archiviato'])) {
            $this->flash->imposta('L\'attività è in archivio: l\'iscrizione si gestisce dalla pagina completa.', 'warning');

            return Risposta::vai($pagina . '&archivio=1');
        }
        if (($p['convenzione'] ?? '') === 'no') {
            $this->flash->imposta('Manca la convenzione della scuola: controlla e approva da qui.', 'warning');

            return Risposta::vai($pagina);
        }
        $operatore = new Operatore((int) $utente['id'], (string) ($utente['email'] ?? ''), (string) ($this->indirizzo->ip() ?? ''));
        if ($this->servizioIscritti->approva($id, $this->sito->urlBase(), $operatore)['esito'] === 'non_da_approvare') {
            // o è arrivato prima un collega, o il database non ha salvato
            return $this->iscritti->stato($id) === 'da_approvare' ? $this->torna('Non è stato possibile approvare: riprova tra poco.', 'danger') : $this->giaGestita();
        }

        return $this->fatto('✅ Iscrizione di ' . trim($p['nome'] . ' ' . $p['cognome']) . ' approvata.');
    }

    /** @param array<string, mixed> $utente */
    private function risorsa(array $utente, int $id): Risposta
    {
        $riga = $this->risorse->prenotazione($id);
        $p = $riga !== null ? $this->scheda->perCodice((string) $riga['codice']) : null;
        if ($p === null || !$this->scheda->puoDecidere($utente, $p)) {
            return $this->torna(self::NON_TUA, 'danger');
        }
        if (($p['stato'] ?? '') !== 'da_approvare') {
            return $this->giaGestita();
        }
        // solo questa data: la serie intera si approva dalla scheda
        [$errore] = $this->scheda->esegui($utente, (string) $p['codice'], 'approva', '', false, (string) ($this->indirizzo->ip() ?? ''));
        if ($errore !== null) {
            $adesso = $this->risorse->prenotazione($id);

            return ($adesso['stato'] ?? '') === 'da_approvare' ? $this->torna($errore, 'danger') : $this->giaGestita();
        }

        return $this->fatto('✅ Prenotazione di ' . trim($p['nome'] . ' ' . $p['cognome']) . ' approvata.');
    }

    /** @param array<string, mixed> $utente */
    private function chat(array $utente, int $id): Risposta
    {
        $c = $this->assistenza->perId($id);
        if ($c === null || !$this->operatori->eOperatore($utente) || !$this->assistenza->visibileA($c, $this->operatori->ufficiVisibili($utente))) {
            return $this->torna(self::NON_TUA, 'danger');
        }
        $nome = trim(trim((string) ($utente['nome'] ?? '')) . ' ' . trim((string) ($utente['cognome'] ?? ''))) ?: (string) ($utente['email'] ?? '');
        $apri = 'admin/assistenza.php?vista=mie&c=' . $id;
        if (!$this->assistenza->prendiSeNuova($c, ['id' => (int) $utente['id'], 'nome' => $nome])) {
            $ora = $this->assistenza->perId($id);
            if ((int) ($ora['operatore_id'] ?? 0) === (int) $utente['id'] && ($ora['stato'] ?? '') === 'assegnata') {
                return Risposta::vai($apri); // l'aveva già presa questa persona (doppio invio)
            }

            return ($ora['stato'] ?? '') === 'nuova' ? $this->torna('Non è stato possibile prendere la chat: riprova tra poco.', 'danger') : $this->giaGestita();
        }
        $this->daFare->azzera();

        return Risposta::vai($apri);
    }

    private function fatto(string $messaggio): Risposta
    {
        $this->daFare->azzera();

        return $this->torna($messaggio, 'success');
    }

    private function giaGestita(): Risposta
    {
        return $this->torna(self::GIA_GESTITA, 'warning');
    }

    private function torna(string $messaggio, string $tipo): Risposta
    {
        $this->flash->imposta($messaggio, $tipo);

        return Risposta::vai(self::RITORNO);
    }
}
