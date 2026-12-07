# Prenotazioni e risorse: la configurazione da rifare nel sito vero

Fatta nella copia di prova (mydibest_pp) il 06/12/2026, ricavata da LibreBooking (calendari, risorse, gruppi amministratori, attributi).
Nel sito vero si rifà uguale, con le aree NASCOSTE finché non si decide di aprirle.

**FATTO nel sito vero il 07/12/2026** (commit dfcf7d0 caricato): 4 aree (p_id 11-14, nascoste, senza home né menu), 18 risorse (id 3-20, uguali
alla copia di prova), campi, 96 servizi, diario e ritiro accesi sulle 6 auto, responsabili con «riceve le email» e «approva». Restano: testo di
benvenuto delle aree, voce «Prenotazioni» nel menu, apertura delle aree quando si decide.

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
Diario di bordo ACCESO (= obbligatorio dalla v170; campo in più: Segnalazioni e osservazioni) e Ritiro e riconsegna ACCESO (un mezzo nuovo nasce già con tutti e due accesi).

| Mezzo | Approvazione | Responsabili |
|---|---|---|
| Fiat Doblò (CN640MY) | no | Colonnese Francesco |
| Fiat Palio (CD806VL) | no | Colonnese Francesco |
| Panda Nuova 4x4 (EL491RR) | no | Colonnese Francesco |
| Panda Vecchia (AV733VD) | no | Colonnese Francesco |
| Ford Transit (CF959XZ) | sì | Sperone Emilio, Dodaro Emanuele |
| Furgone Volkswagen (VRA04448) | sì | Sperone Emilio, Dodaro Emanuele |

## Servizi e analisi degli 11 laboratori (dai «Prodotti/servizi» di LibreBooking)

Messi nella copia di prova il 06/12/2026 (Pannello → Risorse → scheda della risorsa → «Servizi e analisi»). Tra parentesi la quantità
massima per prenotazione presa da LibreBooking (— = nessun limite); giorni lavorativi vuoti (in LibreBooking non ci sono: li mettono i
referenti). «Numero Campioni» di LibreBooking NON è un servizio: nei 5 laboratori a ore è acceso «Chiedi anche quanti campioni»; nei
laboratori a campioni il numero di campioni si chiede sempre. Nel sito vero conviene «Copia i servizi da» dove due laboratori coincidono
in parte (Geotecnica, Marino e Preparazione Campioni hanno molte voci uguali).

**Laboratorio SEM** (5): Preparazione campione per SEM (1) · SEM (1) · SEM - Analisi chimica del legante (1) · SEM Mappe RX areali (1) · SEM Mappe RX lineari (1)

**Laboratorio Microsonda** (1): Microsonda EPMA (1)

**Laboratorio TEM** (5): Allestimento secondo la procedura standard (1) · Analisi EDS al TEM Jeol JEM-1400 PLUS (1) · Osservazione TEM Jeol JEM-1400 PLUS (1) · Preparazione di campioni non inclusi (1) · Produzione di sezioni ultrasottili (1)

**Laboratorio Laser Ablation** (1): Determinazione di elementi in Tracce e Terre Rare tramite analisi LA-ICP-MS (1)

**Laboratorio Laser ICP-MS** (5): Analisi su acque tramite ICP-MS (1) · Analisi su rocce e suoli Tramite ICP-MS: Attacco Acido (1) · Analisi su rocce e suoli tramite ICP-MS: Metalli e Terre Rare (1) · Analisi su rocce e suoli tramite ICP-MS: Terre Rare (1) · Determinazione di elementi in Tracce e Terre Rare tramite analisi LA-ICP-MS (1)

**Laboratorio Chimico-Acque** (8): Analisi di soluzioni acquose per Cromatografia Ionica (HPLC) (1) · Analisi Idrochimica: Alcalinità (1) · Analisi Idrochimica: analisi parametri labili (1) · Determinazione del ferro ferroso mediante titolazione (1) · Determinazione della percentuale in peso del ferro ferroso mediante titolazione (1) · Determinazione per specie ioniche (qualitativa e quantitativa) dei Sali Solubili (1) · L.O.I. (determinazione della percentuale in peso di H2O) (1) · Preparazione Sali Solubili (1)

