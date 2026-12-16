# Inventario degli accessi al pannello

> **Questo documento è generato** da `strumenti/mappa_accessi.php` (legge `App\Portale\Pannello\PermessiPagine`, `MenuModuli` e `App\Auth\Permessi`): non si modifica a mano. Per cambiare chi apre una pagina si cambia `PermessiPagine`, poi si rilancia `php strumenti/mappa_accessi.php`. `php strumenti/mappa_accessi.php --controlla` dice se il documento è rimasto indietro.

Ogni file di `admin/` (sottocartelle comprese) sta in uno solo di tre elenchi: **pagina d'ingresso** (passa da `admin_header.php`, che applica la regola), **scheda** (inclusa da un'altra pagina, con la guardia in testa) o **fuori** (non passa da `admin_header.php`: cron, AJAX, scaricamenti, con un controllo proprio). Dove una pagina elenca più permessi **basta uno**. I controlli dentro le singole pagine restano: sono la seconda protezione.

## 1. I permessi

Li calcola `App\Auth\Permessi` (una volta per richiesta, per l'utente e l'area aperta con `?p_id=`); i nomi sono quelli della mappa.

| Permesso | Chi ce l'ha | Pagine d'ingresso che apre |
|---|---|---|
| `is_full_admin` | Amministratore globale: ruolo 1, anche come ruolo secondario (dalla riga del database) | `anagrafe_docenti.php`, `anagrafe_insegnamenti.php`, `anagrafe_personale.php`, `anagrafe_pta.php`, `audit_log.php`, `email.php`, `gestori.php`, `log_accessi.php`, `nuova_area.php`, `protocollo.php`, `rapporto_annuale.php`, `revisione_permessi.php`, `simula.php`, `sistema.php`, `uffici.php`, `uso.php`, `utenti.php` |
| `is_area_manager` | Gestisce tutta l'area aperta: gestore dell'area, abilitato al modulo a cui l'area appartiene, amministratore | `prenotazioni_risorse.php`, `risorse.php` |
| `can_manage_eventi` | Gestisce almeno un'attività dell'area aperta (assegnata una per una o per perimetro «progetti»/«eventi»), oppure tutta l'area | `archivio.php`, `eventi.php`, `progetti.php` |
| `can_manage_iscritti` | Come «can_manage_eventi»: iscritti, presenze, badge e statistiche dell'area aperta | `iscritti.php`, `partecipanti.php`, `scanner.php`, `stampa_badge.php`, `stampa_lista_iscritti.php`, `statistiche.php` |
| `can_manage_sondaggi` | Come «can_manage_eventi»: sondaggi delle attività | `sondaggi.php` |
| `can_manage_form` | Come «can_manage_eventi»: moduli di iscrizione delle attività | `form_builder.php` |
| `can_manage_settings` | Gestisce tutta l'area aperta (le impostazioni dell'area non si aprono a chi ha solo alcune attività) | `impostazioni_area.php` |
| `puo_creare_eventi` | Perimetro «eventi» dell'area aperta (o gestore di tutta l'area): può creare eventi nuovi | — |
| `puo_creare_progetti` | Perimetro «progetti» dell'area aperta (o gestore di tutta l'area): può creare progetti nuovi | — |
| `puo_fsl` | Abilitato al modulo Formazione Scuola Lavoro (anche chi ha il modulo Eventi e seminari o il perimetro «fsl») | — |
| `puo_fsl_convenzioni` | Modulo FSL, perimetro «fsl_convenzioni» o persona dell'ufficio «Ufficio convenzioni FSL» | `allegato_a.php`, `convenzione_file.php`, `email.php`, `fsl.php`, `fsl_scuole.php`, `messaggi.php` |
| `puo_fsl_scuole` | Modulo FSL o perimetro «fsl_scuole» | `scuole.php` |
| `puo_didattica` | Chi può aprire almeno una scheda di didattica.php: le pratiche (puo_did_pratiche) o le sedute (puo_did_sedute) | `didattica.php` |
| `puo_didattica_tutto` | Amministratore, abilitato al modulo Didattica o operatore dell'Ufficio didattico | `email.php`, `sostituzioni.php`, `uffici.php` |
| `puo_did_pratiche` | Chi lavora in tutta la Didattica e chi ha «Didattica · Pratiche, moduli e statistiche» | — |
| `puo_did_sedute` | Chi lavora in tutta la Didattica, i referenti dei consigli dei corsi di studio (solo le sedute dei loro consigli) e chi ha «Didattica · Sedute e verbali» (le sedute di tutti i consigli) | — |
| `puo_conv_tesi` | Chi lavora in tutta la Didattica, le persone dell'ufficio «Ufficio convenzioni di tesi» e chi ha «Didattica · Convenzioni di tesi» | `convenzioni_tesi.php`, `email.php` |
| `puo_tir_motorie` | Chi lavora in tutta la Didattica, le persone dell'ufficio «Ufficio tirocini (Scienze motorie)» e chi ha «Didattica · Tirocini Scienze motorie» | `tirocini_motorie.php` |
| `puo_tutorato` | Amministratore, abilitato al modulo Didattica, operatore dell'Ufficio didattico con il compito «bandi» o chi ha «Didattica · Tutorato» | `email.php`, `tutorato.php` |
| `puo_tirocini` | Chi lavora in tutta la Didattica e chi ha «Didattica · Tirocini» | `tirocini.php` |
| `puo_forms` | Amministratore o abilitato al modulo MyForms: può creare form nuovi | — |
| `puo_forms_cogestore` | Co-gestore di almeno un form, senza l'abilitazione al modulo | — |
| `puo_forms_vedere` | Entra in MyForms: abilitato al modulo, oppure co-gestore di almeno un form (vede solo i suoi) | `forms.php`, `forms_allegato.php`, `forms_risposte.php` |
| `puo_amministrazione` | Tutto il modulo Amministrazione: amministratori e «Modulo Amministrazione» | — |
| `puo_pubblicazioni` | Chi può tutto in Amministrazione e chi ha solo «Amministrazione · Richieste di pubblicazione» | `pubblicazioni.php` |
| `puo_amm_entrare` | Una delle due abilitazioni dell'Amministrazione: entra nel modulo | `amministrazione.php` |
| `puo_amm_modulistica` | Chi può tutto in Amministrazione e chi ha solo «Amministrazione · Modulistica» | — |
| `puo_amm_sos` | Chi può tutto in Amministrazione e chi ha solo «Amministrazione · SOS aule» | `sos_aule.php`, `sos_cartello.php` |
| `puo_sito_notizie` | Amministratori, «Modulo Sito pubblico» e «Sito pubblico · Notizie e pagine» | `comunicazioni.php` |
| `puo_sito_contatti` | Amministratori, «Modulo Sito pubblico» e «Sito pubblico · Contatti per gli studenti» | `contatti.php` |
| `puo_sito_menu` | Amministratori, «Modulo Sito pubblico» e «Sito pubblico · Menu, testata e home» | `menu.php`, `pulsanti_telefono.php`, `testata.php` |
| `puo_sito_area` | Amministratori, «Modulo Sito pubblico» e «Sito pubblico · Area personale (riquadri)» | `area_personale.php` |
| `puo_assistenza` | Amministratori e persone dell'ufficio fisso «Assistenza»: rispondono alle chat | `assistenza.php`, `didacticus.php`, `messaggi.php` |
| `puo_orientamento` | Amministratore o abilitato al modulo Eventi e seminari (Orientamento). Costa una query: si calcola solo se la pagina lo chiede | `report_ambiti.php` |
| `ha_caselle` | Gestisce almeno un'area con messaggi degli iscritti. Costa una query: si calcola solo se la pagina lo chiede | `messaggi.php` |
| `ha_sezioni` | Ha almeno un modulo o un'area da gestire (o è amministratore). Senza, il pannello rimanda all'area personale invece del 403 | `aree.php`, `cerca.php`, `dashboard.php`, `index.php`, `inizio.php` |

