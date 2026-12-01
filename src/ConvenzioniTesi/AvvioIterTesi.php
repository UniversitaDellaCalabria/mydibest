<?php

declare(strict_types=1);

namespace App\ConvenzioniTesi;

use App\Protocollo\AvvioIter;
use App\Protocollo\InvioProtocollo;
use App\Protocollo\ProtocolloRepository;
use App\Protocollo\RichiestaProtocollo;
use App\Tutorato\VerificaPdfFirmato;
use InvalidArgumentException;
use Throwable;
use Unical\Titulus\AllegatoTitulus;

/**
 * «Invia al protocollo» quando la regola «convenzione_tesi_definitivo» è in azione «iter»: il PDF firmato dall'azienda va a Titulus UNA volta sola, come
 * documento in bozza con l'azienda come mittente (verso, repertorio, classificazione e ufficio li dice la regola), e il Direttore lo firma in Titulus:
 * non si protocolla in entrata la sola firma dell'azienda. Se Titulus rifiuta, la riserva è la firma del Direttore nel portale.
 * Parte da solo subito dopo il caricamento solo quando non c'è nessun dubbio (dubbio()); altrimenti decide l'ufficio.
 * Le date di validità non servono per partire: se l'ufficio non le ha messe, alla registrazione valgono quelle proposte (Costanti::validita).
 */
final class AvvioIterTesi
{
    public const AUTORE = 'Portale MyDiBEST (iter in Titulus)';

    public function __construct(
        private ServizioConvenzioniTesi $servizio,
        private ConvenzioneTesiRepository $conv,
        private AvvioIter $avvio,
        private InvioProtocollo $invio,
        private ProtocolloRepository $protocollo,
        private VerificaPdfFirmato $verifica,
    ) {
    }

    /** La regola delle convenzioni di tesi firmate è in azione «iter»? (senza modulo Protocollo: no) */
    public function attivo(): bool
    {
        return self::regolaInIter($this->protocollo);
    }

