<?php

declare(strict_types=1);

namespace App\Risorse;

use App\Core\Orologio;
use App\Infrastructure\Audit\AuditLog;

/**
 * La SCHEDA DI UNA PRENOTAZIONE a orario (prenotazione_risorsa.php?c=CODICE, R9): chi la vede, che cosa può farne e tutto quello che la scheda racconta. Qui sta la
 * regola di chi decide; le pagine (PaginaPrenotazioneRisorsa e la scheda dei mezzi, PaginaMezzo) leggono, chiamano e mostrano.
 *
 *  - Chi la vede: chi ha prenotato, un altro conducente indicato (email verificata) e chi gestisce la risorsa (amministratore, gestore dell'area, referente): la
 *    stessa regola della scheda del viaggio (ServizioMezzo::puoOperare). Chiunque altro, anche con il codice giusto, trova lo stesso 403.
 *  - Si decide SOLO da qui: Approva e Rifiuta (il motivo è obbligatorio e va nell'email a chi ha prenotato), Annulla (con un motivo facoltativo). Decide chi gestisce
 *    l'area (amministratore o gestore dell'area) e il referente abilitato ad approvare (puo_approvare). Chi ha prenotato può solo annullare, finché la prenotazione
 *    non è cominciata (e il mezzo non è stato ritirato). Ogni azione si ricontrolla qui, anche per un POST fatto a mano; negli elenchi non ci sono più i pulsanti.
 *  - «Tutta la serie» (prenotazioni ripetute ogni settimana): chi decide può applicare l'azione a tutte quelle non ancora finite.
 *  - La cronologia viene dalla prenotazione (inviata, ritirato, riconsegnato) e dalla tabella dei messaggi (R10, ServizioMessaggiPrenotazione): ogni azione vi scrive una riga
 *    («Approvata da…», con il motivo). Ogni azione resta anche nel registro delle operazioni, ma per il controllo: la cronologia non lo legge.
 * Le email partono da ServizioRisorse::cambiaStato (a chi ha prenotato se decide chi gestisce, ai gestori se annulla chi ha prenotato).
 */
final class ServizioSchedaPrenotazione
{
    /** azione => [testo del pulsante, stato nuovo, come si scrive nel registro e nella cronologia] */
    public const AZIONI = [
        'approva' => ['Approva', 'confermata', 'approvata'],
        'rifiuta' => ['Rifiuta', 'rifiutata', 'rifiutata'],
        'annulla' => ['Annulla la prenotazione', 'annullata', 'annullata'],
    ];

    public function __construct(
        private RisorsaRepository $risorse,
        private ServizioRisorse $servizio,
        private ServizioMezzo $mezzo,
        private PermessiRisorsa $permessi,
        private ServizioResponsabiliRisorse $responsabili,
        private ServizioServiziRisorsa $servizi,
        private ServizioContatoriRisorse $contatori,
        private Orologio $orologio,
        private AuditLog $registro,
        private ServizioMessaggiPrenotazione $messaggi,
    ) {
    }

    /** @return array<string, mixed>|null la prenotazione (con risorsa e area) per codice, con risorsa_riga; null se il codice non c'è */
    public function perCodice(string $codice): ?array
    {
        $p = $codice !== '' ? $this->risorse->prenotazione($codice) : null;
        if ($p === null) {
            return null;
        }
        $r = $this->risorse->perId((int) $p['risorsa_id']);

        return $r !== null ? $p + ['risorsa_riga' => $r] : null;
    }

    /**
     * La prenotazione è di un mezzo prenotato «dal… al…» o di un mezzo con il ritiro e la riconsegna accesi (anche a orario, D2)? Allora la sua scheda è quella del
     * viaggio (prenotazione_mezzo.php), dove ci sono i pulsanti del ritiro e della riconsegna.
     *
     * @param array<string, mixed> $p con risorsa_riga
     */
    public function eMezzo(array $p): bool
    {
        return $this->mezzo->eAPeriodo($p) || $this->mezzo->haRitiro($p);
    }

    /**
     * Chi vede la scheda: chi ha prenotato, un altro conducente indicato (email verificata), chi gestisce la risorsa.
     *
     * @param array<string, mixed>|null $utente
     * @param array<string, mixed> $p
     */
    public function puoVedere(?array $utente, array $p): bool
    {
        return $this->mezzo->puoOperare($utente, $p);
    }

