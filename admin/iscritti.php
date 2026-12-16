<?php
// iscritti.php - Gestione Iscritti, Check-in, Email e Statistiche

$is_archivio = (isset($_GET['archivio']) && $_GET['archivio'] == 1) || (isset($_POST['archivio']) && $_POST['archivio'] == 1) ? 1 : 0;

// I permessi di chi chiama gli endpoint AJAX qui sotto, sull'area chiesta: gli stessi della testata del pannello, letti dal database.
// ContestoPannello::area() ripiega sulla prima area della persona se ?p_id= non è sua: per questo l'area si confronta con quella chiesta.
// null = non gestisce gli iscritti di quell'area.
function permessi_iscritti_ajax(int $p_id): ?\App\Auth\Permessi
{
    $richiesta = \App\Http\Richiesta::daGlobali();
    $contesto = \App\Core\App::get(\App\Portale\Pannello\ContestoPannello::class);
    if ($p_id <= 0 || $contesto->area($richiesta) !== $p_id) return null;
    $permessi = $contesto->permessi($richiesta);
    return $permessi?->gestisceIscritti() ? $permessi : null;
}

function rispondi_json(array $dati, int $codice = 200): never
{
    http_response_code($codice);
    header('Content-Type: application/json');
    echo json_encode($dati);
    exit;
}

// ==============================================================================
// 1. MOTORE AJAX EMAIL MASSIVE (Deve stare in CIMA per non caricare la grafica HTML)
// ==============================================================================
if (isset($_POST['ajax_action'])) {
    require_once '../config.php';
    require_once '../functions.php';

    $action = $_POST['ajax_action'];
    $nega = fn(string $msg, int $codice = 403) => rispondi_json(['status' => 'error', 'msg' => $msg], $codice);

    sync_sso_user($conn); // prima del token: è la sessione in cui il token è stato creato
    if (!(new \App\Auth\Csrf(new \App\Auth\SessioneNativa()))->valido($_POST['csrf_token'] ?? '')) $nega('Token CSRF non valido.');

    // L'area chiesta è quella dell'indirizzo (?p_id=), da cui si calcolano i permessi
    $p_id_ajax = (int)($_GET['p_id'] ?? 0);
    $permessi_ajax = permessi_iscritti_ajax($p_id_ajax);
    if ($permessi_ajax === null) $nega('Accesso negato.');

    // Chi non gestisce tutta l'area scrive solo agli iscritti delle sue attività
    $solo_attivita = ($permessi_ajax->eAmministratore() || $permessi_ajax->gestoreArea()) ? null : array_map('intval', $permessi_ajax->attivitaPermesse());
    $turno_id_ajax = (int)($_POST['turno_id'] ?? 0);
    if ($turno_id_ajax < 0 || ($turno_id_ajax > 0 && $solo_attivita !== null
        && !in_array(\App\Core\App::get(\App\Eventi\TurnoRepository::class)->eventoDelTurno($turno_id_ajax), $solo_attivita, true))) $nega('Accesso negato.');

    $uid_ajax = (int)($_SESSION['utente_id'] ?? 0);
    $email_massiva = \App\Core\App::get(\App\Iscritti\ServizioEmailMassiva::class);

    if ($action === 'conta') {
        rispondi_json(['status' => 'ok', 'total' => $email_massiva->prepara($p_id_ajax, $turno_id_ajax, '', '', $solo_attivita)['totale']]);
    }

    if ($action === 'start') {
        // 5 invii al giorno per persona: la chiave non contiene l'indirizzo IP, così cambiare rete non ne regala altri
        if (!\App\Core\App::get(\App\Auth\LimiteRichieste::class)->consenti('', 'email_massiva_' . $uid_ajax, 5, 86400)) {
            $nega('Hai già fatto 5 invii di email nelle ultime 24 ore: potrai farne altri domani.', 429);
        }
        $oggetto = trim($_POST['oggetto'] ?? '');
        $messaggio = trim($_POST['messaggio'] ?? '');
        $coda = $email_massiva->prepara($p_id_ajax, $turno_id_ajax, $oggetto, $messaggio, $solo_attivita);
        registra_log_audit($conn, "Email di massa agli iscritti", ["Area" => $p_id_ajax, "Turno" => $turno_id_ajax ?: 'tutti', "Oggetto" => $oggetto, "Destinatari" => $coda['totale']]);
        $_SESSION['mass_mail_queue'] = $coda + ['pagina_id' => $p_id_ajax, 'utente_id' => $uid_ajax];

        rispondi_json(['status' => 'ok', 'total' => $coda['totale']]);
    }

    if ($action === 'process') {
        $coda = $_SESSION['mass_mail_queue'] ?? null;
        if (($coda['pagina_id'] ?? 0) !== $p_id_ajax || ($coda['utente_id'] ?? 0) !== $uid_ajax) $nega('Sessione scaduta o inesistente.', 409);

        // Un gruppo di 10 email per richiesta
        $coda = $email_massiva->invia($coda);
        $_SESSION['mass_mail_queue'] = $coda;

        $completato = ($coda['inviate'] >= $coda['totale']);
        if ($completato) { unset($_SESSION['mass_mail_queue']); }
        rispondi_json(['status' => 'ok', 'sent' => $coda['inviate'], 'total' => $coda['totale'], 'done' => $completato]);
    }

    $nega('Azione sconosciuta.', 400);
}

// ==============================================================================
// AJAX: ricerca utenti registrati per prenotazione manuale
// ==============================================================================
if (isset($_GET['ajax_cerca_utenti'])) {
    require_once '../config.php';
    require_once '../functions.php';
    sync_sso_user($conn);
    if (permessi_iscritti_ajax((int)($_GET['p_id'] ?? 0)) === null) rispondi_json(['status' => 'error', 'msg' => 'Accesso negato.'], 403);
    rispondi_json(\App\Core\App::get(\App\Iscritti\IscrittiRepository::class)->cercaUtenti((string)($_GET['q'] ?? '')));
}

// 2. CARICAMENTO NORMALE DELLA PAGINA ADMIN
require_once 'admin_header.php';

if (!$can_manage_iscritti) nega_accesso_pannello();

function admin_redirect($url) { vai_a($url); }

$iscritti_repo = \App\Core\App::get(\App\Iscritti\IscrittiRepository::class);
$documenti_fsl = \App\Core\App::get(\App\Fsl\ServizioDocumentiClasse::class);
$iscritti_srv  = \App\Core\App::get(\App\Iscritti\ServizioIscritti::class);
$operatore = new \App\Iscritti\Operatore((int)($_SESSION['utente_id'] ?? 0), (string)($_SESSION['utente_email'] ?? ''), (string)($_SERVER['REMOTE_ADDR'] ?? 'Sconosciuto'));

$filtro_turno = isset($_GET['f_turno']) ? (int)$_GET['f_turno'] : 0;
$_stati_consentiti = \App\Iscritti\FiltriIscritti::STATI;
$filtro_stato = (isset($_GET['f_stato']) && in_array($_GET['f_stato'], $_stati_consentiti, true)) ? $_GET['f_stato'] : '';
$filtro_cerca = trim($_GET['f_cerca'] ?? '');
$filtro_data_da   = (isset($_GET['f_data_da'])   && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['f_data_da']))   ? $_GET['f_data_da']   : '';
$filtro_data_fine = (isset($_GET['f_data_fine']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['f_data_fine'])) ? $_GET['f_data_fine'] : '';
// Un link con il codice di una prenotazione (dal pannello FSL, dai promemoria…) apre da solo l'archivio se l'attività è archiviata
if (!$is_archivio && preg_match('/^[A-Z]{2}-[A-Z0-9]{6,}$/i', $filtro_cerca)) {
    $st_ar = $conn->prepare("SELECT 1 FROM prenotazioni pr JOIN turni t ON pr.turno_id = t.id JOIN eventi e ON t.evento_id = e.id WHERE pr.codice_prenotazione = ? AND e.pagina_id = ? AND e.archiviato = 1 LIMIT 1");
    $st_ar->bind_param('si', $filtro_cerca, $filtro_p);
    $st_ar->execute();
    if ($st_ar->get_result()->fetch_row()) $is_archivio = 1;
    $st_ar->close();
}
$url_suffix = $is_archivio ? "&archivio=1" : "";
$url_suffix .= !empty($filtro_data_da)   ? "&f_data_da="   . urlencode($filtro_data_da)   : "";
$url_suffix .= !empty($filtro_data_fine) ? "&f_data_fine=" . urlencode($filtro_data_fine) : "";
// Filtri dell'elenco (usati anche dalle azioni sugli iscritti filtrati)
$filtri_iscritti = new \App\Iscritti\FiltriIscritti($filtro_p, $is_archivio, $filtro_turno, $filtro_stato, $filtro_cerca, $filtro_data_da, $filtro_data_fine, $sql_filtro_eventi_rbac);

// ==============================================================================
// BLOCCO AZIONI BACKEND (Eseguite solo se NON archiviato)
// ==============================================================================
function nega_accesso_isc(): void { http_response_code(403); die("Accesso negato."); }

// AJAX: campi del Form Builder dell'evento del turno scelto nella prenotazione manuale
if (isset($_GET['ajax_campi_turno'])) {
    $t_aj = (int)$_GET['ajax_campi_turno'];
    while (ob_get_level() > 0) ob_end_clean();
    header('Content-Type: text/html; charset=utf-8');
    if (!turno_autorizzato($conn, $t_aj, $filtro_p, $sql_filtro_eventi_rbac)) { http_response_code(403); exit; }
    echo html_campi_form_admin($conn, \App\Core\App::get(\App\Eventi\TurnoRepository::class)->eventoDelTurno($t_aj), [], 'man', $t_aj);
    exit;
}

