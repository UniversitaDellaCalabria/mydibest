<?php
// risorse_responsabile.php - Le mie risorse (Area personale): per chi è responsabile di aule, laboratori, auto… scelto dall'admin dall'anagrafe di Ateneo.
// Le richieste da approvare (approva / rifiuta con una nota) e le prenotazioni future di ognuna delle sue risorse. Logica in src/Risorse/ServizioResponsabiliRisorse.php.
require_once __DIR__ . '/middleware.php';

$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$svc = \App\Core\App::per($conn)->get(\App\Risorse\ServizioResponsabiliRisorse::class);
$mie = $svc->risorseDi($user_info);
// Risorse che gestisce senza esserne referente (gestore dell'area o amministratore): schede brevi con «Gestisci» (App\Risorse\PermessiRisorsa)
$altre = array_values(array_filter(\App\Core\App::per($conn)->get(\App\Risorse\PermessiRisorsa::class)->risorseGestibili($user_info), fn($x) => !in_array('referente', $x['come'], true)));
// Laboratori a campioni (risorse «su richiesta»): quante richieste aspettano di essere prese in carico (il badge accanto a «da approvare»)
$ric_ris = \App\Core\App::per($conn)->get(\App\Risorse\ServizioRichieste::class)->riepilogoRisorse(array_map(fn($x) => (int)$x['id'], array_merge($mie, $altre)));
$badge_richieste = function (int $rid) use ($ric_ris): string {
    $n = (int)($ric_ris[$rid]['da_prendere'] ?? 0);
    return $n > 0 ? '<a class="badge text-bg-warning text-decoration-none" href="risorsa_gestisci.php?id=' . $rid . '&amp;gruppo=inviate#richieste">' . $n . ($n === 1 ? ' richiesta da prendere in carico' : ' richieste da prendere in carico') . '</a> ' : '';
};
$cont_r = \App\Core\App::per($conn)->get(\App\Risorse\ServizioContatoriRisorse::class);
$diario_r = \App\Core\App::per($conn)->get(\App\Risorse\ServizioDiarioBordo::class);
$scad_r = [];
foreach (\App\Core\App::per($conn)->get(\App\Risorse\ServizioScadenzeRisorsa::class)->daControllare(array_map(fn($x) => (int)$x['id'], $mie)) as $sc_x) $scad_r[(int)$sc_x['risorsa_id']][] = $sc_x;

// Diario di bordo in Excel (solo per i responsabili della risorsa): la stessa tabella del registro del mezzo (ServizioDiarioBordo::tabellaRegistro), tutto il periodo
if (isset($_GET['diario_xlsx']) && $svc->responsabileDi($user_info, (int)$_GET['diario_xlsx']) && ($r_x = risorsa($conn, (int)$_GET['diario_xlsx'])) && (int)$r_x['diario_attivo']) {
    while (ob_get_level() > 0) ob_end_clean();
    $diario_r->tabellaRegistro($r_x)->scarica('xlsx', 'Registro_' . preg_replace('/[^A-Za-z0-9]+/', '_', (string)$r_x['nome']) . '_' . date('Ymd'));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['decidi'])) {
    csrf_verify($_POST['csrf_token'] ?? '');
    $azione = (string)($_POST['decidi'] ?? '');
    $err = $svc->decidi($user_info, (int)($_POST['pren_id'] ?? 0), $azione, (string)($_POST['nota'] ?? ''));
    if (!$err) registra_log_audit($conn, "Prenotazione risorsa (responsabile): " . $azione, ["Prenotazione" => (int)($_POST['pren_id'] ?? 0)]);
    flash_set($err ?? "Fatto: chi ha prenotato è stato avvisato.", $err ? 'danger' : 'success');
    header('Location: risorse_responsabile.php?r=' . time() . (isset($_POST['risorsa']) ? '#ris' . (int)$_POST['risorsa'] : '')); exit;
}

