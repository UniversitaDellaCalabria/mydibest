<?php

declare(strict_types=1);

namespace App\Sistema;

use App\Core\Database;

/**
 * Il rapporto annuale del Dipartimento (Sistema › Rapporto annuale): i numeri di un anno solare presi dai moduli del portale,
 * per le relazioni di fine anno e la terza missione. Legge soltanto.
 *
 * Due tabelle: gli eventi area per area (eventi, turni, iscrizioni confermate, presenze) e i numeri degli altri moduli
 * (convenzioni, tutorato, pratiche, risorse, assistenza, SOS, pubblicazioni). Un numero che non si può leggere (tabella che manca
 * in una copia vecchia) vale null e la pagina scrive «—»: il rapporto non si ferma per un modulo.
 */
final class RapportoAnnuale
{
    public function __construct(private Database $db)
    {
    }

    /** Gli anni da proporre: dal primo turno registrato a quello in corso (almeno l'anno in corso). @return list<int> */
    public function anni(int $annoCorrente): array
    {
        $primo = $this->numero("SELECT MIN(YEAR(data_turno)) FROM turni WHERE data_turno IS NOT NULL", []);
        $primo = $primo !== null && $primo > 2000 && $primo <= $annoCorrente ? $primo : $annoCorrente;

        return range($annoCorrente, $primo);
    }

    /**
     * Gli eventi dell'anno area per area (contano i turni che si tengono nell'anno). In fondo il totale.
     *
     * @return list<array{area: string, eventi: int, turni: int, iscrizioni: int, presenze: int}>
     */
    public function eventiPerArea(int $anno): array
    {
        [$da, $a] = self::limiti($anno);
        try {
            $righe = $this->db->righe(
                "SELECT pe.titolo AS area, COUNT(DISTINCT e.id) AS eventi, COUNT(DISTINCT t.id) AS turni,
                        COUNT(DISTINCT CASE WHEN p.stato = 'confermata' THEN p.id END) AS iscrizioni,
                        COUNT(DISTINCT CASE WHEN p.presente = 1 THEN p.id END) AS presenze
                   FROM turni t
                   JOIN eventi e ON e.id = t.evento_id
                   JOIN pagine_eventi pe ON pe.id = e.pagina_id
                   LEFT JOIN prenotazioni p ON p.turno_id = t.id
                  WHERE t.data_turno >= ? AND t.data_turno < ?
                  GROUP BY pe.id, pe.titolo
                  ORDER BY presenze DESC, iscrizioni DESC, pe.titolo",
                [$da, $a]
            );
        } catch (\Throwable $e) {
            error_log('[Rapporto annuale] eventi: ' . $e->getMessage());

            return [];
        }
        $esito = [];
        $tot = ['area' => 'Totale', 'eventi' => 0, 'turni' => 0, 'iscrizioni' => 0, 'presenze' => 0];
        foreach ($righe as $r) {
            $x = ['area' => (string) $r['area'], 'eventi' => (int) $r['eventi'], 'turni' => (int) $r['turni'], 'iscrizioni' => (int) $r['iscrizioni'], 'presenze' => (int) $r['presenze']];
            $esito[] = $x;
            foreach (['eventi', 'turni', 'iscrizioni', 'presenze'] as $k) {
                $tot[$k] += $x[$k];
            }
        }
        if ($esito !== []) {
            $esito[] = $tot;
        }

        return $esito;
    }

    /**
     * I numeri degli altri moduli nell'anno.
     *
     * @return list<array{modulo: string, voce: string, valore: ?int}>
     */
    public function altriNumeri(int $anno): array
    {
        [$da, $a] = self::limiti($anno);
        $fine = $anno . '-12-31';
        $p = [$da, $a];
        $voci = [
            ['Formazione Scuola Lavoro', 'Convenzioni con le scuole stipulate nell\'anno', 'SELECT COUNT(*) FROM convenzioni_scuole WHERE data_stipula >= ? AND data_stipula < ?', $p],
            ['Formazione Scuola Lavoro', 'Convenzioni con le scuole valide al 31 dicembre', 'SELECT COUNT(DISTINCT scuola_codice) FROM convenzioni_scuole WHERE data_stipula <= ? AND (scadenza IS NULL OR scadenza >= ?)', [$fine, $fine]],
            ['Convenzioni per tesi', 'Richieste o inviti arrivati', 'SELECT COUNT(*) FROM convenzioni_tesi WHERE creata_il >= ? AND creata_il < ?', $p],
            ['Convenzioni per tesi', 'Firmate dal Direttore', 'SELECT COUNT(*) FROM convenzioni_tesi WHERE firmata_direttore_il >= ? AND firmata_direttore_il < ?', $p],
            ['Tutorato', 'Lettere di incarico (non annullate)', "SELECT COUNT(*) FROM tutorato_incarichi WHERE creata_il >= ? AND creata_il < ? AND stato <> 'annullata'", $p],
            ['Tutorato', 'Ore di tutorato assegnate', "SELECT ROUND(COALESCE(SUM(ore), 0)) FROM tutorato_incarichi WHERE creata_il >= ? AND creata_il < ? AND stato <> 'annullata'", $p],
            ['Didattica', 'Pratiche inviate dagli studenti', "SELECT COUNT(*) FROM pratiche WHERE creata_il >= ? AND creata_il < ? AND stato <> 'bozza'", $p],
            ['Prenotazioni e risorse', 'Prenotazioni di aule, laboratori e mezzi', "SELECT COUNT(*) FROM prenotazioni_risorse WHERE inizio >= ? AND inizio < ? AND stato = 'confermata'", $p],
            ['Assistenza', 'Conversazioni con l\'assistenza', 'SELECT COUNT(*) FROM assistenza_conversazioni WHERE creato_il >= ? AND creato_il < ?', $p],
            ['SOS aule', 'Segnalazioni dalle aule', 'SELECT COUNT(*) FROM sos_segnalazioni WHERE inviata_il >= ? AND inviata_il < ?', $p],
            ['Richieste di pubblicazione', 'Richieste ricevute', 'SELECT COUNT(*) FROM pubblicazioni WHERE inviata_il >= ? AND inviata_il < ?', $p],
        ];

        return array_map(fn (array $v): array => ['modulo' => $v[0], 'voce' => $v[1], 'valore' => $this->numero($v[2], $v[3])], $voci);
    }

    /** Primo giorno dell'anno e primo giorno dell'anno dopo (l'intervallo è [da, a)). @return array{0: string, 1: string} */
    private static function limiti(int $anno): array
    {
        return [$anno . '-01-01', ($anno + 1) . '-01-01'];
    }

    /** @param list<mixed> $parametri */
    private function numero(string $sql, array $parametri): ?int
    {
        try {
            $v = $this->db->valore($sql, $parametri);
        } catch (\Throwable $e) {
            error_log('[Rapporto annuale] ' . $e->getMessage());

            return null;
        }

        return $v === null || $v === false ? null : (int) $v;
    }
}
