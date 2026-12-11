<?php

declare(strict_types=1);

namespace App\Pubblicazioni;

use App\Portale\Vista\Testi;

/**
 * Quello che il docente ha inviato, per la scheda del pannello: le stesse righe di RiepilogoRichiesta (già «escapate») con in più i file
 * scaricabili dalla pagina allegato_pubblicazione.php (che ricontrolla il permesso a ogni richiesta), il testo da copiare di ogni campo e quello
 * di tutta la notizia.
 */
final class VistaRichiesta
{
    /**
     * Le righe (etichetta, valore in HTML) di una richiesta; allegati e immagini sono link di scaricamento. Le righe con un valore (non «—», non i file)
     * hanno un terzo elemento, quello che «Copia» mette negli appunti: «testo» semplice e, per contenuto (e la vecchia descrizione), anche «html» (null per gli altri).
     * Testo e HTML da copiare NON sono escapati per un attributo: lo fa chi li scrive nella pagina.
     *
     * @param array<string, mixed> $p la riga di pubblicazioni
     * @param list<array<string, mixed>> $allegati le righe di pubblicazioni_allegati
     * @param string $base prefisso dell'indirizzo di allegato_pubblicazione.php (dal pannello: «../»)
     * @param ConfigurazioneCampi|null $config i nomi dei campi come li ha impostati l'amministratore: un campo nascosto compare solo se la richiesta (arrivata
     *   quando era visibile) ha un valore
     * @return list<array{0: string, 1: string, 2?: array{testo: string, html: ?string}}>
     */
    public static function righe(array $p, array $allegati, string $base = '../', ?ConfigurazioneCampi $config = null): array
    {
        return array_map(static fn (array $r): array => array_slice($r, 1), self::righeConChiave($p, $allegati, $base, $config));
    }

    /**
     * Come righe(), con la chiave del campo davanti (quella di ConfigurazioneCampi, o «locandina», «social_copertina»…): serve alla pagina di chi controlla, che mostra i testi
     * correggibili in un modulo e il resto (i file, quello che è nascosto) a sola lettura.
     *
     * @param array<string, mixed> $p
     * @param list<array<string, mixed>> $allegati
     * @return list<array{0: string, 1: string, 2: string, 3?: array{testo: string, html: ?string}}> chiave, etichetta, valore in HTML, e se c'è quello da copiare
     */
    public static function righeConChiave(array $p, array $allegati, string $base = '../', ?ConfigurazioneCampi $config = null): array
    {
        $config ??= ConfigurazioneCampi::predefinita();
        $tipiNuovi = array_column($config->campiExtra(), 'tipo', 'chiave');
        // I file entrano come link di scaricamento (RiepilogoRichiesta li scrive come nomi, senza link)
        $righe = [];
        foreach (RiepilogoRichiesta::righeConChiave($p, $allegati, $config, true) as [$chiave, $etichetta, $valore]) {
            if ($chiave === 'locandina') {
                $valore = self::elencoLink($p, $allegati, 'locandina', $base);
            } elseif ($chiave === 'allegati') {
                $valore = self::elencoLink($p, $allegati, 'allegato', $base);
            } elseif ($chiave === 'immagini') {
                $valore = self::elencoLink($p, $allegati, 'immagine', $base);
            } elseif ($chiave === 'social_copertina') {
                $valore = self::copertinaSocial($p, $allegati, $base);
            }
            $riga = [$chiave, $etichetta, $valore];
            $copia = self::daCopiare($chiave, $p, $tipiNuovi[$chiave] ?? null);
            if ($copia !== null) {
                $riga[] = $copia;
            }
            $righe[] = $riga;
        }

        return $righe;
    }

