<?php

declare(strict_types=1);

namespace App\Tutorato;

use App\Core\Database;
use App\Eventi\Righe;
use RuntimeException;

/**
 * I docenti (tutorato_docenti) e le righe della tabella (tutorato_insegnamenti) di una lettera di incarico. Le colonne di tutorato_incarichi
 * (docente_*, insegnamento, ore, compenso…) restano come RIASSUNTO e le scrive solo questa classe (sostituisci()), così chi le legge non cambia.
 */
final class PartiIncaricoRepository
{
    /** Colonne di una riga della tabella della lettera, nell'ordine dell'INSERT. */
    private const CAMPI_RIGA = ['insegnamento_id', 'insegnamento_codice', 'insegnamento', 'corso_laurea', 'ambito', 'attivita', 'ore', 'periodo', 'compenso', 'data_inizio', 'data_fine'];

    /** Colonne della persona di un docente, nell'ordine dell'INSERT, con la loro lunghezza. */
    private const CAMPI_DOCENTE = ['persona_id' => 80, 'titolo' => 10, 'nome' => 100, 'cognome' => 100, 'email' => 150, 'cf' => 16];

    /** Lunghezza delle colonne di testo di una riga. */
    private const LUNGHEZZE_RIGA = ['insegnamento_codice' => 30, 'insegnamento' => 255, 'corso_laurea' => 255, 'ambito' => 150, 'periodo' => 255];

    public function __construct(private Database $db)
    {
    }

    /**
     * I docenti della lettera, nell'ordine di firma.
     *
     * @return list<array<string, string|null>>
     */
    public function docenti(int $incaricoId): array
    {
        return Righe::testo($this->db->righe('SELECT * FROM tutorato_docenti WHERE incarico_id = ? ORDER BY ordine, id', [$incaricoId]));
    }

    /**
     * Le righe della tabella della lettera (una per insegnamento), nell'ordine.
     *
     * @return list<array<string, string|null>>
     */
    public function insegnamenti(int $incaricoId): array
    {
        return Righe::testo($this->db->righe('SELECT * FROM tutorato_insegnamenti WHERE incarico_id = ? ORDER BY ordine, id', [$incaricoId]));
    }