## 2. Il menu, modulo per modulo

Le voci fisse stanno in `MenuModuli`. Le voci che seguono l'area aperta (Dashboard, Eventi, Iscritti…) non sono qui: dipendono dall'area, non dal modulo.

### Eventi e seminari (`orientamento`)

| Voce | Indirizzo | Chi la vede | Pagine che la accendono |
|---|---|---|---|
| Report per ambito | `report_ambiti.php` | modulo Eventi e seminari | `report_ambiti.php` |

### Formazione Scuola Lavoro (`fsl`)

| Voce | Indirizzo | Chi la vede | Pagine che la accendono |
|---|---|---|---|
| Scuole e convenzioni | `fsl_scuole.php` | convenzioni FSL | `fsl_scuole.php`, `convenzione_file.php` |
| Numeri e report | `fsl.php` | modulo FSL | `fsl.php` |
| Anagrafe delle scuole | `scuole.php` | scuole FSL | `scuole.php` |

### Prenotazioni e risorse (`calendari`)

Nessuna voce fissa: le sue pagine seguono le aree del modulo.

### Didattica (`didattica`)

| Voce | Indirizzo | Chi la vede | Pagine che la accendono |
|---|---|---|---|
| Cosa devo fare | `didattica.php?tab=home` | tutta la Didattica | `didattica.php` |
| Pratiche degli studenti | `didattica.php?tab=pratiche` | pratiche, moduli e statistiche | `didattica.php` |
| Sedute e verbali | `didattica.php?tab=sedute` | sedute e verbali | `didattica.php` |
| Moduli e documenti | `didattica.php?tab=moduli` | pratiche, moduli e statistiche | `didattica.php` |
| Statistiche | `didattica.php?tab=statistiche` | pratiche, moduli e statistiche | `didattica.php` |
| Tirocini | `tirocini.php` | tirocini | `tirocini.php` |
| Tirocini Scienze motorie | `tirocini_motorie.php` | tirocini Scienze motorie | `tirocini_motorie.php` |
| Convenzioni di tesi | `convenzioni_tesi.php` | convenzioni di tesi | `convenzioni_tesi.php` |
| Tutorato · lettere di incarico | `tutorato.php?vista=cosa` | tutorato | `tutorato.php` |
| Sostituzioni | `sostituzioni.php` | tutta la Didattica | `sostituzioni.php` |
| Ricevimento | `didattica.php?tab=ufficio` | tutta la Didattica | `didattica.php` |
| Assistenza | `assistenza.php` | Assistenza | `assistenza.php` |
| Domande e risposte | `didacticus.php` | Assistenza | `didacticus.php` |

