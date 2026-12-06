<?php

declare(strict_types=1);

namespace App\Risorse;

use DateTimeImmutable;

/**
 * I servizi e le analisi dei laboratori (R8: i «Prodotti/servizi» di LibreBooking), con la quantità richiesta e il tempo indicativo.
 *
 *  - Gestione (pannello e «Gestisci la risorsa», STESSA validazione): un elenco per risorsa, nome + descrizione breve + quantità massima per prenotazione
 *    (vuota = nessun limite) + giorni lavorativi indicativi (vuoti = non detto) + attivo, nell'ordine in cui si mostrano. salvaDaModulo() legge le righe
 *    parallele del modulo (sv_id[], sv_nome[], sv_descr[], sv_max[], sv_giorni[], sv_attivo[]), le controlla e scrive solo se tutto è a posto;
 *    copiaDa() copia l'elenco di un'altra risorsa. Il numero di campioni delle prenotazioni a orario è una scelta della risorsa (chiede_campioni).
 *  - Scelta (modulo di prenotazione a orario e di richiesta a campioni): leggi() controlla il modulo (sv_scelto[ID], sv_qta[ID], numero_campioni) CONTRO
 *    L'ELENCO DELLA RISORSA, mai contro quello che dice il browser: una risorsa con servizi attivi ne vuole almeno uno, la quantità è un intero da 1 al
 *    massimo del servizio (vuota = 1), un servizio di un'altra risorsa o spento non conta. La scelta esce con il nome e i giorni copiati: si salva così.
 *  - Tempo indicativo: il massimo dei giorni lavorativi dei servizi scelti (giorniMassimi) e la data di consegna che ne viene (consegnaProposta: oggi più
 *    quei giorni lavorativi, sabato e domenica esclusi), che il referente cambia come vuole.
 * Una risorsa a «dal… al…» (un mezzo) non ha servizi: la sezione non si mostra e il modulo non li chiede.
 */
final class ServizioServiziRisorsa
{
    public const MAX_SERVIZI = 100;
    public const MAX_QUANTITA = 9999;
    public const MAX_GIORNI = 365;

    public function __construct(private ServiziRisorsaRepository $servizi, private RisorsaRepository $risorse)
    {
    }

    // ───────────────────────────── Gestione ─────────────────────────────

    /**
     * Le righe dell'editor di una risorsa (tutte, anche quelle spente).
     *
     * @return list<array{id: int, nome: string, descrizione: string, max: string, giorni: string, attivo: int}>
     */
    public function righeEditor(int $risorsaId): array
    {
        $out = [];
        foreach ($this->servizi->elenco($risorsaId) as $s) {
            $out[] = [
                'id' => (int) $s['id'], 'nome' => (string) $s['nome'], 'descrizione' => (string) $s['descrizione'],
                'max' => $s['quantita_max'] !== null ? (string) (int) $s['quantita_max'] : '', 'giorni' => $s['giorni_stimati'] !== null ? (string) (int) $s['giorni_stimati'] : '',
                'attivo' => (int) $s['attivo'] === 1 ? 1 : 0,
            ];
        }

        return $out;
    }

    /**
     * Le righe dell'editor come le ha scritte chi ha inviato il modulo (per riaprirlo dopo un errore senza perdere il lavoro). Righe senza nome comprese: quelle non
     * si salvano ma chi le ha aggiunte le ritrova.
     *
     * @param array<string, mixed> $post
     * @return list<array{id: int, nome: string, descrizione: string, max: string, giorni: string, attivo: int}>
     */
    public static function righeDalModulo(array $post): array
    {
        $out = [];
        foreach ((array) ($post['sv_nome'] ?? []) as $i => $nome) {
            $out[] = [
                'id' => max(0, (int) ($post['sv_id'][$i] ?? 0)), 'nome' => mb_substr(trim((string) $nome), 0, 255), 'descrizione' => mb_substr(trim((string) ($post['sv_descr'][$i] ?? '')), 0, 500),
                'max' => trim((string) ($post['sv_max'][$i] ?? '')), 'giorni' => trim((string) ($post['sv_giorni'][$i] ?? '')), 'attivo' => ($post['sv_attivo'][$i] ?? '1') === '1' ? 1 : 0,
            ];
        }

        return $out;
    }

