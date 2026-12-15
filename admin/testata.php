<?php
// testata.php - Personalizzazione Testata, Logo e Firma Attestati
require_once 'admin_header.php';

// Controllo Permessi RBAC (vale anche per i POST): amministratori, «Modulo Sito pubblico» o «Menu, testata e home».
// L'organizzazione proposta e il Backup restano degli amministratori.
if (!$puo_sito_menu) nega_accesso_pannello("Accesso negato. Questa sezione è riservata a chi cura menu, testata e home del sito.");

// L'annuncio della home è l'unico testo stampato come HTML (index.php): chi non è amministratore non può farci girare codice nel browser di un
// amministratore, quindi ciò che cambia passa dalla lista ammessa. Gli altri testi di testata e piè di pagina escono già con l'escape.
$ripulito = static fn (string $nuovo, string $prima): string => $is_full_admin || $nuovo === $prima ? $nuovo : \App\Portale\TestoSemplice::ripulisci($nuovo);

function admin_redirect($url) {
    vai_a($url);
}


// ── POST: organizzazione proposta del sito (home e menu per pubblico) e ripristino ──
if (isset($_POST['applica_organizzazione']) && $is_full_admin) {
    csrf_verify($_POST['csrf_token'] ?? '');
    $n_menu = applica_organizzazione_proposta($conn, trim(($utente_admin['nome'] ?? '') . ' ' . ($utente_admin['cognome'] ?? '')), !empty($_POST['org_home']), !empty($_POST['org_menu']));
    registra_log_audit($conn, "Organizzazione proposta applicata", ["Home" => !empty($_POST['org_home']) ? 'sì' : 'no', "Voci di menu" => $n_menu]);
    flash_set("Organizzazione applicata" . ($n_menu ? " ($n_menu voci di menu)" : '') . ". Controlla il sito: se non ti convince, «Ripristina com'era» rimette home e menu precedenti.");
    admin_redirect("testata.php?p_id=$filtro_p&sezione=widgets");
}
if ((isset($_POST['crea_menu_nascosto']) || isset($_POST['mostra_menu_proposto'])) && $is_full_admin) {
    csrf_verify($_POST['csrf_token'] ?? '');
    $autore_m = trim(($utente_admin['nome'] ?? '') . ' ' . ($utente_admin['cognome'] ?? ''));
    if (isset($_POST['crea_menu_nascosto'])) {
        $n_m = crea_menu_proposto_nascosto($conn, $autore_m);
        if ($n_m) registra_log_audit($conn, "Menu proposto creato nascosto", ["Voci" => $n_m]);
        flash_set($n_m ? "Create $n_m voci del menu proposto, nascoste: il sito non cambia. Le vedi in Menu del sito; quando vuoi, «Mostra il menu proposto»." : "Le voci del menu proposto sono già state create.", $n_m ? 'success' : 'warning');
    } else {
        $ok_m = mostra_menu_proposto($conn, $autore_m);
        if ($ok_m) registra_log_audit($conn, "Menu proposto mostrato", []);
        flash_set($ok_m ? "Menu proposto visibile; le voci che comprende sono nascoste (non cancellate). «Ripristina com'era» lo rimette come prima." : "Crea prima le voci del menu proposto.", $ok_m ? 'success' : 'warning');
    }
    admin_redirect("testata.php?p_id=$filtro_p&sezione=widgets");
}
if (isset($_POST['ripristina_organizzazione']) && $is_full_admin) {
    csrf_verify($_POST['csrf_token'] ?? '');
    $ok_r = ripristina_organizzazione($conn);
    if ($ok_r) registra_log_audit($conn, "Organizzazione del sito ripristinata", []);
    flash_set($ok_r ? "Home e menu ripristinati com'erano." : "Nessuna copia da ripristinare.", $ok_r ? 'success' : 'warning');
    admin_redirect("testata.php?p_id=$filtro_p&sezione=widgets");
}

// ── POST: salva configurazione widget ────────────────────────────────────────
if (isset($_POST['save_widgets_home'])) {
    csrf_verify($_POST['csrf_token'] ?? '');
    $widgets_arr = [
        'slideshow'       => isset($_POST['w_slideshow'])       ? 1 : 0,
        'prossimi_eventi' => isset($_POST['w_prossimi_eventi']) ? 1 : 0,
        'card_aree'       => isset($_POST['w_card_aree'])       ? 1 : 0,
        'annunci'         => isset($_POST['w_annunci'])         ? 1 : 0,
        'statistiche'     => isset($_POST['w_statistiche'])     ? 1 : 0,
        'mia_prenotazione'=> isset($_POST['w_mia_prenotazione']) ? 1 : 0,
        'ultimi_posti'    => isset($_POST['w_ultimi_posti'])    ? 1 : 0,
        'percorsi'        => isset($_POST['w_percorsi'])        ? 1 : 0,
        'agenda'          => isset($_POST['w_agenda'])          ? 1 : 0,
        'scadenze'        => isset($_POST['w_scadenze'])        ? 1 : 0,
        'notizie'         => isset($_POST['w_notizie'])         ? 1 : 0,
        'app'             => isset($_POST['w_app'])             ? 1 : 0,
        'telefono'        => isset($_POST['w_telefono'])        ? 1 : 0,
        'ordine'         => isset($_POST['ordine']) && is_array($_POST['ordine']) ? array_map('strval', $_POST['ordine']) : [],
        'aree_colonne'    => (int)($_POST['aree_colonne'] ?? 2),
        'aree_max'        => (int)($_POST['aree_max'] ?? 0),
        'eventi_num'      => (int)($_POST['eventi_num'] ?? 8),
        'eventi_layout'   => (string)($_POST['eventi_layout'] ?? 'scroll'),
    ];
    // Normalizza (valori ammessi, ordine valido) prima di salvare
    $widgets_arr = get_widgets_home(['widgets_home' => json_encode($widgets_arr)]);
    $wj  = json_encode($widgets_arr);
    $ann = $ripulito(trim($_POST['annuncio_home'] ?? ''), trim((string)($cfg_p['annuncio_home'] ?? '')));
    $ann_col = preg_replace('/[^a-z]/', '', $_POST['annuncio_colore'] ?? 'info');
    \App\Core\App::get(\App\Portale\ConfigurazioneRepository::class)->salvaHome((string)$wj, $ann, (string)$ann_col);
    if (function_exists('invalidate_configurazione_portale_cache')) invalidate_configurazione_portale_cache();
    flash_set("Configurazione widget home salvata!");
    admin_redirect("testata.php?p_id=$filtro_p&sezione=widgets");
}

