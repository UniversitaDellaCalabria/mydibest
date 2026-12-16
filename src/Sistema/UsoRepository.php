<?php

declare(strict_types=1);

namespace App\Sistema;

use App\Core\Database;

/** I conteggi d'uso (tabella uso_giornaliero): una riga per giorno, tipo, chiave, dispositivo e profilo, con il numero di volte. */
final class UsoRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /** Aggiunge uno al conteggio (la riga nasce da sola). false se il database non lo salva. */
    public function aggiungi(string $giorno, string $tipo, string $chiave, string $dispositivo, string $profilo): bool
    {
        return $this->db->esegui(
            'INSERT INTO uso_giornaliero (giorno, tipo, chiave, dispositivo, profilo, n) VALUES (?, ?, ?, ?, ?, 1) ON DUPLICATE KEY UPDATE n = n + 1',
            [$giorno, $tipo, $chiave, $dispositivo, $profilo]
        ) >= 0;
    }

    /** Cancella i conteggi dei giorni prima di $giorno. Righe tolte; -1 se non riesce. */
    public function eliminaPrimaDi(string $giorno): int
    {
        return $this->db->esegui('DELETE FROM uso_giornaliero WHERE giorno < ?', [$giorno]);
    }

    /**
     * I conteggi da $dal a $al (compresi), sommati sui giorni.
     *
     * @return list<array{tipo: string, chiave: string, dispositivo: string, profilo: string, n: int}>
     */
    public function somme(string $dal, string $al): array
    {
        return array_map(static fn (array $r): array => [
            'tipo' => (string) $r['tipo'], 'chiave' => (string) $r['chiave'], 'dispositivo' => (string) $r['dispositivo'], 'profilo' => (string) $r['profilo'], 'n' => (int) $r['n'],
        ], $this->db->righe('SELECT tipo, chiave, dispositivo, profilo, SUM(n) AS n FROM uso_giornaliero WHERE giorno BETWEEN ? AND ? GROUP BY tipo, chiave, dispositivo, profilo', [$dal, $al]));
    }

    /** Il primo giorno con un conteggio (null = la tabella è vuota). */
    public function primoGiorno(): ?string
    {
        $g = $this->db->valore('SELECT MIN(giorno) FROM uso_giornaliero');

        return $g === null ? null : (string) $g;
    }

    /** Il motivo dell'ultimo errore del database ('' se nessuno). */
    public function errore(): string
    {
        return $this->db->ultimoErrore();
    }
}
