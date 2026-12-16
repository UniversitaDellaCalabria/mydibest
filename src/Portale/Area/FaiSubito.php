<?php

declare(strict_types=1);

namespace App\Portale\Area;

use App\Assistenza\ConversazioniRepository;
use App\Assistenza\Costanti;
use App\Assistenza\OperatoriAssistenza;
use App\Core\Database;
use App\Core\Orologio;
use App\Eventi\Turni;
use App\Iscrizioni\AccessoPrenotazione;
use App\Iscrizioni\PrenotazioneRepository;
use App\Risorse\PermessiRisorsa;
use App\Risorse\ServizioResponsabiliRisorse;

/**
 * Le righe di «Fai subito», sotto le tessere di «Il mio lavoro»: le prime cose che la persona può decidere, dalla più vecchia. Solo letture (una per
 * elenco, mai una per riga) e niente HTML. Chi può decidere lo dicono le regole di sempre: AccessoPrenotazione per le iscrizioni, PermessiRisorsa e i
 * referenti abilitati per le risorse, OperatoriAssistenza per le chat. Al clic il permesso si ricontrolla sulla riga (App\Portale\Pagine\PaginaAzioneRapida).
 */
final class FaiSubito
{
    public const MASSIMO = 5;
    public const INIZIO_MESSAGGIO = 120;

    public function __construct(
        private readonly Database $db,
        private readonly AccessoPrenotazione $accesso,
        private readonly PermessiRisorsa $permessiRisorsa,
        private readonly ServizioResponsabiliRisorse $responsabili,
        private readonly OperatoriAssistenza $operatori,
        private readonly Orologio $orologio,
    ) {
    }