if (isset($_POST['add_slide'])) {
    csrf_verify($_POST['csrf_token'] ?? '');
    if (isset($_FILES['slide_img']) && $_FILES['slide_img']['error'] === UPLOAD_ERR_OK) {
        $upload_dir = dirname(__DIR__) . '/uploads/slide_home/';
        if (!is_dir($upload_dir)) mkdir($upload_dir, 0775, true);
        $fn = secure_upload($_FILES['slide_img'], $upload_dir, ['jpg','jpeg','png','gif','webp'], ['image/jpeg','image/png','image/gif','image/webp']);
        if ($fn) {
            \App\Core\App::get(\App\Infrastructure\Storage\Immagini::class)->riduci($upload_dir . $fn); // foto più leggere: la home le carica tutte
            $link_slide = trim($_POST['slide_link'] ?? '');
            $link_tolto = !$is_full_admin && !\App\Portale\TestoSemplice::indirizzoSicuro($link_slide);
            \App\Core\App::get(\App\Portale\ConfigurazioneRepository::class)->aggiungiSlide('uploads/slide_home/' . $fn, trim($_POST['slide_titolo'] ?? ''), trim($_POST['slide_sottotitolo'] ?? ''), $link_tolto ? '' : $link_slide);
            flash_set($link_tolto ? "Slide aggiunta senza il link: l'indirizzo non è ammesso." : "Slide aggiunta!", $link_tolto ? 'warning' : 'success');
        } else {
            flash_set("Errore upload immagine.", 'danger');
        }
    }
    admin_redirect("testata.php?p_id=$filtro_p&sezione=slideshow");
}

if (isset($_POST['ottimizza_slide'])) {
    csrf_verify($_POST['csrf_token'] ?? '');
    $imm = \App\Core\App::get(\App\Infrastructure\Storage\Immagini::class);
    if (!$imm->disponibile()) {
        flash_set("Su questo server non si possono ridurre le immagini (manca l'estensione GD).", 'danger');
    } else {
        $r = $imm->riduciCartella(dirname(__DIR__) . '/uploads/slide_home');
        registra_log_audit($conn, 'Home: immagini delle slide alleggerite', $r);
        flash_set("Immagini controllate: {$r['viste']}, alleggerite {$r['ridotte']}, risparmiati " . round($r['byte'] / 1048576, 1) . ' MB.');
    }
    admin_redirect("testata.php?p_id=$filtro_p&sezione=slideshow");
}

if (isset($_POST['delete_slide'])) {
    csrf_verify($_POST['csrf_token'] ?? '');
    $sid = (int)$_POST['slide_id'];
    $immagine_slide = \App\Core\App::get(\App\Portale\ConfigurazioneRepository::class)->immagineSlide($sid);
    if (\App\Core\App::get(\App\Portale\ConfigurazioneRepository::class)->esisteSlide($sid)) {
        $file_path = dirname(__DIR__) . '/' . $immagine_slide;
        if (file_exists($file_path)) \App\Core\File::togli($file_path);
        \App\Core\App::get(\App\Portale\ConfigurazioneRepository::class)->eliminaSlide($sid);
        flash_set("Slide eliminata.");
    }
    admin_redirect("testata.php?p_id=$filtro_p&sezione=slideshow");
}

if (isset($_POST['toggle_slide'])) {
    csrf_verify($_POST['csrf_token'] ?? '');
    $sid = (int)$_POST['slide_id'];
    \App\Core\App::get(\App\Portale\ConfigurazioneRepository::class)->alternaSlide($sid);
    admin_redirect("testata.php?p_id=$filtro_p&sezione=slideshow");
}

if (isset($_POST['save_slide_ordini'])) {
    csrf_verify($_POST['csrf_token'] ?? '');
    if (!empty($_POST['ordini']) && is_array($_POST['ordini'])) {
        foreach ($_POST['ordini'] as $sid => $ord) {
            \App\Core\App::get(\App\Portale\ConfigurazioneRepository::class)->impostaOrdineSlide((int)$sid, (int)$ord);
        }
        flash_set("Ordine salvato!");
    }
    admin_redirect("testata.php?p_id=$filtro_p&sezione=slideshow");
}

if (isset($_POST['save_portal_header'])) {
    csrf_verify($_POST['csrf_token'] ?? '');
    $testi_testata = [
        'nome_portale' => (string)($_POST['nome_portale'] ?? ''),
        'sottotitolo_portale' => (string)($_POST['sottotitolo_portale'] ?? ''),
        'descrizione_portale' => (string)($_POST['descrizione_portale'] ?? ''),
        'colore_menu_bg' => (string)($_POST['colore_menu_bg'] ?? '#ffffff'),
        'colore_menu_testo' => (string)($_POST['colore_menu_testo'] ?? '#334155'),
        // Campi Footer - Colonna Sinistra
        'footer_nome_dipartimento' => (string)($_POST['footer_nome_dipartimento'] ?? ''),
        'footer_indirizzo' => (string)($_POST['footer_indirizzo'] ?? ''),
        'footer_contatti' => (string)($_POST['footer_contatti'] ?? ''),
        // Campi Footer - Colonna Destra e Base
        'footer_realizzato_da' => (string)($_POST['footer_realizzato_da'] ?? ''),
        'footer_assistenza' => (string)($_POST['footer_assistenza'] ?? ''),
        'footer_copyright' => (string)($_POST['footer_copyright'] ?? ''),
    ];
    // Link alla dichiarazione di accessibilità (form.agid.gov.it): solo indirizzi http(s); se non è valido si tiene quello già salvato
    $url_acc = trim((string)($_POST['url_accessibilita'] ?? ''));
    if ($url_acc === '' || (preg_match('#^https?://#i', $url_acc) && filter_var($url_acc, FILTER_VALIDATE_URL))) {
        $testi_testata['url_accessibilita'] = mb_substr($url_acc, 0, 500);
    } else {
        flash_set("Il link alla dichiarazione di accessibilità non è un indirizzo valido (deve cominciare con https://): non l'ho salvato.", 'warning');
    }
    if (!$is_full_admin) {
        // i due colori finiscono nello stile della pagina: solo colori veri
        $testi_testata['colore_menu_bg'] = colore_valido($testi_testata['colore_menu_bg'], colore_valido($cfg_p['colore_menu_bg'] ?? '', '#ffffff'));
        $testi_testata['colore_menu_testo'] = colore_valido($testi_testata['colore_menu_testo'], colore_valido($cfg_p['colore_menu_testo'] ?? '', '#334155'));
    }
    $immagini_testata = [];
    $upload_dir = dirname(__DIR__) . '/uploads/';
    if (isset($_FILES['logo_file'])) {
        $fn = secure_upload($_FILES['logo_file'], $upload_dir, ['jpg','jpeg','png','gif','webp'], ['image/jpeg','image/png','image/gif','image/webp']);
        if ($fn) $immagini_testata['logo_path'] = "uploads/$fn";
    }

    if (!isset($immagini_testata['logo_path']) && isset($_POST['rimuovi_logo'])) $immagini_testata['logo_path'] = '';
    // Logo per il telefono (mostrato accanto al nome del portale sugli schermi piccoli)
    if (isset($_FILES['logo_mobile_file'])) {
        $fn = secure_upload($_FILES['logo_mobile_file'], $upload_dir, ['jpg','jpeg','png','gif','webp'], ['image/jpeg','image/png','image/gif','image/webp']);
        if ($fn) $immagini_testata['logo_mobile_path'] = "uploads/$fn";
        elseif (isset($_POST['rimuovi_logo_mobile'])) $immagini_testata['logo_mobile_path'] = '';
    }

    if (isset($_FILES['favicon_file'])) {
        $fn = secure_upload($_FILES['favicon_file'], $upload_dir, ['ico','png'], ['image/x-icon','image/vnd.microsoft.icon','image/png']);
        if ($fn) $immagini_testata['favicon_path'] = "uploads/$fn";
    }

    \App\Core\App::get(\App\Portale\ConfigurazioneRepository::class)->salvaTestata($testi_testata, $immagini_testata);

    // Fase 3: invalida subito la cache locale delle impostazioni portale, altrimenti
    // header.php/footer.php mostrerebbero i vecchi valori fino alla scadenza naturale (5 min).
    if (function_exists('invalidate_configurazione_portale_cache')) {
        invalidate_configurazione_portale_cache();
    }

    flash_set("Configurazione Globale salvata con successo!");
    admin_redirect("testata.php?p_id=$filtro_p");
}
?>

