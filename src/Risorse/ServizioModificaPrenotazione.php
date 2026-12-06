<?php

declare(strict_types=1);

namespace App\Risorse;

use App\Core\Orologio;
use App\Infrastructure\Audit\AuditLog;

/**
 * La MODIFICA di una prenotazione fatta da chi gestisce la risorsa, dalla scheda (R10). Chi ha prenotato non modifica: annulla e rifà. Chi può: l'amministratore, chi gestisce l'area
 * e il referente della risorsa (PermessiRisorsa::puoGestire; anche il referente che non può approvare), su una prenotazione ancora attiva (da approvare o confermata), non
 * finita e, per un mezzo, non ancora riconsegnata. Si modifica solo QUELLA prenotazione (una serie si cambia una data per volta).
 *
 *  - Si cambia: l'inizio e la durata (a orario) o dal… al… (mezzi), il motivo, la descrizione (solo i laboratori a orario, R12/F2), il numero di campioni, i servizi e le analisi e le risposte ai campi della risorsa. Lo stato non cambia.
 *  - Stessi controlli della prenotazione: gli orari e le indisponibilità (ServizioRisorse::controllaOrario e controllaPeriodo, quest'ultima la stessa della prenotazione di un
 *    mezzo), le sovrapposizioni dentro la transazione che sposta (RisorsaRepository::spostaSeLibero), la scelta dei servizi contro l'elenco della risorsa e le risposte ai campi
 *    obbligatori. Senza l'anticipo minimo e il massimo di giorni: la risorsa la gestisce chi modifica, basta che quello che cambia non sia già passato. Prima si controlla tutto, poi
 *    si scrive: con un errore (o un conflitto) non resta scritto niente.
 *  - Una prenotazione con quantità legate al giorno (contatori) non cambia giorno: annulla e rifà (la disponibilità dei contatori è del giorno scelto).
 *  - Riga nella cronologia («Modificata da…: Quando: era «…», ora «…»»), la nota facoltativa di chi modifica come messaggio, riga nel registro delle operazioni e un'email a chi ha
 *    prenotato con il prima e il dopo (non a chi modifica, se ha prenotato lui).
 *  - R11: se una prenotazione A ORARIO si sposta, l'orario di prima è libero e la lista d'attesa viene avvisata come all'annullamento (solo per la parte che resta libera,
 *    solo dopo che lo spostamento è riuscito). I mezzi non hanno la lista d'attesa.
 */
final class ServizioModificaPrenotazione
{
    public function __construct(
        private RisorsaRepository $risorse,
        private ServizioRisorse $servizio,
        private ServizioServiziRisorsa $servizi,
        private ServizioCampiRisorsa $campi,
        private ServizioContatoriRisorse $contatori,
        private PermessiRisorsa $permessi,
        private ServizioMessaggiPrenotazione $messaggi,
        private NotificheRisorse $notifiche,
        private AuditLog $registro,
        private Orologio $orologio,
        private ?ListaAttesaRisorse $attesa = null,
    ) {
    }

    /**
     * Perché l'utente NON può modificare la prenotazione ora (null = può).
     *
     * @param array<string, mixed>|null $utente
     * @param array<string, mixed> $p prenotazione con risorsa_id e pagina_id
     */
    public function motivoNo(?array $utente, array $p): ?string
    {
        if ($utente === null || empty($utente['id']) || !$this->permessi->puoGestire($utente, ['id' => (int) $p['risorsa_id'], 'pagina_id' => (int) $p['pagina_id']])) {
            return 'La prenotazione la modifica solo chi gestisce la risorsa. Se sei tu ad averla fatta puoi annullarla e prenotare di nuovo.';
        }
        if (!$this->messaggi->aperta($p)) {
            return 'La prenotazione è finita o non è più attiva: non si può modificare.';
        }
        if (!empty($p['riconsegnata_il'])) {
            return 'Il mezzo è già stato riconsegnato: la prenotazione non si modifica più.';
        }

        return null;
    }

    /** @param array<string, mixed>|null $utente @param array<string, mixed> $p */
    public function puoModificare(?array $utente, array $p): bool
    {
        return $this->motivoNo($utente, $p) === null;
    }

