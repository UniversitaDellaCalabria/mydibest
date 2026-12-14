<?php

declare(strict_types=1);

namespace App\Portale\Pagine;

use App\Auth\Sessione;
use App\Auth\UtenteRepository;
use App\Core\Sito;
use App\Http\Pagina;
use App\Http\Richiesta;
use App\Http\Risposta;
use App\Portale\AvvisiRicevuti;

/**
 * API dell'app Android: l'elenco «Notifiche».
 *  - GET api/app/v1/notifiche → {ok, non_lette, avvisi: [{id, categoria, titolo, testo, link, quando (secondi Unix), letta}]}: le ultime 50, dalla più nuova
 *    (in ordine di tempo come nel telefono: le non lette le distingue l'app, così l'elenco non si rimescola a ogni tocco);
 *  - POST azione=letta&id=N | azione=tutte → {ok, non_lette}. Il token CSRF lo controlla il Nucleo.
 * Ognuno vede e segna solo le sue. I link verso il portale sono relativi alla sua cartella.
 */
final class PaginaAppNotifiche implements Pagina
{
    public function __construct(
        private readonly Sessione $sessione,
        private readonly UtenteRepository $utenti,
        private readonly AvvisiRicevuti $avvisi,
        private readonly Sito $sito,
    ) {
    }

    public function __invoke(Richiesta $r): Risposta
    {
        if ($r->metodo() !== 'GET' && !$r->eUnPost()) {
            return Risposta::json(['ok' => false, 'errore' => 'Azione non valida.'], 405);
        }
        $id = (int) $this->sessione->leggi('utente_id');
        if ($id <= 0 || !$this->utenti->perId($id)) {
            return Risposta::json(['ok' => false, 'errore' => 'Non sei collegato.'], 401);
        }

        return $r->eUnPost() ? $this->segna($r, $id) : $this->elenco($id);
    }

    private function elenco(int $utenteId): Risposta
    {
        $radice = rtrim($this->sito->urlBase(), '/') . '/';

        return Risposta::json([
            'ok' => true,
            'non_lette' => $this->avvisi->nonLetti($utenteId),
            'avvisi' => array_map(static fn (array $a): array => [
                'id' => (int) $a['id'],
                'categoria' => (string) $a['categoria'],
                'titolo' => (string) $a['titolo'],
                'testo' => (string) $a['testo'],
                'link' => str_starts_with((string) $a['link'], $radice) ? substr((string) $a['link'], strlen($radice)) : (string) $a['link'],
                'quando' => (int) strtotime((string) $a['creato_il']),
                'letta' => $a['letto_il'] !== null,
            ], $this->avvisi->ultimi($utenteId)),
        ]);
    }

    private function segna(Richiesta $r, int $utenteId): Risposta
    {
        $azione = (string) $r->post('azione', '');
        if ($azione === 'tutte') {
            $this->avvisi->segnaTutti($utenteId);
        } elseif ($azione !== 'letta') {
            return Risposta::json(['ok' => false, 'errore' => 'Azione non valida.'], 400);
        } elseif (!$this->avvisi->segnaLetto($utenteId, (int) $r->post('id', 0))) {
            return Risposta::json(['ok' => false, 'errore' => 'Avviso non trovato.'], 404);
        }

        return Risposta::json(['ok' => true, 'non_lette' => $this->avvisi->nonLetti($utenteId)]);
    }
}
