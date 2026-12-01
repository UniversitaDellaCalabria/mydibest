<?php

declare(strict_types=1);

namespace App\Fsl;

use App\Protocollo\SeguitoIter;

/**
 * Cosa succede alla convenzione FSL quando l'iter «approva e firma» di Titulus non parte, finisce o è respinto (vedi App\Protocollo\SeguitoIter).
 * - riserva(): presa in carico e mandata al Direttore nel portale; dopo la sua firma il protocollo è quello normale (senzaIter).
 * - concluso(): convenzione registrata con il file di Titulus («Originale» e «Documento protocollato»), docenti avvisati, PEC alla scuola.
 * - respinto(): torna all'ufficio con il motivo; la scuola non è avvisata.
 * Chiamare due volte concluso() non registra due volte e non manda due volte le email.
 */
final class SeguitoFsl implements SeguitoIter
{
    public const AUTORE = 'Portale MyDiBEST (iter in Titulus)';

    public function __construct(
        private ConvenzioneCompilataRepository $compilate,
        private ConvenzioneRepository $convenzioni,
        private ServizioConvenzioneFirmata $iter,
        private ServizioFirmaDirettore $direttore,
        private NotificheConvenzioni $notifiche,
        private PecScuola $pec,
    ) {
    }

    public function riserva(int $rifId, string $motivo): ?string
    {
        $cc = $this->compilate->perId($rifId);
        if (!$cc) {
            return 'Convenzione non trovata.';
        }
        if (!$this->compilate->sottoBloccoDi($cc, fn (): bool => $this->compilate->iterRiserva($rifId, $motivo))) {
            return 'La convenzione è cambiata nel frattempo: ricarica la pagina.';
        }

        return $this->direttore->invia($rifId);
    }

    public function concluso(int $rifId, array $numeri, string $percorsoFile): ?string
    {
        $cc = $this->compilate->perId($rifId);
        if (!$cc) {
            return 'Convenzione non trovata.';
        }
        $contenuto = is_file($percorsoFile) ? (string) file_get_contents($percorsoFile) : '';
        if (!str_starts_with($contenuto, '%PDF-')) {
            return 'Il file firmato non si legge o non è un PDF.';
        }
        if ((string) $cc['stato_iter'] !== Costanti::ITER_PROTOCOLLATA) {
            if ((string) $cc['stato_iter'] !== Costanti::ITER_IN_TITULUS) {
                return 'La convenzione non risulta in firma in Titulus: controllala dalla scheda della scuola.';
            }
            // il repertorio si salva prima: lo leggono l'avviso ai docenti e la scheda appena la convenzione è registrata
            $this->compilate->salvaRepertorio($rifId, $numeri['repertorio'], $numeri['avviso']);
            $r = $this->iter->completa($rifId, $contenuto, [
                'protocollo' => $numeri['protocollo'], 'protocollo_data' => $numeri['data'],
                'data_stipula' => (string) ($cc['valida_dal'] ?? ''), 'scadenza' => (string) ($cc['valida_al'] ?? ''),
                'docenti' => array_values(array_filter((array) (json_decode((string) ($cc['docenti_json'] ?? ''), true) ?: []), 'is_array')),
            ], self::AUTORE);
            if ($r['errore'] !== null) {
                return 'La convenzione non si è registrata: ' . $r['errore'];
            }
        }
        $errore = $this->iter->conservaFileDiTitulus($rifId, $contenuto);
        if ($errore !== null) {
            return $errore;
        }
        if (!empty($numeri['a_mano'])) {
            $this->compilate->confermatoAMano($rifId);
        }
        $this->dopoRegistrazione($rifId);

        return null;
    }

    public function respinto(int $rifId, string $nota): ?string
    {
        $cc = $this->compilate->perId($rifId);
        if (!$cc || (string) $cc['stato_iter'] !== Costanti::ITER_IN_TITULUS) {
            return null;   // non è (più) in firma in Titulus: nella convenzione non c'è niente da cambiare
        }

        return $this->compilate->sottoBloccoDi($cc, fn (): bool => $this->compilate->iterRespinto($rifId, $nota)) ? null : 'La convenzione è cambiata nel frattempo: ricarica la pagina.';
    }

    public function emailUfficio(int $rifId): array
    {
        return $this->direttore->destinatariUfficio();
    }

    /**
     * Docenti avvisati e PEC alla scuola, una volta sola: dopo la conclusione in Titulus e dopo ogni registrazione di una convenzione per cui l'iter
     * era partito (anche passata dalla firma del Direttore nel portale o dal numero a mano).
     */
    public function dopoRegistrazione(int $id): void
    {
        $cc = $this->compilate->perId($id);
        if (!$cc || (string) $cc['stato_iter'] !== Costanti::ITER_PROTOCOLLATA || empty($cc['iter_il'])) {
            return;
        }
        $registro = $this->convenzioni->perId((int) $cc['convenzione_id']);
        if ($registro !== null && $this->compilate->prenotaAvvisoDocenti($id)) {
            $dati = json_decode((string) ($cc['dati_json'] ?? ''), true) ?: [];
            $scuola = (string) (($dati['scuola']['denominazione'] ?? '') ?: 'Scuola');
            foreach (DocentiConvenzione::senzaDoppioni(array_values(array_filter((array) (json_decode((string) ($registro['docenti_json'] ?? ''), true) ?: []), 'is_array'))) as $d) {
                $this->notifiche->perDocente($d['email'], $d['nome'], $scuola, (string) $cc['protocollo']);
            }
        }
        $this->pec->spedisci($id);
    }
}