<!-- FRONT-END DELLA PAGINA -->
<?php
$_st = $_GET['sezione'] ?? 'testata';
$_tmap = ['testata'=>'','slideshow'=>'','widgets'=>''] + ($is_full_admin ? ['backup'=>''] : []); // il Backup è solo degli amministratori
$_tmap[array_key_exists($_st, $_tmap) ? $_st : 'testata'] = 'active show';
?>
<div class="d-flex align-items-center mb-3 gap-2">
    <div><h1 class="pn-titolo"><i class="fa fa-cog me-2 text-danger" aria-hidden="true"></i>Configurazione globale</h1><p class="pn-aiuto">Nome, logo, colori e testi che compaiono su tutto il sito.</p></div>
</div>

<ul class="nav nav-tabs mb-0" id="testataTabs" role="tablist">
    <li class="nav-item"><a class="nav-link <?php echo strpos($_tmap['testata'],'active')!==false?'active':''; ?>" data-bs-toggle="tab" href="#tab-testata" role="tab"><i class="fa fa-heading me-1"></i>Testata &amp; Footer</a></li>
    <li class="nav-item"><a class="nav-link <?php echo strpos($_tmap['slideshow'],'active')!==false?'active':''; ?>" data-bs-toggle="tab" href="#tab-slideshow" role="tab"><i class="fa fa-images me-1"></i>Slideshow</a></li>
    <li class="nav-item"><a class="nav-link <?php echo strpos($_tmap['widgets'],'active')!==false?'active':''; ?>" data-bs-toggle="tab" href="#tab-widgets" role="tab"><i class="fa fa-puzzle-piece me-1"></i>Widget Home</a></li>
    <?php if ($is_full_admin): ?><li class="nav-item"><a class="nav-link <?php echo strpos($_tmap['backup'],'active')!==false?'active':''; ?>" data-bs-toggle="tab" href="#tab-backup" role="tab"><i class="fa fa-database me-1"></i>Backup</a></li><?php endif; ?>
</ul>

<div class="tab-content border border-top-0 rounded-bottom bg-white shadow-sm p-4">

