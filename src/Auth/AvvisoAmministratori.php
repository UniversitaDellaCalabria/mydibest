<?php

declare(strict_types=1);

namespace App\Auth;

use App\Core\Orologio;
use App\Core\Sito;
use App\Email\InvioEmail;
use App\Infrastructure\Audit\AuditLog;

/**
 * Avviso quando una persona diventa amministratore del portale (ruolo 1, principale o secondario) o smette di esserlo: riga nel registro delle attività
 * ed email a tutti gli amministratori, quelli di prima e quelli di dopo (così lo sa anche chi è stato tolto).
 * Uso: destinatari() PRIMA della modifica, poi seCambiato() con la riga dell'utente di prima e di dopo.
 */
final class AvvisoAmministratori
{
    public const NUOVO = 'Nuovo amministratore';
    public const TOLTO = 'Amministratore tolto';

    public function __construct(
        private readonly UtenteRepository $utenti,
        private readonly ServizioUtenti $servizio,
        private readonly InvioEmail $email,
        private readonly Sito $sito,
        private readonly Orologio $orologio,
        private readonly AuditLog $audit
    ) {
    }

    /** @return list<string> le email degli amministratori di adesso */
    public function destinatari(): array
    {
        return $this->servizio->emailAmministratori();
    }

    /**
     * @param array<string, mixed>|null $prima riga di utenti prima della modifica
     * @param array<string, mixed>|null $dopo riga dopo la modifica (null = utente eliminato)
     * @param list<string> $destinatariPrima il risultato di destinatari() chiamato prima della modifica
     * @return string|null NUOVO, TOLTO, oppure null se per gli amministratori non è cambiato nulla
     */
    public function seCambiato(?array $prima, ?array $dopo, array $destinatariPrima, int $chiId, string $ip): ?string
    {
        $era = Permessi::eAmministratoreDa($prima);
        $ora = Permessi::eAmministratoreDa($dopo);
        if ($era === $ora) {
            return null;
        }
        $azione = $ora ? self::NUOVO : self::TOLTO;
        $u = $dopo ?? $prima ?? [];
        $this->audit->registra($chiId, $azione, ['ID' => (int) ($u['id'] ?? 0), 'Persona' => self::nome($u)], $ip);

        $email = trim((string) ($u['email'] ?? ''));
        $chi = $this->utenti->perId($chiId);
        $dati = [
            'persona' => self::nome($u) . ($email !== '' ? " ($email)" : ''),
            'cosa' => $ora ? 'è ora amministratore del portale' : 'non è più amministratore del portale',
            'chi' => $chi !== null ? self::nome($chi) : 'un amministratore',
            'data_ora' => $this->orologio->adesso()->format('d/m/Y H:i'),
        ];
        $link = $this->sito->urlBase() . '/admin/utenti.php';
        foreach (array_unique(array_merge($destinatariPrima, $this->destinatari())) as $a) {
            // la modifica è già salvata: un'email che non parte non deve far fallire la pagina (l'esito resta nel registro delle email)
            try {
                $this->email->invia($a, 'sistema_amministratore', $dati, $link);
            } catch (\Throwable $e) {
                error_log('Avviso amministratori: ' . $e->getMessage());
            }
        }

        return $azione;
    }

    /** @param array<string, mixed> $utente */
    private static function nome(array $utente): string
    {
        $nome = trim((string) ($utente['nome'] ?? '') . ' ' . (string) ($utente['cognome'] ?? ''));

        return $nome !== '' ? $nome : 'utente ' . (int) ($utente['id'] ?? 0);
    }
}