    /**
     * Controlla e salva i servizi di una risorsa dal modulo (e se il modulo di prenotazione chiede i campioni, per le risorse a orario). Se qualcosa non va non si scrive
     * niente. Ritorna gli errori (vuoti = salvato).
     *
     * @param array<string, mixed> $risorsa riga di RisorsaRepository::perId
     * @param array<string, mixed> $post
     * @return list<string>
     */
    public function salvaDaModulo(array $risorsa, array $post): array
    {
        if ((string) ($risorsa['modalita'] ?? 'orario') === 'periodo') {
            return ['Un mezzo non ha servizi: si prenota dal giorno e ora di inizio a quelli di fine.'];
        }
        $righe = [];
        $errori = [];
        $nomi = [];
        foreach (self::righeDalModulo($post) as $r) {
            if ($r['nome'] === '') {
                continue;   // una riga lasciata vuota non si salva
            }
            $max = null;
            if ($r['max'] !== '') {
                if (preg_match('/^\d{1,4}$/', $r['max']) !== 1 || (int) $r['max'] < 1) {
                    $errori[] = '«' . $r['nome'] . '»: la quantità massima è un numero da 1 a ' . self::MAX_QUANTITA . ' (vuota = nessun limite).';
                } else {
                    $max = (int) $r['max'];
                }
            }
            $giorni = null;
            if ($r['giorni'] !== '') {
                if (preg_match('/^\d{1,3}$/', $r['giorni']) !== 1 || (int) $r['giorni'] < 1 || (int) $r['giorni'] > self::MAX_GIORNI) {
                    $errori[] = '«' . $r['nome'] . '»: i giorni lavorativi sono un numero da 1 a ' . self::MAX_GIORNI . ' (vuoti = non detto).';
                } else {
                    $giorni = (int) $r['giorni'];
                }
            }
            $chiave = mb_strtolower($r['nome']);
            if (isset($nomi[$chiave])) {
                $errori[] = '«' . $r['nome'] . '» c\'è due volte.';
            }
            $nomi[$chiave] = true;
            $righe[] = ['id' => $r['id'], 'nome' => $r['nome'], 'descrizione' => $r['descrizione'], 'quantita_max' => $max, 'giorni_stimati' => $giorni, 'attivo' => $r['attivo']];
        }
        if (count($righe) > self::MAX_SERVIZI) {
            $errori[] = 'Al massimo ' . self::MAX_SERVIZI . ' servizi per risorsa.';
        }
        if ($errori !== []) {
            return $errori;
        }
        $rid = (int) $risorsa['id'];
        $this->servizi->sostituisci($rid, $righe);
        if ((string) ($risorsa['modalita'] ?? 'orario') !== 'richiesta') {
            $this->servizi->impostaChiedeCampioni($rid, !empty($post['chiede_campioni']));
        }

        return [];
    }

    /** Copia i servizi di un'altra risorsa al posto di quelli di questa. Ritorna false se l'altra non ne ha (o è la stessa) e non si cambia niente. */
    public function copiaDa(int $risorsaId, int $daId): bool
    {
        if ($risorsaId === $daId || $this->risorse->perId($daId) === null) {
            return false;
        }
        $righe = [];
        foreach ($this->servizi->elenco($daId) as $s) {
            $righe[] = ['id' => 0, 'nome' => (string) $s['nome'], 'descrizione' => (string) $s['descrizione'], 'quantita_max' => $s['quantita_max'] !== null ? (int) $s['quantita_max'] : null,
                'giorni_stimati' => $s['giorni_stimati'] !== null ? (int) $s['giorni_stimati'] : null, 'attivo' => (int) $s['attivo']];
        }
        if ($righe === []) {
            return false;
        }
        // i servizi di questa risorsa si tolgono (le scelte già fatte tengono il nome) e arrivano quelli nuovi
        $this->servizi->sostituisci($risorsaId, $righe);

        return true;
    }

    /** Quanti servizi (anche spenti) ha la risorsa. */
    public function quanti(int $risorsaId): int
    {
        return $this->servizi->quanti($risorsaId);
    }

    // ───────────────────────────── Scelta ─────────────────────────────

    /**
     * I servizi attivi della risorsa (vuoto per un mezzo).
     *
     * @param array<string, mixed> $risorsa
     * @return list<array<string, mixed>>
     */
    public function attivi(array $risorsa): array
    {
        return (string) ($risorsa['modalita'] ?? 'orario') === 'periodo' ? [] : $this->servizi->elenco((int) $risorsa['id'], true);
    }

    /**
     * La risorsa vuole il numero di campioni nel modulo: sempre per una richiesta a campioni, se lo chiede per le prenotazioni a orario, mai per un mezzo.
     *
     * @param array<string, mixed> $risorsa
     */
    public static function chiedeCampioni(array $risorsa): bool
    {
        $modalita = (string) ($risorsa['modalita'] ?? 'orario');

        return $modalita === 'richiesta' || ($modalita === 'orario' && (int) ($risorsa['chiede_campioni'] ?? 0) === 1);
    }