<!-- ===== TAB: TESTATA & FOOTER ===== -->
<div class="tab-pane fade <?php echo $_tmap['testata']; ?>" id="tab-testata" role="tabpanel">
    <h5 class="fw-bold text-danger border-bottom pb-2 mb-4">Personalizzazione Testata</h5>
    <form method="POST" enctype="multipart/form-data">
        <?php csrf_field(); ?>
        <div class="row g-4 mb-4">
            <div class="col-md-6">
                <label class="form-label small fw-bold">Nome Portale (es. MyDiBEST)</label>
                <input aria-label="Nome Portale (es. MyDiBEST)" type="text" name="nome_portale" class="form-control" value="<?php echo htmlspecialchars($cfg_p['nome_portale'] ?? ''); ?>" required>
            </div>
            <div class="col-md-6">
                <label class="form-label small fw-bold">Sottotitolo Testata</label>
                <input aria-label="Sottotitolo Testata" type="text" name="sottotitolo_portale" class="form-control" value="<?php echo htmlspecialchars($cfg_p['sottotitolo_portale'] ?? ''); ?>">
            </div>
            
            <div class="col-md-6">
                <label for="c-logo-file" class="form-label small fw-bold">Logo principale (intestazione da computer)</label>
                <input id="c-logo-file" type="file" name="logo_file" class="form-control" accept="image/png,image/webp,image/jpeg">
                <div class="form-text">PNG o WEBP <strong>bianco su sfondo trasparente</strong>, orizzontale (es. logo Unical + Dipartimento). Sotto compare il nome del portale.</div>
                <?php if(!empty($cfg_p['logo_path'])): ?>
                    <div class="mt-2 p-2 border rounded bg-light d-flex align-items-center gap-3 flex-wrap">
                        <span class="ui-bg-rosso ui-p-8-12 ui-r-6 ui-d-inline-flex"><img class="ui-h-40 ui-maxw-320 ui-of-contain" src="../<?php echo htmlspecialchars($cfg_p['logo_path']); ?>" alt="Logo principale attuale"></span>
                        <div class="form-check m-0"><input class="form-check-input" type="checkbox" name="rimuovi_logo" id="rimuoviLogo" value="1"><label class="form-check-label small text-danger fw-bold" for="rimuoviLogo">Rimuovi</label></div>
                    </div>
                <?php endif; ?>
            </div>

            <div class="col-md-6">
                <label for="c-logo-mobile-file" class="form-label small fw-bold">Logo mobile (intestazione da telefono)</label>
                <input id="c-logo-mobile-file" type="file" name="logo_mobile_file" class="form-control" accept="image/png,image/webp,image/jpeg">
                <div class="form-text">Logo compatto, quasi quadrato (es. il simbolo Unical), <strong>bianco su sfondo trasparente</strong>: da telefono compare accanto al nome del portale. Se manca si usa il logo principale ridotto.</div>
                <?php if(!empty($cfg_p['logo_mobile_path'])): ?>
                    <div class="mt-2 p-2 border rounded bg-light d-flex align-items-center gap-3 flex-wrap">
                        <span class="ui-bg-rosso ui-p-8-12 ui-r-6 ui-d-inline-flex"><img class="ui-h-40 ui-maxw-160 ui-of-contain" src="../<?php echo htmlspecialchars($cfg_p['logo_mobile_path']); ?>" alt="Logo mobile attuale"></span>
                        <div class="form-check m-0"><input class="form-check-input" type="checkbox" name="rimuovi_logo_mobile" id="rimuoviLogoMob" value="1"><label class="form-check-label small text-danger fw-bold" for="rimuoviLogoMob">Rimuovi</label></div>
                    </div>
                <?php endif; ?>
            </div>

            <div class="col-md-6">
                <label for="c-favicon-file" class="form-label small fw-bold">Upload Favicon (Icona browser)</label>
                <input id="c-favicon-file" type="file" name="favicon_file" class="form-control" accept="image/x-icon,image/vnd.microsoft.icon,image/png,.ico">
            </div>
            
            <div class="col-md-3">
                <label class="form-label small fw-bold">Sfondo Menu</label>
                <input aria-label="Sfondo Menu" type="color" name="colore_menu_bg" class="form-control form-control-color w-100" value="<?php echo htmlspecialchars($cfg_p['colore_menu_bg'] ?? '#ffffff'); ?>">
            </div>
            <div class="col-md-3">
                <label class="form-label small fw-bold">Testo Menu</label>
                <input aria-label="Testo Menu" type="color" name="colore_menu_testo" class="form-control form-control-color w-100" value="<?php echo htmlspecialchars($cfg_p['colore_menu_testo'] ?? '#334155'); ?>">
            </div>
            
            <div class="col-12">
                <label for="c-descrizione-portale" class="form-label small fw-bold">Descrizione della Testata (Opzionale)</label>
                <textarea id="c-descrizione-portale" name="descrizione_portale" class="form-control editor-html" rows="3"><?php echo htmlspecialchars($cfg_p['descrizione_portale'] ?? ''); ?></textarea>
            </div>
        </div>

        <div class="p-3 bg-light border border-info rounded shadow-sm mb-4">
            <h6 class="fw-bold text-info border-bottom border-info pb-2 mb-3"><i class="fa fa-layer-group me-1"></i> Impostazioni Footer</h6>
            <div class="row g-4">
                <!-- Colonna Sinistra -->
                <div class="col-md-6 border-end">
                    <strong class="d-block mb-2 text-dark">Colonna Sinistra (Dipartimento)</strong>
                    <div class="mb-3">
                        <label class="form-label fw-bold small text-secondary">Nome Dipartimento</label>
                        <input aria-label="Nome Dipartimento" type="text" name="footer_nome_dipartimento" class="form-control" value="<?php echo htmlspecialchars($cfg_p['footer_nome_dipartimento'] ?? ''); ?>">
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold small text-secondary">Indirizzo Fisico</label>
                        <input aria-label="Indirizzo Fisico" type="text" name="footer_indirizzo" class="form-control" value="<?php echo htmlspecialchars($cfg_p['footer_indirizzo'] ?? ''); ?>">
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold small text-secondary">Email e Contatti</label>
                        <input aria-label="Email e Contatti" type="text" name="footer_contatti" class="form-control" value="<?php echo htmlspecialchars($cfg_p['footer_contatti'] ?? ''); ?>">
                    </div>
                </div>

                <!-- Colonna Destra -->
                <div class="col-md-6">
                    <strong class="d-block mb-2 text-dark">Colonna Destra (Crediti)</strong>
                    <div class="mb-3">
                        <label class="form-label fw-bold small text-secondary">Testo "Realizzato da"</label>
                        <input aria-label="Testo &quot;Realizzato da&quot;" type="text" name="footer_realizzato_da" class="form-control" value="<?php echo htmlspecialchars($cfg_p['footer_realizzato_da'] ?? ''); ?>">
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold small text-secondary">Email Assistenza</label>
                        <input aria-label="Email Assistenza" type="text" name="footer_assistenza" class="form-control" value="<?php echo htmlspecialchars($cfg_p['footer_assistenza'] ?? ''); ?>">
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold small text-secondary" for="c-url-accessibilita">Link alla dichiarazione di accessibilità</label>
                        <input type="url" id="c-url-accessibilita" name="url_accessibilita" class="form-control" placeholder="https://form.agid.gov.it/view/…" maxlength="500" value="<?php echo htmlspecialchars($cfg_p['url_accessibilita'] ?? ''); ?>">
                        <div class="form-text">L'indirizzo della dichiarazione pubblicata su form.agid.gov.it. Se resta vuoto, nel piè di pagina del sito non compare nessun link.</div>
                    </div>
                    <div class="mb-3 border-top pt-3">
                        <label class="form-label fw-bold small text-secondary">Testo Copyright (Barra grigia inferiore)</label>
                        <input aria-label="Testo Copyright (Barra grigia inferiore)" type="text" name="footer_copyright" class="form-control" value="<?php echo htmlspecialchars($cfg_p['footer_copyright'] ?? ''); ?>">
                    </div>
                </div>
            </div>
        </div>

        <div class="text-end">
            <button type="submit" name="save_portal_header" data-tinymce-salva class="btn btn-danger fw-bold px-4 py-2">
                <i class="fa fa-save me-1"></i> Salva Configurazione Globale
            </button>
        </div>
    </form>
</div><!-- /tab-testata -->