### MyForms (`forms`)

| Voce | Indirizzo | Chi la vede | Pagine che la accendono |
|---|---|---|---|
| MyForms | `forms.php` | MyForms | `forms.php`, `forms_risposte.php` |

### Amministrazione (`amministrazione`)

| Voce | Indirizzo | Chi la vede | Pagine che la accendono |
|---|---|---|---|
| Cosa devo fare | `amministrazione.php?tab=home` | Amministrazione (entra) | `amministrazione.php` |
| Modulistica | `amministrazione.php?tab=modulistica` | modulistica | `amministrazione.php` |
| Richieste di pubblicazione | `pubblicazioni.php?vista=arrivate` | richieste di pubblicazione | `pubblicazioni.php` |
| SOS aule | `sos_aule.php` | SOS aule | `sos_aule.php`, `sos_cartello.php` |

### Persone e permessi (`persone`)

| Voce | Indirizzo | Chi la vede | Pagine che la accendono |
|---|---|---|---|
| Chi gestisce cosa | `gestori.php` | amministratori | `gestori.php` |
| Utenti | `utenti.php` | amministratori | `utenti.php` |
| Uffici e persone | `uffici.php` | amministratori · tutta la Didattica | `uffici.php`, `uffici_ateneo.php` |
| Docenti | `anagrafe_docenti.php` | amministratori | `anagrafe_docenti.php` |
| Personale TA | `anagrafe_pta.php` | amministratori | `anagrafe_pta.php` |
| Insegnamenti | `anagrafe_insegnamenti.php` | amministratori | `anagrafe_insegnamenti.php` |
| Corsi di studio | `anagrafe_personale.php?vista=corsi` | amministratori | `anagrafe_personale.php` |
| Strutture e aggiornamento | `anagrafe_personale.php?vista=strutture` | amministratori | `anagrafe_personale.php` |

### Sito pubblico (`sito`)

| Voce | Indirizzo | Chi la vede | Pagine che la accendono |
|---|---|---|---|
| Testata e home | `testata.php` | menu, testata e home | `testata.php` |
| Pulsanti «Cosa vuoi fare?» | `pulsanti_telefono.php` | menu, testata e home | `pulsanti_telefono.php` |
| Menu | `menu.php` | menu, testata e home | `menu.php` |
| Notizie e pagine | `comunicazioni.php` | notizie del sito | `comunicazioni.php` |
| Contatti per gli studenti | `contatti.php` | contatti del sito | `contatti.php` |
| Area personale (riquadri) | `area_personale.php` | riquadri dell'area personale | `area_personale.php` |
| Aree di tutti i moduli | `aree.php` | amministratori | `aree.php`, `nuova_area.php` |

### Sistema (`sistema`)

| Voce | Indirizzo | Chi la vede | Pagine che la accendono |
|---|---|---|---|
| Protocollo (Titulus) | `protocollo.php` | amministratori | `protocollo.php` |
| Testi delle email | `email.php` | amministratori | `email.php` |
| Sistema e registri | `sistema.php` | amministratori | `sistema.php`, `audit_log.php`, `log_accessi.php`, `revisione_permessi.php`, `rapporto_annuale.php`, `uso.php` |
| Entra come… | `simula.php` | amministratori | `simula.php` |

## 3. Pagina per pagina

L'indirizzo è quello del file (si apre anche senza «.php»); la colonna «Nucleo» dice se la pagina è una rotta di `nucleo.php` (vedi la sezione 4).

