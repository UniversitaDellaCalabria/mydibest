<?php
// sistema.php - Configurazione Sistema Email, SMTP e Promemoria
require_once 'admin_header.php';

// Controllo Permessi RBAC (Solo Full Admin)
if (!$is_full_admin) nega_accesso_pannello("Accesso negato. Questa sezione è riservata agli amministratori globali del sistema.");

function admin_redirect($url) {
    vai_a($url);
}

// ==============================================================================
// BLOCCO ELABORAZIONE AZIONI BACKEND (GET / POST)
// ==============================================================================

// 1. ESECUZIONE MANUALE PROMEMORIA (CRON)
if (isset($_POST['run_reminders_manual'])) {
    csrf_verify($_POST['csrf_token'] ?? '');
    if (function_exists('registra_log_audit')) registra_log_audit($conn, "Esecuzione Manuale Promemoria Email", ["Finestra_Ore" => 72]);
    admin_redirect("cron_reminders.php?manual=1");
}

// 1b. EMAIL DI PROVA: verifica la configurazione SMTP mostrando l'errore esatto del server
if (isset($_POST['invia_email_test'])) {
    csrf_verify($_POST['csrf_token'] ?? '');
    $dest_test = trim($_POST['email_test'] ?? '');
    $pr_test = \App\Core\App::get(\App\Email\InvioEmail::class)->prepara('sistema_email_prova', ['data_ora' => date('d/m/Y H:i')]);
    $ok_test = inviaNotificaEmail($dest_test, $pr_test['oggetto'], $pr_test['corpo'], $conn, $pr_test['colore']);
    if ($ok_test) flash_set("Email di prova accettata dal server per " . $dest_test . ". Se non arriva entro qualche minuto controlla lo spam.");
    else flash_set("Invio fallito: " . ($GLOBALS['ultimo_errore_email'] ?: 'errore sconosciuto'), 'danger');
    admin_redirect("sistema.php?p_id=$filtro_p&r=" . time() . "#log-email");
}

// 1c. RIEPILOGO SETTIMANALE DELLE EMAIL: invio immediato agli amministratori
if (isset($_POST['invia_report_email'])) {
    csrf_verify($_POST['csrf_token'] ?? '');
    $esito_rep = invia_report_email_settimanale($conn, true);
    if ($esito_rep === true) flash_set("Riepilogo inviato agli amministratori: " . implode(', ', email_amministratori($conn)) . ".");
    else flash_set("Riepilogo non inviato: " . $esito_rep, 'danger');
    admin_redirect("sistema.php?p_id=$filtro_p&r=" . time() . "#log-email");
}

// 1d. CONTROLLO DEL SITO: esecuzione immediata (senza email: i risultati si vedono qui)
if (isset($_POST['controlla_sito'])) {
    csrf_verify($_POST['csrf_token'] ?? '');
    $st_c = esegui_controllo_sito($conn, false);
    flash_set($st_c['problemi'] ? "Controllo completato: " . $st_c['problemi'] . " problemi, vedi sotto." : "Controllo completato: tutto a posto.", $st_c['problemi'] ? 'warning' : 'success');
    admin_redirect("sistema.php?p_id=$filtro_p&r=" . time() . "#controllo");
}

// 1f. PROMEMORIA AL DIRETTORE E AGLI UFFICI: si sospendono e si riattivano (alla riattivazione il cron rimanda quanto è dovuto)
if (isset($_POST['sospendi_promemoria'])) {
    csrf_verify($_POST['csrf_token'] ?? '');
    $sospendi_pr = $_POST['sospendi_promemoria'] === '1';
    \App\Core\App::per($conn)->get(\App\Portale\SospensionePromemoria::class)->imposta($sospendi_pr, trim((string)($utente_admin['nome'] ?? '') . ' ' . (string)($utente_admin['cognome'] ?? '')) ?: (string)($utente_admin['email'] ?? ''));
    if (function_exists('registra_log_audit')) registra_log_audit($conn, $sospendi_pr ? "Promemoria al Direttore e agli uffici sospesi" : "Promemoria al Direttore e agli uffici riattivati", []);
    flash_set($sospendi_pr ? "Promemoria sospesi: il Direttore e gli uffici non ricevono più il riepilogo settimanale né i promemoria delle pratiche e delle firme." : "Promemoria riattivati: al prossimo passaggio del sistema partono i promemoria ancora dovuti.", $sospendi_pr ? 'warning' : 'success');
    admin_redirect("sistema.php?p_id=$filtro_p&r=" . time() . "#promemoria");
}

// 1g. RIEPILOGO SETTIMANALE CON L'AGENDA: lo accende l'amministratore (spento di partenza)
if (isset($_POST['riepilogo_agenda'])) {
    csrf_verify($_POST['csrf_token'] ?? '');
    $acceso_ra = $_POST['riepilogo_agenda'] === '1';
    \App\Core\App::per($conn)->get(\App\Portale\RiepilogoAgenda::class)->imposta($acceso_ra, trim((string)($utente_admin['nome'] ?? '') . ' ' . (string)($utente_admin['cognome'] ?? '')) ?: (string)($utente_admin['email'] ?? ''));
    if (function_exists('registra_log_audit')) registra_log_audit($conn, $acceso_ra ? "Riepilogo settimanale con l'agenda acceso" : "Riepilogo settimanale con l'agenda spento", []);
    flash_set($acceso_ra ? "Riepilogo con l'agenda acceso: dal prossimo passaggio del sistema chi ha qualcosa in agenda nei sette giorni a venire riceve l'email settimanale." : "Riepilogo con l'agenda spento: l'email settimanale torna quella di sempre, solo per chi ha cose da fare.", $acceso_ra ? 'success' : 'warning');
    admin_redirect("sistema.php?p_id=$filtro_p&r=" . time() . "#riepilogo-agenda");
}

