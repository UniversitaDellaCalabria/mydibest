<?php
// archivio.php - Gestione Storico Eventi Archiviati e Clonazione
require_once 'admin_header.php';

if (!$can_manage_eventi) nega_accesso_pannello("Accesso negato. Non hai i permessi per gestire l'archivio.");

function admin_redirect($url) { vai_a($url); }

$repo_eventi = \App\Core\App::per($conn)->get(\App\Eventi\EventoRepository::class);

// Tutte le azioni sono POST con token CSRF e valgono solo per eventi dell'area corrente visibili al gestore
$ev_azione = (int)($_POST['evento_id'] ?? 0);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['ripristina_ev']) || isset($_POST['del_ev']) || isset($_POST['duplica_ev']) || isset($_POST['export_csv_archivio']) || isset($_POST['export_xlsx_archivio']) || isset($_POST['export_pdf_archivio']))) {
    csrf_verify($_POST['csrf_token'] ?? '');
    if (!ev_autorizzato($conn, $ev_azione, $filtro_p, $sql_filtro_eventi_rbac)) nega_accesso();
}

// 1. AZIONE: RIPRISTINA EVENTO
if (isset($_POST['ripristina_ev'])) {
    // blocca_auto_archivio = 1: evita che l'auto-archiviazione rimetta subito l'evento in archivio,
    // dato che i suoi turni sono ancora nel passato.
    $repo_eventi->ripristina($ev_azione);
    if (function_exists('registra_log_audit')) registra_log_audit($conn, "Ripristino Evento da Archivio", ["Evento ID" => $ev_azione]);
    flash_set("Evento ripristinato con successo! È tornato tra gli eventi attivi. Ricorda di aggiungere nuovi turni con date future, altrimenti resterà visibile ma senza date prenotabili.");
    admin_redirect("archivio.php?p_id=$filtro_p");
}

// 2. AZIONE: ELIMINA DEFINITIVAMENTE (solo chi gestisce le impostazioni dell'area, come il pulsante)
if (isset($_POST['del_ev'])) {
    if (!$can_manage_settings) nega_accesso();
    $ok_del = elimina_evento($conn, $ev_azione); // turni, prenotazioni, messaggi, campi form, sondaggi con domande e risposte
    if (function_exists('registra_log_audit')) registra_log_audit($conn, "Eliminazione Evento Archiviato", ["Evento ID" => $ev_azione]);
    flash_set($ok_del ? "Evento eliminato definitivamente dal database." : "Eliminazione non riuscita: riprova.", $ok_del ? 'success' : 'danger');
    admin_redirect("archivio.php?p_id=$filtro_p");
}

// 3. AZIONE: DUPLICA EVENTO (senza i vecchi turni: le date si inseriscono nella copia)
if (isset($_POST['duplica_ev'])) {
    try {
        $copia = duplica_evento($conn, $ev_azione, false);
    } catch (Throwable $e) {
        error_log('[archivio duplica_ev] ' . $e->getMessage());
        flash_set("Duplicazione non riuscita: " . $e->getMessage(), 'danger');
        admin_redirect("archivio.php?p_id=$filtro_p");
    }
    if (function_exists('registra_log_audit')) registra_log_audit($conn, "Clonazione Evento da Archivio", ["Da ID" => $ev_azione, "Nuovo ID" => $copia['evento'], "Sondaggi" => $copia['sondaggi']]);
    flash_set("Evento duplicato! La copia è tra gli eventi attivi: aggiungi i turni con le nuove date." . ($copia['sondaggi'] ? " Il sondaggio è stato copiato non attivo." : ""));
    admin_redirect("eventi.php?p_id=$filtro_p&id=" . (int)$copia['evento']);
}

