<?php // «Fai subito»: l'HTML delle righe sotto le tessere di «Il mio lavoro». Le righe le legge App\Portale\Area\FaiSubito; il clic va ad azione_rapida.php.
if (!function_exists('fai_subito')) {
    /** @param list<string> $righe ogni riga è il contenuto (già HTML) di un <li> */
    function fai_subito(array $righe): string
    {
        if (!$righe) {
            return '';
        }

        return '<details class="ui-fs"><summary>Fai subito (' . count($righe) . ')</summary><ul><li>' . implode('</li><li>', $righe) . '</li></ul></details>';
    }

    /**
     * Il testo della riga, il pulsante (se c'è qualcosa da premere) e «Apri». Il pulsante dice anche a chi si riferisce, per chi usa un lettore di schermo.
     *
     * @param list<string> $testo righe di HTML già pronto
     * @param string       $token il token CSRF della sessione (lo passa la pagina)
     */
    function fai_subito_riga(array $testo, string $apri, string $chi, string $token, string $azione = '', int $id = 0, string $pulsante = '', string $uso = ''): string
    {
        $h = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $out = '<div class="ui-fs-testo"><strong>' . $h($chi) . '</strong>' . implode('', array_map(static fn (string $t): string => '<span>' . $t . '</span>', $testo)) . '</div><div class="ui-fs-azioni">';
        if ($azione !== '') {
            $out .= '<form method="post" action="azione_rapida.php" data-una-volta><input type="hidden" name="csrf_token" value="' . $h($token) . '">'
                . '<input type="hidden" name="azione" value="' . $h($azione) . '"><input type="hidden" name="id" value="' . $id . '">'
                . '<button type="submit" class="btn btn-sm btn-success fw-bold" aria-label="' . $h($pulsante . ', ' . $chi) . '" data-uso="' . $h($uso) . '">' . $h($pulsante) . '</button></form>';
        }

        return $out . '<a class="btn btn-sm btn-outline-secondary fw-bold" href="' . $h($apri) . '" aria-label="' . $h('Apri, ' . $chi) . '">Apri</a></div>';
    }

    /** @param list<array<string, mixed>> $iscrizioni FaiSubito::iscrizioni() */
    function fai_subito_iscrizioni(array $iscrizioni, int $area, string $token): string
    {
        $h = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');

        return fai_subito(array_map(static function (array $x) use ($h, $area, $token): string {
            $testo = [$h($x['evento']) . ' · ' . $h($x['turno']), 'Posti richiesti: ' . (int) $x['posti'] . ' · liberi: ' . ($x['senza_limite'] ? 'senza limite' : (int) $x['liberi'])];
            if (!$x['senza_limite'] && $x['liberi'] < $x['posti']) {
                $testo[] = '<span class="ui-stato azione"><i class="fa fa-triangle-exclamation" aria-hidden="true"></i>I posti non bastano</span>';
            }
            if ($x['manca_convenzione']) {
                $testo[] = '<em>Si approva dalla pagina completa: manca la convenzione della scuola.</em>';
            }

            return fai_subito_riga($testo, 'admin/iscritti.php?p_id=' . $area . '&f_cerca=' . urlencode($x['codice']), $x['chi'], $token,
                $x['manca_convenzione'] ? '' : 'approva_iscrizione', (int) $x['id'], 'Approva', 'rapida_iscrizione');
        }, $iscrizioni));
    }

    /** @param list<array<string, mixed>> $prenotazioni FaiSubito::risorse() */
    function fai_subito_risorse(array $prenotazioni, string $token): string
    {
        $h = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');

        return fai_subito(array_map(static function (array $x) use ($h, $token): string {
            $testo = [$h($x['risorsa']) . ' · ' . $h($x['quando'])];
            if ($x['motivo'] !== '') {
                $testo[] = 'Motivo: ' . $h($x['motivo']);
            }
            if ($x['serie']) {
                $testo[] = '<em>È una serie: approva solo questa data.</em>';
            }

            return fai_subito_riga($testo, 'prenotazione_risorsa.php?c=' . urlencode($x['codice']), $x['chi'], $token, 'approva_risorsa', (int) $x['id'], 'Approva', 'rapida_risorsa');
        }, $prenotazioni));
    }

    /** @param list<array<string, mixed>> $chat FaiSubito::chat() */
    function fai_subito_chat(array $chat, string $token): string
    {
        $h = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');

        return fai_subito(array_map(static fn (array $x): string => fai_subito_riga(
            [$h($x['inizio']), 'Aspetta ' . $h($x['attesa'])], 'admin/assistenza.php?c=' . (int) $x['id'], $x['chi'], $token, 'prendi_chat', (int) $x['id'], 'Prendo io', 'rapida_chat'
        ), $chat));
    }
}