| File | Indirizzo | Tipo | Chi la apre | Modulo del menu | Voce | Nucleo |
|---|---|---|---|---|---|---|
| `admin_footer.php` | — | scheda | non si apre: la include ogni pagina d'ingresso | — | — | — |
| `admin_header.php` | — | scheda | non si apre: la include ogni pagina d'ingresso | — | — | — |
| `allegato_a.php` | `admin/allegato_a.php` | pagina | convenzioni FSL | — | — | — |
| `amministrazione.php` | `admin/amministrazione.php` | pagina | Amministrazione (entra) | Amministrazione | Cosa devo fare; Modulistica | — |
| `amministrazione_campi.php` | — | scheda | come la pagina che la include (`amministrazione.php`); da sola dà 403 | Amministrazione | — | — |
| `amministrazione_home.php` | — | scheda | come la pagina che la include (`amministrazione.php`); da sola dà 403 | Amministrazione | — | — |
| `amministrazione_impostazioni.php` | — | scheda | come la pagina che la include (`amministrazione.php`); da sola dà 403 | Amministrazione | — | — |
| `amministrazione_modulistica.php` | — | scheda | come la pagina che la include (`amministrazione.php`); da sola dà 403 | Amministrazione | — | — |
| `anagrafe_docenti.php` | `admin/anagrafe_docenti.php` | pagina | amministratori | Persone e permessi | Docenti | — |
| `anagrafe_insegnamenti.php` | `admin/anagrafe_insegnamenti.php` | pagina | amministratori | Persone e permessi | Insegnamenti | — |
| `anagrafe_personale.php` | `admin/anagrafe_personale.php` | pagina | amministratori | Persone e permessi | Corsi di studio; Strutture e aggiornamento | — |
| `anagrafe_pta.php` | `admin/anagrafe_pta.php` | pagina | amministratori | Persone e permessi | Personale TA | — |
| `api_unread.php` | `admin/api_unread.php` | fuori | controllo proprio (sessione, chiave del cron o ruolo) | — | — | — |
| `archivio.php` | `admin/archivio.php` | pagina | chi gestisce attività dell'area | segue l'area aperta | — | — |
| `area_personale.php` | `admin/area_personale.php` | pagina | riquadri dell'area personale | Sito pubblico | Area personale (riquadri) | — |
| `aree.php` | `admin/aree.php` | pagina | chi ha almeno un modulo o un'area (senza: rimando all'area personale) | Sito pubblico | Aree di tutti i moduli | — |
| `assistenza.php` | `admin/assistenza.php` | pagina | Assistenza | Didattica | Assistenza | — |
| `assistenza_ajax.php` | `admin/assistenza_ajax.php` | fuori | controllo proprio (sessione, chiave del cron o ruolo) | — | — | — |
| `audit_log.php` | `admin/audit_log.php` | pagina | amministratori | Sistema | Sistema e registri | — |
| `cerca.php` | `admin/cerca.php` | pagina | chi ha almeno un modulo o un'area (senza: rimando all'area personale) | ingresso del pannello | — | — |
| `cerca_personale.php` | `admin/cerca_personale.php` | fuori | controllo proprio (sessione, chiave del cron o ruolo) | — | — | — |
| `comunicazioni.php` | `admin/comunicazioni.php` | pagina | notizie del sito | Sito pubblico | Notizie e pagine | — |
| `contatti.php` | `admin/contatti.php` | pagina | contatti del sito | Sito pubblico | Contatti per gli studenti | `admin/contatti` |
| `convenzione_file.php` | `admin/convenzione_file.php` | pagina | convenzioni FSL | Formazione Scuola Lavoro | Scuole e convenzioni | — |
| `convenzioni_tesi.php` | `admin/convenzioni_tesi.php` | pagina | convenzioni di tesi | Didattica | Convenzioni di tesi | — |
| `cron_backup.php` | `admin/cron_backup.php` | fuori | controllo proprio (sessione, chiave del cron o ruolo) | — | — | — |
| `cron_reminders.php` | `admin/cron_reminders.php` | fuori | controllo proprio (sessione, chiave del cron o ruolo) | — | — | — |
| `dashboard.php` | `admin/dashboard.php` | pagina | chi ha almeno un modulo o un'area (senza: rimando all'area personale) | ingresso del pannello | — | — |
| `didacticus.php` | `admin/didacticus.php` | pagina | Assistenza | Didattica | Domande e risposte | — |
| `didattica.php` | `admin/didattica.php` | pagina | Didattica | Didattica | Cosa devo fare; Pratiche degli studenti; Sedute e verbali; Moduli e documenti; Statistiche; Ricevimento | — |
| `didattica_accessi.php` | — | scheda | come la pagina che la include (`didattica.php`, `didattica_sedute.php`); da sola dà 403 | Didattica | — | — |
| `didattica_archivio.php` | — | scheda | come la pagina che la include (`didattica.php`, `didattica_sedute.php`); da sola dà 403 | Didattica | — | — |
| `didattica_home.php` | — | scheda | come la pagina che la include (`didattica.php`); da sola dà 403 | Didattica | — | — |
| `didattica_moduli.php` | — | scheda | come la pagina che la include (`didattica.php`); da sola dà 403 | Didattica | — | — |
| `didattica_pratiche.php` | — | scheda | come la pagina che la include (`didattica.php`); da sola dà 403 | Didattica | — | — |
| `didattica_sedute.php` | — | scheda | come la pagina che la include (`didattica.php`); da sola dà 403 | Didattica | — | — |
| `didattica_statistiche.php` | — | scheda | come la pagina che la include (`didattica.php`); da sola dà 403 | Didattica | — | — |
| `didattica_ufficio.php` | — | scheda | come la pagina che la include (`didattica.php`); da sola dà 403 | Didattica | — | — |
| `editor_upload.php` | `admin/editor_upload.php` | fuori | controllo proprio (sessione, chiave del cron o ruolo) | — | — | — |
| `email.php` | `admin/email.php` | pagina | amministratori · tutorato · tutta la Didattica · convenzioni FSL · convenzioni di tesi | Sistema | Testi delle email | — |
| `esporta_tabella.php` | `admin/esporta_tabella.php` | fuori | controllo proprio (sessione, chiave del cron o ruolo) | — | — | — |
| `eventi.php` | `admin/eventi.php` | pagina | chi gestisce attività dell'area | segue l'area aperta | — | — |
| `form_builder.php` | `admin/form_builder.php` | pagina | chi gestisce attività dell'area | segue l'area aperta | — | — |
| `forms.php` | `admin/forms.php` | pagina | MyForms | MyForms | MyForms | — |
| `forms_allegato.php` | `admin/forms_allegato.php` | pagina | MyForms | — | — | — |
| `forms_risposte.php` | `admin/forms_risposte.php` | pagina | MyForms | MyForms | MyForms | — |
| `fsl.php` | `admin/fsl.php` | pagina | convenzioni FSL | Formazione Scuola Lavoro | Numeri e report | `admin/fsl` |
| `fsl_scuole.php` | `admin/fsl_scuole.php` | pagina | convenzioni FSL | Formazione Scuola Lavoro | Scuole e convenzioni | `admin/fsl_scuole` |
| `gestori.php` | `admin/gestori.php` | pagina | amministratori | Persone e permessi | Chi gestisce cosa | `admin/gestori` |
| `impostazioni_area.php` | `admin/impostazioni_area.php` | pagina | gestori di tutta l'area | segue l'area aperta | — | — |
| `index.php` | `admin/index.php` | pagina | chi ha almeno un modulo o un'area (senza: rimando all'area personale) | ingresso del pannello | — | — |
| `inizio.php` | `admin/inizio.php` | pagina | chi ha almeno un modulo o un'area (senza: rimando all'area personale) | ingresso del pannello | — | — |
| `iscritti.php` | `admin/iscritti.php` | pagina | chi gestisce attività dell'area | segue l'area aperta | — | — |
| `log_accessi.php` | `admin/log_accessi.php` | pagina | amministratori | Sistema | Sistema e registri | — |
| `menu.php` | `admin/menu.php` | pagina | menu, testata e home | Sito pubblico | Menu | — |
| `messaggi.php` | `admin/messaggi.php` | pagina | chi ha una casella di messaggi · convenzioni FSL · Assistenza | — | — | — |
| `nuova_area.php` | `admin/nuova_area.php` | pagina | amministratori | Sito pubblico | Aree di tutti i moduli | — |
| `partecipanti.php` | `admin/partecipanti.php` | pagina | chi gestisce attività dell'area | segue l'area aperta | — | — |
| `parziali/chi_compila_cosa.php` | — | scheda | come la pagina che la include (`amministrazione_campi.php`); da sola dà 403 | Amministrazione | — | — |
| `parziali/costruttore_campi.php` | — | scheda | come la pagina che la include (`amministrazione_campi.php`, `forms.php`); da sola dà 403 | Amministrazione, MyForms | — | — |
| `parziali/da_compilare_schede.php` | — | scheda | come la pagina che la include (`pubblicazioni.php`); da sola dà 403 | Amministrazione | — | — |
| `parziali/impostazioni_pubblicazioni_email.php` | — | scheda | come la pagina che la include (`amministrazione_impostazioni.php`, `pubblicazioni.php`); da sola dà 403 | Amministrazione | — | — |
| `parziali/modulo_documento_campi.php` | — | scheda | come la pagina che la include (`amministrazione_modulistica.php`, `didattica_moduli.php`); da sola dà 403 | Amministrazione, Didattica | — | — |
| `prenotazioni_risorse.php` | `admin/prenotazioni_risorse.php` | pagina | gestori di tutta l'area | segue l'area aperta | — | — |
| `progetti.php` | `admin/progetti.php` | pagina | chi gestisce attività dell'area | segue l'area aperta | — | — |
| `protocollo.php` | `admin/protocollo.php` | pagina | amministratori | Sistema | Protocollo (Titulus) | — |
| `pubblicazioni.php` | `admin/pubblicazioni.php` | pagina | richieste di pubblicazione | Amministrazione | Richieste di pubblicazione | — |
| `pulsanti_telefono.php` | `admin/pulsanti_telefono.php` | pagina | menu, testata e home | Sito pubblico | Pulsanti «Cosa vuoi fare?» | `admin/pulsanti_telefono` |
| `push_ajax.php` | `admin/push_ajax.php` | fuori | controllo proprio (sessione, chiave del cron o ruolo) | — | — | — |
| `rapporto_annuale.php` | `admin/rapporto_annuale.php` | pagina | amministratori | Sistema | Sistema e registri | `admin/rapporto_annuale` |
| `report_ambiti.php` | `admin/report_ambiti.php` | pagina | modulo Eventi e seminari | Eventi e seminari | Report per ambito | — |
| `revisione_permessi.php` | `admin/revisione_permessi.php` | pagina | amministratori | Sistema | Sistema e registri | `admin/revisione_permessi` |
| `risorse.php` | `admin/risorse.php` | pagina | gestori di tutta l'area | segue l'area aperta | — | — |
| `scanner.php` | `admin/scanner.php` | pagina | chi gestisce attività dell'area | segue l'area aperta | — | — |
| `scuole.php` | `admin/scuole.php` | pagina | scuole FSL | Formazione Scuola Lavoro | Anagrafe delle scuole | — |
| `simula.php` | `admin/simula.php` | pagina | amministratori | Sistema | Entra come… | — |
| `sistema.php` | `admin/sistema.php` | pagina | amministratori | Sistema | Sistema e registri | — |
| `sondaggi.php` | `admin/sondaggi.php` | pagina | chi gestisce attività dell'area | segue l'area aperta | — | — |
| `sos_aule.php` | `admin/sos_aule.php` | pagina | SOS aule | Amministrazione | SOS aule | `admin/sos_aule` |
| `sos_cartello.php` | `admin/sos_cartello.php` | pagina | SOS aule | Amministrazione | SOS aule | `admin/sos_cartello` |
| `sostituzioni.php` | `admin/sostituzioni.php` | pagina | tutta la Didattica | Didattica | Sostituzioni | — |
| `stampa_badge.php` | `admin/stampa_badge.php` | pagina | chi gestisce attività dell'area | segue l'area aperta | — | — |
| `stampa_lista_iscritti.php` | `admin/stampa_lista_iscritti.php` | pagina | chi gestisce attività dell'area | segue l'area aperta | — | — |
| `stampa_qr_aula.php` | `admin/stampa_qr_aula.php` | pagina | qualunque utente con l'accesso (controlla il singolo dato) | — | — | — |
| `statistiche.php` | `admin/statistiche.php` | pagina | chi gestisce attività dell'area | segue l'area aperta | — | — |
| `testata.php` | `admin/testata.php` | pagina | menu, testata e home | Sito pubblico | Testata e home | — |
| `tirocini.php` | `admin/tirocini.php` | pagina | tirocini | Didattica | Tirocini | — |
| `tirocini_motorie.php` | `admin/tirocini_motorie.php` | pagina | tirocini Scienze motorie | Didattica | Tirocini Scienze motorie | — |
| `tutorato.php` | `admin/tutorato.php` | pagina | tutorato | Didattica | Tutorato · lettere di incarico | — |
| `uffici.php` | `admin/uffici.php` | pagina | amministratori · tutta la Didattica | Persone e permessi | Uffici e persone | — |
| `uffici_ateneo.php` | `admin/uffici_ateneo.php` | fuori | controllo proprio (sessione, chiave del cron o ruolo) | Persone e permessi | Uffici e persone | — |
| `uso.php` | `admin/uso.php` | pagina | amministratori | Sistema | Sistema e registri | `admin/uso` |
| `utenti.php` | `admin/utenti.php` | pagina | amministratori | Persone e permessi | Utenti | — |