    /**
     * I valori con cui si apre il modulo di modifica: quelli di adesso.
     *
     * @param array<string, mixed> $p prenotazione
     * @param array<string, mixed> $r la risorsa
     * @return array{giorno: string, ora: string, slot: int, inizio: string, fine: string, motivo: string, campioni: string, descrizione: string}
     */
    public function valori(array $p, array $r): array
    {
        $t0 = (int) strtotime((string) $p['inizio']);
        $t1 = (int) strtotime((string) $p['fine']);
        $passo = max(5, (int) $r['durata_slot']) * 60;

        return [
            'giorno' => date('Y-m-d', $t0), 'ora' => date('H:i', $t0), 'slot' => max(1, (int) round(($t1 - $t0) / $passo)),
            'inizio' => date('Y-m-d', $t0) . 'T' . date('H:i', $t0), 'fine' => date('Y-m-d', $t1) . 'T' . date('H:i', $t1),
            'motivo' => (string) ($p['motivo'] ?? ''), 'campioni' => !empty($p['numero_campioni']) ? (string) (int) $p['numero_campioni'] : '',
            'descrizione' => (string) ($p['descrizione'] ?? ''),
        ];
    }

    /**
     * Modifica la prenotazione. $post: giorno, ora e slot (a orario) oppure inizio e fine (mezzi), motivo, numero_campioni, sv_scelto/sv_qta, campo_cN, nota. Ritorna gli errori
     * (vuoti = modificata, e chi ha prenotato è stato avvisato).
     *
     * @param array<string, mixed>|null $utente
     * @param array<string, mixed> $post
     * @return list<string>
     */
    public function modifica(?array $utente, string $codice, array $post, string $ip = ''): array
    {
        $p = $codice !== '' ? $this->risorse->prenotazione($codice) : null;
        $r = $p !== null ? $this->risorse->perId((int) $p['risorsa_id']) : null;
        if ($p === null || $r === null) {
            return ['Prenotazione non trovata.'];
        }
        if (($no = $this->motivoNo($utente, $p)) !== null) {
            return [$no];
        }
        $id = (int) $p['id'];
        $rid = (int) $p['risorsa_id'];
        $periodo = (string) ($r['modalita'] ?? 'orario') === 'periodo';
        $errori = [];

        // Quando
        $ini = (string) $p['inizio'];
        $fin = (string) $p['fine'];
        $nuovo = $this->leggiQuando($r, $post, $periodo);
        if (is_string($nuovo)) {
            $errori[] = $nuovo;
        } else {
            [$ini, $fin] = $nuovo;
        }
        $spostata = $ini !== (string) $p['inizio'] || $fin !== (string) $p['fine'];
        if ($errori === [] && $spostata) {
            if ($periodo) {
                $errore = $this->servizio->controllaPeriodo($r, $ini, $fin, ['inizio' => (string) $p['inizio'], 'fine' => (string) $p['fine']]);
            } elseif ($ini !== (string) $p['inizio'] && (int) strtotime($ini) < $this->orologio->adesso()->getTimestamp()) {
                $errore = 'L\'inizio è già passato.';   // chi gestisce non ha l'anticipo minimo, ma non sposta una prenotazione nel passato
            } else {
                $errore = $this->servizio->controllaOrario($r, $ini, $fin);
            }
            if ($errore === null && date('Y-m-d', (int) strtotime($ini)) !== date('Y-m-d', (int) strtotime((string) $p['inizio'])) && $this->contatori->usi($id) !== []) {
                $errore = 'Questa prenotazione ha delle quantità legate al giorno: per cambiare giorno annullala e prenota di nuovo.';
            }
            if ($errore !== null) {
                $errori[] = $errore;
            }
        }

        // Motivo
        $motivo = mb_substr(trim(strip_tags(self::testo($post, 'motivo'))), 0, 500);
        if ((int) ($r['chiede_motivo'] ?? 0) === 1 && $motivo === '') {
            $errori[] = 'Indica il motivo della prenotazione.';
        }

        // Descrizione (R12, F2): solo i laboratori a orario, come nel modulo di prenotazione (stessa pulizia e stesso limite); per le altre risorse un POST a mano la ignora
        $conDescrizione = ServizioRisorse::chiedeDescrizioneEAllegati($r);
        $descrizione = $conDescrizione ? mb_substr(trim(strip_tags(self::testo($post, 'descrizione'))), 0, 5000) : '';

        // Servizi e analisi, numero di campioni: li legge e li controlla ServizioServiziRisorsa contro l'elenco della risorsa (senza servizi attivi e senza campioni non c'è niente da leggere)
        $leggeScelte = $this->servizi->attivi($r) !== [] || ServizioServiziRisorsa::chiedeCampioni($r);
        $scelte = [];
        $campioni = null;
        if ($leggeScelte) {
            $letto = $this->servizi->leggi($r, $post);
            $errori = array_merge($errori, $letto['errori']);
            $scelte = $letto['scelte'];
            $campioni = $letto['campioni'];
        }

        // Risposte ai campi della risorsa
        $json = null;
        $campiDefiniti = $this->campi->campi($r);
        if ($campiDefiniti !== []) {
            [$json, $erroriCampi] = $this->campi->leggi($campiDefiniti, $post);
            $errori = array_merge($errori, $erroriCampi);
        }
        if ($errori !== []) {
            return $errori;
        }

        // Cosa cambia (il prima e il dopo)
        $cambi = [];
        if ($spostata) {
            $cambi[] = ['Quando', Prenotazioni::quando($p), Prenotazioni::quando(['inizio' => $ini, 'fine' => $fin])];
        }
        if ($motivo !== trim((string) ($p['motivo'] ?? ''))) {
            $cambi[] = ['Motivo', (string) ($p['motivo'] ?? ''), $motivo];
        }
        if ($conDescrizione && $descrizione !== trim((string) ($p['descrizione'] ?? ''))) {
            $cambi[] = ['Descrizione', (string) ($p['descrizione'] ?? ''), $descrizione];
        }
        if ($leggeScelte) {
            $prima = $this->servizi->dellaPrenotazione($id);
            if (ServizioServiziRisorsa::testo($prima) !== ServizioServiziRisorsa::testo($scelte)) {
                $cambi[] = ['Servizi e analisi', ServizioServiziRisorsa::testo($prima), ServizioServiziRisorsa::testo($scelte)];
            }
            $campioniPrima = !empty($p['numero_campioni']) ? (int) $p['numero_campioni'] : null;
            if ($campioni !== null && $campioni !== $campioniPrima) {
                $cambi[] = ['Campioni', (string) $campioniPrima, (string) $campioni];
            }
        }
        if ($json !== null) {
            $cambi = array_merge($cambi, self::cambiRisposte((string) ($p['risposte_json'] ?? ''), $json));
        }
        if ($cambi === []) {
            return ['Non hai cambiato niente. Per scrivere a chi ha prenotato usa i messaggi.'];
        }
        $nota = mb_substr(trim(strip_tags(self::testo($post, 'nota'))), 0, 500);

        // Si scrive: prima lo spostamento (con il controllo delle sovrapposizioni dentro la transazione), poi il resto
        if ($spostata) {
            if (!$this->risorse->bloccaCalendario($rid)) {
                return ['Il calendario è occupato: riprova tra un istante.'];
            }
            try {
                $conflitto = $this->risorse->spostaSeLibero($id, $rid, $ini, $fin);
            } finally {
                $this->risorse->rilasciaCalendario($rid);
            }
            if ($conflitto !== null) {
                return ['La risorsa è già prenotata (' . Prenotazioni::quando($conflitto) . '): scegli un altro orario.'];
            }
            // Spostata: l'orario di prima è libero (R11): chi era in lista d'attesa viene avvisato come se la prenotazione fosse stata annullata. Solo dopo che lo spostamento è
            // riuscito, e solo per le prenotazioni a orario: i mezzi «dal… al…» non hanno la lista d'attesa.
            if (!$periodo) {
                $this->avvisaListaDAttesa($p, $ini, $fin);
            }
        }
        $this->risorse->impostaMotivo($id, $motivo);
        if ($conDescrizione) {
            $this->risorse->impostaDescrizione($id, $descrizione);
        }
        if ($leggeScelte) {
            $this->servizi->salvaPerPrenotazione($id, $scelte, $campioni ?? (!empty($p['numero_campioni']) ? (int) $p['numero_campioni'] : null));
        }
        if ($json !== null) {
            $this->risorse->impostaRisposte($id, $json);
        }

        $chi = trim((string) ($utente['nome'] ?? '') . ' ' . (string) ($utente['cognome'] ?? ''));
        $this->messaggi->sistema($id, $utente, 'Modificata da ' . $chi . '. ' . Cambiamenti::testo($cambi));
        if ($nota !== '') {
            $this->messaggi->nota($id, (array) $utente, $nota);
        }
        $this->registro->registra((int) $utente['id'], 'Prenotazione risorsa: modificata', ['Risorsa' => (string) $p['risorsa_nome'], 'Codice' => (string) $p['codice'], 'Cambiamenti' => Cambiamenti::testo($cambi)], $ip);
        $dopo = $this->risorse->prenotazione($id);
        if ($dopo !== null) {
            $this->notifiche->emailModifica($dopo, Cambiamenti::html($cambi), $nota, $utente);
        }

        return [];
    }

