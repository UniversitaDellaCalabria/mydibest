<?php

declare(strict_types=1);

namespace App\Portale\Pagine;

use App\Auth\Sessione;
use App\Auth\UtenteRepository;
use App\Http\Pagina;
use App\Http\Richiesta;
use App\Http\Risposta;
use App\SosAule\ImpostazioniSos;
use App\SosAule\InvioSos;
use App\SosAule\ServizioSos;

/**
 * API dell'app Android: POST api/app/v1/sos/invia (multipart: aula_id, tipo_id, urgenza, descrizione, telefono, avvisato, foto) →
 * {ok, id} oppure {ok: false, errore, errori, doppione}. Stessi controlli e stesse frasi di sos.php (InvioSos, ServizioSos); il token CSRF lo
 * controlla il Nucleo. `avvisato` = l'aula per cui si è già letto che c'è una segnalazione aperta («Invia comunque»).
 */
final class PaginaAppSosInvio implements Pagina
{
    public function __construct(
        private readonly Sessione $sessione,
        private readonly UtenteRepository $utenti,
        private readonly ServizioSos $servizio,
        private readonly ImpostazioniSos $impostazioni,
        private readonly InvioSos $invio,
    ) {
    }

    public function __invoke(Richiesta $r): Risposta
    {
        if (!$r->eUnPost()) {
            return Risposta::json(['ok' => false, 'errore' => 'Azione non valida.'], 405);
        }
        $utente = $this->utente();
        if (!$utente) {
            return Risposta::json(['ok' => false, 'errore' => 'Non sei collegato.'], 401);
        }
        if (!$this->impostazioni->aperto()) {
            return Risposta::json(['ok' => false, 'errore' => 'Il servizio SOS aule non è attivo.']);
        }
        if (!$this->servizio->puoInviare($utente)) {
            return Risposta::json(['ok' => false, 'errore' => 'Il tuo profilo non può inviare segnalazioni SOS.'], 403);
        }
        $foto = $r->file('foto');
        $esito = $this->invio->invia($utente, $r->datiModulo(), $foto === null ? [] : ['foto' => $foto]);
        if ($esito['stato'] === 'inviata') {
            return Risposta::json(['ok' => true, 'id' => $esito['id'], 'messaggio' => $esito['messaggio']]);
        }

        return Risposta::json(['ok' => false, 'errore' => $esito['messaggio'], 'errori' => (object) $esito['errori'], 'doppione' => $esito['stato'] === 'doppione']);
    }

    /** @return array<string, mixed>|null */
    private function utente(): ?array
    {
        $id = (int) $this->sessione->leggi('utente_id');

        return $id > 0 ? $this->utenti->perId($id) : null;
    }
}
