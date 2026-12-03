<?php

declare(strict_types=1);

namespace App\Firme;

use App\Core\Database;
use RuntimeException;

/**
 * Le tabelle della firma remota U-Sign (firma_remota_processi, firma_remota_file, firma_remota_utenti): tutto l'SQL sta qui.
 * La colonna token è un segreto: la leggono solo perId() e daControllare(), che servono al servizio per parlare con U-Sign.
 */
final class FirmaRemotaRepository
{
    /** Per quanti giorni dalla chiusura si mostra alla persona una richiesta andata storta. */
    public const GIORNI_VISIBILI = 14;

    public function __construct(private Database $db)
    {
    }

    /** L'ultima risposta di U-Sign su questa persona, se ha meno di $ore ore; null se va chiesta di nuovo. */
    public function puoFirmareInCache(int $utenteId, int $ore): ?bool
    {
        $v = $this->db->valore('SELECT puo_firmare FROM firma_remota_utenti WHERE utente_id = ? AND controllato_il > NOW() - INTERVAL ? HOUR', [$utenteId, $ore]);

        return $v === null ? null : (int) $v === 1;
    }

    public function ricordaPuoFirmare(int $utenteId, bool $puo): void
    {
        $this->db->esegui(
            'INSERT INTO firma_remota_utenti (utente_id, puo_firmare, controllato_il) VALUES (?, ?, NOW()) ON DUPLICATE KEY UPDATE puo_firmare = ?, controllato_il = NOW()',
            [$utenteId, $puo, $puo]
        );
    }

    /** Il documento è già dentro un processo di firma non ancora chiuso? */
    public function inProcessoAperto(string $tipo, int $documentoId): bool
    {
        return $this->db->valore(
            "SELECT 1 FROM firma_remota_file f JOIN firma_remota_processi p ON p.id = f.processo_id WHERE f.tipo = ? AND f.documento_id = ? AND p.stato IN ('aperto', 'in_raccolta') LIMIT 1",
            [$tipo, $documentoId]
        ) !== null;
    }

