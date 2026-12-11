<?php

declare(strict_types=1);

namespace App\Pubblicazioni;

use App\Core\Database;

/**
 * Le richieste di pubblicazione (tabella pubblicazioni) e i loro file (pubblicazioni_allegati). Una riga è una richiesta del docente
 * (origine «form») o una riga aggiunta a mano dal pannello (origine «manuale»); nel_monitoraggio dice se è nella tabella di monitoraggio
 * (il file Excel). I controlli sui dati e sui permessi li fa ServizioPubblicazioni.
 *
 * I campi nuovi del form (x_<n>) e le colonne nuove degli operatori (y_<n>), aggiunti dall'amministratore (ConfigurazioneCampi, CampiAggiunti), non hanno una colonna
 * propria: i loro valori stanno nelle colonne JSON campi_extra_json e colonne_extra_json. Qui si scrivono e si leggono: le righe restituite hanno le chiavi x_<n> e y_<n>
 * come tutte le altre, così chi legge una riga non deve sapere dove sono salvate; inserisci() e aggiornaColonneOperatori() accettano le stesse chiavi.
 */
final class PubblicazioniRepository
{
    /** I campi che inserisci() accetta: quelli del docente, quelli di servizio e le colonne degli operatori. */
    private const CAMPI_INSERIMENTO = [
        'utente_id', 'richiedente', 'origine', 'stato', 'inviata_il', 'nel_monitoraggio', 'monitoraggio_dal', 'monitoraggio_da',
    ];

    public function __construct(private Database $db, private AllegatiPubblicazioni $file, private ?ConfigurazioneCampi $config = null)
    {
    }

    /**
     * Nuova riga. Ritorna l'id (0 se non riesce). I campi non ammessi si ignorano.
     *
     * @param array<string, mixed> $campi
     */
    public function inserisci(array $campi): int
    {
        $ammessi = array_merge(self::CAMPI_INSERIMENTO, RegolePubblicazione::CAMPI_DOCENTE, ColonneMonitoraggio::colonneOperatori(), ['campi_extra_json', 'colonne_extra_json']);
        $campi = array_intersect_key(self::incarta($campi), array_flip($ammessi));
        if ($campi === []) {
            return 0;
        }
        $nomi = array_keys($campi);

        return $this->db->inserisci(
            'INSERT INTO pubblicazioni (' . implode(', ', $nomi) . ') VALUES (' . implode(', ', array_fill(0, count($nomi), '?')) . ')',
            array_values($campi)
        );
    }

    /** @return array<string, mixed>|null */
    public function perId(int $id): ?array
    {
        $riga = $this->db->riga('SELECT * FROM pubblicazioni WHERE id = ?', [$id]);

        return $riga === null ? null : self::arricchisci($riga);
    }

    /**
     * La riga bloccata per una correzione: da chiamare DENTRO una transazione (Database::transazione). Chi arriva dopo aspetta che la transazione finisca e poi legge la riga già corretta.
     *
     * @return array<string, mixed>|null
     */
    public function perIdPerModifica(int $id): ?array
    {
        $riga = $this->db->riga('SELECT * FROM pubblicazioni WHERE id = ? FOR UPDATE', [$id]);

        return $riga === null ? null : self::arricchisci($riga);
    }

    /**
     * Scrive i testi corretti da chi controlla, SOLO se la richiesta è ancora «da controllare». Le colonne indicate sono solo quelle del docente (RegolePubblicazione::CAMPI_DOCENTE, senza «social»):
     * le altre chiavi si ignorano. I campi nuovi (x_<n>) cambiano solo le chiavi indicate nel JSON, le altre (anche quelle dei campi nascosti) restano com'erano; un valore vuoto toglie la chiave.
     * Da chiamare dentro la transazione che ha già bloccato la riga (perIdPerModifica).
     *
     * @param array<string, string|int|null> $campi colonna => nuovo valore
     * @param array<string, string> $extra chiave x_<n> => nuovo valore
     * @return int le righe cambiate (0 se non è più «da controllare» o niente da scrivere, -1 se la scrittura non è riuscita)
     */
    public function correggi(int $id, array $campi, array $extra): int
    {
        $campi = array_intersect_key($campi, array_flip(array_diff(RegolePubblicazione::CAMPI_DOCENTE, ['social'])));
        $set = [];
        $par = [];
        foreach ($campi as $k => $v) {
            $set[] = "`$k` = ?";
            $par[] = $v;
        }
        $extra = array_filter($extra, static fn (string $k): bool => ConfigurazioneCampi::eCampoNuovo($k), ARRAY_FILTER_USE_KEY);
        if ($extra) {
            $attuali = json_decode((string) ($this->db->valore('SELECT campi_extra_json FROM pubblicazioni WHERE id = ?', [$id]) ?? ''), true);
            $attuali = is_array($attuali) ? $attuali : [];
            foreach ($extra as $k => $v) {
                if (trim($v) === '') {
                    unset($attuali[$k]);
                } else {
                    $attuali[$k] = $v;
                }
            }
            $set[] = 'campi_extra_json = ?';
            $par[] = $attuali ? json_encode($attuali, JSON_UNESCAPED_UNICODE) : null;
        }
        if ($set === []) {
            return 0;
        }
        $par[] = $id;

        return $this->db->esegui('UPDATE pubblicazioni SET ' . implode(', ', $set) . " WHERE id = ? AND stato = 'da_rivedere'", $par);
    }

