<?php

declare(strict_types=1);

namespace App\Pubblicazioni;

use App\Core\Database;

/**
 * Le modifiche fatte dagli operatori a una richiesta, lette dal registro delle operazioni (log_attivita) e scritte in parole:
 * «D · URL effettiva pubblicazione sito: «(vuoto)» → «https://…»», «Stato: Ricevuta → In lavorazione».
 * Le voci del registro le scrive ServizioPubblicazioni (azione «Richieste di pubblicazione: …», dettagli con «id» come primo campo).
 *
 * Le correzioni di chi controlla (azione «Richieste di pubblicazione: testi corretti», scritta da CorrezionePubblicazione) hanno i dettagli {id, titolo, cambi: {campo: {da, a}}} con i valori
 * INTERI di prima e di adesso (il contenuto è HTML già pulito): la scheda li mostra accorciati e senza tag (voce), la pagina del Direttore li mostra per intero (correzioni, riassuntoCorrezioni).
 */
final class RegistroModifiche
{
    private const PREFISSO = 'Richieste di pubblicazione: ';
    private const MAX_VALORE = 140;
    /** Il tipo di voce (dopo il prefisso) delle correzioni di chi controlla. */
    public const TIPO_CORREZIONE = 'testi corretti';

    public function __construct(private Database $db, private ?ConfigurazioneCampi $config = null)
    {
    }

    /**
     * Le voci del registro di una richiesta, dalla più recente.
     *
     * @param list<string>|null $soloColonne chi vede solo le sue colonne (ColonneDiChi::visibili): i valori delle altre non si mostrano; null = tutte
     * @return list<array{quando: string, chi: string, titolo: string, righe: list<string>}>
     */
    public function perRichiesta(int $id, int $limite = 100, ?array $soloColonne = null): array
    {
        if ($id <= 0) {
            return [];
        }
        $righe = $this->db->righe(
            "SELECT l.id, l.utente_id, l.azione, l.dettagli_json, l.data_ora, TRIM(CONCAT(COALESCE(u.nome, ''), ' ', COALESCE(u.cognome, ''))) AS chi
             FROM log_attivita l LEFT JOIN utenti u ON u.id = l.utente_id
             WHERE l.azione LIKE ? AND (l.dettagli_json LIKE ? OR l.dettagli_json = ?)
             ORDER BY l.id DESC LIMIT " . max(1, min(500, $limite)),
            [self::PREFISSO . '%', '{"id":' . $id . ',%', '{"id":' . $id . '}']
        );

        return array_map(function (array $r) use ($soloColonne): array {
            $v = self::voce((string) $r['azione'], (string) ($r['dettagli_json'] ?? ''), $this->config, $soloColonne);

            return [
                'quando' => (string) $r['data_ora'],
                'chi' => trim((string) ($r['chi'] ?? '')) !== '' ? trim((string) $r['chi']) : 'Utente #' . (int) $r['utente_id'],
                'titolo' => $v['titolo'],
                'righe' => $v['righe'],
            ];
        }, $righe);
    }