// 1h. CHECK-IN CON IL QR D'AULA: quanti minuti prima dell'inizio si apre
if (isset($_POST['checkin_anticipo_minuti'])) {
    csrf_verify($_POST['csrf_token'] ?? '');
    $min_ck = max(0, min(\App\Sistema\ImpostazioniSistemaRepository::ANTICIPO_CHECKIN_MASSIMO, (int)$_POST['checkin_anticipo_minuti']));
    \App\Core\App::per($conn)->get(\App\Sistema\ImpostazioniSistemaRepository::class)->salvaAnticipoCheckin($min_ck);
    if (function_exists('registra_log_audit')) registra_log_audit($conn, "Apertura del check-in impostata a $min_ck minuti prima dell'inizio", []);
    flash_set("Il check-in con il QR d'aula si apre $min_ck minuti prima dell'inizio di ogni turno.", 'success');
    admin_redirect("sistema.php?p_id=$filtro_p&r=" . time() . "#checkin");
}

// 1i. CONTEGGIO D'USO DEL PORTALE: si accende e si spegne (spento di partenza)
if (isset($_POST['uso_attivo'])) {
    csrf_verify($_POST['csrf_token'] ?? '');
    $acceso_uso = $_POST['uso_attivo'] === '1';
    \App\Core\App::per($conn)->get(\App\Sistema\ContaUso::class)->imposta($acceso_uso);
    if (function_exists('registra_log_audit')) registra_log_audit($conn, $acceso_uso ? "Conteggio d'uso del portale acceso" : "Conteggio d'uso del portale spento", []);
    flash_set($acceso_uso ? "Conteggio d'uso acceso: da adesso il portale conta le pagine aperte e i pulsanti premuti, solo come numeri per giorno." : "Conteggio d'uso spento: non si conta più niente. I numeri già raccolti restano.", $acceso_uso ? 'success' : 'warning');
    admin_redirect("sistema.php?p_id=$filtro_p&r=" . time() . "#uso");
}

// 2. SALVATAGGIO CONFIGURAZIONI SMTP E TEMPLATE
if (isset($_POST['save_system_settings'])) {
    csrf_verify($_POST['csrf_token'] ?? '');
    $modelli = [];
    foreach (\App\Sistema\ImpostazioniSistemaRepository::CAMPI_TESTO as $campo_t) if (isset($_POST[$campo_t])) $modelli[$campo_t] = (string)$_POST[$campo_t]; // i testi delle email non sono più in questa pagina
    $from_e = $conn->real_escape_string($_POST['smtp_from_email'] ?? '');
    \App\Core\App::get(\App\Sistema\ImpostazioniSistemaRepository::class)->salva(
        (string)($_POST['smtp_host'] ?? ''), (int)($_POST['smtp_port'] ?? 587), (string)($_POST['smtp_username'] ?? ''),
        (string)($_POST['smtp_password'] ?? ''), (string)($_POST['smtp_secure'] ?? 'tls'), (string)($_POST['smtp_from_email'] ?? ''),
        (string)($_POST['smtp_from_name'] ?? ''), $modelli);

    if (function_exists('registra_log_audit')) registra_log_audit($conn, "Aggiornamento Impostazioni Sistema/SMTP e Template", ["Mittente" => $from_e]);
    
    flash_set("Impostazioni SMTP salvate con successo!");
    admin_redirect("sistema.php?p_id=$filtro_p");
}
?>

<!-- FRONT-END DELLA PAGINA -->
<?php schede_sistema('sistema.php'); ?>
<div class="d-flex justify-content-between align-items-center mb-4">
    <div><h1 class="pn-titolo"><i class="fa fa-envelope me-2" aria-hidden="true"></i>Email e promemoria</h1><p class="pn-aiuto">Le email che il portale invia da solo, i backup e i controlli notturni.</p></div>
    
    <form method="POST" action="" class="m-0 text-end">
        <?php csrf_field(); ?>
        <button type="submit" name="run_reminders_manual" class="btn btn-warning fw-bold shadow-sm text-dark" data-confirm="Vuoi inviare ora i promemoria a tutti gli utenti con eventi programmati nelle prossime 72 ore? L\'operazione potrebbe richiedere alcuni secondi.">
            <i class="fa fa-paper-plane me-1"></i> Invia Promemoria Ora (Eventi prossime 72h)
        </button>
    </form>
</div>