    /**
     * Legge e controlla la scelta dal modulo di prenotazione o di richiesta. Ritorna scelte (da salvare), campioni (null se la risorsa non li chiede) ed errori.
     * Chi chiama NON scrive se ci sono errori.
     *
     * @param array<string, mixed> $risorsa riga di RisorsaRepository::perId
     * @param array<string, mixed> $post
     * @return array{scelte: list<array{servizio_id: ?int, nome: string, quantita: int, giorni: ?int}>, campioni: ?int, errori: list<string>}
     */
    public function leggi(array $risorsa, array $post): array
    {
        $errori = [];
        $scelte = [];
        $attivi = $this->attivi($risorsa);
        $scelti = (array) ($post['sv_scelto'] ?? []);
        $quantita = (array) ($post['sv_qta'] ?? []);
        foreach ($attivi as $s) {
            $id = (int) $s['id'];
            if (empty($scelti[$id])) {
                continue;
            }
            $testo = trim((string) ($quantita[$id] ?? ''));
            $q = 1;
            if ($testo !== '') {
                if (preg_match('/^\d{1,4}$/', $testo) !== 1 || (int) $testo < 1) {
                    $errori[] = '«' . $s['nome'] . '»: la quantità è un numero da 1 in su.';
                    continue;
                }
                $q = (int) $testo;
            }
            if ($s['quantita_max'] !== null && $q > (int) $s['quantita_max']) {
                $errori[] = '«' . $s['nome'] . '»: al massimo ' . (int) $s['quantita_max'] . ' per prenotazione.';
                continue;
            }
            $scelte[] = ['servizio_id' => $id, 'nome' => (string) $s['nome'], 'quantita' => $q, 'giorni' => $s['giorni_stimati'] !== null ? (int) $s['giorni_stimati'] : null];
        }
        if ($attivi !== [] && $scelte === [] && $errori === []) {
            $errori[] = 'Scegli almeno un servizio o un\'analisi.';
        }

        $campioni = null;
        if (self::chiedeCampioni($risorsa)) {
            $n = trim((string) ($post['numero_campioni'] ?? ''));
            if (preg_match('/^\d{1,4}$/', $n) !== 1 || (int) $n < 1) {
                $errori[] = 'Indica quanti campioni (un numero da 1 a ' . self::MAX_QUANTITA . ').';
            } else {
                $campioni = (int) $n;
            }
        }

        return ['scelte' => $scelte, 'campioni' => $campioni, 'errori' => $errori];
    }

    /**
     * I servizi della risorsa come righe da mostrare nel modulo, con quello che era già scelto (dopo un errore: sv_scelto e sv_qta del POST).
     *
     * @param array<string, mixed> $risorsa
     * @param array<string, mixed> $post
     * @return list<array{id: int, nome: string, descrizione: string, max: string, giorni: string, scelto: int, qta: string}>
     */
    public function righeModulo(array $risorsa, array $post = []): array
    {
        $scelti = (array) ($post['sv_scelto'] ?? []);
        $quantita = (array) ($post['sv_qta'] ?? []);
        $out = [];
        foreach ($this->attivi($risorsa) as $s) {
            $id = (int) $s['id'];
            $out[] = [
                'id' => $id, 'nome' => (string) $s['nome'], 'descrizione' => (string) $s['descrizione'],
                'max' => $s['quantita_max'] !== null ? (string) (int) $s['quantita_max'] : '', 'giorni' => $s['giorni_stimati'] !== null ? (string) (int) $s['giorni_stimati'] : '',
                'scelto' => !empty($scelti[$id]) ? 1 : 0, 'qta' => trim((string) ($quantita[$id] ?? '')),
            ];
        }

        return $out;
    }

    /**
     * Le scelte già salvate come se fossero un modulo inviato (sv_scelto[ID], sv_qta[ID]): serve a riaprire il modulo di modifica con le voci e le quantità di prima (le voci
     * tolte dall'elenco della risorsa non tornano, perché il modulo mostra solo quelle attive).
     *
     * @param list<array{servizio_id: ?int, nome: string, quantita: int, giorni: ?int}> $scelte
     * @return array{sv_scelto: array<int, string>, sv_qta: array<int, string>}
     */
    public static function postDaScelte(array $scelte): array
    {
        $post = ['sv_scelto' => [], 'sv_qta' => []];
        foreach ($scelte as $s) {
            if ($s['servizio_id'] !== null) {
                $post['sv_scelto'][$s['servizio_id']] = '1';
                $post['sv_qta'][$s['servizio_id']] = (string) $s['quantita'];
            }
        }

        return $post;
    }