$page_cfg['titolo'] = 'Le mie risorse';
require_once 'header.php';
$NOMI_STATO = ['confermata' => ['Confermata', 'success'], 'da_approvare' => ['Da approvare', 'warning']];
?>
<div class="container my-4" style="max-width: 1000px;">
    <nav aria-label="Percorso" class="mb-3 small"><a href="area_personale.php">Area personale</a> <span class="text-secondary mx-1">/</span> <span class="text-secondary">Le mie risorse</span></nav>
    <h1 class="fw-bold h3 mb-1"><i class="fa fa-user-shield me-2 text-success" aria-hidden="true"></i>Le mie risorse</h1>
    <p class="text-secondary">Le risorse che gestisci: aule, laboratori, auto… Qui accetti o rifiuti le richieste, vedi le prenotazioni in arrivo e da «Gestisci» metti le indisponibilità e cambi orari e regole. Chi ha prenotato riceve un'email a ogni tua decisione.</p>
    <?php echo flash_html(); ?>
    <?php if (!$mie && !$altre): ?>
        <div class="alert alert-light border">Non gestisci nessuna risorsa. Se pensi di doverlo fare, scrivi all'amministratore del portale.</div>
    <?php endif; ?>
    <?php foreach ($mie as $r): $rid = (int)$r['id']; $pren = $svc->prenotazioni($user_info, $rid); $puo = (int)$r['puo_approvare'] === 1; ?>
        <div class="card border-0 shadow-sm mb-4" id="ris<?php echo $rid; ?>"><div class="card-body">
            <div class="d-flex flex-wrap gap-2 align-items-center mb-2">
                <h2 class="h5 fw-bold mb-0"><?php echo $h($r['nome']); ?></h2>
                <span class="text-secondary small"><?php echo $h(implode(' · ', array_filter([\App\Risorse\Costanti::TIPI[$r['tipo']][0] ?? '', $r['luogo']]))); ?></span>
                <?php if (!(int)$r['attiva']): ?><span class="badge bg-secondary">non prenotabile</span><?php endif; ?>
                <a class="btn btn-sm btn-outline-primary" href="risorse_cruscotto.php?r=<?php echo $rid; ?>"><i class="fa fa-chart-line me-1" aria-hidden="true"></i>Cruscotto</a>
                <a class="btn btn-sm btn-outline-success" href="risorsa_gestisci.php?id=<?php echo $rid; ?>"><i class="fa fa-sliders me-1" aria-hidden="true"></i>Gestisci</a>
                <span class="ms-auto small"><?php echo $badge_richieste($rid); ?><?php echo (int)$r['da_approvare'] ? '<span class="badge text-bg-warning">' . (int)$r['da_approvare'] . ' da approvare</span> ' : ''; ?><span class="text-secondary"><?php echo (int)$r['future']; ?> confermate in programma</span></span>
            </div>
            <?php foreach ($scad_r[$rid] ?? [] as $sc): ?><div class="alert alert-<?php echo $sc['stato'] === 'scaduta' ? 'danger' : 'warning'; ?> small py-2"><i class="fa fa-bell me-1" aria-hidden="true"></i><strong><?php echo $h($sc['nome']); ?></strong> <?php echo $sc['stato'] === 'scaduta' ? 'scaduta il ' : 'scade il '; ?><?php echo date('d/m/Y', strtotime($sc['scade_il'])); ?> · <a href="risorse_cruscotto.php?r=<?php echo $rid; ?>#scadenze">segna il rinnovo</a></div><?php endforeach; ?>
            <?php if (!$puo && ($ric_ris[$rid]['modalita'] ?? 'orario') !== 'richiesta'): ?><div class="alert alert-light border small py-2">Sei responsabile di questa risorsa ma non abilitato a decidere sulle richieste: ricevi le informazioni, l'approvazione la fa un altro responsabile.</div><?php endif; ?>
            <?php if (!$pren && ($ric_ris[$rid]['modalita'] ?? 'orario') === 'richiesta'): ?><p class="small text-muted mb-0">Laboratorio a richiesta: le richieste di campioni si seguono da <a href="risorsa_gestisci.php?id=<?php echo $rid; ?>#richieste">«Gestisci»</a>.</p>
            <?php elseif (!$pren): ?><p class="small text-muted mb-0">Nessuna prenotazione in programma.</p>
            <?php else: ?>
            <div class="table-responsive"><table class="table table-sm align-middle small mb-0">
                <thead class="table-light"><tr><th>Quando</th><th>Chi</th><th>Motivo</th><th>Stato</th><th></th></tr></thead><tbody>
                <?php foreach ($pren as $p): $st = $NOMI_STATO[$p['stato']] ?? [$p['stato'], 'secondary']; ?>
                    <tr<?php echo $p['stato'] === 'da_approvare' ? ' class="table-warning"' : ''; ?>>
                        <td class="text-nowrap"><strong><?php echo $h(\App\Risorse\Prenotazioni::quando($p)); ?></strong><div class="text-secondary"><?php echo $h($p['codice']); ?></div></td>
                        <td><?php echo $h(trim($p['nome'] . ' ' . $p['cognome'])); ?><div class="text-secondary"><?php echo $h($p['email']); ?></div></td>
                        <td><?php echo $h($p['motivo']); ?>
                            <?php $usi_p = $cont_r->usi((int)$p['id']); if ($usi_p): ?><div><span class="text-secondary">Quantità:</span> <strong><?php echo $h(\App\Risorse\ServizioContatoriRisorse::testoUsi($usi_p)); ?></strong></div><?php endif; ?>
                            <?php foreach (\App\Risorse\ServizioCampiRisorsa::coppie($p['risposte_json'] ?? null) as [$k_d, $v_d]): ?><div><span class="text-secondary"><?php echo $h($k_d); ?>:</span> <?php echo $h($v_d); ?></div><?php endforeach; ?></td>
                        <td><span class="badge text-bg-<?php echo $st[1]; ?>"><?php echo $h($st[0]); ?></span></td>
                        <td class="text-end">
                            <?php if ($puo): ?>
                            <form method="POST" class="d-flex flex-wrap gap-1 justify-content-end m-0"><?php csrf_field(); ?><input type="hidden" name="pren_id" value="<?php echo (int)$p['id']; ?>"><input type="hidden" name="risorsa" value="<?php echo $rid; ?>">
                                <input type="text" name="nota" class="form-control form-control-sm" style="max-width:150px;" maxlength="500" placeholder="nota (facoltativa)" aria-label="Nota per chi ha prenotato">
                                <?php if ($p['stato'] === 'da_approvare'): ?>
                                    <button type="submit" name="decidi" value="approva" class="btn btn-sm btn-success fw-bold">Approva</button>
                                    <button type="submit" name="decidi" value="rifiuta" class="btn btn-sm btn-outline-danger">Rifiuta</button>
                                <?php else: ?>
                                    <button type="submit" name="decidi" value="annulla" class="btn btn-sm btn-outline-secondary" data-confirm="Annullare la prenotazione? Chi l'ha fatta riceve un'email.">Annulla</button>
                                <?php endif; ?>
                            </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody></table></div>
            <?php endif; ?>
            <?php if ((int)$r['diario_attivo']): [$mese_dal, $mese_al] = $diario_r->meseCorrente(); $reg = $diario_r->registro($rid, $mese_dal, $mese_al); $manca = $diario_r->mancanti($rid); ?>
            <div class="border-top mt-3 pt-3" id="diario<?php echo $rid; ?>">
                <div class="d-flex flex-wrap gap-2 align-items-center mb-2">
                    <h3 class="h6 fw-bold mb-0"><i class="fa fa-book-open me-1" style="color:#0369a1;" aria-hidden="true"></i>Registro del mezzo</h3>
                    <span class="small text-secondary">questo mese: <?php echo (int)$reg['totali']['viaggi']; ?> viaggi · <?php echo (int)$reg['totali']['tratte']; ?> tratte · <?php echo (int)$reg['totali']['km']; ?> km · <?php echo number_format($reg['totali']['litri'], 1, ',', '.'); ?> litri</span>
                    <span class="ms-auto d-flex gap-2">
                        <a class="btn btn-sm btn-outline-primary" href="risorsa_gestisci.php?id=<?php echo $rid; ?>#registro"><i class="fa fa-table-list me-1" aria-hidden="true"></i>Apri il registro</a>
                        <a class="btn btn-sm btn-outline-success" href="risorsa_gestisci.php?id=<?php echo $rid; ?>&amp;scarica=xlsx"><i class="fa fa-file-excel me-1" aria-hidden="true"></i>Excel</a>
                    </span>
                </div>
                <?php if ($manca): ?><div class="alert alert-warning small py-2 mb-0"><i class="fa fa-circle-exclamation me-1" aria-hidden="true"></i><strong><?php echo count($manca); ?> viaggi senza tratte:</strong>
                    <?php foreach (array_slice($manca, 0, 6) as $mm): ?><a href="prenotazione_mezzo.php?c=<?php echo urlencode($mm['codice']); ?>#tratte" class="ms-2 text-nowrap"><?php echo date('d/m', strtotime($mm['inizio'])) . ' ' . $h(trim($mm['cognome'] . ' ' . $mm['nome'])); ?></a><?php endforeach; ?></div><?php endif; ?>
            </div>
            <?php endif; ?>
        </div></div>
    <?php endforeach; ?>
    <?php if ($altre):
        // La scheda breve di una risorsa che si gestisce senza esserne referente
        $scheda_altra = function (array $x) use ($h): void { $xid = (int)$x['id']; ?>
            <div class="col-md-6"><div class="card border-0 shadow-sm h-100"><div class="card-body d-flex flex-wrap gap-2 align-items-center">
                <div class="me-auto">
                    <h3 class="h6 fw-bold mb-0"><?php echo $h($x['nome']); ?><?php if (!(int)$x['attiva']): ?> <span class="badge bg-secondary">non prenotabile</span><?php endif; ?></h3>
                    <div class="small text-secondary"><?php echo $h(implode(' · ', array_filter([\App\Risorse\Costanti::TIPI[$x['tipo']][0] ?? '', $x['luogo'], $x['area_titolo']]))); ?></div>
                    <div class="small"><?php echo $badge_richieste($xid); ?><?php echo (int)$x['da_approvare'] ? '<span class="badge text-bg-warning">' . (int)$x['da_approvare'] . ' da approvare</span> ' : ''; ?><span class="text-secondary"><?php echo (int)$x['future']; ?> confermate in programma</span></div>
                </div>
                <a class="btn btn-sm btn-outline-success" href="risorsa_gestisci.php?id=<?php echo $xid; ?>"><i class="fa fa-sliders me-1" aria-hidden="true"></i>Gestisci</a>
            </div></div></div>
        <?php };
        $per_area = [];
        foreach ($altre as $x) $per_area[(string)$x['area_titolo']][] = $x;
        $e_admin = \App\Auth\Permessi::eAmministratoreDa($user_info); ?>
        <?php if ($e_admin): // per l'amministratore sono tutte le risorse del portale: chiuso, e per area ?>
        <details class="mt-4" id="gestisci-tutte">
            <summary class="h5 fw-bold mb-1"><i class="fa fa-sliders me-2 text-success" aria-hidden="true"></i>Le risorse che gestisci (<?php echo count($altre); ?>, in <?php echo count($per_area); ?> aree)</summary>
            <p class="text-secondary small mt-2">Come amministratore gestisci tutte le risorse del portale, raggruppate per area<?php echo $mie ? ' (quelle di cui sei responsabile sono qui sopra)' : ''; ?>. Da «Gestisci» metti le indisponibilità e cambi scheda, orari, regole e campi; approvazioni e prenotazioni le trovi nel pannello dell'area.</p>
            <?php foreach ($per_area as $area_t => $xs): ?>
                <h3 class="h6 fw-bold mt-3 mb-2"><?php echo $h($area_t); ?> <span class="fw-normal text-secondary">(<?php echo count($xs); ?>)</span></h3>
                <div class="row g-3"><?php foreach ($xs as $x) $scheda_altra($x); ?></div>
            <?php endforeach; ?>
        </details>
        <?php else: ?>
        <h2 class="h5 fw-bold mt-4 mb-1"><i class="fa fa-sliders me-2 text-success" aria-hidden="true"></i>Le risorse che gestisci</h2>
        <p class="text-secondary small">Le risorse delle aree che gestisci<?php echo $mie ? ' (oltre a quelle di cui sei responsabile, qui sopra)' : ''; ?>. Da «Gestisci» metti le indisponibilità e cambi scheda, orari, regole e campi; approvazioni e prenotazioni le trovi nel pannello dell'area.</p>
        <div class="row g-3"><?php foreach ($altre as $x) $scheda_altra($x); ?></div>
        <?php endif; ?>
    <?php endif; ?>
</div>
<?php require_once 'footer.php'; ?>
