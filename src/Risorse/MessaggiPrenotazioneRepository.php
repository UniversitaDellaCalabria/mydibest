<?php

declare(strict_types=1);

namespace App\Risorse;

use App\Core\Database;
use App\Eventi\Righe;

/**
 * Tutto l'SQL dei messaggi e della cronologia di una prenotazione a orario (prenotazioni_risorse_messaggi, v168): i messaggi di chi ha prenotato (ruolo «prenotante») e di chi
 * gestisce la risorsa («gestore»), con un file facoltativo, e le righe automatiche («sistema») di approvazione, rifiuto, annullamento e modifica. Nessuna regola qui: le decide
 * ServizioMessaggiPrenotazione.
 */
final class MessaggiPrenotazioneRepository
{
    public function __construct(private Database $db)
    {
    }

    /** @return int id del messaggio */
    public function aggiungi(int $prenotazioneId, ?int $utenteId, string $autore, string $ruolo, string $testo, string $allegatoNome, string $allegatoFile, string $adesso): int
    {
        return $this->db->inserisci(
            'INSERT INTO prenotazioni_risorse_messaggi (prenotazione_id, utente_id, autore, ruolo, testo, allegato_nome, allegato_file, creato_il) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$prenotazioneId, $utenteId, $autore, $ruolo, $testo, $allegatoNome, $allegatoFile, $adesso]
        );
    }

    /** @return list<array<string, string|null>> la cronologia di una prenotazione in ordine di arrivo */
    public function elenco(int $prenotazioneId): array
    {
        return Righe::testo($this->db->righe('SELECT * FROM prenotazioni_risorse_messaggi WHERE prenotazione_id = ? ORDER BY id', [$prenotazioneId]));
    }

    /**
     * Quanti messaggi (non le righe automatiche) ha ogni prenotazione di un elenco, con UNA query: per il pulsante «Messaggi» sulle righe (R13).
     *
     * @param list<int> $prenotazioniId
     * @return array<int, int> prenotazione_id => quanti (manca chi non ne ha)
     */
    public function quantiPer(array $prenotazioniId): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $prenotazioniId), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }
        $out = [];
        $segni = implode(',', array_fill(0, count($ids), '?'));
        foreach ($this->db->righe("SELECT prenotazione_id, COUNT(*) AS n FROM prenotazioni_risorse_messaggi WHERE prenotazione_id IN ($segni) AND ruolo <> 'sistema' GROUP BY prenotazione_id", $ids) as $r) {
            $out[(int) $r['prenotazione_id']] = (int) $r['n'];
        }

        return $out;
    }

    /** @return array<string, string|null>|null il messaggio con un file allegato (prenotazione_id dice di quale prenotazione) */
    public function conAllegato(int $messaggioId): ?array
    {
        return Righe::riga($this->db->riga("SELECT * FROM prenotazioni_risorse_messaggi WHERE id = ? AND allegato_file <> ''", [$messaggioId]));
    }
}
