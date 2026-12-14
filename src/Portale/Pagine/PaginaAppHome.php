<?php

declare(strict_types=1);

namespace App\Portale\Pagine;

use App\Auth\Sessione;
use App\Auth\UtenteRepository;
use App\Core\Orologio;
use App\Eventi\Turni;
use App\Http\Pagina;
use App\Http\Richiesta;
use App\Http\Risposta;
use App\Iscrizioni\AreaPersonaleRepository;
use App\Iscrizioni\ServizioAreaPersonale;
use App\Iscrizioni\StatoIscrizione;
use App\Portale\ContatoreDaFare;
use App\Portale\DaFarePersona;
use App\Portale\ProssimaCosa;
use App\Risorse\Prenotazioni;
use App\Uffici\Direzione;

/**
 * API dell'app Android: la «Home» nativa (GET api/app/v1/home, JSON). È l'area personale in breve, per la persona della sessione: saluto, «il prossimo
 * passo», le cose da fare, i prossimi eventi e le prossime prenotazioni di risorse. I dati vengono dagli stessi servizi dell'area personale
 * (DaFarePersona, ServizioAreaPersonale, AreaPersonaleRepository): chi vede cosa lo decidono loro. I link sono quelli del sito, relativi alla sua cartella:
 * l'app li apre nella WebView.
 */
final class PaginaAppHome implements Pagina
{
    /** Quante cose da fare, e quanti eventi e prenotazioni, stanno nella Home: il resto è sul sito. */
    public const COSE_DA_FARE = 5;
    public const PROSSIMI = 3;

    public function __construct(
        private readonly Sessione $sessione,
        private readonly UtenteRepository $utenti,
        private readonly DaFarePersona $daFare,
        private readonly ContatoreDaFare $contatore,
        private readonly ServizioAreaPersonale $iscrizioni,
        private readonly AreaPersonaleRepository $area,
        private readonly Direzione $direzione,
        private readonly Orologio $orologio,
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

        $adesso = $this->orologio->adesso();
        $oggi = $adesso->format('Y-m-d');
        $this->direzione->memorizzaLetture();

        $gruppi = $this->daFare->gruppi($utente);
        $totale = DaFarePersona::totale($gruppi);
        $this->contatore->ricorda($id, $totale, $adesso->getTimestamp());
        $passo = ProssimaCosa::tessera($gruppi, $oggi);

        return Risposta::json([
            'ok' => true,
            'nome' => trim((string) ($utente['nome'] ?? '')),
            'prossimo_passo' => $passo === null ? null : self::cosa($passo['testo'], $passo['dettaglio'], $passo['link'], $passo['gruppo'], $passo['scadenza']),
            'da_fare' => [
                'totale' => $totale,
                'voci' => array_map(
                    static fn (array $x): array => self::cosa((string) $x['testo'], (string) $x['dettaglio'], (string) $x['link'], (string) $x['_gruppo'], DaFarePersona::scadenzaDi($x, $oggi)),
                    array_slice(ProssimaCosa::inOrdine($gruppi), 0, self::COSE_DA_FARE),
                ),
            ],
            'eventi' => $this->eventi($id, (string) UtenteRepository::emailVerificata($utente), $oggi),
            'risorse' => $this->risorse($id, $adesso->getTimestamp()),
            'link_area' => 'area_personale.php',
        ]);
    }

    /**
     * @param array{testo: string, urgente: bool}|null $scadenza
     * @return array{titolo: string, sottotitolo: string, link: string, gruppo: string, scadenza: array{testo: string, urgente: bool}|null}
     */
    private static function cosa(string $titolo, string $sottotitolo, string $link, string $gruppo, ?array $scadenza): array
    {
        return ['titolo' => $titolo, 'sottotitolo' => $sottotitolo, 'link' => $link, 'gruppo' => $gruppo, 'scadenza' => $scadenza];
    }

