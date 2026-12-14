<?php

declare(strict_types=1);

namespace App\Portale\Pagine;

use App\Auth\Sessione;
use App\Auth\UtenteRepository;
use App\Http\Pagina;
use App\Http\Richiesta;
use App\Http\Risposta;
use App\Portale\RisorsePerApp;
use App\Risorse\RisorsaRepository;
use App\Risorse\ServizioRisorse;

/**
 * API dell'app Android: GET api/app/v1/risorse/disponibilita?risorsa=N&giorno=AAAA-MM-GG → {ok, chiuso, slot: [{inizio, dalle, alle, stato, fascia}]}.
 * Gli slot sono quelli del calendario del portale (ServizioRisorse::slot). Non dice mai chi ha prenotato.
 */
final class PaginaAppDisponibilita implements Pagina
{
    public function __construct(
        private readonly Sessione $sessione,
        private readonly UtenteRepository $utenti,
        private readonly RisorsePerApp $perApp,
        private readonly ServizioRisorse $servizio,
        private readonly RisorsaRepository $risorse,
    ) {
    }

    public function __invoke(Richiesta $r): Risposta
    {
        if ($r->metodo() !== 'GET') {
            return Risposta::json(['ok' => false, 'errore' => 'Azione non valida.'], 405);
        }
        $id = (int) $this->sessione->leggi('utente_id');
        $utente = $id > 0 ? $this->utenti->perId($id) : null;
        if (!$utente) {
            return Risposta::json(['ok' => false, 'errore' => 'Non sei collegato.'], 401);
        }
        $risorsa = $this->perApp->prenotabile($utente, (int) $r->query('risorsa', 0));
        if ($risorsa === null) {
            return Risposta::json(['ok' => false, 'errore' => 'Risorsa non trovata.'], 404);
        }
        $giorno = (string) $r->query('giorno', '');
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $giorno, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return Risposta::json(['ok' => false, 'errore' => 'Giorno non valido.'], 400);
        }
        // un mezzo «dal… al…» e un laboratorio a richiesta non hanno slot
        $slot = $this->perApp->motivoSito($risorsa) === null ? $this->servizio->slot($risorsa, $giorno) : [];

        return Risposta::json([
            'ok' => true,
            'chiuso' => $slot !== [] && $slot[0]['stato'] === 'chiuso' ? (string) $this->risorse->chiusura((int) $risorsa['id'], (int) $risorsa['pagina_id'], $giorno) : '',
            'slot' => array_map(static fn (array $s): array => [
                'inizio' => $s['inizio'],
                'dalle' => substr($s['inizio'], 11, 5),
                'alle' => substr($s['fine'], 11, 5),
                'stato' => $s['stato'],
                'fascia' => $s['fascia'],
            ], $slot),
        ]);
    }
}
