<?php
// =========================================================================
// Eventi, attestati e sondaggi della persona: prenotazioni in programma e storico con gli attestati, programma FSL, sondaggi, aule e laboratori prenotati.
// Si arriva dal cruscotto (area_personale.php). Autenticazione e dati utente: middleware.php.
// =========================================================================
ini_set('display_errors', 0);
ini_set('log_errors', 1);
error_reporting(E_ALL);

require_once dirname(__DIR__) . '/middleware.php';

// Le finestre di ogni prenotazione (chat e modifica) non stanno nella pagina: si caricano alla prima apertura (?modale=chat-ID oppure mod-ID).
// La pagina si disegna per intero in un buffer e si risponde solo con la finestra chiesta: stessi dati e stessi controlli di sempre.
$modale_richiesta = preg_match('/^(chat|mod)-(\d+)$/', (string)($_GET['modale'] ?? ''), $m_rich) ? $m_rich[0] : '';
$modali_differite = [];
if ($modale_richiesta !== '') ob_start();

// =======================================================================
// AZIONE: ANNULLA UNA PRENOTAZIONE DI AULA, LABORATORIO O SPORTELLO (Calendari e risorse)
// =======================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['annulla_pren_risorsa'])) {
    csrf_verify($_POST['csrf_token'] ?? '');
    $p_ris = prenotazione_risorsa($conn, (int)$_POST['annulla_pren_risorsa']);
    $ok_ris = $p_ris && (int)$p_ris['utente_id'] === (int)$u_id && strtotime($p_ris['inizio']) > time()
              && cambia_stato_prenotazione_risorsa($conn, (int)$p_ris['id'], 'annullata', false);
    if ($ok_ris) flash_set('Prenotazione annullata: lo slot è di nuovo libero.', 'success');
    else flash_set('Non è stato possibile annullare la prenotazione.', 'warning');
    header("Location: miei_eventi.php"); exit;
}

// =======================================================================
// AZIONE: INVIO MESSAGGIO ALLA SEGRETERIA (CHAT)
// =======================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['invia_messaggio_utente'])) {
    csrf_verify($_POST['csrf_token'] ?? '');
    $pr_id = (int)$_POST['prenotazione_id'];
    // La logica sta in src/Iscrizioni/ServizioAreaPersonale: verifica che la prenotazione sia dell'utente, salva e avvisa i gestori
    if (\App\Core\App::get(\App\Iscrizioni\ServizioAreaPersonale::class)->inviaMessaggio($pr_id, $u_id, $u_email_sql, (string)$_POST['corpo_messaggio'])) {
        $m_inv = \App\Iscrizioni\Vista\MessaggiAreaPersonale::messaggioInviato();
        flash_set($m_inv->testo, $m_inv->tipo, $m_inv->htmlExtra);
    }
    header("Location: miei_eventi.php");
    exit;
}

// =======================================================================
// AZIONE: MODIFICA PRENOTAZIONE (SECURE - Prepared Statements + Cambio Turno)
// =======================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['edit_prenotazione_utente'])) {
    csrf_verify($_POST['csrf_token'] ?? '');
    $pr_id = (int)$_POST['prenotazione_id'];
    $nuovo_turno_id = isset($_POST['nuovo_turno_id']) ? (int)$_POST['nuovo_turno_id'] : 0;

    $nome = trim($_POST['nome'] ?? '');
    $cognome = trim($_POST['cognome'] ?? '');
    $email = strtolower(trim($_POST['email'] ?? ''));
    $matricola = trim($_POST['matricola'] ?? '');

    // La logica sta in src/Iscrizioni/ServizioAreaPersonale: transazione con blocco anti-overbooking sul turno di destinazione
    $m_mod = \App\Core\App::get(\App\Iscrizioni\ServizioAreaPersonale::class)
        ->modifica($pr_id, $u_id, $u_email_sql, $nuovo_turno_id, $nome, $cognome, $email, $matricola, $_POST, url_base_sito());
    flash_set($m_mod->testo, $m_mod->tipo, $m_mod->htmlExtra);
    header("Location: miei_eventi.php");
    exit;
}

// =======================================================================
// AZIONE: CANCELLAZIONE PRENOTAZIONE
// =======================================================================
if (isset($_GET['cancella_prenotazione'])) {
    csrf_verify($_GET['csrf'] ?? '');
    $pr_id = (int)$_GET['cancella_prenotazione'];

    // La riga resta nel DB come «annullata»; email alla persona e ai gestori, il posto passa al primo in coda
    $m_ann = \App\Core\App::get(\App\Iscrizioni\ServizioAreaPersonale::class)
        ->annulla($pr_id, $u_id, $u_email_sql, url_base_sito());
    flash_set($m_ann->testo, $m_ann->tipo, $m_ann->htmlExtra);
    header("Location: miei_eventi.php");
    exit;
}

// =======================================================================
// AZIONE: CONFERMA / RINUNCIA POSTO LIBERATO DALLA LISTA D'ATTESA
// Il link nell'email (promuovi_lista_attesa) apre solo il riquadro di scelta;
// la conferma vera e propria avviene via POST con CSRF.
// =======================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['conferma_posto_ok']) || isset($_POST['rinuncia_posto']))) {
    csrf_verify($_POST['csrf_token'] ?? '');
    $pr_id    = (int)($_POST['pr_id'] ?? 0);
    $conferma = isset($_POST['conferma_posto_ok']);

    // Controllo dell'offerta in transazione con la riga bloccata (src/Iscrizioni/ServizioAreaPersonale)
    $m_pos = \App\Core\App::get(\App\Iscrizioni\ServizioAreaPersonale::class)->rispondiAlPosto($pr_id, $u_id, $u_email_sql, $conferma);
    flash_set($m_pos->testo, $m_pos->tipo, $m_pos->htmlExtra);
    header("Location: miei_eventi.php");
    exit;
}

$box_conferma_posto = null;
if (isset($_GET['conferma_posto'])) {
    $r_off = \App\Core\App::get(\App\Iscrizioni\ServizioAreaPersonale::class)->riquadroOfferta((int)$_GET['conferma_posto'], $u_id, $u_email_sql);
    $box_conferma_posto = $r_off['riquadro'];
    if ($r_off['messaggio'] !== null) flash_set($r_off['messaggio']->testo, $r_off['messaggio']->tipo, $r_off['messaggio']->htmlExtra);
}

// =======================================================================
// ESTRAZIONE DATI PRENOTAZIONI DELL'UTENTE E TURNI ALTERNATIVI
// =======================================================================

// Pulsanti attestato / elenco studenti di una prenotazione (card dell'Area personale).
// Prenotazioni di classe (progetti per le scuole, eventi con attestati per gli studenti): elenco studenti
// + attestati della classe (dopo l'invio). Eventi: attestato dopo il check-in. Progetti generici: a progetto concluso.
function pulsanti_attestato_pr($conn, array $pr): string {
    $st = $pr['stato'] ?? 'confermata';
    $confermata = in_array($st, ['confermata', 'confermato', 'confirmed'], true);
    $code = urlencode($pr['codice_prenotazione']);
    $btn_att = fn($label) => '<a href="stampa_attestato.php?code=' . $code . '" target="_blank" class="btn btn-success btn-sm fw-bold ui-bg-successo-solido ui-bd-none"><i class="fa fa-graduation-cap me-1"></i>' . $label . '</a>';
    // Attività FSL: elenco degli studenti e autorizzazione della scuola da consegnare prima dell'inizio (anche in attesa della convenzione)
    $docs = \App\Core\App::get(\App\Fsl\ServizioDocumentiClasse::class);
    if ($docs->consegnaAperta($pr)) {
        $s = $docs->stato($pr);
        $mancano = array_filter([!$s['elenco'] ? 'elenco' : '', !$s['autorizzazione'] ? 'autorizzazione' : '']);
        $out = '<a href="elenco_studenti.php?code=' . $code . '" class="btn btn-sm fw-bold ' . ($s['completi'] ? 'btn-outline-success' : 'btn-warning') . '"><i class="fa fa-paperclip me-1"></i>'
             . ($s['completi'] ? 'Elenco studenti (' . $s['studenti'] . ') e autorizzazione' : 'Carica ' . implode(' e ', $mancano)) . '</a>';
        if (!$s['completi'] && $s['scadenza'] !== null) $out .= ' <span class="small fw-semibold ' . ($s['scaduti'] ? 'text-danger' : 'text-secondary') . '">entro il ' . date('d/m/Y', strtotime($s['scadenza'])) . '</span>';
        if ((int)($pr['attestati'] ?? 0) === 1 && !empty($pr['attestato_inviato'])) $out .= ' <a href="attestati_gruppo.php?code=' . $code . '" target="_blank" class="btn btn-success btn-sm fw-bold ui-bg-successo-solido ui-bd-none"><i class="fa fa-graduation-cap me-1"></i>Attestati degli studenti</a>';
        return $out;
    }
    $di_classe = attestati_di_classe($pr);
    if (($pr['evento_tipo'] ?? '') !== 'progetto' && !$di_classe) {
        // Evento che non rilascia attestati (interruttore spento sull'evento): nessun pulsante
        return ((int)$pr['presente'] === 1 && $confermata && (int)($pr['rilascia_attestato'] ?? 1) === 1) ? $btn_att('Attestato') : '';
    }
    if ((int)($pr['attestati'] ?? 0) !== 1 || !$confermata) return '';
    if ($di_classe) {
        $n = \App\Core\App::get(\App\Eventi\ProgettoRepository::class)->contaStudenti((int)$pr['id']);
        $out = '<a href="elenco_studenti.php?code=' . $code . '" class="btn btn-outline-success btn-sm fw-bold"><i class="fa fa-list-ol me-1"></i>Elenco studenti (' . $n . ')</a>';
        if (!empty($pr['attestato_inviato'])) $out .= ' <a href="attestati_gruppo.php?code=' . $code . '" target="_blank" class="btn btn-success btn-sm fw-bold ui-bg-successo-solido ui-bd-none"><i class="fa fa-graduation-cap me-1"></i>Attestati degli studenti</a>';
        return $out;
    }
    $concluso = empty($pr['progetto_fine']) || $pr['progetto_fine'] < date('Y-m-d');
    return ((int)$pr['presente'] === 1 && $concluso) ? $btn_att('Attestato') : '';
}
// Prenotazioni attive (con i turni alternativi a cui passare) e passate: tre query in tutto, qualunque sia lo storico
// (src/Iscrizioni/ServizioAreaPersonale)
$lista_pr = \App\Core\App::get(\App\Iscrizioni\ServizioAreaPersonale::class)->prenotazioni($u_id, $u_email_sql);
$prenotazioni_attive = $lista_pr['attive'];
$prenotazioni_passate = $lista_pr['passate'];