    /**
     * Una voce del registro in parole: un titolo breve e, per le modifiche, una riga per ogni colonna cambiata. Senza database.
     *
     * @param list<string>|null $soloColonne vedi perRichiesta (lo stato e l'uscita dal file Excel si vedono sempre)
     * @return array{titolo: string, righe: list<string>}
     */
    public static function voce(string $azione, string $dettagliJson, ?ConfigurazioneCampi $config = null, ?array $soloColonne = null): array
    {
        $dettagli = $dettagliJson !== '' ? json_decode($dettagliJson, true) : [];
        $dettagli = is_array($dettagli) ? $dettagli : [];
        $tipo = str_starts_with($azione, self::PREFISSO) ? substr($azione, strlen(self::PREFISSO)) : $azione;

        switch ($tipo) {
            case 'inviata al file Excel':
                $righe = [];
                $pre = array_values(array_filter((array) ($dettagli['precompilate'] ?? []), 'is_string'));
                if ($pre) {
                    $righe[] = 'Precompilate dai dati del docente: ' . implode(', ', array_map(fn (string $k): string => self::nomeColonna($k, $config), $pre)) . '.';
                }

                return ['titolo' => 'Inviata al file Excel', 'righe' => $righe];
            case 'tolta dal file Excel':
                return ['titolo' => 'Tolta dal file Excel', 'righe' => ['Le colonne compilate restano salvate.']];
            case 'riga aggiunta a mano':
                return ['titolo' => 'Riga aggiunta a mano', 'righe' => ['È entrata subito nel file Excel.']];
            case 'modifica':
                $righe = [];
                $altre = false;
                foreach ((array) ($dettagli['cambi'] ?? []) as $chiave => $cambio) {
                    if (!is_array($cambio)) {
                        continue;
                    }
                    if ($soloColonne !== null && !in_array($chiave, ['stato', 'nel_monitoraggio'], true) && !in_array((string) $chiave, $soloColonne, true)) {
                        $altre = true;
                        continue;
                    }
                    $righe[] = self::rigaCambio((string) $chiave, $cambio['da'] ?? null, $cambio['a'] ?? null, $config);
                }
                if ($altre) {
                    $righe[] = 'Modificate anche colonne non assegnate a te.';
                }

                return ['titolo' => 'Modifica', 'righe' => $righe];
            case self::TIPO_CORREZIONE:
                $righe = [];
                foreach ((array) ($dettagli['cambi'] ?? []) as $chiave => $cambio) {
                    if (is_array($cambio)) {
                        $righe[] = self::nomeCampo((string) $chiave, $config) . ': ' . self::valore(self::testoDi((string) $chiave, $cambio['da'] ?? null)) . ' → ' . self::valore(self::testoDi((string) $chiave, $cambio['a'] ?? null));
                    }
                }

                return ['titolo' => 'Testi corretti da chi controlla', 'righe' => $righe];
            default:
                return ['titolo' => $tipo !== '' ? ucfirst($tipo) : 'Operazione', 'righe' => []];
        }
    }

    /**
     * Le correzioni di chi controlla a una richiesta, dalla più vecchia alla più recente, con i valori INTERI di prima e di adesso (il contenuto è HTML già pulito al momento di salvare, ma
     * chi lo mostra lo ripulisce di nuovo).
     *
     * @return list<array{quando: string, chi: string, cambi: array<string, array{da: string, a: string}>}>
     */
    public function correzioni(int $id): array
    {
        if ($id <= 0) {
            return [];
        }
        $righe = $this->db->righe(
            "SELECT l.id, l.utente_id, l.dettagli_json, l.data_ora, TRIM(CONCAT(COALESCE(u.nome, ''), ' ', COALESCE(u.cognome, ''))) AS chi
             FROM log_attivita l LEFT JOIN utenti u ON u.id = l.utente_id
             WHERE l.azione = ? AND l.dettagli_json LIKE ? ORDER BY l.id",
            [self::PREFISSO . self::TIPO_CORREZIONE, '{"id":' . $id . ',%']
        );
        $out = [];
        foreach ($righe as $r) {
            $dettagli = json_decode((string) ($r['dettagli_json'] ?? ''), true);
            $cambi = [];
            foreach (is_array($dettagli) ? (array) ($dettagli['cambi'] ?? []) : [] as $chiave => $c) {
                if (is_array($c)) {
                    $cambi[(string) $chiave] = ['da' => (string) ($c['da'] ?? ''), 'a' => (string) ($c['a'] ?? '')];
                }
            }
            if ($cambi !== []) {
                $out[] = ['quando' => (string) $r['data_ora'], 'chi' => trim((string) ($r['chi'] ?? '')) !== '' ? trim((string) $r['chi']) : 'Chi controlla', 'cambi' => $cambi];
            }
        }

        return $out;
    }