    /**
     * Chi decide (approva, rifiuta, annulla per conto di chi ha prenotato): l'amministratore, chi gestisce l'area della risorsa e il referente abilitato ad approvare.
     * Il referente che non può approvare vede la scheda ma non i pulsanti.
     *
     * @param array<string, mixed>|null $utente
     * @param array<string, mixed> $p
     */
    public function puoDecidere(?array $utente, array $p): bool
    {
        $risorsa = ['id' => (int) $p['risorsa_id'], 'pagina_id' => (int) $p['pagina_id']];

        return $this->permessi->gestisceLArea($utente, $risorsa) || $this->responsabili->responsabileDi($utente, (int) $p['risorsa_id'], true);
    }

    /** L'utente è chi ha fatto la prenotazione (non un altro conducente)? @param array<string, mixed>|null $utente @param array<string, mixed> $p */
    public function eChiHaPrenotato(?array $utente, array $p): bool
    {
        return $utente !== null && !empty($utente['id']) && (int) ($p['utente_id'] ?? 0) === (int) $utente['id'];
    }

    /** L'utente gestisce la risorsa (anche il solo referente senza il permesso di approvare)? @param array<string, mixed>|null $utente @param array<string, mixed> $p */
    public function gestisce(?array $utente, array $p): bool
    {
        return $this->permessi->puoGestire($utente, ['id' => (int) $p['risorsa_id'], 'pagina_id' => (int) $p['pagina_id']]);
    }

    /** L'utente gestisce l'AREA della risorsa (ha l'elenco nel pannello)? @param array<string, mixed>|null $utente @param array<string, mixed> $p */
    public function gestisceLArea(?array $utente, array $p): bool
    {
        return $this->permessi->gestisceLArea($utente, ['id' => (int) $p['risorsa_id'], 'pagina_id' => (int) $p['pagina_id']]);
    }

    /**
     * Le azioni che l'utente può fare ORA su questa prenotazione (le chiavi di AZIONI): approva e rifiuta solo se è da approvare, annulla se è da approvare o
     * confermata; mai su una prenotazione già finita né su un mezzo già ritirato. Chi ha prenotato annulla solo prima dell'inizio.
     *
     * @param array<string, mixed>|null $utente
     * @param array<string, mixed> $p
     * @return list<string>
     */
    public function azioniPer(?array $utente, array $p): array
    {
        if (!in_array((string) $p['stato'], ['confermata', 'da_approvare'], true)) {
            return [];
        }
        $adesso = $this->orologio->adesso()->getTimestamp();
        if ((int) strtotime((string) $p['fine']) < $adesso || !empty($p['ritirata_il'])) {
            return [];   // un mezzo già ritirato non si annulla più, nemmeno da chi gestisce: il viaggio c'è stato (e il diario anche)
        }
        if ($this->puoDecidere($utente, $p)) {
            return (string) $p['stato'] === 'da_approvare' ? ['approva', 'rifiuta', 'annulla'] : ['annulla'];
        }
        if ($this->eChiHaPrenotato($utente, $p) && (int) strtotime((string) $p['inizio']) > $adesso && empty($p['ritirata_il'])) {
            return ['annulla'];
        }

        return [];
    }

    /**
     * Le azioni di azioniPer() come righe per i moduli della scheda (la vista _decisione_prenotazione): testo, motivo (0 niente, 1 obbligatorio, 2 facoltativo),
     * se è un'azione che chiede conferma, la casella «tutta la serie» (per chi decide, se ci sono altre prenotazioni aperte) e quello che era già scritto dopo un errore.
     *
     * @param array<string, mixed>|null $utente
     * @param array<string, mixed> $p
     * @param array<string, mixed> $scritto azione, motivo e tutta_serie di un invio rifiutato
     * @return list<array{azione: string, testo: string, motivo: int, pericolo: int, valMotivo: string, serie: int, valSerie: int}>
     */
    public function moduli(?array $utente, array $p, array $scritto = []): array
    {
        $decide = $this->puoDecidere($utente, $p);
        $altre = $decide ? $this->altreDellaSerie($p) : 0;
        $righe = [];
        foreach ($this->azioniPer($utente, $p) as $a) {
            $righe[] = [
                'azione' => $a, 'testo' => self::AZIONI[$a][0], 'pericolo' => $a === 'annulla' ? 1 : 0,
                'motivo' => $a === 'rifiuta' ? 1 : ($a === 'annulla' && $decide ? 2 : 0),
                'valMotivo' => ($scritto['azione'] ?? '') === $a ? (string) ($scritto['motivo'] ?? '') : '',
                'serie' => $altre, 'valSerie' => ($scritto['azione'] ?? '') === $a && !empty($scritto['tutta_serie']) ? 1 : 0,
            ];
        }

        return $righe;
    }