// Posizione in lista d'attesa ("Sei 3° in lista") per le prenotazioni in coda
$pos_attesa = get_posizioni_lista_attesa($conn, array_column(
    array_filter($prenotazioni_attive, fn($p) => ($p['stato'] ?? '') === 'in_attesa'), 'id'));

// RECUPERO TUTTI I MESSAGGI PER LE PRENOTAZIONI DELL'UTENTE
$all_pr_ids     = array_merge(array_column($prenotazioni_attive, 'id'), array_column($prenotazioni_passate, 'id'));
$messaggi_per_pr = get_messaggi_per_prenotazioni($conn, $all_pr_ids);

// Programma FSL: attività scelte e non ancora prenotate, e documenti (Allegato A, Convenzione) delle prenotazioni FSL già fatte
$fsl_documenti = []; $fsl_programma = 0; $fsl_in_programma = []; $fsl_scuole = [];
try {
    $fsl_documenti = \App\Core\App::per($conn)->get(\App\Fsl\ServizioConvenzioneOnline::class)->dellePrenotazioni(array_merge($prenotazioni_attive, $prenotazioni_passate), (int)($u_id ?? 0), \App\Auth\UtenteRepository::emailVerificata($user_info ?? null));
    $fsl_programma = \App\Core\App::get(\App\Fsl\ServizioProgrammaFsl::class)->conta();
    if ($fsl_programma) $fsl_in_programma = \App\Core\App::get(\App\Fsl\ServizioProgrammaFsl::class)->elenco();
    // Convenzioni (anche scadute) e Allegato A delle scuole a cui sono collegato: li vedono tutti i docenti della scuola
    $fsl_scuole = \App\Core\App::per($conn)->get(\App\Fsl\ServizioDocumentiScuola::class)->perUtente((int)$u_id, $u_email_sql);
} catch (\Throwable $e_fsl) { error_log('[Area personale] programma FSL non disponibile: ' . $e_fsl->getMessage()); }

// Stats rapide per l'header
$all_pr_merged = array_merge($prenotazioni_attive, $prenotazioni_passate);
$stat_presenze  = 0;
$stat_attestati = 0;
foreach ($all_pr_merged as $pr_s) {
    if ((int)($pr_s['presente'] ?? 0) === 1) {
        $stat_presenze++;
        if (in_array($pr_s['stato'] ?? '', ['confermata','confermato','confirmed'])) $stat_attestati++;
    }
}

function countdown_to($data_turno, $orario_inizio) {
    if (empty($data_turno)) return null;
    $diff = strtotime($data_turno . ' ' . $orario_inizio) - time();
    if ($diff <= 0) return null;
    if ($diff < 3600)  return ['label' => 'Tra ' . max(1, round($diff / 60)) . ' min', 'cls' => 'danger'];
    if ($diff < 86400) return ['label' => 'Tra ' . round($diff / 3600) . ' ore', 'cls' => 'warning'];
    $d = (int)round($diff / 86400);
    if ($d === 1)     return ['label' => 'Domani', 'cls' => 'info'];
    if ($d <= 14)     return ['label' => 'Tra ' . $d . ' giorni', 'cls' => 'primary'];
    return null;
}


// Aule, laboratori e appuntamenti prenotati (aree Calendari e risorse)
$mie_risorse = \App\Core\App::get(\App\Iscrizioni\AreaPersonaleRepository::class)->risorsePrenotate((int)$u_id);
// «Le mie richieste» ai laboratori a campioni (le aperte per prime), nella stessa scheda: ognuna porta alla sua scheda (stato, stima, messaggi)
$mie_richieste = \App\Core\App::get(\App\Risorse\ServizioRichieste::class)->leMie((int)$u_id);
$n_ric_aperte = count(array_filter($mie_richieste, fn($q) => !\App\Risorse\StatiRichiesta::eFinale((string)$q['stato'])));

$page_cfg['titolo'] = 'Eventi, attestati e sondaggi';
require_once 'header.php';
echo ui_tema_script();
?>

