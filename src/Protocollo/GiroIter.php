<?php

declare(strict_types=1);

namespace App\Protocollo;

use App\Core\File;
use App\Infrastructure\Pdf\MessaggiFirma;
use App\Infrastructure\Pdf\VerificaFirme;
use App\Tutorato\VerificaPdfFirmato;
use DOMDocument;
use DOMElement;
use DOMText;
use Throwable;

/**
 * Il giro dell'iter concluso, per i documenti «in approvazione» in Titulus che hanno un seguito (SeguitoIter): legge se c'è il numero, salva protocollo e
 * repertorio, riprende il file, controlla che sia quello inviato con una firma in più e chiama concluso(). Se il file non torna (.p7m, riscritto, senza la
 * firma) il documento resta «da controllare» e decide l'ufficio. La riga si prenota prima di lavorarla (mai due volte). Non lancia eccezioni.
 *
 * Il rifiuto in Titulus NON si riconosce da qui (non si sa ancora come Titulus lo mostra): lo dichiara l'ufficio con «Respinto» (InvioProtocollo::respinto).
 * Il suo posto sarebbe in elabora(), dove leggiNumero() dice «ancora in corso».
 */
final class GiroIter
{
    public const PER_GIRO = 30;
    /** Una prenotazione più vecchia è di un processo morto. */
    public const MINUTI_BLOCCO = 15;
    /** Dopo tanti giorni senza esito è una cosa da fare dell'ufficio. */
    public const GIORNI_ATTESA = 3;

    public function __construct(
        private ProtocolloRepository $registro,
        private ServizioProtocollo $protocollo,
        private SeguitiIter $seguiti,
        private AvvisiIter $avvisi,
        private VerificaPdfFirmato $verifica,
        private VerificaFirme $firme,
    ) {
    }

    /** Il blocco del cron: una riga d'esito, vuota se non c'era niente da guardare. */
    public function cron(): string
    {
        $n = $this->giro();
        if (array_sum($n) === 0) {
            return '';
        }

        return "- Iter in Titulus: {$n['concluso']} conclusi, {$n['da_controllare']} da controllare, {$n['in_corso']} in approvazione, {$n['errore']} con errore.\n";
    }

    /** @return array{concluso: int, da_controllare: int, in_corso: int, errore: int} */
    public function giro(int $massimo = self::PER_GIRO): array
    {
        $n = ['concluso' => 0, 'da_controllare' => 0, 'in_corso' => 0, 'errore' => 0];
        try {
            if ($this->protocollo->nonPronto() !== null) {
                return $n;   // collegamento spento: non si contano tentativi
            }
            $fatti = 0;
            foreach ($this->registro->iterAperti() as $riga) {
                if ($fatti >= $massimo) {
                    break;
                }
                // le righe «da controllare» aspettano una persona; quelle di un tipo senza seguito non si toccano
                if ((string) $riga['iter_stato'] === 'da_controllare' || $this->seguitoDi($riga) === null) {
                    continue;
                }
                $esito = $this->lavora($riga, ['']);
                if (isset($n[$esito['esito']])) {
                    ++$n[$esito['esito']];
                    ++$fatti;
                }
            }
        } catch (Throwable $e) {
            error_log('[iter Titulus] giro: ' . $e->getMessage());
        }

        return $n;
    }

    /**
     * «Controlla adesso»: il giro per un solo documento, anche se è «da controllare».
     *
     * @return array{esito: string, messaggio: string} esito: concluso | da_controllare | in_corso | errore | saltato
     */
    public function controlla(string $rifTipo, int $rifId): array
    {
        try {
            $riga = $this->registro->iterApertoDelDocumento($rifTipo, $rifId);
            if ($riga === null || $this->seguitoDi($riga) === null) {
                return self::esito('saltato', 'Non c\'è nessun iter in corso da controllare per questo documento.');
            }
            if (($manca = $this->protocollo->nonPronto()) !== null) {
                return self::esito('errore', $manca);
            }

            return $this->lavora($riga, ['', 'da_controllare']);
        } catch (Throwable $e) {
            error_log('[iter Titulus] controllo ' . $rifTipo . ' ' . $rifId . ': ' . $e->getMessage());

            return self::esito('errore', 'Il controllo non è riuscito: ' . $e->getMessage());
        }
    }

