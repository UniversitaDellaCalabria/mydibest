<?php

declare(strict_types=1);

namespace App\Risorse;

use App\Core\Database;
use App\Eventi\Righe;

/**
 * Il diario di bordo di auto e mezzi. risorse_diario è la TESTATA del viaggio (una riga per prenotazione: risposte ai campi personalizzati, verifica, e km e litri
 * come somme delle tratte); risorse_diario_tratte ha una riga per ogni spostamento (v165). Tutto l'SQL del diario sta qui.
 */
final class DiarioBordoRepository
{
    public function __construct(private Database $db)
    {
    }

    /**
     * Esegue $lavoro in una transazione (la riconsegna con la prima tratta del diario, D2: o tutte e due o niente). La connessione è la stessa delle altre
     * repository, quindi vale anche per quello che scrive RisorsaRepository.
     *
     * @template T
     * @param callable(): T $lavoro
     * @return T
     */
    public function transazione(callable $lavoro): mixed
    {
        return $this->db->transazione(static fn () => $lavoro());
    }

    /** @return array<string, mixed>|null */
    public function perPrenotazione(int $prenotazioneId): ?array
    {
        return $this->db->riga('SELECT * FROM risorse_diario WHERE prenotazione_id = ?', [$prenotazioneId]);
    }

    /** @return array<string, mixed>|null */
    public function perId(int $id): ?array
    {
        return $this->db->riga('SELECT * FROM risorse_diario WHERE id = ?', [$id]);
    }

    /**
     * La testata del viaggio, creata se non c'è (una sola per prenotazione, anche se due persone scrivono insieme).
     *
     * @return array<string, mixed>
     */
    public function assicuraTestata(int $risorsaId, int $prenotazioneId, string $compilatoDa): array
    {
        $this->db->esegui('INSERT IGNORE INTO risorse_diario (risorsa_id, prenotazione_id, compilato_da) VALUES (?, ?, ?)', [$risorsaId, $prenotazioneId, mb_substr($compilatoDa, 0, 200)]);

        return $this->perPrenotazione($prenotazioneId) ?? [];
    }

    /** Salva le risposte ai campi personalizzati della testata (e azzera la verifica: il diario è cambiato). */
    public function salvaValori(int $risorsaId, int $prenotazioneId, string $valoriJson, string $compilatoDa): void
    {
        $this->assicuraTestata($risorsaId, $prenotazioneId, $compilatoDa);
        $this->db->esegui(
            "UPDATE risorse_diario SET valori_json = ?, compilato_da = ?, modificato_il = NOW(), verificato_da = '', verificato_il = NULL WHERE prenotazione_id = ?",
            [$valoriJson, mb_substr($compilatoDa, 0, 200), $prenotazioneId]
        );
    }

    /**
     * Le tratte di un viaggio, nell'ordine in cui sono state fatte (data, ora di partenza, inserimento).
     *
     * @return list<array<string, mixed>>
     */
    public function tratte(int $prenotazioneId): array
    {
        return Righe::testo($this->db->righe('SELECT * FROM risorse_diario_tratte WHERE prenotazione_id = ? ORDER BY data, COALESCE(partenza_ora, \'00:00:00\'), id', [$prenotazioneId]));
    }

    /** @return array<string, mixed>|null */
    public function tratta(int $id): ?array
    {
        $r = $this->db->riga('SELECT * FROM risorse_diario_tratte WHERE id = ?', [$id]);

        return $r === null ? null : Righe::testo([$r])[0];
    }

    /**
     * L'ultima tratta di un viaggio (per data, ora di arrivo e inserimento): i suoi km finali sono i km proposti alla riconsegna.
     *
     * @return array<string, mixed>|null
     */
    public function ultimaTratta(int $prenotazioneId): ?array
    {
        $r = $this->db->riga(
            'SELECT * FROM risorse_diario_tratte WHERE prenotazione_id = ? ORDER BY ' . self::MOMENTO . ' DESC, id DESC LIMIT 1',
            [$prenotazioneId]
        );

        return $r === null ? null : Righe::testo([$r])[0];
    }

    /** Il «momento» di una tratta: la data e l'ora di arrivo (se manca, quella di partenza, o mezzanotte). */
    private const MOMENTO = "TIMESTAMP(data, COALESCE(arrivo_ora, partenza_ora, '00:00:00'))";

