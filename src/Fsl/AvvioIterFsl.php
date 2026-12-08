<?php

declare(strict_types=1);

namespace App\Fsl;

use App\Core\Database;
use App\Protocollo\AvvioIter;
use App\Protocollo\InvioProtocollo;
use App\Protocollo\ProtocolloRepository;
use App\Protocollo\RichiestaProtocollo;
use InvalidArgumentException;
use Throwable;
use Unical\Titulus\AllegatoTitulus;

/**
 * «Invia al protocollo» quando la regola «convenzione_fsl_definitivo» è in azione «iter»: dopo il controllo dell'ufficio la convenzione firmata dalla
 * scuola (con l'Allegato A) va a Titulus come documento in partenza in bozza, con la scuola e la sua PEC come destinatario; il Direttore la firma in
 * Titulus, che la repertoria. Se c'è una regola attiva dedicata al protocollo in entrata («convenzione_fsl», non quella generale), prima la convenzione
 * firmata dalla scuola si protocolla in entrata (nel fascicolo della sua regola, senza repertorio) e poi parte la bozza; altrimenti va solo la bozza.
 * Se Titulus rifiuta l'iter, la riserva è la firma del Direttore nel portale.
 */
final class AvvioIterFsl
{
    private ?bool $attivo = null;
    private ?bool $conEntrata = null;

    public function __construct(
        private ConvenzioneCompilataRepository $compilate,
        private ServizioConvenzioneFirmata $iter,
        private AvvioIter $avvio,
        private InvioProtocollo $invio,
        private ProtocolloRepository $protocollo,
        private PecScuola $pec,
        private Database $db,
        private ProtocollaConvenzioneInTitulus $entrata,
    ) {
    }

    /** La regola delle convenzioni FSL firmate è in azione «iter»? (senza modulo Protocollo: no) */
    public function attivo(): bool
    {
        return $this->attivo ??= self::regolaInIter($this->protocollo);
    }

    /** Con l'iter, prima si protocolla in entrata? Sì se c'è una regola attiva dedicata alle convenzioni FSL in entrata (la generale non basta). */
    public function conEntrata(): bool
    {
        return $this->conEntrata ??= self::entrataPrimaDellIter($this->protocollo);
    }