<!-- ===== TAB: SLIDESHOW ===== -->
<div class="tab-pane fade <?php echo $_tmap['slideshow']; ?>" id="tab-slideshow" role="tabpanel">
    <h5 class="fw-bold text-success border-bottom pb-2 mb-4"><i class="fa fa-images me-2"></i>Slideshow Home — Foto Dipartimento / Eventi</h5>
    <p class="text-secondary small mb-4">Le slide attive appaiono in un carousel in cima alla home page. Dimensione consigliata: <strong>1400×500 px</strong>, formato JPG/PNG/WebP. Le foto caricate vengono ridotte a 1600 px di lato massimo per tenere la home leggera.</p>
    <form method="POST" class="mb-3"><?php csrf_field(); ?>
        <button type="submit" name="ottimizza_slide" value="1" class="btn btn-outline-secondary btn-sm"><i class="fa fa-compress me-1" aria-hidden="true"></i>Alleggerisci le immagini già caricate</button>
        <span class="text-secondary small ms-2">Riduce le foto più pesanti (oltre 600 KB o 1600 px): la pagina si apre più in fretta, soprattutto da telefono.</span>
    </form>

    <?php
    $slides = [];
    $slides = \App\Core\App::get(\App\Portale\ConfigurazioneRepository::class)->slide();
    ?>

    <!-- Lista slide esistenti -->
    <?php if (!empty($slides)): ?>
    <form method="POST" class="mb-4">
        <?php csrf_field(); ?>
        <div class="table-responsive">
            <table class="table table-hover align-middle small mb-2">
                <thead class="table-dark">
                    <tr>
                        <th class="ui-w-120">Anteprima</th>
                        <th>Titolo / Sottotitolo</th>
                        <th class="ui-w-80">Ordine</th>
                        <th class="text-center ui-w-80">Attiva</th>
                        <th class="ui-w-60"></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($slides as $s): ?>
                    <tr class="<?php echo $s['attiva'] ? '' : 'table-secondary opacity-50'; ?>">
                        <td>
                            <?php
                                $abs_img = dirname(__DIR__) . '/' . $s['immagine_path'];
                                $img_ok  = file_exists($abs_img);
                            ?>
                            <?php if ($img_ok): ?>
                            <img class="ui-h-55 ui-w-100 ui-of-cover ui-r-6" src="../<?php echo htmlspecialchars($s['immagine_path']); ?>" alt="">
                            <?php else: ?>
                            <div class="text-muted small text-center p-1 ui-w-100 ui-h-55 ui-r-6 ui-d-flex ui-ai-center ui-jc-center" style="background:#e2e8f0;"><i class="fa fa-image fs-5"></i></div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div class="fw-bold"><?php echo htmlspecialchars($s['titolo'] ?: '—'); ?></div>
                            <div class="text-muted"><?php echo htmlspecialchars($s['sottotitolo'] ?: ''); ?></div>
                            <?php if (!empty($s['link'])): ?>
                                <div class="small text-primary"><i class="fa fa-link me-1"></i><?php echo htmlspecialchars($s['link']); ?></div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <input type="number" aria-label="Ordine" name="ordini[<?php echo $s['id']; ?>]" value="<?php echo (int)$s['ordine']; ?>" class="form-control form-control-sm text-center ui-w-65" min="0">
                        </td>
                        <td class="text-center">
                            <form method="POST" class="d-inline">
                                <?php csrf_field(); ?>
                                <input type="hidden" name="slide_id" value="<?php echo $s['id']; ?>">
                                <button type="submit" name="toggle_slide" class="btn btn-sm <?php echo $s['attiva'] ? 'btn-success' : 'btn-outline-secondary'; ?>" title="<?php echo $s['attiva'] ? 'Attiva' : 'Disattivata'; ?>">
                                    <i class="fa <?php echo $s['attiva'] ? 'fa-eye' : 'fa-eye-slash'; ?>"></i>
                                </button>
                            </form>
                        </td>
                        <td>
                            <form method="POST" class="d-inline" data-conferma="Eliminare questa slide?">
                                <?php csrf_field(); ?>
                                <input type="hidden" name="slide_id" value="<?php echo $s['id']; ?>">
                                <button type="submit" name="delete_slide" class="btn btn-sm btn-outline-danger"><i class="fa fa-trash"></i></button>
                            </form>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <button type="submit" name="save_slide_ordini" class="btn btn-outline-primary btn-sm fw-bold">
            <i class="fa fa-sort me-1"></i> Salva Ordine
        </button>
    </form>
    <?php else: ?>
        <div class="alert alert-info"><i class="fa fa-info-circle me-2"></i> Nessuna slide caricata. Aggiungi la prima qui sotto.</div>
    <?php endif; ?>

    <!-- Form aggiunta nuova slide -->
    <div class="p-3 border rounded bg-light shadow-sm">
        <h6 class="fw-bold text-dark mb-3"><i class="fa fa-plus-circle text-success me-1"></i> Aggiungi Nuova Slide</h6>
        <form method="POST" enctype="multipart/form-data">
            <?php csrf_field(); ?>
            <div class="row g-3">
                <div class="col-md-4">
                    <label for="c-slide-img" class="form-label small fw-bold">Immagine <span class="text-danger">*</span></label>
                    <input id="c-slide-img" type="file" name="slide_img" class="form-control" accept="image/*" required>
                </div>
                <div class="col-md-3">
                    <label for="c-slide-titolo" class="form-label small fw-bold">Titolo (opzionale)</label>
                    <input id="c-slide-titolo" type="text" name="slide_titolo" class="form-control" placeholder="es. Welcome Week 2026">
                </div>
                <div class="col-md-3">
                    <label for="c-slide-sottotitolo" class="form-label small fw-bold">Sottotitolo (opzionale)</label>
                    <input id="c-slide-sottotitolo" type="text" name="slide_sottotitolo" class="form-control" placeholder="es. Scopri il programma">
                </div>
                <div class="col-md-2">
                    <label for="c-slide-link" class="form-label small fw-bold">Link (opzionale)</label>
                    <input id="c-slide-link" type="text" name="slide_link" class="form-control" placeholder="es. welcome.php">
                </div>
                <div class="col-12">
                    <button type="submit" name="add_slide" class="btn btn-success fw-bold">
                        <i class="fa fa-upload me-1"></i> Carica Slide
                    </button>
                </div>
            </div>
        </form>
    </div>
</div><!-- /tab-slideshow -->