    /**
     * Riscrive docenti e righe di una lettera IN BOZZA (in bozza non ci sono ancora link né firme) e il riassunto nelle colonne della lettera, in una
     * transazione. Ogni riga: i campi di CAMPI_RIGA e 'docente' => [persona_id, titolo, nome, cognome, email, cf]. Le righe con lo stesso docente
     * (stessa scheda dell'anagrafe, o stessa email se scritto a mano) hanno un docente solo; l'ordine dei docenti è quello della prima comparsa.
     * false se la lettera non è in bozza, se non ci sono righe o se una scrittura non riesce (niente cambia).
     *
     * @param list<array<string, mixed>> $righe
     */
    public function sostituisci(int $incaricoId, array $righe): bool
    {
        if (!$righe || (string) $this->db->valore('SELECT stato FROM tutorato_incarichi WHERE id = ?', [$incaricoId]) !== 'bozza') {
            return false;
        }
        $righe = array_values($righe);
        [$docenti, $docenteDiRiga] = self::docentiDelleRighe($righe);

        try {
            return $this->db->transazione(function (Database $db) use ($incaricoId, $righe, $docenti, $docenteDiRiga): bool {
                $ok = static function (int $n): void {
                    if ($n < 0) {
                        throw new RuntimeException('scrittura non riuscita');
                    }
                };
                $ok($db->esegui('DELETE FROM tutorato_insegnamenti WHERE incarico_id = ?', [$incaricoId]));
                $ok($db->esegui('DELETE FROM tutorato_docenti WHERE incarico_id = ?', [$incaricoId]));
                $idDocente = [];
                foreach ($docenti as $n => $d) {
                    $id = $db->inserisci('INSERT INTO tutorato_docenti (incarico_id, ordine, persona_id, titolo, nome, cognome, email, cf) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                        [$incaricoId, $n + 1, ...array_values($d)]);
                    if ($id <= 0) {
                        throw new RuntimeException('docente non salvato');
                    }
                    $idDocente[$n] = $id;
                }
                foreach ($righe as $n => $r) {
                    $id = $db->inserisci('INSERT INTO tutorato_insegnamenti (incarico_id, ordine, docente_id, ' . implode(', ', self::CAMPI_RIGA) . ')
                        VALUES (?, ?, ?' . str_repeat(', ?', count(self::CAMPI_RIGA)) . ')', [$incaricoId, $n + 1, $idDocente[$docenteDiRiga[$n]], ...self::valoriRiga($r)]);
                    if ($id <= 0) {
                        throw new RuntimeException('riga non salvata');
                    }
                }
                $ok($this->scriviRiassunto($db, $incaricoId, $righe, $docenti[0]));

                return true;
            });
        } catch (RuntimeException) {
            return false;
        }
    }

    /**
     * La riga (con il suo docente) fatta dalle colonne di oggi della lettera: è quella che si salva finché il pannello non scrive le righe.
     *
     * @return array<string, mixed>|null
     */
    public function rigaDallaLettera(int $incaricoId): ?array
    {
        $i = $this->db->riga('SELECT * FROM tutorato_incarichi WHERE id = ?', [$incaricoId]);
        if (!$i) {
            return null;
        }

        return [
            'insegnamento_id' => $i['insegnamento_id'], 'insegnamento_codice' => (string) $i['insegnamento_codice'], 'insegnamento' => (string) $i['insegnamento_docente'],
            'corso_laurea' => (string) $i['corso_laurea'], 'ambito' => (string) $i['ambito'], 'attivita' => $i['attivita'], 'ore' => $i['ore'], 'periodo' => (string) $i['periodo'],
            'compenso' => $i['compenso'], 'data_inizio' => $i['data_inizio'], 'data_fine' => $i['data_fine'],
            'docente' => ['persona_id' => $i['docente_persona_id'], 'titolo' => (string) $i['docente_titolo'], 'nome' => (string) $i['docente_nome'], 'cognome' => (string) $i['docente_cognome'],
                          'email' => (string) $i['docente_email'], 'cf' => (string) $i['docente_cf']],
        ];
    }

    /**
     * Lettera con un docente e una riga sola: riprendono i dati dalle colonne della lettera (dopo i dati della fine attività, che scrivono le colonne).
     * Link, firme e fine attività del docente non si toccano. Con più docenti o più righe non fa niente.
     */
    public function riprendiDallaLettera(int $incaricoId): void
    {
        if ((int) $this->db->valore('SELECT COUNT(*) FROM tutorato_docenti WHERE incarico_id = ?', [$incaricoId]) > 1
            || (int) $this->db->valore('SELECT COUNT(*) FROM tutorato_insegnamenti WHERE incarico_id = ?', [$incaricoId]) > 1) {
            return;
        }
        $this->copiaDalleColonne($incaricoId);
        $this->db->esegui(
            "UPDATE tutorato_docenti d JOIN tutorato_incarichi i ON i.id = d.incarico_id
             SET d.persona_id = i.docente_persona_id, d.titolo = i.docente_titolo, d.nome = COALESCE(i.docente_nome, ''), d.cognome = COALESCE(i.docente_cognome, ''),
                 d.email = COALESCE(i.docente_email, ''), d.cf = COALESCE(i.docente_cf, '')
             WHERE d.incarico_id = ? AND d.ordine = 1",
            [$incaricoId]
        );
        $this->db->esegui(
            "UPDATE tutorato_insegnamenti r JOIN tutorato_incarichi i ON i.id = r.incarico_id
             SET r.insegnamento_id = i.insegnamento_id, r.insegnamento_codice = i.insegnamento_codice, r.insegnamento = COALESCE(i.insegnamento_docente, ''),
                 r.corso_laurea = COALESCE(i.corso_laurea, ''), r.ambito = i.ambito, r.attivita = i.attivita, r.ore = i.ore, r.periodo = COALESCE(i.periodo, ''),
                 r.compenso = i.compenso, r.data_inizio = i.data_inizio, r.data_fine = i.data_fine
             WHERE r.incarico_id = ? AND r.ordine = 1",
            [$incaricoId]
        );
    }

    /**
     * Dati di prima (migrazione v156): le lettere senza docenti hanno il docente con ordine 1 (con gli stessi link, firma, fine attività, solleciti e promemoria
     * delle colonne) e, se non ce l'hanno, la riga della tabella. Idempotente. $incaricoId = una lettera sola, null = tutte. false se una scrittura non riesce.
     */
    public function copiaDalleColonne(?int $incaricoId = null): bool
    {
        $solo = $incaricoId === null ? '' : ' AND i.id = ?';
        $par = $incaricoId === null ? [] : [$incaricoId];
        $docenti = $this->db->esegui(
            "INSERT INTO tutorato_docenti (incarico_id, ordine, persona_id, titolo, nome, cognome, email, cf, token_firma, firmata_il,
                                           fine_stato, fine_pdf, token_fine, fine_richiesta_il, fine_firmata_il, ore_approvate, sollecito_il, solleciti, promemoria_il)
             SELECT i.id, 1, i.docente_persona_id, i.docente_titolo, COALESCE(i.docente_nome, ''), COALESCE(i.docente_cognome, ''), COALESCE(i.docente_email, ''), COALESCE(i.docente_cf, ''),
                    NULLIF(i.token_docente, ''), i.firmata_docente_il, i.fine_stato, i.fine_pdf, NULLIF(i.token_fine, ''), i.fine_richiesta_il, i.fine_firmata_il, i.ore_approvate,
                    i.sollecito_il, i.solleciti, i.promemoria_docente_il
             FROM tutorato_incarichi i WHERE NOT EXISTS (SELECT 1 FROM tutorato_docenti d WHERE d.incarico_id = i.id)$solo",
            $par
        );
        $righe = $this->db->esegui(
            "INSERT INTO tutorato_insegnamenti (incarico_id, ordine, docente_id, " . implode(', ', self::CAMPI_RIGA) . ")
             SELECT i.id, 1, d.id, i.insegnamento_id, i.insegnamento_codice, COALESCE(i.insegnamento_docente, ''), COALESCE(i.corso_laurea, ''), i.ambito, i.attivita, i.ore,
                    COALESCE(i.periodo, ''), i.compenso, i.data_inizio, i.data_fine
             FROM tutorato_incarichi i JOIN tutorato_docenti d ON d.incarico_id = i.id AND d.ordine = 1
             WHERE NOT EXISTS (SELECT 1 FROM tutorato_insegnamenti r WHERE r.incarico_id = i.id)$solo",
            $par
        );

        return $docenti >= 0 && $righe >= 0;
    }

    /**
     * Il docente con quel link personale ($tipo: firma = firma della lettera, fine = dichiarazione di fine attività), null se non c'è.
     *
     * @return array<string, string|null>|null
     */
    public function docentePerToken(string $tipo, string $token): ?array
    {
        $colonna = match ($tipo) {
            'firma' => 'token_firma',
            'fine' => 'token_fine',
            default => null,
        };
        if ($colonna === null || $token === '') {
            return null;
        }

        return Righe::riga($this->db->riga("SELECT * FROM tutorato_docenti WHERE $colonna = ? LIMIT 1", [$token]));
    }

    /** Il docente ha firmato la lettera. */
    public function segnaFirmato(int $docenteId): void
    {
        $this->db->esegui('UPDATE tutorato_docenti SET firmata_il = NOW() WHERE id = ?', [$docenteId]);
    }

    /** Al docente è partito il promemoria delle ore da approvare (se ne manda uno ogni 7 giorni al massimo). */
    public function segnaPromemoria(int $docenteId): void
    {
        $this->db->esegui('UPDATE tutorato_docenti SET promemoria_il = NOW() WHERE id = ?', [$docenteId]);
    }

    /** Il link personale con cui il docente firma la lettera (si dà quando tocca a lui). */
    public function impostaTokenFirma(int $docenteId, string $token): void
    {
        $this->db->esegui('UPDATE tutorato_docenti SET token_firma = ? WHERE id = ?', [$token, $docenteId]);
    }

    // ---- fine attività del docente: il riassunto nelle colonne della lettera lo scrive IncaricoRepository dopo ognuna di queste ----------------------------

    /** Il tutor ha dichiarato concluse le attività: lo sanno i docenti che non hanno ancora niente di avviato. */
    public function segnaFineRichiesta(int $incaricoId): void
    {
        $this->db->esegui("UPDATE tutorato_docenti SET fine_stato = 'richiesta', fine_richiesta_il = NOW() WHERE incarico_id = ? AND fine_stato = ''", [$incaricoId]);
    }

    /**
     * La dichiarazione del docente è pronta, da firmare con il suo link. I solleciti ripartono da zero e fine_richiesta_il diventa «da quando aspetta»
     * il passo di adesso: la firma (il sollecito scrive da lì «in attesa dal…»).
     */
    public function segnaFineDaFirmare(int $docenteId, string $percorsoPdf, string $token, float $oreApprovate): void
    {
        $this->db->esegui(
            "UPDATE tutorato_docenti SET fine_stato = 'da_firmare', fine_pdf = ?, token_fine = ?, ore_approvate = ?, fine_richiesta_il = NOW(), solleciti = 0, sollecito_il = NULL WHERE id = ?",
            [$percorsoPdf, $token, $oreApprovate, $docenteId]
        );
    }

    public function segnaFineFirmata(int $docenteId, string $percorsoPdf): void
    {
        $this->db->esegui("UPDATE tutorato_docenti SET fine_stato = 'firmata', fine_pdf = ?, fine_firmata_il = NOW(), solleciti = 0, sollecito_il = NULL WHERE id = ?", [$percorsoPdf, $docenteId]);
    }

    /** La fine attività torna al docente (il referente la rimanda): il link di prima non vale più. */
    public function riapriFine(int $docenteId): void
    {
        $this->db->esegui("UPDATE tutorato_docenti SET fine_stato = 'richiesta', fine_firmata_il = NULL, token_fine = NULL WHERE id = ?", [$docenteId]);
    }

    /** Sollecito della firma della dichiarazione: quello a mano non conta tra i tre automatici. */
    public function segnaSollecito(int $docenteId, bool $automatico): void
    {
        $this->db->esegui('UPDATE tutorato_docenti SET sollecito_il = NOW()' . ($automatico ? ', solleciti = solleciti + 1' : '') . ' WHERE id = ?', [$docenteId]);
    }

    /** Toglie i link di tutti i docenti della lettera (lettera annullata o anonimizzata). */
    public function togliToken(int $incaricoId): void
    {
        $this->db->esegui('UPDATE tutorato_docenti SET token_firma = NULL, token_fine = NULL WHERE incarico_id = ?', [$incaricoId]);
    }

    /**
     * I docenti distinti delle righe (per scheda dell'anagrafe, altrimenti per email, altrimenti per cognome e nome) e, per ogni riga, l'indice del suo docente.
     *
     * @param list<array<string, mixed>> $righe
     * @return array{0: list<array<string, string|null>>, 1: list<int>}
     */
    private static function docentiDelleRighe(array $righe): array
    {
        $docenti = [];
        $chiavi = [];
        $diRiga = [];
        foreach ($righe as $r) {
            $d = (array) ($r['docente'] ?? []);
            $persona = [];
            foreach (self::CAMPI_DOCENTE as $k => $max) {
                $persona[$k] = mb_substr(trim((string) ($d[$k] ?? '')), 0, $max);
            }
            $persona['persona_id'] = $persona['persona_id'] !== '' ? $persona['persona_id'] : null;
            $persona['titolo'] = in_array($persona['titolo'], Costanti::TITOLI_DOCENTE, true) ? $persona['titolo'] : 'Prof.';
            $chiave = $persona['persona_id'] !== null ? 'p:' . $persona['persona_id']
                : ($persona['email'] !== '' ? 'e:' . mb_strtolower($persona['email']) : 'n:' . mb_strtolower($persona['cognome'] . '|' . $persona['nome']));
            if (!isset($chiavi[$chiave])) {
                $chiavi[$chiave] = count($docenti);
                $docenti[] = $persona;
            }
            $diRiga[] = $chiavi[$chiave];
        }

        return [$docenti, $diRiga];
    }

    /**
     * @param array<string, mixed> $r
     * @return list<mixed>
     */
    private static function valoriRiga(array $r): array
    {
        $v = [];
        foreach (self::CAMPI_RIGA as $k) {
            $x = $r[$k] ?? null;
            $v[] = match ($k) {
                'insegnamento_id' => $x === null || $x === '' ? null : (int) $x,
                'ore', 'compenso' => $x === null || $x === '' ? null : (float) $x,
                'attivita', 'data_inizio', 'data_fine' => $x === null || $x === '' ? null : (string) $x,
                default => mb_substr((string) $x, 0, self::LUNGHEZZE_RIGA[$k]),
            };
        }

        return $v;
    }

    /**
     * Il riassunto nelle colonne della lettera: docente con ordine 1; insegnamento, corso, id e codice dell'anagrafe, ambito = prima riga; ore e compenso =
     * somme; attività e periodo = quelli della riga se è una sola, altrimenti uno per riga (il periodo una volta sola se è lo stesso); inizio e fine = il primo
     * inizio e l'ultima fine.
     *
     * @param list<array<string, mixed>> $righe
     * @param array<string, string|null> $docente
     */
    private function scriviRiassunto(Database $db, int $incaricoId, array $righe, array $docente): int
    {
        $prima = array_combine(self::CAMPI_RIGA, self::valoriRiga($righe[0]));
        $tutte = array_map(fn (array $r): array => array_combine(self::CAMPI_RIGA, self::valoriRiga($r)), $righe);
        $somma = static function (string $k) use ($tutte): ?float {
            $valori = array_filter(array_column($tutte, $k), static fn ($x): bool => $x !== null);

            return $valori ? round((float) array_sum($valori), 2) : null;
        };
        $una = count($tutte) === 1;
        $attivita = $una ? $prima['attivita'] : implode("\n", array_filter(array_map(static fn (array $r): string => trim((string) $r['attivita']), $tutte), static fn (string $x): bool => $x !== ''));
        $periodi = array_values(array_unique(array_filter(array_map(static fn (array $r): string => trim((string) $r['periodo']), $tutte), static fn (string $x): bool => $x !== '')));
        $periodo = $una ? $prima['periodo'] : mb_substr(implode('; ', $periodi), 0, 255);
        $inizi = array_filter(array_column($tutte, 'data_inizio'));
        $fini = array_filter(array_column($tutte, 'data_fine'));

        return $db->esegui(
            'UPDATE tutorato_incarichi SET docente_persona_id = ?, docente_titolo = ?, docente_nome = ?, docente_cognome = ?, docente_email = ?, docente_cf = ?,
                insegnamento_docente = ?, corso_laurea = ?, insegnamento_id = ?, insegnamento_codice = ?, ambito = ?, attivita = ?, ore = ?, compenso = ?, periodo = ?,
                data_inizio = ?, data_fine = ? WHERE id = ?',
            [$docente['persona_id'], $docente['titolo'], $docente['nome'], $docente['cognome'], $docente['email'], $docente['cf'],
             $prima['insegnamento'], $prima['corso_laurea'], $prima['insegnamento_id'], $prima['insegnamento_codice'], $prima['ambito'], $attivita === '' && !$una ? null : $attivita,
             $somma('ore'), $somma('compenso'), $periodo, $inizi ? min($inizi) : null, $fini ? max($fini) : null, $incaricoId]
        );
    }
}
