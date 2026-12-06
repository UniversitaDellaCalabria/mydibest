<?php

declare(strict_types=1);

namespace App\Risorse;

use App\Core\Database;

/**
 * Migrazione v165 del diario di bordo a tratte: ogni diario di prima (una riga di risorse_diario con una data o dei km) diventa la PRIMA TRATTA del suo viaggio
 * (data, conducente, km iniziali e finali, litri; le ore e i luoghi si ricavano dalle risposte salvate, dai campi che hanno il ruolo «ora di partenza/arrivo» o
 * l'etichetta «Luogo di partenza/arrivo»). Il resto (segnalazioni, verifica, chi l'ha compilato) resta nella testata, che è la stessa riga di prima: nessun
 * diario cambia indirizzo o viene perso.
 *
 * Una volta sola e ripetibile senza doppioni: scatta solo se la tabella delle tratte è vuota (cioè al primo aggiornamento a v165), tutto in UNA transazione (o
 * tutte le tratte o nessuna), e comunque non scrive mai una seconda tratta per un diario che ne ha già una. Un campo vuoto resta vuoto (km mai inventati).
 */
final class MigrazioneDiariInTratte
{
    /** Ruoli → etichette dei campi del diario di partenza di PRIMA delle tratte (modulo cartaceo): servono per leggere i diari scritti allora, quando la risorsa non aveva una configurazione sua. */
    public const CAMPI_DI_PRIMA = ['data' => 'Data', 'conducente' => 'Nome e cognome del conducente', 'ora_partenza' => 'Ora di partenza', 'ora_arrivo' => 'Ora di arrivo',
        'km_iniziali' => 'Km iniziali', 'km_finali' => 'Km finali', 'litri' => 'Rifornimento di carburante (litri)'];

    /** @return int le tratte create */
    public static function esegui(Database $db): int
    {
        if ((int) ($db->valore('SELECT COUNT(*) FROM risorse_diario_tratte') ?? 1) > 0) {
            return 0;
        }
        $diari = $db->righe(
            'SELECT d.*, r.diario_json, p.inizio AS pren_inizio
             FROM risorse_diario d JOIN risorse r ON r.id = d.risorsa_id LEFT JOIN prenotazioni_risorse p ON p.id = d.prenotazione_id
             WHERE (d.data IS NOT NULL OR d.km_iniziali IS NOT NULL OR d.km_finali IS NOT NULL)
               AND NOT EXISTS (SELECT 1 FROM risorse_diario_tratte t WHERE t.diario_id = d.id) ORDER BY d.id'
        );
        if ($diari === []) {
            return 0;
        }

        return (int) $db->transazione(static function (Database $db) use ($diari): int {
            $n = 0;
            foreach ($diari as $d) {
                $data = (string) ($d['data'] ?? '');
                if ($data === '') {
                    $data = substr((string) ($d['pren_inizio'] ?? ''), 0, 10);
                }
                if ($data === '') {
                    $data = substr((string) ($d['compilato_il'] ?? ''), 0, 10);
                }
                if ($data === '' || strtotime($data) === false) {
                    continue;
                }
                [$ruoli, $perEtichetta] = self::risposte($d);
                $ora = static fn (string $ruolo): ?string => ($v = $ruoli[$ruolo] ?? '') !== '' && preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $v) === 1 ? substr($v . ':00', 0, 8) : null;
                $db->esegui(
                    'INSERT INTO risorse_diario_tratte (diario_id, prenotazione_id, risorsa_id, data, conducente, partenza_luogo, partenza_ora, arrivo_luogo, arrivo_ora, km_iniziali, km_finali, litri, note, inserita_da, inserita_il)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        (int) $d['id'], (int) $d['prenotazione_id'], (int) $d['risorsa_id'], $data, mb_substr((string) ($d['conducente'] ?? ''), 0, 200),
                        mb_substr($perEtichetta['luogo di partenza'] ?? '', 0, 200), $ora('ora_partenza'), mb_substr($perEtichetta['luogo di arrivo'] ?? '', 0, 200), $ora('ora_arrivo'),
                        $d['km_iniziali'] !== null ? (int) $d['km_iniziali'] : null, $d['km_finali'] !== null ? (int) $d['km_finali'] : null,
                        $d['litri'] !== null ? $d['litri'] : null, '', mb_substr((string) ($d['compilato_da'] ?? ''), 0, 200), $d['compilato_il'] ?: date('Y-m-d H:i:s'),
                    ]
                );
                ++$n;
            }

            return $n;
        });
    }

    /**
     * Le risposte salvate di un diario: per ruolo (ora_partenza, ora_arrivo…) secondo la configurazione della risorsa e per etichetta in minuscolo.
     *
     * @param array<string, mixed> $d riga di risorse_diario con diario_json
     * @return array{0: array<string, string>, 1: array<string, string>}
     */
    private static function risposte(array $d): array
    {
        $conf = json_decode((string) ($d['diario_json'] ?? ''), true);
        $ruoli = is_array($conf) && !empty($conf['campi']) ? (array) ($conf['ruoli'] ?? []) : self::CAMPI_DI_PRIMA;
        $perEtichetta = [];
        foreach (json_decode((string) ($d['valori_json'] ?? ''), true) ?: [] as $r) {
            if (is_array($r) && isset($r['etichetta'])) {
                $v = $r['valore'] ?? '';
                $perEtichetta[mb_strtolower(trim((string) $r['etichetta']))] = trim(is_array($v) ? implode(', ', $v) : (string) $v);
            }
        }
        $perRuolo = [];
        foreach ($ruoli as $ruolo => $etichetta) {
            $perRuolo[(string) $ruolo] = $perEtichetta[mb_strtolower(trim((string) $etichetta))] ?? '';
        }

        return [$perRuolo, $perEtichetta];
    }
}
