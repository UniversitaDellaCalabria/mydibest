<?php

declare(strict_types=1);

namespace App\Auth\Passkey;

use App\Assistenza\Push\CurvaEc;
use App\Core\Database;

/** Le passkey registrate (tabella passkey) e il numero fisso con cui riconoscono la persona (utenti.passkey_handle). */
final class PasskeyRepository
{
    public function __construct(private Database $db)
    {
    }

    /** Salva una passkey appena creata; 0 se quell'identificativo c'è già (di chiunque). */
    public function crea(int $utenteId, string $credenziale, string $chiave, int $contatore, string $agente, string $ora): int
    {
        if ($this->perCredenziale($credenziale) !== null) {
            return 0;
        }

        return $this->db->inserisci(
            'INSERT INTO passkey (utente_id, credential_id, chiave_pubblica, contatore, creata_il, agente) VALUES (?, ?, ?, ?, ?, ?)',
            [$utenteId, $credenziale, $chiave, $contatore, $ora, mb_substr($agente, 0, 200)]
        );
    }

    /** @return array<string, mixed>|null */
    public function perId(int $id): ?array
    {
        return $this->db->riga('SELECT * FROM passkey WHERE id = ?', [$id]);
    }

    /** @return array<string, mixed>|null */
    public function perCredenziale(string $credenziale): ?array
    {
        return $this->db->riga('SELECT * FROM passkey WHERE credential_id = ?', [$credenziale]);
    }

    /** @return list<array<string, mixed>> */
    public function diUtente(int $utenteId): array
    {
        return $this->db->righe('SELECT * FROM passkey WHERE utente_id = ? ORDER BY id', [$utenteId]);
    }

    public function segnaUso(int $id, int $contatore, string $ora): void
    {
        $this->db->esegui('UPDATE passkey SET contatore = ?, ultimo_uso_il = ? WHERE id = ?', [$contatore, $ora, $id]);
    }

    public function elimina(int $id): void
    {
        $this->db->esegui('DELETE FROM passkey WHERE id = ?', [$id]);
    }

    public function eliminaDiUtente(int $utenteId): void
    {
        $this->db->esegui('DELETE FROM passkey WHERE utente_id = ?', [$utenteId]);
    }

    /** Il numero a caso (base64url) della persona, creato la prima volta: resta lo stesso, così il telefono sostituisce la passkey invece di aggiungerne. */
    public function handle(int $utenteId): string
    {
        $this->db->esegui(
            "UPDATE utenti SET passkey_handle = ? WHERE id = ? AND (passkey_handle IS NULL OR passkey_handle = '')",
            [CurvaEc::b64uCodifica(random_bytes(32)), $utenteId]
        );

        return (string) $this->db->valore('SELECT passkey_handle FROM utenti WHERE id = ?', [$utenteId]);
    }
}