if (!$is_archivio) {
    // ==========================================================================
    // AZIONI DI MASSA sulle prenotazioni selezionate
    // ==========================================================================
    if (isset($_POST['bulk_azione'])) {
        csrf_verify($_POST['csrf_token'] ?? '');
        $azione = (string)$_POST['bulk_azione'];
        $ids = isset($_POST['bulk_ids']) && is_array($_POST['bulk_ids']) ? array_values(array_unique(array_map('intval', $_POST['bulk_ids']))) : [];
        if (!isset(\App\Iscritti\ServizioIscritti::AZIONI_DI_MASSA[$azione]) || !$ids) {
            flash_set("Seleziona almeno un iscritto e un'azione.", 'warning');
            admin_redirect("iscritti.php?p_id=$filtro_p&f_turno=$filtro_turno&f_stato=$filtro_stato$url_suffix");
        }

        $esito_massa = $iscritti_srv->azioneDiMassa($azione, $ids, $filtro_p, $sql_filtro_eventi_rbac, $operatore);
        flash_set($esito_massa->messaggio(), $esito_massa->tipo());
        admin_redirect("iscritti.php?p_id=$filtro_p&f_turno=$filtro_turno&f_stato=$filtro_stato$url_suffix");
    }

    if (isset($_POST['toggle_presenza'])) {
        csrf_verify($_POST['csrf_token'] ?? '');
        $pr_id = (int)$_POST['toggle_presenza']; $val = (int)$_POST['val'];
        if (!pren_autorizzata($conn, $pr_id, $filtro_p, $sql_filtro_eventi_rbac)) nega_accesso_isc();
        $iscritti_srv->segnaPresenza($pr_id, $val, $operatore);
        admin_redirect("iscritti.php?p_id=$filtro_p&f_turno=$filtro_turno&f_stato=$filtro_stato$url_suffix");
    }

    if (isset($_POST['solo_orientamento_pren'])) {
        csrf_verify($_POST['csrf_token'] ?? '');
        $pr_id = (int)$_POST['solo_orientamento_pren'];
        if (!pren_autorizzata($conn, $pr_id, $filtro_p, $sql_filtro_eventi_rbac)) nega_accesso_isc();
        $solo_or = (int)($_POST['val'] ?? 0) === 1;
        $iscritti_srv->soloOrientamento($pr_id, $solo_or, $operatore);
        flash_set($solo_or ? "✅ Segnata come attività di solo orientamento: non servono convenzione, elenco degli studenti né autorizzazione." : "✅ Di nuovo Formazione Scuola Lavoro: tornano la convenzione e i documenti.");
        admin_redirect("iscritti.php?p_id=$filtro_p&f_turno=$filtro_turno&f_stato=$filtro_stato$url_suffix");
    }

    // Promemoria al docente: «inserisci l'elenco degli studenti», con il link diretto alla pagina
    if (isset($_POST['ricorda_elenco_pren'])) {
        csrf_verify($_POST['csrf_token'] ?? '');
        $pr_id = (int)$_POST['ricorda_elenco_pren'];
        if (!pren_autorizzata($conn, $pr_id, $filtro_p, $sql_filtro_eventi_rbac)) nega_accesso_isc();
        $err_el = $documenti_fsl->ricordaElenco($pr_id);
        if ($err_el === null) registra_log_audit($conn, "Promemoria dell'elenco studenti al docente", ["Prenotazione" => $pr_id]);
        flash_set($err_el ?? "✅ Promemoria mandato: il docente riceve l'email con il link diretto per inserire l'elenco degli studenti.", $err_el ? 'danger' : 'success');
        admin_redirect("iscritti.php?p_id=$filtro_p&f_turno=$filtro_turno&f_stato=$filtro_stato$url_suffix");
    }

    if (isset($_POST['conv_ricevuta_pren']) || isset($_POST['chiedi_conv_pren'])) {
        csrf_verify($_POST['csrf_token'] ?? '');
        $pr_id = (int)($_POST['conv_ricevuta_pren'] ?? $_POST['chiedi_conv_pren']);
        if (!pren_autorizzata($conn, $pr_id, $filtro_p, $sql_filtro_eventi_rbac)) nega_accesso_isc();
        if (isset($_POST['conv_ricevuta_pren'])) {
            $iscritti_srv->convenzioneRicevuta($pr_id, $operatore);
            flash_set("✅ Convenzione segnata come ricevuta (e registrata per la scuola, se è dell'anagrafe).");
        } else {
            $ok_cv = $iscritti_srv->richiediConvenzione($pr_id);
            $motivo_cv = trim((string)($GLOBALS['ultimo_errore_email'] ?? ''));
            flash_set($ok_cv ? "📧 Richiesta della convenzione inviata." : "Email non inviata: " . ($motivo_cv !== '' ? $motivo_cv . ' (dettagli in Sistema → registro invii).' : "controlla l'indirizzo della prenotazione."), $ok_cv ? 'success' : 'danger');
        }
        admin_redirect("iscritti.php?p_id=$filtro_p&f_turno=$filtro_turno&f_stato=$filtro_stato$url_suffix");
    }

    // Tutti gli iscritti filtrati senza convenzione (progetti/eventi che la chiedono, o già segnati "da stipulare"),
    // escluse le scuole con una convenzione valida nel registro
    if (isset($_POST['chiedi_conv_tutti'])) {
        csrf_verify($_POST['csrf_token'] ?? '');
        $es_cv = $iscritti_srv->richiediConvenzioneATutti($filtri_iscritti, $operatore);
        $inviate = $es_cv['inviate']; $gia = $es_cv['gia']; $fallite = $es_cv['fallite'];
        flash_set("📧 Richiesta della convenzione inviata a $inviate iscrizioni." . ($gia ? " $gia avevano già la convenzione nel registro e sono state segnate come ricevute." : '')
                  . ($fallite ? " $fallite email non inviate (indirizzo mancante o non valido" . (trim((string)($GLOBALS['ultimo_errore_email'] ?? '')) !== '' ? ', oppure server di posta: ' . trim((string)$GLOBALS['ultimo_errore_email']) : '') . ')' . '.' : ''), $fallite ? 'warning' : 'success');
        admin_redirect("iscritti.php?p_id=$filtro_p&f_turno=$filtro_turno&f_stato=$filtro_stato$url_suffix");
    }

    $msg_non_da_approvare = "Questa iscrizione non è più da approvare: forse un collega l'ha già gestita. L'elenco è aggiornato.";

    if (isset($_POST['approva_pren'])) {
        csrf_verify($_POST['csrf_token'] ?? '');
        $pr_id = (int)$_POST['approva_pren'];
        if (!pren_autorizzata($conn, $pr_id, $filtro_p, $sql_filtro_eventi_rbac)) nega_accesso_isc();
        // Indirizzo del portale per il link alla ricevuta (URL_SITO del .env, vedi App\Core\Sito)
        // In attesa della convenzione: la si segna ricevuta (e registrata per la scuola). Se il turno non chiede
        // anche l'approvazione la prenotazione è già confermata, con l'email alla scuola.
        $esito_ap = $iscritti_srv->approva($pr_id, url_base_sito(), $operatore)['esito'];
        if ($esito_ap === 'non_da_approvare') {
            flash_set($msg_non_da_approvare, 'warning');
        } else {
            flash_set($esito_ap === 'confermata_con_convenzione' ? "✅ Convenzione ricevuta: prenotazione confermata e scuola avvisata per email." : "✅ Prenotazione approvata!");
        }
        admin_redirect("iscritti.php?p_id=$filtro_p&f_turno=$filtro_turno&f_stato=$filtro_stato$url_suffix");
    }

    if (isset($_POST['rifiuta_pren'])) {
        csrf_verify($_POST['csrf_token'] ?? '');
        $pr_id = (int)$_POST['rifiuta_pren'];
        if (!pren_autorizzata($conn, $pr_id, $filtro_p, $sql_filtro_eventi_rbac)) nega_accesso_isc();
        if ($iscritti_srv->rifiuta($pr_id)) {
            flash_set("❌ Prenotazione rifiutata.", 'danger');
        } else {
            flash_set($msg_non_da_approvare, 'warning');
        }
        admin_redirect("iscritti.php?p_id=$filtro_p&f_turno=$filtro_turno&f_stato=$filtro_stato$url_suffix");
    }

    if (isset($_POST['annulla_pren'])) {
        csrf_verify($_POST['csrf_token'] ?? '');
        $pr_id = (int)$_POST['annulla_pren'];
        if (!pren_autorizzata($conn, $pr_id, $filtro_p, $sql_filtro_eventi_rbac)) nega_accesso_isc();
        $es_an = $iscritti_srv->annulla($pr_id);
        if ($es_an['esito'] === 'annullata') {
            flash_set("🚫 Prenotazione annullata!");
            admin_redirect("iscritti.php?p_id=$filtro_p&f_turno=$filtro_turno&f_stato=annullata$url_suffix");
        } elseif ($es_an['esito'] === 'non_attiva') {
            flash_set("Questa iscrizione non è più attiva: forse un collega l'ha già gestita. L'elenco è aggiornato.", 'warning');
            admin_redirect("iscritti.php?p_id=$filtro_p&f_turno=$filtro_turno&f_stato=$filtro_stato$url_suffix");
        } elseif ($es_an['esito'] === 'errore') {
            flash_set("⚠️ Errore DB nell'annullamento (codice: " . $es_an['errno'] . " — " . $es_an['errore'] . "). Segnalare all'amministratore.", 'danger');
            admin_redirect("iscritti.php?p_id=$filtro_p&f_turno=$filtro_turno&f_stato=$filtro_stato$url_suffix");
        } else {
            flash_set("⚠️ Prenotazione non trovata (id=$pr_id).", 'danger');
            admin_redirect("iscritti.php?p_id=$filtro_p&f_turno=$filtro_turno&f_stato=$filtro_stato$url_suffix");
        }
    }

    if (isset($_POST['del_pren'])) {
        csrf_verify($_POST['csrf_token'] ?? '');
        $pr_del_id = (int)$_POST['del_pren'];
        if (!pren_autorizzata($conn, $pr_del_id, $filtro_p, $sql_filtro_eventi_rbac)) nega_accesso_isc();
        $iscritti_srv->elimina($pr_del_id);
        flash_set("Prenotazione eliminata!");
        admin_redirect("iscritti.php?p_id=$filtro_p&f_turno=$filtro_turno&f_stato=$filtro_stato$url_suffix");
    }

    if (isset($_POST['invia_messaggio_singolo'])) {
        csrf_verify($_POST['csrf_token'] ?? '');
        $pr_id = (int)$_POST['prenotazione_id'];
        if (!pren_autorizzata($conn, $pr_id, $filtro_p, $sql_filtro_eventi_rbac)) nega_accesso_isc();
        // destinatario e titolo dal DB: il campo del form non è affidabile
        if (\App\Core\App::get(\App\Iscritti\ServizioMessaggi::class)->inviaDaIscritti($pr_id, (string)$_POST['corpo_messaggio'], $operatore)) {
            flash_set("✅ Messaggio inviato.");
        }
        admin_redirect("iscritti.php?p_id=$filtro_p&f_turno=$filtro_turno&f_stato=$filtro_stato$url_suffix");
    }

    if (isset($_POST['add_prenotazione_manuale'])) {
        csrf_verify($_POST['csrf_token'] ?? '');
        $turno_id = (int)$_POST['turno_id'];
        if (!turno_autorizzato($conn, $turno_id, $filtro_p, $sql_filtro_eventi_rbac)) nega_accesso_isc();
        // Campi del Form Builder dell'evento (caricati nel modale quando si sceglie il turno)
        $esito_man = $iscritti_srv->prenotazioneManuale(
            $turno_id, trim($_POST['nome'] ?? ''), trim($_POST['cognome'] ?? ''), strtolower(trim($_POST['email'] ?? '')), trim($_POST['matricola'] ?? ''),
            isset($_POST['num_posti']) ? max(1, (int)$_POST['num_posti']) : 1, $_POST, $_POST['scuola_codice'] ?? []
        );
        if ($esito_man) flash_set($esito_man->messaggio, $esito_man->tipo);
        admin_redirect("iscritti.php?p_id=$filtro_p$url_suffix");
    }

    if (isset($_POST['edit_prenotazione'])) {
        csrf_verify($_POST['csrf_token'] ?? '');
        $pr_id = (int)$_POST['prenotazione_id'];
        $nuovo_turno_id = (int)$_POST['nuovo_turno_id'];
        if (!pren_autorizzata($conn, $pr_id, $filtro_p, $sql_filtro_eventi_rbac) || !turno_autorizzato($conn, $nuovo_turno_id, $filtro_p, $sql_filtro_eventi_rbac)) nega_accesso_isc();
        $iscritti_srv->modifica($pr_id, $nuovo_turno_id, trim($_POST['nome'] ?? ''), trim($_POST['cognome'] ?? ''), strtolower(trim($_POST['email'] ?? '')), trim($_POST['matricola'] ?? ''), $_POST, $_POST['scuola_codice'] ?? []);
        flash_set("Dati aggiornati!");
        admin_redirect("iscritti.php?p_id=$filtro_p&f_turno=$filtro_turno&f_stato=$filtro_stato$url_suffix");
    }
} // Fine blocco if (!$is_archivio)