    /**
     * Quello che «Copia» mette negli appunti per un campo: date gg/mm/aaaa, modalità e destinatari in parole, indirizzi uno per riga, il contenuto (e la
     * breve descrizione delle richieste di prima) con la formattazione («html») e senza («testo», con gli a capo). Null se non c'è niente da copiare (e per
     * le righe dei file).
     *
     * @param array<string, mixed> $p
     * @param string|null $tipoNuovo il tipo di un campo aggiunto dall'amministratore (x_<n>); null per i campi di sempre
     * @return array{testo: string, html: ?string}|null
     */
    private static function daCopiare(string $chiave, array $p, ?string $tipoNuovo): ?array
    {
        $v = trim(str_replace("\r\n", "\n", (string) ($p[$chiave] ?? '')));
        $html = null;
        if ($tipoNuovo !== null) {
            $testo = ConfigurazioneCampi::valoreInParole($tipoNuovo, $v);
        } else {
            $testo = match ($chiave) {
                'locandina', 'allegati', 'immagini', 'social_copertina' => '',
                'social' => $v === '' ? '' : ((int) $v === 1 ? 'Sì' : 'No'),
                'data_evento', 'data_inizio_pubblicazione' => RiepilogoRichiesta::data($v),
                'modalita' => Costanti::MODALITA[$v] ?? '',
                'url_docente', 'altri_link_docente' => implode("\n", preg_split('/\s+/u', $v, -1, PREG_SPLIT_NO_EMPTY) ?: []),
                'destinatari' => implode(', ', array_column(array_intersect_key(Costanti::DESTINATARI, array_filter($p)), 0)),
                'contenuto', 'descrizione' => '',
                default => $v,
            };
            if ($chiave === 'contenuto' || $chiave === 'descrizione') {
                $pulito = Testi::pulisciHtmlSemplice($v);
                $testo = self::testoConACapo($pulito);
                // senza nessun tag (riga scritta a mano) basta il testo, che conserva gli a capo
                $html = str_contains($pulito, '<') ? $pulito : null;
            }
        }

        return $testo === '' ? null : ['testo' => $testo, 'html' => $html];
    }

    /** L'HTML semplice come testo, con gli a capo al posto di paragrafi, righe ed elenchi (per incollare dove la formattazione non arriva). */
    private static function testoConACapo(string $html): string
    {
        if (str_contains($html, '<')) {
            $html = (string) preg_replace('/\s*\n\s*/', ' ', $html); // gli a capo del sorgente HTML non contano
            $html = (string) preg_replace(['#<br\s*/?>#i', '#</li>#i', '#</(p|ul|ol)>#i'], ["\n", "\n", "\n\n"], $html);
        }
        $testo = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $testo = (string) preg_replace('/[ \t\x{00A0}]+/u', ' ', $testo);
        $testo = (string) preg_replace(['/ ?\n ?/', '/\n{3,}/'], ["\n", "\n\n"], $testo);

        return trim($testo);
    }

    /**
     * Il testo della notizia da incollare: titolo, sottotitolo e contenuto senza formattazione, uno per riga; per le richieste di prima anche la breve
     * descrizione, se c'è.
     *
     * @param array<string, mixed> $p
     */
    public static function testoDaCopiare(array $p): string
    {
        $parti = array_filter([
            trim((string) ($p['titolo'] ?? '')),
            trim((string) ($p['sottotitolo'] ?? '')),
            EsportazioneMonitoraggio::testoSemplice((string) ($p['contenuto'] ?? '')),
            EsportazioneMonitoraggio::testoSemplice((string) ($p['descrizione'] ?? '')),
        ], static fn (string $t): bool => $t !== '');

        return implode("\n\n", $parti);
    }

    /**
     * La copertina per i social: un'anteprima piccola (cliccabile) e il file da scaricare. Se manca (il server non ha potuto crearla) lo si dice.
     *
     * @param array<string, mixed> $p
     * @param list<array<string, mixed>> $allegati
     */
    private static function copertinaSocial(array $p, array $allegati, string $base): string
    {
        foreach ($allegati as $a) {
            if (($a['tipo'] ?? '') === 'social') {
                $href = htmlspecialchars($base . 'allegato_pubblicazione.php?p=' . (int) $p['id'] . '&a=' . (int) $a['id'], ENT_QUOTES, 'UTF-8');

                return '<a href="' . $href . '" target="_blank" rel="noopener"><img src="' . $href . '" alt="Anteprima della copertina per i social" width="216" height="270" class="img-thumbnail d-block mb-1" loading="lazy"></a>'
                    . self::elencoLink($p, $allegati, 'social', $base);
            }
        }

        return '<span class="text-secondary">Non preparata: il portale non ha potuto creare l\'immagine, si usa la locandina.</span>';
    }

    /**
     * @param array<string, mixed> $p
     * @param list<array<string, mixed>> $allegati
     */
    private static function elencoLink(array $p, array $allegati, string $tipo, string $base): string
    {
        $h = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $voci = [];
        foreach ($allegati as $a) {
            if (($a['tipo'] ?? '') !== $tipo) {
                continue;
            }
            $href = $base . 'allegato_pubblicazione.php?p=' . (int) $p['id'] . '&a=' . (int) $a['id'];
            $voci[] = '<a href="' . $h($href) . '" target="_blank" rel="noopener"><i class="fa fa-paperclip me-1" aria-hidden="true"></i>' . $h((string) $a['nome_originale']) . '</a>'
                . ' <span class="text-secondary">(' . RiepilogoRichiesta::dimensione((int) ($a['dimensione'] ?? 0)) . ')</span>';
        }

        return $voci ? implode('<br>', $voci) : '<span class="text-secondary">—</span>';
    }
}