## 4. Le rotte del Nucleo

Le pagine servite da `App\Http\Nucleo` (tabella `App\Portale\Instradamento\Rotte`). Il Nucleo chiede l'accesso a `PermessiPagine` PRIMA di costruire la pagina: la rotta non porta permessi, e la colonna «Chi la apre» qui sotto è letta dalla mappa. Il file vecchio resta dov'è, come guscio di due righe, quindi il suo indirizzo non muore.

| Rotta | Indirizzi | Pagina (classe) | File di oggi | Chi la apre |
|---|---|---|---|---|
| `contatti` | `contatti`, `pagine/contatti.php`, `pagine/contatti` | `App\Portale\Pagine\PaginaContatti` | `pagine/contatti.php` | pubblica (le regole proprie della pagina restano dentro la pagina) |
| `installa_iphone` | `installa_iphone`, `pagine/installa_iphone.php`, `pagine/installa_iphone` | `App\Portale\Pagine\PaginaInstallaIphone` | `pagine/installa_iphone.php` | pubblica (le regole proprie della pagina restano dentro la pagina) |
| `installa_android` | `installa_android`, `pagine/installa_android.php`, `pagine/installa_android` | `App\Portale\Pagine\PaginaInstallaAndroid` | `pagine/installa_android.php` | pubblica (le regole proprie della pagina restano dentro la pagina) |
| `conferma_identita` | `conferma_identita`, `pagine/conferma_identita.php`, `pagine/conferma_identita` | `App\Portale\Pagine\PaginaConfermaIdentita` | `pagine/conferma_identita.php` | pubblica (le regole proprie della pagina restano dentro la pagina) |
| `collega_telefono` | `collega_telefono`, `pagine/collega_telefono.php`, `pagine/collega_telefono` | `App\Portale\Pagine\PaginaTelefonoCollegato` | `pagine/collega_telefono.php` | pubblica (le regole proprie della pagina restano dentro la pagina) |
| `approva_pubblicazioni` | `approva_pubblicazioni`, `pagine/approva_pubblicazioni.php`, `pagine/approva_pubblicazioni` | `App\Portale\Pagine\PaginaApprovaPubblicazioni` | `pagine/approva_pubblicazioni.php` | pubblica (le regole proprie della pagina restano dentro la pagina) |
| `sos` | `sos`, `pagine/sos.php`, `pagine/sos` | `App\Portale\Pagine\PaginaSos` | `pagine/sos.php` | pubblica (le regole proprie della pagina restano dentro la pagina) |
| `sos_interventi` | `sos_interventi`, `pagine/sos_interventi.php`, `pagine/sos_interventi` | `App\Portale\Pagine\PaginaSosInterventi` | `pagine/sos_interventi.php` | pubblica (le regole proprie della pagina restano dentro la pagina) |
| `admin/contatti` | `admin/contatti`, `admin/contatti.php` | `App\Portale\Pagine\PaginaContattiPannello` | `admin/contatti.php` | contatti del sito |
| `admin/pulsanti_telefono` | `admin/pulsanti_telefono`, `admin/pulsanti_telefono.php` | `App\Portale\Pagine\PaginaPulsantiTelefono` | `admin/pulsanti_telefono.php` | menu, testata e home |
| `admin/fsl` | `admin/fsl`, `admin/fsl.php` | `App\Portale\Pagine\PaginaNumeriFsl` | `admin/fsl.php` | convenzioni FSL |
| `admin/fsl_scuole` | `admin/fsl_scuole`, `admin/fsl_scuole.php` | `App\Portale\Pagine\PaginaScuoleFsl` | `admin/fsl_scuole.php` | convenzioni FSL |
| `admin/sos_aule` | `admin/sos_aule`, `admin/sos_aule.php` | `App\Portale\Pagine\PaginaSosPannello` | `admin/sos_aule.php` | SOS aule |
| `admin/sos_cartello` | `admin/sos_cartello`, `admin/sos_cartello.php` | `App\Portale\Pagine\PaginaSosCartello` | `admin/sos_cartello.php` | SOS aule |
| `admin/revisione_permessi` | `admin/revisione_permessi`, `admin/revisione_permessi.php` | `App\Portale\Pagine\PaginaRevisionePermessi` | `admin/revisione_permessi.php` | amministratori |
| `admin/rapporto_annuale` | `admin/rapporto_annuale`, `admin/rapporto_annuale.php` | `App\Portale\Pagine\PaginaRapportoAnnuale` | `admin/rapporto_annuale.php` | amministratori |
| `admin/uso` | `admin/uso`, `admin/uso.php` | `App\Portale\Pagine\PaginaUso` | `admin/uso.php` | amministratori |
| `admin/gestori` | `admin/gestori`, `admin/gestori.php` | `App\Portale\Pagine\PaginaGestori` | `admin/gestori.php` | amministratori |
| `stampa_ricevuta` | `stampa_ricevuta`, `pagine/stampa_ricevuta.php`, `pagine/stampa_ricevuta` | `App\Portale\Pagine\PaginaStampaRicevuta` | `pagine/stampa_ricevuta.php` | pubblica (le regole proprie della pagina restano dentro la pagina) |
| `allegato_prenotazione` | `allegato_prenotazione`, `pagine/allegato_prenotazione.php`, `pagine/allegato_prenotazione` | `App\Portale\Pagine\PaginaAllegatoPrenotazione` | `pagine/allegato_prenotazione.php` | pubblica (le regole proprie della pagina restano dentro la pagina) |
| `i_miei_dati` | `i_miei_dati`, `pagine/i_miei_dati.php`, `pagine/i_miei_dati` | `App\Portale\Pagine\PaginaIMieiDati` | `pagine/i_miei_dati.php` | pubblica (le regole proprie della pagina restano dentro la pagina) |
| `notifiche` | `notifiche`, `pagine/notifiche.php`, `pagine/notifiche` | `App\Portale\Pagine\PaginaNotifiche` | `pagine/notifiche.php` | pubblica (le regole proprie della pagina restano dentro la pagina) |
| `prenotazioni` | `prenotazioni`, `pagine/prenotazioni.php`, `pagine/prenotazioni` | `App\Portale\Pagine\PaginaPrenotazioni` | `pagine/prenotazioni.php` | pubblica (le regole proprie della pagina restano dentro la pagina) |
| `risorsa_gestisci` | `risorsa_gestisci`, `pagine/risorsa_gestisci.php`, `pagine/risorsa_gestisci` | `App\Portale\Pagine\PaginaGestisciRisorsa` | `pagine/risorsa_gestisci.php` | pubblica (le regole proprie della pagina restano dentro la pagina) |
| `richiesta_risorsa` | `richiesta_risorsa`, `pagine/richiesta_risorsa.php`, `pagine/richiesta_risorsa` | `App\Portale\Pagine\PaginaRichiestaRisorsa` | `pagine/richiesta_risorsa.php` | pubblica (le regole proprie della pagina restano dentro la pagina) |
| `prenotazione_risorsa` | `prenotazione_risorsa`, `pagine/prenotazione_risorsa.php`, `pagine/prenotazione_risorsa` | `App\Portale\Pagine\PaginaPrenotazioneRisorsa` | `pagine/prenotazione_risorsa.php` | pubblica (le regole proprie della pagina restano dentro la pagina) |
| `prenotazione_mezzo` | `prenotazione_mezzo`, `pagine/prenotazione_mezzo.php`, `pagine/prenotazione_mezzo` | `App\Portale\Pagine\PaginaMezzo` | `pagine/prenotazione_mezzo.php` | pubblica (le regole proprie della pagina restano dentro la pagina) |
| `diario_bordo` | `diario_bordo`, `pagine/diario_bordo.php`, `pagine/diario_bordo` | `App\Portale\Pagine\PaginaDiarioBordo` | `pagine/diario_bordo.php` | pubblica (le regole proprie della pagina restano dentro la pagina) |
| `richiesta_allegato` | `richiesta_allegato`, `pagine/richiesta_allegato.php`, `pagine/richiesta_allegato` | `App\Portale\Pagine\PaginaAllegatoRichiestaRisorsa` | `pagine/richiesta_allegato.php` | pubblica (le regole proprie della pagina restano dentro la pagina) |
| `prenotazione_risorsa_allegato` | `prenotazione_risorsa_allegato`, `pagine/prenotazione_risorsa_allegato.php`, `pagine/prenotazione_risorsa_allegato` | `App\Portale\Pagine\PaginaAllegatoPrenotazioneRisorsa` | `pagine/prenotazione_risorsa_allegato.php` | pubblica (le regole proprie della pagina restano dentro la pagina) |
| `azione_rapida` | `azione_rapida`, `pagine/azione_rapida.php`, `pagine/azione_rapida` | `App\Portale\Pagine\PaginaAzioneRapida` | `pagine/azione_rapida.php` | pubblica (le regole proprie della pagina restano dentro la pagina) |
| `conta_uso` | `conta_uso`, `pagine/conta_uso.php`, `pagine/conta_uso` | `App\Portale\Pagine\PaginaContaUso` | `pagine/conta_uso.php` | pubblica (le regole proprie della pagina restano dentro la pagina) |
| `api/app/v1/chi-sono` | `api/app/v1/chi-sono`, `api/app/v1/chi-sono.php` | `App\Portale\Pagine\PaginaAppChiSono` | `api/app/v1/chi-sono.php` | pubblica (le regole proprie della pagina restano dentro la pagina) |
| `api/app/v1/home` | `api/app/v1/home`, `api/app/v1/home.php` | `App\Portale\Pagine\PaginaAppHome` | `api/app/v1/home.php` | pubblica (le regole proprie della pagina restano dentro la pagina) |
| `api/app/v1/azioni` | `api/app/v1/azioni`, `api/app/v1/azioni.php` | `App\Portale\Pagine\PaginaAppAzioni` | `api/app/v1/azioni.php` | pubblica (le regole proprie della pagina restano dentro la pagina) |
| `api/app/v1/notifiche` | `api/app/v1/notifiche`, `api/app/v1/notifiche.php` | `App\Portale\Pagine\PaginaAppNotifiche` | `api/app/v1/notifiche.php` | pubblica (le regole proprie della pagina restano dentro la pagina) |
| `api/app/v1/eventi` | `api/app/v1/eventi`, `api/app/v1/eventi.php` | `App\Portale\Pagine\PaginaAppEventi` | `api/app/v1/eventi.php` | pubblica (le regole proprie della pagina restano dentro la pagina) |
| `api/app/v1/risorse` | `api/app/v1/risorse`, `api/app/v1/risorse.php` | `App\Portale\Pagine\PaginaAppRisorse` | `api/app/v1/risorse.php` | pubblica (le regole proprie della pagina restano dentro la pagina) |
| `api/app/v1/risorse/disponibilita` | `api/app/v1/risorse/disponibilita`, `api/app/v1/risorse/disponibilita.php` | `App\Portale\Pagine\PaginaAppDisponibilita` | `api/app/v1/risorse/disponibilita.php` | pubblica (le regole proprie della pagina restano dentro la pagina) |
| `api/app/v1/risorse/prenotazioni` | `api/app/v1/risorse/prenotazioni`, `api/app/v1/risorse/prenotazioni.php` | `App\Portale\Pagine\PaginaAppPrenotazioniRisorse` | `api/app/v1/risorse/prenotazioni.php` | pubblica (le regole proprie della pagina restano dentro la pagina) |
| `api/app/v1/sos` | `api/app/v1/sos`, `api/app/v1/sos.php` | `App\Portale\Pagine\PaginaAppSos` | `api/app/v1/sos.php` | pubblica (le regole proprie della pagina restano dentro la pagina) |
| `api/app/v1/sos/invia` | `api/app/v1/sos/invia`, `api/app/v1/sos/invia.php` | `App\Portale\Pagine\PaginaAppSosInvio` | `api/app/v1/sos/invia.php` | pubblica (le regole proprie della pagina restano dentro la pagina) |
| `api/app/v1/sos/segnalazione` | `api/app/v1/sos/segnalazione`, `api/app/v1/sos/segnalazione.php` | `App\Portale\Pagine\PaginaAppSosSegnalazione` | `api/app/v1/sos/segnalazione.php` | pubblica (le regole proprie della pagina restano dentro la pagina) |
| `api/app/v1/sos/interventi` | `api/app/v1/sos/interventi`, `api/app/v1/sos/interventi.php` | `App\Portale\Pagine\PaginaAppSosInterventi` | `api/app/v1/sos/interventi.php` | pubblica (le regole proprie della pagina restano dentro la pagina) |
| `api/app/v1/pubblicazioni` | `api/app/v1/pubblicazioni`, `api/app/v1/pubblicazioni.php` | `App\Portale\Pagine\PaginaAppPubblicazioni` | `api/app/v1/pubblicazioni.php` | pubblica (le regole proprie della pagina restano dentro la pagina) |
| `api/app/v1/profilo` | `api/app/v1/profilo`, `api/app/v1/profilo.php` | `App\Portale\Pagine\PaginaAppProfilo` | `api/app/v1/profilo.php` | pubblica (le regole proprie della pagina restano dentro la pagina) |

## 5. SOS aule: chi entra dove

| Pagina | Chi entra |
|---|---|
| `sos.php` | Senza accesso: login, poi si torna all'aula del QR. Invia chi ha un profilo ammesso dalle impostazioni, con il modulo acceso. Una segnalazione la vede solo chi l'ha inviata e chi la gestisce (referente, studente a cui è affidata). |
| `sos_interventi.php` | Referenti delle aule (solo le loro), responsabili di riserva (tutte), studenti part-time in servizio (solo quelle affidate a loro). |
| `admin/sos_aule.php` (anche foto e scarichi del registro) | Tutto il modulo Amministrazione. |
| `admin/sos_cartello.php` | Tutto il modulo Amministrazione. |