    /**
     * Salva le scelte di una prenotazione a orario (e il suo numero di campioni, se la risorsa lo chiede). Per una serie di date si chiama per ognuna.
     *
     * @param list<array{servizio_id: ?int, nome: string, quantita: int, giorni: ?int}> $scelte
     */
    public function salvaPerPrenotazione(int $prenotazioneId, array $scelte, ?int $campioni): void
    {
        $this->servizi->salvaScelte($prenotazioneId, null, $scelte);
        $this->risorse->impostaNumeroCampioni($prenotazioneId, $campioni);
    }

    /** @param list<array{servizio_id: ?int, nome: string, quantita: int, giorni: ?int}> $scelte */
    public function salvaPerRichiesta(int $richiestaId, array $scelte): void
    {
        $this->servizi->salvaScelte(null, $richiestaId, $scelte);
    }

    /** @return list<array{servizio_id: ?int, nome: string, quantita: int, giorni: ?int}> */
    public function dellaRichiesta(int $richiestaId): array
    {
        return $this->servizi->scelteDellaRichiesta($richiestaId);
    }

    /** @return list<array{servizio_id: ?int, nome: string, quantita: int, giorni: ?int}> */
    public function dellaPrenotazione(int $prenotazioneId): array
    {
        return $this->servizi->scelteDellaPrenotazione($prenotazioneId);
    }

    /**
     * @param list<int> $ids
     * @return array<int, list<array{servizio_id: ?int, nome: string, quantita: int, giorni: ?int}>>
     */
    public function dellePrenotazioni(array $ids): array
    {
        return $this->servizi->scelteDelleP($ids);
    }

    /**
     * @param list<int> $ids
     * @return array<int, list<array{servizio_id: ?int, nome: string, quantita: int, giorni: ?int}>>
     */
    public function delleRichieste(array $ids): array
    {
        return $this->servizi->scelteDelleR($ids);
    }

    // ───────────────────────────── Testi e tempi ─────────────────────────────

    /**
     * «Nome ×quantità; Nome ×quantità»: come si scrivono le scelte negli elenchi, nelle email e negli export.
     *
     * @param list<array{servizio_id: ?int, nome: string, quantita: int, giorni: ?int}> $scelte
     */
    public static function testo(array $scelte): string
    {
        return implode('; ', array_map(static fn (array $s): string => $s['nome'] . ' ×' . $s['quantita'], $scelte));
    }

    /**
     * Il massimo dei giorni lavorativi dei servizi scelti; null se nessuno ne dice.
     *
     * @param list<array{servizio_id: ?int, nome: string, quantita: int, giorni: ?int}> $scelte
     */
    public static function giorniMassimi(array $scelte): ?int
    {
        $giorni = array_filter(array_map(static fn (array $s): ?int => $s['giorni'], $scelte), static fn (?int $g): bool => $g !== null);

        return $giorni === [] ? null : max($giorni);
    }

    /** «fino a 5 giorni lavorativi» / «fino a 1 giorno lavorativo». */
    public static function testoTempo(int $giorni): string
    {
        return 'fino a ' . $giorni . ($giorni === 1 ? ' giorno lavorativo' : ' giorni lavorativi');
    }

    /**
     * Oggi più $giorni giorni lavorativi (sabato e domenica non contano; le feste sì, le sa il referente). Y-m-d.
     */
    public static function aggiungiGiorniLavorativi(DateTimeImmutable $oggi, int $giorni): string
    {
        $d = $oggi->setTime(0, 0);
        while ($giorni > 0) {
            $d = $d->modify('+1 day');
            if ((int) $d->format('N') < 6) {
                --$giorni;
            }
        }

        return $d->format('Y-m-d');
    }

    /**
     * La data di consegna che si propone al referente quando prende in carico una richiesta: oggi più il massimo dei giorni lavorativi dei servizi scelti. Vuota se i servizi
     * non dicono i giorni.
     *
     * @param list<array{servizio_id: ?int, nome: string, quantita: int, giorni: ?int}> $scelte
     */
    public static function consegnaProposta(DateTimeImmutable $oggi, array $scelte): string
    {
        $g = self::giorniMassimi($scelte);

        return $g === null ? '' : self::aggiungiGiorniLavorativi($oggi, $g);
    }
}