    /**
     * Il risultato netto di tutte le correzioni (senza database): per ogni campo, il valore di PRIMA della prima correzione e quello di DOPO l'ultima; un campo tornato com'era non c'è.
     * «chi» sono le persone che hanno corretto, nell'ordine in cui lo hanno fatto, senza ripetizioni.
     *
     * @param list<array{quando: string, chi: string, cambi: array<string, array{da: string, a: string}>}> $correzioni come le dà correzioni()
     * @return array{chi: list<string>, campi: list<array{chiave: string, da: string, a: string}>}
     */
    public static function riassuntoCorrezioni(array $correzioni): array
    {
        $chi = [];
        $campi = [];
        foreach ($correzioni as $c) {
            if (!in_array($c['chi'], $chi, true)) {
                $chi[] = $c['chi'];
            }
            foreach ($c['cambi'] as $chiave => $cambio) {
                $campi[$chiave] = ['da' => $campi[$chiave]['da'] ?? $cambio['da'], 'a' => $cambio['a']];
            }
        }
        $out = [];
        foreach ($campi as $chiave => $v) {
            if ($v['da'] !== $v['a']) {
                $out[] = ['chiave' => (string) $chiave, 'da' => $v['da'], 'a' => $v['a']];
            }
        }

        return ['chi' => $chi, 'campi' => $out];
    }

    /** Il nome di un campo del form come lo legge chi guarda («Titolo», «Contenuto»…): l'etichetta di adesso (la chiave stessa se non è un campo noto). */
    public static function nomeCampo(string $chiave, ?ConfigurazioneCampi $config = null): string
    {
        $config ??= ConfigurazioneCampi::predefinita();

        return $config->campo($chiave)['etichetta'] ?? $chiave;
    }

    /** Il valore di un campo per la scheda: il contenuto è HTML e qui diventa testo semplice (senza tag), così nel registro non finisce mai markup. */
    private static function testoDi(string $chiave, mixed $v): string
    {
        $t = (string) ($v ?? '');
        if ($chiave === 'contenuto') {
            $t = html_entity_decode(strip_tags((string) preg_replace('#<br\s*/?>|</p>\s*<p[^>]*>#i', "\n", $t)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        return $t;
    }

    /** «D · URL effettiva pubblicazione sito» dalla chiave della colonna, con l'intestazione di adesso (la chiave stessa se non è una colonna nota). */
    public static function nomeColonna(string $chiave, ?ConfigurazioneCampi $config = null): string
    {
        $config ??= ConfigurazioneCampi::predefinita();
        $c = $config->colonna($chiave);
        if ($c === null) {
            // una colonna nuova (y_<n>) che l'amministratore ha poi eliminato: il registro la ricorda, ma non ne conosce più il nome
            return ConfigurazioneCampi::eColonnaNuova($chiave) ? 'Colonna eliminata' : $chiave;
        }
        $etichetta = $config->etichettaColonna($chiave);

        return $c['lettera'] !== '' ? $c['lettera'] . ' · ' . $etichetta : $etichetta;
    }

    private static function rigaCambio(string $chiave, mixed $da, mixed $a, ?ConfigurazioneCampi $config = null): string
    {
        if ($chiave === 'nel_monitoraggio') {
            return 'La riga è uscita dal file Excel.';
        }
        if ($chiave === 'stato') {
            return 'Stato: ' . (Costanti::STATI[(string) $da] ?? (string) $da) . ' → ' . (Costanti::STATI[(string) $a] ?? (string) $a);
        }

        return self::nomeColonna($chiave, $config) . ': ' . self::valore($da) . ' → ' . self::valore($a);
    }

    private static function valore(mixed $v): string
    {
        $t = trim((string) preg_replace('/\s*\R\s*/u', ' · ', (string) ($v ?? '')));
        if ($t === '') {
            return '(vuoto)';
        }

        return '«' . (mb_strlen($t) > self::MAX_VALORE ? mb_substr($t, 0, self::MAX_VALORE) . '…' : $t) . '»';
    }
}