    /** Le altre prenotazioni della stessa serie non ancora finite (oltre a questa)? Per offrire «vale per tutta la serie». @param array<string, mixed> $p */
    public function altreDellaSerie(array $p): int
    {
        if (empty($p['serie'])) {
            return 0;
        }

        return count(array_diff($this->risorse->idPrenotazioniDellaSerie((string) $p['serie'], (int) $p['risorsa_id']), [(int) $p['id']]));
    }

    /**
     * Approva, rifiuta o annulla. Ritorna [errore, quante]: con un errore non è cambiato niente. Il motivo del rifiuto è obbligatorio; la nota di chi annulla è
     * facoltativa; chi decide lo scrive e finisce nell'email. $tuttaLaSerie vale solo per chi decide.
     *
     * @param array<string, mixed>|null $utente
     * @return array{0: ?string, 1: int}
     */
    public function esegui(?array $utente, string $codice, string $azione, string $motivo = '', bool $tuttaLaSerie = false, string $ip = ''): array
    {
        $p = $this->perCodice($codice);
        if ($p === null || !$this->puoVedere($utente, $p)) {
            return ['Questa prenotazione non è tua.', 0];
        }
        if (!isset(self::AZIONI[$azione])) {
            return ['Azione non riconosciuta.', 0];
        }
        if (!in_array($azione, $this->azioniPer($utente, $p), true)) {
            return ['Questa azione non è possibile: la prenotazione è già stata gestita o è finita.', 0];
        }
        $motivo = mb_substr(trim($motivo), 0, 500);
        if ($azione === 'rifiuta' && $motivo === '') {
            return ['Scrivi il motivo del rifiuto: lo legge chi ha prenotato.', 0];
        }
        $daGestore = $this->puoDecidere($utente, $p);
        $ids = [(int) $p['id']];
        if ($tuttaLaSerie && $daGestore && !empty($p['serie'])) {
            $ids = $this->risorse->idPrenotazioniDellaSerie((string) $p['serie'], (int) $p['risorsa_id']);
            $ids = $ids === [] ? [(int) $p['id']] : $ids;
        }
        $riuscite = [];
        foreach ($ids as $i) {
            if ($this->servizio->cambiaStato($i, self::AZIONI[$azione][1], $daGestore, $daGestore ? $motivo : '')) {
                $riuscite[] = $i;
            }
        }
        $fatte = count($riuscite);
        if ($fatte === 0) {
            return ['La prenotazione è già stata gestita da qualcun altro.', 0];
        }
        // La riga della cronologia (R10): una per ogni prenotazione cambiata, con chi, che cosa e il motivo
        $chi = trim((string) ($utente['nome'] ?? '') . ' ' . (string) ($utente['cognome'] ?? ''));
        $riga = ucfirst(self::AZIONI[$azione][2]) . ($chi !== '' ? ' da ' . $chi : '') . ($fatte > 1 ? ' (insieme ad altre ' . ($fatte - 1) . ' della serie)' : '') . '.'
            . ($daGestore && $motivo !== '' ? ' Motivo: «' . $motivo . '».' : '');
        foreach ($riuscite as $i) {
            $this->messaggi->sistema($i, $utente, $riga);
        }
        $this->registro->registra((int) $utente['id'], 'Prenotazione risorsa: ' . self::AZIONI[$azione][2], array_filter(
            ['Risorsa' => (string) $p['risorsa_nome'], 'Codice' => (string) $p['codice'], 'Quante' => $fatte, 'Motivo' => $daGestore ? $motivo : ''],
            static fn (mixed $v): bool => $v !== ''
        ), $ip);

        return [null, $fatte];
    }