<?php
// Versione caricata sul server (file scritto da strumenti/crea_pacchetto.sh dentro il pacchetto) e controllo di salute, con un semaforo per voce
$vers_sis = \App\Sistema\SaluteSito::versioneCaricata(dirname(__DIR__));
$salute_sis = \App\Core\App::per($conn)->get(\App\Sistema\SaluteSito::class)->righe();
$sem_sis = [
    'verde' => ['bg-success', 'In regola'], 'giallo' => ['bg-warning text-dark', 'Da guardare'],
    'rosso' => ['bg-danger', 'Problema'], 'grigio' => ['bg-secondary', 'Non valutabile'],
];
$rossi_sis = count(array_filter($salute_sis, fn($r_s) => $r_s['semaforo'] === 'rosso'));
?>
<p class="small text-secondary mb-3" id="versione-caricata"><i class="fa fa-code-branch me-1" aria-hidden="true"></i>Versione caricata: <?php echo $vers_sis ? '<strong>' . htmlspecialchars($vers_sis['commit']) . '</strong>' . ($vers_sis['data'] !== '' ? ' del ' . htmlspecialchars($vers_sis['data']) : '') . ($vers_sis['ramo'] !== '' ? ' (ramo ' . htmlspecialchars($vers_sis['ramo']) . ')' : '') : '<strong>non disponibile</strong>'; ?></p>

<div class="card shadow-sm border-0 p-4 mb-4" id="salute"<?php echo $rossi_sis ? ' style="border-left:6px solid #dc2626 !important;"' : ''; ?>>
    <h5 class="fw-bold text-primary border-bottom pb-2 mb-3"><i class="fa fa-traffic-light me-1" aria-hidden="true"></i> Controllo di salute<?php echo $rossi_sis ? ' <span class="badge bg-danger">' . $rossi_sis . ' da sistemare</span>' : ''; ?></h5>
    <p class="small text-secondary mb-2">Una riga per voce: processi automatici, spazio su disco, backup, certificato HTTPS, email, cartelle dei file privati e segnalazioni di sicurezza delle pagine. Se una voce dei processi o il certificato è in rosso, il controllo notturno avvisa gli amministratori con un'email al giorno.</p>
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0">
            <thead><tr><th scope="col">Voce</th><th scope="col">Stato</th><th scope="col">Dettaglio</th></tr></thead>
            <tbody>
            <?php foreach ($salute_sis as $r_s): [$cl_s, $et_s] = $sem_sis[$r_s['semaforo']]; ?>
                <tr data-salute="<?php echo htmlspecialchars($r_s['chiave']); ?>" data-semaforo="<?php echo htmlspecialchars($r_s['semaforo']); ?>">
                    <td class="fw-bold"><?php echo htmlspecialchars($r_s['nome']); ?></td>
                    <td><span class="badge <?php echo $cl_s; ?>"><?php echo $et_s; ?></span></td>
                    <td class="small"><?php echo htmlspecialchars($r_s['dettaglio']); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php
// Copia di prova del portale (AMBIENTE=prova nel .env): cosa è spento o deviato, e a chi vanno le email
$amb_p = \App\Core\Ambiente::corrente();
if ($amb_p->inProva()):
    $url_tit_p = '';
    try { $url_tit_p = (string)(\App\Core\App::get(\App\Protocollo\ProtocolloRepository::class)->configurazione()['url_ws'] ?? ''); } catch (\Throwable $e_tp) { $url_tit_p = ''; }
?>
<div class="card shadow-sm border-0 p-4 mb-4" id="ambiente-prova" style="border-left:6px solid #fd7e14 !important;">
    <h5 class="fw-bold text-primary border-bottom pb-2 mb-3"><i class="fa fa-flask me-1" aria-hidden="true"></i> Ambiente di prova <span class="badge bg-warning text-dark">acceso</span></h5>
    <p class="small text-secondary mb-2">Questa è la copia di prova del portale (<code>AMBIENTE=prova</code> nel file <code>.env</code>): i dati e le email non sono reali. Le impostazioni si cambiano solo nel file <code>.env</code> del server.</p>
    <ul class="small mb-0">
        <li><strong>Email:</strong> <?php if ($amb_p->emailVere()): ?><strong class="text-danger">vanno ai destinatari veri, come nel sito vero</strong> (EMAIL_PROVA_VERE=1), con «[PROVA]» nell'oggetto e un avviso in cima. Gli indirizzi finti (@esempio.invalid) vanno <?php echo $amb_p->emailProva() !== '' ? 'a <strong>' . htmlspecialchars($amb_p->emailProva()) . '</strong>' : 'persi (manca EMAIL_PROVA)'; ?>. Finita la prova, togli la riga dal .env.<?php else: echo $amb_p->emailProva() !== '' ? 'tutte vanno a <strong>' . htmlspecialchars($amb_p->emailProva()) . '</strong> (EMAIL_PROVA), con «[PROVA]» nell\'oggetto e i destinatari originali scritti nel testo.' : '<strong class="text-danger">EMAIL_PROVA manca o non è valida nel .env: nessuna email viene inviata.</strong>'; endif; ?></li>
        <li><strong>Processi automatici (cron):</strong> <?php echo $amb_p->cronProva() ? 'accesi (CRON_PROVA=1)' : 'spenti: escono subito, anche dai pulsanti di questa pagina (per accenderli: CRON_PROVA=1)'; ?>.</li>
        <li><strong>Titulus:</strong> si invia solo se il nome del server finisce con «<?php echo htmlspecialchars(\App\Core\Ambiente::SEGNO_TITULUS_PREPROD); ?>»<?php if ($url_tit_p !== ''): ?>; ora è <code><?php echo htmlspecialchars($url_tit_p); ?></code> (<?php echo $amb_p->titulusVietato($url_tit_p) === null ? '<span class="text-success fw-bold">di pre-produzione, va bene</span>' : '<span class="text-danger fw-bold">NON di pre-produzione: gli invii vengono rifiutati</span>'; ?>)<?php endif; ?>.</li>
        <li><strong>Notifiche push:</strong> non partono (restano scritte nel registro del server). <strong>NAS:</strong> nessuna scrittura fuori dalla cartella del portale.</li>
    </ul>
