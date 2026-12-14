<?php

declare(strict_types=1);

namespace App\Portale;

use App\Core\Orologio;
use App\Risorse\AreePrenotabili;
use App\Risorse\RisorsaRepository;
use App\Risorse\ServizioCampiRisorsa;
use App\Risorse\ServizioContatoriRisorse;
use App\Risorse\ServizioRisorse;
use App\Risorse\ServizioServiziRisorsa;

/**
 * Che cosa una persona può prenotare dall'app, con le regole del portale: le aree visibili (quelle nascoste solo a chi le gestisce,
 * AreePrenotabili), le risorse attive e quelle che può prenotare (ServizioRisorse::puoPrenotare). Nell'app si prenota solo quello che si fa con
 * giorno, orario e un titolo: il resto (mezzi «dal… al…», laboratori a richiesta, campi in più, servizi, quantità, diario di bordo) si fa nella
 * pagina del portale.
 */
final class RisorsePerApp
{
    public function __construct(
        private readonly AreePrenotabili $aree,
        private readonly RisorsaRepository $risorse,
        private readonly ServizioRisorse $servizio,
        private readonly ServizioCampiRisorsa $campi,
        private readonly ServizioServiziRisorsa $servizi,
        private readonly ServizioContatoriRisorse $contatori,
        private readonly Orologio $orologio,
    ) {
    }

    /**
     * I gruppi (laboratori, aule, auto, altro) con le loro aree e risorse prenotabili da questa persona.
     *
     * @param array<string, mixed> $utente
     * @return list<array{chiave: string, titolo: string, aree: list<array{id: int, titolo: string, risorse: list<array<string, mixed>>}>}>
     */
    public function gruppi(array $utente): array
    {
        $out = [];
        foreach ($this->aree->perTipo($utente) as $g) {
            $aree = [];
            foreach ($g['aree'] as $a) {
                $righe = [];
                foreach ($this->risorse->attiveDellArea($a['id']) as $r) {
                    if (AreePrenotabili::gruppoDi((string) $r['tipo']) === $g['chiave'] && $this->servizio->puoPrenotare($r, $utente)) {
                        $righe[] = $this->scheda($r, (string) $a['slug']);
                    }
                }
                if ($righe !== []) {
                    $aree[] = ['id' => $a['id'], 'titolo' => $a['titolo'], 'risorse' => $righe];
                }
            }
            if ($aree !== []) {
                $out[] = ['chiave' => $g['chiave'], 'titolo' => $g['titolo'], 'aree' => $aree];
            }
        }

        return $out;
    }

    /**
     * La risorsa, se questa persona la può prenotare; null se non esiste, è spenta, è in un'area che non vede o non è abilitata.
     *
     * @param array<string, mixed> $utente
     * @return array<string, mixed>|null
     */
    public function prenotabile(array $utente, int $id): ?array
    {
        $r = $this->risorse->perId($id);
        if ($r === null || !(int) $r['attiva'] || !$this->servizio->puoPrenotare($r, $utente)) {
            return null;
        }
        foreach ($this->aree->perTipo($utente) as $g) {
            if (in_array((int) $r['pagina_id'], array_column($g['aree'], 'id'), true)) {
                return $r;
            }
        }

        return null;
    }

    /** Perché la prenotazione si fa sul sito; null se si fa nell'app. @param array<string, mixed> $r */
    public function motivoSito(array $r): ?string
    {
        $modalita = (string) ($r['modalita'] ?? 'orario');

        return match (true) {
            $modalita === 'periodo' => 'Si prenota dal giorno e ora di inizio a quelli di fine.',
            $modalita === 'richiesta' => 'Questo laboratorio lavora su richiesta.',
            (int) ($r['diario_attivo'] ?? 0) === 1 => 'Ha il diario di bordo e i conducenti.',
            $this->campi->campi($r) !== [] => 'La prenotazione chiede altri dati.',
            $this->servizi->attivi($r) !== [] || ServizioServiziRisorsa::chiedeCampioni($r) => 'Si scelgono servizi, analisi o campioni.',
            $this->contatori->elenco((int) $r['id']) !== [] => 'Si indica anche una quantità.',
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    private function scheda(array $r, string $slug): array
    {
        $motivo = $this->motivoSito($r);
        $oggi = $this->orologio->adesso();

        return [
            'id' => (int) $r['id'],
            'nome' => (string) $r['nome'],
            'luogo' => (string) ($r['luogo'] ?? ''),
            'capienza' => (int) ($r['capienza'] ?? 0),
            'descrizione' => trim((string) ($r['descrizione'] ?? '')),
            'nativa' => $motivo === null,
            'perche_sito' => (string) $motivo,
            'link' => rawurlencode($slug) . '.php?risorsa=' . (int) $r['id'],
            'approvazione' => (int) $r['approvazione'] === 1,
            'chiede_motivo' => (int) $r['chiede_motivo'] === 1,
            'etichetta_motivo' => ($r['tipo'] ?? '') === 'laboratorio' ? 'Titolo' : 'Motivo',
            'max_slot' => max(1, (int) $r['max_slot']),
            'ripetizione' => (int) ($r['ripetizione'] ?? 0) === 1,
            // i giorni della settimana con un orario di apertura (1 = lunedì) e l'intervallo prenotabile: servono al calendario
            'giorni' => array_keys(array_filter($this->risorse->orariEffettivi($r))),
            'dal' => $oggi->format('Y-m-d'),
            'al' => $oggi->modify('+' . max(1, (int) $r['max_giorni']) . ' days')->format('Y-m-d'),
        ];
    }
}