<!-- ===== TAB: WIDGET HOME ===== -->
<?php
$cfg_w = get_configurazione_portale($conn);
$widgets_cur = get_widgets_home($cfg_w);
?>
<div class="tab-pane fade <?php echo $_tmap['widgets']; ?>" id="tab-widgets" role="tabpanel">
    <h5 class="fw-bold text-primary border-bottom pb-2 mb-4"><i class="fa fa-puzzle-piece me-2"></i>Widget Home Page</h5>
    <p class="text-secondary small mb-4">Scegli quali sezioni mostrare nella home pubblica e <strong>trascinale</strong> <i class="fa fa-grip-vertical"></i> per cambiarne l'ordine. Le modifiche sono visibili appena salvi.</p>

    <?php if ($is_full_admin): $copia_org = ultima_copia_configurazione($conn); ?>
    <div class="card border-0 shadow-sm mb-4 ui-bsx-4-smeraldo"><div class="card-body">
        <h6 class="fw-bold mb-1"><i class="fa fa-wand-magic-sparkles me-1 text-success" aria-hidden="true"></i>Organizzazione proposta: il sito per pubblico</h6>
        <p class="small text-secondary mb-2">Home con <strong>Cosa vuoi fare?</strong> (i pulsanti dell'app), <strong>agenda</strong> con gli ambiti e <strong>scadenze</strong> della modulistica; menu <strong>Home · Orientamento · Studenti · Eventi e seminari · Area riservata</strong> (le altre voci già presenti, es. Link utili, restano in fondo). Prima di applicarla viene salvata una copia: si torna indietro con un clic.</p>
        <form method="POST" class="d-flex flex-wrap gap-3 align-items-center"><?php csrf_field(); ?>
            <label class="form-check m-0"><input class="form-check-input" type="checkbox" name="org_home" value="1" checked> home</label>
            <label class="form-check m-0"><input class="form-check-input" type="checkbox" name="org_menu" value="1" checked> menu</label>
            <button type="submit" name="applica_organizzazione" value="1" class="btn btn-sm btn-success fw-bold" data-confirm="Applicare la nuova organizzazione di home e menu? Viene salvata una copia per tornare indietro."><i class="fa fa-check me-1" aria-hidden="true"></i>Applica</button>
            <a class="btn btn-sm btn-outline-secondary" href="../orientamento.php" target="_blank" rel="noopener">Vedi la pagina Orientamento</a>
            <a class="btn btn-sm btn-outline-secondary" href="../agenda.php" target="_blank" rel="noopener">Vedi l'agenda</a>
        </form>
        <div class="border-top mt-3 pt-2">
            <?php $voci_prop = voci_menu_proposto($conn); ?>
            <div class="small fw-bold mb-1">Solo il menu, per gradi</div>
            <form method="POST" class="d-flex flex-wrap gap-2 align-items-center small"><?php csrf_field(); ?>
                <?php if (!$voci_prop): ?>
                    <span class="text-secondary">Crea le voci del menu proposto <strong>nascoste</strong>: il sito non cambia finché non le mostri.</span>
                    <button type="submit" name="crea_menu_nascosto" value="1" class="btn btn-sm btn-outline-success fw-bold"><i class="fa fa-eye-slash me-1" aria-hidden="true"></i>Crea le voci nascoste</button>
                <?php else: ?>
                    <span class="text-secondary"><i class="fa fa-check text-success me-1" aria-hidden="true"></i>Voci del menu proposto create (<?php echo \App\Core\App::get(\App\Portale\MenuRepository::class)->quanteVisibili(array_map('intval', $voci_prop)); ?> di <?php echo count($voci_prop); ?> visibili). Puoi mostrarle una per una da <a href="menu.php?p_id=<?php echo (int)$filtro_p; ?>">Menu del sito</a> o tutte insieme:</span>
                    <button type="submit" name="mostra_menu_proposto" value="1" class="btn btn-sm btn-success fw-bold" data-confirm="Mostrare il menu proposto? Le voci attuali che comprende (aree, archivio) vengono nascoste, non cancellate; si torna indietro con «ripristina com'era»."><i class="fa fa-eye me-1" aria-hidden="true"></i>Mostra il menu proposto</button>
                <?php endif; ?>
            </form>
        </div>
        <?php if ($copia_org): ?>
        <form method="POST" class="mt-2 small"><?php csrf_field(); ?>Copia del <?php echo date('d/m/Y H:i', strtotime($copia_org['creata_il'])); ?><?php echo $copia_org['autore'] !== '' ? ' (' . htmlspecialchars($copia_org['autore']) . ')' : ''; ?>:
            <button type="submit" name="ripristina_organizzazione" value="1" class="btn btn-sm btn-link p-0 align-baseline" data-confirm="Rimettere home e menu com'erano prima?">ripristina com'era</button></form>
        <?php endif; ?>
    </div></div>
    <?php endif; ?>
    <form method="POST">
        <?php csrf_field(); ?>
        <div class="row g-4 mb-4">
        <div class="col-lg-6">
        <h6 class="fw-bold text-secondary text-uppercase small mb-2">Sezioni e ordine</h6>
        <div id="widgetSortList" class="d-flex flex-column gap-2">
            <?php
            $widget_defs = [
                'slideshow'        => ['label' => 'Carosello Fotografico', 'desc' => 'Carousel di immagini. Gestisci le slide dalla sezione qui sopra.', 'icon' => 'fa-images', 'col' => 'success'],
                'mia_prenotazione' => ['label' => 'La mia prossima prenotazione', 'desc' => 'Solo per utenti loggati con prenotazioni attive: evento, conto alla rovescia, QR del biglietto.', 'icon' => 'fa-ticket', 'col' => 'danger'],
                'annunci'          => ['label' => 'Bacheca Annunci', 'desc' => 'Riquadro HTML libero: avvisi, comunicazioni, link importanti.', 'icon' => 'fa-bullhorn', 'col' => 'warning'],
                'card_aree'        => ['label' => 'Card Aree di Lavoro', 'desc' => 'Le card principali con le aree di iscrizione. Nasconderle svuota la home.', 'icon' => 'fa-th-large', 'col' => 'dark'],
                'ultimi_posti'     => ['label' => 'Ultimi Posti', 'desc' => 'Fino a 4 eventi quasi pieni (≤10% posti liberi) o con iscrizioni che chiudono entro 48 ore.', 'icon' => 'fa-fire', 'col' => 'danger'],
                'prossimi_eventi'  => ['label' => 'Prossimi Appuntamenti', 'desc' => 'Eventi futuri di tutte le aree, ordinati per data.', 'icon' => 'fa-calendar-day', 'col' => 'primary'],
                'statistiche'     => ['label' => 'Numeri del Dipartimento', 'desc' => 'Contatori: eventi in programma, aree attive, iscrizioni confermate.', 'icon' => 'fa-chart-bar', 'col' => 'info'],
                'percorsi'         => ['label' => 'Cosa vuoi fare? (i pulsanti dell\'app)', 'desc' => 'Gli stessi pulsanti dell\'app nella home da computer. Quali, in che ordine e per chi si sceglie in Pulsanti «Cosa vuoi fare?».', 'icon' => 'fa-signs-post', 'col' => 'success'],
                'agenda'           => ['label' => 'Agenda', 'desc' => 'Prossimi appuntamenti di tutte le aree con i filtri per ambito (orientamento, ricerca, public engagement…).', 'icon' => 'fa-calendar-days', 'col' => 'primary'],
                'notizie'          => ['label' => 'Ultime notizie', 'desc' => 'Le notizie "in evidenza" scritte da Notizie e pagine, con il collegamento a tutte le notizie.', 'icon' => 'fa-newspaper', 'col' => 'danger'],
                'app'              => ['label' => 'Scarica l\'app', 'desc' => 'Una striscia con i pulsanti iPhone e Android verso le guide per installare MyDiBEST sul telefono. Non compare a chi usa già l\'app.', 'icon' => 'fa-mobile-screen-button', 'col' => 'primary'],
                'telefono'         => ['label' => 'Home da telefono («Cosa vuoi fare?»)', 'desc' => 'Solo sul telefono: il sito diventa come l\'app, con la sua Home al posto di questa (restano la bacheca annunci e «Scarica l\'app», se accesi) e la barra in basso in ogni pagina. I pulsanti si scelgono in Pulsanti «Cosa vuoi fare?». Da computer non cambia niente.', 'icon' => 'fa-mobile-screen', 'col' => 'danger'],
                'scadenze'         => ['label' => 'Scadenze della didattica', 'desc' => 'Moduli online aperti con la data di chiusura (piani di studio, tesi…).', 'icon' => 'fa-hourglass-half', 'col' => 'success'],
            ];
            foreach ($widgets_cur['ordine'] as $key):
                $def = $widget_defs[$key];
                $checked = !empty($widgets_cur[$key]);
            ?>
            <div class="widget-item border rounded p-3 bg-white <?php echo $checked ? 'border-'.$def['col'] : 'opacity-75'; ?>" data-col="<?php echo $def['col']; ?>">
                <input type="hidden" name="ordine[]" value="<?php echo $key; ?>">
                <div class="d-flex align-items-center gap-3">
                    <span class="widget-handle text-secondary" style="cursor:grab;" title="Trascina per riordinare"><i class="fa fa-grip-vertical fs-5"></i></span>
                    <div class="form-check form-switch m-0">
                        <input class="form-check-input widget-toggle" type="checkbox" name="w_<?php echo $key; ?>" id="w_<?php echo $key; ?>" value="1" <?php echo $checked ? 'checked' : ''; ?>>
                    </div>
                    <label for="w_<?php echo $key; ?>" class="flex-grow-1 m-0 ui-cursore-pointer">
                        <span class="fw-bold text-<?php echo $def['col']; ?>"><i class="fa <?php echo $def['icon']; ?> me-1"></i> <?php echo $def['label']; ?></span><br>
                        <small class="text-muted"><?php echo $def['desc']; ?></small>
                    </label>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        </div>

        <div class="col-lg-6">
            <h6 class="fw-bold text-secondary text-uppercase small mb-2">Aspetto</h6>
            <div class="p-3 border rounded bg-light mb-3">
                <div class="fw-bold text-dark mb-2"><i class="fa fa-th-large me-1"></i> Card Aree di Lavoro</div>
                <label class="form-label small fw-bold mb-1">Card per riga (schermi grandi)</label>
                <div class="d-flex gap-2 mb-3" role="radiogroup">
                    <?php foreach ([2, 3, 4] as $nc): ?>
                    <input type="radio" class="btn-check" name="aree_colonne" id="aree_col_<?php echo $nc; ?>" value="<?php echo $nc; ?>" <?php echo $widgets_cur['aree_colonne'] === $nc ? 'checked' : ''; ?>>
                    <label class="btn btn-outline-dark btn-sm px-3 py-2" for="aree_col_<?php echo $nc; ?>" title="<?php echo $nc; ?> per riga">
                        <span class="d-flex gap-1 mb-1"><?php echo str_repeat('<span style="display:inline-block;width:' . (36 / $nc) . 'px;height:14px;background:currentColor;border-radius:2px;opacity:.7;"></span>', $nc); ?></span>
                        <span class="small fw-bold"><?php echo $nc; ?></span>
                    </label>
                    <?php endforeach; ?>
                </div>
                <label for="aree_max" class="form-label small fw-bold mb-1">Numero massimo di card visibili</label>
                <div class="input-group input-group-sm ui-maxw-260">
                    <input type="number" class="form-control" name="aree_max" id="aree_max" min="0" max="48" value="<?php echo (int)$widgets_cur['aree_max']; ?>">
                    <span class="input-group-text">0 = tutte</span>
                </div>
                <div class="form-text">Le altre aree compaiono con il pulsante "Mostra tutte le aree".</div>
            </div>

            <div class="p-3 border rounded bg-light">
                <div class="fw-bold text-primary mb-2"><i class="fa fa-calendar-day me-1"></i> Prossimi Appuntamenti</div>
                <div class="row g-3">
                    <div class="col-sm-5">
                        <label for="eventi_num" class="form-label small fw-bold mb-1">Eventi mostrati</label>
                        <select name="eventi_num" id="eventi_num" class="form-select form-select-sm">
                            <?php foreach ([4, 8, 12] as $ne): ?>
                            <option value="<?php echo $ne; ?>" <?php echo $widgets_cur['eventi_num'] === $ne ? 'selected' : ''; ?>><?php echo $ne; ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-sm-7">
                        <label class="form-label small fw-bold mb-1">Disposizione</label>
                        <div class="btn-group btn-group-sm w-100" role="radiogroup">
                            <input type="radio" class="btn-check" name="eventi_layout" id="ev_lay_scroll" value="scroll" <?php echo $widgets_cur['eventi_layout'] === 'scroll' ? 'checked' : ''; ?>>
                            <label class="btn btn-outline-primary" for="ev_lay_scroll"><i class="fa fa-arrows-left-right me-1"></i> Scorrimento</label>
                            <input type="radio" class="btn-check" name="eventi_layout" id="ev_lay_griglia" value="griglia" <?php echo $widgets_cur['eventi_layout'] === 'griglia' ? 'checked' : ''; ?>>
                            <label class="btn btn-outline-primary" for="ev_lay_griglia"><i class="fa fa-table-cells me-1"></i> Griglia</label>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        </div>

        <!-- Configurazione Bacheca Annunci (mostrata se attiva) -->
        <div id="annuncio_config" style="<?php echo empty($widgets_cur['annunci']) ? 'display:none;' : ''; ?>">
            <div class="p-3 border rounded bg-light shadow-sm mb-3">
                <h6 class="fw-bold text-warning mb-3"><i class="fa fa-bullhorn me-1"></i> Contenuto Bacheca Annunci</h6>
                <div class="row g-3">
                    <div class="col-md-3">
                        <label for="c-annuncio-colore" class="form-label small fw-bold">Stile Riquadro</label>
                        <select id="c-annuncio-colore" name="annuncio_colore" class="form-select form-select-sm">
                            <?php foreach (['info'=>'Blu (info)','success'=>'Verde (successo)','warning'=>'Giallo (attenzione)','danger'=>'Rosso (avviso)','dark'=>'Grigio scuro'] as $v=>$l): ?>
                            <option value="<?php echo $v; ?>" <?php echo ($cfg_w['annuncio_colore'] ?? 'info') === $v ? 'selected' : ''; ?>><?php echo $l; ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-12">
                        <label class="form-label small fw-bold">Testo / HTML dell'annuncio</label>
                        <textarea aria-label="Testo / HTML dell'annuncio" name="annuncio_home" class="form-control editor-html" rows="4" placeholder="Inserisci il testo dell'annuncio. Puoi usare HTML o l'editor visuale."><?php echo htmlspecialchars($cfg_w['annuncio_home'] ?? ''); ?></textarea>
                    </div>
                </div>
            </div>
        </div>

        <div class="d-flex gap-2">
            <button type="submit" name="save_widgets_home" class="btn btn-primary fw-bold px-4">
                <i class="fa fa-save me-1"></i> Salva Configurazione Widget
            </button>
        </div>
    </form>
</div>

<script src="<?php echo url_vendor('jsdelivr/npm/sortablejs@1.15.2/Sortable.min.js'); ?>" integrity="sha384-BSxuMLxX+FCbTdYec3TbXlnMGEEM2QXTFdtDaveen71o+jswm2J36+xFqp8k4VHM" crossorigin="anonymous"></script>
<script nonce="<?php echo csp_nonce(); ?>">
document.getElementById('w_annunci').addEventListener('change', function(){
    document.getElementById('annuncio_config').style.display = this.checked ? '' : 'none';
});
// Evidenzia i widget attivi
document.querySelectorAll('.widget-toggle').forEach(function (cb) {
    cb.addEventListener('change', function () {
        var box = this.closest('.widget-item');
        box.classList.toggle('border-' + box.dataset.col, this.checked);
        box.classList.toggle('opacity-75', !this.checked);
    });
});
// Ordine: gli input hidden ordine[] seguono l'ordine nel DOM, salvato con il form
if (window.Sortable) {
    Sortable.create(document.getElementById('widgetSortList'), { handle: '.widget-handle', animation: 150 });
}
</script>
</div><!-- /tab-widgets -->

<!-- ===== TAB: BACKUP ===== -->
<?php if ($is_full_admin): // l'elenco dei file di backup e l'avvio sono solo degli amministratori ?>
<div class="tab-pane fade <?php echo $_tmap['backup']; ?>" id="tab-backup" role="tabpanel">
    <h5 class="fw-bold text-danger border-bottom pb-2 mb-4"><i class="fa fa-database me-2"></i>Backup Automatico</h5>
    <p class="text-secondary small mb-3">
        Esegui un backup completo del <strong>database</strong> e di tutti i <strong>file del sito</strong>.
        I backup vengono salvati nella cartella <code>backups/</code> sul server e vengono mantenuti per <strong>7 giorni</strong>.
        L'operazione può richiedere alcuni secondi.
    </p>

    <div class="row g-3 align-items-center">
        <div class="col-md-8">
            <ul class="list-unstyled text-secondary small mb-0">
                <li><i class="fa fa-check-circle text-success me-2"></i> Export SQL del database (struttura + dati)</li>
                <li><i class="fa fa-check-circle text-success me-2"></i> Archivio ZIP di tutti i file del portale</li>
                <li><i class="fa fa-check-circle text-success me-2"></i> Pulizia automatica dei backup con più di 7 giorni</li>
                <li><i class="fa fa-lock text-danger me-2"></i> La cartella <code>backups/</code> è protetta da accesso diretto via browser</li>
            </ul>
        </div>
        <div class="col-md-4 text-md-end">
            <a href="cron_backup.php" target="_blank"
               class="btn btn-danger fw-bold px-4 py-2 shadow-sm"
               data-confirm="Avviare il backup completo? L\'operazione potrebbe richiedere qualche secondo.">
                <i class="fa fa-download me-2"></i> Avvia Backup Ora
            </a>
        </div>
    </div>

    <?php
    // Mostra lista ultimi backup disponibili sul server
    $backup_dir_check = dirname(__DIR__) . '/backups/';
    $backup_files = glob($backup_dir_check . 'backup_*.*');
    if ($backup_files && count($backup_files) > 0) {
        usort($backup_files, fn($a,$b) => filemtime($b) - filemtime($a));
        $ultimi = array_slice($backup_files, 0, 6);
        echo "<hr class='mt-4'><h6 class='fw-bold text-secondary mb-3'><i class='fa fa-history me-2'></i> Ultimi Backup Disponibili</h6>";
        echo "<div class='table-responsive'><table class='table table-sm table-hover small mb-0'>";
        echo "<thead class='table-light'><tr><th>File</th><th>Tipo</th><th>Dimensione</th><th>Data</th></tr></thead><tbody>";
        foreach ($ultimi as $bf) {
            $nome_bf  = basename($bf);
            $tipo     = strpos($nome_bf, 'backup_DB') !== false ? '<span class="badge bg-primary">SQL</span>' : '<span class="badge bg-secondary">ZIP</span>';
            $dim      = round(filesize($bf) / 1024 / 1024, 2) . ' MB';
            $data_bf  = date('d/m/Y H:i', filemtime($bf));
            echo "<tr><td><code class='small'>$nome_bf</code></td><td>$tipo</td><td>$dim</td><td>$data_bf</td></tr>";
        }
        echo "</tbody></table></div>";
    }
    ?>
</div><!-- /tab-backup -->
<?php endif; ?>

</div><!-- /tab-content -->

<style>
/* Misure usate solo in questa pagina */
.ui-w-65 { width: 65px; }
</style>
<?php require_once 'admin_footer.php'; ?>