    /** La stessa domanda per chi ha solo il registro delle regole. */
    public static function entrataPrimaDellIter(ProtocolloRepository $protocollo): bool
    {
        try {
            return (string) ($protocollo->regolaPer(ProtocollaConvenzioneInTitulus::CONTESTO)['applica_a'] ?? '') === ProtocollaConvenzioneInTitulus::CONTESTO;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * La convenzione aspetta «Invia al protocollo»? Sì se la scuola l'ha caricata, o se è già protocollata in entrata e non è ancora partita per la firma
     * (né è passata alla firma del Direttore nel portale dopo un rifiuto di Titulus).
     *
     * @param array<string, mixed> $cc riga di convenzioni_compilate
     */
    public static function daInviare(array $cc): bool
    {
        $stato = (string) ($cc['stato_iter'] ?? '');

        return $stato === Costanti::ITER_CARICATA || self::protocollataInEntrata($cc);
    }

    /**
     * Protocollata in entrata e in attesa di partire per la firma in Titulus (non quella mandata al Direttore nel portale dopo un rifiuto di Titulus).
     *
     * @param array<string, mixed> $cc riga di convenzioni_compilate
     */
    public static function protocollataInEntrata(array $cc): bool
    {
        return (string) ($cc['stato_iter'] ?? '') === Costanti::ITER_IN_CARICO && trim((string) ($cc['protocollo_ingresso'] ?? '')) !== '' && (string) ($cc['iter_riserva'] ?? '') === '';
    }

    /** La stessa domanda per chi ha solo il registro delle regole (l'elenco e la scheda delle scuole). */
    public static function regolaInIter(ProtocolloRepository $protocollo): bool
    {
        try {
            return (string) ($protocollo->regolaPer(ProtocollaDefinitivaFslInTitulus::CONTESTO)['azione'] ?? '') === 'iter';
        } catch (Throwable) {
            return false;
        }
    }

    /** Fra gli indirizzi dati (della sede, dell'istituto) c'è una PEC valida? */
    public static function haPec(?string ...$indirizzi): bool
    {
        return (bool) array_filter($indirizzi, static fn (?string $p): bool => filter_var(trim((string) $p), FILTER_VALIDATE_EMAIL) !== false);
    }

    /** La PEC della scuola ('' = manca o non è valida: «Invia al protocollo» non parte). */
    public function pecDella(?string $codice): string
    {
        return $this->pec->indirizzo($codice);
    }

    /**
     * @return array{messaggio: string, tono: string, inviata: bool} inviata: qualcosa è successo (iter partito, riserva o esito incerto), da registrare
     */
    public function invia(int $id, string $autore, ?int $utenteId = null): array
    {
        $ko = static fn (string $m): array => ['messaggio' => $m, 'tono' => 'danger', 'inviata' => false];
        $cc = $this->compilate->perId($id);
        if (!$cc || empty($cc['file_firmato']) || !self::daInviare($cc)) {
            return $ko('La convenzione non è in attesa di andare al protocollo: ricarica la pagina.');
        }
        if (ConvenzioneRepository::codiceValido((string) ($cc['scuola_codice'] ?? '')) === null) {
            return $ko('La scuola non è collegata all\'anagrafe: abbinala prima di mandare la convenzione al protocollo.');
        }
        if ((string) ($cc['valida_dal'] ?? '') === '' || (string) ($cc['valida_al'] ?? '') === '' || (string) $cc['valida_al'] < (string) $cc['valida_dal']) {
            return $ko('Prima indica per quanto vale la convenzione («Valida dal» e «Valida fino al»): servono quando torna firmata.');
        }
        $pec = $this->pec->indirizzo((string) $cc['scuola_codice']);
        if ($pec === '') {
            return $ko('Scrivi la PEC della scuola (in cima alla scheda): senza, la convenzione non va al protocollo.');
        }
        $principale = $this->file($id, 'scuola');
        if ($principale === null) {
            return $ko('Il file della convenzione firmata non si legge: la scuola deve ricaricarlo.');
        }
        $allegati = [];
        if (!empty($cc['file_allegato_scuola'])) {
            $a = $this->file($id, 'allegato');
            if ($a === null) {
                return $ko('L\'Allegato A non si legge o non è un PDF: caricalo di nuovo qui.');
            }
            $allegati[] = $a;
        }
        $scuola = ProtocollaConvenzioneInTitulus::datiScuola($cc);
        if (trim($scuola['esterno']['codice_fiscale']) === '') {
            $scuola['esterno']['codice_fiscale'] = $this->codiceFiscaleInAnagrafe((string) $cc['scuola_codice']);
        }
        if ($scuola['esterno']['codice_fiscale'] === '') {
            return $ko('Nei dati della scuola manca il codice fiscale: senza, Titulus non accetta un documento in partenza. La scuola deve completarlo.');
        }
        $denominazione = $scuola['denominazione'] !== '' ? $scuola['denominazione'] : 'Scuola';
        $richiesta = new RichiestaProtocollo(
            applicaA: ProtocollaDefinitivaFslInTitulus::CONTESTO,
            oggetto: 'Convenzione di Formazione Scuola Lavoro - ' . $denominazione . ($scuola['codice'] !== '' ? ' (' . $scuola['codice'] . ')' : ''),
            principale: $principale,
            allegati: $allegati,
            esterno: ['nome' => $denominazione, 'email' => $pec] + $scuola['esterno'],
            rifTipo: InvioProtocollo::rifPerFile(ProtocollaDefinitivaFslInTitulus::RIF, $principale->contenuto),
            rifId: $id,
            utenteId: $utenteId,
        );
        if (!$this->avvio->conIter($richiesta)) {
            return $ko('La regola delle convenzioni FSL firmate non è in azione «iter»: ricarica la pagina.');
        }
        // Prima il protocollo in entrata (se c'è la sua regola): i controlli qui sopra sono già passati, così non resta protocollata in entrata
        // una convenzione che poi non può partire per la firma. Se l'entrata non riesce non parte niente.
        $entrata = '';
        if ((string) $cc['stato_iter'] === Costanti::ITER_CARICATA && $this->conEntrata()) {
            $es = $this->entrata->protocolla($id, $autore, $utenteId);
            if ($es['errore'] !== null) {
                return $ko('Protocollo in entrata non riuscito: ' . $es['errore']);
            }
            $entrata = $es['numero'];
            $cc = $this->compilate->perId($id) ?? $cc;
        }
        $prima = $entrata !== '' ? 'Protocollata in entrata con il numero ' . $entrata . '. ' : '';
        // La convenzione si prende PRIMA di spedire: da qui la scuola non può sostituire il file
        try {
            $presa = $this->compilate->sottoBloccoDi($cc, fn (): bool => $this->compilate->inTitulus($id, $autore));
        } catch (BloccoOccupato $e) {
            return $ko($prima . $e->getMessage());
        }
        if (!$presa) {
            return $ko($prima . 'La convenzione è cambiata nel frattempo: ricarica la pagina.');
        }
        $r = $this->avvio->avvia($richiesta->rifTipo, $id, $richiesta);
        // Se di certo non è partito niente torna da controllare, o protocollata in entrata (con la riserva è già presa in carico)
        if (!in_array($r['esito'], ['in_approvazione', 'incerto', 'protocollato'], true) && $this->invio->stato($richiesta->rifTipo, $id)['stato'] === 'libero') {
            $this->compilate->annullaInTitulus($id);
        }

        return match ($r['esito']) {
            'in_approvazione' => ['messaggio' => $prima . 'Inviata al protocollo: ora il Direttore la firma in Titulus. Il portale controlla da solo e, quando c\'è il numero, registra la convenzione, avvisa i docenti e la scuola.', 'tono' => 'success', 'inviata' => true],
            'riserva' => ['messaggio' => $prima . $r['messaggio'], 'tono' => 'warning', 'inviata' => true],
            'incerto', 'riserva_fallita' => ['messaggio' => $prima . $r['messaggio'], 'tono' => 'warning', 'inviata' => true],
            default => ['messaggio' => $prima . ($prima !== '' ? 'La firma in Titulus però non è partita: ' : '') . $r['messaggio'], 'tono' => 'danger', 'inviata' => $prima !== ''],
        };
    }

    /** Il codice fiscale della sede, o del suo istituto, dall'anagrafe delle scuole; '' se non c'è (o se l'anagrafe non ha la colonna). */
    private function codiceFiscaleInAnagrafe(string $codice): string
    {
        try {
            return trim((string) $this->db->valore(
                "SELECT codice_fiscale FROM scuole WHERE (codice = ? OR codice = (SELECT istituto_codice FROM scuole WHERE codice = ?)) AND codice_fiscale <> '' ORDER BY codice = ? DESC LIMIT 1",
                [$codice, $codice, $codice]
            ));
        } catch (Throwable) {
            return '';
        }
    }

    private function file(int $id, string $quale): ?AllegatoTitulus
    {
        $f = $this->iter->fileDaScaricare($id, $quale);
        $c = $f !== null ? (string) file_get_contents($f['percorso']) : '';
        if ($f === null || $c === '') {
            return null;
        }
        try {
            return AllegatoTitulus::crea($f['nome'], $c);
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
