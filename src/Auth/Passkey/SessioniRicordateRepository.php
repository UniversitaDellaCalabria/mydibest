<?php

declare(strict_types=1);

namespace App\Auth\Passkey;

use App\Core\Database;

/** I telefoni collegati (tabella sessioni_ricordate): una riga per gettone, con la sola impronta. */
final class SessioniRicordateRepository
{
    public function __construct(private Database $db)
    {
    }

    public function crea(int $utenteId, string $impronta, int $passkeyId, string $ora, string $scade, string $agente): int
    {
        return $this->db->inserisci(
            'INSERT INTO sessioni_ricordate (utente_id, impronta, passkey_id, creata_il, scade_il, ultimo_uso_il, agente) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$utenteId, $impronta, $passkeyId, $ora, $scade, $ora, mb_substr($agente, 0, 200)]
        );
    }

    /** @return array<string, mixed>|null */
    public function perImpronta(string $impronta): ?array
    {
        return $this->db->riga('SELECT * FROM sessioni_ricordate WHERE impronta = ?', [$impronta]);
    }

    /** Il gettone nuovo prende il posto del vecchio (che da qui non vale più). false se il vecchio era già stato usato: scade_il non cambia. */
    public function rinnova(int $id, string $vecchia, string $nuova, string $ora): bool
    {
        return $this->db->esegui('UPDATE sessioni_ricordate SET impronta = ?, ultimo_uso_il = ? WHERE id = ? AND impronta = ?', [$nuova, $ora, $id, $vecchia]) === 1;
    }

    public function elimina(int $id): void
    {
        $this->db->esegui('DELETE FROM sessioni_ricordate WHERE id = ?', [$id]);
    }

    public function eliminaPerImpronta(string $impronta): void
    {
        $this->db->esegui('DELETE FROM sessioni_ricordate WHERE impronta = ?', [$impronta]);
    }

    public function eliminaPerPasskey(int $passkeyId): void
    {
        $this->db->esegui('DELETE FROM sessioni_ricordate WHERE passkey_id = ?', [$passkeyId]);
    }

    public function eliminaDiUtente(int $utenteId): void
    {
        $this->db->esegui('DELETE FROM sessioni_ricordate WHERE utente_id = ?', [$utenteId]);
    }

    public function eliminaScadute(int $utenteId, string $ora): void
    {
        $this->db->esegui('DELETE FROM sessioni_ricordate WHERE utente_id = ? AND scade_il <= ?', [$utenteId, $ora]);
    }

    /** @return list<array<string, mixed>> i telefoni collegati e non scaduti di una persona, dall'ultimo usato */
    public function diUtente(int $utenteId, string $ora): array
    {
        return $this->db->righe('SELECT * FROM sessioni_ricordate WHERE utente_id = ? AND scade_il > ? ORDER BY ultimo_uso_il DESC, id DESC', [$utenteId, $ora]);
    }
}
