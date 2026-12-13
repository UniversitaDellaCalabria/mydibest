<?php

declare(strict_types=1);

namespace App\Assistenza\Push;

use App\Core\Database;
use App\Eventi\Righe;

/** I recapiti push dei browser (tabella push_sottoscrizioni): una riga per dispositivo (indirizzo) e ruolo. */
final class SottoscrizioniRepository
{
    public const OPERATORE = 'operatore';
    public const UTENTE = 'utente';
    public const PERSONA = 'persona';   // chi attiva gli avvisi sul dispositivo per i compiti urgenti di «Da fare per te» (dal profilo)
    /** Dopo tanti invii falliti di fila una sottoscrizione si elimina. */
    public const MAX_ERRORI = 5;
    /** Condizione SQL: un Web Push fatto da un telefono o tablet Android. */
    private const WEB_DI_ANDROID = "endpoint NOT LIKE 'fcm:%' AND agente LIKE '%Android%'";

    public function __construct(private Database $db)
    {
    }

    public static function impronta(string $endpoint): string
    {
        return hash('sha256', $endpoint);
    }

    /**
     * Salva o aggiorna il recapito di un browser per QUEL ruolo, senza toccare gli altri ruoli dello stesso browser (la riga del ruolo passa da una
     * persona all'altra se cambia chi usa il browser).
     *
     * @param array{endpoint: string, p256dh: string, auth: string} $s
     */
    public function salva(array $s, string $ruolo, ?int $utenteId, ?int $conversazioneId, string $agente, string $quando): void
    {
        $this->db->esegui(
            'INSERT INTO push_sottoscrizioni (endpoint_hash, endpoint, p256dh, auth, ruolo, utente_id, conversazione_id, agente, creato_il) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE endpoint = VALUES(endpoint), p256dh = VALUES(p256dh), auth = VALUES(auth), utente_id = VALUES(utente_id),
             conversazione_id = VALUES(conversazione_id), agente = VALUES(agente), errori = 0',
            [self::impronta($s['endpoint']), $s['endpoint'], $s['p256dh'], $s['auth'], $ruolo, $utenteId, $conversazioneId, mb_substr($agente, 0, 200), $quando]
        );
    }

    /** @return array<string, string|null>|null la riga di questo browser per quel ruolo */
    public function perEndpoint(string $endpoint, string $ruolo): ?array
    {
        return Righe::riga($this->db->riga('SELECT * FROM push_sottoscrizioni WHERE endpoint_hash = ? AND ruolo = ?', [self::impronta($endpoint), $ruolo]));
    }

    /** Il browser ha ancora almeno un ruolo? (se sì, il suo recapito serve ancora) */
    public function presente(string $endpoint): bool
    {
        return (int) $this->db->valore('SELECT COUNT(*) FROM push_sottoscrizioni WHERE endpoint_hash = ?', [self::impronta($endpoint)]) > 0;
    }

    /** Toglie il recapito con tutti i suoi ruoli (il servizio push dice che non esiste più). */
    public function eliminaPerEndpoint(string $endpoint): void
    {
        $this->db->esegui('DELETE FROM push_sottoscrizioni WHERE endpoint_hash = ?', [self::impronta($endpoint)]);
    }

    public function eliminaPerEndpointERuolo(string $endpoint, string $ruolo): void
    {
        $this->db->esegui('DELETE FROM push_sottoscrizioni WHERE endpoint_hash = ? AND ruolo = ?', [self::impronta($endpoint), $ruolo]);
    }

    /**
     * Toglie da questo browser i recapiti (avvisi «persona» e «operatore») di persone diverse da $tranneUtente: quelli suoi restano,
     * e resta anche il recapito di chi chiede aiuto in una chat.
     */
    public function eliminaPersonali(string $endpoint, int $tranneUtente): void
    {
        $this->db->esegui(
            "DELETE FROM push_sottoscrizioni WHERE endpoint_hash = ? AND ruolo IN ('persona', 'operatore') AND (utente_id IS NULL OR utente_id <> ?)",
            [self::impronta($endpoint), $tranneUtente]
        );
    }

    /**
     * Chi passa all'app: le sue iscrizioni Web Push di quel ruolo fatte da un telefono o tablet Android (la vecchia app TWA, o Chrome sullo stesso
     * telefono) si tolgono, se no ogni avviso arriverebbe due volte. Quelle di computer e iPhone restano.
     */
    public function eliminaWebDiAndroid(int $utenteId, string $ruolo): void
    {
        $this->db->esegui('DELETE FROM push_sottoscrizioni WHERE utente_id = ? AND ruolo = ? AND ' . self::WEB_DI_ANDROID, [$utenteId, $ruolo]);
    }

    /**
     * Prima di togliere il Web Push di Android dell'operatore: le sue scelte («silenzia», «solo le mie») passano al recapito nuovo, se questo non ne
     * ha già di sue. Fra più browser vale il più recente che ne ha.
     */
    public function passaSceltePerOperatoreDaAndroid(int $utenteId, string $nuovo): void
    {
        $vecchia = $this->db->riga(
            "SELECT silenzia_fino, solo_mie FROM push_sottoscrizioni WHERE utente_id = ? AND ruolo = 'operatore' AND " . self::WEB_DI_ANDROID
            . ' AND (silenzia_fino IS NOT NULL OR solo_mie = 1) ORDER BY id DESC LIMIT 1',
            [$utenteId]
        );
        if ($vecchia !== null) {
            $this->db->esegui(
                "UPDATE push_sottoscrizioni SET silenzia_fino = ?, solo_mie = ? WHERE endpoint_hash = ? AND ruolo = 'operatore' AND utente_id = ?
                 AND silenzia_fino IS NULL AND solo_mie = 0",
                [$vecchia['silenzia_fino'], (int) $vecchia['solo_mie'], self::impronta($nuovo), $utenteId]
            );
        }
    }

