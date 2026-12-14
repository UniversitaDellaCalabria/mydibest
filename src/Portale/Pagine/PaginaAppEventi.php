<?php

declare(strict_types=1);

namespace App\Portale\Pagine;

use App\Auth\Sessione;
use App\Auth\UtenteRepository;
use App\Core\Orologio;
use App\Core\Sito;
use App\Http\Pagina;
use App\Http\Richiesta;
use App\Http\Risposta;
use App\Iscrizioni\AttestatoPrenotazione;
use App\Iscrizioni\ServizioAreaPersonale;
use App\Iscrizioni\ServizioCheckin;
use App\Iscrizioni\StatoIscrizione;

/**
 * API dell'app Android: «I miei eventi» (GET api/app/v1/eventi). Gli eventi a cui la persona è iscritta, con gli stessi dati di miei_eventi.php
 * (ServizioAreaPersonale): i prossimi dal più vicino e i passati degli ultimi 12 mesi dal più recente. Annullate, rifiutate e scadute non sono
 * iscrizioni e non ci sono. Ognuno vede solo i suoi.
 *
 * `qr` è quello che sta nel QR della ricevuta (ServizioCheckin::linkBiglietto) e c'è solo per le prenotazioni confermate, le uniche che il
 * check-in accetta. `scade` (secondi Unix, 0 = senza data) dice all'app quando cancellare il dato che tiene per la modalità senza rete.
 */
final class PaginaAppEventi implements Pagina
{
    public const MESI_PASSATI = 12;

    public function __construct(
        private readonly Sessione $sessione,
        private readonly UtenteRepository $utenti,
        private readonly ServizioAreaPersonale $iscrizioni,
        private readonly AttestatoPrenotazione $attestati,
        private readonly Orologio $orologio,
        private readonly Sito $sito,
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

        $oggi = $this->orologio->adesso()->format('Y-m-d');
        $daAllora = $this->orologio->adesso()->modify('-' . self::MESI_PASSATI . ' months')->format('Y-m-d');
        $lista = $this->iscrizioni->prenotazioni($id, (string) UtenteRepository::emailVerificata($utente));
        $vive = static fn (array $righe): array => array_values(array_filter($righe, static fn (array $p): bool => !in_array((string) ($p['stato'] ?? ''), StatoIscrizione::CHIUSI, true)));
        // un turno senza data non «scade» mai: se il progetto è già finito sta tra i passati
        $finito = static fn (array $p): bool => empty($p['data_turno']) && !empty($p['progetto_fine']) && (string) $p['progetto_fine'] < $oggi;
        $giorno = static fn (array $p): string => (string) (($p['data_turno'] ?? '') ?: ($p['progetto_fine'] ?? ''));

        $prossimi = array_values(array_filter($vive($lista['attive']), static fn (array $p): bool => !$finito($p)));
        $passati = array_values(array_filter(
            [...$vive($lista['passate']), ...array_filter($vive($lista['attive']), $finito)],
            static fn (array $p): bool => $giorno($p) >= $daAllora,
        ));
        $ordine = static fn (array $p): string => (string) (($p['data_turno'] ?? '') ?: (($p['data_inizio'] ?? '') ?: '9999-12-31')) . ' ' . (string) ($p['orario_inizio'] ?? '');
        usort($prossimi, static fn (array $a, array $b): int => $ordine($a) <=> $ordine($b));
        usort($passati, static fn (array $a, array $b): int => $ordine($b) <=> $ordine($a));

        return Risposta::json([
            'ok' => true,
            'prossimi' => array_map(fn (array $p): array => $this->evento($p, true), $prossimi),
            'passati' => array_map(fn (array $p): array => $this->evento($p, false), $passati),
            'link_prenota' => 'agenda.php',
        ]);
    }

    /**
     * @param array<string, mixed> $p una riga di AreaPersonaleRepository::dellUtente
     * @return array<string, mixed>
     */
    private function evento(array $p, bool $prossimo): array
    {
        $stato = StatoIscrizione::di($p);
        // evento ad accesso libero: chi c'era ha una presenza, non un biglietto
        $biglietto = (int) ($p['richiede_prenotazione'] ?? 1) === 1;
        $attestato = $this->attestati->disponibile($p);
        $fine = !empty($p['data_turno'])
            ? (int) strtotime($p['data_turno'] . ' ' . (!empty($p['orario_fine']) ? (string) $p['orario_fine'] : '23:59:59'))
            : (!empty($p['progetto_fine']) ? (int) strtotime($p['progetto_fine'] . ' 23:59:59') : 0);

        return [
            'id' => (int) $p['id'],
            'titolo' => (string) $p['evento_titolo'],
            'area' => (string) ($p['pagina_titolo'] ?? ''),
            'turno' => (string) ($p['nome_turno'] ?? ''),
            'quando' => PaginaAppHome::quandoEvento($p),
            'luogo' => (string) ($p['evento_luogo'] ?? ''),
            'stato' => $stato['testo'],
            'confermata' => $stato['tono'] === 'ok',
            'presente' => (int) ($p['presente'] ?? 0) === 1,
            'codice' => $biglietto ? (string) $p['codice_prenotazione'] : '',
            'qr' => $prossimo && $biglietto && ($p['stato'] ?? '') === 'confermata'
                ? ServizioCheckin::linkBiglietto($this->sito->urlBase(), (string) $p['codice_prenotazione']) : null,
            'attestato' => $attestato === null ? null : ['titolo' => $attestato['di_classe'] ? 'Attestati degli studenti' : 'Scarica l\'attestato', 'link' => $attestato['link']],
            'annullabile' => $prossimo && ServizioAreaPersonale::annullabile($p),
            'link' => ($p['stato'] ?? '') === 'richiesta_conferma' ? 'miei_eventi.php?conferma_posto=' . (int) $p['id']
                : 'miei_eventi.php' . ($prossimo ? '#prenotazione-' . (int) $p['id'] : ''),
            'scade' => $fine,
        ];
    }
}
