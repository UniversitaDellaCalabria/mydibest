<?php

declare(strict_types=1);

namespace App\Portale\Pagine;

use App\Auth\Sessione;
use App\Auth\UtenteRepository;
use App\Http\Pagina;
use App\Http\Richiesta;
use App\Http\Risposta;
use App\SosAule\Costanti;
use App\SosAule\SegnalazioniRepository;
use App\SosAule\ServizioSos;

/**
 * API dell'app Android: GET api/app/v1/sos/segnalazione?id=N[&auto=1] → lo stato di una segnalazione per chi l'ha inviata (o la segue), con la
 * barra dei passi e la cronologia di sos.php. `auto=1` è l'aggiornamento che l'app fa da sola: non tiene viva la sessione.
 */
final class PaginaAppSosSegnalazione implements Pagina
{
    public function __construct(
        private readonly Sessione $sessione,
        private readonly UtenteRepository $utenti,
        private readonly ServizioSos $servizio,
        private readonly SegnalazioniRepository $segnalazioni,
        private readonly PaginaSos $pagina,
    ) {
    }

    public function __invoke(Richiesta $r): Risposta
    {
        if ($r->metodo() !== 'GET') {
            return Risposta::json(['ok' => false, 'errore' => 'Azione non valida.'], 405);
        }
        $utente = $this->utente();
        if (!$utente) {
            return Risposta::json(['ok' => false, 'errore' => 'Non sei collegato.'], 401);
        }
        $id = (int) $r->query('id', 0);
        $s = $this->segnalazioni->perId($id);
        if ($s === null) {
            return Risposta::json(['ok' => false, 'errore' => 'La segnalazione non esiste.'], 404);
        }
        if ($this->servizio->ruoli($utente, $s) === []) {
            return Risposta::json(['ok' => false, 'errore' => 'Questa segnalazione la vede solo chi l\'ha inviata e chi la segue.'], 403);
        }
        // inc/ui.php serve a PaginaSos::datiStato (la barra dei passi in HTML, che qui non si usa)
        if (!function_exists('ui_passi')) {
            require_once dirname(__DIR__, 3) . '/inc/ui.php';
        }
        $d = $this->pagina->datiStato($s);
        $cronologia = $this->segnalazioni->cronologia($id);
        $passi = $this->pagina->passiDati($s, $cronologia);
        // chi se ne sta occupando: «Ci pensa X» quando è presa in carico, «X sta andando» quando è in corso (le parole della barra)
        $chi = '';
        foreach ($cronologia as $c) {
            if ((string) $c['a_stato'] === (string) $s['stato']) {
                $chi = PaginaSos::nome((string) $c['chi']);
            }
        }
        $arriva = match ((string) $s['stato']) {
            'presa' => $chi !== '' ? 'Ci pensa ' . $chi : '',
            'assegnata', 'in_corso' => (string) ($passi['passi'][$passi['qui']]['nota'] ?? ''),
            default => '',
        };

        return Risposta::json([
            'ok' => true,
            'id' => $id,
            'chiave' => $d['stato'],
            'stato' => Costanti::etichetta($d['stato']),
            'arriva' => $arriva,
            'tono' => $d['tono'],
            'titolo' => $d['titolo'],
            'riga' => $d['riga'],
            'passi' => array_map(static fn (array $p): array => ['titolo' => $p['titolo'], 'nota' => $p['nota'], 'stato' => $p['stato'] ?? ''], $passi['passi']),
            'qui' => $passi['qui'],
            'cronologia' => $d['cronologia'],
            'aperta' => $d['aperta'],
            'foto' => $d['foto'],
            'link' => PaginaSos::url('', $id),
        ]);
    }

    /** @return array<string, mixed>|null */
    private function utente(): ?array
    {
        $id = (int) $this->sessione->leggi('utente_id');

        return $id > 0 ? $this->utenti->perId($id) : null;
    }
}