    /** Le righe della persona passano al recapito nuovo, con ruoli e preferenze; dove il nuovo c'è già, la vecchia si toglie. */
    public function cambiaRecapito(string $vecchio, string $nuovo, int $utenteId): void
    {
        $this->db->esegui(
            'UPDATE IGNORE push_sottoscrizioni SET endpoint = ?, endpoint_hash = ?, errori = 0 WHERE endpoint_hash = ? AND utente_id = ?',
            [$nuovo, self::impronta($nuovo), self::impronta($vecchio), $utenteId]
        );
        $this->db->esegui('DELETE FROM push_sottoscrizioni WHERE endpoint_hash = ? AND utente_id = ?', [self::impronta($vecchio), $utenteId]);
    }

    /** @return list<array<string, string|null>> */
    public function operatori(): array
    {
        return Righe::testo($this->db->righe("SELECT * FROM push_sottoscrizioni WHERE ruolo = 'operatore'"));
    }

    /** @return list<array<string, string|null>> i dispositivi iscritti agli avvisi dei compiti (una riga per dispositivo) */
    public function persone(): array
    {
        return Righe::testo($this->db->righe("SELECT * FROM push_sottoscrizioni WHERE ruolo = 'persona' AND utente_id IS NOT NULL"));
    }

    /** @return list<array<string, string|null>> */
    public function perUtente(int $utenteId, string $ruolo): array
    {
        return Righe::testo($this->db->righe('SELECT * FROM push_sottoscrizioni WHERE ruolo = ? AND utente_id = ?', [$ruolo, $utenteId]));
    }

    /** I browser di chi ha chiesto aiuto in questa conversazione (con il login o col link personale). @return list<array<string, string|null>> */
    public function perConversazione(int $conversazioneId, ?int $utenteId): array
    {
        return Righe::testo($this->db->righe(
            "SELECT * FROM push_sottoscrizioni WHERE ruolo = 'utente' AND (conversazione_id = ?" . ($utenteId ? ' OR utente_id = ' . (int) $utenteId : '') . ')',
            [$conversazioneId]
        ));
    }

    /** Preferenze di un operatore (valgono per tutti i suoi browser): silenzia fino a quando, solo le chat in carico a lui. */
    public function preferenze(int $utenteId, ?string $silenziaFino, bool $soloMie): void
    {
        $this->db->esegui("UPDATE push_sottoscrizioni SET silenzia_fino = ?, solo_mie = ? WHERE ruolo = 'operatore' AND utente_id = ?", [$silenziaFino, $soloMie ? 1 : 0, $utenteId]);
    }

    /** Esito di un invio: se non è andato bene si conta l'errore e dopo troppi errori di fila il recapito si elimina. */
    public function esito(int $id, bool $ok, string $quando): void
    {
        if ($ok) {
            $this->db->esegui('UPDATE push_sottoscrizioni SET ultimo_invio_il = ?, errori = 0 WHERE id = ?', [$quando, $id]);

            return;
        }
        $this->db->esegui('UPDATE push_sottoscrizioni SET errori = errori + 1 WHERE id = ?', [$id]);
        $this->db->esegui('DELETE FROM push_sottoscrizioni WHERE id = ? AND errori >= ?', [$id, self::MAX_ERRORI]);
    }

    /** La persona ha spento questa categoria di notifiche? (nessuna riga = accesa) */
    public function spenta(int $utenteId, string $categoria): bool
    {
        return (int) $this->db->valore('SELECT COUNT(*) FROM push_preferenze WHERE utente_id = ? AND categoria = ? AND attiva = 0', [$utenteId, $categoria]) > 0;
    }

    /** @return list<string> le categorie spente dalla persona */
    public function spente(int $utenteId): array
    {
        return array_map(static fn (array $r): string => (string) $r['categoria'], $this->db->righe('SELECT categoria FROM push_preferenze WHERE utente_id = ? AND attiva = 0 ORDER BY categoria', [$utenteId]));
    }

    public function scegliCategoria(int $utenteId, string $categoria, bool $attiva): void
    {
        $this->db->esegui('INSERT INTO push_preferenze (utente_id, categoria, attiva) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE attiva = VALUES(attiva)', [$utenteId, $categoria, $attiva ? 1 : 0]);
    }

    /** Il promemoria «Da fare» è già arrivato a questa persona in quel giorno (Y-m-d)? */
    public function promemoriaDelGiorno(int $utenteId, string $giorno): bool
    {
        return (int) $this->db->valore("SELECT COUNT(*) FROM push_sottoscrizioni WHERE ruolo = 'persona' AND utente_id = ? AND da_fare_il = ?", [$utenteId, $giorno]) > 0;
    }

    public function segnaPromemoria(int $utenteId, string $giorno): void
    {
        $this->db->esegui("UPDATE push_sottoscrizioni SET da_fare_il = ? WHERE ruolo = 'persona' AND utente_id = ?", [$giorno, $utenteId]);
    }
}
