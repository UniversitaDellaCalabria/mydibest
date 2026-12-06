<?php

declare(strict_types=1);

namespace App\Risorse;

use App\Core\Database;

/**
 * Tutto l'SQL dei servizi e delle analisi dei laboratori (R8): risorse_servizi (l'elenco di una risorsa) e risorse_servizi_scelti (le scelte di una
 * prenotazione o di una richiesta, con il nome copiato). Nessuna regola qui: le valida ServizioServiziRisorsa.
 */
final class ServiziRisorsaRepository
{
    public function __construct(private Database $db)
    {
    }

    /** @return list<array<string, mixed>> i servizi della risorsa nell'ordine in cui si mostrano (solo gli attivi con $soloAttivi) */
    public function elenco(int $risorsaId, bool $soloAttivi = false): array
    {
        return $this->db->righe('SELECT * FROM risorse_servizi WHERE risorsa_id = ?' . ($soloAttivi ? ' AND attivo = 1' : '') . ' ORDER BY ordine, id', [$risorsaId]);
    }

    public function quanti(int $risorsaId, bool $soloAttivi = false): int
    {
        return (int) $this->db->valore('SELECT COUNT(*) FROM risorse_servizi WHERE risorsa_id = ?' . ($soloAttivi ? ' AND attivo = 1' : ''), [$risorsaId]);
    }

    /**
     * Sostituisce l'elenco di una risorsa con le righe date, nell'ordine dato. Le righe con un id della risorsa si aggiornano (le scelte già fatte
     * restano agganciate), le altre si inseriscono, quelle che non ci sono più si tolgono (le loro scelte restano, con il nome copiato e senza
     * servizio_id). Tutto in una transazione.
     *
     * @param list<array{id: int, nome: string, descrizione: string, quantita_max: ?int, giorni_stimati: ?int, attivo: int}> $righe
     */
    public function sostituisci(int $risorsaId, array $righe): void
    {
        $this->db->transazione(function (Database $db) use ($risorsaId, $righe): void {
            $esistenti = array_map(static fn (array $r): int => (int) $r['id'], $db->righe('SELECT id FROM risorse_servizi WHERE risorsa_id = ?', [$risorsaId]));
            $tenuti = [];
            foreach ($righe as $ordine => $r) {
                $id = (int) $r['id'];
                if ($id > 0 && in_array($id, $esistenti, true)) {
                    $db->esegui(
                        'UPDATE risorse_servizi SET nome = ?, descrizione = ?, quantita_max = ?, giorni_stimati = ?, ordine = ?, attivo = ? WHERE id = ? AND risorsa_id = ?',
                        [$r['nome'], $r['descrizione'], $r['quantita_max'], $r['giorni_stimati'], $ordine, (int) $r['attivo'], $id, $risorsaId]
                    );
                    $tenuti[] = $id;
                } else {
                    $tenuti[] = $db->inserisci(
                        'INSERT INTO risorse_servizi (risorsa_id, nome, descrizione, quantita_max, giorni_stimati, ordine, attivo) VALUES (?, ?, ?, ?, ?, ?, ?)',
                        [$risorsaId, $r['nome'], $r['descrizione'], $r['quantita_max'], $r['giorni_stimati'], $ordine, (int) $r['attivo']]
                    );
                }
            }
            foreach (array_diff($esistenti, $tenuti) as $id) {
                $db->esegui('UPDATE risorse_servizi_scelti SET servizio_id = NULL WHERE servizio_id = ?', [$id]);
                $db->esegui('DELETE FROM risorse_servizi WHERE id = ? AND risorsa_id = ?', [$id, $risorsaId]);
            }
        });
    }

    /** La risorsa chiede (o no) il numero di campioni nelle prenotazioni a orario. */
    public function impostaChiedeCampioni(int $risorsaId, bool $chiede): void
    {
        $this->db->esegui('UPDATE risorse SET chiede_campioni = ? WHERE id = ?', [$chiede ? 1 : 0, $risorsaId]);
    }

    /**
     * Scrive le scelte di una prenotazione (o di una richiesta), sostituendo quelle che c'erano.
     *
     * @param list<array{servizio_id: ?int, nome: string, quantita: int, giorni: ?int}> $scelte
     */
    public function salvaScelte(?int $prenotazioneId, ?int $richiestaId, array $scelte): void
    {
        $this->db->transazione(function (Database $db) use ($prenotazioneId, $richiestaId, $scelte): void {
            if ($prenotazioneId !== null) {
                $db->esegui('DELETE FROM risorse_servizi_scelti WHERE prenotazione_id = ?', [$prenotazioneId]);
            }
            if ($richiestaId !== null) {
                $db->esegui('DELETE FROM risorse_servizi_scelti WHERE richiesta_id = ?', [$richiestaId]);
            }
            foreach ($scelte as $s) {
                $db->esegui(
                    'INSERT INTO risorse_servizi_scelti (prenotazione_id, richiesta_id, servizio_id, nome, quantita, giorni_stimati) VALUES (?, ?, ?, ?, ?, ?)',
                    [$prenotazioneId, $richiestaId, $s['servizio_id'], $s['nome'], $s['quantita'], $s['giorni']]
                );
            }
        });
    }

    /** @return list<array{servizio_id: ?int, nome: string, quantita: int, giorni: ?int}> le scelte di una prenotazione */
    public function scelteDellaPrenotazione(int $prenotazioneId): array
    {
        return $this->scelte('prenotazione_id', [$prenotazioneId])[$prenotazioneId] ?? [];
    }

    /** @return list<array{servizio_id: ?int, nome: string, quantita: int, giorni: ?int}> le scelte di una richiesta */
    public function scelteDellaRichiesta(int $richiestaId): array
    {
        return $this->scelte('richiesta_id', [$richiestaId])[$richiestaId] ?? [];
    }

    /**
     * Le scelte di molte prenotazioni in una lettura sola (elenchi ed export).
     *
     * @param list<int> $ids
     * @return array<int, list<array{servizio_id: ?int, nome: string, quantita: int, giorni: ?int}>> prenotazione => scelte
     */
    public function scelteDelleP(array $ids): array
    {
        return $this->scelte('prenotazione_id', $ids);
    }

    /**
     * Le scelte di molte richieste in una lettura sola.
     *
     * @param list<int> $ids
     * @return array<int, list<array{servizio_id: ?int, nome: string, quantita: int, giorni: ?int}>> richiesta => scelte
     */
    public function scelteDelleR(array $ids): array
    {
        return $this->scelte('richiesta_id', $ids);
    }

    /**
     * @param 'prenotazione_id'|'richiesta_id' $colonna
     * @param list<int> $ids
     * @return array<int, list<array{servizio_id: ?int, nome: string, quantita: int, giorni: ?int}>>
     */
    private function scelte(string $colonna, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0)));
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (array_chunk($ids, 500) as $gruppo) {
            $righe = $this->db->righe(
                "SELECT * FROM risorse_servizi_scelti WHERE $colonna IN (" . implode(',', array_fill(0, count($gruppo), '?')) . ') ORDER BY id',
                $gruppo
            );
            foreach ($righe as $r) {
                $out[(int) $r[$colonna]][] = [
                    'servizio_id' => $r['servizio_id'] !== null ? (int) $r['servizio_id'] : null, 'nome' => (string) $r['nome'], 'quantita' => (int) $r['quantita'],
                    'giorni' => $r['giorni_stimati'] !== null ? (int) $r['giorni_stimati'] : null,
                ];
            }
        }

        return $out;
    }
}