    /**
     * Elenco con filtri, dalla data dell'evento più recente.
     * $filtri: stato (una chiave di Costanti::STATI), dal / al («Y-m-d», sulla data dell'evento), testo (titolo, sottotitolo, richiedente, tag),
     * monitoraggio: 'si' = solo le righe nella tabella di monitoraggio, 'no' = solo quelle non ancora inviate, altro = tutte.
     *
     * @param array{stato?: string, dal?: string, al?: string, testo?: string, monitoraggio?: string} $filtri
     * @return list<array<string, mixed>>
     */
    public function elenco(array $filtri = []): array
    {
        $dove = [];
        $par = [];
        $stato = (string) ($filtri['stato'] ?? '');
        if (isset(Costanti::STATI[$stato])) {
            $dove[] = 'stato = ?';
            $par[] = $stato;
        }
        foreach (['dal' => '>=', 'al' => '<='] as $k => $op) {
            $v = (string) ($filtri[$k] ?? '');
            if (RegolePubblicazione::data($v)) {
                $dove[] = "data_evento $op ?";
                $par[] = $v;
            }
        }
        $testo = trim((string) ($filtri['testo'] ?? ''));
        if ($testo !== '') {
            $like = '%' . addcslashes($testo, '%_\\') . '%';
            $dove[] = '(titolo LIKE ? OR sottotitolo LIKE ? OR richiedente LIKE ? OR tag LIKE ?)';
            array_push($par, $like, $like, $like, $like);
        }
        $m = (string) ($filtri['monitoraggio'] ?? '');
        if ($m === 'si') {
            $dove[] = 'nel_monitoraggio = 1';
        } elseif ($m === 'no') {
            $dove[] = 'nel_monitoraggio = 0';
        }

        return array_map([self::class, 'arricchisci'], $this->db->righe(
            'SELECT * FROM pubblicazioni' . ($dove ? ' WHERE ' . implode(' AND ', $dove) : '') . ' ORDER BY data_evento DESC, id DESC',
            $par
        ));
    }

    /**
     * Se la richiesta è tra quelle degli operatori: approvata dal Direttore (o arrivata senza approvazione). Non lo sono quelle in uno dei tre passaggi dell'approvazione
     * e quelle respinte da chi approva, che si riconoscono dal motivo: è obbligatorio per respingere, mentre chi segna «Respinta»
     * dalla scheda del pannello non ne scrive uno. Finché non lo è, lo stato non si cambia dalla scheda.
     *
     * @param array<string, mixed> $p la riga di pubblicazioni
     */
    public static function approvata(array $p): bool
    {
        $stato = (string) ($p['stato'] ?? '');

        return !in_array($stato, Costanti::STATI_DI_ATTESA, true) && !($stato === 'respinta' && trim((string) ($p['respinta_motivo'] ?? '')) !== '');
    }