// 6. ESPORTAZIONI XLS/CSV (Sempre consentite)
if (isset($_POST['export_xls']) || isset($_POST['export_csv']) || isset($_POST['export_pdf'])) {
    $p_export = (int)($_POST['p_id'] ?? $filtro_p);
    $f_turno_exp = (int)($_POST['f_turno_export'] ?? 0);
    $_f_stato_raw = $_POST['f_stato_export'] ?? '';
    $f_stato_exp = in_array($_f_stato_raw, $_stati_consentiti, true) ? $_f_stato_raw : '';

    $custom_cols = get_campi_custom_export($conn, $p_export);
    // Elenco degli studenti (progetti per le scuole con attestati): colonna solo se l'area ne ha
    $mostra_studenti = $iscritti_repo->areaConStudenti($p_export);
    $righe_export = $iscritti_repo->perEsportazione($p_export, $f_turno_exp, $f_stato_exp);

    ob_end_clean();
    \App\Iscritti\Vista\EsportaIscritti::scarica(isset($_POST['export_pdf']) ? 'pdf' : (isset($_POST['export_xls']) ? 'xlsx' : 'csv'), $righe_export, $custom_cols, $mostra_studenti, 'iscritti_pagina_' . $p_export, 'Iscritti della pagina ' . $p_export);
    exit;
}

// ==============================================================================
// PREPARAZIONE DATI FRONT-END
// ==============================================================================

$tutti_gli_eventi = get_eventi_con_turni_admin($conn, $filtro_p, $is_archivio, $sql_filtro_eventi_rbac);
// «Invia gli attestati ora» serve solo se almeno un evento dell'elenco rilascia l'attestato (interruttore dell'evento)
$area_rilascia_attestati = !$tutti_gli_eventi || array_filter($tutti_gli_eventi, fn($e_a) => (int)($e_a['rilascia_attestato'] ?? 1) === 1) !== [];

$prenotazioni = [];
$per_page = 50;
$page = max(1, (int)($_GET['page'] ?? 1));
$total_count = $iscritti_repo->conta($filtri_iscritti);
$total_pages = max(1, (int)ceil($total_count / $per_page));
$page = min($page, $total_pages);
$offset = ($page - 1) * $per_page;
$prenotazioni = $iscritti_repo->elenco($filtri_iscritti, $per_page, $offset);

$pr_ids = array_column($prenotazioni, 'id');
$messaggi_per_pr = get_messaggi_per_prenotazioni($conn, $pr_ids);
?>

