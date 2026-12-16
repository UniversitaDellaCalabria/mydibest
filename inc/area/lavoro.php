<?php // Riquadro «lavoro» dell'area personale: lo include area_personale.php, quindi usa le variabili della pagina ($conn, $user_info, $u_id, $is_full_admin…).
// Una tessera per ogni postazione che la persona può usare (stessi permessi del pannello, admin/admin_header.php); le azioni si fanno nelle pagine del pannello.
require_once __DIR__ . '/_permessi_lavoro.php';
require_once __DIR__ . '/_fai_subito.php';
$lav_app = \App\Core\App::per($conn);
$lav_uid = (int)$u_id;
$lav_admin = !empty($is_full_admin);
$lav_perm = area_permessi_lavoro($conn, $user_info, $lav_uid, $lav_admin);
$lav_cose = $lav_app->get(\App\Portale\CoseDaFare::class);
$lav_num = [];
// Ogni numero è a sé: se una tabella manca (installazione non aggiornata) la tessera compare lo stesso, senza numero
$lav_conta = function (string $chiave, callable $f) use (&$lav_num) {
    try { $f(); } catch (\Throwable $e) { error_log("Il mio lavoro ($chiave): " . $e->getMessage()); }
};
if ($lav_perm['did_pratiche']) {
    $lav_conta('pratiche', function () use (&$lav_num, $lav_cose) {
        $sm = $lav_cose->praticheDaSmistare(); $lav_num['smistare'] = $sm['n']; $lav_num['smistare_giorni'] = $sm['giorni'];
        $lav_num['protocollare'] = $lav_cose->praticheDaProtocollare();
    });
}
if ($lav_perm['didattica']) $lav_conta('verbali', function () use (&$lav_num, $lav_cose, $lav_perm, $user_info, $conn) {
    $lav_num['verbali'] = $lav_cose->verbaliInFirma($lav_perm['didattica_tutto'] ? null : consigli_referente($conn, $user_info));
});
if ($lav_perm['conv_tesi']) $lav_conta('convenzioni di tesi', function () use (&$lav_num, $lav_app) {
    $lav_num['conv_tesi'] = $lav_app->get(\App\ConvenzioniTesi\ServizioConvenzioniTesi::class)->daFare();
});
if ($lav_perm['tutorato']) $lav_conta('tutorato', function () use (&$lav_num, $lav_cose) { $lav_num['tutorato'] = $lav_cose->tutoratoDaValidare(); });
if ($lav_perm['fsl_convenzioni']) $lav_conta('convenzioni fsl', function () use (&$lav_num, $lav_cose) { $lav_num['conv_fsl'] = $lav_cose->convenzioniDaPrendereInCarico(); });
if ($lav_perm['assistenza']) $lav_conta('assistenza', function () use (&$lav_num, $lav_app, $lav_uid, $user_info) {
    // solo le chat che la persona può vedere (quelle del suo ufficio)
    $c = $lav_app->get(\App\Assistenza\ServizioAssistenza::class)->contatori($lav_uid, $lav_app->get(\App\Assistenza\OperatoriAssistenza::class)->ufficiVisibili($user_info));
    $lav_num['assistenza_prendere'] = (int)$c['da_prendere']; $lav_num['assistenza_mie'] = (int)$c['mie'];
});
if ($lav_perm['sos']) $lav_conta('sos aule', function () use (&$lav_num, $lav_app, $user_info) {
    $lav_num['sos_da_fare'] = count($lav_app->get(\App\SosAule\CodaInterventi::class)->schede($user_info)['da_fare']);
});
if ($lav_perm['pubblicazioni']) $lav_conta('richieste di pubblicazione',function () use (&$lav_num, $lav_app, $user_info) {
    $pb = $lav_app->get(\App\Amministrazione\CoseDaFareAmministrazione::class)->pubblicazioni($user_info);
    $lav_num['pubblicazioni_da_guardare'] = $pb['ricevute']; $lav_num['pubblicazioni_giorni'] = $pb['giorni']; $lav_num['pubblicazioni_da_completare'] = $pb['da_completare'];
});
// le richieste che QUELLA persona può decidere adesso (chi controlla; il Direttore)
if ($lav_perm['pubblicazioni_approva']) $lav_conta('richieste di pubblicazione da approvare', function () use (&$lav_num, $lav_app, $user_info) {
    $lav_num['pubblicazioni_da_approvare'] = $lav_app->get(\App\Pubblicazioni\ApprovazionePubblicazioni::class)->contaDaFare($user_info);
});
// Le aree (eventi, progetti, aule) che la persona gestisce, con i numeri: iscrizioni da approvare, messaggi da leggere, prenotazioni da approvare.
// L'amministratore ha tutte le aree: gli si mostrano solo quelle con qualcosa da guardare (il resto sta nel pannello di gestione).
$lav_aree = [];
if ($lav_perm['aree']) $lav_conta('aree', function () use (&$lav_aree, $lav_app, $lav_cose, $lav_uid, $lav_admin, $conn) {
    $rows = $lav_app->get(\App\Portale\Area\AreeGestite::class)->perUtente($lav_uid, $lav_admin, $lav_admin ? [] : aree_da_ambiti($conn, $lav_uid));
    $cal = array_map(fn($a) => (int)$a['id'], array_filter($rows, fn($a) => tipo_area($a) === 'calendario'));
    $ev = array_values(array_diff(array_map(fn($a) => (int)$a['id'], $rows), $cal));
    $mess = $lav_cose->messaggiNonLetti($ev); $appr = $lav_cose->iscrizioniDaApprovare($ev); $app_r = $lav_cose->prenotazioniRisorseDaApprovare($cal);
    $repo = $lav_app->get(\App\Portale\AreeRepository::class);
    foreach ($rows as $a) {
        $id = (int)$a['id']; $calendario = in_array($id, $cal, true);
        $intera = $lav_admin || in_array($lav_uid, ids_gestori_da_campi($a['gestore_utente_id'], $a['gestori_utenti_ids'], $a['permessi_gestori_json']), true) || area_nel_modulo_utente($conn, $lav_uid, $a);
        $x = $repo->numeriArea($id, $calendario) ?: [];
        $voce = ['id' => $id, 'titolo' => (string)$a['titolo'], 'colore' => colore_valido($a['colore_primario'] ?? '', '#0056B3'), 'calendario' => $calendario, 'intera' => $intera,
            'crea_eventi' => $intera || ha_ambito($conn, $lav_uid, 'eventi', $id), 'crea_progetti' => $intera || ha_ambito($conn, $lav_uid, 'progetti', $id),
            'eventi' => (int)($x['eventi'] ?? 0), 'progetti' => (int)($x['progetti'] ?? 0), 'iscritti' => (int)($x['iscritti'] ?? 0), 'risorse' => (int)($x['risorse'] ?? 0), 'prossime' => (int)($x['prossime'] ?? 0),
            'in_attesa_di_decisione' => (int)($calendario ? ($app_r[$id] ?? 0) : ($appr[$id] ?? 0)),
            'messaggi' => $calendario ? 0 : (int)($mess[$id] ?? 0), 'da_approvare' => $calendario ? (int)($app_r[$id] ?? 0) : ($intera ? (int)($appr[$id] ?? 0) : 0)];
        if ($lav_admin && $voce['messaggi'] + $voce['da_approvare'] === 0) continue;
        $lav_aree[] = $voce;
    }
});
// Chi non gestisce niente (e non è di un ufficio) non vede questa parte; chi ha qualcosa da fare ha le righe in cima, le altre dopo
$lav_post = \App\Portale\Area\PostazioniLavoro::elenco($lav_perm, $lav_num, $lav_aree, ['amministrazione' => MODULI_PORTALE['amministrazione']['colore'] ?? '#334155']);
// «Fai subito»: le prime cose da decidere, dentro le tessere delle aree e della chat. Se la lettura fallisce la tessera compare lo stesso
$lav_subito = [];
$lav_leggi = function (string $chiave, callable $f) use (&$lav_subito) {
    try { $html = $f(); if ($html !== '') $lav_subito[$chiave] = $html; } catch (\Throwable $e) { error_log("Fai subito ($chiave): " . $e->getMessage()); }
};
foreach ($lav_aree as $lav_a) {
    if ($lav_a['in_attesa_di_decisione'] <= 0) continue;
    $lav_leggi('area_' . $lav_a['id'], function () use ($lav_a, $lav_app, $user_info) {
        $token = (string) csrf_token();
        $fs = $lav_app->get(\App\Portale\Area\FaiSubito::class);

        return $lav_a['calendario']
            ? fai_subito_risorse($fs->risorse($user_info, $lav_a['id']), $token)
            : fai_subito_iscrizioni($fs->iscrizioni($user_info, $lav_a['id']), $lav_a['id'], $token);
    });
}
if ($lav_perm['assistenza'] && ($lav_num['assistenza_prendere'] ?? 0) > 0) {
    $lav_leggi('assistenza', fn () => fai_subito_chat($lav_app->get(\App\Portale\Area\FaiSubito::class)->chat($user_info), (string) csrf_token()));
}
// Dopo un'azione si torna qui (?lavoro=1): il messaggio si stampa dove si sta guardando, non in cima alla pagina
if (!empty($avviso_nel_lavoro) && ($lav_avviso = flash_html()) !== '') echo '<div class="col-12 ui-ancora-lavoro" id="il-mio-lavoro">' . $lav_avviso . '</div>';
if ($lav_post) {
    $lav_con = array_values(array_filter($lav_post, static fn (array $x): bool => $x['novita'] > 0));
    $lav_senza = array_values(array_filter($lav_post, static fn (array $x): bool => $x['novita'] <= 0));
    echo '<div class="col-12"><h2 class="ui-sezione ui-ancora-lavoro"' . (isset($lav_avviso) && $lav_avviso !== '' ? '' : ' id="il-mio-lavoro"') . '><i class="fa fa-briefcase me-1" aria-hidden="true"></i>Il mio lavoro</h2></div>';
    foreach (array_merge($lav_con, $lav_senza) as $lav_p) {
        area_riga($lav_p['icona'], $lav_p['colore'], $lav_p['titolo'], $lav_p['testo'], $lav_p['href'], $lav_p['novita'], $lav_p['altri'], $lav_subito[$lav_p['chiave']] ?? '');
    }
}