    /**
     * Quante richieste aspettano qualcuno, contate nel database (senza leggere le righe). Le stesse definizioni della pagina delle richieste:
     * - ricevute: stato «ricevuta» e non ancora nel file Excel (da guardare); giorni = da quanti giorni aspetta la più vecchia (da inviata_il);
     * - lavorazione: stato «in lavorazione» e non ancora nel file Excel;
     * - da_completare: righe nel file Excel con almeno una colonna degli operatori VISIBILE vuota (NULL o solo spazi, come Completamento::mancanti: una colonna
     *   nascosta dall'amministratore non conta, e i due conteggi restano uguali).
     *
     *
     * @param list<string>|null $sole le sole colonne che contano per «da_completare» (quelle di chi guarda); null = tutte
     * @return array{ricevute: int, lavorazione: int, da_completare: int, giorni: int}
     */
    public function contaDaFare(?array $sole = null): array
    {
        $vuote = [];
        $colonne = ($this->config ?? ConfigurazioneCampi::predefinita())->colonneOperatori();
        if ($sole !== null) {
            $colonne = array_intersect($colonne, $sole); // nella query entrano solo nomi di colonne che esistono
        }
        foreach ($colonne as $k) {
            // le chiavi vengono da ColonneMonitoraggio o sono y_<n> (ConfigurazioneCampi le controlla): nomi sicuri. Una colonna nuova (y_<n>) sta nel JSON colonne_extra_json
            $valore = ConfigurazioneCampi::eColonnaNuova($k) ? "JSON_UNQUOTE(JSON_EXTRACT(colonne_extra_json, '\$.$k'))" : "`$k`";
            $vuote[] = "($valore IS NULL OR $valore REGEXP '^[[:space:]]*$')";
        }
        $r = $this->db->riga(
            "SELECT
                SUM(nel_monitoraggio = 0 AND stato = 'ricevuta') AS ricevute,
                SUM(nel_monitoraggio = 0 AND stato = 'lavorazione') AS lavorazione,
                SUM(nel_monitoraggio = 1 AND (" . ($vuote ? implode(' OR ', $vuote) : '0') . ")) AS da_completare,
                DATEDIFF(NOW(), MIN(CASE WHEN nel_monitoraggio = 0 AND stato = 'ricevuta' THEN inviata_il END)) AS giorni
             FROM pubblicazioni"
        );

        return [
            'ricevute' => (int) ($r['ricevute'] ?? 0),
            'lavorazione' => (int) ($r['lavorazione'] ?? 0),
            'da_completare' => (int) ($r['da_completare'] ?? 0),
            'giorni' => max(0, (int) ($r['giorni'] ?? 0)),
        ];
    }

    /** Le richieste inviate da un docente, dalla più recente. @return list<array<string, mixed>> */
    public function delUtente(int $utenteId): array
    {
        return array_map([self::class, 'arricchisci'], $this->db->righe('SELECT * FROM pubblicazioni WHERE utente_id = ? ORDER BY inviata_il DESC, id DESC', [$utenteId]));
    }

    /**
     * Scrive le colonne degli operatori indicate (le altre chiavi si ignorano; '' diventa NULL) e chi/quando ha modificato.
     *
     * @param array<string, string|null> $colonne
     */
    public function aggiornaColonneOperatori(int $id, array $colonne, int $da, string $quando): void
    {
        $nuove = [];
        foreach ($colonne as $k => $v) {
            if (ConfigurazioneCampi::eColonnaNuova((string) $k)) {
                $nuove[(string) $k] = $v;
                unset($colonne[$k]);
            }
        }
        $colonne = array_intersect_key($colonne, array_flip(ColonneMonitoraggio::colonneOperatori()));
        if ($colonne === [] && $nuove === []) {
            return;
        }
        $set = [];
        $par = [];
        foreach ($colonne as $k => $v) {
            $set[] = "$k = ?";
            $par[] = ($v === null || trim($v) === '') ? null : $v;
        }
        if ($nuove) {
            // le colonne nuove: si cambiano solo le chiavi indicate, le altre restano com'erano; un valore vuoto toglie la chiave
            $attuali = json_decode((string) ($this->db->valore('SELECT colonne_extra_json FROM pubblicazioni WHERE id = ?', [$id]) ?? ''), true);
            $attuali = is_array($attuali) ? $attuali : [];
            foreach ($nuove as $k => $v) {
                if ($v === null || trim((string) $v) === '') {
                    unset($attuali[$k]);
                } else {
                    $attuali[$k] = (string) $v;
                }
            }
            $set[] = 'colonne_extra_json = ?';
            $par[] = $attuali ? json_encode($attuali, JSON_UNESCAPED_UNICODE) : null;
        }
        array_push($par, $quando, $da, $id);
        $this->db->esegui('UPDATE pubblicazioni SET ' . implode(', ', $set) . ', modificata_il = ?, modificata_da = ? WHERE id = ?', $par);
    }

    /**
     * Precompila le colonne degli operatori indicate solo dove sono ancora vuote (NULL o ''): quanto già scritto non si tocca.
     * Non cambia modificata_il/da (non è una modifica di un operatore).
     *
     * @param array<string, string> $valori
     * @return bool false se una delle scritture non è riuscita (chi la usa in una transazione deve annullare tutto)
     */
    public function precompila(int $id, array $valori): bool
    {
        $riuscita = true;
        foreach (array_intersect_key($valori, array_flip(ColonneMonitoraggio::colonneOperatori())) as $k => $v) {
            $riuscita = $this->db->esegui("UPDATE pubblicazioni SET $k = ? WHERE id = ? AND ($k IS NULL OR $k = '')", [$v, $id]) >= 0 && $riuscita;
        }

        return $riuscita;
    }

    public function cambiaStato(int $id, string $stato, int $da, string $quando): void
    {
        if (isset(Costanti::STATI[$stato])) {
            $this->db->esegui('UPDATE pubblicazioni SET stato = ?, modificata_il = ?, modificata_da = ? WHERE id = ?', [$stato, $quando, $da, $id]);
        }
    }

