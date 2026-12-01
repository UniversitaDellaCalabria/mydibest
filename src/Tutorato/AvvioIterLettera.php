<?php

declare(strict_types=1);

namespace App\Tutorato;

use App\Protocollo\AvvioIter;
use App\Protocollo\InvioProtocollo;
use App\Protocollo\ProtocolloRepository;
use Throwable;

/**
 * La lettera di incarico con la regola «tutorato_lettera» in azione «iter»: firmata dal docente va a Titulus in bozza, in partenza per il tutor (verso, repertorio,
 * classificazione e ufficio li dice la regola), e il Direttore la firma in Titulus: nel portale non la firma più. Se Titulus rifiuta, la riserva è la firma del
 * Direttore nel portale. Parte da sola dopo la firma del docente; se manca qualcosa (dubbio()) resta «firmata dal docente», senza il link del Direttore, con il
 * motivo per l'ufficio, che ha «Invia al protocollo».
 */
final class AvvioIterLettera
{
    public const AUTORE = 'Portale MyDiBEST (iter in Titulus)';

    public function __construct(
        private ServizioIncarichi $lettere,
        private IncaricoRepository $incarichi,
        private ArchivioIncarichi $archivio,
        private ProtocollaLetteraInTitulus $protocolla,
        private NotificheIncarichi $notifiche,
        private AvvioIter $avvio,
        private InvioProtocollo $invio,
        private ServizioDichiarazione $dichiarazione,
    ) {
    }

    /** La regola delle lettere è in azione «iter»? (senza modulo Protocollo: no) */
    public static function regolaInIter(ProtocolloRepository $protocollo): bool
    {
        try {
            return (string) ($protocollo->regolaPer(ProtocollaLetteraInTitulus::CONTESTO)['azione'] ?? '') === 'iter';
        } catch (Throwable) {
            return false;
        }
    }

    /** Firmata dal docente e non mandata al Direttore nel portale: aspetta l'iter. @param array<string, mixed> $i */
    public static function daInviare(array $i): bool
    {
        return (string) $i['stato'] === 'firmata_docente' && (string) ($i['token_direttore'] ?? '') === '';
    }

    /**
     * Subito dopo la firma del docente. Non lancia.
     *
     * @return string|null null se è partita (o è passata al Direttore con la riserva); altrimenti perché no
     */
    public function dopoFirmaDocente(int $id): ?string
    {
        try {
            $i = $this->incarichi->perId($id);
            if (!$i || !self::daInviare($i)) {
                return null;
            }
            $dubbio = $this->dubbio($i);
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
     * Perché la lettera NON va al protocollo da sola; null se non manca niente. «Invia al protocollo» dell'ufficio non ripassa da qui: manda quello che c'è.
     *
     * @param array<string, mixed> $i
     */
    public function dubbio(array $i): ?string
    {
        if ($this->archivio->pdfCorrente($i) === null) {
            return 'il PDF della lettera firmata dal docente non si legge.';
        }
        // la dichiarazione individuale firmata viaggia sempre con la lettera; senza cifratura non si compila e la lettera parte senza
        if ($this->dichiarazione->richiesta() && $this->lettere->dichiarazioneFirmata($i) === null) {
            return 'manca la dichiarazione individuale (SCAFIS) del tutor.';
        }

        return null;
    }

    /**
     * @return array{messaggio: string, tono: string, inviata: bool} inviata: qualcosa è successo (iter partito, riserva o esito incerto)
     */
    public function invia(int $id, string $autore, ?int $utenteId = null): array
    {
        $ko = static fn (string $m): array => ['messaggio' => $m, 'tono' => 'danger', 'inviata' => false];
        $i = $this->incarichi->perId($id);
        if (!$i || !self::daInviare($i)) {
            return $ko('La lettera non è in attesa di andare al protocollo: ricarica la pagina.');
        }
        $richiesta = $this->protocolla->richiesta($i, $utenteId, false);
        if (is_string($richiesta)) {
            return $ko($richiesta);
        }
        if (!$this->avvio->conIter($richiesta)) {
            return $ko('La regola delle lettere di tutorato non è in azione «iter»: mandala al Direttore nel portale.');
        }
        // La lettera si prende PRIMA di spedire: così non parte due volte
        if (!$this->incarichi->prendiPerTitulus($id)) {
            return $ko('La lettera è cambiata nel frattempo: ricarica la pagina.');
        }
        $r = $this->avvio->avvia($richiesta->rifTipo, $id, $richiesta);
        // Se di certo non è partito niente torna da inviare (con la riserva è già dal Direttore: non è più «in Titulus»)
        if (!in_array($r['esito'], ['in_approvazione', 'incerto', 'protocollato'], true) && $this->invio->stato($richiesta->rifTipo, $id)['stato'] === 'libero') {
            $this->incarichi->tornaDaInviare($id);
        }
        if ($r['esito'] === 'in_approvazione') {
            $this->lettere->evento($id, 'iter', 'Inviata a Titulus: il Direttore la firma lì', $autore);
        } elseif ($r['esito'] === 'incerto') {
            $this->lettere->evento($id, 'errore', 'Invio a Titulus con esito incerto: controlla in Titulus', $autore);
        }

        return match ($r['esito']) {
            'in_approvazione' => ['messaggio' => 'Inviata al protocollo: ora il Direttore la firma in Titulus. Il portale controlla da solo e, quando c\'è il numero, registra la lettera e apre il registro al tutor.', 'tono' => 'success', 'inviata' => true],
            'riserva', 'incerto' => ['messaggio' => $r['messaggio'], 'tono' => 'warning', 'inviata' => true],
            default => $ko($r['messaggio']),
        };
    }

    /** Il motivo resta sulla lettera e l'ufficio riceve l'email: nessun altro la sta aspettando. */
    private function segnala(int $id, string $motivo): string
    {
        try {
            $this->incarichi->segnaIterMotivo($id, $motivo);
            $this->lettere->evento($id, 'errore', 'La lettera non è andata al protocollo da sola: ' . $motivo, self::AUTORE);
            $i = $this->incarichi->perId($id);
            foreach ($i ? $this->notifiche->emailOperatori($i) : [] as $e) {
                $this->notifiche->inviaModello($e, 'tutorato_operatore_da_inviare', ServizioIncarichi::datiEmail($i) + ['motivo' => $motivo], $this->lettere->urlScheda($id));
            }
        } catch (Throwable) {
            // l'avviso non deve mai far fallire la firma
        }

        return $motivo;
    }
}
