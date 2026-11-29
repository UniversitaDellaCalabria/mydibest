<?php

declare(strict_types=1);

namespace App\Iscritti\Vista;

use App\Infrastructure\Documenti\TabellaEsportabile;
use App\Iscrizioni\Allegati;

/** Esportazione degli iscritti di un'area in Excel (tabella HTML) e CSV: stesso testo di sempre, scritto direttamente sull'output. */
final class EsportaIscritti
{
    private const INTESTAZIONI = ['Codice', 'Stato', 'Presenza', 'Posti', 'Nome', 'Cognome', 'Matricola', 'Email', 'Evento', 'Turno', 'Data', 'Ora'];

    /**
     * Tabella HTML che Excel apre come foglio.
     *
     * @param list<array<string, mixed>> $righe righe di IscrittiRepository::perEsportazione()
     * @param array<array-key, string|null> $colonneCustom campi personalizzati (nome_campo => etichetta)
     */
    public static function excel(array $righe, array $colonneCustom, bool $conStudenti): void
    {
        echo '<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel" xmlns="http://www.w3.org/TR/REC-html40"><head><meta charset="utf-8"></head><body><table border="1">';
        echo '<tr><th>Codice</th><th>Stato</th><th>Presenza</th><th>Posti</th><th>Nome</th><th>Cognome</th><th>Matricola</th><th>Email</th><th>Evento</th><th>Turno</th><th>Data</th><th>Ora</th>';
        foreach ($colonneCustom as $etichetta) {
            echo '<th>' . self::c($etichetta) . '</th>';
        }
        if ($conStudenti) {
            echo '<th>N. studenti in elenco</th><th>Studenti (per gli attestati)</th>';
        }
        echo '<th>Data Registrazione</th></tr>';
        foreach ($righe as $row) {
            $json = self::datiModulo($row['dati_custom_json'] ?? null);
            echo '<tr><td>' . self::c($row['codice_prenotazione']) . '</td><td>' . self::c($row['stato']) . '</td><td>' . ($row['presente'] == 1 ? 'SI' : 'NO') . '</td><td>' . self::c($row['num_posti']) . '</td><td>' . self::c($row['nome']) . '</td><td>' . self::c($row['cognome']) . '</td><td>' . self::c($row['matricola_effettiva']) . '</td><td>' . self::c($row['email']) . '</td><td>' . self::c($row['evento']) . '</td><td>' . self::c($row['nome_turno'] ?? '') . '</td><td>' . self::c($row['data_turno'] ?? '') . '</td><td>' . self::c($row['orario_inizio'] ?? '') . '</td>';
            foreach ($colonneCustom as $chiave => $etichetta) {
                echo '<td>' . self::c(self::valoreCampo($json, (string) $chiave, (string) $etichetta)) . '</td>';
            }
            if ($conStudenti) {
                echo '<td>' . (int) $row['n_studenti'] . '</td><td>' . self::c((string) $row['studenti']) . '</td>';
            }
            echo '<td>' . self::c($row['data_prenotazione']) . '</td></tr>';
        }
        echo '</table></body></html>';
    }

    /**
     * File CSV.
     *
     * @param list<array<string, mixed>> $righe righe di IscrittiRepository::perEsportazione()
     * @param array<array-key, string|null> $colonneCustom campi personalizzati (nome_campo => etichetta)
     */
    public static function csv(array $righe, array $colonneCustom, bool $conStudenti): void
    {
        $output = fopen('php://output', 'w');
        if ($output === false) {
            return;
        }
        $intestazioni = self::INTESTAZIONI;
        foreach ($colonneCustom as $etichetta) {
            $intestazioni[] = $etichetta;
        }
        if ($conStudenti) {
            $intestazioni[] = 'N. studenti in elenco';
            $intestazioni[] = 'Studenti (per gli attestati)';
        }
        $intestazioni[] = 'Data Registrazione';
        fputcsv($output, array_map([TabellaEsportabile::class, 'cella'], $intestazioni), ',', '"', '\\');
        foreach ($righe as $row) {
            $json = self::datiModulo($row['dati_custom_json'] ?? null);
            $riga = [$row['codice_prenotazione'], $row['stato'], ($row['presente'] == 1 ? 'SI' : 'NO'), $row['num_posti'], $row['nome'], $row['cognome'], $row['matricola_effettiva'], $row['email'], $row['evento'], $row['nome_turno'] ?? '', $row['data_turno'] ?? '', $row['orario_inizio'] ?? ''];
            foreach ($colonneCustom as $chiave => $etichetta) {
                $riga[] = self::valoreCampo($json, (string) $chiave, (string) $etichetta);
            }
            if ($conStudenti) {
                $riga[] = (int) $row['n_studenti'];
                $riga[] = (string) $row['studenti'];
            }
            $riga[] = $row['data_prenotazione'];
            fputcsv($output, array_map([TabellaEsportabile::class, 'cella'], $riga), ',', '"', '\\');
        }
        fclose($output);
    }

