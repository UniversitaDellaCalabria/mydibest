<?php
// impostazioni_pubblicazioni_email.php - La parte «Email» delle impostazioni della Richiesta di pubblicazione: la ricevuta a chi invia (a chi arrivano le
// richieste lo dicono le liste di persone, non un'impostazione). È la sola parte che vede chi ha solo «Amministrazione · Richieste di pubblicazione» (admin/pubblicazioni.php?vista=impostazioni);
// la include anche la scheda «Impostazioni» dell'Amministrazione (admin/amministrazione_impostazioni.php), dentro il suo modulo con un solo «Salva».
// Solo i campi: il modulo (<form>, codice di sicurezza, pulsante) lo mette chi include. Variabile della pagina: $imp_val (i valori da mostrare, già salvati
// o appena scritti).
// Guardia: non si apre da solo. Lo includono solo le pagine del pannello, dopo admin_header.php (che definisce nega_accesso_pannello() e applica la mappa
// PermessiPagine). Le pagine che lo includono non hanno una costante propria (forms.php, pubblicazioni.php): si usa il segno che admin_header.php è passato.
if (!function_exists('nega_accesso_pannello')) { http_response_code(403); exit('Accesso negato.'); }
?>
<div class="form-check">
    <input class="form-check-input" type="checkbox" id="pbRicevuta" name="ricevuta_al_richiedente" value="1"<?php echo $imp_val['ricevuta_al_richiedente'] ? ' checked' : ''; ?> aria-describedby="pbRicevutaAiuto">
    <label class="form-check-label fw-bold" for="pbRicevuta">Manda la ricevuta a chi invia la richiesta</label>
    <div class="form-text" id="pbRicevutaAiuto">Subito dopo l'invio arriva un'email con la copia di quello che ha scritto. Se la spegni, a chi invia la copia non arriva; le altre email non cambiano.</div>
</div>