</div>
<?php endif; ?>

<?php $dir_sis = \App\Core\App::per($conn)->get(\App\Fsl\ServizioFirmaDirettore::class)->direttore(); ?>
<div class="card shadow-sm border-0 p-4 mb-4" id="direttore"<?php echo $dir_sis['email'] === '' ? ' style="border-left:6px solid #dc2626 !important;"' : ''; ?>>
    <h5 class="fw-bold text-primary border-bottom pb-2 mb-3"><i class="fa fa-user-tie me-1"></i> Direttore del Dipartimento<?php echo $dir_sis['email'] === '' ? ' <span class="badge bg-danger">da indicare</span>' : ''; ?></h5>
    <p class="small text-secondary mb-2">Il Direttore e il vice direttore si scelgono dall'anagrafe di Ateneo nella <strong>Direzione del Dipartimento</strong>, in Persone e permessi → Uffici e persone: valgono per tutto il portale (convenzioni FSL, firme nelle pratiche degli studenti, Cruscotto del Direttore, riepilogo settimanale).</p>
    <p class="mb-2"><?php echo $dir_sis['email'] === '' ? '<strong class="text-danger">Nessun Direttore indicato.</strong>' : 'Firma ora: <strong>' . htmlspecialchars($dir_sis['nome']) . '</strong> (' . htmlspecialchars($dir_sis['email']) . ').'; ?></p>
    <a class="btn btn-sm btn-primary fw-bold align-self-start" href="uffici.php?u=direzione"><i class="fa fa-sitemap me-1"></i>Apri la Direzione</a>
</div>

<?php $sosp_pr = \App\Core\App::per($conn)->get(\App\Portale\SospensionePromemoria::class)->stato(); ?>
<div class="card shadow-sm border-0 p-4 mb-4" id="promemoria" style="border-left:6px solid <?php echo $sosp_pr['attiva'] ? '#f59e0b' : '#15803d'; ?> !important;">
    <h5 class="fw-bold text-primary border-bottom pb-2 mb-3"><i class="fa fa-bell-slash me-1"></i> Promemoria al Direttore e agli uffici <?php echo $sosp_pr['attiva'] ? '<span class="badge bg-warning text-dark">sospesi</span>' : '<span class="badge bg-success">attivi</span>'; ?></h5>
    <p class="small text-secondary mb-2">Il portale manda al Direttore, al vice e alle persone degli uffici il <strong>riepilogo settimanale «Da fare per te»</strong>, i <strong>promemoria delle pratiche ferme</strong> e i <strong>solleciti di firma al Direttore</strong>. Per il periodo di avvio puoi sospenderli: <strong>non cambia altro</strong> (le email di una richiesta, come il link di firma, partono sempre; docenti, studenti e scuole ricevono i loro promemoria). Quando li <strong>riattivi</strong> il sistema non ha segnato nulla come mandato: al primo passaggio rimanda quello che è ancora dovuto.</p>
    <form method="POST" class="d-flex flex-wrap gap-2 align-items-center"><?php csrf_field(); ?>
        <?php if ($sosp_pr['attiva']): ?>
            <span class="small text-secondary">Sospesi<?php echo $sosp_pr['da'] !== '' ? ' da ' . htmlspecialchars($sosp_pr['da']) : ''; ?><?php echo $sosp_pr['il'] ? ' il ' . htmlspecialchars(date('d/m/Y H:i', strtotime($sosp_pr['il']))) : ''; ?>.</span>
            <button type="submit" name="sospendi_promemoria" value="0" class="btn btn-success fw-bold" data-confirm="Riattivare i promemoria? Al prossimo passaggio partono quelli ancora dovuti."><i class="fa fa-bell me-1"></i>Riattiva i promemoria</button>
        <?php else: ?>
            <button type="submit" name="sospendi_promemoria" value="1" class="btn btn-warning fw-bold" data-confirm="Sospendere i promemoria al Direttore e agli uffici?"><i class="fa fa-bell-slash me-1"></i>Sospendi i promemoria al Direttore e agli uffici</button>
        <?php endif; ?>
    </form>
</div>

