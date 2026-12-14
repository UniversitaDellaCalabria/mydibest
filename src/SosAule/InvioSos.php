<?php

declare(strict_types=1);

namespace App\SosAule;

use App\Auth\LimiteRichieste;
use App\Core\Orologio;

/**
 * L'invio di una segnalazione da chi chiede aiuto (sos.php e l'app, api/app/v1/sos/invia): l'avviso se per quell'aula ce n'è già una aperta, il
 * limite di invii, ServizioSos::invia e gli avvisi a chi interviene.
 */
final class InvioSos
{
    public const MINUTI_DOPPIONI = 120;
    public const MAX_INVII = 5;
    public const FINESTRA_INVII = 600;
    private const LIMITE = 'sos_invio';

    public function __construct(
        private readonly ServizioSos $servizio,
        private readonly SegnalazioniRepository $segnalazioni,
        private readonly ImpostazioniSos $impostazioni,
        private readonly NotificheSos $notifiche,
        private readonly LimiteRichieste $limite,
        private readonly Orologio $orologio,
    ) {
    }

    /** La segnalazione aperta da meno di due ore per quell'aula, la più recente. @return array<string, mixed>|null */
    public function doppione(int $aulaId): ?array
    {
        if ($aulaId <= 0) {
            return null;
        }
        $da = $this->orologio->adesso()->modify('-' . self::MINUTI_DOPPIONI . ' minutes')->format('Y-m-d H:i:s');

        return $this->segnalazioni->aperteDellAula($aulaId, $da)[0] ?? null;
    }

    /**
     * @param array<string, mixed> $utente
     * @param array<string, mixed> $dati i campi del form; «avvisato» = l'aula per cui si è già letto l'avviso del doppione
     * @param array<string, mixed> $file ['foto' => elemento di $_FILES] oppure vuoto
     * @return array{stato: 'inviata'|'doppione'|'troppe'|'errore', id: int, messaggio: string, errori: array<string, string>}
     */
    public function invia(array $utente, array $dati, array $file): array
    {
        $no = static fn (string $stato, string $messaggio, array $errori = []): array => ['stato' => $stato, 'id' => 0, 'messaggio' => $messaggio, 'errori' => $errori];
        $aulaId = (int) RegoleSos::testo($dati, 'aula_id');
        if ($this->doppione($aulaId) !== null && (int) RegoleSos::testo($dati, 'avvisato') !== $aulaId) {
            return $no('doppione', 'Non ho ancora inviato niente: per quest\'aula c\'è già una segnalazione aperta. Se vuoi inviarne un\'altra premi di nuovo «Invia la richiesta di aiuto».');
        }
        $chiave = 'utente:' . (int) $utente['id'];
        if ($this->limite->bloccato($chiave, self::LIMITE, self::MAX_INVII, self::FINESTRA_INVII)) {
            $telefono = trim((string) $this->impostazioni->tutte()['telefono_riserva']);

            return $no('troppe', 'Non ho inviato niente: hai già mandato ' . self::MAX_INVII . ' segnalazioni in 10 minuti.' . ($telefono !== '' ? ' Se è urgente chiama il ' . $telefono . '.' : ''));
        }
        $esito = $this->servizio->invia($utente, $dati, $file);
        if (!$esito->esito->riuscito) {
            return $no('errore', $esito->esito->messaggio, $esito->errori);
        }
        $this->limite->registra($chiave, self::LIMITE);
        $this->notifiche->nuova($esito->id);

        return ['stato' => 'inviata', 'id' => $esito->id, 'messaggio' => $esito->esito->messaggio, 'errori' => []];
    }
}