    /**
     * La prenotazione si è spostata da «prima» a $ini–$fin: i pezzi dell'orario di prima che restano liberi (prima del nuovo inizio, dopo la nuova fine) si segnalano alla lista
     * d'attesa come un annullamento (ListaAttesaRisorse::liberato, con la prenotazione di PRIMA ristretta a quel pezzo): se il nuovo orario si sovrappone al vecchio, chi aspettava
     * non viene avvisato per la parte che è ancora occupata. Il primo in coda per ogni pezzo riceve l'email; non è riservato niente, chi arriva prima prenota.
     *
     * @param array<string, mixed> $p la prenotazione com'era (con risorsa_nome e pagina_id)
     */
    private function avvisaListaDAttesa(array $p, string $ini, string $fin): void
    {
        if ($this->attesa === null) {
            return;
        }
        $vecchioInizio = (string) $p['inizio'];
        $vecchiaFine = (string) $p['fine'];
        $liberi = [];
        if ($vecchioInizio < $ini) {
            $liberi[] = [$vecchioInizio, min($vecchiaFine, $ini)];
        }
        if ($vecchiaFine > $fin) {
            $liberi[] = [max($vecchioInizio, $fin), $vecchiaFine];
        }
        foreach ($liberi as [$da, $a]) {
            $this->attesa->liberato(['inizio' => $da, 'fine' => $a] + $p);
        }
    }