    /** La stessa domanda per chi ha solo il registro delle regole. */
    public static function regolaInIter(ProtocolloRepository $protocollo): bool
    {
        try {
            return (string) ($protocollo->regolaPer(ProtocollaDefinitivaTesiInTitulus::CONTESTO)['azione'] ?? '') === 'iter';
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Subito dopo il caricamento dell'azienda. Non lancia: il motivo per cui non è partita resta sulla convenzione, per l'ufficio.
     *
     * @return string|null null se non c'era niente da fare o è partita; altrimenti perché no
     */
    public function dopoCaricamento(int $id): ?string
    {
        try {
            $c = $this->conv->perId($id);
            if (!$this->attivo() || !$c || (string) $c['stato'] !== Costanti::CARICATA) {
                return null;
            }
            $dubbio = $this->dubbio($c);
            if ($dubbio !== null) {
                return $this->segnala($id, $dubbio);
            }
            $r = $this->invia($id, self::AUTORE);

            return $r['inviata'] ? null : $this->segnala($id, $r['messaggio']);
        } catch (Throwable $e) {
            return $this->segnala($id, 'errore imprevisto (' . $e->getMessage() . ').');
        }
    }

    /**
     * Perché la convenzione appena caricata NON va al protocollo da sola; null se non ci sono dubbi. I controlli: il PDF è quello che il portale ha dato da
     * firmare con una firma PAdES in più e la firma non dà avvisi.
     *
     * @param array<string, mixed> $c
     */
    public function dubbio(array $c): ?string
    {
        $file = $this->servizio->contenutoFirmata($c);
        if ($file === null) {
            return 'il file caricato non si legge.';
        }
        $consegnato = $this->servizio->pdfConsegnato($c);
        if ($consegnato === null) {
            return 'il portale non ha il PDF che l\'azienda doveva firmare (non è stato scaricato da qui, o dopo è cambiato qualcosa nel testo): controlla che sia la convenzione giusta.';
        }
        [$errore, $info] = $this->verifica->verifica($consegnato, $file, '', false);
        $avviso = trim($errore ?? (string) ($info['avviso'] ?? ''));
        if ($avviso === '') {
            $avviso = trim((string) ($c['avviso_firma_ingresso'] ?? ''));
        }
        return $avviso !== '' ? 'controlla il file: ' . $avviso : null;
    }

    /**
     * @return array{messaggio: string, tono: string, inviata: bool} inviata: qualcosa è successo (iter partito, riserva o esito incerto), da registrare
     */
    public function invia(int $id, string $autore, ?int $utenteId = null): array
    {
        $ko = static fn (string $m): array => ['messaggio' => $m, 'tono' => 'danger', 'inviata' => false];
        $c = $this->conv->perId($id);
        if (!$c || empty($c['file_firmato']) || (string) $c['stato'] !== Costanti::CARICATA) {
            return $ko('La convenzione non è in attesa di andare al protocollo: ricarica la pagina.');
        }
        // un protocollo in entrata dato (o forse dato) con il giro di prima va chiarito: il documento potrebbe essere già in Titulus
        $ingresso = $this->invio->stato($this->servizio->rifIngresso($c), $id, ProtocollaConvenzioneTesiInTitulus::RIF, (string) ($c['firmata_il'] ?? ''));
        if (in_array($ingresso['stato'], ['incerto', 'in_invio', 'protocollato', 'in_approvazione'], true)) {
            return $ko('Prima va chiarito il protocollo in entrata di questa convenzione in Titulus.');
        }
        $f = $this->servizio->fileDaScaricare($id, 'azienda');
        $contenuto = $f !== null ? (string) file_get_contents($f['percorso']) : '';
        if ($f === null || $contenuto === '') {
            return $ko('Il file della convenzione firmata non si legge: l\'azienda deve ricaricarlo.');
        }
        try {
            $principale = AllegatoTitulus::crea($f['nome'], $contenuto);
        } catch (InvalidArgumentException $e) {
            return $ko($e->getMessage());
        }
        $azienda = trim((string) $c['azienda']);
        if ($azienda === '') {
            return $ko('Manca la denominazione dell\'azienda: senza, il documento non va al protocollo.');
        }
        $richiesta = new RichiestaProtocollo(
            applicaA: ProtocollaDefinitivaTesiInTitulus::CONTESTO,
            oggetto: 'Convenzione per lo svolgimento di tesi - ' . $azienda,
            principale: $principale,
            esterno: ProtocollaDefinitivaTesiInTitulus::mittente($c, $this->servizio->dati($c)),
            rifTipo: InvioProtocollo::rifPerFile(ProtocollaDefinitivaTesiInTitulus::RIF, $principale->contenuto),
            rifId: $id,
            utenteId: $utenteId,
        );
        if (!$this->avvio->conIter($richiesta)) {
            return $ko('La regola delle convenzioni di tesi firmate non è in azione «iter»: ricarica la pagina.');
        }
        // La convenzione si prende PRIMA di spedire: da qui l'azienda non può sostituire il file
        try {
            $presa = $this->servizio->prendiPerTitulus($id, $contenuto, $autore);
        } catch (Throwable $e) {
            return $ko($e->getMessage());
        }
        if (!$presa) {
            return $ko('La convenzione è cambiata nel frattempo: ricarica la pagina.');
        }
        $r = $this->avvio->avvia($richiesta->rifTipo, $id, $richiesta);
        // Se di certo non è partito niente torna da controllare (con la riserva è già presa in carico)
        if (!in_array($r['esito'], ['in_approvazione', 'incerto', 'protocollato'], true) && $this->invio->stato($richiesta->rifTipo, $id)['stato'] === 'libero') {
            $this->conv->annullaInTitulus($id);
        }

        return match ($r['esito']) {
            'in_approvazione' => ['messaggio' => 'Inviata al protocollo: ora il Direttore la firma in Titulus. Il portale controlla da solo e, quando c\'è il numero, registra la convenzione e manda il file all\'azienda.', 'tono' => 'success', 'inviata' => true],
            'riserva', 'incerto', 'riserva_fallita' => ['messaggio' => $r['messaggio'], 'tono' => 'warning', 'inviata' => true],
            default => $ko($r['messaggio']),
        };
    }

    private function segnala(int $id, string $motivo): string
    {
        try {
            $this->conv->segnaErroreProtocollo($id, 'Non è andata al protocollo da sola: ' . $motivo);
        } catch (Throwable) {
            // l'ufficio la vede comunque tra quelle da prendere in carico
        }

        return $motivo;
    }
}