<?php $ra_st = \App\Core\App::per($conn)->get(\App\Portale\RiepilogoAgenda::class)->stato(); ?>
<div class="card shadow-sm border-0 p-4 mb-4" id="riepilogo-agenda" style="border-left:6px solid <?php echo $ra_st['attivo'] ? '#15803d' : '#94a3b8'; ?> !important;">
    <h5 class="fw-bold text-primary border-bottom pb-2 mb-3"><i class="fa fa-calendar-week me-1"></i> Riepilogo settimanale con l'agenda <?php echo $ra_st['attivo'] ? '<span class="badge bg-success">acceso</span>' : '<span class="badge bg-secondary">spento</span>'; ?></h5>
    <p class="small text-secondary mb-2">Se lo accendi, l'email settimanale «Da fare per te» porta anche l'<strong>agenda dei sette giorni</strong> (eventi prenotati, aule e laboratori, ricevimenti, scadenze) e parte anche per <strong>chi ha qualcosa in agenda ma nulla da fare</strong>, studenti compresi, con un testo suo («La tua settimana»). Ognuno può disiscriversi dal link in fondo all'email. Da spento (com'è di partenza) l'email resta quella di sempre, solo per chi ha cose da fare. I testi si modificano in <strong>Email</strong>.</p>
    <form method="POST" class="d-flex flex-wrap gap-2 align-items-center"><?php csrf_field(); ?>
        <?php if ($ra_st['attivo']): ?>
            <span class="small text-secondary">Acceso<?php echo $ra_st['da'] !== '' ? ' da ' . htmlspecialchars($ra_st['da']) : ''; ?><?php echo $ra_st['il'] ? ' il ' . htmlspecialchars(date('d/m/Y H:i', strtotime($ra_st['il']))) : ''; ?>.</span>
            <button type="submit" name="riepilogo_agenda" value="0" class="btn btn-outline-secondary fw-bold" data-confirm="Spegnere il riepilogo con l'agenda? L'email settimanale tornerà quella di sempre."><i class="fa fa-toggle-off me-1"></i>Spegni il riepilogo con l'agenda</button>
        <?php else: ?>
            <button type="submit" name="riepilogo_agenda" value="1" class="btn btn-success fw-bold" data-confirm="Accendere il riepilogo settimanale con l'agenda? Dal prossimo passaggio del sistema riceveranno l'email anche studenti e altre persone con qualcosa in agenda."><i class="fa fa-toggle-on me-1"></i>Accendi il riepilogo con l'agenda</button>
        <?php endif; ?>
    </form>
</div>

