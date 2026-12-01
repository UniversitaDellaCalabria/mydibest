<?php
// Tessera «convenzioni_docente» del cruscotto dell'area personale: la include area_personale.php, quindi usa le variabili della pagina ($conn, $u_email_sql).
// Le convenzioni di Formazione Scuola Lavoro di cui la persona è docente di riferimento, con la convenzione registrata e l'Allegato A da scaricare
// (documento_scuola.php, che controlla di nuovo l'email). Conta solo l'email VERIFICATA; compare solo a chi ne ha almeno una con il file.
$conv_dc = [];
try {
    $conv_dc = array_values(array_filter(
        \App\Core\App::per($conn)->get(\App\Fsl\ConvenzioneRepository::class)->delDocente((string) ($u_email_sql ?? '')),
        static fn (array $c): bool => !empty($c['file_convenzione']) || !empty($c['file_allegato'])
    ));
} catch (\Throwable $e_dc) { error_log('[Area personale] convenzioni del docente non disponibili: ' . $e_dc->getMessage()); }
if ($conv_dc) {
    $h_dc = static fn ($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    $data_dc = static fn ($x): string => (string) $x !== '' ? date('d/m/Y', (int) strtotime((string) $x)) : '';
    echo '<div class="col-12" id="convenzioni-docente"><div class="ui-fsl" style="--tc:#0f766e;">';
    echo '<div class="d-flex flex-wrap align-items-center gap-2 mb-1"><span class="ui-tessera-icona" aria-hidden="true"><i class="fa fa-file-contract"></i></span>';
    echo '<div class="flex-grow-1"><div class="ui-tessera-titolo">Le convenzioni di cui sei docente di riferimento</div>';
    echo '<div class="ui-tessera-testo">Formazione Scuola Lavoro: la convenzione registrata e l\'Allegato A</div></div></div>';
    foreach ($conv_dc as $c_dc) {
        $url_dc = 'documento_scuola.php?k=' . rawurlencode((string) $c_dc['scuola_codice']) . '&c=' . (int) $c_dc['id'];
        $validita_dc = trim(($c_dc['data_stipula'] ? 'dal ' . $data_dc($c_dc['data_stipula']) : '') . ($c_dc['scadenza'] ? ' al ' . $data_dc($c_dc['scadenza']) : ''));
        echo '<div class="ui-fsl-pr"><div class="fw-semibold">' . $h_dc($c_dc['scuola'] ?: $c_dc['scuola_codice']) . ' <span class="text-secondary fw-normal small">'
            . $h_dc(implode(' · ', array_filter([(string) $c_dc['protocollo'] !== '' ? 'protocollo ' . $c_dc['protocollo'] : '', $validita_dc !== '' ? 'valida ' . $validita_dc : '']))) . '</span></div>';
        echo '<div class="d-flex flex-wrap gap-2 mt-1">';
        if (!empty($c_dc['file_convenzione'])) {
            echo '<a class="btn btn-sm btn-outline-secondary fw-bold" href="' . $h_dc($url_dc . '&f=conv') . '"><i class="fa fa-file-pdf me-1" aria-hidden="true"></i>Convenzione</a>';
        }
        if (!empty($c_dc['file_allegato'])) {
            echo '<a class="btn btn-sm btn-outline-secondary fw-bold" href="' . $h_dc($url_dc . '&f=all') . '"><i class="fa fa-file-pdf me-1" aria-hidden="true"></i>Allegato A</a>';
        }
        echo '</div></div>';
    }
    echo '</div></div>';
}