    /**
     * Salva il processo con i suoi file, tutto o niente.
     *
     * @param list<array{file_id: string, tipo: string, documento_id: int, nome_file: string, titolo: string}> $file
     * @param string $modo «pagina» (si firma sul sito di U-Sign) o «qui» (dentro il portale)
     */
    public function crea(#[\SensitiveParameter] string $token, int $utenteId, string $link, array $file, string $modo = 'pagina'): int
    {
        return $this->db->transazione(function (Database $db) use ($token, $utenteId, $link, $file, $modo): int {
            $id = $db->inserisci('INSERT INTO firma_remota_processi (token, utente_id, link, modo, aggiornato_il) VALUES (?, ?, ?, ?, NOW())', [$token, $utenteId, $link, $modo]);
            if ($id <= 0) {
                throw new RuntimeException('Processo di firma non salvato: ' . $db->ultimoErrore());
            }
            foreach ($file as $f) {
                $valori = [$id, $f['file_id'], $f['tipo'], $f['documento_id'], $f['nome_file'], mb_substr($f['titolo'], 0, 255)];
                if ($db->inserisci('INSERT INTO firma_remota_file (processo_id, file_id, tipo, documento_id, nome_file, titolo) VALUES (?, ?, ?, ?, ?, ?)', $valori) <= 0) {
                    throw new RuntimeException('File del processo di firma non salvato: ' . $db->ultimoErrore());
                }
            }

            return $id;
        });
    }

    /** @return array<string, mixed>|null riga completa, token compreso */
    public function perId(int $id): ?array
    {
        return $this->db->riga('SELECT * FROM firma_remota_processi WHERE id = ?', [$id]);
    }

    /**
     * I processi aperti (di una persona o di tutti), prima quelli controllati da più tempo. «qui_scaduto» = firma nel portale
     * creata da più di $minutiQui minuti.
     *
     * @return list<array<string, mixed>>
     */
    public function daControllare(?int $utenteId, int $massimo, int $minutiQui): array
    {
        $sql = "SELECT id, token, utente_id, (modo = 'qui' AND creato_il < NOW() - INTERVAL ? MINUTE) AS qui_scaduto FROM firma_remota_processi WHERE stato = 'aperto'"
            . ($utenteId !== null ? ' AND utente_id = ?' : '') . ' ORDER BY aggiornato_il, id LIMIT ?';

        return $this->db->righe($sql, $utenteId !== null ? [$minutiQui, $utenteId, $massimo] : [$minutiQui, $massimo]);
    }

    /** I processi rimasti «in raccolta» perché un giro si è interrotto tornano aperti. */
    public function liberaInterrotti(int $minuti): void
    {
        $this->db->esegui("UPDATE firma_remota_processi SET stato = 'aperto' WHERE stato = 'in_raccolta' AND aggiornato_il < NOW() - INTERVAL ? MINUTE", [$minuti]);
    }

    /** Prende il processo per sé (da «$da» a «in_raccolta»); false se nel frattempo l'ha preso qualcun altro. */
    public function prenota(int $id, string $da = 'aperto'): bool
    {
        return $this->db->esegui("UPDATE firma_remota_processi SET stato = 'in_raccolta', aggiornato_il = NOW() WHERE id = ? AND stato = ?", [$id, $da]) === 1;
    }

    /** Il processo prenotato torna allo stato di prima, senza altre novità (annullamento non riuscito). */
    public function rilascia(int $id, string $stato): void
    {
        $this->db->esegui("UPDATE firma_remota_processi SET stato = ?, aggiornato_il = NOW() WHERE id = ? AND stato = 'in_raccolta'", [$stato, $id]);
    }

    /** U-Sign ha risposto e il processo non è finito: torna aperto. */
    public function ancoraAperto(int $id, string $statoUsign): void
    {
        $this->db->esegui(
            "UPDATE firma_remota_processi SET stato = 'aperto', stato_usign = ?, ultimo_errore = '', tentativi = 0, aggiornato_il = NOW() WHERE id = ? AND stato = 'in_raccolta'",
            [mb_substr($statoUsign, 0, 40), $id]
        );
    }

    /** Il controllo non è riuscito: torna aperto e si riprova al giro dopo; con $conta si somma ai tentativi falliti di fila. */
    public function fallito(int $id, string $errore, bool $conta): void
    {
        $this->db->esegui(
            "UPDATE firma_remota_processi SET stato = 'aperto', chiuso_il = NULL, tentativi = tentativi + ?, ultimo_errore = ?, aggiornato_il = NOW() WHERE id = ? AND stato = 'in_raccolta'",
            [$conta ? 1 : 0, mb_substr($errore, 0, 500), $id]
        );
    }

    /** Chiude il processo prenotato; stato di U-Sign e motivo restano quelli di prima se non si passano. */
    public function chiudi(int $id, string $stato, ?string $statoUsign = null, ?string $motivo = null, string $errore = ''): void
    {
        $this->db->esegui(
            "UPDATE firma_remota_processi SET stato = ?, stato_usign = COALESCE(?, stato_usign), motivo_rifiuto = COALESCE(?, motivo_rifiuto), ultimo_errore = ?, aggiornato_il = NOW(), chiuso_il = NOW()
             WHERE id = ? AND stato = 'in_raccolta'",
            [$stato, $statoUsign === null ? null : mb_substr($statoUsign, 0, 40), $motivo === null ? null : mb_substr($motivo, 0, 1000), mb_substr($errore, 0, 500), $id]
        );
    }

    /** Quanti documenti di questa persona sono stati registrati da U-Sign, in tutto: la differenza prima/dopo un controllo dice quanti ne ha registrati. */
    public function registrati(int $utenteId): int
    {
        return (int) $this->db->valore(
            "SELECT COUNT(*) FROM firma_remota_file f JOIN firma_remota_processi p ON p.id = f.processo_id WHERE p.utente_id = ? AND f.esito = 'registrato'",
            [$utenteId]
        );
    }

    /** @return list<array<string, mixed>> */
    public function file(int $processoId): array
    {
        return $this->db->righe('SELECT * FROM firma_remota_file WHERE processo_id = ? ORDER BY id', [$processoId]);
    }

    public function esitoFile(int $id, string $esito, string $messaggio, ?string $copia = null): void
    {
        $this->db->esegui(
            "UPDATE firma_remota_file SET esito = ?, messaggio = ?, percorso_copia = ?, registrato_il = IF(? = 'registrato', NOW(), NULL) WHERE id = ?",
            [$esito, mb_substr($messaggio, 0, 500), $copia, $esito, $id]
        );
    }

    /**
     * I processi che la persona deve ancora seguire: non chiusi o rifiutati; per GIORNI_VISIBILI dalla chiusura anche quelli con un file
     * che non si è potuto registrare (errore o scartato). Senza il token.
     *
     * @return list<array<string, mixed>> ogni processo con la chiave «file»
     */
    public function inAttesa(int $utenteId): array
    {
        $processi = $this->db->righe(
            "SELECT p.id, p.stato, p.stato_usign, p.motivo_rifiuto, p.link, p.modo, p.ultimo_errore, p.tentativi, p.creato_il, p.aggiornato_il, p.chiuso_il FROM firma_remota_processi p
             WHERE p.utente_id = ? AND (p.stato IN ('aperto', 'in_raccolta', 'rifiutato')
                 OR (p.stato <> 'annullato' AND p.chiuso_il > NOW() - INTERVAL ? DAY
                     AND EXISTS (SELECT 1 FROM firma_remota_file f WHERE f.processo_id = p.id AND f.esito IN ('errore', 'scartato'))))
             ORDER BY p.id DESC",
            [$utenteId, self::GIORNI_VISIBILI]
        );
        foreach ($processi as &$p) {
            $p['file'] = $this->db->righe('SELECT tipo, documento_id, nome_file, titolo, esito, messaggio FROM firma_remota_file WHERE processo_id = ? ORDER BY id', [(int) $p['id']]);
        }
        unset($p);

        return $processi;
    }
}