    /**
     * Le iscrizioni da approvare di un'area (non archiviate), solo delle attività di cui la persona è staff. «liberi» = posti del turno meno quelli
     * degli altri (questa richiesta esclusa): se è meno di «posti», approvandola il turno supera la capienza.
     *
     * @param array<string, mixed>|null $utente
     * @return list<array{id: int, chi: string, evento: string, turno: string, posti: int, liberi: int, senza_limite: bool, manca_convenzione: bool, codice: string}>
     */
    public function iscrizioni(?array $utente, int $areaId): array
    {
        $attivita = $this->accesso->attivitaStaff($utente, $areaId);
        if ($attivita === []) {
            return [];
        }
        $solo = $attivita === null ? '' : ' AND e.id IN (' . implode(',', array_map('intval', $attivita)) . ')';
        $righe = $this->db->righe(
            "SELECT p.id, p.nome, p.cognome, p.num_posti, p.codice_prenotazione, p.turno_id, p.convenzione, e.titolo AS evento,
                    t.nome_turno, t.data_turno, t.orario_inizio, t.orario_fine, t.max_posti,
                    (SELECT COALESCE(SUM(x.num_posti), 0) FROM prenotazioni x WHERE x.turno_id = p.turno_id
                        AND IFNULL(x.stato, 'confermata') IN " . PrenotazioneRepository::STATI_CHE_OCCUPANO . ") AS occupati
               FROM prenotazioni p JOIN turni t ON t.id = p.turno_id JOIN eventi e ON e.id = t.evento_id
              WHERE e.pagina_id = ? AND e.archiviato = 0 AND p.stato = 'da_approvare'$solo
              ORDER BY p.data_prenotazione, p.id LIMIT " . self::MASSIMO,
            [$areaId]
        );

        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'chi' => self::nome($r['nome'], $r['cognome']),
            'evento' => (string) $r['evento'],
            'turno' => Turni::etichetta($r),
            'posti' => (int) $r['num_posti'],
            'liberi' => max(0, (int) $r['max_posti'] - (int) $r['occupati'] + (int) $r['num_posti']),
            'senza_limite' => (int) $r['max_posti'] >= (int) POSTI_SENZA_LIMITE,
            'manca_convenzione' => (string) $r['convenzione'] === 'no',
            'codice' => (string) $r['codice_prenotazione'],
        ], $righe);
    }

    /**
     * Le prenotazioni di aule e laboratori da approvare di un'area (non ancora finite). Chi gestisce l'area le vede tutte; altrimenti solo quelle
     * delle risorse di cui è referente abilitato ad approvare.
     *
     * @param array<string, mixed>|null $utente
     * @return list<array{id: int, codice: string, chi: string, risorsa: string, quando: string, motivo: string, serie: bool}>
     */
    public function risorse(?array $utente, int $areaId): array
    {
        if ($utente === null) {
            return [];
        }
        $solo = '';
        if (!$this->permessiRisorsa->gestisceLArea($utente, ['pagina_id' => $areaId])) {
            $mie = array_filter($this->responsabili->risorseDi($utente), static fn (array $r): bool => (int) ($r['puo_approvare'] ?? 0) === 1);
            if ($mie === []) {
                return [];
            }
            $solo = ' AND r.id IN (' . implode(',', array_map(static fn (array $r): int => (int) $r['id'], $mie)) . ')';
        }
        $righe = $this->db->righe(
            "SELECT pr.id, pr.codice, pr.nome, pr.cognome, pr.inizio, pr.fine, pr.motivo, pr.serie, r.nome AS risorsa
               FROM prenotazioni_risorse pr JOIN risorse r ON r.id = pr.risorsa_id
              WHERE r.pagina_id = ? AND pr.stato = 'da_approvare' AND pr.fine >= ? AND pr.ritirata_il IS NULL$solo
              ORDER BY pr.creata_il, pr.id LIMIT " . self::MASSIMO,
            [$areaId, $this->orologio->adesso()->format('Y-m-d H:i:s')]
        );

        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'codice' => (string) $r['codice'],
            'chi' => self::nome($r['nome'], $r['cognome']),
            'risorsa' => (string) $r['risorsa'],
            'quando' => self::quando((string) $r['inizio'], (string) $r['fine']),
            'motivo' => trim((string) $r['motivo']),
            'serie' => trim((string) $r['serie']) !== '',
        ], $righe);
    }

    /**
     * Le chat da prendere che la persona può vedere, da quella che aspetta di più.
     *
     * @param array<string, mixed>|null $utente
     * @return list<array{id: int, chi: string, inizio: string, attesa: string}>
     */
    public function chat(?array $utente): array
    {
        if (!$this->operatori->eOperatore($utente)) {
            return [];
        }
        $righe = $this->db->righe(
            "SELECT c.id, c.nome, COALESCE(c.passata_il, c.creato_il) AS da_quando,
                    (SELECT m.testo FROM assistenza_messaggi m WHERE m.conversazione_id = c.id AND m.da = ? AND m.tipo = ? ORDER BY m.id LIMIT 1) AS testo
               FROM assistenza_conversazioni c
              WHERE c.stato = ?" . ConversazioniRepository::filtroUffici($this->operatori->ufficiVisibili($utente), 'c.ufficio_id') . '
              ORDER BY da_quando, c.id LIMIT ' . self::MASSIMO,
            [Costanti::DA_UTENTE, Costanti::TIPO_MESSAGGIO, Costanti::STATO_NUOVA]
        );
        $ora = $this->orologio->adesso()->getTimestamp();

        return array_map(static function (array $r) use ($ora): array {
            $testo = trim((string) preg_replace('/\s+/u', ' ', (string) $r['testo']));

            return [
                'id' => (int) $r['id'],
                'chi' => (string) $r['nome'],
                'inizio' => mb_strlen($testo) > self::INIZIO_MESSAGGIO ? rtrim(mb_substr($testo, 0, self::INIZIO_MESSAGGIO - 1)) . '…' : $testo,
                'attesa' => self::attesa($ora - (int) strtotime((string) $r['da_quando'])),
            ];
        }, $righe);
    }

    /** Da quanto aspetta, a parole. */
    public static function attesa(int $secondi): string
    {
        $minuti = intdiv(max(0, $secondi), 60);

        return match (true) {
            $minuti < 1 => 'da meno di un minuto',
            $minuti < 60 => 'da ' . $minuti . ($minuti === 1 ? ' minuto' : ' minuti'),
            $minuti < 1440 => 'da ' . intdiv($minuti, 60) . ($minuti < 120 ? ' ora' : ' ore'),
            default => 'da ' . intdiv($minuti, 1440) . ($minuti < 2880 ? ' giorno' : ' giorni'),
        };
    }

    /** «giorno · dalle–alle», oppure i due estremi se la prenotazione passa il giorno. */
    private static function quando(string $inizio, string $fine): string
    {
        $i = (int) strtotime($inizio);
        $f = (int) strtotime($fine);

        return date('Y-m-d', $i) === date('Y-m-d', $f)
            ? date('d/m/Y', $i) . ' · ' . date('H:i', $i) . '–' . date('H:i', $f)
            : date('d/m/Y H:i', $i) . ' – ' . date('d/m/Y H:i', $f);
    }

    private static function nome(mixed $nome, mixed $cognome): string
    {
        $n = trim(trim((string) $nome) . ' ' . trim((string) $cognome));

        return $n !== '' ? $n : 'Senza nome';
    }
}