    /**
     * I servizi e le analisi scelti, il numero di campioni, le quantità dei contatori e le risposte ai campi, come coppie «domanda → risposta» per la scheda.
     *
     * @param array<string, mixed> $p
     * @return array{servizi: list<array{nome: string, quantita: int, giorni: string}>, tempo: string, campioni: string, quantita: string, risposte: list<array{domanda: string, risposta: string}>}
     */
    public function contenuto(array $p): array
    {
        $scelte = $this->servizi->dellaPrenotazione((int) $p['id']);
        $giorni = ServizioServiziRisorsa::giorniMassimi($scelte);
        $usi = $this->contatori->usi((int) $p['id']);

        return [
            'servizi' => array_map(static fn (array $s): array => ['nome' => $s['nome'], 'quantita' => $s['quantita'], 'giorni' => $s['giorni'] !== null ? (string) $s['giorni'] : ''], $scelte),
            'tempo' => $giorni !== null ? ServizioServiziRisorsa::testoTempo($giorni) : '',
            'campioni' => !empty($p['numero_campioni']) ? (string) (int) $p['numero_campioni'] : '',
            'quantita' => $usi ? ServizioContatoriRisorse::testoUsi($usi) : '',
            'risposte' => array_map(static fn (array $c): array => ['domanda' => $c[0], 'risposta' => $c[1]], ServizioCampiRisorsa::coppie($p['risposte_json'] ?? null)),
        ];
    }

    /**
     * La cronologia, dalla più vecchia (R10): l'invio, il ritiro e la riconsegna (mezzi) dalla prenotazione, e tutto il resto dalla tabella dei messaggi: le righe automatiche di
     * chi ha approvato, rifiutato, annullato o modificato (con il motivo) e i messaggi scritti, con il loro file. Il registro delle operazioni non c'entra: resta per il controllo.
     * Le decisioni prese prima della v168 non hanno riga e non compaiono.
     *
     * @param array<string, mixed> $p
     * @return list<array{quando: string, testo: string, sistema: int, autore: string, ruolo: string, allegato: string, urlAllegato: string}>
     */
    public function cronologia(array $p): array
    {
        $quando = static fn (string $d): string => date('d/m/Y H:i', (int) strtotime($d));
        $riga = static fn (string $d, string $testo): array => ['quando' => $quando($d), 'testo' => $testo, 'sistema' => 1, 'autore' => '', 'ruolo' => '', 'allegato' => '', 'urlAllegato' => ''];
        $voci = [];
        if (!empty($p['creata_il'])) {
            $voci[] = [(int) strtotime((string) $p['creata_il']), $riga((string) $p['creata_il'], 'Prenotazione inviata da ' . trim($p['nome'] . ' ' . $p['cognome']) . '.')];
        }
        foreach ([['ritirata_il', 'Il mezzo è stato ritirato.'], ['riconsegnata_il', 'Il mezzo è stato riconsegnato.']] as [$colonna, $testo]) {
            if (!empty($p[$colonna])) {
                $voci[] = [(int) strtotime((string) $p[$colonna]), $riga((string) $p[$colonna], $testo)];
            }
        }
        $etichetta = [ServizioMessaggiPrenotazione::PRENOTANTE => 'Chi ha prenotato', ServizioMessaggiPrenotazione::GESTORE => 'Chi gestisce la risorsa'];
        foreach ($this->messaggi->righe((int) $p['id']) as $m) {
            $voce = $riga((string) $m['creato_il'], (string) $m['testo']);
            if ($m['ruolo'] !== ServizioMessaggiPrenotazione::SISTEMA) {
                $voce = ['sistema' => 0, 'autore' => (string) $m['autore'], 'ruolo' => $etichetta[(string) $m['ruolo']] ?? '', 'allegato' => (string) $m['allegato_nome'],
                    'urlAllegato' => (string) $m['allegato_file'] !== '' ? 'prenotazione_risorsa_allegato.php?id=' . (int) $m['id'] : ''] + $voce;
            }
            $voci[] = [(int) strtotime((string) $m['creato_il']), $voce];
        }
        usort($voci, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return array_map(static fn (array $v): array => $v[1], $voci);
    }
}