    /**
     * I prossimi eventi a cui la persona è iscritta, dal più vicino (quelli senza data in fondo).
     *
     * @return list<array{id: int, titolo: string, sottotitolo: string, quando: string, stato: string, link: string}>
     */
    private function eventi(int $id, string $email, string $oggi): array
    {
        $vive = array_values(array_filter(
            $this->iscrizioni->prenotazioni($id, $email)['attive'],
            static fn (array $p): bool => !in_array((string) ($p['stato'] ?? ''), StatoIscrizione::CHIUSI, true)
                // un turno senza data non «scade» mai: se il progetto è già finito non è un prossimo evento
                && (!empty($p['data_turno']) || empty($p['progetto_fine']) || (string) $p['progetto_fine'] >= $oggi),
        ));
        $quandoPerOrdine = static fn (array $p): string => (string) (($p['data_turno'] ?? '') ?: (($p['data_inizio'] ?? '') ?: '9999-12-31')) . ' ' . (string) ($p['orario_inizio'] ?? '');
        usort($vive, static fn (array $a, array $b): int => $quandoPerOrdine($a) <=> $quandoPerOrdine($b));

        return array_map(static fn (array $p): array => [
            'id' => (int) $p['id'],
            'titolo' => (string) $p['evento_titolo'],
            'sottotitolo' => implode(' · ', array_filter([(string) ($p['pagina_titolo'] ?? ''), (string) ($p['nome_turno'] ?? '')])),
            'quando' => self::quandoEvento($p),
            'stato' => self::statoEvento($p),
            'link' => ($p['stato'] ?? '') === 'richiesta_conferma' ? 'miei_eventi.php?conferma_posto=' . (int) $p['id'] : 'miei_eventi.php#prenotazione-' . (int) $p['id'],
        ], array_slice($vive, 0, self::PROSSIMI));
    }

    /** «14/12/2026 · 09:00–11:00», «dal … al …» o «data da definire». @param array<string, mixed> $p */
    public static function quandoEvento(array $p): string
    {
        $data = static fn (string $d): string => date('d/m/Y', (int) strtotime($d));
        if (!empty($p['data_turno'])) {
            return implode(' · ', array_filter([$data((string) $p['data_turno']), Turni::orario($p)]));
        }
        if (!empty($p['data_inizio']) && !empty($p['progetto_fine'])) {
            return 'dal ' . $data((string) $p['data_inizio']) . ' al ' . $data((string) $p['progetto_fine']);
        }

        return 'data da definire';
    }

    /** Le stesse parole di «I miei eventi»; vuoto per una prenotazione confermata. */
    private static function statoEvento(array $p): string
    {
        return match ((string) ($p['stato'] ?? '')) {
            'in_attesa' => 'Lista d\'attesa',
            'richiesta_conferma' => 'Posto disponibile: conferma',
            'da_approvare' => ($p['convenzione'] ?? '') === 'no' ? 'In attesa della convenzione' : 'In valutazione',
            default => '',
        };
    }

    /**
     * Le prossime aule, laboratori, mezzi e appuntamenti (anche quelli in corso). I mezzi finiti e non riconsegnati stanno già tra le cose da fare.
     *
     * @return list<array{titolo: string, sottotitolo: string, quando: string, stato: string, link: string}>
     */
    private function risorse(int $id, int $adesso): array
    {
        $future = array_values(array_filter($this->area->risorsePrenotate($id), static fn (array $p): bool => strtotime((string) $p['fine']) >= $adesso));

        return array_map(static fn (array $p): array => [
            'titolo' => (string) $p['risorsa_nome'],
            'sottotitolo' => implode(' · ', array_filter([(string) ($p['area_titolo'] ?? ''), (string) ($p['luogo'] ?? '')])),
            'quando' => Prenotazioni::quando($p),
            'stato' => $p['stato'] === 'da_approvare' ? 'In attesa di approvazione' : '',
            // la scheda di un mezzo porta da sola a ritiro e riconsegna
            'link' => 'prenotazione_risorsa.php?c=' . urlencode((string) $p['codice']),
        ], array_slice($future, 0, self::PROSSIMI));
    }
}