    /**
     * @param array<string, mixed> $v diario_id, prenotazione_id, risorsa_id, data, conducente, partenza_luogo, partenza_ora, arrivo_luogo, arrivo_ora, km_iniziali, km_finali, litri, note, inserita_da, inserita_da_id
     */
    public function inserisciTratta(array $v): int
    {
        return $this->db->inserisci(
            'INSERT INTO risorse_diario_tratte (diario_id, prenotazione_id, risorsa_id, data, conducente, partenza_luogo, partenza_ora, arrivo_luogo, arrivo_ora, km_iniziali, km_finali, litri, note, inserita_da, inserita_da_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$v['diario_id'], $v['prenotazione_id'], $v['risorsa_id'], $v['data'], $v['conducente'], $v['partenza_luogo'], $v['partenza_ora'], $v['arrivo_luogo'], $v['arrivo_ora'],
                $v['km_iniziali'], $v['km_finali'], $v['litri'], $v['note'], $v['inserita_da'], $v['inserita_da_id']]
        );
    }

    /** @param array<string, mixed> $v come inserisciTratta (autore e diario non cambiano) */
    public function aggiornaTratta(int $id, array $v): void
    {
        $this->db->esegui(
            'UPDATE risorse_diario_tratte SET data = ?, conducente = ?, partenza_luogo = ?, partenza_ora = ?, arrivo_luogo = ?, arrivo_ora = ?, km_iniziali = ?, km_finali = ?, litri = ?, note = ?, modificata_il = NOW() WHERE id = ?',
            [$v['data'], $v['conducente'], $v['partenza_luogo'], $v['partenza_ora'], $v['arrivo_luogo'], $v['arrivo_ora'], $v['km_iniziali'], $v['km_finali'], $v['litri'], $v['note'], $id]
        );
    }

    public function eliminaTratta(int $id): void
    {
        $this->db->esegui('DELETE FROM risorse_diario_tratte WHERE id = ?', [$id]);
    }

    /**
     * Ricalcola la testata dalle tratte: km percorsi e litri sono le SOMME, data e conducente quelli della prima tratta, km iniziali della prima e km finali
     * dell'ultima. Con $azzeraVerifica il diario torna «da verificare» (è cambiato).
     */
    public function ricalcola(int $diarioId, bool $azzeraVerifica = true): void
    {
        $d = $this->perId($diarioId);
        if ($d === null) {
            return;
        }
        $tratte = $this->tratte((int) $d['prenotazione_id']);
        $km = 0;
        $haKm = false;
        $litri = 0.0;
        $haLitri = false;
        foreach ($tratte as $t) {
            if ($t['km_iniziali'] !== null && $t['km_finali'] !== null) {
                $km += (int) $t['km_finali'] - (int) $t['km_iniziali'];
                $haKm = true;
            }
            if ($t['litri'] !== null) {
                $litri += (float) $t['litri'];
                $haLitri = true;
            }
        }
        $prima = $tratte[0] ?? null;
        $ultima = $this->ultimaTratta((int) $d['prenotazione_id']);
        $this->db->esegui(
            'UPDATE risorse_diario SET data = ?, conducente = ?, km_iniziali = ?, km_finali = ?, km_percorsi = ?, litri = ?, modificato_il = NOW()' . ($azzeraVerifica ? ", verificato_da = '', verificato_il = NULL" : '') . ' WHERE id = ?',
            [$prima['data'] ?? null, (string) ($prima['conducente'] ?? ''), $prima['km_iniziali'] ?? null, $ultima['km_finali'] ?? null, $haKm ? $km : null, $haLitri ? round($litri, 2) : null, $diarioId]
        );
    }

    /**
     * I km finali più recenti noti per il mezzo: il più recente tra le tratte del diario (per data, ora di arrivo, inserimento) e le riconsegne (km letti al
     * contachilometri, per momento della riconsegna); a parità di momento vale la riconsegna. Per proporre i km iniziali di una tratta e controllarli.
     * Con $escludiPrenotazione si lasciano fuori le tratte e la riconsegna di quel viaggio (si controlla la riconsegna di un viaggio con gli altri); con
     * $escludiTratta una tratta che si sta correggendo.
     */
    public function ultimiKm(int $risorsaId, ?int $escludiPrenotazione = null, ?int $escludiTratta = null): ?int
    {
        $par = [$risorsaId];
        $dalle = '';
        $dalleR = '';
        if ($escludiPrenotazione !== null) {
            $dalle .= ' AND prenotazione_id <> ?';
            $par[] = $escludiPrenotazione;
        }
        if ($escludiTratta !== null) {
            $dalle .= ' AND id <> ?';
            $par[] = $escludiTratta;
        }
        $par[] = $risorsaId;
        if ($escludiPrenotazione !== null) {
            $dalleR = ' AND id <> ?';
            $par[] = $escludiPrenotazione;
        }
        $v = $this->db->valore(
            'SELECT km FROM (
                SELECT km_finali AS km, ' . self::MOMENTO . ' AS quando, 0 AS fonte, id AS ordine FROM risorse_diario_tratte WHERE risorsa_id = ? AND km_finali IS NOT NULL' . $dalle . '
                UNION ALL
                SELECT km_riconsegna AS km, riconsegnata_il AS quando, 1 AS fonte, id AS ordine FROM prenotazioni_risorse WHERE risorsa_id = ? AND km_riconsegna IS NOT NULL AND riconsegnata_il IS NOT NULL' . $dalleR . '
             ) x ORDER BY quando DESC, fonte DESC, ordine DESC LIMIT 1',
            $par
        );

        return $v === null ? null : (int) $v;
    }

    public function verifica(int $id, string $nome): void
    {
        $this->db->esegui('UPDATE risorse_diario SET verificato_da = ?, verificato_il = NOW() WHERE id = ?', [mb_substr($nome, 0, 200), $id]);
    }

    /**
     * Le tratte del registro di una risorsa (con la testata e la prenotazione: codice, verifica, risposte ai campi), nell'ordine del viaggio. Il filtro è sulla data
     * della tratta.
     *
     * @return list<array<string, string|null>>
     */
    public function registro(int $risorsaId, ?string $dal = null, ?string $al = null, int $limite = 5000): array
    {
        [$dove, $par] = $this->filtroRegistro($risorsaId, $dal, $al);

        return Righe::testo($this->db->righe(
            "SELECT t.*, d.verificato_da, d.verificato_il, d.valori_json, p.codice, p.inizio, p.fine, p.nome AS pren_nome, p.cognome AS pren_cognome
             FROM risorse_diario_tratte t JOIN risorse_diario d ON d.id = t.diario_id JOIN prenotazioni_risorse p ON p.id = t.prenotazione_id
             WHERE $dove ORDER BY t.data, COALESCE(t.partenza_ora, '00:00:00'), t.id LIMIT " . (int) $limite,
            $par
        ));
    }

    /** @return array{viaggi: int, tratte: int, km: int, litri: float} */
    public function totali(int $risorsaId, ?string $dal = null, ?string $al = null): array
    {
        [$dove, $par] = $this->filtroRegistro($risorsaId, $dal, $al);
        $r = $this->db->riga(
            "SELECT COUNT(DISTINCT t.prenotazione_id) AS viaggi, COUNT(*) AS tratte, COALESCE(SUM(CASE WHEN t.km_iniziali IS NOT NULL AND t.km_finali IS NOT NULL THEN t.km_finali - t.km_iniziali ELSE 0 END), 0) AS km,
                COALESCE(SUM(t.litri), 0) AS litri FROM risorse_diario_tratte t WHERE $dove",
            $par
        ) ?: [];

        return ['viaggi' => (int) ($r['viaggi'] ?? 0), 'tratte' => (int) ($r['tratte'] ?? 0), 'km' => (int) ($r['km'] ?? 0), 'litri' => (float) ($r['litri'] ?? 0)];
    }

    /** @return array{0: string, 1: list<mixed>} */
    private function filtroRegistro(int $risorsaId, ?string $dal, ?string $al): array
    {
        $dove = 't.risorsa_id = ?';
        $par = [$risorsaId];
        if ($dal) {
            $dove .= ' AND t.data >= ?';
            $par[] = $dal;
        }
        if ($al) {
            $dove .= ' AND t.data <= ?';
            $par[] = $al;
        }

        return [$dove, $par];
    }

    /** Un viaggio conta come compilato quando ha almeno una tratta (p = la prenotazione). */
    private const SENZA_TRATTE = 'NOT EXISTS (SELECT 1 FROM risorse_diario_tratte tr WHERE tr.prenotazione_id = p.id)';

    /**
     * Prenotazioni già concluse (confermate) di risorse con il diario attivo che non hanno ancora il diario. Filtro: utente (chi ha prenotato o altro
     * conducente, per email) oppure una risorsa.
     *
     * @return list<array<string, string|null>>
     */
    public function senzaDiario(?int $utenteId, ?string $email, ?int $risorsaId = null): array
    {
        $dove = ["r.diario_attivo = 1", "p.stato = 'confermata'", 'p.fine < NOW()', self::SENZA_TRATTE];
        $par = [];
        if ($risorsaId !== null) {
            $dove[] = 'p.risorsa_id = ?';
            $par[] = $risorsaId;
        }
        if ($utenteId !== null) {
            // senza email verificata si cerca solo per account: «"email":""» (un co-conducente senza email) li prenderebbe tutti
            if (trim((string) $email) === '') {
                $dove[] = 'p.utente_id = ?';
                $par[] = $utenteId;
            } else {
                $dove[] = '(p.utente_id = ? OR p.co_conducenti_json LIKE ?)';
                array_push($par, $utenteId, '%"email":"' . addcslashes(strtolower((string) $email), '%_\\') . '"%');
            }
        }

        return Righe::testo($this->db->righe(
            'SELECT p.*, r.nome AS risorsa_nome FROM prenotazioni_risorse p JOIN risorse r ON r.id = p.risorsa_id
             WHERE ' . implode(' AND ', $dove) . ' ORDER BY p.inizio',
            $par
        ));
    }

    /** Quanti promemoria del diario partono al massimo per un viaggio (uno al giorno: D3). */
    public const PROMEMORIA_MASSIMI = 10;

    /**
     * Quanti promemoria del diario sono già partiti per la prenotazione (colonne senza alias: vale nelle SELECT con «p.» davanti e nell'UPDATE). Le prenotazioni di prima
     * di D3 hanno diario_promemoria_n = 0 ma diario_promemoria_il scritto: il promemoria unico di allora conta come il primo.
     */
    private const FATTI = '(CASE WHEN %1$sdiario_promemoria_n = 0 AND %1$sdiario_promemoria_il IS NOT NULL THEN 1 ELSE %1$sdiario_promemoria_n END)';

    /**
     * I viaggi a cui oggi tocca un promemoria del diario (D3), per il cron: confermati, di un mezzo con il diario acceso, ancora senza tratte, finiti da più di
     * due ore e da meno di trenta giorni, con meno di PROMEMORIA_MASSIMI promemoria e nessuno partito OGGI (uno al giorno). Ogni riga ha in più
     * promemoria_fatti = quanti ne sono già partiti. $adesso = l'ora del cron (Y-m-d H:i:s; null = l'ora di PHP).
     *
     * @return list<array<string, string|null>>
     */
    public function daRicordare(?string $adesso = null): array
    {
        $t = $adesso ?? date('Y-m-d H:i:s');
        $fatti = sprintf(self::FATTI, 'p.');

        return Righe::testo($this->db->righe(
            "SELECT p.*, $fatti AS promemoria_fatti, r.nome AS risorsa_nome, r.luogo, r.pagina_id, r.email_notifiche FROM prenotazioni_risorse p JOIN risorse r ON r.id = p.risorsa_id
             WHERE r.diario_attivo = 1 AND p.stato = 'confermata' AND " . self::SENZA_TRATTE . " AND $fatti < " . self::PROMEMORIA_MASSIMI . "
               AND (p.diario_promemoria_il IS NULL OR p.diario_promemoria_il < DATE(CAST(? AS DATETIME)))
               AND p.fine < CAST(? AS DATETIME) - INTERVAL 2 HOUR AND p.fine > CAST(? AS DATETIME) - INTERVAL 30 DAY
             ORDER BY p.fine, p.id",
            [$t, $t, $t]
        ));
    }

    /** Un promemoria del diario è partito (o è stato provato) per la prenotazione: uno in più nel conto, e l'ora dell'ultimo. */
    public function segnaPromemoria(int $prenotazioneId, ?string $adesso = null): void
    {
        $this->db->esegui(
            'UPDATE prenotazioni_risorse SET diario_promemoria_n = ' . sprintf(self::FATTI, '') . ' + 1, diario_promemoria_il = ? WHERE id = ?',   // n prima di il: il CASE legge il valore vecchio
            [$adesso ?? date('Y-m-d H:i:s'), $prenotazioneId]
        );
    }

    public function impostaCoConducenti(int $prenotazioneId, ?string $json): void
    {
        $this->db->esegui('UPDATE prenotazioni_risorse SET co_conducenti_json = ? WHERE id = ?', [$json, $prenotazioneId]);
    }

    /** @return array<string, mixed>|null la persona attiva dell'anagrafe con questo «Cognome Nome» o «Nome Cognome» (una sola) */
    public function personaPerNome(string $nome): ?array
    {
        $r = $this->db->righe(
            "SELECT id, cognome, nome, email FROM personale_ateneo WHERE attivo = 1 AND (TRIM(CONCAT(cognome, ' ', nome)) = ? OR TRIM(CONCAT(nome, ' ', cognome)) = ?)",
            [trim($nome), trim($nome)]
        );

        return count($r) === 1 ? $r[0] : null;
    }

    /** @return list<string> i nominativi del personale attivo, per il suggerimento dei co-conducenti */
    public function nominativiPersonale(): array
    {
        return array_map('strval', array_column($this->db->righe("SELECT TRIM(CONCAT(cognome, ' ', nome)) AS n FROM personale_ateneo WHERE attivo = 1 ORDER BY cognome, nome LIMIT 3000"), 'n'));
    }
}
