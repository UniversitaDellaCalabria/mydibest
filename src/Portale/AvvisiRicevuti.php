<?php

declare(strict_types=1);

namespace App\Portale;

use App\Core\Database;
use App\Core\Orologio;
use Throwable;

/**
 * Gli avvisi mandati a una persona (tabella avvisi_ricevuti): quello che nell'app si legge in «Notifiche». Li scrive App\Assistenza\Push\ServizioPush quando
 * manda la notifica, anche a chi non ha nessun telefono iscritto. Titolo e testo sono quelli della notifica (quindi senza dati personali dove la notifica
 * non ne ha). Come sul telefono, un avviso non ancora letto con lo stesso tag viene sostituito dal nuovo. Si tengono GIORNI giorni (cron).
 * Scrivere l'elenco non deve mai far perdere la notifica: un errore si annota e basta.
 */
final class AvvisiRicevuti
{
    public const GIORNI = 90;
    public const QUANTI = 50;

    public function __construct(private readonly Database $db, private readonly Orologio $orologio)
    {
    }

    /** @return int l'id dell'avviso, 0 se non è stato scritto */
    public function registra(int $utenteId, string $categoria, string $titolo, string $testo, string $link, string $tag): int
    {
        if ($utenteId <= 0 || trim($titolo) === '') {
            return 0;
        }
        $dati = [mb_substr($categoria, 0, 30), mb_substr($titolo, 0, 255), mb_substr($testo, 0, 500), mb_substr($link, 0, 1000)];
        $tag = mb_substr($tag, 0, 150);
        try {
            $id = $tag === '' ? 0 : (int) $this->db->valore('SELECT id FROM avvisi_ricevuti WHERE utente_id = ? AND tag = ? AND letto_il IS NULL ORDER BY id DESC LIMIT 1', [$utenteId, $tag]);
            if ($id > 0) {
                $this->db->esegui('UPDATE avvisi_ricevuti SET categoria = ?, titolo = ?, testo = ?, link = ?, creato_il = ? WHERE id = ?', [...$dati, $this->adesso(), $id]);

                return $id;
            }

            return $this->db->inserisci('INSERT INTO avvisi_ricevuti (utente_id, categoria, titolo, testo, link, tag, creato_il) VALUES (?, ?, ?, ?, ?, ?, ?)', [$utenteId, ...$dati, $tag, $this->adesso()]);
        } catch (Throwable $e) {
            error_log('[Avvisi ricevuti] non scritto: ' . $e->getMessage());

            return 0;
        }
    }

    /** Gli ultimi avvisi della persona, dal più nuovo. @return list<array<string, mixed>> */
    public function ultimi(int $utenteId, int $quanti = self::QUANTI): array
    {
        return $this->db->righe('SELECT id, categoria, titolo, testo, link, creato_il, letto_il FROM avvisi_ricevuti WHERE utente_id = ? ORDER BY creato_il DESC, id DESC LIMIT ' . max(1, $quanti), [$utenteId]);
    }

    public function nonLetti(int $utenteId): int
    {
        return (int) $this->db->valore('SELECT COUNT(*) FROM avvisi_ricevuti WHERE utente_id = ? AND letto_il IS NULL', [$utenteId]);
    }

    /** Segna letto un avviso della persona. false se non è suo o non esiste. */
    public function segnaLetto(int $utenteId, int $id): bool
    {
        if ((int) $this->db->valore('SELECT COUNT(*) FROM avvisi_ricevuti WHERE id = ? AND utente_id = ?', [$id, $utenteId]) === 0) {
            return false;
        }
        $this->db->esegui('UPDATE avvisi_ricevuti SET letto_il = ? WHERE id = ? AND utente_id = ? AND letto_il IS NULL', [$this->adesso(), $id, $utenteId]);

        return true;
    }

    public function segnaTutti(int $utenteId): void
    {
        $this->db->esegui('UPDATE avvisi_ricevuti SET letto_il = ? WHERE utente_id = ? AND letto_il IS NULL', [$this->adesso(), $utenteId]);
    }

    /** Toglie gli avvisi più vecchi di GIORNI giorni, letti o no. Ritorna quanti. */
    public function pulisci(): int
    {
        return max(0, $this->db->esegui('DELETE FROM avvisi_ricevuti WHERE creato_il < ?', [$this->orologio->adesso()->modify('-' . self::GIORNI . ' days')->format('Y-m-d H:i:s')]));
    }

    private function adesso(): string
    {
        return $this->orologio->adesso()->format('Y-m-d H:i:s');
    }
}