    /**
     * L'iter aperto di un documento, per il riquadro dell'ufficio; null se non c'è o il suo tipo non ha un seguito.
     *
     * @return array{stato: string, motivo: string, numero: string, il: string}|null stato: in_corso | da_controllare
     */
    public function situazione(string $rifTipo, int $rifId): ?array
    {
        try {
            $riga = $this->registro->iterApertoDelDocumento($rifTipo, $rifId);
            if ($riga === null || $this->seguitoDi($riga) === null) {
                return null;
            }

            return [
                'stato' => (string) $riga['iter_stato'] === 'da_controllare' ? 'da_controllare' : 'in_corso',
                'motivo' => (string) $riga['iter_errore'], 'numero' => (string) $riga['num_prot'], 'il' => (string) $riga['creato_il'],
            ];
        } catch (Throwable $e) {
            error_log('[iter Titulus] situazione: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * L'ufficio ha caricato il file giusto (il «Documento protocollato») e conferma: parte il seguito con quel file. Serve il numero già letto da Titulus.
     *
     * @return string|null il motivo per cui non è andata
     */
    public function confermaAMano(string $rifTipo, int $rifId, string $percorsoFile, ?int $utenteId = null): ?string
    {
        try {
            $riga = $this->registro->iterApertoDelDocumento($rifTipo, $rifId);
            $seguito = $riga !== null ? $this->seguitoDi($riga) : null;
            if ($riga === null || $seguito === null) {
                return 'Non c\'è nessun iter da confermare per questo documento.';
            }
            if ((string) $riga['num_prot'] === '') {
                return 'Titulus non ha ancora dato il numero: premi «Controlla adesso», oppure scrivi il numero a mano.';
            }
            if (!is_file($percorsoFile) || filesize($percorsoFile) > ServizioProtocollo::MAX_BYTE_FILE || file_get_contents($percorsoFile, false, null, 0, 5) !== '%PDF-') {
                return 'Il file deve essere un PDF di al massimo ' . (ServizioProtocollo::MAX_BYTE_FILE / 1048576) . ' MB.';
            }

            return $this->prenotata($riga, ['', 'da_controllare'], function (array $riga, string $prima) use ($seguito, $percorsoFile, $utenteId): ?string {
                try {
                    $errore = $seguito->concluso((int) $riga['rif_id'], ['a_mano' => true] + $this->numeri($riga, 'File caricato e confermato dall\'ufficio.'), $percorsoFile);
                } catch (Throwable $e) {
                    $errore = $e->getMessage();
                }
                if ($errore !== null) {
                    $this->registro->segnaIter((int) $riga['id'], $prima, $errore);

                    return $errore;
                }
                $this->registro->segnaIter((int) $riga['id'], 'concluso', '');
                $this->avvisi->registra($utenteId, 'Iter in Titulus concluso con il file confermato dall\'ufficio', ['Riferimento' => $riga['rif_tipo'], 'ID' => (int) $riga['rif_id'], 'Protocollo' => $riga['num_prot']]);

                return null;
            }, 'Questo documento è già in lavorazione: aspetta qualche minuto e riprova.');
        } catch (Throwable $e) {
            error_log('[iter Titulus] conferma ' . $rifTipo . ' ' . $rifId . ': ' . $e->getMessage());

            return 'La conferma non è riuscita: ' . $e->getMessage();
        }
    }

    /**
     * La «cosa da fare» «Controlla in Titulus»: file da controllare, e documenti fermi in approvazione da più di GIORNI_ATTESA giorni.
     *
     * @return list<array{rif_tipo: string, rif_id: int, oggetto: string, il: string, numero: string, motivo: string}>
     */
    public function daControllare(): array
    {
        $out = [];
        try {
            $limite = $this->registro->primaDi(self::GIORNI_ATTESA);
            foreach ($this->registro->iterAperti() as $r) {
                if (((string) $r['iter_stato'] !== 'da_controllare' && (string) $r['creato_il'] >= $limite) || $this->seguitoDi($r) === null) {
                    continue;
                }
                $out[] = [
                    'rif_tipo' => ProtocolloRepository::baseRif((string) $r['rif_tipo']), 'rif_id' => (int) $r['rif_id'], 'oggetto' => (string) $r['oggetto'],
                    'il' => (string) $r['creato_il'], 'numero' => (string) $r['num_prot'], 'motivo' => (string) $r['iter_errore'],
                ];
            }
        } catch (Throwable $e) {
            error_log('[iter Titulus] da controllare: ' . $e->getMessage());
        }

        return $out;
    }

    /** Il numero di repertorio nel nodo <repertorio> di una risposta di Titulus (attributo «numero», nodo «numero» o testo con delle cifre); '' se non c'è. */
    public static function repertorioDaXml(string $xml): string
    {
        if ($xml === '' || strlen($xml) > 5 * 1024 * 1024 || stripos($xml, '<!DOCTYPE') !== false) {
            return '';
        }
        $dom = new DOMDocument();
        $prima = libxml_use_internal_errors(true);
        $letto = $dom->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prima);
        if (!$letto) {
            return '';
        }
        foreach ($dom->getElementsByTagName('repertorio') as $e) {
            $candidati = [$e->getAttribute('numero')];
            $testo = '';
            foreach ($e->childNodes as $n) {
                if ($n instanceof DOMElement && $n->nodeName === 'numero') {
                    $candidati[] = $n->textContent;
                } elseif ($n instanceof DOMText) {
                    $testo .= $n->textContent;
                }
            }
            $candidati[] = $testo;
            foreach ($candidati as $c) {
                $c = trim($c);
                if ($c !== '' && mb_strlen($c) <= 60 && preg_match('/\d/', $c) === 1) {
                    return $c;
                }
            }
        }

        return '';
    }

    // ---- interni -------------------------------------------------------------------------------------------------------------------------------------------

    /** @param array<string, mixed> $riga */
    private function seguitoDi(array $riga): ?SeguitoIter
    {
        try {
            return $this->seguiti->per((string) $riga['rif_tipo']);
        } catch (Throwable $e) {
            error_log('[iter Titulus] seguito di ' . $riga['rif_tipo'] . ': ' . $e->getMessage());

            return null;
        }
    }

    /**
     * Esegue $f con il documento bloccato (lo stesso blocco di invio, «Respinto» e numero a mano) e la riga prenotata; $occupato se non si ottengono, o se
     * nel frattempo la riga è stata chiusa.
     *
     * @template T
     * @param array<string, mixed> $riga
     * @param list<string> $da stati da cui si può prenotare
     * @param callable(array<string, mixed>, string): T $f riceve la riga riletta e lo stato di prima
     * @param T $occupato
     * @return T
     */
    private function prenotata(array $riga, array $da, callable $f, mixed $occupato): mixed
    {
        $rif = (string) $riga['rif_tipo'];
        $rifId = (int) $riga['rif_id'];
        if (!$this->registro->bloccaInvio($rif, $rifId)) {
            return $occupato;
        }
        try {
            $ora = $this->registro->iterApertoDelDocumento($rif, $rifId);
            if ($ora === null || (int) $ora['id'] !== (int) $riga['id'] || !$this->registro->prenotaIter((int) $ora['id'], $da, self::MINUTI_BLOCCO)) {
                return $occupato;
            }

            return $f($ora, (string) $ora['iter_stato'] === 'da_controllare' ? 'da_controllare' : '');
        } finally {
            $this->registro->rilasciaInvio($rif, $rifId);
        }
    }

    /**
     * @param array<string, mixed> $riga
     * @param list<string> $da
     * @return array{esito: string, messaggio: string}
     */
    private function lavora(array $riga, array $da): array
    {
        $occupato = self::esito('saltato', 'Questo documento è già in lavorazione: aspetta qualche minuto e riprova.');
        try {
            return $this->prenotata($riga, $da, function (array $riga, string $prima): array {
                try {
                    return $this->elabora($riga, $prima);
                } catch (Throwable $e) {
                    return $this->errore($riga, $prima, $e->getMessage());
                }
            }, $occupato);
        } catch (Throwable $e) {
            error_log('[iter Titulus] riga ' . $riga['id'] . ': ' . $e->getMessage());

            return self::esito('errore', $e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $riga
     * @return array{esito: string, messaggio: string}
     */
    private function elabora(array $riga, string $prima): array
    {
        $id = (int) $riga['id'];
        $seguito = $this->seguitoDi($riga);
        $titulus = $this->protocollo->lettore();
        if ($seguito === null || is_string($titulus)) {
            return $this->errore($riga, $prima, is_string($titulus) ? $titulus : 'Il tipo di documento non ha un seguito.');
        }
        $nrecord = (string) $riga['nrecord'];
        if ((string) $riga['num_prot'] === '') {
            $letto = $titulus->leggiNumero($nrecord);
            if (!$letto['ok']) {
                if (empty($letto['in_corso'])) {
                    return $this->errore($riga, $prima, $letto['messaggio']);
                }
                $this->registro->segnaIter($id, $prima, '');

                return self::esito('in_corso', $letto['messaggio']);
            }
            $this->registro->salvaNumeroIter($id, mb_substr($letto['num_prot'], 0, 60), $this->protocollo->indirizzoSicuro($letto['url']) ?? '');
        }
        if ((string) $riga['num_rep'] === '') {
            $risposte = $titulus->xmlCompleti($nrecord);
            $rep = self::repertorioDaXml($risposte['documento']['xml']) ?: self::repertorioDaXml($risposte['record']['xml']);
            if ($rep !== '') {
                $this->registro->salvaRepertorioIter($id, $rep);
            }
        }
        $riga = $this->registro->invio($id) ?? $riga;

        $file = $this->protocollo->scaricaFileDelloInvio($id, false);
        if (!$file['ok']) {
            return $this->errore($riga, $prima, $file['messaggio']);
        }
        [$motivo, $avviso] = $this->controllaFile($riga, $file['contenuto']);
        if ($motivo !== null) {
            $this->registro->segnaIter($id, 'da_controllare', $motivo);
            if ($prima !== 'da_controllare') {
                $dettagli = ['Riferimento' => $riga['rif_tipo'], 'ID' => (int) $riga['rif_id'], 'Protocollo' => $riga['num_prot'], 'Motivo' => $motivo];
                $this->avvisi->registra(self::utente($riga), 'Iter in Titulus: file da controllare', $dettagli);
                $this->avvisi->ufficio($seguito, (int) $riga['rif_id'], 'documento firmato da controllare', (string) $riga['oggetto'], 'Numero di protocollo ' . $riga['num_prot'] . '. ' . $motivo);
            }

            return self::esito('da_controllare', $motivo);
        }

        $temporaneo = (string) tempnam(sys_get_temp_dir(), 'iter');
        try {
            if (file_put_contents($temporaneo, $file['contenuto']) !== strlen($file['contenuto'])) {
                return $this->errore($riga, $prima, 'Non riesco a salvare il file ripreso da Titulus.');
            }
            $errore = $seguito->concluso((int) $riga['rif_id'], $this->numeri($riga, $avviso), $temporaneo);
        } finally {
            File::togli($temporaneo);
        }
        if ($errore !== null) {
            return $this->errore($riga, $prima, $errore);
        }
        $this->registro->segnaIter($id, 'concluso', '');
        $this->avvisi->registra(self::utente($riga), 'Iter in Titulus concluso', ['Riferimento' => $riga['rif_tipo'], 'ID' => (int) $riga['rif_id'], 'Protocollo' => $riga['num_prot'], 'Repertorio' => $riga['num_rep']]);

        return self::esito('concluso', 'Iter concluso: protocollo ' . $riga['num_prot'] . ($riga['num_rep'] !== '' ? ', repertorio ' . $riga['num_rep'] : '') . '.');
    }

    /**
     * Il file di Titulus deve essere quello inviato, byte per byte (così le firme di prima sono intatte), con una firma PAdES in più.
     *
     * @param array<string, mixed> $riga
     * @return array{0: string|null, 1: string} [perché va controllato a mano, avviso sulla firma]
     */
    private function controllaFile(array $riga, string $dopo): array
    {
        if (!str_starts_with($dopo, '%PDF-')) {
            return ['Il file in Titulus non è un PDF (forse è un .p7m).', ''];
        }
        $byte = (int) $riga['file_byte'];
        $impronta = (string) $riga['file_impronta'];
        if ($byte <= 0 || $impronta === '') {
            return ['Non è registrato quale file era stato inviato: non si può confrontare.', ''];
        }
        if (strlen($dopo) < $byte || !hash_equals($impronta, hash('sha256', substr($dopo, 0, $byte)))) {
            return ['Il file in Titulus non comincia con quello inviato (è stato riscritto o è un altro): le firme di prima non risultano integre.', ''];
        }
        $prima = substr($dopo, 0, $byte);
        [$errore, $info] = $this->verifica->verifica($prima, $dopo, '', false);
        if ($errore !== null) {
            return [$errore, ''];
        }
        $vecchie = count(MessaggiFirma::senzaMarche($this->firme->firmePades($prima)));
        $tutte = array_values(MessaggiFirma::senzaMarche($this->firme->firmePades($dopo)));
        if (count($tutte) !== $vecchie + 1) {
            return ['Nel file ci sono ' . (count($tutte) - $vecchie) . ' firme in più di quello inviato, invece di una.', ''];
        }
        foreach ($tutte as $n => $firma) {
            $integra = empty($firma['valida_struttura']) ? false : $this->verifica->analizza(substr($dopo, 0, (int) ($firma['fine'] ?? strlen($dopo))))['integra'];
            // la firma nuova deve risultare integra; per quelle di prima basta che il controllo non la smentisca (i byte sono quelli inviati)
            if ($integra === false || ($n === $vecchie && $integra !== true)) {
                return ['La firma numero ' . ($n + 1) . ' del file non risulta integra al controllo automatico.', ''];
            }
        }

        return [null, (string) ($info['avviso'] ?? '')];
    }

    /**
     * @param array<string, mixed> $riga
     * @return array{protocollo: string, repertorio: string, data: string, avviso: string, nrecord: string, url: string, invio_id: int, utente_id: int|null}
     */
    private function numeri(array $riga, string $avviso): array
    {
        return [
            'protocollo' => (string) $riga['num_prot'], 'repertorio' => (string) $riga['num_rep'], 'data' => substr((string) ($riga['num_il'] ?? '') ?: date('Y-m-d'), 0, 10),
            'avviso' => $avviso, 'nrecord' => (string) $riga['nrecord'], 'url' => (string) $riga['url'], 'invio_id' => (int) $riga['id'], 'utente_id' => self::utente($riga),
        ];
    }

    /**
     * @param array<string, mixed> $riga
     * @return array{esito: string, messaggio: string}
     */
    private function errore(array $riga, string $prima, string $motivo): array
    {
        try {
            $this->registro->erroreIter((int) $riga['id'], $prima, $motivo);
        } catch (Throwable $e) {
            error_log('[iter Titulus] riga ' . $riga['id'] . ': ' . $e->getMessage());
        }

        return self::esito('errore', $motivo);
    }

    /** @param array<string, mixed> $riga */
    private static function utente(array $riga): ?int
    {
        return (int) ($riga['utente_id'] ?? 0) ?: null;
    }

    /** @return array{esito: string, messaggio: string} */
    private static function esito(string $esito, string $messaggio): array
    {
        return ['esito' => $esito, 'messaggio' => $messaggio];
    }
}