    /**
     * Intestazioni e righe dell'esportazione (le stesse del CSV), per i tre formati.
     *
     * @param list<array<string, mixed>> $righe righe di IscrittiRepository::perEsportazione()
     * @param array<array-key, string|null> $colonneCustom campi personalizzati (nome_campo => etichetta)
     * @return array{0: list<string>, 1: list<list<string>>}
     */
    public static function tabella(array $righe, array $colonneCustom, bool $conStudenti): array
    {
        $intestazioni = self::INTESTAZIONI;
        foreach ($colonneCustom as $etichetta) {
            $intestazioni[] = (string) $etichetta;
        }
        if ($conStudenti) {
            $intestazioni[] = 'N. studenti in elenco';
            $intestazioni[] = 'Studenti (per gli attestati)';
        }
        $intestazioni[] = 'Data Registrazione';
        $out = [];
        foreach ($righe as $row) {
            $json = self::datiModulo($row['dati_custom_json'] ?? null);
            $riga = [$row['codice_prenotazione'], $row['stato'], ($row['presente'] == 1 ? 'SI' : 'NO'), $row['num_posti'], $row['nome'], $row['cognome'], $row['matricola_effettiva'], $row['email'], $row['evento'], $row['nome_turno'] ?? '', $row['data_turno'] ?? '', $row['orario_inizio'] ?? ''];
            foreach ($colonneCustom as $chiave => $etichetta) {
                $riga[] = self::valoreCampo($json, (string) $chiave, (string) $etichetta);
            }
            if ($conStudenti) {
                $riga[] = (int) $row['n_studenti'];
                $riga[] = (string) $row['studenti'];
            }
            $riga[] = $row['data_prenotazione'];
            $out[] = array_map(static fn ($v) => (string) $v, $riga);
        }

        return [$intestazioni, $out];
    }

    /** Scarica l'elenco in Excel (xlsx), PDF o CSV. */
    public static function scarica(string $formato, array $righe, array $colonneCustom, bool $conStudenti, string $nomeFile, string $titolo): void
    {
        [$int, $dati] = self::tabella($righe, $colonneCustom, $conStudenti);
        (new \App\Infrastructure\Documenti\TabellaEsportabile($titolo, $int, $dati, 'Stampato il ' . date('d/m/Y')))->scarica($formato, $nomeFile);
    }

    /**
     * Valore del campo nei dati del modulo: per nome esatto, altrimenti per un nome che differisce solo per maiuscole o per gli spazi
     * dell'etichetta scritti come «_».
     *
     * @param array<array-key, mixed> $json
     */
    private static function valoreCampo(array $json, string $chiave, string $etichetta): mixed
    {
        $valore = $json[$chiave] ?? '';
        if ($valore === '') {
            foreach ($json as $jk => $jv) {
                if (strtolower((string) $jk) === strtolower($chiave) || strtolower((string) $jk) === strtolower(str_replace(' ', '_', $etichetta))) {
                    $valore = $jv;
                    break;
                }
            }
        }

        // Gli allegati escono come indirizzi della pagina che chiede l'accesso, non come percorsi del file
        return is_string($valore) && str_contains($valore, Allegati::CARTELLA)
            ? Allegati::inTesto($valore, \App\Core\App::get(\App\Core\Sito::class)->urlBase() . '/')
            : $valore;
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function datiModulo(mixed $json): array
    {
        $dati = json_decode((string) $json, true);

        return is_array($dati) ? $dati : [];
    }

    private static function h(mixed $v): string
    {
        return htmlspecialchars((string) ($v ?? ''));
    }

    /** Una cella della tabella HTML che Excel apre: prima la regola unica delle celle (TabellaEsportabile::cella), poi l'escape. */
    private static function c(mixed $v): string
    {
        return htmlspecialchars(TabellaEsportabile::cella($v ?? ''));
    }
}
