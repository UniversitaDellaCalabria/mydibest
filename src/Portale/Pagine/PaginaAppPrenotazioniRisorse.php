<?php

declare(strict_types=1);

namespace App\Portale\Pagine;

use App\Auth\Sessione;
use App\Auth\UtenteRepository;
use App\Core\Orologio;
use App\Http\Pagina;
use App\Http\Richiesta;
use App\Http\Risposta;
use App\Iscrizioni\AreaPersonaleRepository;
use App\Portale\RisorsePerApp;
use App\Risorse\Prenotazioni;
use App\Risorse\ServizioPrenotaDaModulo;
use App\Risorse\ServizioRisorse;

/**
 * API dell'app Android: le prenotazioni di aule, laboratori e mezzi.
 *  - GET api/app/v1/risorse/prenotazioni → {ok, prenotazioni}: le sue, future o in corso (quelle dell'area personale; i mezzi finiti e non
 *    riconsegnati stanno tra le «cose da fare», come nella Home);
 *  - POST azione=prenota (risorsa, inizio, n_slot, motivo) o azione=annulla (id) → {ok, messaggio} oppure {ok: false, errore}: le frasi sono
 *    quelle del portale. La prenotazione passa da ServizioPrenotaDaModulo (email e avvisi compresi), l'annullo da ServizioRisorse. Il token
 *    CSRF lo controlla il Nucleo.
 */
final class PaginaAppPrenotazioniRisorse implements Pagina
{
    public function __construct(
        private readonly Sessione $sessione,
        private readonly UtenteRepository $utenti,
        private readonly AreaPersonaleRepository $area,
        private readonly RisorsePerApp $perApp,
        private readonly ServizioPrenotaDaModulo $prenota,
        private readonly ServizioRisorse $servizio,
        private readonly Orologio $orologio,
    ) {
    }

    public function __invoke(Richiesta $r): Risposta
    {
        if ($r->metodo() !== 'GET' && !$r->eUnPost()) {
            return Risposta::json(['ok' => false, 'errore' => 'Azione non valida.'], 405);
        }
        $id = (int) $this->sessione->leggi('utente_id');
        $utente = $id > 0 ? $this->utenti->perId($id) : null;
        if (!$utente) {
            return Risposta::json(['ok' => false, 'errore' => 'Non sei collegato.'], 401);
        }

        return $r->eUnPost() ? $this->azione($r, $utente) : $this->elenco($id);
    }

    private function elenco(int $utenteId): Risposta
    {
        $adesso = $this->orologio->adesso()->getTimestamp();

        return Risposta::json(['ok' => true, 'prenotazioni' => array_map(static fn (array $p): array => [
            'id' => (int) $p['id'],
            'risorsa' => (string) $p['risorsa_nome'],
            'area' => (string) ($p['area_titolo'] ?? ''),
            'luogo' => (string) ($p['luogo'] ?? ''),
            'quando' => Prenotazioni::quando($p),
            'motivo' => (string) ($p['motivo'] ?? ''),
            'stato' => $p['stato'] === 'da_approvare' ? 'In attesa di approvazione' : 'Confermata',
            'annullabile' => (int) strtotime((string) $p['inizio']) > $adesso,
            'link' => 'prenotazione_risorsa.php?c=' . urlencode((string) $p['codice']),
        ], array_values(array_filter($this->area->risorsePrenotate($utenteId), static fn (array $p): bool => (int) strtotime((string) $p['fine']) >= $adesso)))]);
    }

    /** @param array<string, mixed> $utente */
    private function azione(Richiesta $r, array $utente): Risposta
    {
        if ($r->post('azione') === 'annulla') {
            return $this->servizio->annullaDallUtente((int) $r->post('id', 0), (int) $utente['id'])
                ? Risposta::json(['ok' => true, 'messaggio' => 'Prenotazione annullata.'])
                : Risposta::json(['ok' => false, 'errore' => 'Non è stato possibile annullare la prenotazione.']);
        }
        if ($r->post('azione') !== 'prenota') {
            return Risposta::json(['ok' => false, 'errore' => 'Azione non valida.'], 400);
        }
        $risorsa = $this->perApp->prenotabile($utente, (int) $r->post('risorsa', 0));
        if ($risorsa === null) {
            return Risposta::json(['ok' => false, 'errore' => 'Risorsa non trovata.'], 404);
        }
        if ($this->perApp->motivoSito($risorsa) !== null) {
            return Risposta::json(['ok' => false, 'errore' => 'Questa risorsa si prenota dalla sua pagina del sito.'], 400);
        }
        // solo i campi che l'app chiede: ripetizione, quantità e file restano alla pagina del sito
        $esito = $this->prenota->invia($utente, $risorsa, (int) $risorsa['pagina_id'], [
            'inizio' => (string) $r->post('inizio', ''),
            'n_slot' => (string) $r->post('n_slot', '1'),
            'motivo' => (string) $r->post('motivo', ''),
        ]);

        return Risposta::json($esito['riuscita'] ? ['ok' => true, 'messaggio' => $esito['messaggio']] : ['ok' => false, 'errore' => $esito['messaggio']]);
    }
}