    /** Mette la riga nella tabella di monitoraggio (con chi e da quando) o la toglie (le colonne degli operatori restano salvate). */
    public function impostaMonitoraggio(int $id, bool $dentro, ?int $da, ?string $quando): void
    {
        $this->db->esegui(
            'UPDATE pubblicazioni SET nel_monitoraggio = ?, monitoraggio_dal = ?, monitoraggio_da = ? WHERE id = ?',
            [$dentro ? 1 : 0, $dentro ? $quando : null, $dentro ? $da : null, $id]
        );
    }

    /** Un file della richiesta. Ritorna l'id. */
    public function inserisciAllegato(int $pubblicazioneId, string $tipo, string $nomeOriginale, string $percorso, int $dimensione, string $quando): int
    {
        return $this->db->inserisci(
            'INSERT INTO pubblicazioni_allegati (pubblicazione_id, tipo, nome_originale, percorso, dimensione, caricato_il) VALUES (?, ?, ?, ?, ?, ?)',
            [$pubblicazioneId, $tipo, mb_substr($nomeOriginale, 0, 255), $percorso, $dimensione, $quando]
        );
    }

    /** @return list<array<string, mixed>> i file della richiesta: prima la locandina, poi la copertina per i social, gli altri allegati e le immagini, nell'ordine di caricamento */
    public function allegati(int $pubblicazioneId): array
    {
        return $this->db->righe("SELECT * FROM pubblicazioni_allegati WHERE pubblicazione_id = ? ORDER BY FIELD(tipo, 'locandina', 'social', 'allegato', 'immagine'), id", [$pubblicazioneId]);
    }

    /** Un file, solo se appartiene a quella richiesta. @return array<string, mixed>|null */
    public function allegato(int $pubblicazioneId, int $allegatoId): ?array
    {
        return $this->db->riga('SELECT * FROM pubblicazioni_allegati WHERE id = ? AND pubblicazione_id = ?', [$allegatoId, $pubblicazioneId]);
    }

    /** Elimina la riga, i suoi file dal disco e (a cascata) le righe dei file. False se la riga non c'era. */
    public function elimina(int $id): bool
    {
        $percorsi = array_map(static fn (array $a): string => (string) $a['percorso'], $this->allegati($id));
        if ($this->db->esegui('DELETE FROM pubblicazioni WHERE id = ?', [$id]) <= 0) {
            return false;
        }
        foreach ($percorsi as $p) {
            $this->file->elimina($p);
        }

        return true;
    }

    /**
     * Aggiunge alla riga i valori dei campi nuovi (x_<n>) e delle colonne nuove (y_<n>), che nel database stanno in due colonne JSON. Le colonne vere non si toccano.
     *
     * @param array<string, mixed> $riga
     * @return array<string, mixed>
     */
    private static function arricchisci(array $riga): array
    {
        foreach (['campi_extra_json', 'colonne_extra_json'] as $colonna) {
            $json = $riga[$colonna] ?? null;
            $valori = is_string($json) && $json !== '' ? json_decode($json, true) : null;
            if (!is_array($valori)) {
                continue;
            }
            foreach ($valori as $k => $v) {
                if ((ConfigurazioneCampi::eCampoNuovo((string) $k) || ConfigurazioneCampi::eColonnaNuova((string) $k)) && is_scalar($v)) {
                    $riga[(string) $k] = (string) $v;
                }
            }
        }

        return $riga;
    }

    /**
     * Mette i valori delle chiavi x_<n> e y_<n> di $campi nelle colonne JSON (solo quelli compilati) e li toglie dall'elenco: il resto non cambia.
     *
     * @param array<string, mixed> $campi
     * @return array<string, mixed>
     */
    private static function incarta(array $campi): array
    {
        $campiNuovi = [];
        $colonneNuove = [];
        foreach ($campi as $k => $v) {
            $k = (string) $k;
            $compilato = $v !== null && trim((string) $v) !== '';
            if (ConfigurazioneCampi::eCampoNuovo($k)) {
                unset($campi[$k]);
                if ($compilato) {
                    $campiNuovi[$k] = (string) $v;
                }
            } elseif (ConfigurazioneCampi::eColonnaNuova($k)) {
                unset($campi[$k]);
                if ($compilato) {
                    $colonneNuove[$k] = (string) $v;
                }
            }
        }
        if ($campiNuovi) {
            $campi['campi_extra_json'] = (string) json_encode($campiNuovi, JSON_UNESCAPED_UNICODE);
        }
        if ($colonneNuove) {
            $campi['colonne_extra_json'] = (string) json_encode($colonneNuove, JSON_UNESCAPED_UNICODE);
        }

        return $campi;
    }
}
