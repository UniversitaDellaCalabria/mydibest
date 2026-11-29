<?php

declare(strict_types=1);

namespace App\Sistema;

use App\Core\Database;

/** Configurazione SMTP e modelli delle email di sistema (tabella impostazioni_sistema, riga 1). */
final class ImpostazioniSistemaRepository
{
    /** Campi di testo salvati dal pannello Sistema, nell'ordine dell'UPDATE */
    public const CAMPI_TESTO = [
        'email_conferma_oggetto', 'email_conferma_corpo', 'email_canc_utente_oggetto', 'email_canc_utente_corpo',
        'email_canc_admin_oggetto', 'email_canc_admin_corpo', 'email_reminder_oggetto', 'email_reminder_corpo',
        'email_attestato_oggetto', 'email_attestato_corpo', 'email_sondaggio_oggetto', 'email_sondaggio_corpo',
    ];

    public function __construct(private Database $db)
    {
    }

    /** La riga che «Revisione finita» scrive nel registro delle attività: la data dell'ultima revisione dei permessi si legge da lì (niente colonne nuove). */
    public const AZIONE_REVISIONE = 'Revisione dei permessi finita';
    /** Finché non c'è una revisione, il promemoria conta da questa riga, scritta al primo giro del cron. */
    public const AZIONE_INIZIO_CONTEGGIO = 'Revisione dei permessi: inizio del conteggio';
    /** Dopo tanti giorni la revisione dei permessi va rifatta (circa 6 mesi). */
    public const GIORNI_REVISIONE = 182;

    /** Quando è stata chiusa l'ultima revisione dei permessi (null = mai). */
    public function revisionePermessiIl(): ?int
    {
        $quando = $this->db->valore('SELECT MAX(data_ora) FROM log_attivita WHERE azione = ?', [self::AZIONE_REVISIONE]);

        return $quando ? (strtotime((string) $quando) ?: null) : null;
    }

    /** Da quando si contano i giorni se non c'è ancora nessuna revisione (null = il cron non è ancora passato). */
    public function inizioConteggioRevisioneIl(): ?int
    {
        $quando = $this->db->valore('SELECT MIN(data_ora) FROM log_attivita WHERE azione = ?', [self::AZIONE_INIZIO_CONTEGGIO]);

        return $quando ? (strtotime((string) $quando) ?: null) : null;
    }

    /** La riga è del cron, quindi senza utente (AuditLog ne chiede uno). */
    public function segnaInizioConteggioRevisione(int $adesso): void
    {
        $this->db->esegui('INSERT INTO log_attivita (utente_id, azione, data_ora) VALUES (NULL, ?, ?)', [self::AZIONE_INIZIO_CONTEGGIO, date('Y-m-d H:i:s', $adesso)]);
    }

    public static function revisioneDaFare(?int $ultima, int $adesso): bool
    {
        return $ultima === null || $adesso - $ultima >= self::GIORNI_REVISIONE * 86400;
    }

    /** @return array<string, mixed>|null la riga 1 (null se manca) */
    public function riga(): ?array
    {
        return $this->db->riga('SELECT * FROM impostazioni_sistema WHERE id = 1');
    }

    /**
     * Il Direttore che firma le convenzioni FSL: nome, email (a cui arriva il link di firma) e codice fiscale (controllo del certificato).
     *
     * @return array{nome: string, email: string, cf: string}
     */
    public function direttoreConvenzioni(): array
    {
        $r = $this->riga() ?: [];

        return ['nome' => (string) ($r['conv_direttore_nome'] ?? ''), 'email' => (string) ($r['conv_direttore_email'] ?? ''), 'cf' => (string) ($r['conv_direttore_cf'] ?? '')];
    }

    public function salvaDirettoreConvenzioni(string $nome, string $email, string $cf): void
    {
        $this->db->esegui('UPDATE impostazioni_sistema SET conv_direttore_nome = ?, conv_direttore_email = ?, conv_direttore_cf = ? WHERE id = 1', [$nome, $email, $cf]);
    }

    /** Minuti prima dell'inizio in cui si apre il check-in con il QR d'aula (predefinito 60; da 0 a 720). */
    public const ANTICIPO_CHECKIN_PREDEFINITO = 60;
    public const ANTICIPO_CHECKIN_MASSIMO = 720;

    /** Quanti minuti prima dell'inizio di un turno si può registrare la presenza con il QR d'aula. Senza colonna o riga vale il predefinito. */
    public function anticipoCheckinMinuti(): int
    {
        try {
            $v = $this->db->valore('SELECT checkin_anticipo_minuti FROM impostazioni_sistema WHERE id = 1');
        } catch (\Throwable) {
            return self::ANTICIPO_CHECKIN_PREDEFINITO;
        }

        return $v === null || $v === '' ? self::ANTICIPO_CHECKIN_PREDEFINITO : max(0, min(self::ANTICIPO_CHECKIN_MASSIMO, (int) $v));
    }

    public function salvaAnticipoCheckin(int $minuti): void
    {
        $this->db->esegui('UPDATE impostazioni_sistema SET checkin_anticipo_minuti = ? WHERE id = 1', [max(0, min(self::ANTICIPO_CHECKIN_MASSIMO, $minuti))]);
    }

    /**
     * Salva server SMTP e, se indicati, i vecchi campi dei testi delle email (CAMPI_TESTO: ora i testi stanno in email_modelli, la pagina Sistema non li
     * manda più e le colonne restano come sono). Se manca una colonna l'aggiornamento non avviene (come prima: nessun errore a schermo).
     *
     * @param array<string, string> $modelli valori di CAMPI_TESTO (solo quelli da cambiare)
     */
    public function salva(string $host, int $porta, string $utente, string $password, string $sicurezza, string $mittenteEmail, string $mittenteNome, array $modelli = []): void
    {
        $valori = [$host, $porta, $utente, $password, $sicurezza, $mittenteEmail, $mittenteNome];
        $campi = [];
        foreach (self::CAMPI_TESTO as $c) {
            if (array_key_exists($c, $modelli)) {
                $campi[] = "$c=?";
                $valori[] = (string) $modelli[$c];
            }
        }
        $this->db->esegui('UPDATE impostazioni_sistema SET
        smtp_host=?, smtp_port=?, smtp_username=?, smtp_password=?, smtp_secure=?, smtp_from_email=?, smtp_from_name=?'
        . ($campi ? ', ' . implode(', ', $campi) : '') . '
        WHERE id = 1', $valori);
    }
}
