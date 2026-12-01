<?php

declare(strict_types=1);

namespace App\Protocollo;

use App\Core\IndirizzoClient;
use App\Email\InvioEmail;
use App\Infrastructure\Audit\AuditLog;
use Throwable;

/** Ciò che l'iter in Titulus lascia scritto: il registro delle operazioni e l'email all'ufficio. Non lancia mai eccezioni. */
final class AvvisiIter
{
    public function __construct(private InvioEmail $invio, private AuditLog $audit, private IndirizzoClient $richiedente)
    {
    }

    /**
     * Riga del registro delle operazioni; senza una persona (cron, avvio automatico) resta a nome del sistema.
     *
     * @param array<string, mixed> $dettagli
     */
    public function registra(?int $utenteId, string $azione, array $dettagli): void
    {
        try {
            $azione = mb_substr($azione, 0, 250);
            if ($utenteId !== null && $utenteId > 0) {
                $this->audit->registra($utenteId, $azione, $dettagli, (string) ($this->richiedente->ip() ?? 'Sconosciuto'));
            } else {
                $this->audit->registraDiSistema($azione, $dettagli);
            }
        } catch (Throwable $e) {
            error_log('[iter Titulus] registro: ' . $e->getMessage());
        }
    }

    public function ufficio(SeguitoIter $seguito, int $rifId, string $situazione, string $documento, string $motivo): void
    {
        try {
            foreach (array_unique(array_map(static fn (string $e): string => strtolower(trim($e)), $seguito->emailUfficio($rifId))) as $a) {
                if (filter_var($a, FILTER_VALIDATE_EMAIL) !== false) {
                    $this->invio->invia($a, 'protocollo_iter_avviso', ['situazione' => $situazione, 'documento' => $documento, 'motivo' => $motivo]);
                }
            }
        } catch (Throwable $e) {
            error_log('[iter Titulus] avviso all\'ufficio: ' . $e->getMessage());
        }
    }
}
