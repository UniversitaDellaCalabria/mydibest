<?php

declare(strict_types=1);

namespace App\Auth\Abilitazioni;

use App\Core\Database;

/** Abilitazioni date a chi non ha ancora fatto accesso: si attivano al primo login con quell'email (tabella abilitazioni_attesa). */
final class AbilitazioniAttesaRepository
{
    public function __construct(private Database $db)
    {
    }

    /** @return list<array<string, mixed>> tutte le abilitazioni in attesa, nell'ordine in cui sono state scritte */
    public function tutte(): array
    {
        return $this->db->righe('SELECT * FROM abilitazioni_attesa ORDER BY id');
    }

    /** @return list<array<string, mixed>> quelle di un'email, in tutte le aree */
    public function diEmail(string $email): array
    {
        return $this->db->righe('SELECT * FROM abilitazioni_attesa WHERE email = ? ORDER BY id', [$email]);
    }

    public function elimina(int $id): void
    {
        $this->db->esegui('DELETE FROM abilitazioni_attesa WHERE id = ?', [$id]);
    }

    public function inserisci(string $email, ?string $personaId, string $nominativo, int $paginaId, string $eventiIds, int $da, string $ambito): void
    {
        $this->db->esegui(
            "INSERT INTO abilitazioni_attesa (email, persona_id, nominativo, pagina_id, permessi, eventi_ids, creata_da, ambito) VALUES (?, ?, ?, ?, 'full', ?, ?, ?)",
            [$email, $personaId, $nominativo, $paginaId, $eventiIds, $da, $ambito]
        );
    }
}