**Laboratorio di Geotecnica delle Terre** (25): Analisi Granulometrica - Trattenuto singolo setaccio (50) · Analisi granulometrica di aggregati con crivelli e setacci (15) · Analisi granulometrica di una terra per sedimentazione (1) · Analisi granulometrica di una terra per vagliatura a secco con crivelli e setacci (15) · Analisi granulometrica di una terra per vagliatura per via umida con crivelli e setacci (1) · Analisi sedimentologica (30) · Apertura Campioni (50) · Asciugatura campioni in forno (30) · Calcimetria di terre e rocce (1) · Conservazione di parte del campione (1) · Contenuto di acqua naturale (50) · Determinazione del colore con il metodo Munsell (—) · Equivalente in sabbia (1) · Limiti di consistenza Atterberg (Plastico e Liquido) (1) · Limiti di consistenza Atterberg (Ritiro) (1) · Percentuale di legante (20) · Percentuale di sostanza organica (1) · Peso dell'unità di volume con pesata idrostatica (1) · Peso specifico dei grani (1) · Peso unità di volume (14) · Prova di consolidazione edometrica (1) · Prova di taglio con scissometro da laboratorio (1) · Prova di taglio diretto CD (1) · Quartatura (30) · Rilievo dimensionale (1)

**Laboratorio di Preparazione Campioni** (12): Apertura Campioni (50) · Asciugatura campioni in forno (30) · Conservazione di parte del campione (1) · Determinazione del colore con il metodo Munsell (—) · Monitoraggio ambientale Analisi Membrana SEM (1) · Monitoraggio ambientale e prelievo di fibre e polveri aero disperse. (1) · Percentuale di legante (20) · Pesatura campioni (1) · Preparazione di polveri con mulini (50) · Preparazione granulati (30) · Quartatura (30) · Separazione magnetica minerali con Frantz (1)

**Laboratorio Marino** (17): Analisi al Granulometro Ottico Analysette 28 (15) · Analisi Granulometrica - Trattenuto singolo setaccio (50) · Analisi granulometrica di aggregati con crivelli e setacci (17) · Analisi granulometrica di una terra per sedimentazione (1) · Analisi granulometrica di una terra per sedimentazione con acquisizione digitale tramite sistema automatizzato Pario (3) · Analisi granulometrica di una terra per vagliatura a secco con crivelli e setacci (15) · Analisi granulometrica di una terra per vagliatura per via umida con crivelli e setacci (1) · Analisi sedimentologica (30) · Apertura Campioni (50) · Asciugatura campioni in forno (30) · Conservazione di parte del campione (1) · Contenuto di acqua naturale (50) · Determinazione del colore con il metodo Munsell (—) · Peso specifico dei grani (1) · Peso unità di volume (15) · Quartatura (30) · Rilievo dimensionale (1)

**Laboratorio Sezioni Sottili** (12): Impregnazione di Materiali Incoerenti con Resine Epossidiche, ( Sabbie, Malte, ecc. ) (1) · Inglobatura di materiali per sezione sottile (1) · Preparati Archeologici ( Orientati e non ) (1) · Preparati di tipo Bulk (1) · Preparati Speciali per i Beni Culturali (1) · Realizzazione di Tagli da Esposizione (1) · Sezione sottile di materiali lapidei naturale e/o artificiali (1) · Sezione sottile lucida di materiali lapidei naturale e/o artificiali (1) · Sezioni Sottili di Separati ( Polveri ) (1) · Sezioni Sottili di Tele, di Dipinti, Malte, Intonaci, Cocci, Laterizi Ecc. (1) · Sezioni Sottili per Argon- Laser. (1) · Sezioni Sottili per Microanalisi Elettronica (1)

**Laboratorio XRF-XRD** (5): Analisi XRD individuazione Minerali argillosi (1) · Analisi XRD qualitativa con interpretazione (1) · Analisi XRD qualitativa senza interpretazione (1) · Analisi XRF qualitativa e quantitativa (1) · Preparazione pastiglie da polveri per analisi XRF (1)

## Da sistemare a mano dopo (Impostazioni dell'area)

Il testo di benvenuto di ogni area dice «scegli la risorsa e prenota uno slot libero»: per Laboratori a campioni e Parco auto va cambiato.
TEM: in LibreBooking il gruppo ha un'email personale (yahoo); nel portale vale quella di Ateneo.
