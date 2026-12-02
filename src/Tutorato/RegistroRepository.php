<?php

declare(strict_types=1);

namespace App\Tutorato;

use App\Core\Database;

/** Registro delle attività del tutor (tabella tutorato_registro). */
final class RegistroRepository
{
    public function __construct(private Database $db)
    {
    }

    /**
     * Righe del registro della lettera, in ordine di data.
     *
     * @return list<array<string, mixed>>
     */
    public function righe(int $incaricoId): array
    {
        return $this->db->righe('SELECT * FROM tutorato_registro WHERE incarico_id = ? ORDER BY data, id', [$incaricoId]);
    }

    /** $insegnamentoRigaId = la riga della lettera (tutorato_insegnamenti) a cui appartengono le ore; null = la prima riga (lettere con un insegnamento solo). */
    public function aggiungi(int $incaricoId, string $data, float $ore, string $attivita, ?int $insegnamentoRigaId = null): void
    {
        $this->db->esegui('INSERT INTO tutorato_registro (incarico_id, data, ore, attivita, insegnamento_riga_id) VALUES (?, ?, ?, ?, ?)', [$incaricoId, $data, $ore, $attivita, $insegnamentoRigaId]);
    }

    /** Corregge una riga non ancora approvata (da approvare o respinta): torna «da approvare», senza la nota del docente. True se l'ha cambiata. */
    public function correggiSeNonApprovata(int $incaricoId, int $riga, string $data, float $ore, string $attivita, ?int $insegnamentoRigaId = null): bool
    {
        return $this->db->esegui("UPDATE tutorato_registro SET data = ?, ore = ?, attivita = ?, insegnamento_riga_id = ?, stato = 'inviata', nota_docente = '', decisa_il = NULL WHERE id = ? AND incarico_id = ? AND stato <> 'approvata'", [$data, $ore, $attivita, $insegnamentoRigaId, $riga, $incaricoId]) > 0;
    }

    /** Toglie una riga non ancora decisa; true se l'ha tolta. */
    public function togliSeDaApprovare(int $incaricoId, int $riga): bool
    {
        return $this->db->esegui("DELETE FROM tutorato_registro WHERE id = ? AND incarico_id = ? AND stato = 'inviata'", [$riga, $incaricoId]) > 0;
    }

    /** Il docente decide una riga: ritorna le righe cambiate (0 se non è cambiato nulla o la query non riesce). */
    public function decidi(int $riga, string $esito, string $nota): int
    {
        return max(0, $this->db->esegui('UPDATE tutorato_registro SET stato = ?, nota_docente = ?, decisa_il = NOW() WHERE id = ?', [$esito, $nota, $riga]));
    }

    public function eliminaDellaLettera(int $incaricoId): void
    {
        $this->db->esegui('DELETE FROM tutorato_registro WHERE incarico_id = ?', [$incaricoId]);
    }
}