// 4. AZIONE: ESPORTA ISCRITTI
if (isset($_POST['export_csv_archivio']) || isset($_POST['export_xlsx_archivio']) || isset($_POST['export_pdf_archivio'])) {
    $ev_id = $ev_azione; // già verificato (CSRF + permessi) all'inizio della pagina
    $ev_titolo = preg_replace('/[^a-zA-Z0-9_]/', '_', strtolower($_POST['evento_titolo']));

    $custom_cols = $repo_eventi->campiFormEvento($ev_id);
    $righe_export = $repo_eventi->iscrizioniPerRendicontazione($ev_id);
    $headers = ['Stato', 'Presente', 'Nome', 'Cognome', 'Email', 'Data turno', 'Posti'];
    foreach ($custom_cols as $key => $label) $headers[] = $label;
    $dati_ar = [];
    foreach ($righe_export ?: [] as $row) {
        $json = json_decode($row['dati_custom_json'] ?? '', true) ?: [];
        $line = [$row['stato'], ($row['presente'] == 1 ? 'SI' : 'NO'), $row['nome'], $row['cognome'], $row['email'], $row['data_turno'], $row['num_posti']];
        // Gli allegati escono come indirizzi della pagina che chiede l'accesso
        foreach ($custom_cols as $key => $label) $line[] = \App\Iscrizioni\Allegati::inTesto((string)($json[$key] ?? ''), \App\Core\App::get(\App\Core\Sito::class)->urlBase() . '/');
        $dati_ar[] = $line;
    }
    ob_end_clean();
    (new \App\Infrastructure\Documenti\TabellaEsportabile('Rendicontazione: ' . (string)($_POST['evento_titolo'] ?? ''), $headers, $dati_ar, 'Stampato il ' . date('d/m/Y')))
        ->scarica(isset($_POST['export_pdf_archivio']) ? 'pdf' : (isset($_POST['export_xlsx_archivio']) ? 'xlsx' : 'csv'), 'rendicontazione_' . $ev_titolo);
    exit;
}

// RECUPERO EVENTI ARCHIVIATI
$eventi_archiviati = $repo_eventi->archiviatiAdmin($filtro_p, $sql_filtro_eventi_rbac);
?>

<h1 class="h4 fw-bold text-dark mb-4"><i class="fa fa-archive text-secondary me-2"></i> Archivio Storico Eventi</h1>

