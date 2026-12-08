<?php

declare(strict_types=1);

namespace App\Sistema;

use App\Core\Database;

/**
 * Gli accessi da tenere d'occhio negli ultimi giorni, per il riepilogo settimanale agli amministratori (ReportEmailSettimanale):
 * le simulazioni «Entra come…» (registro delle operazioni, a nome dell'amministratore vero) e le aperture dei dati bancari del tutorato
 * (dichiarazione e modello SCAFIS con l'IBAN, tabella tutorato_accessi_dati). Legge soltanto.
 */
final class AccessiRiservati
{
    public function __construct(private Database $db)
    {
    }

    /**
     * Le simulazioni cominciate negli ultimi $giorni giorni, dalla più recente.
     *
     * @return list<array{quando: string, amministratore: string, come: string}>
     */
    public function simulazioni(int $giorni = 7): array
    {
        $righe = $this->db->righe(
            "SELECT l.data_ora, l.dettagli_json, TRIM(CONCAT(COALESCE(u.nome, ''), ' ', COALESCE(u.cognome, ''))) AS chi
               FROM log_attivita l LEFT JOIN utenti u ON u.id = l.utente_id
              WHERE l.azione = 'Simulazione di accesso: inizio' AND l.data_ora >= DATE_SUB(NOW(), INTERVAL ? DAY)
              ORDER BY l.id DESC LIMIT 100",
            [$giorni]
        );
        $esito = [];
        foreach ($righe as $r) {
            $d = json_decode((string) $r['dettagli_json'], true);
            $esito[] = [
                'quando' => (string) $r['data_ora'],
                'amministratore' => (string) $r['chi'] !== '' ? (string) $r['chi'] : 'utente sconosciuto',
                'come' => is_array($d) ? trim((string) ($d['Come'] ?? '') . (!empty($d['Profili']) ? ' (' . $d['Profili'] . ')' : '')) : '',
            ];
        }

        return $esito;
    }

    /**
     * Chi ha aperto i dati bancari del tutorato negli ultimi $giorni giorni, raggruppato per persona.
     *
     * @return list<array{chi: string, volte: int, lettere: int, ultima: string}>
     */
    public function datiBancari(int $giorni = 7): array
    {
        return array_map(
            static fn (array $r): array => ['chi' => (string) $r['chi'], 'volte' => (int) $r['volte'], 'lettere' => (int) $r['lettere'], 'ultima' => (string) $r['ultima']],
            $this->db->righe(
                "SELECT COALESCE(NULLIF(utente_email, ''), CONCAT('utente ', COALESCE(utente_id, '?'))) AS chi, COUNT(*) AS volte,
                        COUNT(DISTINCT incarico_id) AS lettere, MAX(creato_il) AS ultima
                   FROM tutorato_accessi_dati WHERE creato_il >= DATE_SUB(NOW(), INTERVAL ? DAY)
                  GROUP BY chi ORDER BY volte DESC LIMIT 50",
                [$giorni]
            )
        );
    }

    /** La sezione HTML del riepilogo (testi già escapati). */
    public function sezioneHtml(int $giorni = 7): string
    {
        $h = static fn ($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        $data = static fn (string $d): string => ($t = strtotime($d)) ? date('d/m H:i', $t) : $d;
        $sim = $this->simulazioni($giorni);
        $banca = $this->datiBancari($giorni);
        $html = '<p><strong>Accessi riservati della settimana</strong></p>';
        if ($sim === []) {
            $html .= '<p>«Entra come…»: nessuna simulazione.</p>';
        } else {
            $html .= '<p>«Entra come…» (' . count($sim) . '):</p><ul>';
            foreach ($sim as $s) {
                $html .= '<li>' . $h($data($s['quando'])) . ' · <strong>' . $h($s['amministratore']) . '</strong> come ' . $h($s['come'] !== '' ? $s['come'] : '?') . '</li>';
            }
            $html .= '</ul>';
        }
        if ($banca === []) {
            $html .= '<p>Dati bancari del tutorato (IBAN): nessuna apertura.</p>';
        } else {
            $html .= '<p>Dati bancari del tutorato (IBAN, dichiarazione e modello SCAFIS):</p><ul>';
            foreach ($banca as $b) {
                $html .= '<li><strong>' . $h($b['chi']) . '</strong>: ' . $b['volte'] . ($b['volte'] === 1 ? ' apertura' : ' aperture') . ' su '
                       . $b['lettere'] . ($b['lettere'] === 1 ? ' lettera' : ' lettere') . ', l\'ultima il ' . $h($data($b['ultima'])) . '</li>';
            }
            $html .= '</ul>';
        }

        return $html . "<p style='font-size:13px;color:#475569;'>Se qualcosa non ti torna, il dettaglio è nel registro delle operazioni (Sistema) e nella scheda di ogni lettera di incarico.</p>";
    }
}
