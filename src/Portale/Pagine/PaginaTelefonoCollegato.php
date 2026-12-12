<?php

declare(strict_types=1);

namespace App\Portale\Pagine;

use App\Auth\Flash;
use App\Auth\Passkey\ServizioPasskey;
use App\Auth\Passkey\TelefoniCollegati;
use App\Auth\Sessione;
use App\Auth\UtenteRepository;
use App\Core\IndirizzoClient;
use App\Http\Pagina;
use App\Http\Richiesta;
use App\Http\Risposta;

/**
 * collega_telefono.php: quello che fa chi è entrato con «Resta collegato su questo telefono». Attivare (la striscia dell'area personale e il
 * profilo, con assets/js/passkey.js: risposte JSON) e «Scollega» / «Scollega tutti» (i moduli del profilo: si torna al profilo).
 */
final class PaginaTelefonoCollegato implements Pagina
{
    private const PROFILO = 'profilo.php#telefoni';

    public function __construct(
        private readonly ServizioPasskey $passkey,
        private readonly TelefoniCollegati $telefoni,
        private readonly UtenteRepository $utenti,
        private readonly Sessione $sessione,
        private readonly Flash $flash,
        private readonly IndirizzoClient $indirizzo,
    ) {
    }

    public function __invoke(Richiesta $r): Risposta
    {
        if (!$r->eUnPost()) {
            return Risposta::vai(self::PROFILO);
        }
        $utente = $this->utenti->perId((int) $this->sessione->leggi('utente_id'));
        if ($utente === null) {
            return Risposta::json(['ok' => false, 'errore' => 'Sessione scaduta: ricarica la pagina.'], 401);
        }
        $id = (int) $utente['id'];
        // in visione («Entra come…») non si prepara, non si collega e non si scollega niente: il telefono è dell'amministratore
        if ($this->telefoni->inSimulazione()) {
            return Risposta::json(['ok' => false, 'errore' => 'Durante «Entra come…» non si collega nessun telefono.'], 403);
        }

        switch ((string) $r->post('azione', '')) {
            case 'prepara':
                return Risposta::json(['ok' => true, 'opzioni' => $this->passkey->opzioniCreazione($utente)]);
            case 'attiva':
                return self::esito($this->passkey->attiva($utente, self::risposta($r), (string) $this->indirizzo->ip(), self::agente($r)));
            case 'prepara_riuso':
                $opzioni = $this->passkey->opzioniRiuso($id);

                return Risposta::json($opzioni === null ? ['ok' => false, 'errore' => ServizioPasskey::MESSAGGIO_NON_RIUSCITA] : ['ok' => true, 'opzioni' => $opzioni]);
            case 'riusa':
                return self::esito($this->passkey->riusa($utente, self::risposta($r), (string) $this->indirizzo->ip(), self::agente($r)));
            case 'scollega':
                $this->messaggio($this->telefoni->scollega($id, (int) $r->post('id', 0)), 'Telefono scollegato.');

                return Risposta::vai(self::PROFILO);
            case 'scollega_tutti':
                $this->messaggio($this->telefoni->scollegaTutti($id), 'Tutti i telefoni sono scollegati.');

                return Risposta::vai(self::PROFILO);
            default:
                return Risposta::json(['ok' => false, 'errore' => 'Azione non valida.'], 400);
        }
    }

    private function messaggio(bool $riuscito, string $testo): void
    {
        $this->flash->imposta($riuscito ? $testo : 'Non è stato possibile scollegare.', $riuscito ? 'success' : 'danger');
    }

    private static function esito(?string $errore): Risposta
    {
        return Risposta::json($errore === null ? ['ok' => true] : ['ok' => false, 'errore' => $errore]);
    }

    /** @return array<array-key, mixed> quello che il telefono ha risposto, mandato dalla pagina come JSON */
    private static function risposta(Richiesta $r): array
    {
        $dati = json_decode((string) $r->post('risposta', ''), true);

        return is_array($dati) ? $dati : [];
    }

    /** L'intestazione User-Agent, con davanti il modello detto dal telefono (Chrome nasconde quello vero nell'intestazione). */
    private static function agente(Richiesta $r): string
    {
        $modello = trim(mb_substr((string) preg_replace('/[\[\]\x00-\x1f]/', '', (string) $r->post('modello', '')), 0, 60));

        return ($modello !== '' ? "[$modello] " : '') . (string) $r->intestazione('user-agent');
    }
}