<div class="card shadow-sm border-0 bg-white">
    <div class="card-header bg-secondary text-white py-3 d-flex justify-content-between align-items-center">
        <h6 class="fw-bold m-0"><i class="fa fa-history me-2"></i> Eventi Conclusi in: <?php echo htmlspecialchars($page_cfg['titolo'] ?? ''); ?></h6>
        <span class="badge bg-light text-dark shadow-sm"><i class="fa fa-info-circle me-1"></i> Usa la barra "Cerca" a destra per filtrare i testi</span>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle m-0" id="tabellaArchivio">
                <thead class="table-light">
                    <tr>
                        <th>Titolo Evento</th>
                        <th>Sezione / Luogo</th>
                        <th class="text-center">Turni</th>
                        <th class="text-center">Totale Iscritti Storici</th>
                        <th class="text-end">Azioni</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach($eventi_archiviati as $ev): ?>
                        <tr>
                            <td class="fw-bold text-dark">
                                <span class="text-secondary">🎯 <?php echo htmlspecialchars($ev['titolo']); ?></span>
                            </td>
                            <td>
                                <small class="text-muted d-block">📁 <?php echo $ev['nome_sottocategoria'] ?: 'Nessuna Sezione'; ?></small>
                                <small class="text-muted d-block">📍 <?php echo htmlspecialchars($ev['luogo'] ?: 'N/D'); ?></small>
                            </td>
                            <td class="text-center"><span class="badge bg-light text-dark border"><?php echo $ev['tot_turni']; ?> Turni</span></td>
                            <td class="text-center">
                                <?php if ($ev['primo_turno_id']): ?>
                                    <a href="iscritti.php?p_id=<?php echo $filtro_p; ?>&f_turno=<?php echo $ev['primo_turno_id']; ?>&archivio=1" class="badge bg-primary text-decoration-none shadow-sm" title="Vedi lista iscritti archiviata">
                                        <i class="fa fa-users me-1"></i> <?php echo $ev['tot_iscritti']; ?> Iscritti
                                    </a>
                                <?php else: ?>
                                    <span class="badge bg-secondary"><?php echo $ev['tot_iscritti']; ?> Iscritti</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-end">
                                <div class="d-flex justify-content-end gap-2">
                                    <form data-risponde-file method="POST" class="m-0">
                                        <input type="hidden" name="evento_id" value="<?php echo $ev['id']; ?>">
                                        <?php csrf_field(); ?>
                                        <input type="hidden" name="evento_titolo" value="<?php echo htmlspecialchars($ev['titolo']); ?>">
                                        <div class="dropdown d-inline-block"><button type="button" class="btn btn-success btn-sm fw-bold shadow-sm dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false" title="Scarica la rendicontazione"><i class="fa fa-download"></i> Report</button>
                                            <ul class="dropdown-menu">
                                                <li><button type="submit" name="export_xlsx_archivio" class="dropdown-item"><i class="fa fa-file-excel me-2"></i>Excel</button></li>
                                                <li><button type="submit" name="export_pdf_archivio" class="dropdown-item"><i class="fa fa-file-pdf me-2"></i>PDF</button></li>
                                                <li><button type="submit" name="export_csv_archivio" class="dropdown-item"><i class="fa fa-file-csv me-2"></i>CSV</button></li>
                                            </ul></div>
                                    </form>
                                    
                                    <a href="sondaggi.php?p_id=<?php echo $filtro_p; ?>&f_sond_ev=<?php echo $ev['id']; ?>&archivio=1" class="btn btn-info btn-sm fw-bold text-white shadow-sm" title="Vedi Risultati Sondaggio Archiviato"><i class="fa fa-poll"></i> Sondaggi</a>
                                    
                                    <form method="POST" class="m-0">
                                        <?php csrf_field(); ?>
                                        <input type="hidden" name="evento_id" value="<?php echo (int)$ev['id']; ?>">
                                        <button type="submit" name="duplica_ev" value="1" class="btn btn-warning btn-sm fw-bold text-dark shadow-sm" data-confirm="Vuoi creare una copia di questo evento (senza iscritti e senza le vecchie date) per riproporlo?"><i class="fa fa-copy" aria-hidden="true"></i> Duplica</button>
                                    </form>

                                    <form method="POST" class="m-0">
                                        <?php csrf_field(); ?>
                                        <input type="hidden" name="evento_id" value="<?php echo (int)$ev['id']; ?>">
                                        <button type="submit" name="ripristina_ev" value="1" class="btn btn-outline-primary btn-sm fw-bold" data-confirm="Ripristinare questo evento rendendolo di nuovo visibile al pubblico assieme a tutti i suoi vecchi iscritti?"><i class="fa fa-undo" aria-hidden="true"></i> Ripristina</button>
                                    </form>

                                    <?php if ($can_manage_settings): ?>
                                        <form method="POST" class="m-0">
                                            <?php csrf_field(); ?>
                                            <input type="hidden" name="evento_id" value="<?php echo (int)$ev['id']; ?>">
                                            <button type="submit" name="del_ev" value="1" class="btn btn-outline-danger btn-sm" data-confirm="Sei assolutamente sicuro di voler eliminare questo evento e tutto il suo storico iscritti?" data-conferma-scrivi="<?php echo htmlspecialchars((string)$ev['titolo'], ENT_QUOTES); ?>" title="Elimina definitivamente" aria-label="Elimina definitivamente"><i class="fa fa-trash" aria-hidden="true"></i></button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<script nonce="<?php echo csp_nonce(); ?>">
document.addEventListener('DOMContentLoaded', function() {
    if(typeof jQuery !== 'undefined' && $.fn.DataTable) {
        $('#tabellaArchivio').DataTable({
            pageLength: 25,
            language: { url: '<?php echo url_vendor('datatables/1.13.6/i18n/it-IT.json'); ?>' },
            order: [[0, "asc"]],
            columnDefs: [ { orderable: false, targets: 4 } ]
        });
    }
});
</script>

<?php require_once 'admin_footer.php'; ?>