<?php $ck_min = \App\Core\App::per($conn)->get(\App\Sistema\ImpostazioniSistemaRepository::class)->anticipoCheckinMinuti(); ?>
<div class="card shadow-sm border-0 p-4 mb-4" id="checkin">
    <h5 class="fw-bold text-primary border-bottom pb-2 mb-3"><i class="fa fa-qrcode me-1" aria-hidden="true"></i> Apertura del check-in con il QR d'aula</h5>
    <p class="small text-secondary mb-2">Chi inquadra il QR d'aula può registrare la presenza <strong>da quanti minuti prima dell'inizio</strong> del turno fino alla sua fine (senza orario di fine, fino a fine giornata). Vale per tutti gli eventi. Gli <strong>amministratori</strong> si registrano sempre, anche a check-in chiuso: serve per provare il QR prima dell'evento (poi si elimina la propria riga dall'elenco dei presenti).</p>
    <form method="POST" class="d-flex flex-wrap gap-2 align-items-end"><?php csrf_field(); ?>
        <div>
            <label for="ckMin" class="form-label small fw-bold mb-1">Minuti prima dell'inizio</label>
            <input type="number" name="checkin_anticipo_minuti" id="ckMin" class="form-control" style="width:9rem" min="0" max="<?php echo \App\Sistema\ImpostazioniSistemaRepository::ANTICIPO_CHECKIN_MASSIMO; ?>" step="5" value="<?php echo (int)$ck_min; ?>" required>
        </div>
        <button type="submit" class="btn btn-primary fw-bold"><i class="fa fa-save me-1" aria-hidden="true"></i>Salva</button>
        <span class="small text-secondary">Ora: <?php echo htmlspecialchars(\App\Iscrizioni\ServizioCheckin::testoAnticipo($ck_min)); ?> (60 = un'ora, massimo <?php echo \App\Sistema\ImpostazioniSistemaRepository::ANTICIPO_CHECKIN_MASSIMO; ?>).</span>
    </form>
</div>

<?php $uso_on = \App\Core\App::per($conn)->get(\App\Sistema\ContaUso::class)->acceso(); ?>
<div class="card shadow-sm border-0 p-4 mb-4" id="uso">
    <h5 class="fw-bold text-primary border-bottom pb-2 mb-3"><i class="fa fa-chart-simple me-1" aria-hidden="true"></i> Conta l'uso del portale (solo numeri per giorno, nessun dato personale) <?php echo $uso_on ? '<span class="badge bg-success">acceso</span>' : '<span class="badge bg-secondary">spento</span>'; ?></h5>
    <p class="small text-secondary mb-2">Quante volte al giorno si aprono le pagine, si premono i pulsanti «Cosa vuoi fare?» e si iniziano o si inviano i moduli (pratica, evento, risorsa, pubblicazione, convenzione), da telefono, computer o app. Non si salvano nomi, email, indirizzi IP, contenuti dei moduli né cookie. I numeri si tengono 24 mesi e si leggono in <a href="uso.php?p_id=<?php echo (int)$filtro_p; ?>">Uso del portale</a>.</p>
    <p class="small fw-bold mb-2">Prima di accenderlo sul sito vero serve l'informativa aggiornata.</p>
    <form method="POST" class="d-flex flex-wrap gap-2 align-items-center"><?php csrf_field(); ?>
        <?php if ($uso_on): ?>
            <button type="submit" name="uso_attivo" value="0" class="btn btn-outline-secondary fw-bold"><i class="fa fa-toggle-off me-1" aria-hidden="true"></i>Spegni il conteggio</button>
        <?php else: ?>
            <button type="submit" name="uso_attivo" value="1" class="btn btn-success fw-bold" data-confirm="Accendere il conteggio d'uso? Sul sito vero serve prima l'informativa aggiornata."><i class="fa fa-toggle-on me-1" aria-hidden="true"></i>Accendi il conteggio</button>
        <?php endif; ?>
    </form>
</div>

<details class="card shadow-sm border-0 p-4 mb-4"<?php echo empty($sys['smtp_host']) ? ' open' : ''; ?> id="smtp">
    <summary class="fw-bold text-primary" style="cursor:pointer;"><i class="fa fa-cogs me-1" aria-hidden="true"></i> Impostazioni di invio delle email (SMTP) <span class="text-secondary fw-normal small">: servono solo se cambia il server di posta</span></summary>
    <form method="POST" class="mt-3">
        <?php csrf_field(); ?>
        
        <div class="row g-3 mb-4 bg-light p-3 border rounded">
            <div class="col-md-4">
                <label class="form-label small fw-bold">Host SMTP</label>
                <input aria-label="Host SMTP" type="text" name="smtp_host" class="form-control" value="<?php echo htmlspecialchars($sys['smtp_host'] ?? 'smtpservizi.unical.it'); ?>" required>
            </div>
            <div class="col-md-2">
                <label class="form-label small fw-bold">Porta SMTP</label>
                <input aria-label="Porta SMTP" type="number" name="smtp_port" class="form-control" value="<?php echo (int)($sys['smtp_port'] ?? 587); ?>" required>
            </div>
            <div class="col-md-3">
                <label for="c-smtp-secure" class="form-label small fw-bold">Cifratura</label>
                <select id="c-smtp-secure" name="smtp_secure" class="form-select">
                    <option value="tls" <?php echo ($sys['smtp_secure'] ?? '') == 'tls' ? 'selected' : ''; ?>>TLS</option>
                    <option value="ssl" <?php echo ($sys['smtp_secure'] ?? '') == 'ssl' ? 'selected' : ''; ?>>SSL</option>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label small fw-bold">Username SMTP</label>
                <input aria-label="Username SMTP" type="text" name="smtp_username" class="form-control" value="<?php echo htmlspecialchars($sys['smtp_username'] ?? ''); ?>">
            </div>
            <div class="col-md-4">
                <label class="form-label small fw-bold">Password SMTP</label>
                <input aria-label="Password SMTP" type="password" name="smtp_password" class="form-control" value="<?php echo htmlspecialchars($sys['smtp_password'] ?? ''); ?>">
            </div>
            <div class="col-md-4">
                <label class="form-label small fw-bold">Email Mittente (Da)</label>
                <input aria-label="Email Mittente (Da)" type="email" name="smtp_from_email" class="form-control" value="<?php echo htmlspecialchars($sys['smtp_from_email'] ?? 'noreply.eventi@unical.it'); ?>" required>
            </div>
            <div class="col-md-4">
                <label class="form-label small fw-bold">Nome Mittente (Visualizzato)</label>
                <input aria-label="Nome Mittente (Visualizzato)" type="text" name="smtp_from_name" class="form-control" value="<?php echo htmlspecialchars($sys['smtp_from_name'] ?? 'MyDiBEST - Unical'); ?>" required>
            </div>
        </div>

        <div class="alert alert-info border-info shadow-sm mb-0">
            <i class="fa fa-envelope-open-text me-1" aria-hidden="true"></i> <strong>I testi delle email</strong> (conferma e cancellazione delle prenotazioni, promemoria, attestato, sondaggio e tutte le altre email del portale) si cambiano ora dalla pagina
            <a href="email.php?p_id=<?php echo (int)$filtro_p; ?>" class="fw-bold">Sistema → Testi delle email</a>, con anteprima, email di prova e ritorno al testo originale. I testi che avevi scritto qui ci sono già.
        </div>

        <div class="text-end mt-4 pt-3 border-top">
            <button type="submit" name="save_system_settings" data-tinymce-salva class="btn btn-primary fw-bold px-4 py-3 shadow-sm">
                <i class="fa fa-save me-1"></i> Salva impostazioni SMTP
            </button>
        </div>
    </form>
</details>

<?php
// Registro invii (tabella creata al primo invio da registra_log_email())
$log_email = \App\Core\App::get(\App\Sistema\LogEmailRepository::class)->ultimi(100);
$stat_email = \App\Core\App::get(\App\Sistema\LogEmailRepository::class)->esitiSettimana();
$email_admin = (string)(\App\Core\App::get(\App\Auth\UtenteRepository::class)->emailDiUtente((int)$u_id_curr) ?? '');
?>
<div class="card shadow-sm border-0 p-4 mt-4" id="log-email">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 border-bottom pb-3 mb-3">
        <h5 class="fw-bold text-primary m-0"><i class="fa fa-list-alt me-1"></i> Verifica invio email</h5>
        <form method="POST" class="d-flex gap-2 m-0">
            <?php csrf_field(); ?>
            <input aria-label="Email test" type="email" name="email_test" class="form-control form-control-sm" style="min-width:240px" placeholder="destinatario@unical.it" value="<?php echo htmlspecialchars($email_admin); ?>" required>
            <button type="submit" name="invia_email_test" class="btn btn-outline-primary btn-sm fw-bold text-nowrap"><i class="fa fa-paper-plane me-1"></i> Invia email di prova</button>
        </form>
        <form method="POST" class="m-0">
            <?php csrf_field(); ?>
            <button type="submit" name="invia_report_email" class="btn btn-outline-secondary btn-sm fw-bold text-nowrap" title="Ogni lunedì parte in automatico agli amministratori"><i class="fa fa-chart-simple me-1"></i> Invia ora il riepilogo settimanale</button>
        </form>
    </div>
    <p class="small text-muted mb-3">
        Ultimi 7 giorni: <span class="badge bg-success"><?php echo $stat_email['ok']; ?> accettate</span>
        <span class="badge bg-danger"><?php echo $stat_email['ko']; ?> fallite</span>.
        "Accettata" significa che il server SMTP ha preso in carico il messaggio; se non arriva, il problema è a valle (spam, filtri della casella).
    </p>
    <?php if (empty($log_email)): ?>
        <div class="text-muted small">Nessun invio registrato finora.</div>
    <?php else: ?>
        <div class="table-responsive" style="max-height:420px; overflow-y:auto;">
            <table class="table table-sm table-hover align-middle small m-0">
                <thead class="table-light" style="position:sticky; top:0;"><tr><th>Data</th><th>Destinatario</th><th>Oggetto</th><th>Esito</th></tr></thead>
                <tbody>
                <?php foreach ($log_email as $l): ?>
                    <tr>
                        <td class="text-nowrap"><?php echo date('d/m/Y H:i', strtotime($l['created_at'])); ?></td>
                        <td><?php echo htmlspecialchars($l['destinatario']); ?></td>
                        <td><?php echo htmlspecialchars($l['oggetto']); ?></td>
                        <td>
                            <?php if ((int)$l['esito'] === 1): ?>
                                <span class="badge bg-success">Inviata</span><?php if ($l['canale'] === 'mail()'): ?> <span class="badge bg-warning text-dark" title="<?php echo htmlspecialchars($l['errore'] ?? ''); ?>">via mail()</span><?php endif; ?>
                            <?php else: ?>
                                <span class="badge bg-danger">Fallita</span> <span class="text-danger"><?php echo htmlspecialchars($l['errore'] ?? ''); ?></span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php
// ---------------------------------------------------------------------
// BACKUP: stato dell'ultima esecuzione e configurazione (file .env del server)
// ---------------------------------------------------------------------
$bk = stato_backup();
$cfg_bk = [
    'NAS (BACKUP_NAS_PATH)' => env_valore('BACKUP_NAS_PATH') ?? '— non configurato',
    'Conservazione sul NAS' => (int)(env_valore('BACKUP_NAS_GIORNI') ?? 30) . ' giorni',
    'Email con l\'esito (BACKUP_EMAIL)' => env_valore('BACKUP_EMAIL') ?? '— non configurata',
    'Frequenza email' => env_valore('BACKUP_EMAIL_FREQUENZA') ?? 'settimanale (il lunedì)',
];
$icona_bk = fn($ok) => $ok === false ? '<i class="fa fa-circle-xmark text-danger me-1"></i>' : ($ok ? '<i class="fa fa-circle-check text-success me-1"></i>' : '<i class="fa fa-circle-info text-secondary me-1"></i>');
?>
<div class="card shadow-sm border-0 p-4 mt-4" id="backup">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 border-bottom pb-3 mb-3">
        <h5 class="fw-bold text-primary m-0"><i class="fa fa-database me-1"></i> Backup</h5>
        <div class="d-flex gap-2 flex-wrap">
            <a href="cron_backup.php" target="_blank" class="btn btn-outline-primary btn-sm fw-bold" data-confirm="Eseguire ora il backup completo? Può richiedere qualche minuto."><i class="fa fa-play me-1"></i> Esegui backup ora</a>
            <a href="cron_backup.php?email=1" target="_blank" class="btn btn-outline-secondary btn-sm fw-bold" data-confirm="Eseguire il backup e inviare subito l'email con l'esito?"><i class="fa fa-envelope me-1"></i> Backup + invio email</a>
        </div>
    </div>
    <div class="row g-4">
        <div class="col-lg-7">
            <?php if (!$bk): ?>
                <div class="alert alert-warning small mb-0"><i class="fa fa-triangle-exclamation me-1"></i> Nessun backup registrato. Pianifica <code>admin/cron_backup.php</code> ogni notte (vedi README) oppure avvialo con il pulsante.</div>
            <?php else: ?>
                <div class="mb-2">
                    <span class="badge <?php echo !empty($bk['ok']) ? 'bg-success' : 'bg-warning text-dark'; ?> fs-6"><?php echo !empty($bk['ok']) ? 'Ultimo backup riuscito' : 'Ultimo backup con problemi'; ?></span>
                    <span class="small text-muted ms-2"><?php echo date('d/m/Y H:i', strtotime($bk['data'])); ?></span>
                    <?php if (strtotime($bk['data']) < time() - 2 * 86400): ?><span class="badge bg-danger ms-1">più di 2 giorni fa: il cron è attivo?</span><?php endif; ?>
                </div>
                <ul class="list-unstyled small mb-0">
                    <?php foreach (($bk['righe'] ?? []) as [$ok_r, $msg_r]): ?>
                        <li class="mb-1"><?php echo $icona_bk($ok_r); ?><?php echo htmlspecialchars($msg_r); ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
        <div class="col-lg-5">
            <table class="table table-sm small mb-2">
                <?php foreach ($cfg_bk as $k_bk => $v_bk): ?>
                    <tr><th class="fw-semibold text-secondary" style="width:48%;"><?php echo htmlspecialchars($k_bk); ?></th><td><?php echo htmlspecialchars($v_bk); ?></td></tr>
                <?php endforeach; ?>
            </table>
            <div class="form-text">Questi valori si impostano nel file <code>.env</code> del server (non dal pannello, per sicurezza). Il database non viene mai spedito per email.</div>
        </div>
    </div>
</div>

<?php $ctrl = is_file(dirname(__DIR__) . '/cache/controllo_sito.json') ? (json_decode((string)file_get_contents(dirname(__DIR__) . '/cache/controllo_sito.json'), true) ?: []) : []; ?>
<div class="card shadow-sm border-0 p-4 mt-4" id="controllo">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 border-bottom pb-3 mb-3">
        <h5 class="fw-bold text-primary m-0"><i class="fa fa-heart-pulse me-1"></i> Controllo del sito</h5>
        <form method="POST" class="m-0">
            <?php csrf_field(); ?>
            <button type="submit" name="controlla_sito" value="1" class="btn btn-outline-primary btn-sm fw-bold" data-attesa="Controllo in corso…"><i class="fa fa-stethoscope me-1"></i> Controlla ora</button>
        </form>
    </div>
    <p class="small text-secondary">Ogni notte il cron controlla database, cartelle, spazio su disco, backup, email non partite, pagine pubbliche e file riservati. Se qualcosa non va gli amministratori ricevono un'email (al massimo una al giorno per gli stessi problemi) e un'altra quando torna tutto a posto.</p>
    <?php if (!$ctrl): ?>
        <div class="alert alert-secondary small mb-0">Nessun controllo eseguito finora: premi <strong>Controlla ora</strong>.</div>
    <?php else: ?>
        <div class="mb-2">
            <span class="badge <?php echo empty($ctrl['problemi']) ? 'bg-success' : 'bg-danger'; ?> fs-6"><?php echo empty($ctrl['problemi']) ? 'Tutto a posto' : (int)$ctrl['problemi'] . ' problemi'; ?></span>
            <span class="small text-muted ms-2">Ultimo controllo: <?php echo date('d/m/Y H:i', strtotime($ctrl['data'])); ?></span>
        </div>
        <ul class="list-unstyled small mb-0">
            <?php foreach (($ctrl['esiti'] ?? []) as $e_c): ?>
                <li class="mb-1"><?php echo $icona_bk($e_c['ok']); ?><?php echo htmlspecialchars($e_c['voce']); ?></li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</div>

<?php $mis_sis = \App\Core\App::per($conn)->get(\App\Sistema\MisureSistema::class); $fermi_sis = $mis_sis->compitiFermi(); $fd_sis = $mis_sis->giorniMediFirmaDirettore(); ?>
<div class="card shadow-sm border-0 p-4 mt-4" id="misure">
    <h5 class="fw-bold text-primary m-0 border-bottom pb-3 mb-3"><i class="fa fa-gauge-high me-1"></i> Misure da seguire nel tempo</h5>
    <p class="small text-secondary">Quattro numeri che dicono se il portale funziona per le persone: devono scendere o restare bassi. Sono solo conteggi.</p>
    <div class="row g-3">
        <div class="col-md-6"><div class="border rounded p-3 h-100"><div class="display-6 fw-bold"><?php echo $mis_sis->utentiSenzaEmailAffidabile(); ?></div>
            <div class="small text-secondary">Persone senza un'email affidabile (mancante, oppure scelta da loro e mai verificata): non ricevono gli avvisi.</div></div></div>
        <div class="col-md-6"><div class="border rounded p-3 h-100"><div class="display-6 fw-bold"><?php echo $fd_sis['giorni'] === null ? '—' : number_format($fd_sis['giorni'], 1, ',', ''); ?></div>
            <div class="small text-secondary">Giorni medi tra l'invio al Direttore e la sua firma (su <?php echo (int)$fd_sis['n']; ?> documenti firmati: lettere di tutorato e convenzioni di tesi).</div></div></div>
        <div class="col-md-6"><div class="border rounded p-3 h-100"><div class="display-6 fw-bold"><?php echo $mis_sis->incarichiConRegistroVuoto(); ?></div>
            <div class="small text-secondary">Incarichi di tutorato firmati con il registro delle attività ancora vuoto.</div></div></div>
        <div class="col-md-6"><div class="border rounded p-3 h-100"><div class="fw-bold mb-1">Compiti fermi da più di <?php echo \App\Sistema\MisureSistema::GIORNI_FERMI; ?> giorni</div>
            <ul class="list-unstyled small mb-0"><?php foreach ($fermi_sis as $f_sis): ?><li><span class="fw-bold"><?php echo (int)$f_sis['n']; ?></span> · <?php echo htmlspecialchars($f_sis['titolo']); ?></li><?php endforeach; ?></ul></div></div>
    </div>
</div>

<?php require_once 'admin_footer.php'; ?>