<style>
    .custom-tabs .nav-link { color: #475569; transition: all 0.2s ease; }
    .custom-tabs .nav-link:hover { color: #0d6efd; background-color: #f8f9fa; }
    .custom-tabs .nav-link.active { background-color: #0d6efd !important; color: #ffffff !important; }
    .countdown-badge { font-size: 0.7rem; font-weight: 600; padding: 3px 10px; border-radius: 20px; letter-spacing: .02em; }
    .card-evento-attivo { border-radius: 12px; border: none; border-left: 5px solid #dee2e6; }
    .card-evento-passato { border-radius: 12px; border: none; border-left: 5px solid #dee2e6; opacity: .92; }
    .azioni-desktop { display: flex; gap: 6px; flex-wrap: wrap; justify-content: flex-end; }
    @media (max-width: 575px) { .azioni-desktop { justify-content: flex-start; } }
    .presenza-grande { padding: 8px 14px; border-radius: 10px; font-weight: 600; font-size: .9rem; display: inline-flex; align-items: center; gap: 6px; }
</style>

<div class="container my-4 ui-maxw-900">
    <div class="d-flex flex-wrap align-items-start justify-content-between gap-2">
        <?php echo ui_intestazione('Eventi, attestati e sondaggi'); ?>
        <div class="d-print-none"><?php echo ui_tema_pulsante(); ?></div>
    </div>

    <?php echo flash_html() . ui_prossima_cosa(); ?>

    <?php if ($box_conferma_posto): $bc = $box_conferma_posto; ?>
        <div class="card border-0 shadow my-4 ui-r-10" style="border-left: 6px solid #198754 !important;">
            <div class="card-body p-4">
                <h4 class="fw-bold text-success mb-2"><i class="fa fa-bell me-2"></i>Si è liberato un posto per te!</h4>
                <p class="mb-1 fs-5 fw-bold text-dark"><?php echo htmlspecialchars($bc['evento_titolo']); ?></p>
                <p class="mb-2 text-secondary fw-semibold">
                    <i class="fa fa-calendar-day me-1"></i><?php echo htmlspecialchars(etichetta_turno($bc)); ?>
                    <?php if (!empty($bc['luogo'])): ?> · <i class="fa fa-map-marker-alt me-1"></i><?php echo htmlspecialchars($bc['luogo']); ?><?php endif; ?>
                    <?php if ((int)$bc['num_posti'] > 1): ?> · <?php echo (int)$bc['num_posti']; ?> posti<?php endif; ?>
                </p>
                <?php if (!empty($bc['scadenza_conferma'])): ?>
                    <div class="alert alert-warning py-2 small fw-bold mb-3"><i class="fa fa-hourglass-half me-1"></i> Conferma entro il <?php echo date('d/m/Y \a\l\l\e H:i', strtotime($bc['scadenza_conferma'])); ?>, altrimenti il posto passerà al prossimo in lista.</div>
                <?php endif; ?>
                <form method="POST" action="miei_eventi.php" class="d-flex flex-wrap gap-2">
                    <?php csrf_field(); ?>
                    <input type="hidden" name="pr_id" value="<?php echo (int)$bc['id']; ?>">
                    <button type="submit" name="conferma_posto_ok" value="1" class="btn btn-success fw-bold px-4"><i class="fa fa-check me-1"></i>Conferma il mio posto</button>
                    <button type="submit" name="rinuncia_posto" value="1" class="btn btn-outline-secondary fw-bold" data-conferma="Rinunci al posto? Verrà assegnato al prossimo in lista d'attesa."><i class="fa fa-times me-1"></i>Rinuncio</button>
                </form>
            </div>
        </div>
    <?php endif; ?>

    <!-- NUMERI E SCANNER: solo nella parte degli eventi -->
    <div class="ui-numeri">
        <div class="ui-numero"><div class="val"><?php echo count($prenotazioni_attive); ?></div><div class="lbl">Prossimi</div></div>
        <div class="ui-numero"><div class="val"><?php echo $stat_presenze; ?></div><div class="lbl">Presenze</div></div>
        <div class="ui-numero"><div class="val"><?php echo $stat_attestati; ?></div><div class="lbl">Attestati</div></div>
        <a href="scanner_studente.php" class="ui-numero text-decoration-none d-flex flex-column justify-content-center ui-bg-rosso ui-bc-rosso" style="flex-basis:220px; color:#fff;">
            <span class="fw-bold"><i class="fa fa-camera me-2" aria-hidden="true"></i>Registra presenza</span>
            <span class="small" style="opacity:.85;">Inquadra il QR Code in aula</span>
        </a>
    </div>

    <ul class="nav nav-pills nav-fill gap-2 p-1 bg-light rounded-pill border mb-4 shadow-sm custom-tabs" id="pills-tab" role="tablist">
        <li class="nav-item" role="presentation">
            <button class="nav-link active rounded-pill fw-bold" id="pills-attive-tab" data-bs-toggle="pill" data-bs-target="#pills-attive" type="button" role="tab">
                <i class="fa fa-calendar-check me-1"></i> Prossimi Eventi (<?php echo count($prenotazioni_attive); ?>)
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link rounded-pill fw-bold" id="pills-passate-tab" data-bs-toggle="pill" data-bs-target="#pills-passate" type="button" role="tab">
                <i class="fa fa-history me-1"></i> Storico & Attestati (<?php echo count($prenotazioni_passate); ?>)
            </button>
        </li>
        <?php if ($fsl_documenti || $fsl_programma || $fsl_scuole): ?>
        <li class="nav-item" role="presentation">
            <button class="nav-link rounded-pill fw-bold" id="pills-fsl-tab" data-bs-toggle="pill" data-bs-target="#pills-fsl" type="button" role="tab">
                <i class="fa fa-clipboard-list me-1"></i> Programma FSL<?php echo $fsl_programma ? ' (' . $fsl_programma . ')' : ''; ?>
            </button>
        </li>
        <?php endif; ?>
        <li class="nav-item" role="presentation">
            <button class="nav-link rounded-pill fw-bold" id="pills-sondaggi-tab" data-bs-toggle="pill" data-bs-target="#pills-sondaggi" type="button" role="tab">
                <i class="fa fa-poll me-1"></i> Sondaggi
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link rounded-pill fw-bold" id="pills-aule-tab" data-bs-toggle="pill" data-bs-target="#pills-aule" type="button" role="tab">
                <i class="fa fa-door-open me-1"></i> Aule e appuntamenti (<?php echo count($mie_risorse) + $n_ric_aperte; ?>)
            </button>
        </li>
    </ul>

    <div class="tab-content" id="pills-tabContent">
        
        <!-- TAB 1: PRENOTAZIONI ATTIVE -->
        <div class="tab-pane fade show active" id="pills-attive" role="tabpanel" tabindex="0">
            <?php if (empty($prenotazioni_attive)): ?>
                <?php echo ui_vuoto('fa-ticket-alt', 'Nessuna prenotazione futura', 'Non hai ancora prenotato eventi imminenti. Guarda i prossimi appuntamenti nella home.', 'index.php', 'Sfoglia gli eventi', '#0d6efd'); ?>
            <?php else: ?>
                <div class="d-flex flex-column gap-3">
                    <?php foreach ($prenotazioni_attive as $pr): ?>
                        <?php
                            $col_p   = colore_valido($pr['colore_primario'] ?? '', '#0056B3');
                            $st      = $pr['stato'];
                            $cd      = countdown_to($pr['data_turno'], $pr['orario_inizio']);
                            $unread  = 0;
                            if (isset($messaggi_per_pr[$pr['id']])) {
                                foreach ($messaggi_per_pr[$pr['id']] as $m) {
                                    if ($m['mittente_tipo'] === 'admin' && $m['letto'] == 0) $unread++;
                                }
                            }
                            $href_annulla = '?cancella_prenotazione=' . $pr['id'] . '&csrf=' . urlencode(csrf_token());
                        ?>
                        <div class="card card-evento-attivo shadow-sm mb-1" style="border-left-color:<?php echo $col_p; ?>;">
                            <div class="card-body p-3 p-md-4">
                                <!-- TOP ROW: titolo + countdown -->
                                <div class="d-flex align-items-start justify-content-between gap-2 mb-2 flex-wrap">
                                    <div class="d-flex align-items-center gap-2">
                                        <?php if (!empty($pr['locandina_path'])): ?>
                                            <img src="<?php echo htmlspecialchars($pr['locandina_path']); ?>" alt="" class="rounded d-none d-sm-block flex-shrink-0 ui-w-48 ui-h-48 ui-of-cover">
                                        <?php endif; ?>
                                        <div>
                                            <h5 class="fw-bold m-0 mb-1" style="color:<?php echo $col_p; ?>;"><?php echo htmlspecialchars($pr['evento_titolo']); ?></h5>
                                            <div class="small text-muted fw-bold text-uppercase"><i class="fa fa-layer-group me-1"></i><?php echo htmlspecialchars($pr['pagina_titolo']); ?></div>
                                        </div>
                                    </div>
                                    <?php if ($cd): ?>
                                        <span class="countdown-badge bg-<?php echo $cd['cls']; ?> <?php echo $cd['cls'] === 'warning' ? 'text-dark' : 'text-white'; ?> flex-shrink-0">
                                            <i class="fa fa-clock me-1"></i><?php echo $cd['label']; ?>
                                        </span>
                                    <?php endif; ?>
                                </div>

                                <!-- META INFO -->
                                <div class="d-flex flex-wrap gap-3 small fw-semibold text-secondary bg-light p-2 rounded mb-3">
                                    <?php if (!empty($pr['nome_turno'])): ?><span><i class="fa fa-tag text-secondary me-1"></i><?php echo htmlspecialchars($pr['nome_turno']); ?></span><?php endif; ?>
                                    <?php if (!empty($pr['data_turno'])): ?><span><i class="fa fa-calendar-day text-danger me-1"></i><?php echo date('d/m/Y', strtotime($pr['data_turno'])); ?></span><?php endif; ?>
                                    <?php if (!empty($pr['orario_inizio'])): ?><span><i class="fa fa-clock text-primary me-1"></i><?php echo substr($pr['orario_inizio'], 0, 5); ?></span><?php endif; ?>
                                    <?php if (!empty($pr['evento_luogo'])): ?><span><i class="fa fa-map-marker-alt text-success me-1"></i><?php echo htmlspecialchars($pr['evento_luogo']); ?></span><?php endif; ?>
                                    <?php if ((int)($pr['richiede_prenotazione'] ?? 1) === 0): ?>
                                    <span><i class="fa fa-check text-success me-1"></i>Presenza registrata</span>
                                    <?php else: ?>
                                    <span><i class="fa fa-hashtag text-secondary me-1"></i>Ticket: <strong class="text-dark font-monospace"><?php echo $pr['codice_prenotazione']; ?></strong></span>
                                    <?php endif; ?>
                                    <?php $bloccata_pr = annullamento_scaduto($pr) && $st !== 'in_attesa';
                                          if (!empty($pr['annullabile_fino']) && !in_array($st, ['annullata', 'rifiutata'], true)): ?>
                                        <span class="<?php echo $bloccata_pr ? 'text-danger' : ''; ?>"><i class="fa <?php echo $bloccata_pr ? 'fa-lock' : 'fa-rotate-left'; ?> me-1"></i><?php echo $bloccata_pr ? 'Non più annullabile' : 'Annullabile fino al ' . date('d/m/Y H:i', strtotime($pr['annullabile_fino'])); ?></span>
                                    <?php endif; ?>
                                </div>

                                <!-- STATO + AZIONI -->
                                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
                                    <div>
                                        <?php
                                        if ($st === 'in_attesa') {
                                            echo ui_stato('attesa', 'Lista d\'Attesa', 'fa-clock');
                                            if (isset($pos_attesa[(int)$pr['id']])) {
                                                $pa = $pos_attesa[(int)$pr['id']];
                                                echo ' <span class="badge bg-light text-dark border px-3 py-2" title="Persone in lista d\'attesa per questo turno: ' . $pa['totale'] . '">'
                                                   . ($pa['posizione'] === 1 ? 'Sei il prossimo in lista!' : 'Sei ' . $pa['posizione'] . '° in lista')
                                                   . ' <span class="fw-normal text-muted">su ' . $pa['totale'] . '</span></span>';
                                            }
                                        }
                                        elseif ($st === 'richiesta_conferma') echo ui_stato('azione', 'Posto disponibile', 'fa-bell') . ' <a href="miei_eventi.php?conferma_posto=' . (int)$pr['id'] . '" class="btn btn-success btn-sm fw-bold ms-1"><i class="fa fa-check me-1"></i>Conferma ora</a>';
                                        elseif ($st === 'da_approvare' && ($pr['convenzione'] ?? '') === 'no') echo ui_stato('attesa', 'In attesa della convenzione', 'fa-file-signature');
                                        elseif ($st === 'da_approvare') echo ui_stato('attesa', 'In Valutazione', 'fa-hourglass-half');
                                        elseif ($st === 'rifiutata')  echo ui_stato('neutro', 'Rifiutata', 'fa-times');
                                        elseif ($st === 'annullata')  echo ui_stato('neutro', 'Annullata', 'fa-ban');
                                        else                          echo ui_stato('ok', 'Confermata', 'fa-check-circle');
                                        ?>
                                    </div>
                                    <div class="azioni-desktop">
                                        <button type="button" class="btn btn-outline-secondary btn-sm fw-bold" data-modale="chat-<?php echo $pr['id']; ?>">
                                            <i class="fa fa-comments me-1"></i>Assistenza<?php if ($unread > 0): ?> <span class="badge bg-danger"><?php echo $unread; ?></span><?php endif; ?>
                                        </button>
                                        <?php if ($st !== 'rifiutata'): ?>
                                        <a href="stampa_ricevuta.php?code=<?php echo urlencode($pr['codice_prenotazione']); ?>" target="_blank" class="btn btn-outline-dark btn-sm fw-bold">
                                            <i class="fa fa-file-pdf me-1"></i>Ricevuta&nbsp;/&nbsp;QR
                                        </a>
                                        <?php endif; ?>
                                        <?php echo pulsanti_attestato_pr($conn, $pr); ?>
                                        <?php if ($st !== 'annullata' && $st !== 'rifiutata'): ?>
                                        <button type="button" class="btn btn-sm fw-bold text-white" style="background:<?php echo $col_p; ?>;border:none;" data-modale="mod-<?php echo $pr['id']; ?>">
                                            <i class="fa fa-edit me-1"></i>Modifica
                                        </button>
                                        <?php if (!$bloccata_pr): ?>
                                        <button type="button" class="btn btn-outline-danger btn-sm fw-bold"
                                            data-href="<?php echo htmlspecialchars($href_annulla); ?>"
                                            data-titolo="<?php echo htmlspecialchars($pr['evento_titolo']); ?>"
                                            data-on-click="apriFinestraAnnulla" data-args='["@this"]'>
                                            <i class="fa fa-times me-1"></i>Annulla
                                        </button>
                                        <?php endif; ?>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- MODALE CHAT STUDENTE -->
                        <?php ob_start(); ?>
                        <div class="modal fade" id="modChatStudente<?php echo $pr['id']; ?>" tabindex="-1">
                            <div class="modal-dialog modal-lg">
                                <div class="modal-content shadow-lg border-0">
                                    <div class="modal-header py-3 bg-secondary text-white">
                                        <h6 class="modal-title fw-bold"><i class="fa fa-comments me-2"></i> Assistenza Segreteria - <?php echo htmlspecialchars($pr['evento_titolo']); ?></h6>
                                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                                    </div>
                                    <div class="modal-body p-0 bg-light text-start">
                                        <div class="p-4 ui-maxh-400 ui-ovy-auto ui-bg-sfondo-lieve">
                                            <?php 
                                            $chat_msgs = $messaggi_per_pr[$pr['id']] ?? [];
                                            if(empty($chat_msgs)): 
                                            ?>
                                                <div class="text-center text-muted my-4 small">
                                                    <i class="fa fa-comment-slash fs-3 mb-2 opacity-50 d-block"></i>
                                                    Hai bisogno di informazioni su questo evento? Invia un messaggio alla segreteria.
                                                </div>
                                            <?php else: ?>
                                                <?php foreach($chat_msgs as $msg): ?>
                                                    <?php if($msg['mittente_tipo'] === 'utente'): ?>
                                                        <div class="d-flex justify-content-end mb-3">
                                                            <div class="ui-maxw-80p">
                                                                <div class="small text-muted text-end mb-1 ui-fs-80">Tu - <?php echo date('d/m/Y H:i', strtotime($msg['data_invio'])); ?></div>
                                                                <div class="p-2 rounded-3 text-dark shadow-sm bg-white border" style="border-bottom-right-radius: 0 !important;">
                                                                    <?php echo nl2br(htmlspecialchars($msg['messaggio'])); ?>
                                                                </div>
                                                            </div>
                                                        </div>
                                                    <?php else: ?>
                                                        <div class="d-flex justify-content-start mb-3">
                                                            <div class="ui-maxw-80p">
                                                                <div class="small text-muted mb-1 ui-fs-80">Segreteria - <?php echo date('d/m/Y H:i', strtotime($msg['data_invio'])); ?></div>
                                                                <?php $col_bolla = colore_valido($pr['colore_primario'] ?? '', '#B80000'); ?><div class="p-2 rounded-3 shadow-sm" style="background-color: <?php echo $col_bolla; ?>; color: <?php echo colore_testo_su($col_bolla); ?>; border-bottom-left-radius: 0 !important;">
                                                                    <?php echo strip_tags($msg['messaggio'], '<b><strong><i><em><u><br><p><ul><ol><li><span>'); ?>
                                                                </div>
                                                            </div>
                                                        </div>
                                                    <?php endif; ?>
                                                <?php endforeach; ?>
                                            <?php endif; ?>
                                        </div>
                                        
                                        <form method="POST" class="border-top p-3 bg-white">
                                            <?php csrf_field(); ?>
                                            <input type="hidden" name="prenotazione_id" value="<?php echo $pr['id']; ?>">
                                            <label class="form-label small fw-bold text-primary">Invia un messaggio</label>
                                            <textarea aria-label="Invia un messaggio" name="corpo_messaggio" class="form-control" rows="3" placeholder="Scrivi qui la tua richiesta..." required></textarea>
                                            <div class="text-end mt-3">
                                                <button type="submit" name="invia_messaggio_utente" class="btn btn-primary fw-bold px-4 shadow-sm"><i class="fa fa-paper-plane me-1"></i> Invia</button>
                                            </div>
                                        </form>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <?php $modali_differite['chat-' . $pr['id']] = ob_get_clean(); ?>

                        <!-- MODALE MODIFICA UTENTE -->
                        <?php ob_start(); ?>
                        <div class="modal fade" id="modEditUser<?php echo $pr['id']; ?>" tabindex="-1">
                            <div class="modal-dialog modal-dialog-centered modal-lg">
                                <div class="modal-content shadow-lg border-0 ui-r-12">
                                    <form method="POST">
                                        <?php csrf_field(); ?>
                                        <input type="hidden" name="prenotazione_id" value="<?php echo $pr['id']; ?>">
                                        <input type="hidden" name="edit_prenotazione_utente" value="1">
                                        <div class="modal-header py-3 text-white" style="background-color: <?php echo $col_p; ?>; border-radius: 12px 12px 0 0;">
                                            <h6 class="modal-title fw-bold m-0"><i class="fa fa-edit me-2"></i> Modifica Prenotazione: <?php echo htmlspecialchars($pr['evento_titolo']); ?></h6>
                                            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                                        </div>
                                        <div class="modal-body text-start p-4">
                                            
                                            <div class="mb-4 p-3 border rounded shadow-sm bg-light">
                                                <label class="form-label small fw-bold text-dark"><i class="fa fa-exchange-alt me-1"></i> Modifica Orario / Turno (Opzionale)</label>
                                                <?php if ($bloccata_pr): ?><div class="small text-danger fw-semibold mb-2"><i class="fa fa-lock me-1"></i>Il termine per cambiare turno è scaduto: puoi modificare solo i dati.</div><?php endif; ?>
                                                <select aria-label="Nuovo turno id" name="nuovo_turno_id" class="form-select border-primary fw-bold" <?php echo $bloccata_pr ? 'disabled' : ''; ?>>
                                                    <?php
                                                    foreach ($pr['turni_alternativi'] as $ta) {
                                                        $sel = ($ta['id'] == $pr['turno_id']) ? 'selected' : '';
                                                        $lbl_ta = htmlspecialchars(etichetta_turno($ta));

                                                        if ($ta['id'] == $pr['turno_id']) {
                                                            echo "<option value='{$ta['id']}' selected>📅 $lbl_ta — [Il tuo turno attuale]</option>";
                                                        } elseif (!$ta['is_closed']) {
                                                            if ($ta['posti_liberi'] >= $pr['num_posti']) {
                                                                echo "<option value='{$ta['id']}'>📅 $lbl_ta — ✅ Disponibile ({$ta['posti_liberi']} posti)</option>";
                                                            } else {
                                                                echo "<option value='{$ta['id']}'>📅 $lbl_ta — ⏳ Esaurito (Finirai in Lista d'Attesa)</option>";
                                                            }
                                                        }
                                                    }
                                                    ?>
                                                </select>
                                            </div>

                                            <div class="row g-3 mb-3">
                                                <div class="col-md-6"><label class="form-label small fw-bold">Nome</label><input aria-label="Nome" type="text" name="nome" class="form-control" value="<?php echo htmlspecialchars($pr['nome']); ?>" required></div>
                                                <div class="col-md-6"><label class="form-label small fw-bold">Cognome</label><input aria-label="Cognome" type="text" name="cognome" class="form-control" value="<?php echo htmlspecialchars($pr['cognome']); ?>" required></div>
                                                <div class="col-md-6"><label class="form-label small fw-bold">Email</label><input aria-label="Email" type="email" name="email" class="form-control" value="<?php echo htmlspecialchars($pr['email']); ?>" required></div>
                                                <div class="col-md-6"><label class="form-label small fw-bold">Matricola</label><input aria-label="Matricola" type="text" name="matricola" class="form-control" value="<?php echo htmlspecialchars($pr['matricola'] ?? ''); ?>"></div>
                                            </div>
                                            
                                            <?php 
                                                $json_c = json_decode($pr['dati_custom_json'] ?? '', true) ?: [];
                                                $campi_pr = \App\Core\App::get(\App\Iscrizioni\ServizioAreaPersonale::class)->campiModulo((int)$pr['p_id'], (int)$pr['evento_id']);
                                                if ($campi_pr):
                                            ?>
                                                <div class="border-top pt-3 mt-4">
                                                    <h6 class="fw-bold text-primary mb-3"><i class="fa fa-list-check me-1"></i> Le tue risposte aggiuntive:</h6>
                                                    <div class="row g-3">
                                                    <?php foreach ($campi_pr as $cf):
                                                        if (!campo_form_visibile($cf, ($pr['evento_tipo'] ?? '') === 'progetto', ['per_scuole' => $pr['per_scuole'] ?? 1, 'attestati' => $pr['attestati'] ?? 0])) continue;
                                                        if ($cf['nome_campo'] === CAMPO_PARTECIPANTI) $cf['etichetta'] = 'Numero di studenti partecipanti'; ?>
                                                        <?php 
                                                            $input_name = htmlspecialchars($cf['nome_campo']);
                                                            $val_c = $json_c[$input_name] ?? '';
                                                        ?>
                                                        <div class="col-md-6">
                                                            <label class="form-label small fw-bold mb-1"><?php echo htmlspecialchars($cf['etichetta']); ?></label>
                                                            <?php if (strpos($val_c, 'uploads/allegati_prenotazioni/') !== false): ?>
                                                                <div class="p-2 border rounded bg-light text-muted small">
                                                                    <i class="fa fa-file-pdf text-danger me-1"></i>
                                                                    <?php foreach (\App\Iscrizioni\Allegati::percorsi((string)$val_c) as $i_all => $p_all): ?>
                                                                        <a href="<?php echo htmlspecialchars(\App\Iscrizioni\Allegati::indirizzo($p_all)); ?>" target="_blank" rel="noopener" class="fw-bold me-2">Allegato <?php echo $i_all + 1; ?></a>
                                                                    <?php endforeach; ?>
                                                                    Impossibile modificarlo da qui. Se occorre cambiarlo, contatta la segreteria.
                                                                </div>
                                                            <?php elseif ($cf['tipo_campo'] === 'corso_studio'): ?>
                                                                <?php echo html_campo_corso($conn, $cf['nome_campo'], (string)$val_c, '', 'form-select'); ?>
                                                            <?php elseif ($cf['tipo_campo'] === 'scuola'): ?>
                                                                <?php echo html_campo_scuola($cf['nome_campo'], (string)$val_c, (string)($pr['scuola_codice'] ?? ''), '', 'form-control'); ?>
                                                            <?php else: ?>
                                                                <input type="text" aria-label="<?php echo htmlspecialchars($cf['etichetta']); ?>" name="custom_<?php echo $input_name; ?>" class="form-control" value="<?php echo htmlspecialchars($val_c); ?>">
                                                            <?php endif; ?>
                                                        </div>
                                                    <?php endforeach; ?>
                                                    </div>
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                        <div class="modal-footer py-2 bg-light border-top-0" style="border-radius: 0 0 12px 12px;">
                                            <button type="button" class="btn btn-secondary fw-bold px-4" data-bs-dismiss="modal">Chiudi</button>
                                            <button type="submit" class="btn btn-primary fw-bold px-4 shadow-sm" style="background-color: <?php echo $col_p; ?>; border:none;" data-conferma="Sei sicuro di voler salvare queste modifiche?"><i class="fa fa-save me-1"></i> Salva Modifiche</button>
                                        </div>
                                    </form>
                                </div>
                            </div>
                        </div>
                        <?php $modali_differite['mod-' . $pr['id']] = ob_get_clean(); ?>

                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <!-- TAB 2: STORICO E ATTESTATI -->
        <div class="tab-pane fade" id="pills-passate" role="tabpanel" tabindex="0">
            <?php if (empty($prenotazioni_passate)): ?>
                <?php echo ui_vuoto('fa-history', 'Nessun evento passato', 'Qui compariranno gli eventi a cui hai partecipato, con presenze e attestati.', 'index.php', 'Vai agli eventi', '#7c3aed'); ?>
            <?php else: ?>
                <div class="d-flex flex-column gap-3">
                    <?php foreach ($prenotazioni_passate as $pr): ?>
                        <?php
                            $st      = empty($pr['stato']) ? 'confermata' : $pr['stato'];
                            $presente = (int)($pr['presente'] ?? 0);
                            $col_p   = $presente === 1 ? '#198754' : '#6c757d';
                            $unread  = 0;
                            if (isset($messaggi_per_pr[$pr['id']])) {
                                foreach ($messaggi_per_pr[$pr['id']] as $m) {
                                    if ($m['mittente_tipo'] === 'admin' && $m['letto'] == 0) $unread++;
                                }
                            }
                        ?>
                        <div class="card card-evento-passato shadow-sm" style="border-left-color:<?php echo $col_p; ?>;">
                            <div class="card-body p-3 p-md-4">
                                <div class="d-flex flex-wrap align-items-start justify-content-between gap-2 mb-2">
                                    <div>
                                        <h5 class="fw-bold text-dark m-0 mb-1"><?php echo htmlspecialchars($pr['evento_titolo']); ?></h5>
                                        <div class="small text-muted fw-bold text-uppercase"><i class="fa fa-layer-group me-1"></i><?php echo htmlspecialchars($pr['pagina_titolo']); ?></div>
                                    </div>
                                    <?php if ($presente === 1): ?>
                                        <div class="presenza-grande bg-success bg-opacity-10 text-success">
                                            <i class="fa fa-user-check"></i> Presenza registrata
                                        </div>
                                    <?php else: ?>
                                        <div class="presenza-grande bg-secondary bg-opacity-10 text-secondary">
                                            <i class="fa fa-user-times"></i> Assente
                                        </div>
                                    <?php endif; ?>
                                </div>

                                <div class="d-flex flex-wrap gap-3 small fw-semibold text-secondary mb-3">
                                    <span><i class="fa fa-calendar-day me-1"></i><?php echo htmlspecialchars(etichetta_turno($pr)); ?></span>
                                    <?php if ((int)($pr['richiede_prenotazione'] ?? 1) === 0): ?>
                                    <span><i class="fa fa-check text-success me-1"></i>Presenza registrata</span>
                                    <?php else: ?>
                                    <span class="font-monospace"><i class="fa fa-hashtag me-1"></i><?php echo $pr['codice_prenotazione']; ?></span>
                                    <?php endif; ?>
                                </div>

                                <div class="azioni-desktop">
                                    <button type="button" class="btn btn-outline-secondary btn-sm fw-bold" data-modale="chat-<?php echo $pr['id']; ?>">
                                        <i class="fa fa-comments me-1"></i>Assistenza<?php if ($unread > 0): ?> <span class="badge bg-danger"><?php echo $unread; ?></span><?php endif; ?>
                                    </button>
                                    <?php if ($st !== 'rifiutata'): ?>
                                    <a href="stampa_ricevuta.php?code=<?php echo urlencode($pr['codice_prenotazione']); ?>" target="_blank" class="btn btn-outline-dark btn-sm fw-bold">
                                        <i class="fa fa-file-pdf me-1"></i>Ricevuta
                                    </a>
                                    <?php endif; ?>
                                        <?php echo pulsanti_attestato_pr($conn, $pr); ?>
                                </div>
                            </div>
                        </div>

                        <!-- MODALE CHAT STUDENTE -->
                        <?php ob_start(); ?>
                        <div class="modal fade" id="modChatStudente<?php echo $pr['id']; ?>" tabindex="-1">
                            <div class="modal-dialog modal-lg">
                                <div class="modal-content shadow-lg border-0">
                                    <div class="modal-header py-3 bg-secondary text-white">
                                        <h6 class="modal-title fw-bold"><i class="fa fa-comments me-2"></i> Assistenza Segreteria - <?php echo htmlspecialchars($pr['evento_titolo']); ?></h6>
                                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                                    </div>
                                    <div class="modal-body p-0 bg-light text-start">
                                        <div class="p-4 ui-maxh-400 ui-ovy-auto ui-bg-sfondo-lieve">
                                            <?php 
                                            $chat_msgs = $messaggi_per_pr[$pr['id']] ?? [];
                                            if(empty($chat_msgs)): 
                                            ?>
                                                <div class="text-center text-muted my-4 small">
                                                    <i class="fa fa-comment-slash fs-3 mb-2 opacity-50 d-block"></i>
                                                    Hai bisogno di informazioni su questo evento? Invia un messaggio alla segreteria.
                                                </div>
                                            <?php else: ?>
                                                <?php foreach($chat_msgs as $msg): ?>
                                                    <?php if($msg['mittente_tipo'] === 'utente'): ?>
                                                        <div class="d-flex justify-content-end mb-3">
                                                            <div class="ui-maxw-80p">
                                                                <div class="small text-muted text-end mb-1 ui-fs-80">Tu - <?php echo date('d/m/Y H:i', strtotime($msg['data_invio'])); ?></div>
                                                                <div class="p-2 rounded-3 text-dark shadow-sm bg-white border" style="border-bottom-right-radius: 0 !important;">
                                                                    <?php echo nl2br(htmlspecialchars($msg['messaggio'])); ?>
                                                                </div>
                                                            </div>
                                                        </div>
                                                    <?php else: ?>
                                                        <div class="d-flex justify-content-start mb-3">
                                                            <div class="ui-maxw-80p">
                                                                <div class="small text-muted mb-1 ui-fs-80">Segreteria - <?php echo date('d/m/Y H:i', strtotime($msg['data_invio'])); ?></div>
                                                                <?php $col_bolla = colore_valido($pr['colore_primario'] ?? '', '#B80000'); ?><div class="p-2 rounded-3 shadow-sm" style="background-color: <?php echo $col_bolla; ?>; color: <?php echo colore_testo_su($col_bolla); ?>; border-bottom-left-radius: 0 !important;">
                                                                    <?php echo strip_tags($msg['messaggio'], '<b><strong><i><em><u><br><p><ul><ol><li><span>'); ?>
                                                                </div>
                                                            </div>
                                                        </div>
                                                    <?php endif; ?>
                                                <?php endforeach; ?>
                                            <?php endif; ?>
                                        </div>
                                        
                                        <form method="POST" class="border-top p-3 bg-white">
                                            <?php csrf_field(); ?>
                                            <input type="hidden" name="prenotazione_id" value="<?php echo $pr['id']; ?>">
                                            <label class="form-label small fw-bold text-primary">Invia un messaggio</label>
                                            <textarea aria-label="Invia un messaggio" name="corpo_messaggio" class="form-control" rows="3" placeholder="Scrivi qui la tua richiesta..." required></textarea>
                                            <div class="text-end mt-3">
                                                <button type="submit" name="invia_messaggio_utente" class="btn btn-primary fw-bold px-4 shadow-sm"><i class="fa fa-paper-plane me-1"></i> Invia</button>
                                            </div>
                                        </form>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <?php $modali_differite['chat-' . $pr['id']] = ob_get_clean(); ?>

                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <!-- TAB 3: SONDAGGI (AGGIORNATO AL MOTORE INTERNO) -->
        <div class="tab-pane fade" id="pills-sondaggi" role="tabpanel" tabindex="0">
            <?php 

                // Questionari da compilare (eventi conclusi con presenza): src/Iscrizioni/ServizioAreaPersonale
                $sond_dispo = \App\Core\App::get(\App\Iscrizioni\ServizioAreaPersonale::class)->sondaggiDisponibili($prenotazioni_passate);
                $sondaggi_disponibili = $sond_dispo['disponibili'];
                $eventi_con_sondaggio = $sond_dispo['eventi'];
            ?>

            <?php if ($sondaggi_disponibili === 0): ?>
                <?php echo ui_vuoto('fa-poll-h', 'Nessun sondaggio da compilare', 'Non ci sono questionari aperti per gli eventi a cui hai partecipato (oppure li hai già compilati tutti). Grazie!', '', '', '#0891b2'); ?>
            <?php else: ?>
                <div class="d-flex flex-column gap-3">
                    <div class="alert alert-info border-0 border-start border-5 border-info shadow-sm mb-2">
                        <i class="fa fa-info-circle me-2"></i> La tua opinione è importante! Compila i sondaggi di gradimento per gli eventi a cui hai partecipato.
                    </div>
                    <?php foreach ($eventi_con_sondaggio as $sondaggio): ?>
                        <div class="card shadow-sm border-0 overflow-hidden ui-r-12" style="border-left: 6px solid #0dcaf0 !important;">
                            <div class="card-body p-4 d-flex flex-column flex-md-row justify-content-between align-items-center gap-3">
                                <div>
                                    <h5 class="fw-bold text-dark m-0 mb-1"><?php echo htmlspecialchars($sondaggio['titolo']); ?></h5>
                                    <?php if (!empty($sondaggio['data'])): ?><span class="text-muted small fw-bold"><i class="fa fa-calendar-day me-1"></i> Evento del: <?php echo date('d/m/Y', strtotime($sondaggio['data'])); ?></span><?php endif; ?>
                                </div>
                                <div>
                                    <a href="<?php echo htmlspecialchars($sondaggio['link']); ?>" target="_blank" class="btn btn-info text-white fw-bold shadow-sm px-4 rounded-pill">
                                        <i class="fa fa-edit me-1"></i> Compila il Sondaggio
                                    </a>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <!-- TAB: PROGRAMMA FSL (attività da prenotare, Allegato A e Convenzione) -->
        <?php if ($fsl_documenti || $fsl_programma || $fsl_scuole): ?>
        <div class="tab-pane fade" id="pills-fsl" role="tabpanel" tabindex="0">
            <?php if ($fsl_programma): ?>
                <div class="card border-0 shadow-sm rounded-4 mb-4 ui-bsx-5-rosso"><div class="card-body">
                    <h2 class="h5 fw-bold"><i class="fa fa-clipboard-list me-1 ui-c-rosso-testo" aria-hidden="true"></i>Il programma in preparazione (<?php echo (int)$fsl_programma; ?>)</h2>
                    <p class="small text-secondary mb-2">Attività scelte e <strong>non ancora prenotate</strong>: i posti si assegnano alla conferma.</p>
                    <ul class="mb-3"><?php foreach ($fsl_in_programma as $v): ?><li><strong><?php echo htmlspecialchars($v['titolo']); ?></strong><?php echo $v['turno'] !== '' ? ' – ' . htmlspecialchars($v['turno']) : ''; ?><?php echo $v['nota'] !== '' ? ' <span class="text-danger small">(' . htmlspecialchars($v['nota']) . ')</span>' : ''; ?></li><?php endforeach; ?></ul>
                    <a href="programma_fsl.php" class="btn fw-bold text-white ui-bg-rosso"><i class="fa fa-arrow-right me-1" aria-hidden="true"></i>Apri il programma e prenota</a>
                </div></div>
            <?php endif; ?>

            <?php if ($fsl_scuole): $badge_conv = ['valida' => ['success', 'In vigore'], 'in_scadenza' => ['warning', 'In scadenza'], 'scaduta' => ['secondary', 'Scaduta'], 'futura' => ['info', 'Non ancora valida']]; ?>
                <?php foreach ($fsl_scuole as $sc_fsl): $k_sc = urlencode($sc_fsl['codice']); ?>
                <div class="card border-0 shadow-sm rounded-4 mb-4 ui-bsx-5-verde"><div class="card-body">
                    <h2 class="h5 fw-bold"><i class="fa fa-file-contract me-1 text-success" aria-hidden="true"></i>Convenzioni e Allegato A · <?php echo htmlspecialchars($sc_fsl['nome']); ?></h2>
                    <p class="small text-secondary mb-2">Li vedono e li scaricano tutti i docenti collegati alla scuola.</p>
                    <?php if ($sc_fsl['allegato']): ?>
                        <a class="btn btn-success btn-sm fw-bold mb-3" href="documento_scuola.php?k=<?php echo $k_sc; ?>&amp;f=allegato"><i class="fa fa-file-pdf me-1" aria-hidden="true"></i>Allegato A aggiornato (PDF)</a>
                    <?php endif; ?>
                    <?php if ($sc_fsl['convenzioni']): ?>
                    <div class="table-responsive"><table class="table table-sm align-middle mb-0">
                        <thead><tr><th>Convenzione</th><th>Stato</th><th>Protocollo</th><th></th></tr></thead><tbody>
                        <?php foreach ($sc_fsl['convenzioni'] as $cv_sc): [$col_cv, $et_cv] = $badge_conv[$cv_sc['stato']] ?? ['secondary', $cv_sc['stato']]; ?>
                            <tr><td>Valida <?php echo htmlspecialchars($cv_sc['validita']); ?></td>
                                <td><span class="badge bg-<?php echo $col_cv; ?><?php echo $col_cv === 'warning' ? ' text-dark' : ''; ?>"><?php echo htmlspecialchars($et_cv); ?></span></td>
                                <td class="small"><?php echo $cv_sc['protocollo'] !== '' ? htmlspecialchars($cv_sc['protocollo']) : '—'; ?></td>
                                <td class="text-nowrap">
                                    <?php if ($cv_sc['file']): ?><a class="btn btn-outline-success btn-sm fw-bold" href="documento_scuola.php?k=<?php echo $k_sc; ?>&amp;c=<?php echo (int)$cv_sc['id']; ?>&amp;f=conv"><i class="fa fa-file-pdf me-1" aria-hidden="true"></i>Convenzione firmata</a><?php endif; ?>
                                    <?php if ($cv_sc['allegato']): ?><a class="btn btn-outline-secondary btn-sm fw-bold" href="documento_scuola.php?k=<?php echo $k_sc; ?>&amp;c=<?php echo (int)$cv_sc['id']; ?>&amp;f=all"><i class="fa fa-file-pdf me-1" aria-hidden="true"></i>Allegato A</a><?php endif; ?>
                                    <?php if (!$cv_sc['file'] && !$cv_sc['allegato']): ?><span class="small text-secondary">file non caricato</span><?php endif; ?></td></tr>
                        <?php endforeach; ?>
                    </tbody></table></div>
                    <?php else: ?><p class="small text-secondary mb-0">Nessuna convenzione registrata per questa scuola.</p><?php endif; ?>
                </div></div>
                <?php endforeach; ?>
            <?php endif; ?>
            <?php if (!$fsl_documenti && !$fsl_scuole): ?>
                <div class="alert alert-light border text-center text-muted p-4 rounded-4"><i class="fa fa-file-signature fs-3 d-block mb-2 opacity-50"></i>Quando prenoterai le attività dal programma, qui troverai sempre l'<strong>Allegato A</strong> (PDF) e la <strong>Convenzione</strong> (Word) già compilati.</div>
            <?php endif; ?>
            <?php
            $stati_fsl = ['confermata' => ['Confermata', 'success'], 'da_approvare' => ['In attesa', 'info'], 'in_attesa' => ["Lista d'attesa", 'warning'], 'richiesta_conferma' => ['Posto disponibile', 'warning'],
                          'annullata' => ['Annullata', 'secondary'], 'rifiutata' => ['Rifiutata', 'secondary'], 'scaduta' => ['Scaduta', 'secondary']];
            foreach ($fsl_documenti as $d_fsl): $tk_fsl = htmlspecialchars($d_fsl['token']); ?>
                <div class="card border-0 shadow-sm rounded-4 mb-3"><div class="card-body">
                    <div class="d-flex flex-wrap justify-content-between gap-2 mb-2">
                        <h2 class="h5 fw-bold mb-0"><i class="fa fa-school me-1 text-secondary" aria-hidden="true"></i><?php echo htmlspecialchars($d_fsl['scuola']); ?></h2>
                        <?php if ($d_fsl['protocollo'] !== ''): ?><span class="badge bg-light text-dark border">Prot. <?php echo htmlspecialchars($d_fsl['protocollo']); ?></span><?php endif; ?>
                    </div>
                    <ul class="list-unstyled small mb-3">
                        <?php foreach ($d_fsl['attivita'] as $a_fsl): [$et_fsl, $col_fsl] = $stati_fsl[$a_fsl['stato']] ?? [$a_fsl['stato'], 'secondary']; ?>
                            <li class="mb-1"><span class="badge bg-<?php echo $col_fsl; ?><?php echo $col_fsl === 'warning' ? ' text-dark' : ''; ?> me-1"><?php echo htmlspecialchars($et_fsl); ?></span>
                                <strong><?php echo htmlspecialchars($a_fsl['titolo']); ?></strong><?php echo $a_fsl['turno'] !== '' ? ' – ' . htmlspecialchars($a_fsl['turno']) : ''; ?>
                                <span class="font-monospace text-secondary ms-1"><?php echo htmlspecialchars($a_fsl['codice']); ?></span></li>
                        <?php endforeach; ?>
                    </ul>
                    <?php if ($d_fsl['token'] === ''): ?>
                    <div class="d-flex flex-wrap gap-2">
                        <?php if ($d_fsl['apri_codice'] !== ''): ?><a class="btn btn-success btn-sm fw-bold" href="convenzione_online.php?code=<?php echo rawurlencode($d_fsl['apri_codice']); ?>"><i class="fa fa-folder-open me-1" aria-hidden="true"></i>Apri la convenzione</a><?php endif; ?>
                    </div>
                    <p class="small text-secondary mt-2 mb-0">Si apre con il tuo accesso: riconosciamo la tua email verificata e ti mandiamo il link personale per email.</p>
                    <?php else: ?>
                    <div class="d-flex flex-wrap gap-2">
                        <a class="btn btn-success btn-sm fw-bold" href="convenzione_online.php?t=<?php echo $tk_fsl; ?>&amp;scarica=allegato_pdf"><i class="fa fa-file-pdf me-1" aria-hidden="true"></i>Allegato A (PDF)</a>
                        <a class="btn <?php echo $d_fsl['convenzione'] === 'si' ? 'btn-outline-success' : 'btn-success'; ?> btn-sm fw-bold" href="convenzione_online.php?t=<?php echo $tk_fsl; ?>&amp;scarica=convenzione_sola"><i class="fa fa-file-word me-1" aria-hidden="true"></i>Convenzione (Word)</a>
                        <a class="btn btn-outline-secondary btn-sm fw-bold" href="convenzione_online.php?t=<?php echo $tk_fsl; ?>"><i class="fa fa-pen me-1" aria-hidden="true"></i>Correggi i dati, logo e attività</a>
                        <?php if ($d_fsl['convenzione'] !== 'si'): ?><a class="btn btn-sm fw-bold text-white ui-bg-rosso" href="convenzione_online.php?t=<?php echo $tk_fsl; ?>#firmata"><i class="fa fa-upload me-1" aria-hidden="true"></i><?php echo $d_fsl['iter'] === \App\Fsl\Costanti::ITER_CARICATA ? 'Sostituisci la convenzione firmata' : 'Carica la convenzione firmata'; ?></a><?php endif; ?>
                    </div>
                    <?php if ($d_fsl['convenzione'] === 'si'): ?><p class="small text-secondary mt-2 mb-0">La scuola ha già la convenzione con il Dipartimento: serve solo l'Allegato A.</p>
                    <?php elseif ($d_fsl['iter'] === \App\Fsl\Costanti::ITER_CARICATA): ?><p class="small mt-2 mb-0"><i class="fa fa-circle-check text-success me-1" aria-hidden="true"></i><strong>Convenzione firmata ricevuta</strong> il <?php echo htmlspecialchars(date('d/m/Y', strtotime($d_fsl['firmata_il']))); ?>: il Dipartimento la prende in carico (firma del Direttore e protocollo). Finché non è presa in carico puoi sostituire il file con il pulsante «Sostituisci la convenzione firmata».</p>
                    <?php else: ?><p class="small text-secondary mt-2 mb-0">Dopo la firma digitale PAdES del Dirigente, <a href="convenzione_online.php?t=<?php echo $tk_fsl; ?>#firmata" class="fw-bold">carica qui la convenzione firmata</a>.</p><?php endif; ?>
                    <?php endif; ?>
                </div></div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <!-- TAB: AULE, LABORATORI E APPUNTAMENTI PRENOTATI -->
        <div class="tab-pane fade" id="pills-aule" role="tabpanel" tabindex="0">
            <?php if (!$mie_risorse && !$mie_richieste): ?>
                <?php echo ui_vuoto('fa-door-open', 'Nessuna prenotazione di aule o laboratori', 'Le prenotazioni di aule, laboratori e appuntamenti compaiono qui, con la possibilità di annullarle.', 'index.php', 'Vai al calendario delle risorse', '#0d9488'); ?>
            <?php else: ?>
            <?php if ($mie_richieste): ?>
            <div class="card border-0 shadow-sm ui-r-12 mb-3" id="mie-richieste"><div class="card-body">
                <h2 class="h6 fw-bold mb-1"><i class="fa fa-flask me-1" aria-hidden="true"></i>Le mie richieste ai laboratori</h2>
                <p class="small text-secondary mb-2">I campioni che hai chiesto di lavorare: aperte per prime. Apri una richiesta per vedere a che punto è, la consegna stimata e i messaggi del laboratorio.</p>
                <ul class="list-unstyled mb-0 small">
                <?php foreach ($mie_richieste as $q): $st_q = (string)$q['stato']; $col_q = colore_valido($q['colore_primario'] ?? '', '#0056B3'); ?>
                    <li class="d-flex flex-wrap align-items-center gap-2 py-2 border-bottom" style="border-left: 4px solid <?php echo $col_q; ?>; padding-left: 10px;">
                        <div>
                            <strong><?php echo htmlspecialchars((string)$q['titolo']); ?></strong>
                            <div><?php echo htmlspecialchars((string)$q['risorsa_nome']); ?> · <a href="<?php echo htmlspecialchars((string)$q['area_slug']); ?>.php?risorsa=<?php echo (int)$q['risorsa_id']; ?>" class="text-decoration-none"><?php echo htmlspecialchars((string)$q['area_titolo']); ?></a></div>
                            <div class="text-secondary"><?php echo htmlspecialchars((string)$q['codice']); ?> · inviata il <?php echo date('d/m/Y', (int)strtotime((string)$q['creata_il'])); ?><?php echo (int)$q['numero_campioni'] > 0 ? ' · ' . (int)$q['numero_campioni'] . ((int)$q['numero_campioni'] === 1 ? ' campione' : ' campioni') : ''; ?></div>
                        </div>
                        <span class="badge <?php echo htmlspecialchars(\App\Risorse\StatiRichiesta::classeBadge($st_q)); ?>"><?php echo htmlspecialchars(\App\Risorse\StatiRichiesta::etichetta($st_q)); ?></span>
                        <?php if (!empty($q['consegna_stimata']) && !\App\Risorse\StatiRichiesta::eFinale($st_q)): ?><span class="text-secondary"><i class="fa fa-calendar-check me-1" aria-hidden="true"></i>consegna stimata <?php echo date('d/m/Y', (int)strtotime((string)$q['consegna_stimata'])); ?></span><?php endif; ?>
                        <a href="richiesta_risorsa.php?c=<?php echo urlencode((string)$q['codice']); ?>" class="btn btn-outline-primary btn-sm ms-auto">Apri<span class="visually-hidden"> la richiesta <?php echo htmlspecialchars((string)$q['codice']); ?></span></a>
                    </li>
                <?php endforeach; ?>
                </ul>
            </div></div>
            <?php endif; ?>
            <?php if ($mie_risorse): ?>
            <div class="card border-0 shadow-sm ui-r-12"><div class="card-body">
                <ul class="list-unstyled mb-0 small">
                <?php foreach ($mie_risorse as $mr): $col_mr = colore_valido($mr['colore_primario'] ?? '', '#0056B3'); ?>
                    <li class="d-flex flex-wrap align-items-center gap-2 py-2 border-bottom" style="border-left: 4px solid <?php echo $col_mr; ?>; padding-left: 10px;">
                        <div>
                            <strong><?php echo htmlspecialchars(quando_risorsa($mr)); ?></strong>
                            <div><?php echo htmlspecialchars($mr['risorsa_nome']); ?><?php echo $mr['luogo'] !== '' ? ' · ' . htmlspecialchars($mr['luogo']) : ''; ?> · <a href="<?php echo htmlspecialchars($mr['area_slug']); ?>.php?risorsa=<?php echo (int)$mr['risorsa_id']; ?>" class="text-decoration-none"><?php echo htmlspecialchars($mr['area_titolo']); ?></a></div>
                            <?php if ($mr['motivo'] !== ''): ?><div class="text-secondary"><?php echo htmlspecialchars($mr['motivo']); ?></div><?php endif; ?>
                        </div>
                        <?php if ($mr['stato'] === 'da_approvare'): ?><span class="badge bg-warning text-dark">In attesa di approvazione</span><?php endif; ?>
                        <?php $mezzo_mr = ($mr['risorsa_modalita'] ?? 'orario') === 'periodo'; $ritiro_mr = (int)($mr['risorsa_ritiro'] ?? 0) === 1; $da_ric_mr = $ritiro_mr && $mr['stato'] === 'confermata' && empty($mr['riconsegnata_il']) && strtotime($mr['fine']) < time() - 2 * 3600; ?>
                        <?php if ($da_ric_mr): ?><span class="badge bg-danger">Da riconsegnare</span><?php elseif ($ritiro_mr && !empty($mr['ritirata_il']) && empty($mr['riconsegnata_il'])): ?><span class="badge bg-success">In corso</span><?php endif; ?>
                        <span class="ms-auto d-flex gap-2 align-items-center">
                            <?php if (($mezzo_mr || $ritiro_mr) && $mr['stato'] === 'confermata'): ?><a href="prenotazione_mezzo.php?c=<?php echo urlencode($mr['codice']); ?>" class="btn btn-outline-primary btn-sm fw-bold"><i class="fa <?php echo $ritiro_mr ? 'fa-key' : 'fa-car'; ?> me-1" aria-hidden="true"></i><?php echo $ritiro_mr ? 'Ritiro e riconsegna' : 'Scheda del viaggio'; ?></a><?php endif; ?>
                            <a data-risponde-file href="risorsa_ics.php?code=<?php echo urlencode($mr['codice']); ?>" class="btn btn-outline-secondary btn-sm" title="Aggiungi al calendario"><i class="fa fa-calendar-plus" aria-hidden="true"></i><span class="visually-hidden">Aggiungi al calendario</span></a>
                            <?php if (!$mezzo_mr || strtotime($mr['inizio']) > time()): ?><form method="POST" action="miei_eventi.php" class="m-0"><?php csrf_field(); ?>
                                <button type="submit" name="annulla_pren_risorsa" value="<?php echo (int)$mr['id']; ?>" class="btn btn-outline-danger btn-sm fw-bold" data-conferma="Annullare la prenotazione?">Annulla</button></form><?php endif; ?>
                        </span>
                    </li>
                <?php endforeach; ?>
                </ul>
            </div></div>
            <?php endif; ?>
            <?php endif; ?>
        </div>

    </div>
</div>

<!-- MODALE GLOBALE CONFERMA ANNULLAMENTO -->
<div class="modal fade" id="modConfermaAnnulla" tabindex="-1" aria-labelledby="modAnnullaLabel">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <div class="modal-content border-danger shadow-lg ui-r-14">
            <div class="modal-header bg-danger text-white py-2" style="border-radius:14px 14px 0 0;">
                <h6 class="modal-title fw-bold" id="modAnnullaLabel"><i class="fa fa-exclamation-triangle me-2"></i>Conferma annullamento</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body text-center py-3">
                <p class="mb-1 fw-bold" id="modAnnullaEv"></p>
                <p class="text-muted small mb-0">Perderai il posto e verrà inviata notifica ai gestori. Operazione irreversibile.</p>
            </div>
            <div class="modal-footer py-2 justify-content-center gap-2">
                <button class="btn btn-secondary btn-sm fw-bold px-4" data-bs-dismiss="modal">No, torna</button>
                <a id="modAnnullaBtn" href="#" class="btn btn-danger btn-sm fw-bold px-4"><i class="fa fa-times me-1"></i>Sì, annulla</a>
            </div>
        </div>
    </div>
</div>

<script nonce="<?php echo csp_nonce(); ?>">
function apriFinestraAnnulla(btn) {
    document.getElementById('modAnnullaEv').textContent = btn.dataset.titolo;
    document.getElementById('modAnnullaBtn').href = btn.dataset.href;
    new bootstrap.Modal(document.getElementById('modConfermaAnnulla')).show();
}
// Apre la scheda giusta se l'indirizzo ha un'àncora (#storico, #aule, #mie-richieste…). Gira a pagina caricata: Bootstrap si carica nel piè di pagina, DOPO questo script,
// e prima di allora «bootstrap» non esiste (era «bootstrap is not defined» e i collegamenti a #aule e #mie-richieste non aprivano la scheda).
document.addEventListener('DOMContentLoaded', function () {
    var hash = window.location.hash;
    var tabMap = { '#storico': 'pills-passate-tab', '#sondaggi': 'pills-sondaggi-tab', '#aule': 'pills-aule-tab', '#mie-richieste': 'pills-aule-tab', '#programma-fsl': 'pills-fsl-tab' };
    if (tabMap[hash] && window.bootstrap) {
        var t = document.getElementById(tabMap[hash]);
        if (t) {
            bootstrap.Tab.getOrCreateInstance(t).show();
            // la sezione dentro la scheda (per esempio #mie-richieste) si raggiunge dopo che la scheda è aperta
            var dentro = hash !== '#' + tabMap[hash].replace('-tab', '') ? document.getElementById(hash.substring(1)) : null;
            if (dentro) { setTimeout(function () { dentro.scrollIntoView(); }, 50); }
        }
    }
});
</script>

<?php if ($modale_richiesta !== '') { while (ob_get_level()) ob_end_clean(); header('Content-Type: text/html; charset=utf-8'); header('Cache-Control: no-store'); echo $modali_differite[$modale_richiesta] ?? ''; exit; } ?>
<script nonce="<?php echo csp_nonce(); ?>">
(function () {
    // Finestre di chat e modifica: si scaricano alla prima apertura (vedi ?modale=…) invece di stare tutte nella pagina
    document.addEventListener('click', function (e) {
        var b = e.target.closest ? e.target.closest('[data-modale]') : null;
        if (!b) return;
        e.preventDefault();
        var k = b.getAttribute('data-modale'), id = (k.indexOf('chat-') === 0 ? 'modChatStudente' : 'modEditUser') + k.split('-')[1];
        function apri() { var el = document.getElementById(id); if (el && window.bootstrap) window.bootstrap.Modal.getOrCreateInstance(el).show(); }
        if (document.getElementById(id)) { apri(); return; }
        b.disabled = true;
        fetch('miei_eventi.php?modale=' + encodeURIComponent(k), { credentials: 'same-origin' }).then(function (r) { return r.text(); }).then(function (h) {
            var d = document.createElement('div'); d.innerHTML = h;
            while (d.firstElementChild) document.body.appendChild(d.firstElementChild);
            apri();
        }).catch(function () { window.alert('Non è stato possibile aprire la finestra: riprova.'); }).then(function () { b.disabled = false; });
    });
})();
</script>
<style>
/* Colore e misura usati solo in questa pagina */
.ui-bc-rosso { border-color: var(--dibest-rosso) !important; }
.ui-w-48 { width: 48px; }
</style>
<?php echo ui_barra_telefono(); require_once 'footer.php'; ?>