    /**
     * Il nuovo inizio e la nuova fine dal modulo («Y-m-d H:i:s»), o il testo dell'errore. A orario: giorno, ora e quanti slot; per un mezzo: inizio e fine.
     *
     * @param array<string, mixed> $r
     * @param array<string, mixed> $post
     * @return array{0: string, 1: string}|string
     */
    private function leggiQuando(array $r, array $post, bool $periodo): array|string
    {
        if ($periodo) {
            $ini = ServizioRisorse::dataOra(self::testo($post, 'inizio'));
            $fin = ServizioRisorse::dataOra(self::testo($post, 'fine'));

            return $ini !== null && $fin !== null ? [$ini, $fin] : 'Indica il giorno e l\'ora di inizio e quelli di fine.';
        }
        $giorno = trim(self::testo($post, 'giorno'));
        $ora = trim(self::testo($post, 'ora'));
        $ini = preg_match('/^\d{4}-\d{2}-\d{2}$/', $giorno) === 1 && preg_match('/^\d{2}:\d{2}$/', $ora) === 1 ? ServizioRisorse::dataOra($giorno . ' ' . $ora) : null;
        if ($ini === null) {
            return 'Indica il giorno e l\'ora di inizio.';
        }
        $massimo = max(1, (int) ($r['max_slot'] ?? 1));
        $n = (int) self::testo($post, 'slot');
        if ($n < 1 || $n > $massimo) {
            return $massimo === 1 ? 'La durata è di un solo slot.' : 'La durata va da 1 a ' . $massimo . ' slot.';
        }

        return [$ini, date('Y-m-d H:i:s', (int) strtotime($ini) + $n * max(5, (int) $r['durata_slot']) * 60)];
    }

    /**
     * Le risposte ai campi che sono cambiate: etichetta, prima, dopo.
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private static function cambiRisposte(string $prima, string $dopo): array
    {
        $a = [];
        foreach (ServizioCampiRisorsa::coppie($prima) as [$domanda, $risposta]) {
            $a[$domanda] = $risposta;
        }
        $b = [];
        foreach (ServizioCampiRisorsa::coppie($dopo) as [$domanda, $risposta]) {
            $b[$domanda] = $risposta;
        }
        $out = [];
        foreach (array_unique(array_merge(array_keys($a), array_keys($b))) as $domanda) {
            if (($a[$domanda] ?? '') !== ($b[$domanda] ?? '')) {
                $out[] = [(string) $domanda, $a[$domanda] ?? '', $b[$domanda] ?? ''];
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $dati */
    private static function testo(array $dati, string $campo): string
    {
        $v = $dati[$campo] ?? '';

        return is_scalar($v) ? (string) $v : '';
    }
}
