<?php
// inc/firma_qui_vista.php - La schermata «Firma qui» di firme.php: la grafica del sito intorno al riquadro di Cineca (il contenuto del riquadro
// è di Cineca e non si cambia). Comportamento in assets/js/firma-qui.js, stile in assets/css/portale-ui.css (#firma-qui-riquadro).
// Il token sta solo nel blocco JSON «firma-qui-dati»: mai in indirizzi, campi di modulo, sessione o messaggi.

if (!function_exists('firma_qui_modulo')) {
    /**
     * Un pulsante che invia un'azione della firma alla scrivania.
     *
     * @param list<array{0: string, 1: string|int}> $campi campi nascosti [nome, valore]
     * @param string $attributi attributi del pulsante, già pronti per l'HTML
     */
    function firma_qui_modulo(string $azione, array $campi, string $testo, string $classi, string $attributi = ''): string {
        $h = static fn (string|int $s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        $o = '<form method="post" action="' . $h($azione) . '">' . (new \App\Auth\Csrf(new \App\Auth\SessioneNativa()))->campo();
        foreach ($campi as [$nome, $valore]) {
            $o .= '<input type="hidden" name="' . $h($nome) . '" value="' . $h($valore) . '">';
        }

        return $o . '<button type="submit" class="btn ' . $h($classi) . '"' . ($attributi !== '' ? ' ' . $attributi : '') . '>' . $h($testo) . '</button></form>';
    }
}

if (!function_exists('firma_qui_vista')) {
    /**
     * @param array{processo: int, token: string, base: string, origine: string, titoli: list<string>, chiavi: list<string>} $s
     * @param string $torna la scrivania delle firme, dove vanno le azioni
     * @param string $nota avviso sopra il riquadro ('' = nessuno)
     * @param string $pagina la pagina del link email da cui si è partiti, già passata da tornaValido() ('' = dalla scrivania)
     */
    function firma_qui_vista(array $s, string $torna, string $nota = '', string $pagina = ''): string {
        $h = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        // ogni modulo ripete «torna», così firme.php sa dove rimandare alla fine
        $ritorno = $pagina !== '' ? [['torna', $pagina]] : [];
        $richiesta = [['processo', $s['processo']], ...$ritorno];
        // «Firma sul sito di U-Sign»: gli stessi documenti, lasciando questa richiesta (AzioniFirmaRemota, campo «lascia»)
        $sulSito = [['azione', 'usign_avvia'], ['lascia', $s['processo']], ...$ritorno];
        foreach ($s['chiavi'] as $chiave) {
            $sulSito[] = ['scelti[]', $chiave];
        }
        $titoli = '';
        foreach ($s['titoli'] as $t) {
            $titoli .= '<li>' . $h($t) . '</li>';
        }
        $dati = json_encode(['token' => $s['token'], 'base' => $s['base']], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $js = (int) \App\Core\File::modificato(dirname(__DIR__) . '/assets/js/firma-qui.js');

        return '<div class="container my-4 ui-maxw-1200 firma-qui">'
            . '<div class="d-flex flex-wrap align-items-start justify-content-between gap-2">'
            . ($pagina !== '' ? ui_intestazione('Firma qui', $pagina, 'Torna al documento') : ui_intestazione('Firma qui', $torna, 'Da firmare'))
            . '<div class="d-print-none">' . ui_tema_pulsante() . '</div></div>'
            . ui_passi([['titolo' => 'Documenti'], ['titolo' => 'Firma'], ['titolo' => 'Fatto']], 1, 'normale', 'Passi della firma')
            . ($nota !== '' ? '<div class="alert alert-info" role="status">' . $h($nota) . '</div>' : '')
            . '<div class="card border-0 shadow-sm mb-3"><div class="card-body">'
            . '<h2 class="h6 fw-bold mb-2">' . (count($s['titoli']) === 1 ? 'Stai firmando questo documento' : 'Stai firmando ' . count($s['titoli']) . ' documenti') . '</h2>'
            . '<ul class="mb-0">' . $titoli . '</ul></div></div>'
            . '<div class="card border-0 shadow-sm mb-3"><div class="card-body">'
            . '<div id="firma-qui-attiva">'
            . '<p class="firma-qui-istruzioni">Scrivi il PIN della firma e il codice che ti mostra l\'app Aruba, poi premi il pulsante nel riquadro.</p>'
            . '<div id="firma-qui-riquadro"></div></div>'
            . '<div id="firma-qui-esito" class="alert alert-success mb-0" role="status" hidden><strong>Firma eseguita, sto registrando…</strong></div>'
            . '<div id="firma-qui-errore" class="alert alert-warning mb-0" role="alert" hidden>'
            . '<p class="fw-bold mb-1">La firma non è andata a buon fine.</p>'
            . '<p>Controlla il PIN e il codice dell\'app, poi premi «Riprova».</p>'
            . firma_qui_modulo($torna, [['azione', 'usign_qui_riprendi'], ...$richiesta], 'Riprova', 'btn-danger fw-bold')
            . '</div>'
            . '<div id="firma-qui-assente" class="alert alert-warning mb-0" role="alert" hidden>'
            . '<p class="fw-bold">La firma qui non è disponibile in questo momento.</p>'
            . firma_qui_modulo($torna, $sulSito, 'Firma sul sito di U-Sign', 'btn-danger fw-bold')
            . '</div>'
            . '<noscript><div class="alert alert-warning mb-0">Per firmare qui serve JavaScript: annulla e usa «Firma» sul documento.</div></noscript>'
            . '</div></div>'
            . firma_qui_modulo($torna, [['azione', 'usign_annulla'], ...$richiesta], 'Annulla', 'btn-outline-secondary',
                'data-conferma="Annullare la firma? I documenti restano da firmare." data-conferma-pulsante="Sì, annulla"')
            // invio automatico a firma eseguita: parte da firma-qui.js e manda solo il numero della richiesta
            . '<form method="post" action="' . $h($torna) . '" id="firma-qui-fatto" hidden>' . (new \App\Auth\Csrf(new \App\Auth\SessioneNativa()))->campo()
            . '<input type="hidden" name="azione" value="usign_qui_fatto"><input type="hidden" name="processo" value="' . (int) $s['processo'] . '">'
            . ($pagina !== '' ? '<input type="hidden" name="torna" value="' . $h($pagina) . '">' : '') . '</form>'
            . '</div>'
            . '<script type="application/json" id="firma-qui-dati">' . $dati . '</script>'
            // l'ordine conta: firma-qui.js prepara quello che l'SDK cerca mentre si carica
            . '<script src="assets/js/firma-qui.js?v=' . $js . '"></script>'
            . '<script src="' . $h($s['base']) . '/sdk/api-client-lib.js"></script>';
    }
}