<?php
$col_area_i = htmlspecialchars($page_cfg['colore_primario'] ?? '#0056b3');
?>
<style>
.isc-wrap { border-radius:12px; border:1px solid var(--dibest-bordo-scheda); background:var(--dibest-sfondo-scheda); box-shadow:0 2px 8px rgba(0,0,0,.05); overflow:hidden; }
.isc-filters { padding:14px 16px; border-bottom:1px solid #f1f5f9; background:#fafafa; }
.isc-table thead th { background:#1e293b; color:#cbd5e1 !important; font-size:.8rem; font-weight:700; text-transform:uppercase; letter-spacing:.05em; border:none; padding:10px 14px; }
.isc-table tbody tr { border-bottom:1px solid #f1f5f9; transition:background .12s; }
.isc-table tbody tr:last-child { border-bottom:none; }
.isc-table tbody tr:hover { background:var(--dibest-sfondo-lieve); }
.isc-table td { padding:10px 14px; vertical-align:middle; border:none; }
.avatar-circle { width:36px; height:36px; border-radius:50%; display:flex; align-items:center; justify-content:center; font-size:.75rem; font-weight:700; color:#fff; flex-shrink:0; }
.stato-badge { display:inline-flex; align-items:center; gap:4px; padding:3px 10px; border-radius:20px; font-size:.72rem; font-weight:700; white-space:nowrap; }
.presenza-btn { border:none; border-radius:20px; padding:3px 10px; font-size:.72rem; font-weight:700; cursor:pointer; display:inline-flex; align-items:center; gap:4px; transition:all .15s; }
.act-btn { width:30px; height:30px; border-radius:7px; display:inline-flex; align-items:center; justify-content:center; font-size:.78rem; border:1px solid var(--dibest-bordo-scheda); background:var(--dibest-sfondo-lieve); color:var(--dibest-neutro-testo); text-decoration:none; cursor:pointer; transition:all .12s; }
.act-btn:hover { background:var(--dibest-neutro-sfondo); color:#0f172a; }
.act-btn.green { border-color:#bbf7d0; background:#f0fdf4; color:#16a34a; }
.act-btn.green:hover { background:#dcfce7; }
.act-btn.blue { border-color:#bfdbfe; background:#eff6ff; color:#1d4ed8; }
.act-btn.blue:hover { background:#dbeafe; }
.act-btn.red { border-color:#fecaca; background:#fff1f2; color:#dc2626; }
.act-btn.red:hover { background:#fee2e2; }
.act-btn.orange { border-color:#fed7aa; background:#fff7ed; color:#c2410c; }
.act-btn.orange:hover { background:#ffedd5; }
.filter-chip { display:inline-flex; align-items:center; gap:6px; padding:5px 12px; border-radius:20px; border:1px solid var(--dibest-bordo-scheda); background:var(--dibest-sfondo-scheda); font-size:.78rem; font-weight:600; color:var(--dibest-neutro-testo); cursor:pointer; transition:all .12s; }
.filter-chip:hover { border-color:#94a3b8; color:#0f172a; }
.filter-chip.active { background:<?php echo $col_area_i; ?>18; border-color:<?php echo $col_area_i; ?>; color:<?php echo $col_area_i; ?>; }
</style>

<!-- FRONT-END DELLA PAGINA -->
<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <div>
        <h1 class="pn-titolo">
            <?php if ($is_archivio): ?>
                <i class="fa fa-archive me-2 text-secondary"></i>Archivio Iscritti
            <?php else: ?>
                <i class="fa fa-users me-2" style="color:<?php echo $col_area_i; ?>"></i>Iscritti e presenze
            <?php endif; ?>
        </h1>
        <div class="text-muted mt-1 ui-fs-80"><?php echo htmlspecialchars($page_cfg['titolo'] ?? ''); ?> &mdash; <?php echo number_format($total_count); ?> iscritti trovati</div>
    </div>
    <?php $url_stampa_lista = 'stampa_lista_iscritti.php?p_id=' . $filtro_p . '&f_turno=' . $filtro_turno . '&f_stato=' . urlencode($filtro_stato) . '&f_cerca=' . urlencode($filtro_cerca) . '&f_data_da=' . urlencode($filtro_data_da) . '&f_data_fine=' . urlencode($filtro_data_fine) . ($is_archivio ? '&archivio=1' : ''); ?>
    <div class="d-flex gap-2 flex-wrap align-items-center">
        <?php if ($is_archivio): ?>
            <a href="archivio.php?p_id=<?php echo $filtro_p; ?>" class="btn btn-outline-secondary btn-sm fw-bold ui-r-8"><i class="fa fa-arrow-left me-1"></i>Archivio</a>
            <span class="badge p-2 ui-bg-neutro-sfondo ui-c-testo-secondario ui-r-8"><i class="fa fa-lock me-1"></i>Sola Lettura</span>
        <?php else: ?>
            <a href="scanner.php?p_id=<?php echo $filtro_p; ?>" class="btn btn-sm fw-bold text-white" style="background:<?php echo $col_area_i; ?>;border-radius:8px;border:none;"><i class="fa fa-qrcode me-1"></i>Scanner</a>
            <div class="dropdown"><button type="button" class="btn btn-sm btn-outline-secondary dropdown-toggle fw-bold ui-r-8" data-bs-toggle="dropdown" aria-expanded="false"><i class="fa fa-ellipsis me-1" aria-hidden="true"></i>Altro</button>
                <ul class="dropdown-menu dropdown-menu-end">
                    <li><button type="button" class="dropdown-item" data-bs-toggle="modal" data-bs-target="#modMailMassiva"><i class="fa fa-paper-plane me-2" aria-hidden="true"></i>Scrivi a tutti gli iscritti</button></li>
                    <li><a class="dropdown-item" href="<?php echo htmlspecialchars($url_stampa_lista); ?>" target="_blank" rel="noopener"><i class="fa fa-print me-2" aria-hidden="true"></i>Stampa la lista degli iscritti</a></li>
                    <li><a class="dropdown-item" href="stampa_badge.php?p_id=<?php echo $filtro_p; ?>"><i class="fa fa-id-badge me-2" aria-hidden="true"></i>Stampa i badge</a></li>
                    <?php if ($area_rilascia_attestati): ?>
                    <li><a class="dropdown-item" href="../cron_attestati.php?csrf=<?php echo urlencode(csrf_token()); ?>" data-confirm="Vuoi scansionare tutti gli eventi terminati e inviare le email agli studenti presenti?"><i class="fa fa-graduation-cap me-2" aria-hidden="true"></i>Invia gli attestati ora</a></li>
                    <?php endif; ?>
                </ul></div>
            <button type="button" class="btn btn-sm fw-bold text-white" style="background:<?php echo $col_area_i; ?>;border-radius:8px;border:none;" data-bs-toggle="modal" data-bs-target="#modPrenotazioneManuale"><i class="fa fa-user-plus me-1"></i>Aggiungi un iscritto</button>
        <?php endif; ?>
        <?php if ($is_archivio): // in archivio non c'è il menu «Altro»: la lista resta qui ?>
        <a href="<?php echo htmlspecialchars($url_stampa_lista); ?>" target="_blank" rel="noopener" class="btn btn-sm btn-outline-secondary fw-bold ui-r-8"><i class="fa fa-print me-1"></i>Stampa</a>
        <?php endif; ?>
        <form data-risponde-file method="POST" class="d-flex gap-1">
            <?php csrf_field(); ?>
            <input type="hidden" name="p_id" value="<?php echo $filtro_p; ?>">
            <?php if ($is_archivio): ?><input type="hidden" name="archivio" value="1"><?php endif; ?>
            <input type="hidden" name="f_turno_export" value="<?php echo $filtro_turno; ?>">
            <input type="hidden" name="f_stato_export" value="<?php echo htmlspecialchars($filtro_stato); ?>">
            <input type="hidden" name="f_data_da_export" value="<?php echo htmlspecialchars($filtro_data_da); ?>">
            <input type="hidden" name="f_data_fine_export" value="<?php echo htmlspecialchars($filtro_data_fine); ?>">
            <div class="dropdown d-inline-block"><button type="button" class="btn btn-sm btn-outline-secondary dropdown-toggle fw-bold ui-r-8" data-bs-toggle="dropdown" aria-expanded="false"><i class="fa fa-download me-1" aria-hidden="true"></i>Scarica</button>
                <ul class="dropdown-menu dropdown-menu-end">
                    <li><button type="submit" name="export_xls" class="dropdown-item"><i class="fa fa-file-excel me-2" aria-hidden="true"></i>Excel</button></li>
                    <li><button type="submit" name="export_pdf" class="dropdown-item"><i class="fa fa-file-pdf me-2" aria-hidden="true"></i>PDF</button></li>
                    <li><button type="submit" name="export_csv" class="dropdown-item"><i class="fa fa-file-csv me-2" aria-hidden="true"></i>CSV</button></li>
                </ul></div>
        </form>
    </div>
</div>

<?php
// Stato in un clic: stessi filtri di sotto, cambia solo lo stato
$chip_stati = ['' => 'Tutti', 'da_approvare' => 'Da approvare', 'confermata' => 'Confermati', 'in_attesa' => 'In lista di attesa', 'annullata' => 'Annullati', 'rifiutata' => 'Rifiutati'];
$q_chip = array_filter(['p_id' => $filtro_p, 'archivio' => $is_archivio ? 1 : '', 'f_turno' => $filtro_turno ?: '', 'f_data_da' => $filtro_data_da, 'f_data_fine' => $filtro_data_fine, 'f_cerca' => $filtro_cerca], fn($v) => $v !== '' && $v !== null);
echo '<nav class="pn-fasi" aria-label="Filtra per stato">';
foreach ($chip_stati as $k_c => $n_c) echo '<a class="pn-fase' . ($filtro_stato === (string)$k_c ? ' attiva' : '') . '" href="iscritti.php?' . htmlspecialchars(http_build_query($q_chip + ($k_c !== '' ? ['f_stato' => $k_c] : []))) . '">' . htmlspecialchars($n_c) . '</a>';
echo '</nav>';
?>
<div class="isc-wrap">
    <!-- FILTRI -->
    <div class="isc-filters">
        <form method="GET" id="formFiltroTurno" class="d-flex flex-wrap gap-2 align-items-center">
            <input type="hidden" name="p_id" value="<?php echo $filtro_p; ?>">
            <?php if ($is_archivio): ?><input type="hidden" name="archivio" value="1"><?php endif; ?>

            <select aria-label="F turno" name="f_turno" class="form-select form-select-sm ui-maxw-220 ui-r-8" data-invia-form="formFiltroTurno">
                <option value="0">Tutti gli eventi e i turni</option>
                <?php foreach ($tutti_gli_eventi as $ev_m): ?>
                    <optgroup label="<?php echo mb_strimwidth(htmlspecialchars($ev_m['titolo']), 0, 40, '...'); ?>">
                        <?php foreach ($ev_m['turni'] as $t_m): ?>
                            <option value="<?php echo $t_m['id']; ?>" <?php echo $filtro_turno == $t_m['id'] ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars(etichetta_turno($t_m)); ?>
                            </option>
                        <?php endforeach; ?>
                    </optgroup>
                <?php endforeach; ?>
            </select>

            <select aria-label="F stato" name="f_stato" class="form-select form-select-sm ui-maxw-160 ui-r-8" data-invia-form="formFiltroTurno">
                <option value="">Tutti gli stati</option>
                <option value="confermata"   <?php echo $filtro_stato==='confermata'   ? 'selected':'' ?>>Confermata</option>
                <option value="in_attesa"    <?php echo $filtro_stato==='in_attesa'    ? 'selected':'' ?>>In lista d'attesa</option>
                <option value="da_approvare" <?php echo $filtro_stato==='da_approvare' ? 'selected':'' ?>>Da Approvare</option>
                <option value="annullata"    <?php echo $filtro_stato==='annullata'    ? 'selected':'' ?>>Annullata</option>
                <option value="rifiutata"    <?php echo $filtro_stato==='rifiutata'    ? 'selected':'' ?>>Rifiutata</option>
            </select>

            <input type="date" name="f_data_da" class="form-control form-control-sm ui-maxw-135 ui-r-8" value="<?php echo htmlspecialchars($filtro_data_da); ?>" title="Dal giorno" aria-label="Dal giorno">
            <span class="text-muted">—</span>
            <input type="date" name="f_data_fine" class="form-control form-control-sm ui-maxw-135 ui-r-8" value="<?php echo htmlspecialchars($filtro_data_fine); ?>" title="Al giorno" aria-label="Al giorno">

            <div class="input-group input-group-sm ui-maxw-300">
                <input type="text" name="f_cerca" class="form-control" style="border-radius:8px 0 0 8px;" placeholder="Cerca per nome, email o codice" aria-label="Cerca per nome, email o codice" value="<?php echo htmlspecialchars($filtro_cerca); ?>">
                <button type="submit" class="btn btn-outline-secondary" style="border-radius:0 8px 8px 0;"><i class="fa fa-search"></i></button>
            </div>

            <button type="submit" class="btn btn-sm fw-bold text-white" style="background:<?php echo $col_area_i; ?>;border-radius:8px;border:none;"><i class="fa fa-filter me-1"></i>Filtra</button>
            <?php if (!empty($filtro_cerca) || !empty($filtro_stato) || $filtro_turno > 0 || !empty($filtro_data_da) || !empty($filtro_data_fine)): ?>
                <a href="iscritti.php?p_id=<?php echo $filtro_p; ?><?php echo $is_archivio ? '&archivio=1' : ''; ?>" class="btn btn-sm btn-outline-danger fw-bold ui-r-8" title="Azzera filtri"><i class="fa fa-times me-1"></i>Reset</a>
            <?php endif; ?>
        </form>
    </div>

    <?php if (!$is_archivio):
        $n_senza_conv = $iscritti_repo->contaSenzaConvenzione($filtri_iscritti);
        if ($n_senza_conv > 0): ?>
    <!-- CONVENZIONE: richiesta per email a chi si è iscritto senza convenzione -->
    <form method="POST" class="d-flex align-items-center flex-wrap gap-2 px-3 py-2 border-bottom" style="background:#fff7ed;">
        <?php csrf_field(); ?>
        <span class="small"><i class="fa fa-file-signature me-1 ui-c-arancio-testo" aria-hidden="true"></i><strong><?php echo $n_senza_conv; ?></strong> <?php echo $n_senza_conv === 1 ? 'iscrizione' : 'iscrizioni'; ?> senza convenzione ricevuta<?php echo $filtro_turno || $filtro_stato || $filtro_cerca || $filtro_data_da || $filtro_data_fine ? ' (con i filtri attuali)' : ''; ?>.</span>
        <button type="submit" name="chiedi_conv_tutti" value="1" class="btn btn-sm fw-bold text-white ui-bd-none ui-r-8" style="background:#c2410c;" data-confirm="Inviare a <?php echo $n_senza_conv; ?> iscrizioni l'email con i modelli della convenzione e la PEC a cui inviarla? Le scuole con una convenzione valida nel registro vengono segnate come ricevute senza email."><i class="fa fa-paper-plane me-1" aria-hidden="true"></i>Chiedi la convenzione per email</button>
        <span class="text-muted small ms-auto">La convenzione deve coprire il periodo dell'attività. Se non arriva, la scuola riceve un promemoria ogni 7 giorni (massimo 3).</span>
    </form>
        <?php endif; ?>
    <!-- AZIONI DI MASSA: compare quando si seleziona almeno un iscritto -->
    <form method="POST" id="bulkForm" class="d-none align-items-center flex-wrap gap-2 px-3 py-2 border-bottom ui-pos-sticky ui-top-0 ui-z-5" style="background:#fffbeb;">
        <?php csrf_field(); ?>
        <span class="fw-bold ui-fs-85"><i class="fa fa-check-square me-1" aria-hidden="true"></i><span id="bulkCount">0</span> selezionati</span>
        <label for="bulkAzione" class="visually-hidden">Azione da applicare</label>
        <select name="bulk_azione" id="bulkAzione" class="form-select form-select-sm ui-maxw-260 ui-r-8" required>
            <option value="">Scegli un'azione…</option>
            <option value="presente">Segna presenti</option>
            <option value="assente">Segna assenti</option>
            <option value="approva">Approva (richieste da approvare)</option>
            <option value="promuovi">Promuovi dalla lista d'attesa</option>
            <option value="annulla">Annulla prenotazioni</option>
            <option value="chiedi_conv">Chiedi la convenzione per email</option>
            <option value="conv_ricevuta">Convenzione ricevuta (conferma e registra)</option>
        </select>
        <button type="submit" class="btn btn-sm fw-bold text-white" style="background:<?php echo $col_area_i; ?>;border-radius:8px;border:none;">Applica</button>
        <button type="button" id="bulkDeseleziona" class="btn btn-sm btn-outline-secondary fw-bold ui-r-8">Deseleziona</button>
        <span class="text-muted small ms-auto">Le azioni si applicano solo agli iscritti con uno stato compatibile.</span>
    </form>
    <script nonce="<?php echo csp_nonce(); ?>">
    document.addEventListener('DOMContentLoaded', function () {
        var form = document.getElementById('bulkForm'), tutti = document.getElementById('selTutti');
        var caselle = function () { return Array.prototype.slice.call(document.querySelectorAll('#tabellaIscritti .sel-pren')); };
        function aggiorna() {
            var n = caselle().filter(function (c) { return c.checked; }).length;
            document.getElementById('bulkCount').textContent = n;
            form.classList.toggle('d-none', n === 0);
            form.classList.toggle('d-flex', n > 0);
            var visibili = caselle().filter(function (c) { return c.offsetParent !== null; });
            tutti.checked = visibili.length > 0 && visibili.every(function (c) { return c.checked; });
        }
        document.getElementById('tabellaIscritti').addEventListener('change', function (e) {
            if (e.target.id === 'selTutti') {
                // "Seleziona tutti" agisce solo sulle righe visibili (rispetta la ricerca della tabella)
                caselle().forEach(function (c) { if (c.offsetParent !== null) c.checked = e.target.checked; });
            }
            if (e.target.id === 'selTutti' || e.target.classList.contains('sel-pren')) aggiorna();
        });
        document.getElementById('bulkDeseleziona').addEventListener('click', function () {
            caselle().forEach(function (c) { c.checked = false; }); aggiorna();
        });
        form.addEventListener('submit', function (e) {
            var scelte = caselle().filter(function (c) { return c.checked; });
            var azione = document.getElementById('bulkAzione');
            if (!form.__ok) { // prima si chiede conferma, poi si rinvia il modulo (con il pulsante premuto) e si arriva qui con __ok
                e.preventDefault();
                var inviato = e.submitter;
                pnConferma('Applicare "' + azione.options[azione.selectedIndex].text + '" a ' + scelte.length + ' iscritti?', function () {
                    form.__ok = true;
                    if (form.requestSubmit) { if (inviato) form.requestSubmit(inviato); else form.requestSubmit(); } else form.submit();
                });
                return;
            }
            form.__ok = false;
            form.querySelectorAll('input[name="bulk_ids[]"]').forEach(function (i) { i.remove(); });
            scelte.forEach(function (c) {
                var h = document.createElement('input'); h.type = 'hidden'; h.name = 'bulk_ids[]'; h.value = c.value; form.appendChild(h);
            });
        });
    });
    </script>
    <?php endif; ?>

    <!-- TABELLA -->
    <div class="table-responsive">
        <table id="tabellaIscritti" class="table isc-table align-middle mb-0">
            <thead>
                <tr>
                    <?php if (!$is_archivio): ?><th class="ui-w-34"><input type="checkbox" class="form-check-input" id="selTutti" aria-label="Seleziona tutti gli iscritti visibili"></th><?php endif; ?>
                    <th>Partecipante</th>
                    <th>Evento / Turno</th>
                    <th>Stato</th>
                    <th>Presenza</th>
                    <th>Registrato</th>
                    <th class="text-end">Azioni</th>
                </tr>
            </thead>
            <tbody>
            <?php if(!empty($prenotazioni)): ?>
                <?php foreach($prenotazioni as $pr):
                    $json_c = json_decode($pr['dati_custom_json'] ?? '', true) ?: [];
                    $st_val = $pr['stato'] ?? 'confermata';
                    $ev_chk_attivo = (int)($pr['abilita_presenze'] ?? 1);
                    $is_presente = (int)($pr['presente'] ?? 0) === 1;
                    $initials = strtoupper(substr($pr['nome'] ?? 'U', 0, 1) . substr($pr['cognome'] ?? '', 0, 1));

                    // Colori avatar e stato
                    if (in_array($st_val, ['confermata','confermato','confirmed'])) {
                        $av_bg='#15803d'; $st_bg='#dcfce7'; $st_tc='#166534'; $st_icon='fa-check'; $st_lbl='Confermata';
                    } elseif ($st_val === 'in_attesa' || $st_val === 'pending') {
                        $av_bg='#b45309'; $st_bg='#fef3c7'; $st_tc='#92400e'; $st_icon='fa-clock'; $st_lbl='In attesa';
                    } elseif ($st_val === 'da_approvare') {
                        $av_bg='#0e7490'; $st_bg='#e0f2fe'; $st_tc='#0c4a6e'; $st_icon='fa-hourglass-half'; $st_lbl='Da approvare';
                    } elseif ($st_val === 'annullata' || $st_val === 'annullato') {
                        $av_bg='#64748b'; $st_bg='#f1f5f9'; $st_tc='#334155'; $st_icon='fa-ban'; $st_lbl='Annullata';
                    } elseif ($st_val === 'rifiutata') {
                        $av_bg='#dc2626'; $st_bg='#fee2e2'; $st_tc='#991b1b'; $st_icon='fa-times'; $st_lbl='Rifiutata';
                    } else {
                        $av_bg='#475569'; $st_bg='#f1f5f9'; $st_tc='#334155'; $st_icon='fa-question'; $st_lbl=htmlspecialchars($st_val);
                    }
                    $row_opacity = in_array($st_val, ['annullata','rifiutata']) ? 'opacity:0.6;' : '';
                ?>
                <tr style="<?php echo $row_opacity; ?>">
                    <?php if (!$is_archivio): ?><td><input type="checkbox" class="form-check-input sel-pren" value="<?php echo (int)$pr['id']; ?>" aria-label="Seleziona <?php echo htmlspecialchars($pr['nome'] . ' ' . $pr['cognome']); ?>"></td><?php endif; ?>
                    <!-- Partecipante -->
                    <td>
                        <div class="d-flex align-items-center gap-2">
                            <div class="avatar-circle" style="background:<?php echo $av_bg; ?>;"><?php echo $initials; ?></div>
                            <div>
                                <div class="fw-semibold text-dark ui-fs-85"><?php echo htmlspecialchars($pr['nome'] . ' ' . $pr['cognome']); ?></div>
                                <div class="text-muted ui-fs-80"><?php echo htmlspecialchars($pr['email']); ?></div>
                                <div class="d-flex gap-1 mt-1 flex-wrap">
                                    <code class="ui-fs-80 ui-bg-neutro-sfondo ui-p-1-5 ui-r-4 ui-c-testo-forte"><?php echo $pr['codice_prenotazione']; ?></code>
                                    <?php if (!empty($pr['matricola_effettiva'])): ?>
                                        <span class="ui-fs-80 ui-bg-viola-sfondo ui-c-viola-testo ui-p-1-5 ui-r-4"><?php echo htmlspecialchars($pr['matricola_effettiva']); ?></span>
                                    <?php endif; ?>
                                    <?php if (($pr['num_posti'] ?? 1) > 1): ?>
                                        <span class="ui-fs-80 ui-bg-attenzione-sfondo ui-c-attenzione-testo ui-p-1-5 ui-r-4"><?php echo $pr['num_posti']; ?> posti</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </td>

                    <!-- Evento / Turno -->
                    <td>
                        <div class="fw-semibold text-dark ui-fs-82 ui-maxw-200" title="<?php echo htmlspecialchars($pr['evento_titolo']); ?>"><?php echo htmlspecialchars(mb_strimwidth($pr['evento_titolo'], 0, 35, '…')); ?></div>
                        <div class="text-muted mt-1 ui-fs-80"><i class="fa fa-calendar me-1"></i><?php echo htmlspecialchars(etichetta_turno($pr)); ?></div>
                    </td>

                    <!-- Stato -->
                    <td>
                        <span class="stato-badge" style="background:<?php echo $st_bg; ?>;color:<?php echo $st_tc; ?>;"><i class="fa <?php echo $st_icon; ?>"></i><?php echo $st_lbl; ?></span>
                        <?php $cv_pr = (string)($pr['convenzione'] ?? ''); $cv_attiva = !in_array($st_val, ['annullata', 'rifiutata', 'scaduta'], true); ?>
                        <?php if ((int)($pr['solo_orientamento'] ?? 0) === 1): ?>
                            <span class="stato-badge mt-1 ui-c-informazione-forte" style="background:#eff6ff;" title="La scuola fa l'attività solo come orientamento: non servono convenzione, elenco degli studenti né autorizzazione"><i class="fa fa-compass"></i>Solo orientamento</span>
                        <?php elseif ($cv_pr === 'no' && $cv_attiva): ?>
                            <span class="stato-badge mt-1 ui-c-arancio-testo" style="background:#fff7ed;" title="Convenzione non ancora arrivata<?php echo (int)($pr['conv_promemoria'] ?? 0) > 0 ? ' · promemoria inviati: ' . (int)$pr['conv_promemoria'] : ''; ?>"><i class="fa fa-file-signature"></i>Convenzione da stipulare</span>
                        <?php elseif ($cv_pr === 'ricevuta'): ?>
                            <span class="stato-badge mt-1 ui-c-successo-testo" style="background:#f0fdf4;" title="Convenzione ricevuta o valida nel registro"><i class="fa fa-file-circle-check"></i>Convenzione ricevuta</span>
                        <?php elseif ($cv_pr === 'si' && $cv_attiva): [$cv_dal, $cv_al] = periodo_prenotazione($pr); $cv_reg = !empty($pr['scuola_codice']) && convenzione_valida($conn, $pr['scuola_codice'], false, $cv_dal, $cv_al); ?>
                            <span class="stato-badge mt-1" style="background:<?php echo $cv_reg ? '#f0fdf4' : '#fefce8'; ?>;color:<?php echo $cv_reg ? '#166534' : '#854d0e'; ?>;" title="<?php echo $cv_reg ? 'Dichiarata dalla scuola e presente nel registro per il periodo dell\'attività' : 'Dichiarata dalla scuola ma nel registro non c\'è una convenzione che copre il periodo dell\'attività: da verificare'; ?>"><i class="fa fa-file-signature"></i><?php echo $cv_reg ? 'Convenzione in registro' : 'Convenzione dichiarata, da verificare'; ?></span>
                        <?php endif; ?>
                        <?php if ($cv_attiva && $documenti_fsl->richiesti($pr)): $dc_el = (int)($pr['n_studenti'] ?? 0); $dc_au = !empty($pr['autorizzazione_file']); $dc_ok = $dc_el > 0; ?>
                            <span class="stato-badge mt-1" style="background:<?php echo $dc_ok ? '#f0fdf4' : '#fff7ed'; ?>;color:<?php echo $dc_ok ? '#166534' : '#9a3412'; ?>;" title="Documenti da consegnare prima dell'attività: elenco degli studenti (l\'autorizzazione della scuola è facoltativa)<?php echo (int)($pr['doc_promemoria'] ?? 0) > 0 ? ' · promemoria inviati: ' . (int)$pr['doc_promemoria'] : ''; ?>"><i class="fa fa-paperclip"></i>Elenco <?php echo $dc_el > 0 ? '(' . $dc_el . ')' : 'mancante'; ?> <?php echo $dc_au ? ' · Autorizzazione ricevuta' : ''; ?></span>
                            <?php if (!$dc_ok): ?><form method="POST" class="m-0 mt-1"><?php csrf_field(); ?><button type="submit" name="ricorda_elenco_pren" value="<?php echo (int)$pr['id']; ?>" class="btn btn-sm btn-outline-danger fw-bold py-0" data-confirm="Mandare a <?php echo h($pr['nome'] . ' ' . $pr['cognome']); ?> un promemoria con il link diretto per inserire l'elenco degli studenti?" title="Email al docente: deve inserire l'elenco degli studenti, con il link diretto alla pagina"><i class="fa fa-bell me-1" aria-hidden="true"></i>Ricorda l'elenco</button></form><?php endif; ?>
                            <?php if ($dc_au): ?><a href="../autorizzazione_scuola.php?code=<?php echo urlencode($pr['codice_prenotazione']); ?>" target="_blank" class="small fw-bold d-block mt-1"><i class="fa fa-file-pdf me-1" aria-hidden="true"></i>Apri l'autorizzazione</a><?php endif; ?>
                        <?php endif; ?>
                    </td>

                    <!-- Presenza -->
                    <td>
                        <?php if ($is_archivio): ?>
                            <?php if ($is_presente): ?>
                                <span class="stato-badge ui-bg-successo-sfondo ui-c-successo-testo"><i class="fa fa-check"></i>Presente</span>
                            <?php else: ?>
                                <span class="stato-badge ui-bg-neutro-sfondo ui-c-testo-secondario"><i class="fa fa-minus"></i>Assente</span>
                            <?php endif; ?>
                        <?php elseif ($ev_chk_attivo === 1): ?>
                            <form method="POST" class="d-inline">
                                <?php csrf_field(); ?>
                                <input type="hidden" name="toggle_presenza" value="<?php echo $pr['id']; ?>">
                                <input type="hidden" name="val" value="<?php echo $is_presente ? '0' : '1'; ?>">
                                <input type="hidden" name="p_id" value="<?php echo $filtro_p; ?>">
                                <input type="hidden" name="f_turno" value="<?php echo $filtro_turno; ?>">
                                <input type="hidden" name="f_stato" value="<?php echo htmlspecialchars($filtro_stato); ?>">
                                <?php if ($is_presente): ?>
                                    <button type="submit" class="presenza-btn ui-bg-successo-sfondo ui-c-successo-testo" title="Clicca per rimuovere la presenza"><i class="fa fa-check"></i>Presente</button>
                                <?php else: ?>
                                    <button type="submit" class="presenza-btn ui-bg-neutro-sfondo ui-c-testo-secondario" title="Clicca per segnare presente"><i class="fa fa-minus"></i>Assente</button>
                                <?php endif; ?>
                            </form>
                        <?php else: ?>
                            <span class="text-muted ui-fs-80">N/A</span>
                        <?php endif; ?>
                    </td>

                    <!-- Data registrazione -->
                    <td class="ui-fs-80 ui-c-testo-tenue ui-ws-nowrap"><?php echo date('d/m/y H:i', strtotime($pr['data_prenotazione'])); ?></td>

                    <!-- Azioni -->
                    <td>
                        <?php
                        $prog_row = ($pr['evento_tipo'] ?? '') === 'progetto';
                        $url_f = ['p_id' => $filtro_p];
                        $campi_post = function (string $nome) use ($pr, $filtro_p, $filtro_turno, $filtro_stato): string {
                            ob_start(); csrf_field(); $c = ob_get_clean();
                            return $c . '<input type="hidden" name="' . $nome . '" value="' . (int)$pr['id'] . '"><input type="hidden" name="p_id" value="' . (int)$filtro_p . '"><input type="hidden" name="f_turno" value="' . (int)$filtro_turno . '"><input type="hidden" name="f_stato" value="' . htmlspecialchars($filtro_stato) . '">';
                        };
                        $conv_no_riga = ($pr['convenzione'] ?? '') === 'no';
                        ?>
                        <div class="d-flex gap-1 justify-content-end flex-wrap align-items-center">
                            <?php if (!$is_archivio && $st_val === 'da_approvare'): ?>
                                <form method="POST" class="d-inline m-0"><?php echo $campi_post('approva_pren'); ?>
                                    <button type="submit" class="btn btn-sm btn-success fw-bold" data-confirm="<?php echo $conv_no_riga ? 'La convenzione della scuola è arrivata? Confermando, la prenotazione passa a confermata.' : 'Approvare questa prenotazione?'; ?>"><i class="fa fa-check me-1" aria-hidden="true"></i><?php echo $conv_no_riga ? 'Conferma' : 'Approva'; ?></button></form>
                            <?php elseif (!$is_archivio): ?>
                                <button type="button" class="btn btn-sm btn-outline-secondary fw-bold" data-bs-toggle="modal" data-bs-target="#modEditPren<?php echo $pr['id']; ?>"><i class="fa fa-pen me-1" aria-hidden="true"></i>Apri</button>
                            <?php endif; ?>
                            <div class="dropdown"><button type="button" class="btn btn-sm btn-outline-secondary dropdown-toggle" data-bs-toggle="dropdown" data-bs-popper-config='{"strategy":"fixed"}' aria-expanded="false" aria-label="Altre azioni su questa iscrizione"><i class="fa fa-ellipsis" aria-hidden="true"></i></button>
                                <ul class="dropdown-menu dropdown-menu-end">
                                    <?php if (!$is_archivio && $st_val === 'da_approvare'): ?>
                                        <li><button type="button" class="dropdown-item" data-bs-toggle="modal" data-bs-target="#modEditPren<?php echo $pr['id']; ?>"><i class="fa fa-pen me-2" aria-hidden="true"></i>Dettagli e modifica</button></li>
                                    <?php endif; ?>
                                    <?php if (!$is_archivio && !empty($pr['email'])): ?>
                                        <li><button type="button" class="dropdown-item" data-bs-toggle="modal" data-bs-target="#modChat<?php echo $pr['id']; ?>"><i class="fa fa-comments me-2" aria-hidden="true"></i>Messaggi con l'iscritto</button></li>
                                    <?php endif; ?>
                                    <li><a class="dropdown-item" href="../stampa_ricevuta.php?code=<?php echo urlencode($pr['codice_prenotazione']); ?>" target="_blank"><i class="fa fa-file-pdf me-2" aria-hidden="true"></i>Ricevuta (PDF)</a></li>
                                    <?php if (attestati_di_classe(['evento_tipo' => $pr['evento_tipo'] ?? '', 'attestati' => $pr['progetto_attestati'] ?? 0, 'per_scuole' => $pr['per_scuole'] ?? 1]) && $st_val === 'confermata'): ?>
                                        <li><a class="dropdown-item" href="partecipanti.php?p_id=<?php echo $filtro_p; ?>&pr=<?php echo (int)$pr['id']; ?>"><i class="fa fa-graduation-cap me-2" aria-hidden="true"></i>Studenti e attestati<?php echo (int)$pr['n_studenti'] > 0 ? ' (' . (int)$pr['n_studenti'] . ')' : ''; ?></a></li>
                                    <?php elseif ($ev_chk_attivo === 1 && $is_presente && $st_val === 'confermata' && (int)($pr['rilascia_attestato'] ?? 1) === 1 && (!$prog_row || (int)($pr['progetto_attestati'] ?? 0) === 1)): ?>
                                        <li><a class="dropdown-item" href="../stampa_attestato.php?code=<?php echo urlencode($pr['codice_prenotazione']); ?>" target="_blank"><i class="fa fa-graduation-cap me-2" aria-hidden="true"></i>Attestato (PDF)</a></li>
                                    <?php endif; ?>
                                    <?php if (!$is_archivio): ?>
                                        <?php if ($puo_fsl_convenzioni && $cv_attiva && $documenti_fsl->richiesti($pr)): ?>
                                            <li><a class="dropdown-item" data-risponde-file href="allegato_a.php?pr=<?php echo (int)$pr['id']; ?>&amp;doc=allegato_pdf" title="Con le prenotazioni della scuola. Il logo si aggiunge a mano"><i class="fa fa-file-pdf me-2" aria-hidden="true"></i>Allegato A già compilato (PDF)</a></li>
                                        <?php endif; ?>
                                        <?php if ($conv_no_riga && in_array($st_val, ['confermata', 'in_attesa', 'richiesta_conferma', 'da_approvare'], true)): ?>
                                            <?php if ($st_val !== 'da_approvare'): ?>
                                            <li><form method="POST" class="m-0"><?php csrf_field(); ?><button type="submit" name="conv_ricevuta_pren" value="<?php echo (int)$pr['id']; ?>" class="dropdown-item" data-confirm="La convenzione della scuola è arrivata? Viene registrata per la scuola e vale anche per le sue altre iscrizioni."><i class="fa fa-file-circle-check me-2" aria-hidden="true"></i>Convenzione ricevuta</button></form></li>
                                            <?php endif; ?>
                                            <li><form method="POST" class="m-0"><?php csrf_field(); ?><button type="submit" name="chiedi_conv_pren" value="<?php echo (int)$pr['id']; ?>" class="dropdown-item" data-confirm="Inviare di nuovo alla scuola l'email con i modelli della convenzione e la PEC?"><i class="fa fa-envelope me-2" aria-hidden="true"></i>Chiedi di nuovo la convenzione</button></form></li>
                                        <?php endif; ?>
                                        <?php if ((int)($pr['fsl_attivita'] ?? 0) === 1 && $cv_attiva): $solo_or_riga = (int)($pr['solo_orientamento'] ?? 0) === 1; ?>
                                            <li><form method="POST" class="m-0"><?php csrf_field(); ?><input type="hidden" name="val" value="<?php echo $solo_or_riga ? 0 : 1; ?>"><button type="submit" name="solo_orientamento_pren" value="<?php echo (int)$pr['id']; ?>" class="dropdown-item" data-confirm="<?php echo $solo_or_riga ? 'Tornare a Formazione Scuola Lavoro? Tornano convenzione, elenco degli studenti e autorizzazione.' : 'La scuola fa questa attività solo come orientamento? Non verranno più chiesti convenzione, elenco degli studenti e autorizzazione.'; ?>"><i class="fa fa-compass me-2" aria-hidden="true"></i><?php echo $solo_or_riga ? 'Riporta a Formazione Scuola Lavoro' : 'Segna come solo orientamento'; ?></button></form></li>
                                        <?php endif; ?>
                                        <li><hr class="dropdown-divider"></li>
                                        <?php if ($st_val === 'da_approvare'): ?>
                                            <li><form method="POST" class="m-0"><?php echo $campi_post('rifiuta_pren'); ?><button type="submit" class="dropdown-item" data-confirm="Rifiutare questa prenotazione?"><i class="fa fa-times me-2" aria-hidden="true"></i>Rifiuta</button></form></li>
                                        <?php endif; ?>
                                        <?php if (in_array($st_val, ['confermata', 'in_attesa', 'richiesta_conferma', 'da_approvare'], true)): ?>
                                        <li><form method="POST" class="m-0"><?php echo $campi_post('annulla_pren'); ?><button type="submit" class="dropdown-item" data-confirm="Annullare questa prenotazione?"><i class="fa fa-ban me-2" aria-hidden="true"></i>Annulla la prenotazione</button></form></li>
                                        <?php endif; ?>
                                        <li><form method="POST" class="m-0"><?php echo $campi_post('del_pren'); ?><button type="submit" class="dropdown-item text-danger" data-confirm="Cancellare definitivamente la prenotazione?"><i class="fa fa-trash me-2" aria-hidden="true"></i>Elimina definitivamente</button></form></li>
                                    <?php endif; ?>
                                </ul></div>
                        </div>
                    </td>
                </tr>

                <?php if (!$is_archivio && !empty($pr['email'])): ?>
                            <!-- MODALE CHAT / MESSAGGI (Solo Attivi) -->
                            <div class="modal fade" id="modChat<?php echo $pr['id']; ?>" tabindex="-1">
                                <div class="modal-dialog modal-lg">
                                    <div class="modal-content shadow-lg border-0">
                                        <div class="modal-header py-3 bg-primary text-white">
                                            <h6 class="modal-title fw-bold"><i class="fa fa-comments me-2"></i> Chat / Comunicazioni con: <?php echo htmlspecialchars($pr['nome'] . ' ' . $pr['cognome']); ?></h6>
                                            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                                        </div>
                                        <div class="modal-body p-0 bg-light">
                                            <div class="p-4 ui-maxh-400 ui-ovy-auto ui-bg-sfondo-lieve">
                                                <?php 
                                                $chat_msgs = $messaggi_per_pr[$pr['id']] ?? [];
                                                if(empty($chat_msgs)): 
                                                ?>
                                                    <div class="text-center text-muted my-4 small"><i class="fa fa-comment-slash fs-3 mb-2 opacity-50 d-block"></i>Nessun messaggio.</div>
                                                <?php else: ?>
                                                    <?php foreach($chat_msgs as $msg): ?>
                                                        <?php if($msg['mittente_tipo'] === 'admin'): ?>
                                                            <div class="d-flex justify-content-end mb-3">
                                                                <div class="ui-maxw-80p">
                                                                    <div class="small text-muted text-end mb-1 ui-fs-80">Tu (Admin) - <?php echo date('d/m/Y H:i', strtotime($msg['data_invio'])); ?></div>
                                                                    <div class="p-2 rounded-3 text-white shadow-sm ui-bg-blu" style="border-bottom-right-radius: 0 !important;"><?php echo strip_tags($msg['messaggio'], '<b><strong><i><em><u><br><p><ul><ol><li><span>'); ?></div>
                                                                </div>
                                                            </div>
                                                        <?php else: ?>
                                                            <div class="d-flex justify-content-start mb-3">
                                                                <div class="ui-maxw-80p">
                                                                    <div class="small text-muted mb-1 ui-fs-80"><?php echo htmlspecialchars($pr['nome']); ?> - <?php echo date('d/m/Y H:i', strtotime($msg['data_invio'])); ?></div>
                                                                    <div class="p-2 rounded-3 text-dark shadow-sm bg-white border" style="border-bottom-left-radius: 0 !important;"><?php echo nl2br(htmlspecialchars($msg['messaggio'])); ?></div>
                                                                </div>
                                                            </div>
                                                        <?php endif; ?>
                                                    <?php endforeach; ?>
                                                <?php endif; ?>
                                            </div>
                                            <form method="POST" class="border-top p-3 bg-white">
                                                <?php csrf_field(); ?>
                                                <input type="hidden" name="prenotazione_id" value="<?php echo $pr['id']; ?>">
                                                <input type="hidden" name="email_destinatario" value="<?php echo htmlspecialchars($pr['email']); ?>">
                                                <input type="hidden" name="evento_titolo" value="<?php echo htmlspecialchars($pr['evento_titolo']); ?>">
                                                <input type="hidden" name="p_id" value="<?php echo $filtro_p; ?>">
                                                <label for="c-corpo-messaggio<?php echo (int)$pr['id']; ?>" class="form-label small fw-bold text-primary">Nuovo Messaggio</label>
                                                <textarea id="c-corpo-messaggio<?php echo (int)$pr['id']; ?>" name="corpo_messaggio" class="form-control editor-html" rows="3"></textarea>
                                                <div class="text-end mt-3"><button type="submit" name="invia_messaggio_singolo" data-tinymce-salva class="btn btn-primary fw-bold px-4 shadow-sm"><i class="fa fa-paper-plane me-1"></i> Invia Risposta</button></div>
                                            </form>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <?php endif; ?>

                            <?php if (!$is_archivio): ?>
                            <!-- MODALE DETTAGLI PRENOTAZIONE (Solo Attivi) -->
                            <div class="modal fade" id="modEditPren<?php echo $pr['id']; ?>" tabindex="-1">
                                <div class="modal-dialog modal-lg">
                                    <div class="modal-content">
                                        <form method="POST">
                                            <?php csrf_field(); ?>
                                            <input type="hidden" name="prenotazione_id" value="<?php echo $pr['id']; ?>">
                                            <input type="hidden" name="p_id" value="<?php echo $filtro_p; ?>">
                                            <div class="modal-header py-2 bg-info text-white">
                                                <h6 class="modal-title fw-bold"><i class="fa fa-user-edit me-1"></i> Scheda Dettagli Prenotazione: <?php echo htmlspecialchars($pr['codice_prenotazione']); ?></h6>
                                                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                                            </div>
                                            <div class="modal-body text-start">
                                                <div class="mb-3 p-2 border rounded bg-light border-primary">
                                                    <label for="c-nuovo-turno-id<?php echo (int)$pr['id']; ?>" class="form-label small fw-bold text-primary"><i class="fa fa-exchange-alt me-1"></i> Sposta al Turno:</label>
                                                    <select id="c-nuovo-turno-id<?php echo (int)$pr['id']; ?>" name="nuovo_turno_id" class="form-select form-select-sm fw-bold">
                                                        <?php
                                                        foreach ($tutti_gli_eventi as $ev_m) {
                                                            if ($ev_m['id'] == $pr['evento_id']) {
                                                                foreach ($ev_m['turni'] as $t_m) {
                                                                    $sel = ($t_m['id'] == $pr['turno_id']) ? 'selected' : '';
                                                                    echo "<option value='{$t_m['id']}' $sel>📅 " . htmlspecialchars(etichetta_turno($t_m)) . "</option>";
                                                                }
                                                            }
                                                        }
                                                        ?>
                                                    </select>
                                                </div>
                                                <div class="row g-2 mb-3">
                                                    <div class="col-md-6"><label class="form-label small fw-bold">Nome</label><input aria-label="Nome" type="text" name="nome" class="form-control form-control-sm" value="<?php echo htmlspecialchars($pr['nome'] ?? ''); ?>" required></div>
                                                    <div class="col-md-6"><label class="form-label small fw-bold">Cognome</label><input aria-label="Cognome" type="text" name="cognome" class="form-control form-control-sm" value="<?php echo htmlspecialchars($pr['cognome'] ?? ''); ?>" required></div>
                                                    <div class="col-md-6"><label class="form-label small fw-bold">Email</label><input aria-label="Email" type="email" name="email" class="form-control form-control-sm" value="<?php echo htmlspecialchars($pr['email'] ?? ''); ?>" required></div>
                                                    <div class="col-md-6"><label class="form-label small fw-bold">Matricola</label><input aria-label="Matricola" type="text" name="matricola" class="form-control form-control-sm" value="<?php echo htmlspecialchars($pr['matricola'] ?? ''); ?>"></div>
                                                </div>
                                                <?php $campi_ed = html_campi_form_admin($conn, (int)$pr['evento_id'], (json_decode($pr['dati_custom_json'] ?? '', true) ?: []) + ['__scuola_codice' => (string)($pr['scuola_codice'] ?? '')],'ed' . (int)$pr['id'], (int)($pr['turno_id'] ?? 0)); ?>
                                                <?php if ($campi_ed !== ''): ?>
                                                    <div class="border-top pt-2">
                                                        <div class="fw-bold small text-primary mb-2"><i class="fa fa-list-check me-1"></i> Informazioni aggiuntive</div>
                                                        <div class="row g-2"><?php echo $campi_ed; ?></div>
                                                    </div>
                                                <?php endif; ?>
                                            </div>
                                            <div class="modal-footer py-2">
                                                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Annulla</button>
                                                <button type="submit" name="edit_prenotazione" class="btn btn-info btn-sm text-white fw-bold"><i class="fa fa-save me-1"></i> Salva Modifiche Scheda</button>
                                            </div>
                                        </form>
                                    </div>
                                </div>
                            </div>
                            <?php endif; ?>

                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    <?php if ($total_pages > 1): ?>
    <div class="d-flex justify-content-between align-items-center py-2 px-3 flex-wrap gap-2 border-top bg-white">
        <small class="text-muted">
            <?php echo number_format($total_count); ?> iscritti &mdash; pagina <?php echo $page; ?> di <?php echo $total_pages; ?>
        </small>
        <nav>
            <ul class="pagination pagination-sm mb-0">
                <?php
                $qs_base = http_build_query(array_filter([
                    'p_id'     => $filtro_p,
                    'f_turno'  => $filtro_turno ?: null,
                    'f_stato'  => $filtro_stato ?: null,
                    'archivio' => $is_archivio ?: null,
                ]));
                $prev_page = max(1, $page - 1);
                $next_page = min($total_pages, $page + 1);
                ?>
                <li class="page-item <?php echo $page <= 1 ? 'disabled' : ''; ?>">
                    <a class="page-link" href="?<?php echo $qs_base; ?>&page=<?php echo $prev_page; ?>">‹</a>
                </li>
                <?php
                $win_start = max(1, $page - 2);
                $win_end   = min($total_pages, $page + 2);
                if ($win_start > 1) echo '<li class="page-item disabled"><span class="page-link">…</span></li>';
                for ($i = $win_start; $i <= $win_end; $i++):
                ?>
                    <li class="page-item <?php echo $i === $page ? 'active' : ''; ?>">
                        <a class="page-link" href="?<?php echo $qs_base; ?>&page=<?php echo $i; ?>"><?php echo $i; ?></a>
                    </li>
                <?php endfor; ?>
                <?php if ($win_end < $total_pages) echo '<li class="page-item disabled"><span class="page-link">…</span></li>'; ?>
                <li class="page-item <?php echo $page >= $total_pages ? 'disabled' : ''; ?>">
                    <a class="page-link" href="?<?php echo $qs_base; ?>&page=<?php echo $next_page; ?>">›</a>
                </li>
            </ul>
        </nav>
    </div>
    <?php endif; ?>
</div>

<?php if (!$is_archivio): ?>
<!-- MODALE INVIO EMAIL MASSIVA AJAX -->
<div class="modal fade" id="modMailMassiva" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content border-warning">
            <form id="formMailMassiva">
                <?php csrf_field(); ?>
                <input type="hidden" name="p_id" value="<?php echo $filtro_p; ?>">
                <input type="hidden" name="f_turno_nascosto" value="<?php echo $filtro_turno; ?>">
                
                <div class="modal-header py-2 bg-warning text-dark border-bottom-0">
                    <h6 class="modal-title fw-bold"><i class="fa fa-bullhorn me-2"></i> Invia Comunicazione di Servizio Massiva</h6>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body text-start bg-light">
                    <p class="mb-3 text-secondary">
                        <i class="fa fa-info-circle me-1"></i> Stai per inviare questa comunicazione di servizio a 
                        <strong><?php echo $filtro_turno != 0 ? "gli iscritti confermati del Turno selezionato" : ($sql_filtro_eventi_rbac === '' ? "TUTTI gli iscritti confermati di questa Area" : "gli iscritti confermati delle attività che gestisci in questa Area"); ?></strong>.
                    </p>
                    <div class="mb-3">
                        <label class="form-label fw-bold text-dark">Oggetto dell'email <span class="text-danger">*</span></label>
                        <input aria-label="Oggetto dell'email" type="text" name="oggetto_email_massiva" class="form-control" required placeholder="Es. Comunicazione importante sull'evento di oggi">
                    </div>
                    <div class="mb-3">
                        <label for="c-corpo-email-massiva" class="form-label fw-bold text-dark">Testo del Messaggio <span class="text-danger">*</span></label>
                        <textarea id="c-corpo-email-massiva" name="corpo_email_massiva" class="form-control editor-html" rows="6"><p>Gentile studente,</p><p>ti informiamo che...</p></textarea>
                    </div>

                    <!-- BARRA DI PROGRESSO -->
                    <div id="progressContainer" class="d-none mt-3">
                        <p class="small fw-bold mb-1 text-primary" id="progressText">Preparazione invio in corso...</p>
                        <div class="progress ui-h-22">
                            <div id="progressBar" class="progress-bar progress-bar-striped progress-bar-animated bg-success fw-bold ui-w-0p" role="progressbar">0%</div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer py-2">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Annulla</button>
                    <button type="submit" id="btnInviaMassiva" class="btn btn-warning fw-bold text-dark shadow-sm">
                        <i class="fa fa-paper-plane me-1"></i> INVIA ORA A TUTTI
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- MODALE INSERIMENTO PRENOTAZIONE MANUALE -->
<div class="modal fade" id="modPrenotazioneManuale" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <form method="POST">
                <?php csrf_field(); ?>
                <input type="hidden" name="p_id" value="<?php echo $filtro_p; ?>">
                <div class="modal-header py-2 bg-primary text-white">
                    <h6 class="modal-title fw-bold"><i class="fa fa-user-plus me-1"></i> Inserisci Prenotazione Manuale</h6>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body text-start">
                    <div class="mb-3">
                        <label for="manTurno" class="form-label small fw-bold">Seleziona Evento e Turno</label>
                        <select name="turno_id" id="manTurno" class="form-select border-primary fw-bold" required>
                            <option value="">-- Seleziona un Turno --</option>
                            <?php foreach ($tutti_gli_eventi as $ev_m): ?>
                                <?php foreach ($ev_m['turni'] as $t_m): ?>
                                    <option value="<?php echo $t_m['id']; ?>">
                                        <?php echo htmlspecialchars($ev_m['titolo'] . ' — ' . etichetta_turno($t_m)); ?>
                                    </option>
                                <?php endforeach; ?>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <!-- CERCA UTENTE REGISTRATO -->
                    <div class="mb-3 p-3 rounded" style="background:#f0f7ff;border:1px dashed #93c5fd;">
                        <label class="form-label small fw-bold text-primary"><i class="fa fa-search me-1"></i>Cerca utente registrato (opzionale)</label>
                        <div class="position-relative">
                            <input aria-label="Scrivi nome, cognome, email o matricola..." type="text" id="cercaUtenteInput" class="form-control form-control-sm" placeholder="Scrivi nome, cognome, email o matricola..." autocomplete="off">
                            <div id="cercaUtenteDropdown" class="position-absolute w-100 bg-white border rounded shadow-sm d-none ui-z-9999 ui-maxh-200 ui-ovy-auto ui-left-0" style="top:100%;"></div>
                        </div>
                        <div id="utenteSceltoInfo" class="d-none mt-2 d-flex align-items-center gap-2 p-2 rounded ui-bg-informazione-sfondo">
                            <i class="fa fa-user-check text-primary"></i>
                            <span id="utenteSceltoNome" class="fw-semibold text-primary small"></span>
                            <button type="button" class="btn-close ms-auto ui-fs-80" id="btnSvuotaUtente" title="Deseleziona utente"></button>
                        </div>
                    </div>

                    <div class="row g-2 mb-3">
                        <div class="col-md-4"><label for="manNome" class="form-label small fw-bold">Nome</label><input type="text" id="manNome" name="nome" class="form-control form-control-sm" required placeholder="Es. Mario"></div>
                        <div class="col-md-4"><label for="manCognome" class="form-label small fw-bold">Cognome</label><input type="text" id="manCognome" name="cognome" class="form-control form-control-sm" required placeholder="Es. Rossi"></div>
                        <div class="col-md-4"><label for="c-num-posti" class="form-label small fw-bold">Numero Posti</label><input id="c-num-posti" type="number" name="num_posti" class="form-control form-control-sm" value="1" min="1" required></div>
                        <div class="col-md-6"><label for="manEmail" class="form-label small fw-bold">Email</label><input type="email" id="manEmail" name="email" class="form-control form-control-sm" required placeholder="mario.rossi@unical.it"></div>
                        <div class="col-md-6"><label for="manMatricola" class="form-label small fw-bold">Matricola (Opzionale)</label><input type="text" id="manMatricola" name="matricola" class="form-control form-control-sm" placeholder="Es. 210000"></div>
                    </div>
                    <div id="manCampi" class="row g-2" aria-live="polite"></div>
                </div>
                <div class="modal-footer py-2">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Annulla</button>
                    <button type="submit" name="add_prenotazione_manuale" class="btn btn-primary btn-sm fw-bold"><i class="fa fa-save me-1"></i> Inserisci e Invia Email</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script nonce="<?php echo csp_nonce(); ?>">
    var _csrfToken = <?php echo json_encode((string)csrf_token()); ?>;
    var _urlEmail = 'iscritti.php?p_id=<?php echo (int)$filtro_p; ?>';
    // Prenotazione manuale: al cambio del turno carica i campi del Form Builder di quell'evento/progetto
    (function () {
        var sel = document.getElementById('manTurno'), box = document.getElementById('manCampi');
        if (!sel || !box) return;
        sel.addEventListener('change', function () {
            box.innerHTML = '';
            if (!sel.value) return;
            fetch('iscritti.php?p_id=<?php echo (int)$filtro_p; ?>&ajax_campi_turno=' + encodeURIComponent(sel.value), { credentials: 'same-origin' })
                .then(function (r) { return r.ok ? r.text() : ''; })
                .then(function (html) {
                    box.innerHTML = html ? '<div class="col-12 border-top pt-2 fw-bold small text-primary"><i class="fa fa-list-check me-1"></i> Informazioni aggiuntive</div>' + html : '';
                });
        });
    })();
    document.addEventListener('DOMContentLoaded', function() {
        function datiInvio(azione) {
            return {ajax_action: azione, csrf_token: _csrfToken, turno_id: $('#formMailMassiva input[name="f_turno_nascosto"]').val() || 0};
        }
        function ripristinaPulsante() {
            $('#btnInviaMassiva').prop('disabled', false).html('<i class="fa fa-paper-plane me-1"></i> INVIA ORA A TUTTI');
            $('#progressContainer').addClass('d-none');
        }
        // Il server spiega il rifiuto in «msg» (accesso negato, limite giornaliero…)
        function erroreInvio(xhr) {
            alert((xhr.responseJSON && xhr.responseJSON.msg) || 'Errore di rete. Riprova.');
            ripristinaPulsante();
        }

        $('#formMailMassiva').on('submit', function(e) {
            e.preventDefault();
            tinymce.triggerSave();
            $('#btnInviaMassiva').prop('disabled', true);

            $.post(_urlEmail, datiInvio('conta'), function(res) {
                ripristinaPulsante();
                if (res.total === 0) {
                    alert('Nessun iscritto confermato trovato per questa selezione.');
                    return;
                }
                pnConferma('Stai per scrivere a ' + res.total + (res.total === 1 ? ' persona' : ' persone') + '. Confermi?', avviaInvioMassivo, {pulsante: 'Sì, invia'});
            }, 'json').fail(erroreInvio);
        });

        function avviaInvioMassivo() {
            $('#btnInviaMassiva').prop('disabled', true).html('<i class="fa fa-spinner fa-spin me-1"></i> Preparazione...');
            $('#progressContainer').removeClass('d-none');

            let dati = Object.assign(datiInvio('start'), {
                oggetto: $('input[name="oggetto_email_massiva"]').val(),
                messaggio: $('textarea[name="corpo_email_massiva"]').val()
            });
            $.post(_urlEmail, dati, processBatch, 'json').fail(erroreInvio);
        }

        function processBatch() {
            $.post(_urlEmail, datiInvio('process'), function(res) {
                if(res.status === 'ok') {
                    let perc = res.total ? Math.round((res.sent / res.total) * 100) : 100;
                    $('#progressBar').css('width', perc + '%').text(perc + '%');
                    $('#progressText').text('Invio in corso: ' + res.sent + ' / ' + res.total);
                    
                    if(res.done) {
                        $('#btnInviaMassiva').html('<i class="fa fa-check me-1"></i> Inviate!');
                        alert('Completato! ' + res.sent + ' email inviate con successo.');
                        window.location.reload();
                    } else {
                        processBatch();
                    }
                } else {
                    alert('Errore durante l\'invio: ' + (res.msg || 'Sconosciuto'));
                }
            }, 'json').fail(function(xhr){
                // Si riprova solo se la rete o il server hanno ceduto: un rifiuto (4xx) non cambia insistendo
                if (xhr.status >= 400 && xhr.status < 500) erroreInvio(xhr);
                else setTimeout(processBatch, 2000);
            });
        }
    });
</script>
<?php endif; ?>

<script nonce="<?php echo csp_nonce(); ?>">
document.addEventListener('DOMContentLoaded', function() {
    $('#tabellaIscritti').DataTable({
        paging:  false,
        info:    false,
        searching: false, // la ricerca è quella sopra (filtri): una sola, non due
        language: { url: '<?php echo url_vendor('datatables/1.13.6/i18n/it-IT.json'); ?>' },
        order: [[<?php echo $is_archivio ? 4 : 5; ?>, "desc"]],
        columnDefs: [ { orderable: false, targets: <?php echo $is_archivio ? "5" : "[0, 6]"; ?> } ]
    });

    // --- AUTOCOMPLETE UTENTE REGISTRATO nel modale prenotazione manuale ---
    var cercaTimer = null;
    var cercaInput = document.getElementById('cercaUtenteInput');
    var dropdown   = document.getElementById('cercaUtenteDropdown');
    var infoBox    = document.getElementById('utenteSceltoInfo');
    var infoNome   = document.getElementById('utenteSceltoNome');

    if (!cercaInput) return;

    cercaInput.addEventListener('input', function() {
        clearTimeout(cercaTimer);
        var q = this.value.trim();
        if (q.length < 2) { dropdown.classList.add('d-none'); dropdown.innerHTML = ''; return; }
        cercaTimer = setTimeout(function() {
            fetch('iscritti.php?p_id=<?php echo (int)$filtro_p; ?>&ajax_cerca_utenti=1&q=' + encodeURIComponent(q))
                .then(function(r) { return r.json(); })
                .then(function(data) {
                    dropdown.innerHTML = '';
                    if (!data.length) {
                        dropdown.innerHTML = '<div class="px-3 py-2 text-muted small">Nessun utente trovato</div>';
                        dropdown.classList.remove('d-none');
                        return;
                    }
                    data.forEach(function(u) {
                        var item = document.createElement('div');
                        item.className = 'px-3 py-2 border-bottom';
                        item.style.cursor = 'pointer';
                        item.style.fontSize = '.82rem';
                        item.innerHTML = '<strong>' + u.cognome + ' ' + u.nome + '</strong>'
                            + '<span class="text-muted ms-2">' + u.email + '</span>'
                            + (u.matricola ? '<span class="ms-2 badge ui-bg-viola-sfondo ui-c-viola-testo">' + u.matricola + '</span>' : '');
                        item.addEventListener('mouseenter', function() { this.style.background = '#f0f7ff'; });
                        item.addEventListener('mouseleave', function() { this.style.background = ''; });
                        item.addEventListener('click', function() {
                            document.getElementById('manNome').value      = u.nome;
                            document.getElementById('manCognome').value   = u.cognome;
                            document.getElementById('manEmail').value     = u.email;
                            document.getElementById('manMatricola').value = u.matricola || '';
                            infoNome.textContent = u.cognome + ' ' + u.nome + ' — ' + u.email;
                            infoBox.classList.remove('d-none');
                            dropdown.classList.add('d-none');
                            cercaInput.value = '';
                        });
                        dropdown.appendChild(item);
                    });
                    dropdown.classList.remove('d-none');
                });
        }, 280);
    });

    document.addEventListener('click', function(e) {
        if (!cercaInput.contains(e.target) && !dropdown.contains(e.target)) {
            dropdown.classList.add('d-none');
        }
    });

    var btnSvuota = document.getElementById('btnSvuotaUtente');
    if (btnSvuota) {
        btnSvuota.addEventListener('click', function() {
            document.getElementById('manNome').value      = '';
            document.getElementById('manCognome').value   = '';
            document.getElementById('manEmail').value     = '';
            document.getElementById('manMatricola').value = '';
            infoBox.classList.add('d-none');
        });
    }

    // Reset modale alla chiusura
    document.getElementById('modPrenotazioneManuale').addEventListener('hidden.bs.modal', function() {
        dropdown.classList.add('d-none');
        infoBox.classList.add('d-none');
        cercaInput.value = '';
    });
});
</script>

<style>
/* Misure usate solo in questa pagina */
.ui-h-22 { height: 22px; }
.ui-ws-nowrap { white-space: nowrap; }
.ui-z-5 { z-index: 5; }
</style>
<?php require_once 'admin_footer.php'; ?>
