<?php

declare(strict_types=1);

namespace App\Protocollo;

use Throwable;

/**
 * Avvio dell'iter «approva e firma», con la riserva: se la regola del documento è in azione «iter» lo manda a Titulus in bozza con la voce d'indice
 * (InvioProtocollo, con la sua prenotazione); se Titulus rifiuta, o il collegamento fallisce prima dell'invio, il documento passa al giro di prima
 * (SeguitoIter::riserva). Con un esito incerto non si fa niente: il documento potrebbe essere in Titulus, controlla l'ufficio. Non lancia eccezioni.
 *
 * Esiti: non_iter (la regola non è in azione «iter»: chi chiama fa come sempre) | in_approvazione | protocollato (aveva già un numero) | incerto |
 * riserva | riserva_fallita (Titulus ha rifiutato e anche il passaggio al Direttore non è riuscito) | fermo (non si è fatto niente: il messaggio dice perché).
 */
final class AvvioIter
{
    public function __construct(
        private InvioProtocollo $invio,
        private ProtocolloRepository $registro,
        private SeguitiIter $seguiti,
        private AvvisiIter $avvisi,
    ) {
    }

    /** La regola di questa richiesta è in azione «iter»? */
    public function conIter(RichiestaProtocollo $r): bool
    {
        $regola = $r->regolaId !== null ? $this->registro->regola($r->regolaId) : $this->registro->regolaPer($r->applicaA);

        return !$r->senzaIter && $regola !== null && (string) $regola['azione'] === 'iter';
    }

    /**
     * @param string $rifTipo il tipo di documento (anche con l'impronta del file): sceglie il seguito
     * @return array{esito: string, messaggio: string}
     */
    public function avvia(string $rifTipo, int $rifId, RichiestaProtocollo $r): array
    {
        try {
            if (!$this->conIter($r)) {
                return self::esito('non_iter', 'La regola non avvia l\'iter.');
            }
            $seguito = $this->seguiti->per($rifTipo);
            if ($seguito === null || $r->rifId !== $rifId || ProtocolloRepository::baseRif($r->rifTipo) !== ProtocolloRepository::baseRif($rifTipo)) {
                return self::esito('fermo', 'L\'iter automatico non è previsto per questo documento: non è stato inviato niente.');
            }
            $n = $this->invio->numero($r);
            $dettagli = ['Riferimento' => $r->rifTipo, 'ID' => $rifId];
            if (($n['rifiuto'] ?? '') !== '') {
                return $this->riserva($seguito, $rifId, $r, (string) $n['rifiuto']);
            }
            if ($n['errore'] === null) {
                return self::esito('protocollato', 'Titulus aveva già dato il numero ' . $n['numero'] . '.');
            }
            if (!empty($n['incerto'])) {
                $this->avvisi->registra($r->utenteId, 'Iter in Titulus: esito incerto, da controllare in Titulus', $dettagli + ['Messaggio' => $n['errore']]);

                return self::esito('incerto', (string) $n['errore']);
            }
            if ($this->invio->stato($r->rifTipo, $rifId)['stato'] === 'in_approvazione') {
                $this->avvisi->registra($r->utenteId, 'Documento in approvazione in Titulus', $dettagli);

                return self::esito('in_approvazione', (string) $n['errore']);
            }

            return self::esito('fermo', (string) $n['errore']);
        } catch (Throwable $e) {
            error_log('[iter Titulus] avvio ' . $rifTipo . ' ' . $rifId . ': ' . $e->getMessage());

            return self::esito('fermo', 'L\'avvio dell\'iter non è riuscito per un errore del portale: controlla il registro degli invii prima di riprovare.');
        }
    }

    /** @return array{esito: string, messaggio: string} */
    private function riserva(SeguitoIter $seguito, int $rifId, RichiestaProtocollo $r, string $messaggio): array
    {
        try {
            $errore = $seguito->riserva($rifId, $messaggio);
        } catch (Throwable $e) {
            $errore = $e->getMessage();
        }
        $dettagli = ['Riferimento' => $r->rifTipo, 'ID' => $rifId, 'Messaggio di Titulus' => $messaggio];
        if ($errore !== null) {
            $this->avvisi->registra($r->utenteId, 'Iter rifiutato da Titulus e passaggio alla firma del Direttore nel portale non riuscito', $dettagli + ['Errore' => $errore]);
            $testo = 'Messaggio di Titulus: ' . $messaggio . ' Il passaggio alla firma del Direttore nel portale non è riuscito: ' . $errore;
            $this->avvisi->ufficio($seguito, $rifId, 'iter non partito, documento fermo', $r->oggetto, $testo);

            return self::esito('riserva_fallita', $testo);
        }
        $this->avvisi->registra($r->utenteId, 'Iter rifiutato da Titulus: ' . mb_substr($messaggio, 0, 150) . ', passa alla firma del Direttore nel portale', $dettagli);
        $this->avvisi->ufficio($seguito, $rifId, 'iter non partito, il documento passa alla firma del Direttore nel portale', $r->oggetto, 'Messaggio di Titulus: ' . $messaggio);

        return self::esito('riserva', 'Titulus: ' . $messaggio . ' Il documento passa alla firma del Direttore nel portale.');
    }

    /** @return array{esito: string, messaggio: string} */
    private static function esito(string $esito, string $messaggio): array
    {
        return ['esito' => $esito, 'messaggio' => $messaggio];
    }
}
