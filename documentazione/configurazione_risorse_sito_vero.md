# Prenotazioni e risorse: la configurazione da rifare nel sito vero

Fatta nella copia di prova (mydibest_pp) il 06/12/2026, ricavata da LibreBooking (calendari, risorse, gruppi amministratori, attributi).
Nel sito vero si rifà uguale, con le aree NASCOSTE finché non si decide di aprirle.

ATTENZIONE per gennaio: l'importazione da LibreBooking (R6) oggi CREA aree e risorse. Se queste esistono già (fatte a mano), prima di
lanciarla va insegnato all'importatore ad agganciarsi alle risorse esistenti per nome, oppure si riempie a mano librebooking_corrispondenze.
Altrimenti nascono doppioni.

## Le 4 aree

Pannello → Aree → «Nuova area»: tipo «Aule, laboratori e sportelli», senza home e senza voce di menu (nascono nascoste).

| Area | Indirizzo | Sottotitolo |
|---|---|---|
| Laboratori a ore | laboratori_a_ore | Laboratori strumentali prenotabili a ore (SEM, Microsonda, TEM, Laser) |
| Laboratori a campioni | laboratori_a_campioni | Analisi su campioni: invii la richiesta, il laboratorio la prende in carico e ti dice quando è pronta |
| Aule | aule | Aule del Dipartimento, compresa l'Aula informatica di Scienze naturali |
| Parco auto | parco_auto | Auto e furgoni del Dipartimento, con diario di bordo |

## Le 18 risorse

Uguale per tutte: chi può prenotare = chiunque abbia fatto l'accesso; chiedi il motivo; prenotabile; preavviso 0 ore; nessun colore.
I responsabili si aggiungono da «Chi se ne occupa» (anagrafe), con «riceve le email» e «approva e rifiuta».

**Laboratori a ore** — tipo Laboratorio, «a orario», slot 60 minuti, fino a 11 slot, fino a 90 giorni, con approvazione,
lunedì–venerdì 08:00–19:00 (sabato e domenica chiusi).

| Risorsa | Referente (testo) | Responsabili |
|---|---|---|
| Laboratorio SEM | Mariano Davoli | Davoli Mariano, Cannata Chiara Benedetta |
| Laboratorio Microsonda | Mariano Davoli | Davoli Mariano, Cannata Chiara Benedetta |
| Laboratorio TEM | Ida Perrotta | Perrotta Ida |
| Laboratorio Laser Ablation | Chiara Benedetta Cannata | Cannata Chiara Benedetta |
| Laboratorio Laser ICP-MS | Chiara Benedetta Cannata | Cannata Chiara Benedetta |

**Laboratori a campioni** — tipo Laboratorio, «a richiesta», con approvazione.

| Risorsa | Luogo | Responsabili |
|---|---|---|
| Laboratorio Chimico-Acque (descrizione da LibreBooking) | Cubo 14B, 2° piano | Cuscino Maria Antonella |
| Laboratorio di Geotecnica delle Terre | Cubo 14B, piano terra | Bocci Marco |
| Laboratorio di Preparazione Campioni | Cubo 14B, piano terra | Bocci Marco |
| Laboratorio Marino | Cubo 14B, piano terra | Bocci Marco |
| Laboratorio Sezioni Sottili | — | Colonnese Francesco |
| Laboratorio XRF-XRD | — | Niceforo Giancarlo |

**Campi della prenotazione** di tutti gli 11 laboratori (tutti obbligatori), come gli attributi di LibreBooking:
Numero di cellulare (telefono) · Ruolo (tendina: Docente, Ricercatore, Dottorando, Assegnista, Studente, PTA, Altro) ·
Svolge attività di (tendina: Ricerca, Tesi, Tirocinio, Borsa di studio, Conto terzi, Altro) · Per svolgere attività inerenti al progetto (testo) ·
Responsabile scientifico (testo). Solo Sezioni Sottili ha in più: La spesa graverà sui seguenti fondi (testo).
Non riportati: «Sui seguenti campioni» (la richiesta ha già descrizione e allegati) ed «Eventuali note da parte degli amministratori» (ci sono i messaggi).

**Aule** — Aula Informatica Naturali: tipo Aula, «a orario», slot 60 minuti, fino a 12 slot, fino a 180 giorni, SENZA approvazione,
ripetizione settimanale consentita, lunedì–venerdì 08:00–20:00. Referente Gianni Giglio; responsabili Giglio Gianni, Romano Viviana, Dodaro Emanuele.

**Parco auto** — tipo «Auto o mezzo», «dal… al…», passi di 60 minuti, fino a 90 giorni, nessun orario (sempre prenotabile),
Diario di bordo ACCESO (campo in più: Segnalazioni e osservazioni).

| Mezzo | Approvazione | Responsabili |
|---|---|---|
| Fiat Doblò (CN640MY) | no | Colonnese Francesco |
| Fiat Palio (CD806VL) | no | Colonnese Francesco |
| Panda Nuova 4x4 (EL491RR) | no | Colonnese Francesco |
| Panda Vecchia (AV733VD) | no | Colonnese Francesco |
| Ford Transit (CF959XZ) | sì | Sperone Emilio, Dodaro Emanuele |
| Furgone Volkswagen (VRA04448) | sì | Sperone Emilio, Dodaro Emanuele |

## Da sistemare a mano dopo (Impostazioni dell'area)

Il testo di benvenuto di ogni area dice «scegli la risorsa e prenota uno slot libero»: per Laboratori a campioni e Parco auto va cambiato.
TEM: in LibreBooking il gruppo ha un'email personale (yahoo); nel portale vale quella di Ateneo.
