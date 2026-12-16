<?php

declare(strict_types=1);

namespace App\Core\Schema;

/**
 * Struttura del database del portale: tabelle e colonne che l'aggiornamento automatico (Migrazioni) crea se mancano.
 * Spostata da inc/schema.php senza modifiche: ogni nuova tabella o colonna si aggiunge qui (con il commento della versione)
 * e si alza Migrazioni::VERSIONE.
 */
final class Definizioni
{
    /**
     * 1. Tabelle di servizio (prima create dalle singole pagine a ogni richiesta): nome => CREATE TABLE IF NOT EXISTS.
     *
     * @return array<string, string>
     */
    public static function tabelle(): array
    {
    return [
        // v90: «Chi contattare per cosa» della pagina pubblica Contatti (admin/contatti.php): solo recapiti istituzionali scelti dal Dipartimento, mai le persone degli uffici
        'contatti_studenti' => "CREATE TABLE IF NOT EXISTS contatti_studenti (
            id INT AUTO_INCREMENT PRIMARY KEY, titolo VARCHAR(150) NOT NULL DEFAULT '', per_cosa VARCHAR(500) NOT NULL DEFAULT '', luogo VARCHAR(255) NOT NULL DEFAULT '',
            orari VARCHAR(255) NOT NULL DEFAULT '', email VARCHAR(150) NOT NULL DEFAULT '', telefono VARCHAR(60) NOT NULL DEFAULT '', link_etichetta VARCHAR(100) NOT NULL DEFAULT '',
            link_url VARCHAR(500) NOT NULL DEFAULT '', ordine INT NOT NULL DEFAULT 0, visibile TINYINT(1) NOT NULL DEFAULT 0, creato_il DATETIME DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_visibile (visibile, ordine)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'slide_home' => "CREATE TABLE IF NOT EXISTS slide_home (
            id INT AUTO_INCREMENT PRIMARY KEY, immagine_path VARCHAR(255) NOT NULL, titolo VARCHAR(255) DEFAULT '',
            sottotitolo VARCHAR(255) DEFAULT '', link VARCHAR(500) DEFAULT '', ordine INT DEFAULT 0, attiva TINYINT(1) DEFAULT 1,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP, INDEX idx_ordine (ordine)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'log_accessi' => "CREATE TABLE IF NOT EXISTS log_accessi (
            id INT AUTO_INCREMENT PRIMARY KEY, utente_id INT DEFAULT NULL, email VARCHAR(255), nome VARCHAR(100), cognome VARCHAR(100),
            ip VARCHAR(45), user_agent VARCHAR(512), tipo VARCHAR(40) DEFAULT 'sso', created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_uid (utente_id), INDEX idx_cat (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'log_email' => "CREATE TABLE IF NOT EXISTS log_email (
            id INT AUTO_INCREMENT PRIMARY KEY, destinatario VARCHAR(255), oggetto VARCHAR(255), esito TINYINT(1) DEFAULT 0,
            canale VARCHAR(10) DEFAULT 'smtp', errore VARCHAR(500) DEFAULT NULL, created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_cat (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'rate_limit_attempts' => "CREATE TABLE IF NOT EXISTS rate_limit_attempts (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, ip_hash CHAR(64) NOT NULL, endpoint VARCHAR(80) NOT NULL, hit_at DATETIME NOT NULL,
            INDEX idx_ip_ep (ip_hash, endpoint), INDEX idx_hit (hit_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v22: anagrafe delle scuole (open data del Ministero dell'Istruzione), chiave il codice meccanografico
        'scuole' => "CREATE TABLE IF NOT EXISTS scuole (
            codice VARCHAR(10) NOT NULL PRIMARY KEY, denominazione VARCHAR(255) NOT NULL DEFAULT '',
            istituto_codice VARCHAR(10) DEFAULT NULL, istituto_denominazione VARCHAR(255) DEFAULT NULL,
            tipo VARCHAR(150) DEFAULT '', comune VARCHAR(120) DEFAULT '', provincia VARCHAR(80) DEFAULT '', regione VARCHAR(80) DEFAULT '',
            indirizzo VARCHAR(255) DEFAULT '', cap VARCHAR(10) DEFAULT '', email VARCHAR(150) DEFAULT '', pec VARCHAR(150) DEFAULT '',
            statale TINYINT(1) NOT NULL DEFAULT 1, anno_scolastico VARCHAR(12) DEFAULT '', aggiornata_il DATETIME DEFAULT NULL,
            INDEX idx_istituto (istituto_codice), INDEX idx_comune (comune), INDEX idx_regione (regione)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v23: anagrafe del personale di Ateneo (API pubbliche del portale), chiave l'ID del portale (nome.cognome);
        // origine = struttura sincronizzata da cui arriva la persona
        // v30: dati della scheda di Ateneo modificati dalla persona dall'Area personale (vuoto = dato del portale);
        // tabella separata: l'aggiornamento settimanale dalle API non li sovrascrive
        // v31: anagrafe degli insegnamenti dei corsi del Dipartimento (API activities del portale di Ateneo)
        'insegnamenti' => "CREATE TABLE IF NOT EXISTS insegnamenti (
            id INT NOT NULL PRIMARY KEY, codice VARCHAR(30) DEFAULT '', nome VARCHAR(255) NOT NULL DEFAULT '',
            cds_cod VARCHAR(20) DEFAULT '', cds_nome VARCHAR(255) DEFAULT '', anno_corso TINYINT DEFAULT NULL, anno_accademico SMALLINT DEFAULT NULL, coorte SMALLINT DEFAULT NULL,
            semestre VARCHAR(60) DEFAULT '', ssd_cod VARCHAR(20) DEFAULT '', ssd VARCHAR(150) DEFAULT '', lingua VARCHAR(60) DEFAULT '',
            docente VARCHAR(150) DEFAULT '', docente_id VARCHAR(30) DEFAULT '', partizione VARCHAR(150) DEFAULT '', padre_id INT DEFAULT NULL,
            dipartimento_cod VARCHAR(20) DEFAULT '', presente TINYINT(1) NOT NULL DEFAULT 1, aggiornato_il DATETIME DEFAULT NULL,
            INDEX idx_cds (cds_cod), INDEX idx_aa (anno_accademico), INDEX idx_nome (nome)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v32: Calendari e risorse (aree di tipo "calendario"): aule, laboratori e sportelli prenotabili a slot,
        // orari settimanali, chiusure (risorsa_id NULL = tutta l'area) e prenotazioni
        'risorse' => "CREATE TABLE IF NOT EXISTS risorse (
            id INT AUTO_INCREMENT PRIMARY KEY, pagina_id INT NOT NULL, nome VARCHAR(150) NOT NULL DEFAULT '', tipo VARCHAR(20) NOT NULL DEFAULT 'aula',
            descrizione TEXT DEFAULT NULL, luogo VARCHAR(255) DEFAULT '', capienza INT DEFAULT NULL, referente VARCHAR(150) DEFAULT '',
            email_notifiche VARCHAR(500) DEFAULT '', durata_slot SMALLINT NOT NULL DEFAULT 60, max_slot TINYINT NOT NULL DEFAULT 2,
            anticipo_ore SMALLINT NOT NULL DEFAULT 2, max_giorni SMALLINT NOT NULL DEFAULT 60, accesso VARCHAR(20) NOT NULL DEFAULT 'tutti',
            approvazione TINYINT(1) NOT NULL DEFAULT 0, ripetizione TINYINT(1) NOT NULL DEFAULT 0, chiede_motivo TINYINT(1) NOT NULL DEFAULT 1,
            attiva TINYINT(1) NOT NULL DEFAULT 1, ordine INT NOT NULL DEFAULT 0, creata_il DATETIME DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_pagina (pagina_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'risorse_orari' => "CREATE TABLE IF NOT EXISTS risorse_orari (
            id INT AUTO_INCREMENT PRIMARY KEY, risorsa_id INT NOT NULL, giorno TINYINT NOT NULL, dalle TIME NOT NULL, alle TIME NOT NULL,
            INDEX idx_risorsa (risorsa_id, giorno)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'risorse_chiusure' => "CREATE TABLE IF NOT EXISTS risorse_chiusure (
            id INT AUTO_INCREMENT PRIMARY KEY, pagina_id INT NOT NULL, risorsa_id INT DEFAULT NULL, dal DATE NOT NULL, al DATE NOT NULL,
            motivo VARCHAR(255) DEFAULT '', dalle TIME DEFAULT NULL, alle TIME DEFAULT NULL, creata_da VARCHAR(200) NOT NULL DEFAULT '',
            INDEX idx_pagina (pagina_id, dal, al), INDEX idx_risorsa (risorsa_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'prenotazioni_risorse' => "CREATE TABLE IF NOT EXISTS prenotazioni_risorse (
            id INT AUTO_INCREMENT PRIMARY KEY, risorsa_id INT NOT NULL, utente_id INT DEFAULT NULL, nome VARCHAR(100) DEFAULT '', cognome VARCHAR(100) DEFAULT '',
            email VARCHAR(255) DEFAULT '', inizio DATETIME NOT NULL, fine DATETIME NOT NULL, motivo VARCHAR(500) DEFAULT '',
            stato VARCHAR(20) NOT NULL DEFAULT 'confermata', serie VARCHAR(12) DEFAULT NULL, codice VARCHAR(20) NOT NULL,
            nota_gestore VARCHAR(500) DEFAULT '', promemoria_inviato TINYINT(1) NOT NULL DEFAULT 0, creata_il DATETIME DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_codice (codice), INDEX idx_risorsa (risorsa_id, inizio), INDEX idx_utente (utente_id), INDEX idx_stato (stato, inizio)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'personale_modifiche' => "CREATE TABLE IF NOT EXISTS personale_modifiche (
            persona_id VARCHAR(80) NOT NULL PRIMARY KEY, telefono VARCHAR(60) DEFAULT '', ufficio VARCHAR(255) DEFAULT '',
            ricevimento TEXT DEFAULT NULL, bio TEXT DEFAULT NULL, sito VARCHAR(255) DEFAULT '', aggiornata_il DATETIME DEFAULT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'personale_ateneo' => "CREATE TABLE IF NOT EXISTS personale_ateneo (
            id VARCHAR(80) NOT NULL PRIMARY KEY, cognome VARCHAR(100) NOT NULL DEFAULT '', nome VARCHAR(100) NOT NULL DEFAULT '',
            email VARCHAR(150) DEFAULT '', telefono VARCHAR(60) DEFAULT '', ufficio VARCHAR(255) DEFAULT '',
            ruolo_cod VARCHAR(10) DEFAULT '', ruolo VARCHAR(150) DEFAULT '', struttura_cod VARCHAR(20) DEFAULT '', struttura VARCHAR(255) DEFAULT '',
            gruppo VARCHAR(10) NOT NULL DEFAULT 'altro', docente TINYINT(1) NOT NULL DEFAULT 0, ssd_cod VARCHAR(20) DEFAULT '', ssd VARCHAR(150) DEFAULT '',
            origine VARCHAR(20) DEFAULT '', attivo TINYINT(1) NOT NULL DEFAULT 1, aggiornata_il DATETIME DEFAULT NULL, uscita_il DATETIME DEFAULT NULL,
            dettaglio_json MEDIUMTEXT DEFAULT NULL, dettaglio_il DATETIME DEFAULT NULL,
            INDEX idx_email (email), INDEX idx_gruppo (gruppo), INDEX idx_struttura (struttura_cod), INDEX idx_cognome (cognome)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v23: strutture di Ateneo da cui prendere personale e corsi di studio (DiBEST di partenza)
        'anagrafe_strutture' => "CREATE TABLE IF NOT EXISTS anagrafe_strutture (
            codice VARCHAR(20) NOT NULL PRIMARY KEY, nome VARCHAR(255) NOT NULL DEFAULT '', persone INT NOT NULL DEFAULT 0,
            corsi INT NOT NULL DEFAULT 0, ultima_sync DATETIME DEFAULT NULL, esito VARCHAR(255) DEFAULT '', aggiunta_il DATETIME DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v23: corsi di studio dei dipartimenti scelti, per il campo "Corso di studio" dei moduli
        'corsi_studio' => "CREATE TABLE IF NOT EXISTS corsi_studio (
            codice VARCHAR(20) NOT NULL PRIMARY KEY, nome VARCHAR(255) NOT NULL DEFAULT '', tipo VARCHAR(10) DEFAULT '', tipo_descrizione VARCHAR(100) DEFAULT '',
            classe VARCHAR(255) DEFAULT '', anno INT DEFAULT NULL, lingua VARCHAR(100) DEFAULT '', durata INT DEFAULT NULL,
            dipartimento_cod VARCHAR(20) DEFAULT '', visibile TINYINT(1) NOT NULL DEFAULT 1, presente TINYINT(1) NOT NULL DEFAULT 1, aggiornato_il DATETIME DEFAULT NULL,
            INDEX idx_dip (dipartimento_cod)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v98: disponibilità dei docenti per tesi e tirocini (una riga per docente e per tipo): posti, corsi di laurea dall'anagrafe di Ateneo, temi, attività
        // e obiettivi formativi. Il semaforo della pagina pubblica si calcola da posti e aggiornamento (App\Disponibilita\Semaforo).
        'disponibilita_docenti' => "CREATE TABLE IF NOT EXISTS disponibilita_docenti (
            id INT AUTO_INCREMENT PRIMARY KEY, utente_id INT NOT NULL, tipo VARCHAR(10) NOT NULL DEFAULT 'tesi', accetta TINYINT(1) NOT NULL DEFAULT 1,
            posti INT NOT NULL DEFAULT 0, occupati INT NOT NULL DEFAULT 0, corsi VARCHAR(600) NOT NULL DEFAULT '', temi VARCHAR(300) NOT NULL DEFAULT '',
            attivita TEXT DEFAULT NULL, obiettivi TEXT DEFAULT NULL, sede VARCHAR(200) NOT NULL DEFAULT '', note VARCHAR(500) NOT NULL DEFAULT '',
            aggiornato_il DATETIME DEFAULT NULL, UNIQUE KEY uq_utente_tipo (utente_id, tipo), INDEX idx_tipo (tipo)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v100: pagine del sito di Ateneo e del Dipartimento (solo indirizzi unical.it) che Didacticus legge ogni settimana: il testo serve da fonte al modello linguistico
        'didacticus_pagine' => "CREATE TABLE IF NOT EXISTS didacticus_pagine (
            id INT AUTO_INCREMENT PRIMARY KEY, url VARCHAR(300) NOT NULL, titolo VARCHAR(200) NOT NULL DEFAULT '', testo MEDIUMTEXT DEFAULT NULL,
            attiva TINYINT(1) NOT NULL DEFAULT 1, esito VARCHAR(200) NOT NULL DEFAULT '', aggiornata_il DATETIME DEFAULT NULL, creata_il DATETIME DEFAULT NULL,
            UNIQUE KEY uq_url (url)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v101: vettori di significato delle voci di Didacticus (embedding), uno per voce, con l'impronta del testo da cui sono stati calcolati
        'didacticus_vettori' => "CREATE TABLE IF NOT EXISTS didacticus_vettori (
            voce_id INT NOT NULL PRIMARY KEY, impronta CHAR(32) NOT NULL, vettore MEDIUMTEXT NOT NULL, aggiornato_il DATETIME DEFAULT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v102: lettura automatica di unical.it e dei suoi sottodomini (crawler notturno di Didacticus): le pagine scoperte, i loro brani con indice di ricerca e le impostazioni
        'didacticus_sito' => "CREATE TABLE IF NOT EXISTS didacticus_sito (
            id INT AUTO_INCREMENT PRIMARY KEY, url VARCHAR(300) NOT NULL, titolo VARCHAR(200) NOT NULL DEFAULT '', profondita TINYINT NOT NULL DEFAULT 0,
            stato VARCHAR(10) NOT NULL DEFAULT 'coda', esito VARCHAR(200) NOT NULL DEFAULT '', impronta CHAR(32) DEFAULT NULL,
            scoperta_il DATETIME DEFAULT NULL, aggiornata_il DATETIME DEFAULT NULL,
            UNIQUE KEY uq_url (url), INDEX idx_stato (stato, profondita, id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'didacticus_sito_brani' => "CREATE TABLE IF NOT EXISTS didacticus_sito_brani (
            id INT AUTO_INCREMENT PRIMARY KEY, pagina_id INT NOT NULL, testo TEXT NOT NULL, INDEX idx_pagina (pagina_id), FULLTEXT KEY ft_testo (testo)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'didacticus_sito_impostazioni' => "CREATE TABLE IF NOT EXISTS didacticus_sito_impostazioni (
            id TINYINT NOT NULL PRIMARY KEY, attivo TINYINT(1) NOT NULL DEFAULT 0, partenza TEXT DEFAULT NULL, escludi TEXT DEFAULT NULL,
            max_pagine INT NOT NULL DEFAULT 5000, profondita TINYINT NOT NULL DEFAULT 4, minuti TINYINT NOT NULL DEFAULT 20,
            ultima_passata DATETIME DEFAULT NULL, ultimo_esito VARCHAR(250) NOT NULL DEFAULT ''
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v23: abilitazioni date a chi non ha ancora fatto il primo accesso: si attivano al login con quell'email
        'abilitazioni_attesa' => "CREATE TABLE IF NOT EXISTS abilitazioni_attesa (
            id INT AUTO_INCREMENT PRIMARY KEY, email VARCHAR(150) NOT NULL, persona_id VARCHAR(80) DEFAULT NULL, nominativo VARCHAR(200) DEFAULT '',
            pagina_id INT NOT NULL, permessi VARCHAR(255) NOT NULL DEFAULT '', eventi_ids VARCHAR(500) DEFAULT '', creata_da INT DEFAULT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP, INDEX idx_email (email), INDEX idx_pagina (pagina_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v9: scheda dei progetti (un record per evento con tipo = 'progetto'); tutti i campi facoltativi
        'progetti_dettagli' => "CREATE TABLE IF NOT EXISTS progetti_dettagli (
            evento_id INT NOT NULL PRIMARY KEY, struttura VARCHAR(255) DEFAULT '', data_inizio DATE DEFAULT NULL, data_fine DATE DEFAULT NULL,
            periodo_note VARCHAR(255) DEFAULT '', destinatari VARCHAR(255) DEFAULT '', modalita VARCHAR(100) DEFAULT '',
            ore_totali INT DEFAULT NULL, incontri_previsti INT DEFAULT NULL, min_studenti INT DEFAULT NULL, max_studenti INT DEFAULT NULL,
            referenti_json TEXT DEFAULT NULL, info_extra_json TEXT DEFAULT NULL, moduli_json TEXT DEFAULT NULL,
            obiettivi TEXT DEFAULT NULL, conoscenze TEXT DEFAULT NULL, competenze TEXT DEFAULT NULL,
            per_scuole TINYINT(1) NOT NULL DEFAULT 1, attestati TINYINT(1) NOT NULL DEFAULT 0, updated_at DATETIME DEFAULT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v11: elenco degli studenti di un'iscrizione (progetti per le scuole) con il codice di verifica dell'attestato
        // v26: registro delle convenzioni scuola-Dipartimento (Anagrafe scuole)
        // v28: scheda di valutazione della struttura ospitante compilata dal docente a fine attività FSL
        // v29: abilitazioni per perimetro (oltre a quelle su tutta l'area o su singole attività, salvate nelle aree/attività):
        // tipo 'progetti' / 'eventi' = tutte le attività di quel tipo dell'area (pagina_id), anche future;
        // 'fsl' = pannello e attività di Formazione Scuola Lavoro di tutte le aree; 'fsl_convenzioni' / 'fsl_scuole' = solo quella parte (pagina_id 0)
        // v34: modulo Didattica – modulistica (documenti da scaricare e moduli online) e pratiche degli studenti
        'didattica_moduli' => "CREATE TABLE IF NOT EXISTS didattica_moduli (
            id INT AUTO_INCREMENT PRIMARY KEY, titolo VARCHAR(200) NOT NULL DEFAULT '', descrizione TEXT DEFAULT NULL, categoria VARCHAR(100) NOT NULL DEFAULT '',
            tipo VARCHAR(10) NOT NULL DEFAULT 'documento', file_path VARCHAR(255) DEFAULT NULL, link VARCHAR(500) DEFAULT NULL, campi_json TEXT DEFAULT NULL,
            destinatari VARCHAR(20) NOT NULL DEFAULT 'tutti', email_ufficio VARCHAR(500) DEFAULT '', attivo TINYINT(1) NOT NULL DEFAULT 1, ordine INT NOT NULL DEFAULT 0,
            creato_il DATETIME DEFAULT CURRENT_TIMESTAMP, aggiornato_il DATETIME DEFAULT NULL, INDEX idx_cat (categoria, ordine)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'pratiche' => "CREATE TABLE IF NOT EXISTS pratiche (
            id INT AUTO_INCREMENT PRIMARY KEY, modulo_id INT NOT NULL, utente_id INT DEFAULT NULL, codice VARCHAR(20) NOT NULL,
            nome VARCHAR(100) DEFAULT '', cognome VARCHAR(100) DEFAULT '', email VARCHAR(255) DEFAULT '', matricola VARCHAR(50) DEFAULT '',
            risposte_json MEDIUMTEXT DEFAULT NULL, stato VARCHAR(20) NOT NULL DEFAULT 'inviata', creata_il DATETIME DEFAULT CURRENT_TIMESTAMP, aggiornata_il DATETIME DEFAULT NULL,
            UNIQUE KEY uq_codice (codice), INDEX idx_utente (utente_id), INDEX idx_stato (stato), INDEX idx_modulo (modulo_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'pratiche_eventi' => "CREATE TABLE IF NOT EXISTS pratiche_eventi (
            id INT AUTO_INCREMENT PRIMARY KEY, pratica_id INT NOT NULL, tipo VARCHAR(10) NOT NULL DEFAULT 'messaggio', autore VARCHAR(10) NOT NULL DEFAULT 'studente',
            utente_id INT DEFAULT NULL, stato VARCHAR(20) DEFAULT NULL, testo TEXT DEFAULT NULL, allegato VARCHAR(255) DEFAULT NULL, nome_allegato VARCHAR(255) DEFAULT NULL,
            creato_il DATETIME DEFAULT CURRENT_TIMESTAMP, INDEX idx_pratica (pratica_id, creato_il)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v35: Ufficio didattico (operatori scelti dall'anagrafe di Ateneo, con i loro compiti) e sedute del Consiglio
        // di corso di studio a cui si portano le pratiche (per il verbale in Word)
        'ufficio_didattica' => "CREATE TABLE IF NOT EXISTS ufficio_didattica (
            id INT AUTO_INCREMENT PRIMARY KEY, persona_id VARCHAR(80) DEFAULT NULL, email VARCHAR(150) NOT NULL DEFAULT '', nominativo VARCHAR(200) NOT NULL DEFAULT '',
            ruolo VARCHAR(100) DEFAULT '', compiti VARCHAR(100) NOT NULL DEFAULT '', creato_il DATETIME DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uq_email (email)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'didattica_sedute' => "CREATE TABLE IF NOT EXISTS didattica_sedute (
            id INT AUTO_INCREMENT PRIMARY KEY, organo VARCHAR(500) NOT NULL DEFAULT '', anno_accademico VARCHAR(20) DEFAULT '', data DATE DEFAULT NULL,
            ora_inizio VARCHAR(5) DEFAULT '', ora_fine VARCHAR(5) DEFAULT '', luogo VARCHAR(255) DEFAULT '', odg TEXT DEFAULT NULL, presenze TEXT DEFAULT NULL,
            segretario VARCHAR(200) DEFAULT '', coordinatore VARCHAR(200) DEFAULT '', creata_il DATETIME DEFAULT CURRENT_TIMESTAMP, INDEX idx_data (data)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v36: convenzioni FSL compilate online dalla scuola (moduli guidati di Convenzione e Allegato A, documenti Word
        // generati dai modelli del Dipartimento; poi firma digitale e invio via PEC)
        'convenzioni_compilate' => "CREATE TABLE IF NOT EXISTS convenzioni_compilate (
            id INT AUTO_INCREMENT PRIMARY KEY, token VARCHAR(40) NOT NULL, scuola_codice VARCHAR(10) DEFAULT NULL, prenotazione_id INT DEFAULT NULL,
            email VARCHAR(255) DEFAULT '', dati_json MEDIUMTEXT DEFAULT NULL, logo VARCHAR(255) DEFAULT NULL,
            creata_il DATETIME DEFAULT CURRENT_TIMESTAMP, aggiornata_il DATETIME DEFAULT NULL, scaricata_il DATETIME DEFAULT NULL,
            UNIQUE KEY uq_token (token), INDEX idx_scuola (scuola_codice)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v73: convenzioni per la tesi con enti e aziende esterne. L'azienda compila dal link personale (token), scarica la convenzione, la firma in PAdES e la ricarica;
        // l'ufficio protocolla in entrata, il Direttore firma (token_direttore), l'ufficio protocolla in uscita e la convenzione va in archivio e nell'elenco pubblico.
        // modifiche_json: articoli che l'azienda vuole cambiare {numero: {testo, stato (proposta|accettata|rifiutata), risposta}}; concordate si applicano al Word e al PDF.
        // v117: bozza dei moduli lunghi delle convenzioni (salvata ogni 30 secondi mentre si compila; si cancella quando i dati vengono salvati davvero)
        'bozze_moduli' => "CREATE TABLE IF NOT EXISTS bozze_moduli (
            chiave VARCHAR(80) NOT NULL PRIMARY KEY, dati MEDIUMTEXT DEFAULT NULL, aggiornata_il DATETIME DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'convenzioni_tesi' => "CREATE TABLE IF NOT EXISTS convenzioni_tesi (
            id INT AUTO_INCREMENT PRIMARY KEY, token VARCHAR(40) NOT NULL, token_direttore VARCHAR(40) DEFAULT NULL, stato VARCHAR(20) NOT NULL DEFAULT 'invitata',
            origine VARCHAR(10) NOT NULL DEFAULT 'invito', azienda VARCHAR(200) NOT NULL DEFAULT '', email VARCHAR(255) NOT NULL DEFAULT '', dati_json MEDIUMTEXT DEFAULT NULL,
            modifiche_json MEDIUMTEXT DEFAULT NULL, nota_azienda VARCHAR(1000) NOT NULL DEFAULT '', consenso_elenco TINYINT(1) NOT NULL DEFAULT 0,
            file_firmato VARCHAR(255) DEFAULT NULL, firmatario VARCHAR(255) NOT NULL DEFAULT '', firmata_il DATETIME DEFAULT NULL,
            protocollo_ingresso VARCHAR(80) NOT NULL DEFAULT '', protocollo_ingresso_data DATE DEFAULT NULL, in_carico_il DATETIME DEFAULT NULL, in_carico_da VARCHAR(255) NOT NULL DEFAULT '',
            nota_ufficio VARCHAR(500) NOT NULL DEFAULT '', da_firmare_il DATETIME DEFAULT NULL, file_definitivo VARCHAR(255) DEFAULT NULL,
            firmata_direttore_il DATETIME DEFAULT NULL, firmatario_direttore VARCHAR(255) NOT NULL DEFAULT '',
            protocollo VARCHAR(100) NOT NULL DEFAULT '', protocollo_data DATE DEFAULT NULL, file_protocollato VARCHAR(255) DEFAULT NULL,
            valida_dal DATE DEFAULT NULL, valida_al DATE DEFAULT NULL, protocollata_il DATETIME DEFAULT NULL, invitata_da VARCHAR(150) NOT NULL DEFAULT '',
            avviso_scadenza TINYINT(1) NOT NULL DEFAULT 0, promemoria_il DATETIME DEFAULT NULL,
            avviso_firma_ingresso VARCHAR(500) NOT NULL DEFAULT '', avviso_firma VARCHAR(500) NOT NULL DEFAULT '',
            creata_il DATETIME DEFAULT CURRENT_TIMESTAMP, aggiornata_il DATETIME DEFAULT NULL,
            UNIQUE KEY uq_token (token), INDEX idx_stato (stato), INDEX idx_validita (valida_al)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v71: uffici responsabili di una risorsa (tutte le persone dell'ufficio ricevono le richieste e, se abilitato, le approvano)
        'risorse_uffici' => "CREATE TABLE IF NOT EXISTS risorse_uffici (
            id INT AUTO_INCREMENT PRIMARY KEY, risorsa_id INT NOT NULL, ufficio_id INT NOT NULL, riceve_notifiche TINYINT(1) NOT NULL DEFAULT 1, puo_approvare TINYINT(1) NOT NULL DEFAULT 1,
            creato_il DATETIME DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uq_risorsa_ufficio (risorsa_id, ufficio_id), INDEX idx_ufficio (ufficio_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v71: uffici del Dipartimento e di Ateneo in un solo posto (organigramma): le persone si scelgono dall'anagrafe di Ateneo e un ufficio
        // si richiama da pratiche, tutorato, prenotazioni, convenzioni. Sostituisce didattica_uffici + ufficio_didattica + uffici_ateneo +
        // uffici_ateneo_persone (che restano com'erano, senza più essere usate: i dati sono copiati dalla migrazione, con gli stessi id per il Dipartimento).
        // op_id = numero stabile della persona come operatore della Didattica (è quello di pratiche.assegnata_a: uguale per tutte le sue appartenenze, mai cambiato).
        // chiave = nome stabile usato dai moduli pronti («direzione», «protocollo», «referente_cdl»…); tipo/consiglio_id/smista/segue_corsi = ruolo nel flusso delle pratiche
        'uffici' => "CREATE TABLE IF NOT EXISTS uffici (
            id INT AUTO_INCREMENT PRIMARY KEY, nome VARCHAR(150) NOT NULL DEFAULT '', descrizione VARCHAR(500) DEFAULT '', chiave VARCHAR(30) DEFAULT NULL,
            ambito VARCHAR(12) NOT NULL DEFAULT 'dipartimento', smista TINYINT(1) NOT NULL DEFAULT 0, segue_corsi TINYINT(1) NOT NULL DEFAULT 0, ordine INT NOT NULL DEFAULT 0,
            tipo VARCHAR(20) NOT NULL DEFAULT '', consiglio_id INT DEFAULT NULL, attivo TINYINT(1) NOT NULL DEFAULT 1, creato_il DATETIME DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_ambito (ambito, ordine), INDEX idx_chiave (chiave)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'uffici_persone' => "CREATE TABLE IF NOT EXISTS uffici_persone (
            id INT AUTO_INCREMENT PRIMARY KEY, ufficio_id INT NOT NULL, persona_id VARCHAR(80) DEFAULT NULL, email VARCHAR(150) NOT NULL DEFAULT '', nominativo VARCHAR(200) NOT NULL DEFAULT '',
            struttura VARCHAR(255) DEFAULT '', ruolo VARCHAR(100) DEFAULT '', compiti VARCHAR(100) NOT NULL DEFAULT '', corsi TEXT DEFAULT NULL,
            op_id INT DEFAULT NULL, creato_il DATETIME DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_ufficio_email (ufficio_id, email), INDEX idx_email (email), INDEX idx_op (op_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v76: sostituzioni degli operatori: chi sostituisce un operatore assente (dal... al...), così le pratiche non restano ferme: email e «da fare» vanno anche al sostituto
        'operatori_sostituzioni' => "CREATE TABLE IF NOT EXISTS operatori_sostituzioni (
            id INT AUTO_INCREMENT PRIMARY KEY, op_id INT NOT NULL, sostituto_op_id INT NOT NULL, dal DATE NOT NULL, al DATE NOT NULL, motivo VARCHAR(200) NOT NULL DEFAULT '',
            creata_da INT DEFAULT NULL, creata_il DATETIME DEFAULT CURRENT_TIMESTAMP, INDEX idx_op (op_id, dal, al), INDEX idx_sostituto (sostituto_op_id, dal, al)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v76: sondaggio facoltativo allo studente a pratica conclusa (due voti da 1 a 5 e un commento): il link personale (token) è nell'email di conclusione e nella pratica
        'pratiche_sondaggi' => "CREATE TABLE IF NOT EXISTS pratiche_sondaggi (
            id INT AUTO_INCREMENT PRIMARY KEY, pratica_id INT NOT NULL, token VARCHAR(40) NOT NULL, voto_servizio TINYINT DEFAULT NULL, voto_tempi TINYINT DEFAULT NULL,
            commento VARCHAR(1000) NOT NULL DEFAULT '', creato_il DATETIME DEFAULT CURRENT_TIMESTAMP, compilato_il DATETIME DEFAULT NULL,
            UNIQUE KEY uq_pratica (pratica_id), UNIQUE KEY uq_token (token), INDEX idx_compilato (compilato_il)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v77: organi di un corso di studi oltre al consiglio (commissione didattica, gruppo di riesame, riunioni con gli studenti…): hanno solo l'archivio dei verbali,
        // cartella = percorso dentro uploads/verbali/archivio/ (sul NAS) da cui il portale legge i PDF in automatico
        'archivio_organi' => "CREATE TABLE IF NOT EXISTS archivio_organi (
            id INT AUTO_INCREMENT PRIMARY KEY, nome VARCHAR(300) NOT NULL DEFAULT '', tipo VARCHAR(20) NOT NULL DEFAULT 'altro', tipo_nome VARCHAR(100) NOT NULL DEFAULT '', corso VARCHAR(300) NOT NULL DEFAULT '',
            cartella VARCHAR(300) NOT NULL DEFAULT '', attivo TINYINT(1) NOT NULL DEFAULT 1, creato_il DATETIME DEFAULT CURRENT_TIMESTAMP, INDEX idx_cartella (cartella)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v70: messaggi tra l'ufficio e la scuola sulla convenzione online (promemoria «carica il PDF», avvisi liberi, risposte della scuola)
        'convenzioni_messaggi' => "CREATE TABLE IF NOT EXISTS convenzioni_messaggi (
            id INT AUTO_INCREMENT PRIMARY KEY, compilazione_id INT NOT NULL, da VARCHAR(10) NOT NULL DEFAULT 'ufficio', tipo VARCHAR(20) NOT NULL DEFAULT 'messaggio',
            testo TEXT DEFAULT NULL, autore VARCHAR(150) DEFAULT '', creato_il DATETIME DEFAULT CURRENT_TIMESTAMP, letto_il DATETIME DEFAULT NULL,
            INDEX idx_compilazione (compilazione_id, creato_il)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v86: assistenza a studenti e utenti esterni. Una conversazione per richiesta (collegata all'utente col login oppure, per gli esterni, al link personale
        // con token); stato bot / nuova / assegnata / chiusa; i tempi servono a non mandare troppe email (utente_visto_il e operatore_visto_il = ultima volta
        // che la chat era aperta) e alle statistiche (prima_risposta_il)
        'assistenza_conversazioni' => "CREATE TABLE IF NOT EXISTS assistenza_conversazioni (
            id INT AUTO_INCREMENT PRIMARY KEY, token CHAR(32) NOT NULL, canale VARCHAR(10) NOT NULL DEFAULT 'utente', utente_id INT DEFAULT NULL,
            nome VARCHAR(150) NOT NULL DEFAULT '', email VARCHAR(190) NOT NULL DEFAULT '', argomento VARCHAR(30) NOT NULL DEFAULT 'altro',
            contesto_tipo VARCHAR(20) NOT NULL DEFAULT '', contesto_id INT DEFAULT NULL, contesto_testo VARCHAR(200) NOT NULL DEFAULT '',
            stato VARCHAR(10) NOT NULL DEFAULT 'nuova', operatore_id INT DEFAULT NULL, operatore_nome VARCHAR(150) NOT NULL DEFAULT '', ip VARCHAR(45) NOT NULL DEFAULT '',
            creato_il DATETIME NOT NULL, ultimo_il DATETIME NOT NULL, ultimo_da VARCHAR(10) NOT NULL DEFAULT 'utente', prima_risposta_il DATETIME DEFAULT NULL,
            chiusa_il DATETIME DEFAULT NULL, chiusa_da VARCHAR(10) NOT NULL DEFAULT '', valutazione TINYINT DEFAULT NULL,
            utente_visto_il DATETIME DEFAULT NULL, operatore_visto_il DATETIME DEFAULT NULL, avviso_utente_il DATETIME DEFAULT NULL, avviso_operatore_il DATETIME DEFAULT NULL,
            UNIQUE KEY uq_token (token), INDEX idx_stato (stato, ultimo_il), INDEX idx_utente (utente_id), INDEX idx_email (email), INDEX idx_operatore (operatore_id, stato)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'assistenza_messaggi' => "CREATE TABLE IF NOT EXISTS assistenza_messaggi (
            id INT AUTO_INCREMENT PRIMARY KEY, conversazione_id INT NOT NULL, da VARCHAR(10) NOT NULL DEFAULT 'utente', tipo VARCHAR(10) NOT NULL DEFAULT 'messaggio',
            testo TEXT DEFAULT NULL, autore VARCHAR(150) NOT NULL DEFAULT '', creato_il DATETIME NOT NULL, letto_il DATETIME DEFAULT NULL,
            INDEX idx_conversazione (conversazione_id, id), INDEX idx_letti (conversazione_id, da, letto_il)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v88: notifiche push (Web Push): i «recapiti» dei browser di chi ha accettato di ricevere gli avvisi. Gli operatori sono legati all'utente (e hanno
        // le preferenze: silenzia fino a, solo le mie chat); chi chiede aiuto è legato alla sua conversazione. L'indirizzo (endpoint) lo si riconosce dall'impronta.
        // v172: lo stesso dispositivo può avere più ruoli (operatore, utente, persona), una riga per ruolo: l'unica chiave è impronta + ruolo (Definizioni::indici())
        'push_sottoscrizioni' => "CREATE TABLE IF NOT EXISTS push_sottoscrizioni (
            id INT AUTO_INCREMENT PRIMARY KEY, endpoint_hash CHAR(64) NOT NULL, endpoint TEXT NOT NULL, p256dh VARCHAR(130) NOT NULL DEFAULT '', auth VARCHAR(40) NOT NULL DEFAULT '',
            ruolo VARCHAR(10) NOT NULL DEFAULT 'operatore', utente_id INT DEFAULT NULL, conversazione_id INT DEFAULT NULL, silenzia_fino DATETIME DEFAULT NULL,
            solo_mie TINYINT(1) NOT NULL DEFAULT 0, agente VARCHAR(200) NOT NULL DEFAULT '', creato_il DATETIME NOT NULL, ultimo_invio_il DATETIME DEFAULT NULL, errori SMALLINT NOT NULL DEFAULT 0,
            da_fare_il DATE DEFAULT NULL,
            UNIQUE KEY uq_endpoint_ruolo (endpoint_hash, ruolo), INDEX idx_utente (ruolo, utente_id), INDEX idx_conversazione (conversazione_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v173: le categorie di notifica che la persona ha spento (App\Portale\CategorieAvvisi). Nessuna riga = categoria accesa
        'push_preferenze' => "CREATE TABLE IF NOT EXISTS push_preferenze (
            utente_id INT NOT NULL, categoria VARCHAR(30) NOT NULL, attiva TINYINT(1) NOT NULL DEFAULT 1, PRIMARY KEY (utente_id, categoria)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v176: gli avvisi mandati a una persona (App\Portale\AvvisiRicevuti): l'elenco «Notifiche» dell'app. Si tengono 90 giorni
        'avvisi_ricevuti' => "CREATE TABLE IF NOT EXISTS avvisi_ricevuti (
            id INT AUTO_INCREMENT PRIMARY KEY, utente_id INT NOT NULL, categoria VARCHAR(30) NOT NULL DEFAULT '', titolo VARCHAR(255) NOT NULL, testo VARCHAR(500) NOT NULL DEFAULT '',
            link VARCHAR(1000) NOT NULL DEFAULT '', tag VARCHAR(150) NOT NULL DEFAULT '', creato_il DATETIME NOT NULL, letto_il DATETIME DEFAULT NULL,
            INDEX idx_utente (utente_id, creato_il), INDEX idx_tag (utente_id, tag), INDEX idx_creato (creato_il)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v180: statistiche d'uso (App\Sistema\ContaUso). Solo conteggi per giorno, mai una riga per visita e nessun dato di chi visita. Si tengono 24 mesi
        'uso_giornaliero' => "CREATE TABLE IF NOT EXISTS uso_giornaliero (
            giorno DATE NOT NULL, tipo VARCHAR(10) NOT NULL, chiave VARCHAR(80) NOT NULL, dispositivo VARCHAR(10) NOT NULL, profilo VARCHAR(10) NOT NULL,
            n INT UNSIGNED NOT NULL DEFAULT 0, UNIQUE KEY uq_uso (giorno, tipo, chiave, dispositivo, profilo)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v174: «Resta collegato su questo telefono» (App\Auth\Passkey). La passkey che il telefono ha creato: qui resta solo la chiave PUBBLICA (punto P-256
        // di 65 byte, in base64url); credential_id (base64url) distingue maiuscole e minuscole. contatore = quello dell'autenticatore, non deve scendere
        'passkey' => "CREATE TABLE IF NOT EXISTS passkey (
            id INT AUTO_INCREMENT PRIMARY KEY, utente_id INT NOT NULL, credential_id VARCHAR(700) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            chiave_pubblica VARCHAR(100) CHARACTER SET ascii NOT NULL, contatore INT UNSIGNED NOT NULL DEFAULT 0, creata_il DATETIME NOT NULL, ultimo_uso_il DATETIME DEFAULT NULL,
            agente VARCHAR(200) NOT NULL DEFAULT '', UNIQUE KEY uq_credential (credential_id), INDEX idx_utente (utente_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v174: il gettone del telefono. Solo l'impronta SHA-256: il gettone vero sta unicamente nel cookie di quel telefono; a ogni rientro l'impronta cambia,
        // scade_il resta quella dell'attivazione (12 mesi)
        'sessioni_ricordate' => "CREATE TABLE IF NOT EXISTS sessioni_ricordate (
            id INT AUTO_INCREMENT PRIMARY KEY, utente_id INT NOT NULL, impronta CHAR(64) CHARACTER SET ascii NOT NULL, passkey_id INT NOT NULL,
            creata_il DATETIME NOT NULL, scade_il DATETIME NOT NULL, ultimo_uso_il DATETIME DEFAULT NULL, agente VARCHAR(200) NOT NULL DEFAULT '',
            UNIQUE KEY uq_impronta (impronta), INDEX idx_utente (utente_id), INDEX idx_passkey (passkey_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v89: Didacticus, il bot dell'assistenza a regole: la base di conoscenza (voci con domande, parole chiave, risposta, link e allegati, scritte dal pannello)
        // e le domande a cui non ha saputo rispondere (o la cui risposta non è servita), da trasformare in voci con un clic
        'didacticus_voci' => "CREATE TABLE IF NOT EXISTS didacticus_voci (
            id INT AUTO_INCREMENT PRIMARY KEY, argomento VARCHAR(30) NOT NULL DEFAULT 'altro', titolo VARCHAR(200) NOT NULL DEFAULT '', domande TEXT DEFAULT NULL,
            parole_chiave TEXT DEFAULT NULL, risposta TEXT DEFAULT NULL, link_json TEXT DEFAULT NULL, allegati_json TEXT DEFAULT NULL, solo_login TINYINT(1) NOT NULL DEFAULT 0,
            proponi_operatore TINYINT(1) NOT NULL DEFAULT 0, attiva TINYINT(1) NOT NULL DEFAULT 1, ordine INT NOT NULL DEFAULT 0, usi INT NOT NULL DEFAULT 0, utile INT NOT NULL DEFAULT 0,
            non_utile INT NOT NULL DEFAULT 0, creato_il DATETIME DEFAULT CURRENT_TIMESTAMP, aggiornato_il DATETIME DEFAULT NULL, INDEX idx_attiva (attiva, argomento)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v93: riquadri dell'area personale per profilo. chiave = riquadro di sistema (catalogo in App\Portale\Area\CatalogoRiquadri), NULL = scritto dall'amministratore;
        // profili = elenco «studente,docente…»; ordine e interruttore li cambia il pannello (Sito pubblico → Area personale (riquadri))
        'area_riquadri' => "CREATE TABLE IF NOT EXISTS area_riquadri (
            id INT AUTO_INCREMENT PRIMARY KEY, chiave VARCHAR(40) DEFAULT NULL, titolo VARCHAR(120) NOT NULL DEFAULT '', testo TEXT DEFAULT NULL,
            icona VARCHAR(40) NOT NULL DEFAULT 'fa-circle-info', colore VARCHAR(7) NOT NULL DEFAULT '#0056B3',
            link VARCHAR(500) NOT NULL DEFAULT '', etichetta_link VARCHAR(80) NOT NULL DEFAULT '', link2 VARCHAR(500) NOT NULL DEFAULT '', etichetta_link2 VARCHAR(80) NOT NULL DEFAULT '',
            profili VARCHAR(150) NOT NULL DEFAULT '', ordine INT NOT NULL DEFAULT 0, attivo TINYINT(1) NOT NULL DEFAULT 1, creato_il DATETIME DEFAULT NULL, aggiornato_il DATETIME DEFAULT NULL,
            UNIQUE KEY uq_chiave (chiave), INDEX idx_attivo (attivo, ordine)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v92: comunicazioni del Dipartimento: notizie (con data) e pagine informative (senza), con pubblico, scadenza, allegati e link
        'comunicazioni' => "CREATE TABLE IF NOT EXISTS comunicazioni (
            id INT AUTO_INCREMENT PRIMARY KEY, tipo VARCHAR(10) NOT NULL DEFAULT 'notizia', titolo VARCHAR(200) NOT NULL DEFAULT '', sommario VARCHAR(400) NOT NULL DEFAULT '',
            testo MEDIUMTEXT DEFAULT NULL, pubblico VARCHAR(100) NOT NULL DEFAULT '', data_pubblicazione DATE DEFAULT NULL, data_utile DATE DEFAULT NULL, valida_fino DATE DEFAULT NULL,
            in_evidenza TINYINT(1) NOT NULL DEFAULT 0, pubblicata TINYINT(1) NOT NULL DEFAULT 0, link_json TEXT DEFAULT NULL, allegati_json TEXT DEFAULT NULL,
            creato_il DATETIME DEFAULT CURRENT_TIMESTAMP, aggiornato_il DATETIME DEFAULT NULL, INDEX idx_pub (pubblicata, tipo, data_pubblicazione), INDEX idx_utile (data_utile)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v91: gli argomenti delle domande frequenti (e della chat) si scrivono dal pannello; al primo uso si riempiono con quelli di serie
        'didacticus_argomenti' => "CREATE TABLE IF NOT EXISTS didacticus_argomenti (
            chiave VARCHAR(30) NOT NULL PRIMARY KEY, nome VARCHAR(120) NOT NULL DEFAULT '', icona VARCHAR(40) NOT NULL DEFAULT 'fa-circle-question', aiuto VARCHAR(255) NOT NULL DEFAULT '',
            ordine INT NOT NULL DEFAULT 0
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'didacticus_mancate' => "CREATE TABLE IF NOT EXISTS didacticus_mancate (
            id INT AUTO_INCREMENT PRIMARY KEY, conversazione_id INT DEFAULT NULL, domanda TEXT DEFAULT NULL, argomento VARCHAR(30) NOT NULL DEFAULT 'altro', tipo VARCHAR(12) NOT NULL DEFAULT 'nessuna',
            voce_id INT DEFAULT NULL, stato VARCHAR(12) NOT NULL DEFAULT 'da_vedere', creato_il DATETIME NOT NULL, INDEX idx_stato (stato, creato_il), INDEX idx_conv (conversazione_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v37: uffici dell'Ufficio didattico, definiti dal pannello (manager che smista, referenti dei corsi, carriere…):
        // il personale si assegna a un ufficio e l'iter dei moduli elenca gli uffici che ricevono la pratica
        'didattica_uffici' => "CREATE TABLE IF NOT EXISTS didattica_uffici (
            id INT AUTO_INCREMENT PRIMARY KEY, nome VARCHAR(150) NOT NULL DEFAULT '', descrizione VARCHAR(500) DEFAULT '', chiave VARCHAR(30) DEFAULT NULL,
            smista TINYINT(1) NOT NULL DEFAULT 0, segue_corsi TINYINT(1) NOT NULL DEFAULT 0, ordine INT NOT NULL DEFAULT 0, creato_il DATETIME DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v38: consigli dei corsi di studio (organi delle sedute) con i referenti scelti dall'Ufficio didattico e i componenti
        // (docenti dall'anagrafe, inseriti una volta sola); presenze di ogni seduta (P = presente, AG / AI = assente giustificato / ingiustificato)
        'didattica_consigli' => "CREATE TABLE IF NOT EXISTS didattica_consigli (
            id INT AUTO_INCREMENT PRIMARY KEY, nome VARCHAR(500) NOT NULL DEFAULT '', corsi TEXT DEFAULT NULL, coordinatore VARCHAR(200) DEFAULT '',
            segretario VARCHAR(200) DEFAULT '', luogo VARCHAR(255) DEFAULT '', odg TEXT DEFAULT NULL, attivo TINYINT(1) NOT NULL DEFAULT 1, ordine INT NOT NULL DEFAULT 0,
            creato_il DATETIME DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'didattica_consigli_persone' => "CREATE TABLE IF NOT EXISTS didattica_consigli_persone (
            id INT AUTO_INCREMENT PRIMARY KEY, consiglio_id INT NOT NULL, ruolo VARCHAR(12) NOT NULL DEFAULT 'componente', persona_id VARCHAR(80) DEFAULT NULL,
            email VARCHAR(150) DEFAULT '', nominativo VARCHAR(200) NOT NULL DEFAULT '', qualifica VARCHAR(150) DEFAULT '', ordine INT NOT NULL DEFAULT 0,
            creato_il DATETIME DEFAULT CURRENT_TIMESTAMP, INDEX idx_consiglio (consiglio_id, ruolo), INDEX idx_email (email)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'didattica_sedute_presenze' => "CREATE TABLE IF NOT EXISTS didattica_sedute_presenze (
            seduta_id INT NOT NULL, componente_id INT NOT NULL, nominativo VARCHAR(200) NOT NULL DEFAULT '', qualifica VARCHAR(150) DEFAULT '',
            ordine INT NOT NULL DEFAULT 0, stato VARCHAR(2) NOT NULL DEFAULT 'P', PRIMARY KEY (seduta_id, componente_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v38: chi ha avuto in carico la pratica (anche dopo il passaggio all'ufficio successivo continua a vederla e a integrarla)
        // v62: scadenze delle risorse (bollo, assicurazione, tagliando, revisione di un'auto; taratura di uno strumento…): il responsabile riceve un avviso
        // prima della data e il giorno della scadenza se non è stata rinnovata
        'risorse_scadenze' => "CREATE TABLE IF NOT EXISTS risorse_scadenze (
            id INT AUTO_INCREMENT PRIMARY KEY, risorsa_id INT NOT NULL, nome VARCHAR(100) NOT NULL DEFAULT '', scade_il DATE NOT NULL, preavviso_giorni SMALLINT NOT NULL DEFAULT 30,
            note VARCHAR(255) DEFAULT '', avviso_il DATETIME DEFAULT NULL, avviso_scaduta_il DATETIME DEFAULT NULL, INDEX idx_risorsa (risorsa_id), INDEX idx_data (scade_il)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v68: lista d'attesa delle risorse: chi trova lo slot occupato si mette in coda; se la prenotazione viene annullata o rifiutata il primo in coda riceve l'avviso
        // (stato: attesa | avvisata | soddisfatta | scaduta | annullata)
        'prenotazioni_risorse_attesa' => "CREATE TABLE IF NOT EXISTS prenotazioni_risorse_attesa (
            id INT AUTO_INCREMENT PRIMARY KEY, risorsa_id INT NOT NULL, utente_id INT NOT NULL, nome VARCHAR(100) DEFAULT '', cognome VARCHAR(100) DEFAULT '', email VARCHAR(255) DEFAULT '',
            inizio DATETIME NOT NULL, fine DATETIME NOT NULL, n_slot TINYINT NOT NULL DEFAULT 1, motivo VARCHAR(500) DEFAULT '', stato VARCHAR(12) NOT NULL DEFAULT 'attesa',
            creata_il DATETIME DEFAULT CURRENT_TIMESTAMP, avvisata_il DATETIME DEFAULT NULL, INDEX idx_risorsa (risorsa_id, inizio, stato), INDEX idx_utente (utente_id, stato)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v163: laboratori a campioni. Le richieste di lavorazione (una risorsa con modalita = 'richiesta' non si prenota a slot: chi ne ha bisogno invia una richiesta e il
        // referente la prende in carico con una data di consegna stimata). Stati: inviata | presa_in_carico | in_lavorazione | pronta | chiusa | respinta | annullata.
        // Gli stati delle prenotazioni a slot (prenotazioni_risorse) non si toccano: questa è una tabella a parte.
        'richieste_risorse' => "CREATE TABLE IF NOT EXISTS richieste_risorse (
            id INT AUTO_INCREMENT PRIMARY KEY, risorsa_id INT NOT NULL, utente_id INT DEFAULT NULL, nome VARCHAR(100) NOT NULL DEFAULT '', cognome VARCHAR(100) NOT NULL DEFAULT '',
            email VARCHAR(255) NOT NULL DEFAULT '', codice VARCHAR(20) NOT NULL, titolo VARCHAR(200) NOT NULL DEFAULT '', numero_campioni INT NOT NULL DEFAULT 1,
            descrizione TEXT DEFAULT NULL, valori_json MEDIUMTEXT DEFAULT NULL, stato VARCHAR(20) NOT NULL DEFAULT 'inviata', consegna_stimata DATE DEFAULT NULL,
            preso_da VARCHAR(200) NOT NULL DEFAULT '', motivo_rifiuto VARCHAR(500) NOT NULL DEFAULT '', creata_il DATETIME DEFAULT CURRENT_TIMESTAMP,
            aggiornata_il DATETIME DEFAULT NULL, chiusa_il DATETIME DEFAULT NULL,
            UNIQUE KEY uq_codice (codice), INDEX idx_risorsa_stato (risorsa_id, stato), INDEX idx_utente (utente_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v163: la cronologia di una richiesta: messaggi di chi ha chiesto e del referente (ruolo richiedente | referente) e righe automatiche dei cambi di stato (ruolo sistema,
        // con stato_nuovo). Un messaggio può avere un file allegato (nome originale e nome sul disco, in una cartella chiusa al web).
        'richieste_risorse_messaggi' => "CREATE TABLE IF NOT EXISTS richieste_risorse_messaggi (
            id INT AUTO_INCREMENT PRIMARY KEY, richiesta_id INT NOT NULL, utente_id INT DEFAULT NULL, autore VARCHAR(200) NOT NULL DEFAULT '', ruolo VARCHAR(12) NOT NULL DEFAULT 'richiedente',
            testo TEXT DEFAULT NULL, stato_nuovo VARCHAR(20) DEFAULT NULL, allegato_nome VARCHAR(255) NOT NULL DEFAULT '', allegato_file VARCHAR(255) NOT NULL DEFAULT '',
            creato_il DATETIME DEFAULT CURRENT_TIMESTAMP, INDEX idx_richiesta (richiesta_id, id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v83: tirocini curriculari. Aziende con convenzione attiva (dal report dell'Albo aziende del TSP di Cineca, caricato dal pannello) con l'indirizzo
        // scritto a mano o trovato sul web («origine»; un indirizzo trovato sul web si pubblica solo dopo la conferma); laboratori interni dalle API di Ateneo.
        // Pubblica solo chi ha la convenzione, il comune e la spunta «pubblica» (le ditte individuali partono non pubbliche).
        'tirocini_aziende' => "CREATE TABLE IF NOT EXISTS tirocini_aziende (
            id INT AUTO_INCREMENT PRIMARY KEY, cod_tsp VARCHAR(20) NOT NULL, nome VARCHAR(255) NOT NULL DEFAULT '', codice_fiscale VARCHAR(20) DEFAULT '', partita_iva VARCHAR(20) DEFAULT '',
            settore VARCHAR(255) DEFAULT '', convenzione TINYINT(1) NOT NULL DEFAULT 1, indirizzo VARCHAR(255) DEFAULT '', cap VARCHAR(10) DEFAULT '', comune VARCHAR(100) DEFAULT '',
            provincia VARCHAR(2) DEFAULT '', regione VARCHAR(40) DEFAULT '', sito VARCHAR(255) DEFAULT '', pubblica TINYINT(1) NOT NULL DEFAULT 1,
            origine VARCHAR(10) NOT NULL DEFAULT '', verificato TINYINT(1) NOT NULL DEFAULT 0, note VARCHAR(500) DEFAULT '',
            importata_il DATETIME DEFAULT CURRENT_TIMESTAMP, modificata_il DATETIME DEFAULT NULL,
            UNIQUE KEY uq_cod (cod_tsp), INDEX idx_pubblica (convenzione, pubblica, regione, provincia)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'tirocini_laboratori' => "CREATE TABLE IF NOT EXISTS tirocini_laboratori (
            id INT NOT NULL PRIMARY KEY, nome VARCHAR(255) NOT NULL DEFAULT '', sigla VARCHAR(60) DEFAULT '', area VARCHAR(100) DEFAULT '', dip_cod VARCHAR(20) NOT NULL DEFAULT '',
            dipartimento VARCHAR(255) DEFAULT '', interdipartimentale TINYINT(1) NOT NULL DEFAULT 0, direttore VARCHAR(150) DEFAULT '', ambiti VARCHAR(150) DEFAULT '',
            descrizione TEXT DEFAULT NULL, infrastruttura VARCHAR(150) DEFAULT '', superficie VARCHAR(20) DEFAULT '', pubblica TINYINT(1) NOT NULL DEFAULT 1,
            aggiornato_il DATETIME DEFAULT CURRENT_TIMESTAMP, INDEX idx_dip (dip_cod, pubblica)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v105: tirocini di Scienze motorie. Per ogni azienda scelta tra le convenzionate il numero di posti contemporanei (di partenza 2) e i periodi
        // di tirocinio (nome e matricola restano solo nel pannello; la pagina per gli studenti mostra soltanto libera/satura e la data in cui si libera un posto).
        'tirocini_motorie_posti' => "CREATE TABLE IF NOT EXISTS tirocini_motorie_posti (
            azienda_id INT NOT NULL PRIMARY KEY, posti TINYINT NOT NULL DEFAULT 2, note VARCHAR(300) DEFAULT '', creato_il DATETIME DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'tirocini_motorie_periodi' => "CREATE TABLE IF NOT EXISTS tirocini_motorie_periodi (
            id INT AUTO_INCREMENT PRIMARY KEY, azienda_id INT NOT NULL, matricola VARCHAR(20) DEFAULT '', studente VARCHAR(150) DEFAULT '',
            inizio DATE NOT NULL, fine DATE NOT NULL, origine VARCHAR(10) NOT NULL DEFAULT 'manuale', annullato TINYINT(1) NOT NULL DEFAULT 0,
            creato_il DATETIME DEFAULT CURRENT_TIMESTAMP, INDEX idx_azienda (azienda_id, annullato, fine)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v61: diario di bordo (auto e mezzi): un diario per prenotazione, compilato da chi ha prenotato, dagli altri conducenti o dal responsabile
        'risorse_diario' => "CREATE TABLE IF NOT EXISTS risorse_diario (
            id INT AUTO_INCREMENT PRIMARY KEY, risorsa_id INT NOT NULL, prenotazione_id INT NOT NULL, data DATE DEFAULT NULL, conducente VARCHAR(200) DEFAULT '',
            km_iniziali INT DEFAULT NULL, km_finali INT DEFAULT NULL, km_percorsi INT DEFAULT NULL, litri DECIMAL(8,2) DEFAULT NULL, valori_json MEDIUMTEXT DEFAULT NULL,
            compilato_da VARCHAR(200) DEFAULT '', compilato_il DATETIME DEFAULT CURRENT_TIMESTAMP, modificato_il DATETIME DEFAULT NULL,
            verificato_da VARCHAR(200) DEFAULT '', verificato_il DATETIME DEFAULT NULL,
            UNIQUE KEY uq_prenotazione (prenotazione_id), INDEX idx_risorsa (risorsa_id, data)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v165: diario di bordo a tratte. risorse_diario resta la TESTATA del viaggio (una per prenotazione: risposte ai campi personalizzati in valori_json, verifica, e km_percorsi/litri
        // come SOMME delle tratte, ricalcolate dal servizio a ogni modifica); ogni spostamento è una riga di risorse_diario_tratte (data, conducente, partenza e arrivo con le ore,
        // km iniziali e finali, litri). inserita_da_id dice chi l'ha scritta (finché il diario non è verificato la cambia solo lui o chi gestisce la risorsa)
        'risorse_diario_tratte' => "CREATE TABLE IF NOT EXISTS risorse_diario_tratte (
            id INT AUTO_INCREMENT PRIMARY KEY, diario_id INT NOT NULL, prenotazione_id INT NOT NULL, risorsa_id INT NOT NULL, data DATE NOT NULL, conducente VARCHAR(200) NOT NULL DEFAULT '',
            partenza_luogo VARCHAR(200) NOT NULL DEFAULT '', partenza_ora TIME DEFAULT NULL, arrivo_luogo VARCHAR(200) NOT NULL DEFAULT '', arrivo_ora TIME DEFAULT NULL,
            km_iniziali INT DEFAULT NULL, km_finali INT DEFAULT NULL, litri DECIMAL(8,2) DEFAULT NULL, note VARCHAR(500) NOT NULL DEFAULT '',
            inserita_da VARCHAR(200) NOT NULL DEFAULT '', inserita_da_id INT DEFAULT NULL, inserita_il DATETIME DEFAULT CURRENT_TIMESTAMP, modificata_il DATETIME DEFAULT NULL,
            INDEX idx_risorsa_data (risorsa_id, data, partenza_ora, id), INDEX idx_prenotazione (prenotazione_id), INDEX idx_diario (diario_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v166: corrispondenze con LibreBooking (PrenotaDiBEST), scritte da strumenti/importa_librebooking.php: ogni calendario, risorsa e prenotazione importati ricordano il loro id di prima.
        // Rendono l'importazione ripetibile (una seconda esecuzione salta quello che c'è già) e servono a portare i vecchi indirizzi /prenotazioni/... alle pagine nuove.
        // tipo: calendario (id_mydibest = area) | risorsa | prenotazione (id_librebooking = l'istanza della prenotazione; id_mydibest = prenotazioni_risorse) | richiesta (id_mydibest = richieste_risorse: le prenotazioni
        // dei laboratori a campioni diventano richieste).
        'librebooking_corrispondenze' => "CREATE TABLE IF NOT EXISTS librebooking_corrispondenze (
            id INT AUTO_INCREMENT PRIMARY KEY, tipo VARCHAR(12) NOT NULL, id_librebooking INT NOT NULL, id_mydibest INT NOT NULL, importata_il DATETIME DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_tipo_librebooking (tipo, id_librebooking), INDEX idx_mydibest (tipo, id_mydibest)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v167: servizi e analisi dei laboratori (i «Prodotti/servizi» di LibreBooking). Ogni risorsa ha il suo elenco: nome, descrizione breve, quantità massima per prenotazione (NULL = nessun limite),
        // giorni lavorativi indicativi (NULL = non detto), ordine e attivo. Chi prenota (a orario) o chiede (a campioni) ne sceglie almeno uno con la quantità; la scelta si salva con il nome (e i giorni)
        // copiati, così resta leggibile anche se il servizio poi cambia nome o si toglie (servizio_id torna NULL). Una scelta è di una prenotazione OPPURE di una richiesta.
        'risorse_servizi' => "CREATE TABLE IF NOT EXISTS risorse_servizi (
            id INT AUTO_INCREMENT PRIMARY KEY, risorsa_id INT NOT NULL, nome VARCHAR(255) NOT NULL, descrizione VARCHAR(500) NOT NULL DEFAULT '', quantita_max INT DEFAULT NULL,
            giorni_stimati INT DEFAULT NULL, ordine INT NOT NULL DEFAULT 0, attivo TINYINT(1) NOT NULL DEFAULT 1, INDEX idx_risorsa (risorsa_id, ordine)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'risorse_servizi_scelti' => "CREATE TABLE IF NOT EXISTS risorse_servizi_scelti (
            id INT AUTO_INCREMENT PRIMARY KEY, prenotazione_id INT DEFAULT NULL, richiesta_id INT DEFAULT NULL, servizio_id INT DEFAULT NULL, nome VARCHAR(255) NOT NULL DEFAULT '',
            quantita INT NOT NULL DEFAULT 1, giorni_stimati INT DEFAULT NULL, INDEX idx_prenotazione (prenotazione_id), INDEX idx_richiesta (richiesta_id), INDEX idx_servizio (servizio_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v168: messaggi e cronologia di una prenotazione a orario (la scheda prenotazione_risorsa.php): i messaggi di chi ha prenotato (ruolo «prenotante») e di chi gestisce la risorsa
        // (ruolo «gestore»), e le righe automatiche di approvazione, rifiuto, annullamento e modifica (ruolo «sistema»). Un messaggio può avere un file (nome originale e nome sul disco, in
        // una cartella chiusa al web). Stessa forma di richieste_risorse_messaggi, senza lo stato nuovo: le prenotazioni hanno il loro stato.
        'prenotazioni_risorse_messaggi' => "CREATE TABLE IF NOT EXISTS prenotazioni_risorse_messaggi (
            id INT AUTO_INCREMENT PRIMARY KEY, prenotazione_id INT NOT NULL, utente_id INT DEFAULT NULL, autore VARCHAR(200) NOT NULL DEFAULT '', ruolo VARCHAR(12) NOT NULL DEFAULT 'prenotante',
            testo TEXT DEFAULT NULL, allegato_nome VARCHAR(255) NOT NULL DEFAULT '', allegato_file VARCHAR(255) NOT NULL DEFAULT '',
            creato_il DATETIME DEFAULT CURRENT_TIMESTAMP, INDEX idx_prenotazione (prenotazione_id, id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v60: contatori delle risorse (quantità prenotabili, es. i campioni di un laboratorio): «periodo» = capacità per giorno / settimana / mese,
        // «scorta» = quantità che si consuma e si ricarica con i movimenti; gli usi sono le quantità delle prenotazioni (contano solo se confermate o da approvare)
        'risorse_contatori' => "CREATE TABLE IF NOT EXISTS risorse_contatori (
            id INT AUTO_INCREMENT PRIMARY KEY, risorsa_id INT NOT NULL, nome VARCHAR(100) NOT NULL DEFAULT '', unita VARCHAR(30) DEFAULT '',
            modalita VARCHAR(10) NOT NULL DEFAULT 'periodo', capacita INT NOT NULL DEFAULT 0, periodo VARCHAR(10) NOT NULL DEFAULT 'giorno',
            minimo INT NOT NULL DEFAULT 1, massimo INT DEFAULT NULL, obbligatorio TINYINT(1) NOT NULL DEFAULT 1, attivo TINYINT(1) NOT NULL DEFAULT 1,
            ordine INT NOT NULL DEFAULT 0, INDEX idx_risorsa (risorsa_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'risorse_contatori_usi' => "CREATE TABLE IF NOT EXISTS risorse_contatori_usi (
            id INT AUTO_INCREMENT PRIMARY KEY, contatore_id INT NOT NULL, prenotazione_id INT NOT NULL, quantita INT NOT NULL DEFAULT 0, data DATE NOT NULL,
            UNIQUE KEY uq_cont_pren (contatore_id, prenotazione_id), INDEX idx_data (contatore_id, data), INDEX idx_pren (prenotazione_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'risorse_contatori_movimenti' => "CREATE TABLE IF NOT EXISTS risorse_contatori_movimenti (
            id INT AUTO_INCREMENT PRIMARY KEY, contatore_id INT NOT NULL, quantita INT NOT NULL DEFAULT 0, nota VARCHAR(255) DEFAULT '', autore VARCHAR(150) DEFAULT '',
            creato_il DATETIME DEFAULT CURRENT_TIMESTAMP, INDEX idx_contatore (contatore_id, creato_il)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v59: responsabili delle risorse (persone dell'anagrafe di Ateneo scelte dall'admin): ricevono le richieste e, se abilitati, le approvano
        'risorse_responsabili' => "CREATE TABLE IF NOT EXISTS risorse_responsabili (
            id INT AUTO_INCREMENT PRIMARY KEY, risorsa_id INT NOT NULL, persona_id VARCHAR(80) NOT NULL, nominativo VARCHAR(200) NOT NULL DEFAULT '',
            email VARCHAR(150) NOT NULL DEFAULT '', riceve_notifiche TINYINT(1) NOT NULL DEFAULT 1, puo_approvare TINYINT(1) NOT NULL DEFAULT 1,
            creato_il DATETIME DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uq_risorsa_persona (risorsa_id, persona_id), INDEX idx_email (email)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v58: firme richieste durante l'iter di una pratica: di una persona indicata nel modulo (es. il relatore) o del Direttore (link personale per
        // email, firma PAdES con U-Sign o PDF scaricato, firmato e ricaricato); stato: attesa | firmata | rifiutata | annullata
        'pratiche_firme' => "CREATE TABLE IF NOT EXISTS pratiche_firme (
            id INT AUTO_INCREMENT PRIMARY KEY, pratica_id INT NOT NULL, passo TINYINT NOT NULL DEFAULT 0, tipo VARCHAR(10) NOT NULL DEFAULT 'persona',
            nome VARCHAR(200) NOT NULL DEFAULT '', email VARCHAR(150) NOT NULL DEFAULT '', token VARCHAR(40) NOT NULL, stato VARCHAR(10) NOT NULL DEFAULT 'attesa',
            file_origine VARCHAR(255) DEFAULT NULL, file_firmato VARCHAR(255) DEFAULT NULL, richiesta_il DATETIME DEFAULT CURRENT_TIMESTAMP, firmata_il DATETIME DEFAULT NULL,
            firmato_da VARCHAR(200) DEFAULT '', motivo VARCHAR(500) DEFAULT '', solleciti TINYINT NOT NULL DEFAULT 0, sollecito_il DATETIME DEFAULT NULL,
            UNIQUE KEY uq_token (token), INDEX idx_pratica (pratica_id, stato)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v115: il programma FSL di chi ha fatto l'accesso (attività scelte e non ancora prenotate): resta salvato anche se la sessione scade o cambia computer
        'fsl_programmi' => "CREATE TABLE IF NOT EXISTS fsl_programmi (
            id INT AUTO_INCREMENT PRIMARY KEY, utente_id INT NOT NULL, turno_id INT NOT NULL, evento_id INT NOT NULL, custom_json MEDIUMTEXT DEFAULT NULL,
            aggiunto_il DATETIME DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uq_utente_turno (utente_id, turno_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v64: conferme dei docenti sugli attestati (frequenza alle lezioni, esame sostenuto): ogni docente riceve un link personale, vede le sue righe e
        // le conferma o le rifiuta nel portale (senza firma digitale); stato: attesa | confermata | rifiutata | annullata. accesso_json = come è entrato (SSO/SPID/CIE)
        'pratiche_conferme' => "CREATE TABLE IF NOT EXISTS pratiche_conferme (
            id INT AUTO_INCREMENT PRIMARY KEY, pratica_id INT NOT NULL, passo TINYINT NOT NULL DEFAULT 0, nome VARCHAR(200) NOT NULL DEFAULT '', email VARCHAR(150) NOT NULL DEFAULT '',
            token VARCHAR(40) NOT NULL, stato VARCHAR(10) NOT NULL DEFAULT 'attesa', richiesta_il DATETIME DEFAULT CURRENT_TIMESTAMP, esito_il DATETIME DEFAULT NULL,
            motivo VARCHAR(500) DEFAULT '', accesso_json TEXT DEFAULT NULL, solleciti TINYINT NOT NULL DEFAULT 0, sollecito_il DATETIME DEFAULT NULL,
            UNIQUE KEY uq_token (token), INDEX idx_pratica (pratica_id, stato), INDEX idx_email (email)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v69: riepilogo settimanale «Da fare per te» per email: chi non lo vuole (escluso), il suo link personale per disiscriversi, quando è stato mandato e la settimana (anno-numero) dell'ultimo controllo
        'riepilogo_persone' => "CREATE TABLE IF NOT EXISTS riepilogo_persone (
            email VARCHAR(150) NOT NULL PRIMARY KEY, token VARCHAR(40) NOT NULL, escluso TINYINT(1) NOT NULL DEFAULT 0, ultimo_invio DATETIME DEFAULT NULL, settimana VARCHAR(8) NOT NULL DEFAULT '',
            UNIQUE KEY uq_token (token)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v95: calendario personale (eventi, aule, ricevimenti, scadenze): il link segreto con cui il telefono si abbona al calendario .ics (si rigenera dalla pagina)
        'calendario_token' => "CREATE TABLE IF NOT EXISTS calendario_token (
            utente_id INT NOT NULL PRIMARY KEY, token VARCHAR(40) NOT NULL, creato_il DATETIME DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uq_token (token)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v107: cambio dell'email del profilo con il codice di 6 cifre (src/Auth/VerificaEmail): una verifica in corso per persona, il codice solo come impronta
        'verifiche_email' => "CREATE TABLE IF NOT EXISTS verifiche_email (
            utente_id INT NOT NULL PRIMARY KEY, email VARCHAR(150) NOT NULL, codice_hash CHAR(64) NOT NULL, scade_il DATETIME NOT NULL,
            tentativi TINYINT NOT NULL DEFAULT 0, invii TINYINT NOT NULL DEFAULT 1, creata_il DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v121: protocollo di Ateneo (Titulus, src/Protocollo): una configurazione globale di collegamento (id = 1), le regole per ogni tipo di richiesta
        // (come in UniTicket: tipo di documento, iter o protocollo diretto, UO, RPA, titolario, fascicolo), copie conoscenza, voci d'indice e repertori, registro degli invii
        'titulus_config' => "CREATE TABLE IF NOT EXISTS titulus_config (
            id TINYINT NOT NULL PRIMARY KEY, attivo TINYINT(1) NOT NULL DEFAULT 0, nome VARCHAR(255) NOT NULL DEFAULT '', url_ws VARCHAR(300) NOT NULL DEFAULT '',
            namespace_ns2 VARCHAR(300) NOT NULL DEFAULT '', username VARCHAR(255) NOT NULL DEFAULT '', password_cifrata TEXT DEFAULT NULL,
            aoo VARCHAR(12) NOT NULL DEFAULT '', agd VARCHAR(12) NOT NULL DEFAULT '', autore VARCHAR(150) NOT NULL DEFAULT '', email_default VARCHAR(255) NOT NULL DEFAULT '',
            fascicolazione_separata TINYINT(1) NOT NULL DEFAULT 1, ultima_prova_il DATETIME DEFAULT NULL, ultima_prova_esito VARCHAR(500) NOT NULL DEFAULT ''
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'titulus_regole' => "CREATE TABLE IF NOT EXISTS titulus_regole (
            id INT AUTO_INCREMENT PRIMARY KEY, nome VARCHAR(255) NOT NULL, applica_a VARCHAR(80) NOT NULL DEFAULT '', attiva TINYINT(1) NOT NULL DEFAULT 1,
            tipo_documento VARCHAR(10) NOT NULL DEFAULT 'arrivo', azione VARCHAR(10) NOT NULL DEFAULT 'protocolla', voce_indice_id INT DEFAULT NULL, repertorio_id INT DEFAULT NULL,
            uo VARCHAR(12) NOT NULL DEFAULT '', rpa_nome VARCHAR(255) NOT NULL DEFAULT '', rpa_username VARCHAR(255) NOT NULL DEFAULT '', rpa_matricola VARCHAR(255) NOT NULL DEFAULT '',
            invia_email_rpa TINYINT(1) NOT NULL DEFAULT 1, email VARCHAR(255) NOT NULL DEFAULT '', cod_titolario VARCHAR(12) NOT NULL DEFAULT '',
            fascicolo_numero VARCHAR(255) NOT NULL DEFAULT '', fascicolo_anno SMALLINT DEFAULT NULL,
            op_uo VARCHAR(12) NOT NULL DEFAULT '', op_nome VARCHAR(255) NOT NULL DEFAULT '', op_username VARCHAR(255) NOT NULL DEFAULT '', op_matricola VARCHAR(255) NOT NULL DEFAULT '',
            creata_il DATETIME DEFAULT CURRENT_TIMESTAMP, INDEX idx_applica (applica_a, attiva)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'titulus_cc' => "CREATE TABLE IF NOT EXISTS titulus_cc (
            id INT AUTO_INCREMENT PRIMARY KEY, regola_id INT NOT NULL, uo VARCHAR(12) NOT NULL DEFAULT '', nome VARCHAR(255) NOT NULL DEFAULT '',
            username VARCHAR(255) NOT NULL DEFAULT '', matricola VARCHAR(255) NOT NULL DEFAULT '', INDEX idx_regola (regola_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'titulus_voci_indice' => "CREATE TABLE IF NOT EXISTS titulus_voci_indice (
            id INT AUTO_INCREMENT PRIMARY KEY, voce VARCHAR(255) NOT NULL, attiva TINYINT(1) NOT NULL DEFAULT 1
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'titulus_repertori' => "CREATE TABLE IF NOT EXISTS titulus_repertori (
            id INT AUTO_INCREMENT PRIMARY KEY, codice VARCHAR(15) NOT NULL, nome VARCHAR(255) NOT NULL DEFAULT '', attivo TINYINT(1) NOT NULL DEFAULT 1
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'titulus_invii' => "CREATE TABLE IF NOT EXISTS titulus_invii (
            id INT AUTO_INCREMENT PRIMARY KEY, regola_id INT DEFAULT NULL, applica_a VARCHAR(80) NOT NULL DEFAULT '', rif_tipo VARCHAR(40) NOT NULL DEFAULT '', rif_id INT DEFAULT NULL,
            oggetto VARCHAR(500) NOT NULL DEFAULT '', tipo_documento VARCHAR(10) NOT NULL DEFAULT '', azione VARCHAR(10) NOT NULL DEFAULT '', esito VARCHAR(10) NOT NULL DEFAULT 'errore',
            nrecord VARCHAR(40) NOT NULL DEFAULT '', num_prot VARCHAR(60) NOT NULL DEFAULT '', url VARCHAR(500) NOT NULL DEFAULT '', errore TEXT DEFAULT NULL,
            file_principale VARCHAR(255) NOT NULL DEFAULT '',
            file_impronta CHAR(64) NOT NULL DEFAULT '', file_byte INT NOT NULL DEFAULT 0, num_rep VARCHAR(60) NOT NULL DEFAULT '', num_il DATETIME DEFAULT NULL,
            iter_stato VARCHAR(14) NOT NULL DEFAULT '', iter_preso_il DATETIME DEFAULT NULL, iter_tentativi INT NOT NULL DEFAULT 0, iter_errore VARCHAR(500) NOT NULL DEFAULT '',
            utente_id INT DEFAULT NULL, creato_il DATETIME DEFAULT CURRENT_TIMESTAMP, INDEX idx_rif (rif_tipo, rif_id), INDEX idx_data (creato_il)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v143: il file protocollato ripreso da Titulus per le pratiche (domanda, attestato) e le lettere di tutorato. Una riga per documento (rif_tipo = quello del registro
        // degli invii, rif_id = pratica o incarico): stato attesa|ok|mancante|impronta, tentativi (al massimo 8, uno al giorno), file = percorso in una cartella chiusa al web,
        // impronta SHA-256 del file, origine = da dove viene il «documento protocollato» del portale (mano = caricato dall'ufficio, copia = stampigliata dal portale)
        'protocollo_file' => "CREATE TABLE IF NOT EXISTS protocollo_file (
            id INT AUTO_INCREMENT PRIMARY KEY, rif_tipo VARCHAR(40) NOT NULL, rif_id INT NOT NULL, numero VARCHAR(100) NOT NULL DEFAULT '',
            origine VARCHAR(8) NOT NULL DEFAULT '', file VARCHAR(255) DEFAULT NULL, impronta CHAR(64) NOT NULL DEFAULT '', scaricato_il DATETIME DEFAULT NULL,
            stato VARCHAR(10) NOT NULL DEFAULT 'attesa', tentativi TINYINT NOT NULL DEFAULT 0, ultimo_tentativo_il DATETIME DEFAULT NULL, errore VARCHAR(500) NOT NULL DEFAULT '',
            creato_il DATETIME DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uq_rif (rif_tipo, rif_id), INDEX idx_stato (stato, ultimo_tentativo_il)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v82: testi delle email del portale modificabili dal pannello (pagina «Email»): solo le modifiche, senza riga vale il testo originale del codice
        'email_modelli' => "CREATE TABLE IF NOT EXISTS email_modelli (
            chiave VARCHAR(80) NOT NULL PRIMARY KEY, oggetto VARCHAR(300) NOT NULL DEFAULT '', corpo MEDIUMTEXT DEFAULT NULL, bottone VARCHAR(120) DEFAULT '',
            aggiornato_il DATETIME DEFAULT NULL, aggiornato_da VARCHAR(150) DEFAULT ''
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v57: pagina pubblica dei verbali con password: accessi (una password per gruppo di esterni, con i consigli che possono vedere e la scadenza)
        // e registro di chi è entrato e cosa ha scaricato (IP con l'ultimo numero azzerato)
        'verbali_accessi' => "CREATE TABLE IF NOT EXISTS verbali_accessi (
            id INT AUTO_INCREMENT PRIMARY KEY, etichetta VARCHAR(150) NOT NULL DEFAULT '', password_hash VARCHAR(255) NOT NULL DEFAULT '', ambiti_json TEXT DEFAULT NULL,
            scade_il DATE DEFAULT NULL, attivo TINYINT(1) NOT NULL DEFAULT 1, creato_il DATETIME DEFAULT CURRENT_TIMESTAMP, creato_da VARCHAR(150) DEFAULT '',
            ultimo_accesso_il DATETIME DEFAULT NULL, n_accessi INT NOT NULL DEFAULT 0
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'verbali_accessi_log' => "CREATE TABLE IF NOT EXISTS verbali_accessi_log (
            id INT AUTO_INCREMENT PRIMARY KEY, accesso_id INT DEFAULT NULL, azione VARCHAR(20) NOT NULL DEFAULT '', seduta_id INT DEFAULT NULL, ip VARCHAR(45) DEFAULT '',
            utente VARCHAR(150) DEFAULT '', creato_il DATETIME DEFAULT CURRENT_TIMESTAMP, INDEX idx_accesso (accesso_id, creato_il), INDEX idx_data (creato_il)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v55: punti dell'ordine del giorno di una seduta con il testo scritto per il verbale (tipo: testo | pratiche = qui vanno le pratiche portate in seduta)
        'didattica_sedute_punti' => "CREATE TABLE IF NOT EXISTS didattica_sedute_punti (
            id INT AUTO_INCREMENT PRIMARY KEY, seduta_id INT NOT NULL, ordine INT NOT NULL DEFAULT 0, titolo VARCHAR(500) NOT NULL DEFAULT '',
            tipo VARCHAR(10) NOT NULL DEFAULT 'testo', testo MEDIUMTEXT DEFAULT NULL, INDEX idx_seduta (seduta_id, ordine)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'pratiche_operatori' => "CREATE TABLE IF NOT EXISTS pratiche_operatori (
            pratica_id INT NOT NULL, operatore_id INT NOT NULL, passo TINYINT NOT NULL DEFAULT 0, dal DATETIME DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (pratica_id, operatore_id), INDEX idx_operatore (operatore_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v38: catalogo di Ateneo per i moduli: corsi di studio di tutti i dipartimenti per anno di offerta (API cds) e insegnamenti
        // di un corso e di un anno di offerta, scaricati la prima volta che servono (API activities) e rinnovati ogni 30 giorni
        'ateneo_cds' => "CREATE TABLE IF NOT EXISTS ateneo_cds (
            codice VARCHAR(20) NOT NULL, anno SMALLINT NOT NULL, nome VARCHAR(255) NOT NULL DEFAULT '', tipo VARCHAR(10) DEFAULT '', tipo_descrizione VARCHAR(100) DEFAULT '',
            dipartimento_cod VARCHAR(20) DEFAULT '', dipartimento VARCHAR(255) DEFAULT '', aggiornato_il DATETIME DEFAULT NULL,
            PRIMARY KEY (codice, anno), INDEX idx_tipo (tipo, nome)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'ateneo_insegnamenti' => "CREATE TABLE IF NOT EXISTS ateneo_insegnamenti (
            id INT NOT NULL PRIMARY KEY, cds_cod VARCHAR(20) NOT NULL DEFAULT '', coorte SMALLINT NOT NULL DEFAULT 0, anno_corso TINYINT DEFAULT NULL,
            codice VARCHAR(30) DEFAULT '', nome VARCHAR(255) NOT NULL DEFAULT '', cfu DECIMAL(5,1) DEFAULT NULL, ssd_cod VARCHAR(20) DEFAULT '', ssd VARCHAR(150) DEFAULT '',
            partizione VARCHAR(150) DEFAULT '', semestre VARCHAR(60) DEFAULT '', docente VARCHAR(150) DEFAULT '', INDEX idx_cds (cds_cod, coorte)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'ateneo_insegnamenti_scaricati' => "CREATE TABLE IF NOT EXISTS ateneo_insegnamenti_scaricati (
            cds_cod VARCHAR(20) NOT NULL, coorte SMALLINT NOT NULL, n INT NOT NULL DEFAULT 0, scaricato_il DATETIME DEFAULT NULL, PRIMARY KEY (cds_cod, coorte)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v38: Tutorato – bandi (decreti, direttore) e lettere di incarico dei vincitori: conferma dello studente con SPID/CIE,
        // firma digitale PAdES del docente responsabile e del direttore, protocollo; tutorato_eventi = storico della lettera
        // v53: uffici di Ateneo (non del Dipartimento: pagamenti…) con le persone scelte dall'anagrafe di Ateneo; una persona può stare in più uffici
        'uffici_ateneo' => "CREATE TABLE IF NOT EXISTS uffici_ateneo (
            id INT AUTO_INCREMENT PRIMARY KEY, nome VARCHAR(150) NOT NULL DEFAULT '', descrizione VARCHAR(500) DEFAULT '', attivo TINYINT(1) NOT NULL DEFAULT 1,
            creato_il DATETIME DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'uffici_ateneo_persone' => "CREATE TABLE IF NOT EXISTS uffici_ateneo_persone (
            id INT AUTO_INCREMENT PRIMARY KEY, ufficio_id INT NOT NULL, persona_id VARCHAR(80) DEFAULT NULL, email VARCHAR(150) NOT NULL DEFAULT '',
            nominativo VARCHAR(200) NOT NULL DEFAULT '', struttura VARCHAR(255) DEFAULT '', creato_il DATETIME DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_ufficio_email (ufficio_id, email), INDEX idx_email (email)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v53: dichiarazione individuale del tutor (modello «N. 6») compilata online: tutti i dati in un JSON CIFRATO (AES-256-GCM, chiave nel .env)
        // e registro di chi apre i dati personali (IBAN…)
        'tutorato_dichiarazioni' => "CREATE TABLE IF NOT EXISTS tutorato_dichiarazioni (
            id INT AUTO_INCREMENT PRIMARY KEY, incarico_id INT NOT NULL, dati_cifrati MEDIUMTEXT DEFAULT NULL, iban_finale VARCHAR(8) DEFAULT '',
            compilata_il DATETIME DEFAULT NULL, aggiornata_il DATETIME DEFAULT NULL, UNIQUE KEY uq_incarico (incarico_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'tutorato_accessi_dati' => "CREATE TABLE IF NOT EXISTS tutorato_accessi_dati (
            id INT AUTO_INCREMENT PRIMARY KEY, incarico_id INT NOT NULL, utente_id INT DEFAULT NULL, utente_email VARCHAR(150) DEFAULT '', azione VARCHAR(30) NOT NULL DEFAULT '',
            creato_il DATETIME DEFAULT CURRENT_TIMESTAMP, INDEX idx_incarico (incarico_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'tutorato_bandi' => "CREATE TABLE IF NOT EXISTS tutorato_bandi (
            id INT AUTO_INCREMENT PRIMARY KEY, titolo VARCHAR(255) NOT NULL DEFAULT '', anno_accademico VARCHAR(20) DEFAULT '',
            decreto_bando VARCHAR(100) DEFAULT '', decreto_bando_data DATE DEFAULT NULL, decreto_commissione VARCHAR(100) DEFAULT '', decreto_commissione_data DATE DEFAULT NULL,
            direttore_persona_id VARCHAR(80) DEFAULT NULL, direttore_nome VARCHAR(200) DEFAULT '', direttore_email VARCHAR(150) DEFAULT '', direttore_cf VARCHAR(16) DEFAULT '',
            operatore_id INT DEFAULT NULL, luogo VARCHAR(100) DEFAULT 'Rende', creato_da INT DEFAULT NULL, creato_il DATETIME DEFAULT CURRENT_TIMESTAMP, aggiornato_il DATETIME DEFAULT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'tutorato_incarichi' => "CREATE TABLE IF NOT EXISTS tutorato_incarichi (
            id INT AUTO_INCREMENT PRIMARY KEY, bando_id INT NOT NULL, codice VARCHAR(20) NOT NULL, stato VARCHAR(20) NOT NULL DEFAULT 'bozza',
            genere CHAR(1) NOT NULL DEFAULT 'M', cognome VARCHAR(100) NOT NULL DEFAULT '', nome VARCHAR(100) NOT NULL DEFAULT '', luogo_nascita VARCHAR(150) DEFAULT '',
            data_nascita DATE DEFAULT NULL, comune_residenza VARCHAR(150) DEFAULT '', indirizzo VARCHAR(255) DEFAULT '', civico VARCHAR(20) DEFAULT '',
            codice_fiscale VARCHAR(16) NOT NULL DEFAULT '', email VARCHAR(255) NOT NULL DEFAULT '', telefono VARCHAR(40) DEFAULT '',
            attivita TEXT DEFAULT NULL, ore DECIMAL(6,1) DEFAULT NULL, periodo VARCHAR(255) DEFAULT '', compenso DECIMAL(10,2) DEFAULT NULL,
            docente_persona_id VARCHAR(80) DEFAULT NULL, docente_nome VARCHAR(100) DEFAULT '', docente_cognome VARCHAR(100) DEFAULT '', docente_email VARCHAR(150) DEFAULT '', docente_cf VARCHAR(16) DEFAULT '',
            token_studente VARCHAR(40) DEFAULT NULL, token_docente VARCHAR(40) DEFAULT NULL, token_direttore VARCHAR(40) DEFAULT NULL,
            studente_firma_json TEXT DEFAULT NULL, file_pdf VARCHAR(255) DEFAULT NULL, data_lettera DATE DEFAULT NULL,
            protocollo VARCHAR(100) NOT NULL DEFAULT '', protocollo_data DATE DEFAULT NULL, nota_studente TEXT DEFAULT NULL,
            inviata_il DATETIME DEFAULT NULL, confermata_il DATETIME DEFAULT NULL, firmata_docente_il DATETIME DEFAULT NULL, firmata_direttore_il DATETIME DEFAULT NULL,
            protocollata_il DATETIME DEFAULT NULL, creata_il DATETIME DEFAULT CURRENT_TIMESTAMP, aggiornata_il DATETIME DEFAULT NULL,
            UNIQUE KEY uq_codice (codice), INDEX idx_bando (bando_id), INDEX idx_stato (stato)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'tutorato_eventi' => "CREATE TABLE IF NOT EXISTS tutorato_eventi (
            id INT AUTO_INCREMENT PRIMARY KEY, incarico_id INT NOT NULL, tipo VARCHAR(20) NOT NULL DEFAULT '', testo TEXT DEFAULT NULL, autore VARCHAR(200) DEFAULT '',
            ip VARCHAR(45) DEFAULT '', creato_il DATETIME DEFAULT CURRENT_TIMESTAMP, INDEX idx_incarico (incarico_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v39: registro delle attività del tutor (ore svolte, approvate dal docente responsabile)
        'tutorato_registro' => "CREATE TABLE IF NOT EXISTS tutorato_registro (
            id INT AUTO_INCREMENT PRIMARY KEY, incarico_id INT NOT NULL, data DATE NOT NULL, ore DECIMAL(5,1) NOT NULL DEFAULT 0, attivita TEXT DEFAULT NULL,
            stato VARCHAR(12) NOT NULL DEFAULT 'inviata', nota_docente VARCHAR(500) DEFAULT '', creata_il DATETIME DEFAULT CURRENT_TIMESTAMP, decisa_il DATETIME DEFAULT NULL,
            INDEX idx_incarico (incarico_id, data)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v156: i docenti di una lettera di tutorato (uno per persona, anche con più insegnamenti; ordine = ordine di firma), ognuno con la sua firma della lettera
        // e la sua fine attività. Le colonne docente_* di tutorato_incarichi restano come riassunto (docente con ordine 1), scritte solo da PartiIncaricoRepository
        'tutorato_docenti' => "CREATE TABLE IF NOT EXISTS tutorato_docenti (
            id INT AUTO_INCREMENT PRIMARY KEY, incarico_id INT NOT NULL, ordine INT NOT NULL DEFAULT 1,
            persona_id VARCHAR(80) DEFAULT NULL, titolo VARCHAR(10) NOT NULL DEFAULT 'Prof.', nome VARCHAR(100) NOT NULL DEFAULT '', cognome VARCHAR(100) NOT NULL DEFAULT '',
            email VARCHAR(150) NOT NULL DEFAULT '', cf VARCHAR(16) NOT NULL DEFAULT '',
            token_firma VARCHAR(40) DEFAULT NULL, firmata_il DATETIME DEFAULT NULL,
            fine_stato VARCHAR(20) NOT NULL DEFAULT '', fine_pdf VARCHAR(255) DEFAULT NULL, token_fine VARCHAR(40) DEFAULT NULL, fine_richiesta_il DATETIME DEFAULT NULL,
            fine_firmata_il DATETIME DEFAULT NULL, ore_approvate DECIMAL(6,1) DEFAULT NULL,
            sollecito_il DATETIME DEFAULT NULL, solleciti TINYINT NOT NULL DEFAULT 0, promemoria_il DATETIME DEFAULT NULL,
            UNIQUE KEY uq_incarico_ordine (incarico_id, ordine), UNIQUE KEY uq_token_firma (token_firma), UNIQUE KEY uq_token_fine (token_fine), INDEX idx_email (email)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v156: una riga della tabella della lettera di tutorato (un insegnamento con il suo docente titolare). Le colonne di tutorato_incarichi restano come riassunto
        // (prima riga; ore e compenso = somme)
        'tutorato_insegnamenti' => "CREATE TABLE IF NOT EXISTS tutorato_insegnamenti (
            id INT AUTO_INCREMENT PRIMARY KEY, incarico_id INT NOT NULL, ordine INT NOT NULL DEFAULT 1, docente_id INT DEFAULT NULL,
            insegnamento_id INT DEFAULT NULL, insegnamento_codice VARCHAR(30) NOT NULL DEFAULT '', insegnamento VARCHAR(255) NOT NULL DEFAULT '',
            corso_laurea VARCHAR(255) NOT NULL DEFAULT '', ambito VARCHAR(150) NOT NULL DEFAULT '', attivita TEXT DEFAULT NULL, ore DECIMAL(6,1) DEFAULT NULL,
            periodo VARCHAR(255) NOT NULL DEFAULT '', compenso DECIMAL(10,2) DEFAULT NULL, data_inizio DATE DEFAULT NULL, data_fine DATE DEFAULT NULL,
            INDEX idx_incarico (incarico_id, ordine), INDEX idx_docente (docente_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v39: convocazioni delle sedute inviate ai componenti, con il link personale per giustificare l'assenza
        // v41: avvisi per email dei nuovi eventi per ambito (iscrizione con conferma, link per cancellarsi)
        'avvisi_iscrizioni' => "CREATE TABLE IF NOT EXISTS avvisi_iscrizioni (
            id INT AUTO_INCREMENT PRIMARY KEY, email VARCHAR(150) NOT NULL, ambiti VARCHAR(120) NOT NULL DEFAULT '', scuole TINYINT(1) NOT NULL DEFAULT 0,
            token VARCHAR(40) NOT NULL, utente_id INT DEFAULT NULL, creata_il DATETIME DEFAULT CURRENT_TIMESTAMP, confermata_il DATETIME DEFAULT NULL,
            ultimo_invio_il DATETIME DEFAULT NULL, UNIQUE KEY uq_email (email), UNIQUE KEY uq_token (token)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v41: eventi già annunciati agli iscritti (al primo avvio si segnano tutti quelli esistenti, senza inviare)
        'avvisi_eventi' => "CREATE TABLE IF NOT EXISTS avvisi_eventi (
            evento_id INT PRIMARY KEY, annunciato_il DATETIME DEFAULT CURRENT_TIMESTAMP, destinatari INT NOT NULL DEFAULT 0
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v40: copie di sicurezza della home e del menu prima di applicare l'organizzazione proposta (si ripristinano)
        'copie_configurazione' => "CREATE TABLE IF NOT EXISTS copie_configurazione (
            id INT AUTO_INCREMENT PRIMARY KEY, tipo VARCHAR(20) NOT NULL, dati_json MEDIUMTEXT, autore VARCHAR(200) DEFAULT '',
            creata_il DATETIME DEFAULT CURRENT_TIMESTAMP, INDEX idx_tipo (tipo)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'didattica_convocazioni' => "CREATE TABLE IF NOT EXISTS didattica_convocazioni (
            id INT AUTO_INCREMENT PRIMARY KEY, seduta_id INT NOT NULL, componente_id INT NOT NULL, email VARCHAR(150) DEFAULT '', token VARCHAR(40) NOT NULL,
            inviata_il DATETIME DEFAULT NULL, giustificata_il DATETIME DEFAULT NULL, motivo VARCHAR(500) DEFAULT '',
            UNIQUE KEY uq_token (token), UNIQUE KEY uq_seduta_comp (seduta_id, componente_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'abilitazioni_ambito' => "CREATE TABLE IF NOT EXISTS abilitazioni_ambito (
            id INT AUTO_INCREMENT PRIMARY KEY, utente_id INT NOT NULL, tipo VARCHAR(40) NOT NULL, pagina_id INT NOT NULL DEFAULT 0,
            creata_da INT DEFAULT NULL, created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_ambito (utente_id, tipo, pagina_id), INDEX idx_pagina (pagina_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'valutazioni_fsl' => "CREATE TABLE IF NOT EXISTS valutazioni_fsl (
            id INT AUTO_INCREMENT PRIMARY KEY, prenotazione_id INT NOT NULL, evento_id INT NOT NULL, scuola_codice VARCHAR(10) DEFAULT NULL,
            compilata_da VARCHAR(150) DEFAULT '', risposte_json TEXT, media DECIMAL(3,2) DEFAULT NULL, ripeterebbe VARCHAR(10) DEFAULT '',
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uq_pren (prenotazione_id), INDEX idx_ev (evento_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'convenzioni_scuole' => "CREATE TABLE IF NOT EXISTS convenzioni_scuole (
            id INT AUTO_INCREMENT PRIMARY KEY, scuola_codice VARCHAR(10) NOT NULL, data_stipula DATE DEFAULT NULL, scadenza DATE DEFAULT NULL,
            protocollo VARCHAR(100) DEFAULT '', note VARCHAR(500) DEFAULT '', avviso_scadenza_inviato TINYINT(1) NOT NULL DEFAULT 0,
            registrata_da VARCHAR(255) DEFAULT '', created_at DATETIME DEFAULT CURRENT_TIMESTAMP, INDEX idx_scuola (scuola_codice), INDEX idx_scad (scadenza)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'partecipanti_prenotazione' => "CREATE TABLE IF NOT EXISTS partecipanti_prenotazione (
            id INT AUTO_INCREMENT PRIMARY KEY, prenotazione_id INT NOT NULL, cognome VARCHAR(100) NOT NULL DEFAULT '', nome VARCHAR(100) NOT NULL DEFAULT '',
            codice VARCHAR(20) DEFAULT NULL, escluso TINYINT(1) NOT NULL DEFAULT 0, anonimizzato TINYINT(1) NOT NULL DEFAULT 0, ordine INT NOT NULL DEFAULT 0, created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_pren (prenotazione_id), UNIQUE KEY uq_codice (codice)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v124: MyForms, i moduli online tipo Google Moduli (src/Forms). campi_json/pubblico_json: stesso formato dei moduli online della Didattica
        // (CampiModulo, App\Auth\Pubblico). codice = token pubblico casuale (mai l'id). Gli allegati dei campi file stanno in uploads/forms/<id>/.
        // forms_risposte.utente_impronta = hash(form_id|utente_id|chiave del .env), sempre salvato per chi ha fatto l'accesso (anche nei form anonimi,
        // dove utente_id ed email restano NULL): serve a «una risposta per persona» e a riconoscere la propria risposta per modificarla.
        'forms' => "CREATE TABLE IF NOT EXISTS forms (
            id INT AUTO_INCREMENT PRIMARY KEY, codice VARCHAR(45) NOT NULL, titolo VARCHAR(200) NOT NULL DEFAULT '', descrizione TEXT DEFAULT NULL,
            campi_json TEXT DEFAULT NULL, pubblico_json TEXT DEFAULT NULL, stato VARCHAR(10) NOT NULL DEFAULT 'bozza', aperta_dal DATETIME DEFAULT NULL, aperta_al DATETIME DEFAULT NULL,
            una_per_persona TINYINT(1) NOT NULL DEFAULT 1, modificabile TINYINT(1) NOT NULL DEFAULT 0, anonima TINYINT(1) NOT NULL DEFAULT 0, max_risposte INT NOT NULL DEFAULT 0,
            messaggio_fine VARCHAR(1000) NOT NULL DEFAULT '', email_notifica VARCHAR(500) NOT NULL DEFAULT '', ricevuta_email TINYINT(1) NOT NULL DEFAULT 0, conserva_mesi INT DEFAULT NULL,
            proprietario_id INT NOT NULL, creato_il DATETIME DEFAULT CURRENT_TIMESTAMP, modificato_il DATETIME DEFAULT NULL,
            UNIQUE KEY uq_codice (codice), INDEX idx_proprietario (proprietario_id), INDEX idx_stato (stato)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'forms_gestori' => "CREATE TABLE IF NOT EXISTS forms_gestori (
            form_id INT NOT NULL, utente_id INT NOT NULL, PRIMARY KEY (form_id, utente_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'forms_risposte' => "CREATE TABLE IF NOT EXISTS forms_risposte (
            id INT AUTO_INCREMENT PRIMARY KEY, form_id INT NOT NULL, utente_id INT DEFAULT NULL, email VARCHAR(255) DEFAULT NULL, profilo VARCHAR(20) NOT NULL DEFAULT '',
            risposte_json MEDIUMTEXT DEFAULT NULL, codice_ricevuta VARCHAR(40) NOT NULL, ip_impronta CHAR(64) DEFAULT NULL, utente_impronta CHAR(64) DEFAULT NULL,
            inviata_il DATETIME DEFAULT CURRENT_TIMESTAMP, modificata_il DATETIME DEFAULT NULL,
            UNIQUE KEY uq_codice_ricevuta (codice_ricevuta), INDEX idx_form_utente (form_id, utente_id), INDEX idx_form_impronta (form_id, utente_impronta)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v127: richieste di pubblicazione dei docenti e tabella di monitoraggio (src/Pubblicazioni). Una riga = una richiesta del form (origine «form»,
        // utente_id del docente) o una riga a mano dal pannello (origine «manuale», utente_id NULL). La richiesta entra nella tabella di monitoraggio
        // (il file Excel) solo quando un operatore la invia: nel_monitoraggio = 1 con monitoraggio_dal/da. I campi del docente (data_evento = colonna A,
        // titolo = G, descrizione = la «Breve descrizione» tolta il 03/12/2026 (la hanno solo le richieste di prima), modalita = I, per_* = caselle spuntate) non si modificano; le colonne degli operatori
        // (c_… v_…, testo libero) hanno la lettera della colonna dell'Excel (ColonneMonitoraggio). I file stanno in uploads/pubblicazioni/ (bloccata al web).
        'pubblicazioni' => "CREATE TABLE IF NOT EXISTS pubblicazioni (
            id INT AUTO_INCREMENT PRIMARY KEY, utente_id INT DEFAULT NULL, richiedente VARCHAR(200) NOT NULL DEFAULT '', origine VARCHAR(10) NOT NULL DEFAULT 'form',
            stato VARCHAR(12) NOT NULL DEFAULT 'ricevuta', inviata_il DATETIME DEFAULT CURRENT_TIMESTAMP, modificata_il DATETIME DEFAULT NULL, modificata_da INT DEFAULT NULL,
            nel_monitoraggio TINYINT(1) NOT NULL DEFAULT 0, monitoraggio_dal DATETIME DEFAULT NULL, monitoraggio_da INT DEFAULT NULL,
            data_evento DATE DEFAULT NULL, url_docente VARCHAR(1000) NOT NULL DEFAULT '', altri_link_docente TEXT DEFAULT NULL,
            titolo VARCHAR(300) NOT NULL DEFAULT '', sottotitolo VARCHAR(100) NOT NULL DEFAULT '', contenuto MEDIUMTEXT DEFAULT NULL, descrizione TEXT DEFAULT NULL, modalita VARCHAR(10) NOT NULL DEFAULT '',
            per_cittadinanza TINYINT(1) NOT NULL DEFAULT 0, per_studenti TINYINT(1) NOT NULL DEFAULT 0, per_docenti TINYINT(1) NOT NULL DEFAULT 0, per_pta TINYINT(1) NOT NULL DEFAULT 0,
            note TEXT DEFAULT NULL, tag VARCHAR(500) NOT NULL DEFAULT '', data_inizio_pubblicazione DATE DEFAULT NULL,
            social TINYINT(1) DEFAULT NULL, social_testo TEXT DEFAULT NULL,
            c_altri_referenti TEXT DEFAULT NULL, d_url_pubblicazione TEXT DEFAULT NULL, e_url_altre_pagine TEXT DEFAULT NULL, f_pubblicazione_social TEXT DEFAULT NULL,
            j_tipo_iniziativa TEXT DEFAULT NULL, k_dimensione_geografica TEXT DEFAULT NULL, l_dest_cittadinanza TEXT DEFAULT NULL, m_ind_dibest_01 TEXT DEFAULT NULL,
            n_ind_dibest_02 TEXT DEFAULT NULL, o_piattaforma_pe TEXT DEFAULT NULL, p_dest_studenti TEXT DEFAULT NULL, q_dest_docenti TEXT DEFAULT NULL, r_dest_pta TEXT DEFAULT NULL,
            s_ind_dibest_03 TEXT DEFAULT NULL, t_ind_dibest_04 TEXT DEFAULT NULL, u_produzione_locandina TEXT DEFAULT NULL, v_n_partecipanti TEXT DEFAULT NULL,
            campi_extra_json TEXT DEFAULT NULL, colonne_extra_json TEXT DEFAULT NULL,
            decisa_da INT DEFAULT NULL, decisa_il DATETIME DEFAULT NULL, respinta_motivo VARCHAR(1000) NOT NULL DEFAULT '',
            inoltrata_da INT DEFAULT NULL, inoltrata_il DATETIME DEFAULT NULL, inoltro_nota VARCHAR(1000) NOT NULL DEFAULT '',
            primo_da INT DEFAULT NULL, primo_il DATETIME DEFAULT NULL, rivista_da INT DEFAULT NULL, rivista_il DATETIME DEFAULT NULL,
            respinta_fase VARCHAR(12) NOT NULL DEFAULT '',
            INDEX idx_stato (stato), INDEX idx_monitoraggio (nel_monitoraggio), INDEX idx_data_evento (data_evento), INDEX idx_utente (utente_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v146: l'approvazione. Una sola coppia di colonne per chi ha deciso, che ha approvato O respinto (lo dice lo stato: «da_approvare» → «ricevuta», che si legge «Approvata»,
        // oppure «respinta» con il motivo in respinta_motivo): decisa_da = utenti.id, decisa_il = quando. Le richieste di prima restano «ricevuta» con decisa_* vuote = approvate
        // prima che ci fosse l'approvazione. Sono scelte NON approvata_*: due coppie dicevano la stessa cosa e una sarebbe rimasta sempre vuota.
        // v127: i file di una richiesta di pubblicazione: «locandina» (v146: una sola, PDF, JPG o PNG), «allegato» (PDF, JPG o PNG), «immagine» (JPG o PNG) o «social» (v160: la
        // copertina JPEG 1080×1350 fatta dal portale); si cancellano con la richiesta
        'pubblicazioni_allegati' => "CREATE TABLE IF NOT EXISTS pubblicazioni_allegati (
            id INT AUTO_INCREMENT PRIMARY KEY, pubblicazione_id INT NOT NULL, tipo VARCHAR(10) NOT NULL DEFAULT 'allegato', nome_originale VARCHAR(255) NOT NULL DEFAULT '',
            percorso VARCHAR(255) NOT NULL DEFAULT '', dimensione INT NOT NULL DEFAULT 0, caricato_il DATETIME DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_pubblicazione (pubblicazione_id),
            CONSTRAINT fk_pubblicazioni_allegati FOREIGN KEY (pubblicazione_id) REFERENCES pubblicazioni (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v146: le liste di persone dell'approvazione, scelte dall'anagrafe di Ateneo (personale_ateneo): ruolo = approvatore | revisore | direttore | ufficio | conoscenza (v171: approvatore = i primi approvatori, dalla v179 informati all'invio,
        // con le voci di «A chi è rivolto» in destinatari, chi controlla, il Direttore; prima c'erano approvatore = chi decideva e inoltro = chi inoltrava, che la migrazione ha trasformato in direttore e
        // revisore). L'email NON si copia: si legge ogni volta dall'anagrafe. Il permesso di approvare vale per l'account con utenti.persona_id uguale a persona_id. Il nominativo è copiato solo per mostrarlo anche se la persona esce dall'anagrafe.
        'pubblicazioni_persone' => "CREATE TABLE IF NOT EXISTS pubblicazioni_persone (
            id INT AUTO_INCREMENT PRIMARY KEY, ruolo VARCHAR(12) NOT NULL, persona_id VARCHAR(80) NOT NULL, nominativo VARCHAR(200) NOT NULL DEFAULT '',
            aggiunta_il DATETIME DEFAULT CURRENT_TIMESTAMP, aggiunta_da INT DEFAULT NULL, destinatari VARCHAR(100) NOT NULL DEFAULT '',
            UNIQUE KEY uq_ruolo_persona (ruolo, persona_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v146: «Chi compila cosa» (src/Pubblicazioni/ColonneDiChi): quali colonne degli operatori della tabella di monitoraggio vede e compila ogni persona (chiave = chiave della colonna,
        // anche y_<n>). Righe VUOTE = tutti gli operatori vedono e compilano tutto, come prima; chi ha tutto il modulo Amministrazione vede sempre tutto.
        'pubblicazioni_colonne_utenti' => "CREATE TABLE IF NOT EXISTS pubblicazioni_colonne_utenti (
            chiave VARCHAR(40) NOT NULL, utente_id INT NOT NULL,
            PRIMARY KEY (chiave, utente_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v132: campi del form e colonne del file Excel personalizzati dall'amministratore (src/Pubblicazioni/ConfigurazioneCampi). Righe VUOTE = valori del codice
        // (ColonneMonitoraggio, ConfigurazioneCampi::CAMPI): la migrazione non copia niente, si salva solo quello che l'amministratore cambia (NULL = valore del codice) e
        // «Torna all'originale» cancella la riga. «ordine» = posizione dentro il passo (campi) o in tutto l'elenco (colonne), NULL = ordine di partenza.
        'pubblicazioni_campi' => "CREATE TABLE IF NOT EXISTS pubblicazioni_campi (
            chiave VARCHAR(40) NOT NULL PRIMARY KEY, etichetta VARCHAR(200) DEFAULT NULL, aiuto VARCHAR(500) DEFAULT NULL,
            obbligatorio TINYINT(1) DEFAULT NULL, visibile TINYINT(1) DEFAULT NULL, ordine SMALLINT DEFAULT NULL,
            tipo VARCHAR(20) DEFAULT NULL, opzioni TEXT DEFAULT NULL, passo TINYINT DEFAULT NULL, in_excel TINYINT(1) DEFAULT NULL, intestazione_excel VARCHAR(300) DEFAULT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'pubblicazioni_colonne' => "CREATE TABLE IF NOT EXISTS pubblicazioni_colonne (
            chiave VARCHAR(40) NOT NULL PRIMARY KEY, intestazione VARCHAR(300) DEFAULT NULL, a_cura_di VARCHAR(200) DEFAULT NULL, colore VARCHAR(7) DEFAULT NULL,
            tipo VARCHAR(10) DEFAULT NULL, visibile TINYINT(1) DEFAULT NULL, ordine SMALLINT DEFAULT NULL, dopo VARCHAR(40) DEFAULT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v138: Allegato A aggiornato da una scuola che ha già una convenzione valida (convenzione_online.php). Si AGGIUNGE all'Allegato A registrato, non lo sostituisce mai:
        // l'ufficio lo accetta o lo rifiuta con un motivo. attivita_json = le attività elencate (prenotazione, titolo, studenti, tutor); file in uploads/convenzioni/allegati/
        // (bloccata al web); si cancella con la convenzione del registro.
        'convenzioni_allegati' => "CREATE TABLE IF NOT EXISTS convenzioni_allegati (
            id INT AUTO_INCREMENT PRIMARY KEY, convenzione_id INT NOT NULL, file VARCHAR(255) NOT NULL DEFAULT '', attivita_json MEDIUMTEXT DEFAULT NULL,
            caricato_il DATETIME DEFAULT CURRENT_TIMESTAMP, caricato_da VARCHAR(255) NOT NULL DEFAULT '', stato VARCHAR(10) NOT NULL DEFAULT 'da_vedere',
            nota VARCHAR(500) NOT NULL DEFAULT '', protocollo VARCHAR(100) NOT NULL DEFAULT '', esaminato_il DATETIME DEFAULT NULL, esaminato_da VARCHAR(255) NOT NULL DEFAULT '',
            INDEX idx_convenzione (convenzione_id), INDEX idx_stato (stato)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v145: i docenti referenti di una scuola aggiunti o corretti dall'ufficio nella scheda «Scuole» del pannello FSL (una riga per istituto e indirizzo email).
        // Sono solo una rubrica: non danno nessun diritto sulla convenzione (il proprietario resta chi apre il link con l'email verificata) e non toccano le prenotazioni.
        'scuole_docenti' => "CREATE TABLE IF NOT EXISTS scuole_docenti (
            id INT AUTO_INCREMENT PRIMARY KEY, istituto_codice VARCHAR(10) NOT NULL, email VARCHAR(255) NOT NULL, nome VARCHAR(200) NOT NULL DEFAULT '',
            telefono VARCHAR(60) NOT NULL DEFAULT '', creato_da VARCHAR(255) NOT NULL DEFAULT '', creato_il DATETIME DEFAULT CURRENT_TIMESTAMP, modificato_il DATETIME DEFAULT NULL,
            UNIQUE KEY uq_istituto_email (istituto_codice, email)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v147: SOS aule (src/SosAule). Le aule con il codice del QR: «codice» è casuale e non cambia mai da solo (è stampato sui cartelli); «codici_vecchi» (JSON) tiene quelli
        // rigenerati, per riconoscere un cartello vecchio. risorsa_id è solo un collegamento facoltativo a una risorsa prenotabile: le due cose restano indipendenti.
        'sos_aule' => "CREATE TABLE IF NOT EXISTS sos_aule (
            id INT AUTO_INCREMENT PRIMARY KEY, nome VARCHAR(80) NOT NULL DEFAULT '', edificio VARCHAR(120) NOT NULL DEFAULT '', codice CHAR(8) NOT NULL,
            codici_vecchi TEXT DEFAULT NULL, risorsa_id INT DEFAULT NULL, note VARCHAR(500) NOT NULL DEFAULT '', attiva TINYINT(1) NOT NULL DEFAULT 1,
            ordine INT NOT NULL DEFAULT 0, creata_il DATETIME DEFAULT CURRENT_TIMESTAMP, creata_da INT DEFAULT NULL,
            UNIQUE KEY uq_codice (codice), INDEX idx_attiva (attiva, ordine)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v147: chi riceve le segnalazioni: ambito «aula» (con aula_id) o «riserva» (aula_id NULL). persona_id è quello di personale_ateneo; l'email NON si copia.
        // Con aula_id NULL l'UNIQUE non ferma i doppioni della riserva: li controlla PersoneSos.
        'sos_referenti' => "CREATE TABLE IF NOT EXISTS sos_referenti (
            id INT AUTO_INCREMENT PRIMARY KEY, ambito VARCHAR(10) NOT NULL DEFAULT 'aula', aula_id INT DEFAULT NULL, persona_id VARCHAR(80) NOT NULL,
            nominativo VARCHAR(200) NOT NULL DEFAULT '', aggiunto_il DATETIME DEFAULT CURRENT_TIMESTAMP, aggiunto_da INT DEFAULT NULL,
            UNIQUE KEY uq_ambito_aula_persona (ambito, aula_id, persona_id), INDEX idx_persona (persona_id), INDEX idx_aula (aula_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v147: gli studenti part-time, inseriti a mano: il permesso vale per l'account con l'email VERIFICATA uguale, attivo e dentro dal/al (NULL = senza limite).
        // v148: oppure per l'account con la stessa matricola da studente (salvata pulita: PersoneSos::matricolaPulita). Basta una tra email e matricola; quella che manca è NULL, mai ''
        'sos_studenti' => "CREATE TABLE IF NOT EXISTS sos_studenti (
            id INT AUTO_INCREMENT PRIMARY KEY, nome VARCHAR(100) NOT NULL DEFAULT '', cognome VARCHAR(100) NOT NULL DEFAULT '', email VARCHAR(150) DEFAULT NULL,
            matricola VARCHAR(50) DEFAULT NULL, dal DATE DEFAULT NULL, al DATE DEFAULT NULL, attivo TINYINT(1) NOT NULL DEFAULT 1, note VARCHAR(500) NOT NULL DEFAULT '',
            aggiunto_il DATETIME DEFAULT CURRENT_TIMESTAMP, aggiunto_da INT DEFAULT NULL,
            UNIQUE KEY uq_email (email), UNIQUE KEY uq_matricola (matricola)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v147: i tipi di problema e gli esiti «non risolto», modificabili dal pannello (righe di partenza: App\SosAule\VociDiPartenza). chiede_testo = con questa voce
        // («Altro») la descrizione, o la nota, è obbligatoria: così la regola resta anche se la voce viene rinominata. Una voce usata non si cancella, si spegne.
        'sos_tipi' => "CREATE TABLE IF NOT EXISTS sos_tipi (
            id INT AUTO_INCREMENT PRIMARY KEY, nome VARCHAR(120) NOT NULL, icona VARCHAR(50) NOT NULL DEFAULT 'fa-circle-question', aiuto VARCHAR(255) NOT NULL DEFAULT '',
            ordine INT NOT NULL DEFAULT 0, attivo TINYINT(1) NOT NULL DEFAULT 1, chiede_testo TINYINT(1) NOT NULL DEFAULT 0
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'sos_esiti' => "CREATE TABLE IF NOT EXISTS sos_esiti (
            id INT AUTO_INCREMENT PRIMARY KEY, nome VARCHAR(120) NOT NULL, icona VARCHAR(50) NOT NULL DEFAULT 'fa-circle-question', aiuto VARCHAR(255) NOT NULL DEFAULT '',
            ordine INT NOT NULL DEFAULT 0, attivo TINYINT(1) NOT NULL DEFAULT 1, chiede_testo TINYINT(1) NOT NULL DEFAULT 0
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v147: le segnalazioni (stati e passaggi: App\SosAule\Costanti). nome, cognome ed email di chi segnala si copiano all'invio; assegnata_a_studente = sos_studenti.id
        'sos_segnalazioni' => "CREATE TABLE IF NOT EXISTS sos_segnalazioni (
            id INT AUTO_INCREMENT PRIMARY KEY, codice VARCHAR(20) NOT NULL, aula_id INT NOT NULL, tipo_id INT NOT NULL, urgenza VARCHAR(10) NOT NULL DEFAULT 'aiuto',
            descrizione VARCHAR(500) NOT NULL DEFAULT '', telefono VARCHAR(30) NOT NULL DEFAULT '', insegnamento_id INT DEFAULT NULL, campi_extra_json TEXT DEFAULT NULL,
            foto VARCHAR(255) DEFAULT NULL, utente_id INT NOT NULL, nome VARCHAR(100) NOT NULL DEFAULT '', cognome VARCHAR(100) NOT NULL DEFAULT '', email VARCHAR(255) NOT NULL DEFAULT '',
            stato VARCHAR(20) NOT NULL DEFAULT 'inviata', inviata_il DATETIME NOT NULL, presa_il DATETIME DEFAULT NULL, presa_da INT DEFAULT NULL,
            assegnata_a_studente INT DEFAULT NULL, assegnata_il DATETIME DEFAULT NULL, chiusa_il DATETIME DEFAULT NULL, chiusa_da INT DEFAULT NULL,
            esito_id INT DEFAULT NULL, esito_nota VARCHAR(500) NOT NULL DEFAULT '', inoltrata_a VARCHAR(500) NOT NULL DEFAULT '',
            promemoria_il DATETIME DEFAULT NULL, riaperta_il DATETIME DEFAULT NULL,
            UNIQUE KEY uq_codice (codice), INDEX idx_stato_aula (stato, aula_id), INDEX idx_utente (utente_id), INDEX idx_studente (assegnata_a_studente, stato), INDEX idx_inviata (inviata_il)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v147: la storia di ogni segnalazione. Una nota aggiunta (non è un passaggio) ha da_stato e a_stato vuoti. studente_id (sos_studenti.id) c'è quando
        // agisce lo studente; minuti sono quelli dell'intervento chiuso con quella riga: con due interventi restano tutti e due
        'sos_cronologia' => "CREATE TABLE IF NOT EXISTS sos_cronologia (
            id INT AUTO_INCREMENT PRIMARY KEY, segnalazione_id INT NOT NULL, quando DATETIME NOT NULL, utente_id INT DEFAULT NULL, chi VARCHAR(250) NOT NULL DEFAULT '',
            da_stato VARCHAR(20) NOT NULL DEFAULT '', a_stato VARCHAR(20) NOT NULL DEFAULT '', nota VARCHAR(1000) NOT NULL DEFAULT '',
            studente_id INT DEFAULT NULL, minuti SMALLINT DEFAULT NULL,
            INDEX idx_segnalazione (segnalazione_id, id),
            CONSTRAINT fk_sos_cronologia FOREIGN KEY (segnalazione_id) REFERENCES sos_segnalazioni (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v150: firma remota U-Sign (App\Firme\FirmaRemota): un processo di firma su U-Sign per ogni «Firma con U-Sign» e i suoi documenti. Il token è un segreto
        // (con il token si scaricano i file senza password): mai in pagine, log, registro o messaggi. file_id = identificativo di U-Sign, con cui si abbina il PDF firmato;
        // percorso_copia = il PDF firmato che non si è potuto registrare, in uploads/firma_remota/ (chiusa al web)
        'firma_remota_processi' => "CREATE TABLE IF NOT EXISTS firma_remota_processi (
            id INT AUTO_INCREMENT PRIMARY KEY, token VARCHAR(255) NOT NULL, utente_id INT NOT NULL,
            stato ENUM('aperto','in_raccolta','firmato','rifiutato','chiuso','annullato','errore') NOT NULL DEFAULT 'aperto',
            stato_usign VARCHAR(40) NOT NULL DEFAULT '', motivo_rifiuto VARCHAR(1000) NOT NULL DEFAULT '', link VARCHAR(500) NOT NULL DEFAULT '',
            ultimo_errore VARCHAR(500) NOT NULL DEFAULT '', tentativi INT NOT NULL DEFAULT 0, creato_il DATETIME DEFAULT CURRENT_TIMESTAMP,
            aggiornato_il DATETIME DEFAULT NULL, chiuso_il DATETIME DEFAULT NULL, modo ENUM('pagina','qui') NOT NULL DEFAULT 'pagina',
            UNIQUE KEY uq_token (token), INDEX idx_stato (stato, aggiornato_il), INDEX idx_utente (utente_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        'firma_remota_file' => "CREATE TABLE IF NOT EXISTS firma_remota_file (
            id INT AUTO_INCREMENT PRIMARY KEY, processo_id INT NOT NULL, file_id VARCHAR(64) NOT NULL, tipo VARCHAR(40) NOT NULL, documento_id INT NOT NULL,
            nome_file VARCHAR(255) NOT NULL DEFAULT '', titolo VARCHAR(255) NOT NULL DEFAULT '', esito ENUM('attesa','registrato','scartato','errore') NOT NULL DEFAULT 'attesa',
            messaggio VARCHAR(500) NOT NULL DEFAULT '', percorso_copia VARCHAR(255) DEFAULT NULL, registrato_il DATETIME DEFAULT NULL,
            UNIQUE KEY uq_processo_file (processo_id, file_id), INDEX idx_documento (tipo, documento_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        // v150: chi ha un certificato di firma remota valido secondo U-Sign: la risposta vale 24 ore (niente chiamata a ogni pagina)
        'firma_remota_utenti' => "CREATE TABLE IF NOT EXISTS firma_remota_utenti (
            utente_id INT NOT NULL PRIMARY KEY, puo_firmare TINYINT(1) NOT NULL DEFAULT 0, controllato_il DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    ];
    }

    /**
     * 2. Colonne: 'tabella' => ['colonna' => ALTER] oppure ['colonna' => [ALTER, SQL da eseguire subito dopo averla creata]].
     *
     * @return array<string, array<string, string|array{0: string, 1: string}>>
     */
    public static function colonne(): array
    {
    return [
        // v157: dove si firma: «pagina» = sul sito di U-Sign (come prima), «qui» = dentro il portale con l'SDK di Cineca (processo sincrono, non assegnato)
        'firma_remota_processi' => [
            'modo' => "ADD COLUMN modo ENUM('pagina','qui') NOT NULL DEFAULT 'pagina'",
        ],
        // v151: il titolo del documento in firma con U-Sign, per mostrarlo alla persona anche quando non è più tra quelli da firmare
        'firma_remota_file' => [
            'titolo' => "ADD COLUMN titolo VARCHAR(255) NOT NULL DEFAULT '' AFTER nome_file",
        ],
        // v148: studenti di SOS aule riconosciuti anche dalla matricola; l'email diventa facoltativa. Un ALTER solo: se non riesce si riprova tutto alla richiesta dopo
        'sos_studenti' => [
            'matricola' => 'ADD COLUMN matricola VARCHAR(50) DEFAULT NULL, ADD UNIQUE KEY uq_matricola (matricola), MODIFY email VARCHAR(150) DEFAULT NULL',
        ],
        // v126: MyForms, compiti automatici del cron (App\Forms\CronForms). chiusura_avvisata_il = quando il form si è chiuso da solo (una volta sola per form);
        // conserva_avvisata_il = quando il proprietario è stato avvisato della cancellazione delle risposte vecchie; conserva_fino_al = le risposte inviate prima
        // di questo momento erano incluse nell'avviso: solo quelle si possono cancellare, e non prima di 7 giorni dall'avviso
        'forms' => [
            'chiusura_avvisata_il' => 'ADD COLUMN chiusura_avvisata_il DATETIME DEFAULT NULL',
            'conserva_avvisata_il' => 'ADD COLUMN conserva_avvisata_il DATETIME DEFAULT NULL',
            'conserva_fino_al' => 'ADD COLUMN conserva_fino_al DATETIME DEFAULT NULL',
        ],
        // v106: docenti e ricercatori coinvolti in un laboratorio interno (nomi «Nome Cognome» separati da punto e virgola, senza il responsabile)
        'tirocini_laboratori' => [
            'docenti' => "ADD COLUMN docenti VARCHAR(1500) NOT NULL DEFAULT ''",
        ],
        // v91: a chi si rivolge una domanda frequente (pubblici separati da virgola: studenti, scuole, aziende, docenti; vuoto = tutti)
        'didacticus_voci' => [
            'pubblico' => ["ADD COLUMN pubblico VARCHAR(100) NOT NULL DEFAULT 'studenti'", "UPDATE didacticus_voci SET pubblico = 'scuole' WHERE titolo LIKE '%FSL%' OR titolo LIKE '%scuol%' OR titolo LIKE '%Formazione Scuola%'"],
        ],
        // v89: le chat nascono con Didacticus (stato «bot»): quando passano a un operatore, se si sono risolte da sole, quante risposte di fila sono andate a vuoto
        'assistenza_conversazioni' => [
            'passata_il'      => "ADD COLUMN passata_il DATETIME DEFAULT NULL",
            'risolta_da_bot'  => "ADD COLUMN risolta_da_bot TINYINT(1) NOT NULL DEFAULT 0",
            'bot_mancate'     => "ADD COLUMN bot_mancate SMALLINT NOT NULL DEFAULT 0",
            // v103: l'ufficio collegato a Didacticus a cui la chat è stata passata (vuoto = Assistenza)
            'ufficio_id'      => "ADD COLUMN ufficio_id INT DEFAULT NULL",
        ],
        // v103: un ufficio si collega a Didacticus (riceve le chat passate dall'assistente) e dichiara gli argomenti di cui si occupa (elenco separato da virgole)
        'uffici' => [
            'didacticus'           => "ADD COLUMN didacticus TINYINT(1) NOT NULL DEFAULT 0",
            'didacticus_argomenti' => "ADD COLUMN didacticus_argomenti VARCHAR(255) NOT NULL DEFAULT ''",
        ],
        // v89: le risposte di Didacticus portano link, allegati e suggerimenti (JSON)
        'assistenza_messaggi' => [
            'extra' => "ADD COLUMN extra TEXT DEFAULT NULL",
        ],
        'turni' => [
            'nome_turno' => "ADD COLUMN nome_turno VARCHAR(150) DEFAULT NULL AFTER evento_id, MODIFY data_turno DATE NULL DEFAULT NULL, MODIFY orario_inizio TIME NULL DEFAULT NULL, MODIFY orario_fine TIME NULL DEFAULT NULL",
            'token_checkin' => "ADD COLUMN token_checkin VARCHAR(64) DEFAULT NULL",
            // v15: partecipanti per iscrizione della singola edizione di un progetto (NULL = limiti generali del progetto)
            'min_partecipanti' => "ADD COLUMN min_partecipanti INT DEFAULT NULL",
            'max_partecipanti' => "ADD COLUMN max_partecipanti INT DEFAULT NULL",
            // v17: oltre questa data/ora chi ha prenotato non può più annullare né cambiare turno (NULL = sempre)
            'annullabile_fino' => "ADD COLUMN annullabile_fino DATETIME DEFAULT NULL",
            // v33: aula (risorsa di Prenotazioni e risorse) occupata dal turno: lo slot viene prenotato in automatico
            'risorsa_id' => "ADD COLUMN risorsa_id INT DEFAULT NULL",
        ],
        'risorse' => [
            // v33: colore della riga nella vista a calendario; docente dello sportello di ricevimento (anagrafe di Ateneo)
            'colore'     => "ADD COLUMN colore VARCHAR(7) DEFAULT NULL",
            'persona_id' => "ADD COLUMN persona_id VARCHAR(80) DEFAULT NULL, ADD INDEX idx_persona (persona_id)",
            // v35: sportello di un ufficio (es. 'didattica'): lo gestiscono gli operatori dell'ufficio
            'ufficio'    => "ADD COLUMN ufficio VARCHAR(20) NOT NULL DEFAULT ''",
            // v60: campi personalizzati del modulo di prenotazione (stesso formato dei moduli della didattica)
            'campi_json' => "ADD COLUMN campi_json MEDIUMTEXT DEFAULT NULL",
            // v61: diario di bordo (da compilare dopo l'uso), opzione «blocca le nuove prenotazioni a chi non l'ha compilato» e campi del diario (JSON)
            'diario_attivo'  => "ADD COLUMN diario_attivo TINYINT(1) NOT NULL DEFAULT 0",
            'diario_blocca'  => "ADD COLUMN diario_blocca TINYINT(1) NOT NULL DEFAULT 0",
            'diario_json'    => "ADD COLUMN diario_json MEDIUMTEXT DEFAULT NULL",
            // v163: come si prenota: 'orario' (a slot, come sempre) oppure 'richiesta' (laboratorio a campioni: si invia una richiesta, richieste_risorse); v164: anche 'periodo' (un mezzo si prenota «dal… al…» su più giorni). Lo sceglie solo il pannello
            'modalita'       => "ADD COLUMN modalita VARCHAR(10) NOT NULL DEFAULT 'orario'",
            // v167: il modulo di una risorsa a orario chiede anche il numero di campioni (obbligatorio, almeno 1; le richieste a campioni lo chiedono sempre)
            'chiede_campioni' => "ADD COLUMN chiede_campioni TINYINT(1) NOT NULL DEFAULT 0",
            // v170: interruttore «Ritiro e riconsegna» del mezzo (chi prenota segna quando lo prende e quando lo riporta, con i km). Indipendente dal diario di bordo
            // (diario_attivo, che ora vale sempre come obbligatorio: diario_blocca resta ma non si legge più). Acceso per i mezzi «dal… al…» di prima, che il ritiro
            // l'avevano già (nessuno perde niente); un mezzo nuovo (tipo «Auto o mezzo») nasce con diario e ritiro accesi (RisorsaRepository::crea)
            'ritiro_riconsegna' => ["ADD COLUMN ritiro_riconsegna TINYINT(1) NOT NULL DEFAULT 0", "UPDATE risorse SET ritiro_riconsegna = 1 WHERE modalita = 'periodo'"],
        ],
        'risorse_chiusure' => [
            // v162: indisponibilità a ore. Vuote = tutto il giorno (come le chiusure di prima); con le ore, per ogni giorno da «dal» a «al» la risorsa è chiusa dalle … alle …
            'dalle'     => "ADD COLUMN dalle TIME DEFAULT NULL",
            'alle'      => "ADD COLUMN alle TIME DEFAULT NULL",
            // v162: chi ha inserito l'indisponibilità (nome e cognome; vuoto per quelle di prima)
            'creata_da' => "ADD COLUMN creata_da VARCHAR(200) NOT NULL DEFAULT ''",
        ],
        'pratiche' => [
            // v35: seduta del Consiglio a cui va la pratica, testo della delibera per il verbale, campi compilati dall'ufficio
            'seduta_id'    => "ADD COLUMN seduta_id INT DEFAULT NULL, ADD INDEX idx_seduta (seduta_id)",
            // v55: punto dell'ordine del giorno sotto cui la pratica compare nel verbale (vuoto = il primo punto «pratiche»)
            'punto_id'     => "ADD COLUMN punto_id INT DEFAULT NULL",
            'delibera'     => "ADD COLUMN delibera TEXT DEFAULT NULL",
            'ufficio_json' => "ADD COLUMN ufficio_json MEDIUMTEXT DEFAULT NULL",
            // v114: la convenzione di tesi che lo studente ha chiesto per l'azienda scelta nella pratica («Invita l'azienda»)
            'convenzione_tesi_id' => "ADD COLUMN convenzione_tesi_id INT DEFAULT NULL",
            // v36: chi ha in carico la pratica, passo dell'iter, integrazione richiesta allo studente (documenti o autodichiarazione)
            'assegnata_a'   => "ADD COLUMN assegnata_a INT DEFAULT NULL, ADD INDEX idx_assegnata (assegnata_a)",
            'passo'         => "ADD COLUMN passo TINYINT NOT NULL DEFAULT 0",
            'richiesta_json' => "ADD COLUMN richiesta_json TEXT DEFAULT NULL",
            // v37: numero e data di protocollo; ultimo promemoria inviato per la pratica ferma
            'protocollo'      => "ADD COLUMN protocollo VARCHAR(100) NOT NULL DEFAULT ''",
            'protocollo_data' => "ADD COLUMN protocollo_data DATE DEFAULT NULL",
            'promemoria_il'   => "ADD COLUMN promemoria_il DATETIME DEFAULT NULL",
            // v38: decisioni prese in seduta (convalide degli esami, inserimento nel piano di studi) ed esito in seduta
            'decisioni_json'  => "ADD COLUMN decisioni_json MEDIUMTEXT DEFAULT NULL",
            'esito_seduta'    => "ADD COLUMN esito_seduta VARCHAR(20) NOT NULL DEFAULT ''",
            // v42: ufficio che ha la pratica (anche senza una persona), ufficio del corso e segreteria studenti a cui è andata,
            // domanda in PDF/A generata all'invio (con l'impronta), indirizzo e modo dell'accesso di chi l'ha inviata
            'ufficio_id'           => "ADD COLUMN ufficio_id INT DEFAULT NULL, ADD INDEX idx_ufficio (ufficio_id)",
            'cdl_id'               => "ADD COLUMN cdl_id INT DEFAULT NULL",
            'segreteria_id'        => "ADD COLUMN segreteria_id INT DEFAULT NULL",
            'inviata_segreteria_il' => "ADD COLUMN inviata_segreteria_il DATETIME DEFAULT NULL",
            'domanda_pdf'          => "ADD COLUMN domanda_pdf VARCHAR(255) DEFAULT NULL",
            'domanda_sha'          => "ADD COLUMN domanda_sha CHAR(64) DEFAULT NULL",
            'ip_invio'             => "ADD COLUMN ip_invio VARCHAR(45) DEFAULT ''",
            'accesso_json'         => "ADD COLUMN accesso_json TEXT DEFAULT NULL",
            // v43: marca da bollo verificata da chi protocolla (moduli che la richiedono): quando e da chi
            'bollo_il'             => "ADD COLUMN bollo_il DATETIME DEFAULT NULL",
            'bollo_da'             => "ADD COLUMN bollo_da VARCHAR(200) DEFAULT ''",
            // v63: marche da bollo caricate in Esse3 dalla segreteria (passo «attesa del pagamento»): quando lo studente è stato avvisato e da chi
            'marche_il'            => "ADD COLUMN marche_il DATETIME DEFAULT NULL",
            'marche_da'            => "ADD COLUMN marche_da VARCHAR(200) DEFAULT ''",
        ],
        'archivio_organi' => [
            // v78: tipo scritto a mano da chi gestisce (oltre a quelli predefiniti)
            'tipo_nome' => "ADD COLUMN tipo_nome VARCHAR(100) NOT NULL DEFAULT ''",
        ],
        'didattica_consigli' => [
            // v77: cartella dei verbali del consiglio dentro uploads/verbali/archivio/ (per esempio «Biologia»): i PDF lì dentro si leggono in automatico
            'cartella_archivio' => "ADD COLUMN cartella_archivio VARCHAR(300) NOT NULL DEFAULT ''",
        ],
        'didattica_uffici' => [
            // v42: tipo dell'ufficio nel flusso delle pratiche (protocollo, ufficio di un corso di studio, segreteria studenti)
            // e consiglio dei corsi seguiti (le pratiche di quei corsi arrivano a quell'ufficio dopo il protocollo)
            'tipo'         => "ADD COLUMN tipo VARCHAR(20) NOT NULL DEFAULT ''",
            'consiglio_id' => "ADD COLUMN consiglio_id INT DEFAULT NULL",
        ],
        'didattica_sedute' => [
            // v38: consiglio (organo) della seduta, con i suoi componenti e i referenti
            'consiglio_id' => "ADD COLUMN consiglio_id INT DEFAULT NULL, ADD INDEX idx_consiglio (consiglio_id)",
            // v39: convocazione per email (testo personalizzato), verbale firmato in PAdES da segretario e coordinatore
            'convocazione_oggetto'  => "ADD COLUMN convocazione_oggetto VARCHAR(255) DEFAULT ''",
            'convocazione_testo'    => "ADD COLUMN convocazione_testo TEXT DEFAULT NULL",
            'convocazione_il'       => "ADD COLUMN convocazione_il DATETIME DEFAULT NULL",
            'segretario_email'      => "ADD COLUMN segretario_email VARCHAR(150) DEFAULT ''",
            'coordinatore_email'    => "ADD COLUMN coordinatore_email VARCHAR(150) DEFAULT ''",
            'verbale_pdf'           => "ADD COLUMN verbale_pdf VARCHAR(255) DEFAULT NULL",
            'verbale_stato'         => "ADD COLUMN verbale_stato VARCHAR(20) NOT NULL DEFAULT ''",
            'verbale_token'         => "ADD COLUMN verbale_token VARCHAR(40) DEFAULT NULL",
            'verbale_inviato_il'    => "ADD COLUMN verbale_inviato_il DATETIME DEFAULT NULL",
            'verbale_firmato_il'    => "ADD COLUMN verbale_firmato_il DATETIME DEFAULT NULL",
            'verbale_sollecito_il'  => "ADD COLUMN verbale_sollecito_il DATETIME DEFAULT NULL",
            'verbale_solleciti'     => "ADD COLUMN verbale_solleciti TINYINT NOT NULL DEFAULT 0",
            // v55: numero del verbale (nell'intestazione del Word)
            'numero_verbale'        => "ADD COLUMN numero_verbale VARCHAR(10) NOT NULL DEFAULT ''",
            // v56: archivio dei verbali: sedute del portale o verbali vecchi importati (PDF), testo del PDF per la ricerca, impronta del file (niente doppioni)
            'origine'               => "ADD COLUMN origine VARCHAR(10) NOT NULL DEFAULT 'portale', ADD INDEX idx_origine (origine)",
            'testo_ricerca'         => "ADD COLUMN testo_ricerca MEDIUMTEXT DEFAULT NULL",
            'file_hash'             => "ADD COLUMN file_hash VARCHAR(40) DEFAULT NULL, ADD INDEX idx_hash (file_hash)",
            'nome_originale'        => "ADD COLUMN nome_originale VARCHAR(255) NOT NULL DEFAULT ''",
            // v57: verbale visibile nella pagina pubblica con password (solo firmato o importato); eventuale versione con omissis al posto del PDF firmato
            'pubblicabile'          => "ADD COLUMN pubblicabile TINYINT(1) NOT NULL DEFAULT 0",
            'verbale_pubblico_pdf'  => "ADD COLUMN verbale_pubblico_pdf VARCHAR(255) DEFAULT NULL",
            'pubblicato_il'         => "ADD COLUMN pubblicato_il DATETIME DEFAULT NULL",
            'pubblicato_da'         => "ADD COLUMN pubblicato_da VARCHAR(150) NOT NULL DEFAULT ''",
            // v77: verbali letti dalla cartella dell'archivio sul NAS (il file non si copia: si legge dov'è) e organi diversi dal consiglio
            'organo_id'             => "ADD COLUMN organo_id INT DEFAULT NULL, ADD INDEX idx_organo_id (organo_id)",
            'da_cartella'           => "ADD COLUMN da_cartella TINYINT(1) NOT NULL DEFAULT 0",
            'cartella_firma'        => "ADD COLUMN cartella_firma VARCHAR(40) NOT NULL DEFAULT ''",
            // v79: allegati del verbale (file nella cartella del verbale: Excel, Word, PDF…), elenco JSON [{p: percorso, n: nome, d: dimensione}]
            'allegati_json'         => "ADD COLUMN allegati_json TEXT DEFAULT NULL",
        ],
        'tutorato_registro' => [
            // v156: la riga della lettera (tutorato_insegnamenti.id) a cui si riferisce l'attività; NULL = la prima riga della lettera (tutte le righe di prima)
            'insegnamento_riga_id' => "ADD COLUMN insegnamento_riga_id INT DEFAULT NULL",
        ],
        'tutorato_bandi' => [
            // v81: iter delle lettere del bando: «portale» (tutto nel portale, con i pagamenti) o «uniticket» (presa di servizio verificata su Uniticket, due file da allegare lì)
            'iter'                     => "ADD COLUMN iter VARCHAR(12) NOT NULL DEFAULT 'portale'",
            // v53: ufficio di Ateneo che paga i tutor di questo bando e i tre decreti in PDF (bando, commissione, approvazione atti)
            'ufficio_ateneo_id'        => "ADD COLUMN ufficio_ateneo_id INT DEFAULT NULL",
            'decreto_bando_file'       => "ADD COLUMN decreto_bando_file VARCHAR(255) DEFAULT NULL",
            'decreto_commissione_file' => "ADD COLUMN decreto_commissione_file VARCHAR(255) DEFAULT NULL",
            'decreto_atti'             => "ADD COLUMN decreto_atti VARCHAR(100) NOT NULL DEFAULT ''",
            'decreto_atti_data'        => "ADD COLUMN decreto_atti_data DATE DEFAULT NULL",
            'decreto_atti_file'        => "ADD COLUMN decreto_atti_file VARCHAR(255) DEFAULT NULL",
        ],
        'tutorato_incarichi' => [
            // v81: iter della lettera (eredita quello del bando), presa di servizio su Uniticket verificata dall'ufficio e dichiarazione individuale (SCAFIS) firmata con i dati SPID/CIE
            'iter'                   => "ADD COLUMN iter VARCHAR(12) NOT NULL DEFAULT 'portale'",
            'presa_servizio_il'      => "ADD COLUMN presa_servizio_il DATETIME DEFAULT NULL",
            'presa_servizio_da'      => "ADD COLUMN presa_servizio_da VARCHAR(150) NOT NULL DEFAULT ''",
            'scafis_pdf'             => "ADD COLUMN scafis_pdf VARCHAR(255) DEFAULT NULL",
            // v123: copia della lettera firmata con la segnatura di protocollo (l'originale firmato è quello spedito a Titulus e resta com'è)
            'file_segnato'           => "ADD COLUMN file_segnato VARCHAR(255) DEFAULT NULL",
            // v155: iter «approva e firma» in Titulus dopo la firma del docente: quando è partito, il rifiuto che ha fatto passare al Direttore nel portale,
            // il motivo della respinta, perché non è partito da solo e il numero di repertorio
            'iter_il'                => "ADD COLUMN iter_il DATETIME DEFAULT NULL",
            'iter_riserva'           => "ADD COLUMN iter_riserva VARCHAR(500) NOT NULL DEFAULT ''",
            'iter_respinto'          => "ADD COLUMN iter_respinto VARCHAR(500) NOT NULL DEFAULT ''",
            'iter_motivo'            => "ADD COLUMN iter_motivo VARCHAR(500) NOT NULL DEFAULT ''",
            'repertorio'             => "ADD COLUMN repertorio VARCHAR(60) NOT NULL DEFAULT ''",
            // v53: UNILAV (PDF) con le ore a cui si riferisce, compenso ricalcolato sulle ore approvate, validazione del referente e pagamento
            // (pagamento_stato: '' | in_ufficio | rimandata | pagata)
            'unilav_file'            => "ADD COLUMN unilav_file VARCHAR(255) DEFAULT NULL",
            'unilav_il'              => "ADD COLUMN unilav_il DATETIME DEFAULT NULL",
            'unilav_ore'             => "ADD COLUMN unilav_ore DECIMAL(6,1) DEFAULT NULL",
            'compenso_finale'        => "ADD COLUMN compenso_finale DECIMAL(10,2) DEFAULT NULL",
            'fine_validata_il'       => "ADD COLUMN fine_validata_il DATETIME DEFAULT NULL",
            'fine_validata_da'       => "ADD COLUMN fine_validata_da VARCHAR(255) NOT NULL DEFAULT ''",
            'pagamento_stato'        => "ADD COLUMN pagamento_stato VARCHAR(12) NOT NULL DEFAULT ''",
            'pagamento_passato_il'   => "ADD COLUMN pagamento_passato_il DATETIME DEFAULT NULL",
            'pagamento_passato_da'   => "ADD COLUMN pagamento_passato_da VARCHAR(255) NOT NULL DEFAULT ''",
            'pagamento_nota'         => "ADD COLUMN pagamento_nota VARCHAR(500) NOT NULL DEFAULT ''",
            'pagamento_data'         => "ADD COLUMN pagamento_data DATE DEFAULT NULL",
            'pagamento_riferimento'  => "ADD COLUMN pagamento_riferimento VARCHAR(100) NOT NULL DEFAULT ''",
            'pagato_il'              => "ADD COLUMN pagato_il DATETIME DEFAULT NULL",
            'pagato_da'              => "ADD COLUMN pagato_da VARCHAR(255) NOT NULL DEFAULT ''",
            // v54: insegnamento dell'anagrafe di Ateneo (id e codice) e ambito disciplinare, dall'import della graduatoria (decreto di approvazione atti)
            'insegnamento_id'        => "ADD COLUMN insegnamento_id INT DEFAULT NULL",
            'insegnamento_codice'    => "ADD COLUMN insegnamento_codice VARCHAR(30) NOT NULL DEFAULT ''",
            'ambito'                 => "ADD COLUMN ambito VARCHAR(150) NOT NULL DEFAULT ''",
            // v39: dati della dichiarazione di fine attività (insegnamento e corso del docente), periodo per i promemoria,
            // fine attività (richiesta del tutor, PDF da firmare dal docente, firma, protocollo) e solleciti
            'insegnamento_docente' => "ADD COLUMN insegnamento_docente VARCHAR(255) DEFAULT ''",
            'corso_laurea'         => "ADD COLUMN corso_laurea VARCHAR(255) DEFAULT ''",
            'data_inizio'          => "ADD COLUMN data_inizio DATE DEFAULT NULL",
            'data_fine'            => "ADD COLUMN data_fine DATE DEFAULT NULL",
            'fine_stato'           => "ADD COLUMN fine_stato VARCHAR(20) NOT NULL DEFAULT ''",
            'fine_pdf'             => "ADD COLUMN fine_pdf VARCHAR(255) DEFAULT NULL",
            'token_fine'           => "ADD COLUMN token_fine VARCHAR(40) DEFAULT NULL",
            'fine_richiesta_il'    => "ADD COLUMN fine_richiesta_il DATETIME DEFAULT NULL",
            'fine_firmata_il'      => "ADD COLUMN fine_firmata_il DATETIME DEFAULT NULL",
            'fine_protocollo'      => "ADD COLUMN fine_protocollo VARCHAR(100) NOT NULL DEFAULT ''",
            'ore_approvate'        => "ADD COLUMN ore_approvate DECIMAL(6,1) DEFAULT NULL",
            'sollecito_il'         => "ADD COLUMN sollecito_il DATETIME DEFAULT NULL",
            'solleciti'            => "ADD COLUMN solleciti TINYINT NOT NULL DEFAULT 0",
            'promemoria_tutor_il'  => "ADD COLUMN promemoria_tutor_il DATETIME DEFAULT NULL",
            'promemoria_docente_il' => "ADD COLUMN promemoria_docente_il DATETIME DEFAULT NULL",
            'anonimizzata'         => "ADD COLUMN anonimizzata TINYINT(1) NOT NULL DEFAULT 0",
            'docente_titolo'       => "ADD COLUMN docente_titolo VARCHAR(10) NOT NULL DEFAULT 'Prof.'",
        ],
        'insegnamenti' => [
            // v38: crediti dell'insegnamento (proposti nelle convalide in seduta)
            'cfu' => "ADD COLUMN cfu DECIMAL(5,1) DEFAULT NULL",
            // v118: archivio di tutto l'Ateneo: dipartimento del corso, integrato di cui l'insegnamento è modulo (padre_id esiste già),
            // link (pagina web del docente/insegnamento) e quando sono stati scaricati CFU e link (dettaglio dell'attività)
            'dipartimento' => "ADD COLUMN dipartimento VARCHAR(255) DEFAULT ''",
            'padre_nome'   => "ADD COLUMN padre_nome VARCHAR(255) DEFAULT ''",
            'link'         => "ADD COLUMN link VARCHAR(500) DEFAULT ''",
            'dettaglio_il' => "ADD COLUMN dettaglio_il DATETIME DEFAULT NULL",
            // v119: riga dell'insegnamento integrato (id = quello del padre nelle API) di cui gli altri insegnamenti sono moduli (padre_id)
            'e_integrato'  => "ADD COLUMN e_integrato TINYINT(1) NOT NULL DEFAULT 0",
        ],
        'ateneo_insegnamenti' => [
            // v118: come l'archivio, per scegliere l'integrato (padre_*), mostrare il link e sapere quando sono stati scaricati i CFU
            'padre_id'   => "ADD COLUMN padre_id INT DEFAULT NULL",
            'padre_nome' => "ADD COLUMN padre_nome VARCHAR(255) DEFAULT ''",
            'link'       => "ADD COLUMN link VARCHAR(500) DEFAULT ''",
            'dettaglio_il' => "ADD COLUMN dettaglio_il DATETIME DEFAULT NULL",
        ],
        'convenzioni_compilate' => [
            // v85: conversazione con la scuola archiviata dalla casella dei messaggi (torna da sola se la scuola riscrive)
            'msg_archiviata_il' => "ADD COLUMN msg_archiviata_il DATETIME DEFAULT NULL",
            // v37: protocollo della convenzione compilata online, riportato nei documenti
            'protocollo'      => "ADD COLUMN protocollo VARCHAR(100) NOT NULL DEFAULT ''",
            'protocollo_data' => "ADD COLUMN protocollo_data DATE DEFAULT NULL",
            // v49: convenzione firmata in PAdES caricata dalla scuola (file in cartella bloccata al web), chi ha firmato e a che punto è l'iter
            // ('' = non ancora caricata, 'caricata_scuola' = in attesa dell'ufficio)
            'file_firmato'   => "ADD COLUMN file_firmato VARCHAR(255) DEFAULT NULL",
            'firmatario'     => "ADD COLUMN firmatario VARCHAR(255) NOT NULL DEFAULT ''",
            'firmata_il'     => "ADD COLUMN firmata_il DATETIME DEFAULT NULL",
            'stato_iter'     => "ADD COLUMN stato_iter VARCHAR(20) NOT NULL DEFAULT ''",
            // v50: iter dopo il caricamento: presa in carico dell'ufficio, rifiuto con motivo, convenzione protocollata e registrata (convenzione_id)
            // stato_iter: '' | caricata_scuola | in_carico | rifiutata | protocollata
            'in_carico_il'   => "ADD COLUMN in_carico_il DATETIME DEFAULT NULL",
            'in_carico_da'   => "ADD COLUMN in_carico_da VARCHAR(255) NOT NULL DEFAULT ''",
            'nota_ufficio'   => "ADD COLUMN nota_ufficio VARCHAR(500) NOT NULL DEFAULT ''",
            'convenzione_id' => "ADD COLUMN convenzione_id INT DEFAULT NULL",
            'protocollata_il' => "ADD COLUMN protocollata_il DATETIME DEFAULT NULL",
            // v51: firma del Direttore: link personale, quando è stata mandata, PDF firmato (cartella delle convenzioni) e chi ha firmato
            // stato_iter ora anche: da_firmare (dal Direttore) | firmata_direttore (da protocollare)
            'token_direttore'      => "ADD COLUMN token_direttore VARCHAR(40) DEFAULT NULL",
            'da_firmare_il'        => "ADD COLUMN da_firmare_il DATETIME DEFAULT NULL",
            'file_definitivo'      => "ADD COLUMN file_definitivo VARCHAR(255) DEFAULT NULL",
            'firmata_direttore_il' => "ADD COLUMN firmata_direttore_il DATETIME DEFAULT NULL",
            'firmatario_direttore' => "ADD COLUMN firmatario_direttore VARCHAR(255) NOT NULL DEFAULT ''",
            // v52: Allegato A caricato dalla scuola insieme alla convenzione e protocollo in entrata (registrato dall'ufficio senza ricaricare il file)
            'file_allegato_scuola'     => "ADD COLUMN file_allegato_scuola VARCHAR(255) DEFAULT NULL",
            'protocollo_ingresso'      => "ADD COLUMN protocollo_ingresso VARCHAR(80) NOT NULL DEFAULT ''",
            'protocollo_ingresso_data' => "ADD COLUMN protocollo_ingresso_data DATE DEFAULT NULL",
            // v136: avvisi per l'ufficio sul PDF firmato: avviso_firma_ingresso = quello della scuola, avviso_firma = quello del Direttore ('' = nessun avviso)
            'avviso_firma_ingresso' => "ADD COLUMN avviso_firma_ingresso VARCHAR(500) NOT NULL DEFAULT ''",
            'avviso_firma'          => "ADD COLUMN avviso_firma VARCHAR(500) NOT NULL DEFAULT ''",
            // v138: una compilazione «in corso» per istituto. unita_in = la compilazione in cui questa è stata unita (stato_iter 'unita'; niente si cancella);
            // attivita_in_attesa = attività segnalate da un'altra email (JSON [{pr, studenti, tutor, il}]): restano fuori dai documenti finché la scuola o l'ufficio non le conferma
            'unita_in'              => "ADD COLUMN unita_in INT DEFAULT NULL",
            'attivita_in_attesa'    => "ADD COLUMN attivita_in_attesa TEXT DEFAULT NULL",
            // v139: chi può aprire la compilazione (elenco esplicito di email, JSON; NULL = righe di prima: email della compilazione, di chi ha fatto la prima
            // prenotazione e delle compilazioni unite), se il codice della prenotazione di nascita la apre ancora (0 dopo «Cambia referente») e quando è
            // partito l'ultimo avviso per attività segnalate (al massimo uno ogni 10 minuti per compilazione)
            'proprietari_json'      => "ADD COLUMN proprietari_json TEXT DEFAULT NULL",
            'nascita_ok'            => "ADD COLUMN nascita_ok TINYINT(1) NOT NULL DEFAULT 1",
            'avviso_il'             => "ADD COLUMN avviso_il DATETIME DEFAULT NULL",
            // v140: quando un'email VERIFICATA ha rivendicato la compilazione (NULL = non rivendicata: chi ha il link o il codice di nascita è solo chi ha prenotato, senza prova).
            // Le righe di v139 cambiate dall'ufficio con «Cambia referente» (nascita_ok = 0 con elenco esplicito) risultano già rivendicate
            'rivendicata_il'        => ["ADD COLUMN rivendicata_il DATETIME DEFAULT NULL", "UPDATE convenzioni_compilate SET rivendicata_il = NOW() WHERE nascita_ok = 0 AND proprietari_json IS NOT NULL"],
            // v141: iter FSL. valida_dal / valida_al e docenti_json = validità e docenti proposti dall'ufficio alla presa in carico (salvati sulla compilazione,
            // usati dal protocollo automatico e dal modulo finale); file_originale = il file protocollato come lo restituisce Titulus (SENZA stampigliatura,
            // con l'impronta controllata), originale_stato ''|ok|mancante|impronta, originale_avviso e originale_tentativi/originale_il (il cron riprova una volta al
            // giorno per 7 giorni); file_protocollato = il documento protocollato caricato a mano dall'ufficio (vale più della copia stampigliata);
            // protocollo_errore = perché il protocollo automatico non è andato (si vede solo all'ufficio); esito_registrazione = JSON: prenotazioni coperte e approvate, quali no e perché
            // v153: iter «approva e firma» delle convenzioni FSL: quando è partito (iter_il; vuoto = giro di prima), perché Titulus lo ha rifiutato (iter_riserva:
            // firma del Direttore nel portale), il motivo di «Respinto» (iter_respinto), il repertorio, l'avviso ai docenti e la PEC alla scuola
            // (pec_stato '' | titulus | invio | inviata | da_mandare | mandata)
            'iter_il'               => "ADD COLUMN iter_il DATETIME DEFAULT NULL",
            'iter_riserva'          => "ADD COLUMN iter_riserva VARCHAR(500) NOT NULL DEFAULT ''",
            'iter_respinto'         => "ADD COLUMN iter_respinto VARCHAR(500) NOT NULL DEFAULT ''",
            'repertorio'            => "ADD COLUMN repertorio VARCHAR(60) NOT NULL DEFAULT ''",
            'docenti_avvisati_il'   => "ADD COLUMN docenti_avvisati_il DATETIME DEFAULT NULL",
            'protocollato_da_titulus' => "ADD COLUMN protocollato_da_titulus TINYINT(1) NOT NULL DEFAULT 0",
            'pec_stato'             => "ADD COLUMN pec_stato VARCHAR(14) NOT NULL DEFAULT ''",
            'pec_indirizzo'         => "ADD COLUMN pec_indirizzo VARCHAR(255) NOT NULL DEFAULT ''",
            'pec_il'                => "ADD COLUMN pec_il DATETIME DEFAULT NULL",
            'pec_nota'              => "ADD COLUMN pec_nota VARCHAR(500) NOT NULL DEFAULT ''",
            'valida_dal'            => "ADD COLUMN valida_dal DATE DEFAULT NULL",
            'valida_al'             => "ADD COLUMN valida_al DATE DEFAULT NULL",
            'docenti_json'          => "ADD COLUMN docenti_json TEXT DEFAULT NULL",
            'file_originale'        => "ADD COLUMN file_originale VARCHAR(255) DEFAULT NULL",
            'originale_stato'       => "ADD COLUMN originale_stato VARCHAR(12) NOT NULL DEFAULT ''",
            'originale_avviso'      => "ADD COLUMN originale_avviso VARCHAR(500) NOT NULL DEFAULT ''",
            'originale_tentativi'   => "ADD COLUMN originale_tentativi TINYINT NOT NULL DEFAULT 0",
            'originale_il'          => "ADD COLUMN originale_il DATETIME DEFAULT NULL",
            'file_protocollato'     => "ADD COLUMN file_protocollato VARCHAR(255) DEFAULT NULL",
            'protocollo_errore'     => "ADD COLUMN protocollo_errore VARCHAR(500) NOT NULL DEFAULT ''",
            'esito_registrazione'   => "ADD COLUMN esito_registrazione TEXT DEFAULT NULL",
            // v144: la compilazione avviata dall'ufficio dalla scheda della scuola (anche senza prenotazioni: prenotazione_id resta NULL). avviata_il/avviata_da = quando e da chi;
            // senza questa colonna una compilazione appena aperta e mai compilata (nessun dato, nessun passo dell'iter) non comparirebbe nella scheda
            'avviata_il'            => "ADD COLUMN avviata_il DATETIME DEFAULT NULL",
            'avviata_da'            => "ADD COLUMN avviata_da VARCHAR(255) NOT NULL DEFAULT ''",
        ],
        // v141: i due interruttori «protocollo automatico dopo la firma» (spenti di partenza): uno per le convenzioni FSL, uno per quelle di tesi
        'titulus_config' => [
            'automatico_fsl'  => "ADD COLUMN automatico_fsl TINYINT(1) NOT NULL DEFAULT 0",
            'automatico_tesi' => "ADD COLUMN automatico_tesi TINYINT(1) NOT NULL DEFAULT 0",
        ],
        'convenzioni_tesi' => [
            // v136: avvisi per l'ufficio sul PDF firmato: avviso_firma_ingresso = quello della azienda, avviso_firma = quello del Direttore ('' = nessun avviso)
            'avviso_firma_ingresso' => "ADD COLUMN avviso_firma_ingresso VARCHAR(500) NOT NULL DEFAULT ''",
            'avviso_firma'          => "ADD COLUMN avviso_firma VARCHAR(500) NOT NULL DEFAULT ''",
            // v142: iter delle tesi come quello FSL. file_originale = il file protocollato come lo restituisce Titulus (SENZA stampigliatura, con l'impronta controllata),
            // originale_stato ''|ok|mancante|impronta, originale_avviso, originale_tentativi/originale_il (il cron riprova una volta al giorno per 7 giorni);
            // file_protocollato (già c'era) resta il documento protocollato che vedono l'azienda e l'archivio, e protocollato_origine dice da dove viene (''|mano|copia):
            // caricato a mano dall'ufficio oppure copia stampigliata dal portale; protocollo_errore = perché il protocollo automatico non è andato (solo per l'ufficio);
            // esito_registrazione = JSON degli avvisi della stipula già mandati (azienda, studenti, relatori: ognuno una volta sola); valida_dal / valida_al prima della
            // stipula = la validità decisa dall'ufficio in «Controlla la convenzione» (le regole di archivio, elenco e scadenze guardano sempre anche lo stato)
            'file_originale'        => "ADD COLUMN file_originale VARCHAR(255) DEFAULT NULL",
            'originale_stato'       => "ADD COLUMN originale_stato VARCHAR(12) NOT NULL DEFAULT ''",
            'originale_avviso'      => "ADD COLUMN originale_avviso VARCHAR(500) NOT NULL DEFAULT ''",
            'originale_tentativi'   => "ADD COLUMN originale_tentativi TINYINT NOT NULL DEFAULT 0",
            'originale_il'          => "ADD COLUMN originale_il DATETIME DEFAULT NULL",
            'protocollato_origine'  => "ADD COLUMN protocollato_origine VARCHAR(8) NOT NULL DEFAULT ''",
            'protocollo_errore'     => "ADD COLUMN protocollo_errore VARCHAR(500) NOT NULL DEFAULT ''",
            'esito_registrazione'   => "ADD COLUMN esito_registrazione TEXT DEFAULT NULL",
            // v154: iter «approva e firma» delle convenzioni di tesi: quando è partito (iter_il; vuoto = giro di prima), perché Titulus lo ha rifiutato (iter_riserva:
            // firma del Direttore nel portale), il motivo di «Respinto» (iter_respinto), il repertorio e quando l'azienda ha ricevuto l'email con il file
            'iter_il'               => "ADD COLUMN iter_il DATETIME DEFAULT NULL",
            'iter_riserva'          => "ADD COLUMN iter_riserva VARCHAR(500) NOT NULL DEFAULT ''",
            'iter_respinto'         => "ADD COLUMN iter_respinto VARCHAR(500) NOT NULL DEFAULT ''",
            'repertorio'            => "ADD COLUMN repertorio VARCHAR(60) NOT NULL DEFAULT ''",
            'azienda_avvisata_il'   => "ADD COLUMN azienda_avvisata_il DATETIME DEFAULT NULL",
        ],
        // v137: il nome del file inviato come principale a Titulus: serve a riconoscerlo tra i file del documento quando si rilegge da Titulus
        'titulus_invii' => [
            'file_principale' => "ADD COLUMN file_principale VARCHAR(255) NOT NULL DEFAULT ''",
            // v152: iter «approva e firma»: cosa è partito (impronta e byte del file), repertorio, quando è arrivato il numero e il lavoro del giro
            // (iter_stato: '' aperto, preso, da_controllare, concluso)
            'file_impronta'   => "ADD COLUMN file_impronta CHAR(64) NOT NULL DEFAULT ''",
            'file_byte'       => "ADD COLUMN file_byte INT NOT NULL DEFAULT 0",
            'num_rep'         => "ADD COLUMN num_rep VARCHAR(60) NOT NULL DEFAULT ''",
            'num_il'          => "ADD COLUMN num_il DATETIME DEFAULT NULL",
            'iter_stato'      => "ADD COLUMN iter_stato VARCHAR(14) NOT NULL DEFAULT ''",
            'iter_preso_il'   => "ADD COLUMN iter_preso_il DATETIME DEFAULT NULL",
            'iter_tentativi'  => "ADD COLUMN iter_tentativi INT NOT NULL DEFAULT 0",
            'iter_errore'     => "ADD COLUMN iter_errore VARCHAR(500) NOT NULL DEFAULT ''",
        ],
        // v80: chi ha visualizzato o scaricato un verbale con le credenziali di Ateneo (email)
        'verbali_accessi_log' => [
            'utente' => "ADD COLUMN utente VARCHAR(150) DEFAULT ''",
        ],
        'ufficio_didattica' => [
            // v37: ufficio di appartenenza (didattica_uffici) e corsi di studio seguiti (uffici che seguono i corsi)
            'ufficio_id' => "ADD COLUMN ufficio_id INT DEFAULT NULL",
            'corsi'   => "ADD COLUMN corsi TEXT DEFAULT NULL",
            // v48: tutti gli uffici della persona (elenco JSON di id); ufficio_id resta quello principale
            'uffici_json' => "ADD COLUMN uffici_json VARCHAR(255) DEFAULT NULL",
        ],
        'pratiche_eventi' => [
            // v36: note interne tra i referenti (non visibili allo studente) e nome di chi scrive
            'interno'     => "ADD COLUMN interno TINYINT(1) NOT NULL DEFAULT 0",
            'autore_nome' => "ADD COLUMN autore_nome VARCHAR(200) DEFAULT ''",
        ],
        'didattica_moduli' => [
            // v35: come compare il modulo nel verbale (titolo della sezione, testo per ogni pratica, delibera, elenco/scheda)
            'verbale_json' => "ADD COLUMN verbale_json TEXT DEFAULT NULL",
            // v36: iter della pratica (profili che la ricevono, in ordine)
            'iter_json'    => "ADD COLUMN iter_json TEXT DEFAULT NULL",
            // v37: modulo compilabile solo in un periodo; giorni dopo i quali si avvisa chi ha una pratica ferma (0 = mai)
            'aperto_dal'        => "ADD COLUMN aperto_dal DATE DEFAULT NULL",
            'aperto_al'         => "ADD COLUMN aperto_al DATE DEFAULT NULL",
            'giorni_promemoria' => "ADD COLUMN giorni_promemoria SMALLINT NOT NULL DEFAULT 7",
            // v42: modulo creato dal portale (chiave) e domanda in PDF/A da protocollare (destinatario, testo dopo «CHIEDE»)
            'chiave'       => "ADD COLUMN chiave VARCHAR(40) DEFAULT NULL",
            'domanda_json' => "ADD COLUMN domanda_json TEXT DEFAULT NULL",
            // v58: la pratica passa dal verbale del Consiglio (1) oppure si chiude senza seduta, come certificati e attestati (0)
            'in_verbale'   => "ADD COLUMN in_verbale TINYINT(1) NOT NULL DEFAULT 1",
            // v130: a quale modulistica appartiene: 'didattica' (la Modulistica degli studenti) o 'amministrazione' (la Modulistica amministrativa del personale).
            // Le righe che ci sono già restano della didattica (valore di partenza della colonna); un modulo dell'amministrazione non apre pratiche
            'ambito'       => "ADD COLUMN ambito VARCHAR(20) NOT NULL DEFAULT 'didattica', ADD INDEX idx_ambito (ambito, categoria, ordine)",
        ],
        'prenotazioni_risorse' => [
            // v33: prenotazione creata dal turno di un evento (aula collegata): si aggiorna con il turno
            'turno_id' => "ADD COLUMN turno_id INT DEFAULT NULL, ADD INDEX idx_turno (turno_id)",
            // v60: risposte ai campi personalizzati della risorsa
            'risposte_json' => "ADD COLUMN risposte_json MEDIUMTEXT DEFAULT NULL",
            // v61: altri conducenti indicati da chi prenota e promemoria del diario di bordo
            'co_conducenti_json'  => "ADD COLUMN co_conducenti_json TEXT DEFAULT NULL",
            'diario_promemoria_il' => "ADD COLUMN diario_promemoria_il DATETIME DEFAULT NULL",
            // v164: prenotazione di un mezzo su più giorni (risorse.modalita = 'periodo'): quando chi ha prenotato ha ritirato e riconsegnato il mezzo (vuote = non ancora),
            // la fine che era stata prenotata se la riconsegna è arrivata prima (la fine vera diventa l'ora di riconsegna: il mezzo torna libero), i km letti al contachilometri alla riconsegna
            'ritirata_il'     => "ADD COLUMN ritirata_il DATETIME DEFAULT NULL",
            'riconsegnata_il' => "ADD COLUMN riconsegnata_il DATETIME DEFAULT NULL",
            'fine_originale'  => "ADD COLUMN fine_originale DATETIME DEFAULT NULL",
            'km_riconsegna'   => "ADD COLUMN km_riconsegna INT DEFAULT NULL",
            // v164: un'email al giorno a chi non ha riconsegnato il mezzo (data dell'ultima, per non mandarne due nello stesso giorno)
            'riconsegna_avviso_il' => "ADD COLUMN riconsegna_avviso_il DATE DEFAULT NULL",
            // v167: numero di campioni della prenotazione (solo se la risorsa lo chiede: risorse.chiede_campioni); vuoto per tutte le prenotazioni di prima
            'numero_campioni' => "ADD COLUMN numero_campioni INT DEFAULT NULL",
            // v169: descrizione facoltativa (testo lungo) che chi prenota un laboratorio scrive nel modulo a orario; vuota per tutte le prenotazioni di prima.
            // I file allegati alla prenotazione non hanno colonne: sono righe di prenotazioni_risorse_messaggi (v168) di chi ha prenotato, con il file.
            'descrizione' => "ADD COLUMN descrizione TEXT DEFAULT NULL",
            // v170: quanti promemoria del diario di bordo sono partiti per il viaggio (diario_promemoria_il è l'ultimo); 0 per tutte le prenotazioni di prima. La usa il passo D3
            'diario_promemoria_n' => "ADD COLUMN diario_promemoria_n INT NOT NULL DEFAULT 0",
        ],
        'sondaggi_domande' => [
            'condizione_json' => "ADD COLUMN condizione_json TEXT NULL",
            'ordine'          => "ADD COLUMN ordine INT DEFAULT 0",
            'obbligatorio'    => "ADD COLUMN obbligatorio TINYINT(1) DEFAULT 0",
        ],
        'campi_form' => [
            'condizione_json' => "ADD COLUMN condizione_json TEXT NULL",
        ],
        'configurazione_portale' => [
            'widgets_home'    => "ADD COLUMN widgets_home TEXT DEFAULT NULL",
            'annuncio_home'   => "ADD COLUMN annuncio_home TEXT DEFAULT NULL",
            'annuncio_colore' => "ADD COLUMN annuncio_colore VARCHAR(20) DEFAULT 'info'",
            // v20: logo per gli schermi piccoli (intestazione da telefono), accanto al nome del portale
            'logo_mobile_path' => "ADD COLUMN logo_mobile_path VARCHAR(255) DEFAULT ''",
            // v21: indirizzo della Dichiarazione di accessibilità pubblicata su form.agid.gov.it (link nel footer)
            'url_accessibilita' => "ADD COLUMN url_accessibilita VARCHAR(500) DEFAULT ''",
            // v44: testi del footer modificabili da admin/testata.php (mancavano: il salvataggio falliva in silenzio)
            'footer_nome_dipartimento' => "ADD COLUMN footer_nome_dipartimento TEXT NULL",
            'footer_indirizzo'         => "ADD COLUMN footer_indirizzo TEXT NULL",
            'footer_contatti'          => "ADD COLUMN footer_contatti TEXT NULL",
            'footer_realizzato_da'     => "ADD COLUMN footer_realizzato_da TEXT NULL",
            'footer_assistenza'        => "ADD COLUMN footer_assistenza TEXT NULL",
            'footer_copyright'         => "ADD COLUMN footer_copyright TEXT NULL",
            // v178: i pulsanti «Cosa vuoi fare?» dell'app e del sito sul telefono (App\Portale\PulsantiTelefono); vuota = quelli di partenza
            'pulsanti_telefono'        => "ADD COLUMN pulsanti_telefono TEXT NULL",
            // v180: interruttore del conteggio d'uso (pagina Sistema), spento di partenza
            'uso_attivo'               => "ADD COLUMN uso_attivo TINYINT NOT NULL DEFAULT 0",
        ],
        'prenotazioni' => [
            'presente'                  => "ADD COLUMN presente INT DEFAULT 0 AFTER stato",
            'data_presenza'             => "ADD COLUMN data_presenza DATETIME DEFAULT NULL",
            'scadenza_conferma'         => "ADD COLUMN scadenza_conferma DATETIME DEFAULT NULL",
            'reminder_inviato'          => "ADD COLUMN reminder_inviato TINYINT(1) NOT NULL DEFAULT 0",
            'attestato_inviato'         => "ADD COLUMN attestato_inviato TINYINT(1) NOT NULL DEFAULT 0",
            'email_post_evento_inviata' => "ADD COLUMN email_post_evento_inviata TINYINT(1) NOT NULL DEFAULT 0",
            'token_sondaggio'           => "ADD COLUMN token_sondaggio VARCHAR(64) DEFAULT NULL",
            'sondaggio_completato'      => "ADD COLUMN sondaggio_completato TINYINT(1) NOT NULL DEFAULT 0",
            // v11: promemoria al docente per l'elenco degli studenti (progetti con attestati)
            'promemoria_elenco_inviato' => "ADD COLUMN promemoria_elenco_inviato TINYINT(1) NOT NULL DEFAULT 0",
            // v22: scuola scelta dall'anagrafe (codice meccanografico del plesso), per report e statistiche
            'scuola_codice' => "ADD COLUMN scuola_codice VARCHAR(10) DEFAULT NULL, ADD INDEX idx_scuola (scuola_codice)",
            // v25: risposta della scuola sulla convenzione ('si' | 'no'; NULL = domanda non prevista)
            'convenzione'   => "ADD COLUMN convenzione VARCHAR(10) DEFAULT NULL",
            // v26: promemoria sulla convenzione inviati alla scuola e avviso ai gestori prima dell'inizio
            'conv_promemoria'     => "ADD COLUMN conv_promemoria INT NOT NULL DEFAULT 0",
            'conv_promemoria_il'  => "ADD COLUMN conv_promemoria_il DATETIME DEFAULT NULL",
            'conv_avviso_gestori' => "ADD COLUMN conv_avviso_gestori TINYINT(1) NOT NULL DEFAULT 0",
            // v28: scheda di valutazione FSL (link personale, data dell'invito, promemoria)
            'valutazione_token'       => "ADD COLUMN valutazione_token VARCHAR(64) DEFAULT NULL",
            'valutazione_inviata'     => "ADD COLUMN valutazione_inviata DATETIME DEFAULT NULL",
            'valutazione_promemoria'  => "ADD COLUMN valutazione_promemoria TINYINT(1) NOT NULL DEFAULT 0",
            // v45: documenti della classe da consegnare prima dell'attività FSL (autorizzazione della scuola in PDF) e promemoria
            'autorizzazione_file'  => "ADD COLUMN autorizzazione_file VARCHAR(255) DEFAULT NULL",
            'autorizzazione_nome'  => "ADD COLUMN autorizzazione_nome VARCHAR(255) DEFAULT NULL",
            'autorizzazione_il'    => "ADD COLUMN autorizzazione_il DATETIME DEFAULT NULL",
            'doc_promemoria'       => "ADD COLUMN doc_promemoria INT NOT NULL DEFAULT 0",
            'doc_promemoria_il'    => "ADD COLUMN doc_promemoria_il DATETIME DEFAULT NULL",
            'doc_ultimo_avviso'    => "ADD COLUMN doc_ultimo_avviso TINYINT(1) NOT NULL DEFAULT 0",
            // v84: la scuola fa l'attività FSL solo come orientamento (senza convenzione, elenco e autorizzazione)
            'solo_orientamento'    => "ADD COLUMN solo_orientamento TINYINT(1) NOT NULL DEFAULT 0",
            // v85: conversazione archiviata dalla casella dei messaggi (torna da sola se l'iscritto riscrive)
            'msg_archiviata_il'    => "ADD COLUMN msg_archiviata_il DATETIME DEFAULT NULL",
        ],
        'eventi' => [
            // v40: ambiti dell'evento (orientamento, ricerca, terza_missione, didattica), separati da virgola; '' = quello dell'area
            'ambiti'                => "ADD COLUMN ambiti VARCHAR(120) NOT NULL DEFAULT ''",
            // v41: seminari (relatore dall'anagrafe o esterno, abstract, diretta, registrazione e slide)
            'relatore'              => "ADD COLUMN relatore VARCHAR(255) NOT NULL DEFAULT ''",
            'relatore_ente'         => "ADD COLUMN relatore_ente VARCHAR(255) NOT NULL DEFAULT ''",
            'relatore_persona_id'   => "ADD COLUMN relatore_persona_id VARCHAR(80) DEFAULT NULL",
            'abstract'              => "ADD COLUMN abstract TEXT DEFAULT NULL",
            'link_streaming'        => "ADD COLUMN link_streaming VARCHAR(500) NOT NULL DEFAULT ''",
            'link_registrazione'    => "ADD COLUMN link_registrazione VARCHAR(500) NOT NULL DEFAULT ''",
            'slide_pdf'             => "ADD COLUMN slide_pdf VARCHAR(255) DEFAULT NULL",
            'abilita_presenze'      => "ADD COLUMN abilita_presenze TINYINT(1) NOT NULL DEFAULT 1",
            'blocca_auto_archivio'  => "ADD COLUMN blocca_auto_archivio TINYINT(1) NOT NULL DEFAULT 0",
            'permessi_gestori_json' => "ADD COLUMN permessi_gestori_json TEXT DEFAULT NULL",
            // Indirizzi aggiuntivi (CSV) che ricevono il riepilogo di ogni prenotazione e disdetta dell'evento
            'email_notifiche_extra' => "ADD COLUMN email_notifiche_extra TEXT DEFAULT NULL",
            'allegato_pdf'          => "ADD COLUMN allegato_pdf VARCHAR(255) DEFAULT NULL",
            // v9: 'evento' | 'progetto' (i progetti si gestiscono da admin/progetti.php)
            'tipo'                  => "ADD COLUMN tipo VARCHAR(20) NOT NULL DEFAULT 'evento'",
            // v13: testo breve mostrato nelle card (la descrizione completa sta nella scheda dell'evento)
            'descrizione_breve'     => "ADD COLUMN descrizione_breve TEXT DEFAULT NULL AFTER descrizione",
            // v135: l'evento rilascia l'attestato (1, come prima) oppure no (0: eventi di sola presenza per le statistiche)
            'rilascia_attestato'    => "ADD COLUMN rilascia_attestato TINYINT(1) NOT NULL DEFAULT 1",
            // v175: resoconto dell'evento concluso (PDF), mostrato nell'archivio pubblico accanto al programma
            'resoconto_pdf'         => "ADD COLUMN resoconto_pdf VARCHAR(255) DEFAULT NULL",
        ],
        'corsi_studio' => [
            // v24: ID del regolamento didattico, per il link alla pagina del corso sul portale di Ateneo
            'regdid_id' => "ADD COLUMN regdid_id INT DEFAULT NULL",
        ],
        // v10: articolazione del percorso (moduli/fasi/incontri) e sezioni obiettivi/conoscenze/competenze
        'progetti_dettagli' => [
            // v24: corso di studio dell'anagrafe collegato a progetti ed eventi (nome in struttura, link alla pagina del corso)
            'corso_codice' => "ADD COLUMN corso_codice VARCHAR(20) DEFAULT NULL",
            'moduli_json' => "ADD COLUMN moduli_json TEXT DEFAULT NULL",
            'obiettivi'   => "ADD COLUMN obiettivi TEXT DEFAULT NULL",
            'conoscenze'  => "ADD COLUMN conoscenze TEXT DEFAULT NULL",
            'competenze'  => "ADD COLUMN competenze TEXT DEFAULT NULL",
            // v11: progetto dedicato alle scuole (1 scuola per edizione) e attestati per gli studenti
            'per_scuole'  => "ADD COLUMN per_scuole TINYINT(1) NOT NULL DEFAULT 1",
            'attestati'   => "ADD COLUMN attestati TINYINT(1) NOT NULL DEFAULT 0",
            // v18: progetto che rimanda a un'altra pagina (slug di un'area del portale oppure indirizzo http/https)
            'destinazione' => "ADD COLUMN destinazione VARCHAR(300) DEFAULT NULL",
            // v25: attività di Formazione Scuola Lavoro: nel modulo si chiede alla scuola se ha la convenzione (se no: da approvare)
            'convenzione' => "ADD COLUMN convenzione TINYINT(1) NOT NULL DEFAULT 0",
            // v27: evento dedicato alle scuole (prenota il docente per la classe, con il numero di studenti)
            'dedicata_scuole' => "ADD COLUMN dedicata_scuole TINYINT(1) NOT NULL DEFAULT 0",
            // v47: la stessa scuola (o persona) può prenotare più edizioni dello stesso progetto (0 = una sola, come prima)
            'piu_edizioni' => "ADD COLUMN piu_edizioni TINYINT(1) NOT NULL DEFAULT 0",
            // v31: insegnamento dell'anagrafe da cui nasce l'attività (aree "Gruppi degli insegnamenti")
            'insegnamento_id' => "ADD COLUMN insegnamento_id INT DEFAULT NULL",
            // v46: più corsi di studio per attività (codici separati da virgola; corso_codice resta il primo)
            'corsi_codici' => "ADD COLUMN corsi_codici TEXT DEFAULT NULL",
        ],
        // v12: nomi degli studenti ridotti alle iniziali dopo il periodo di conservazione (i codici restano verificabili)
        // v27: file della convenzione e dell'Allegato A, docenti di riferimento indicati nell'Allegato A
        'convenzioni_scuole' => [
            'file_convenzione' => "ADD COLUMN file_convenzione VARCHAR(255) DEFAULT NULL",
            'file_allegato'    => "ADD COLUMN file_allegato VARCHAR(255) DEFAULT NULL",
            'docenti_json'     => "ADD COLUMN docenti_json TEXT DEFAULT NULL",
        ],
        'partecipanti_prenotazione' => [
            'anonimizzato' => "ADD COLUMN anonimizzato TINYINT(1) NOT NULL DEFAULT 0 AFTER escluso",
        ],
        'pagine_eventi' => [
            // v40: ambito predefinito degli eventi dell'area ('' = dal tipo di area)
            'ambito'                => "ADD COLUMN ambito VARCHAR(30) NOT NULL DEFAULT ''",
            'copertina_path'        => "ADD COLUMN copertina_path VARCHAR(255) DEFAULT NULL",
            'mostra_in_home'        => "ADD COLUMN mostra_in_home TINYINT(1) NOT NULL DEFAULT 1",
            'limite_iscrizioni'     => "ADD COLUMN limite_iscrizioni VARCHAR(20) NOT NULL DEFAULT 'nessuno'",
            // v31: tipo dell'area (fsl, eventi, gruppi, calendario) che la colloca in una macroarea; '' = non assegnata
            'tipo_area'             => "ADD COLUMN tipo_area VARCHAR(20) NOT NULL DEFAULT ''",
            // v25: modelli della convenzione con le scuole e PEC a cui inviarla (vuoti = valori del DiBEST)
            'conv_url_modello'      => "ADD COLUMN conv_url_modello VARCHAR(500) DEFAULT NULL",
            'conv_url_allegato'     => "ADD COLUMN conv_url_allegato VARCHAR(500) DEFAULT NULL",
            'conv_pec'              => "ADD COLUMN conv_pec VARCHAR(255) DEFAULT NULL",
            // CSV dei gestori che ricevono le email sulle prenotazioni; NULL = tutti
            'notifiche_gestori_ids' => "ADD COLUMN notifiche_gestori_ids TEXT DEFAULT NULL",
            // v8: colonne usate dal codice ma assenti da schema.sql (sul server aggiunte a mano)
            'permessi_gestori_json' => "ADD COLUMN permessi_gestori_json TEXT DEFAULT NULL",
            'firma_nome'            => "ADD COLUMN firma_nome VARCHAR(255) DEFAULT ''",
            'firma_titolo'          => "ADD COLUMN firma_titolo VARCHAR(255) DEFAULT ''",
            'logo_attestato_path'   => "ADD COLUMN logo_attestato_path VARCHAR(255) DEFAULT ''",
            'allegati_box_info'     => "ADD COLUMN allegati_box_info TEXT DEFAULT NULL",
            'allegati_sidebar'      => "ADD COLUMN allegati_sidebar TEXT DEFAULT NULL",
            // v16: frase dell'attestato prima del titolo (NULL = predefinita per eventi/progetti)
            'testo_attestato'       => "ADD COLUMN testo_attestato VARCHAR(300) DEFAULT NULL",
        ],
        // v133: campi nuovi del form e colonne nuove del file Excel della Richiesta di pubblicazione (App\Pubblicazioni\CampiAggiunti, ConfigurazioneCampi).
        // I valori dei campi nuovi (chiavi x_<n>) stanno in pubblicazioni.campi_extra_json e quelli delle colonne nuove degli operatori (y_<n>) in colonne_extra_json
        // (JSON chiave => valore, NULL = nessuno). Le definizioni stanno nelle tabelle delle personalizzazioni: un campo nuovo è una riga di pubblicazioni_campi con il
        // tipo (di MyForms), le opzioni, il passo e, se diventa una colonna del file, in_excel con la sua intestazione; una colonna nuova è una riga di
        // pubblicazioni_colonne con intestazione, a cura di, colore, tipo e «dopo» (la chiave della colonna dopo cui sta). Righe e valori delle richieste di prima: nessuno.
        'pubblicazioni' => [
            'campi_extra_json'   => 'ADD COLUMN campi_extra_json TEXT DEFAULT NULL',
            'colonne_extra_json' => 'ADD COLUMN colonne_extra_json TEXT DEFAULT NULL',
            // v146: chi ha approvato o respinto, quando, e il motivo del rifiuto (vedi la tabella pubblicazioni)
            'decisa_da'          => 'ADD COLUMN decisa_da INT DEFAULT NULL',
            'decisa_il'          => 'ADD COLUMN decisa_il DATETIME DEFAULT NULL',
            'respinta_motivo'    => "ADD COLUMN respinta_motivo VARCHAR(1000) NOT NULL DEFAULT ''",
            // v158: il campo «Contenuto» della richiesta (il testo completo della notizia, HTML semplice come la descrizione); le richieste di prima non ce l'hanno
            'contenuto'          => 'ADD COLUMN contenuto MEDIUMTEXT DEFAULT NULL AFTER sottotitolo',
            // v159: chi ha inoltrato agli operatori la richiesta approvata (stato «da_inoltrare» → «ricevuta»), quando e con che nota; vuote se il passaggio non c'è stato
            'inoltrata_da'       => 'ADD COLUMN inoltrata_da INT DEFAULT NULL',
            'inoltrata_il'       => 'ADD COLUMN inoltrata_il DATETIME DEFAULT NULL',
            'inoltro_nota'       => "ADD COLUMN inoltro_nota VARCHAR(1000) NOT NULL DEFAULT ''",
            // v160: «Da pubblicare sui social?» (NULL = richieste di prima e righe a mano, 1 = sì, 0 = no) e il testo per i social; la copertina è un allegato di tipo «social»
            'social'             => 'ADD COLUMN social TINYINT(1) DEFAULT NULL',
            'social_testo'       => 'ADD COLUMN social_testo TEXT DEFAULT NULL',
            // v171: i tre passaggi dell'approvazione. primo_* = il primo approvatore (passaggio tolto nella v179: resta come storia), rivista_* = chi controlla e corregge; decisa_* resta per la decisione finale del Direttore e per ogni rifiuto.
            // Le colonne inoltrata_* restano (storia delle richieste di prima), nessuno le scrive più. Una volta sola, quando si aggiunge primo_da, i due stati cambiano nome in UN solo UPDATE
            // (un UPDATE per colonna: due UPDATE in fila farebbero scorrere le richieste): «da_approvare» (prima = in attesa di chi approva, che adesso è il Direttore) → «da_decidere»,
            // «da_inoltrare» (approvata, gli operatori non l'avevano ancora ricevuta) → «ricevuta». Chi arriva dopo la migrazione con «da_approvare» è in attesa del primo approvatore e non si tocca qui (lo sposta la v179, MigrazionePrimiApprovatori).
            'primo_da'           => ["ADD COLUMN primo_da INT DEFAULT NULL",
                "UPDATE pubblicazioni SET stato = CASE stato WHEN 'da_approvare' THEN 'da_decidere' WHEN 'da_inoltrare' THEN 'ricevuta' ELSE stato END WHERE stato IN ('da_approvare', 'da_inoltrare')"],
            'primo_il'           => 'ADD COLUMN primo_il DATETIME DEFAULT NULL',
            // Insieme a rivista_da, una volta sola: nelle note operative salvate nel database la vecchia frase «Le informazioni inviate non saranno modificate…» diventa quella nuova («I testi possono essere
            // rivisti da chi controlla…»), perché chi controlla ora può correggere. Solo quella frase, se c'è uguale: un testo riscritto dall'amministratore non si tocca. La versione resta 171 (non è mai uscita).
            'rivista_da'         => ["ADD COLUMN rivista_da INT DEFAULT NULL",
                "UPDATE impostazioni_sistema SET pubblicazioni_note_operative = REPLACE(pubblicazioni_note_operative, '" . str_replace("'", "''", \App\Pubblicazioni\ImpostazioniPubblicazioni::NOTA_COMPILAZIONE_PRIMA) . "', '"
                    . str_replace("'", "''", \App\Pubblicazioni\ImpostazioniPubblicazioni::NOTA_COMPILAZIONE) . "') WHERE pubblicazioni_note_operative LIKE '%Le informazioni inviate non saranno modificate%'"],
            'rivista_il'         => 'ADD COLUMN rivista_il DATETIME DEFAULT NULL',
            // v177: a quale passaggio è stata respinta la richiesta (chiave di Costanti::PASSAGGI), per dirlo a chi l'ha inviata
            'respinta_fase'      => "ADD COLUMN respinta_fase VARCHAR(12) NOT NULL DEFAULT ''",
        ],
        // v171: le voci di «A chi è rivolto» (chiavi di Costanti::DESTINATARI separate da virgola) di ogni primo approvatore; vuoto per gli altri ruoli. Una volta sola, quando si aggiunge la colonna,
        // i ruoli di prima diventano quelli nuovi in UN solo UPDATE: «approvatore» (chi decideva) → «direttore», «inoltro» (chi inoltrava) → «revisore». Così chi approvava continua ad approvare e nessuna
        // richiesta nasce approvata da sola; poi l'amministratore sistema le liste. Un «approvatore» aggiunto dopo la migrazione è un primo approvatore e non si tocca.
        'pubblicazioni_persone' => [
            'destinatari'        => ["ADD COLUMN destinatari VARCHAR(100) NOT NULL DEFAULT ''",
                "UPDATE pubblicazioni_persone SET ruolo = CASE ruolo WHEN 'approvatore' THEN 'direttore' WHEN 'inoltro' THEN 'revisore' ELSE ruolo END WHERE ruolo IN ('approvatore', 'inoltro')"],
        ],
        'pubblicazioni_campi' => [
            'tipo'               => 'ADD COLUMN tipo VARCHAR(20) DEFAULT NULL',
            'opzioni'            => 'ADD COLUMN opzioni TEXT DEFAULT NULL',
            'passo'              => 'ADD COLUMN passo TINYINT DEFAULT NULL',
            'in_excel'           => 'ADD COLUMN in_excel TINYINT(1) DEFAULT NULL',
            'intestazione_excel' => 'ADD COLUMN intestazione_excel VARCHAR(300) DEFAULT NULL',
        ],
        'pubblicazioni_colonne' => [
            'dopo' => 'ADD COLUMN dopo VARCHAR(40) DEFAULT NULL',
        ],
        'impostazioni_sistema' => [
            // v133: l'ultimo numero dato a un campo nuovo (x_<n>) e a una colonna nuova (y_<n>) della Richiesta di pubblicazione: le chiavi non si riusano mai, nemmeno dopo aver eliminato
            'pubblicazioni_ultimo_x' => "ADD COLUMN pubblicazioni_ultimo_x SMALLINT NOT NULL DEFAULT 0",
            'pubblicazioni_ultimo_y' => "ADD COLUMN pubblicazioni_ultimo_y SMALLINT NOT NULL DEFAULT 0",
            // v127: gli indirizzi che ricevevano le richieste di pubblicazione. Non si usa più (le email vanno alle liste di persone): la colonna e il valore restano
            'pubblicazioni_email_notifica' => "ADD COLUMN pubblicazioni_email_notifica VARCHAR(500) NOT NULL DEFAULT 'comunicazione.dibest@unical.it'",
            // v131: le altre impostazioni della Richiesta di pubblicazione (App\Pubblicazioni\ImpostazioniPubblicazioni, scheda «Impostazioni» dell'Amministrazione).
            // I valori di partenza sono quelli di prima (stessi limiti, stessi testi, sempre aperta), tranne chi può inviare: docenti e, da ora, anche il PTA
            'pubblicazioni_chi_puo_inviare' => "ADD COLUMN pubblicazioni_chi_puo_inviare VARCHAR(255) NOT NULL DEFAULT 'docenti,pta'",
            'pubblicazioni_aperta' => "ADD COLUMN pubblicazioni_aperta TINYINT(1) NOT NULL DEFAULT 1",
            'pubblicazioni_messaggio_chiusa' => "ADD COLUMN pubblicazioni_messaggio_chiusa VARCHAR(500) NOT NULL DEFAULT 'Al momento le richieste di pubblicazione sono chiuse.'",
            'pubblicazioni_testo_introduttivo' => ["ADD COLUMN pubblicazioni_testo_introduttivo TEXT DEFAULT NULL",
                "UPDATE impostazioni_sistema SET pubblicazioni_testo_introduttivo = '" . str_replace("'", "''", \App\Pubblicazioni\ImpostazioniPubblicazioni::INIZIALI['testo_introduttivo']) . "' WHERE pubblicazioni_testo_introduttivo IS NULL"],
            'pubblicazioni_testo_dopo_invio' => ["ADD COLUMN pubblicazioni_testo_dopo_invio TEXT DEFAULT NULL",
                "UPDATE impostazioni_sistema SET pubblicazioni_testo_dopo_invio = '" . str_replace("'", "''", \App\Pubblicazioni\ImpostazioniPubblicazioni::INIZIALI['testo_dopo_invio']) . "' WHERE pubblicazioni_testo_dopo_invio IS NULL"],
            'pubblicazioni_max_sottotitolo' => "ADD COLUMN pubblicazioni_max_sottotitolo SMALLINT NOT NULL DEFAULT 75",
            'pubblicazioni_max_descrizione' => "ADD COLUMN pubblicazioni_max_descrizione SMALLINT NOT NULL DEFAULT 170",
            // v158: quanti caratteri può avere il campo «Contenuto» della richiesta (testo senza formattazione)
            'pubblicazioni_max_contenuto' => "ADD COLUMN pubblicazioni_max_contenuto SMALLINT NOT NULL DEFAULT 3000",
            // v160: quanti caratteri può avere il «Testo per i social»
            'pubblicazioni_max_social_testo' => "ADD COLUMN pubblicazioni_max_social_testo SMALLINT NOT NULL DEFAULT 500",
            'pubblicazioni_max_allegati' => "ADD COLUMN pubblicazioni_max_allegati TINYINT NOT NULL DEFAULT 10",
            'pubblicazioni_max_immagini' => "ADD COLUMN pubblicazioni_max_immagini TINYINT NOT NULL DEFAULT 10",
            'pubblicazioni_allegati_obbligatori' => "ADD COLUMN pubblicazioni_allegati_obbligatori TINYINT(1) NOT NULL DEFAULT 0",
            'pubblicazioni_giorni_minimi' => "ADD COLUMN pubblicazioni_giorni_minimi SMALLINT NOT NULL DEFAULT 0",
            'pubblicazioni_ricevuta' => "ADD COLUMN pubblicazioni_ricevuta TINYINT(1) NOT NULL DEFAULT 1",
            // v146: le note operative (una per riga, «Titolo: testo») e l'elenco «Dove vuoi che si pubblichi?» (una pagina per riga, «Nome | indirizzo», vuoto di partenza).
            // La locandina ora è un file a parte, sempre obbligatorio: «almeno un altro allegato» riparte da spento (una volta sola, quando si aggiunge la colonna delle pagine)
            'pubblicazioni_note_operative' => ["ADD COLUMN pubblicazioni_note_operative TEXT DEFAULT NULL",
                "UPDATE impostazioni_sistema SET pubblicazioni_note_operative = '" . str_replace("'", "''", \App\Pubblicazioni\ImpostazioniPubblicazioni::INIZIALI['note_operative']) . "' WHERE pubblicazioni_note_operative IS NULL"],
            'pubblicazioni_pagine' => ["ADD COLUMN pubblicazioni_pagine TEXT DEFAULT NULL",
                "UPDATE impostazioni_sistema SET pubblicazioni_allegati_obbligatori = 0"],
            // v146: l'approvazione delle richieste, SPENTA di partenza (le richieste nascono già «approvate» come prima, finché l'amministratore non sceglie gli approvatori e la accende)
            'pubblicazioni_approvazione_attiva' => "ADD COLUMN pubblicazioni_approvazione_attiva TINYINT(1) NOT NULL DEFAULT 0",
            // v147: SOS aule (App\SosAule\ImpostazioniSos), SPENTO di partenza. sos_orari vuoto = sempre; sos_campi vuoto = campi del form come nel codice (CampiSos);
            // promemoria in minuti (0 = mai)
            'sos_aperto' => "ADD COLUMN sos_aperto TINYINT(1) NOT NULL DEFAULT 0",
            'sos_chi' => "ADD COLUMN sos_chi VARCHAR(255) NOT NULL DEFAULT '" . \App\Auth\Pubblico::DOCENTI . ',' . \App\Auth\Pubblico::PTA . ',' . \App\Auth\Pubblico::PERSONALE . "'",
            'sos_telefono_riserva' => "ADD COLUMN sos_telefono_riserva VARCHAR(30) NOT NULL DEFAULT ''",
            'sos_orari' => "ADD COLUMN sos_orari VARCHAR(600) NOT NULL DEFAULT ''",
            'sos_promemoria_ferma' => "ADD COLUMN sos_promemoria_ferma SMALLINT NOT NULL DEFAULT 10",
            'sos_promemoria_altre' => "ADD COLUMN sos_promemoria_altre SMALLINT NOT NULL DEFAULT 60",
            'sos_campi' => "ADD COLUMN sos_campi TEXT DEFAULT NULL",
            'sos_testo_introduttivo' => "ADD COLUMN sos_testo_introduttivo TEXT DEFAULT NULL",
            'sos_conserva_foto_giorni' => "ADD COLUMN sos_conserva_foto_giorni SMALLINT NOT NULL DEFAULT 90",
            // v89: Didacticus acceso/spento, saluto, soglia di sicurezza (0-100: sotto non risponde) e immagine di profilo; didacticus_seminato = voci di partenza già inserite
            'didacticus_attivo'    => "ADD COLUMN didacticus_attivo TINYINT(1) NOT NULL DEFAULT 1",
            'didacticus_saluto'    => "ADD COLUMN didacticus_saluto TEXT DEFAULT NULL",
            'didacticus_soglia'    => "ADD COLUMN didacticus_soglia TINYINT NOT NULL DEFAULT 60",
            'didacticus_avatar'    => "ADD COLUMN didacticus_avatar VARCHAR(100) NOT NULL DEFAULT ''",
            'didacticus_seminato'  => "ADD COLUMN didacticus_seminato TINYINT(1) NOT NULL DEFAULT 0",
            // v87: assistenza: servizio acceso o spento e orari in cui risponde una persona (JSON giorno => «09:00-13:00, 14:00-16:00»)
            'assistenza_attiva' => "ADD COLUMN assistenza_attiva TINYINT(1) NOT NULL DEFAULT 1",
            'assistenza_orari'  => "ADD COLUMN assistenza_orari VARCHAR(600) NOT NULL DEFAULT ''",
            // v75: il Direttore come si scrive nella convenzione di tesi (titolo, nome, luogo e data di nascita): il nome viene dalla Direzione, il resto si indica una volta
            'tesi_direttore_titolo' => "ADD COLUMN tesi_direttore_titolo VARCHAR(20) NOT NULL DEFAULT 'Prof.'",
            'tesi_direttore_nome'   => "ADD COLUMN tesi_direttore_nome VARCHAR(150) NOT NULL DEFAULT ''",
            'tesi_direttore_nato_a' => "ADD COLUMN tesi_direttore_nato_a VARCHAR(100) NOT NULL DEFAULT ''",
            'tesi_direttore_nato_il' => "ADD COLUMN tesi_direttore_nato_il DATE DEFAULT NULL",
            'email_attestato_oggetto' => "ADD COLUMN email_attestato_oggetto VARCHAR(255) DEFAULT ''",
            'email_attestato_corpo'   => "ADD COLUMN email_attestato_corpo TEXT DEFAULT NULL",
            'email_sondaggio_oggetto' => "ADD COLUMN email_sondaggio_oggetto VARCHAR(255) DEFAULT ''",
            'email_sondaggio_corpo'   => "ADD COLUMN email_sondaggio_corpo TEXT DEFAULT NULL",
            // v51: Direttore che firma le convenzioni FSL (nome, email per il link di firma, codice fiscale per controllare il certificato)
            'conv_direttore_nome'  => "ADD COLUMN conv_direttore_nome VARCHAR(150) NOT NULL DEFAULT ''",
            'conv_direttore_email' => "ADD COLUMN conv_direttore_email VARCHAR(150) NOT NULL DEFAULT ''",
            'conv_direttore_cf'    => "ADD COLUMN conv_direttore_cf VARCHAR(16) NOT NULL DEFAULT ''",
            // v71: «Direttore assente»: finché è attivo firme, link e cruscotto passano al vice direttore dell'organigramma (Uffici → Direzione)
            'direttore_assente'       => "ADD COLUMN direttore_assente TINYINT(1) NOT NULL DEFAULT 0",
            'direttore_assente_fino'  => "ADD COLUMN direttore_assente_fino DATE DEFAULT NULL",
            'direttore_assente_da'    => "ADD COLUMN direttore_assente_da VARCHAR(150) NOT NULL DEFAULT ''",
            'direttore_assente_il'    => "ADD COLUMN direttore_assente_il DATETIME DEFAULT NULL",
            // v72: promemoria al Direttore e agli uffici sospesi (si riattivano con lo stesso interruttore: il cron rimanda quanto è ancora dovuto)
            'promemoria_sospesi'      => "ADD COLUMN promemoria_sospesi TINYINT(1) NOT NULL DEFAULT 0",
            'promemoria_sospesi_da'   => "ADD COLUMN promemoria_sospesi_da VARCHAR(150) NOT NULL DEFAULT ''",
            'promemoria_sospesi_il'   => "ADD COLUMN promemoria_sospesi_il DATETIME DEFAULT NULL",
            // v95: riepilogo settimanale con l'agenda della settimana anche a studenti e a chi non ha nulla da fare (spento finché l'amministratore non lo attiva)
            'riepilogo_agenda'        => "ADD COLUMN riepilogo_agenda TINYINT(1) NOT NULL DEFAULT 0",
            'riepilogo_agenda_da'     => "ADD COLUMN riepilogo_agenda_da VARCHAR(150) NOT NULL DEFAULT ''",
            'riepilogo_agenda_il'     => "ADD COLUMN riepilogo_agenda_il DATETIME DEFAULT NULL",
            // v134: quanti minuti prima dell'inizio si apre il check-in con il QR d'aula (prima fisso a 30)
            'checkin_anticipo_minuti' => "ADD COLUMN checkin_anticipo_minuti INT NOT NULL DEFAULT 60",
        ],
        // v19: voce di menu nascondibile (usata da admin/menu.php, mancava dallo schema; nuove aree: voce creata nascosta)
        'menu_voci' => [
            'visibile' => "ADD COLUMN visibile TINYINT(1) NOT NULL DEFAULT 1",
        ],
        'sottocategorie' => [
            // Sezione mostrata in alto, affiancata alle altre, nel layout Griglia (prima dedotto dal nome).
            // Alla creazione conserva l'aspetto attuale delle sezioni che prima venivano riconosciute dal nome.
            'affiancata_in_alto' => ["ADD COLUMN affiancata_in_alto TINYINT(1) NOT NULL DEFAULT 0",
                "UPDATE sottocategorie SET affiancata_in_alto = 1 WHERE nome LIKE '%Online%' OR nome LIKE '%Generali%' OR nome LIKE '%Speciali%' OR nome LIKE '%Conclusive%'"],
        ],
        // v108: la persona dell'anagrafe a cui è rivolta la richiesta: chi entra con un altro indirizzo ma è la stessa persona (stessa scheda) può comunque firmare o confermare
        'pratiche_firme' => [
            'persona_id' => "ADD COLUMN persona_id VARCHAR(80) DEFAULT NULL, ADD INDEX idx_persona (persona_id)",
        ],
        'pratiche_conferme' => [
            'persona_id' => "ADD COLUMN persona_id VARCHAR(80) DEFAULT NULL, ADD INDEX idx_persona (persona_id)",
        ],
        'push_sottoscrizioni' => [
            // v173: il giorno dell'ultimo promemoria «Da fare»: con le notifiche per ogni email, ultimo_invio_il non dice più se il promemoria è già partito
            'da_fare_il' => "ADD COLUMN da_fare_il DATE DEFAULT NULL",
        ],
        'utenti' => [
            'matricola_studente'   => "ADD COLUMN matricola_studente VARCHAR(50) DEFAULT NULL",
            'matricola_dipendente' => "ADD COLUMN matricola_dipendente VARCHAR(50) DEFAULT NULL",
            'ultimo_accesso'       => "ADD COLUMN ultimo_accesso DATETIME DEFAULT NULL",
            'ruoli_secondari'      => "ADD COLUMN ruoli_secondari VARCHAR(255) DEFAULT ''",
            'email_personalizzata' => "ADD COLUMN email_personalizzata TINYINT(1) NOT NULL DEFAULT 0",
            // v116: pagina dove portare la persona dopo l'accesso (oggi solo «cruscotto» per il Direttore e il vice; vuoto = area personale)
            'pagina_iniziale'      => "ADD COLUMN pagina_iniziale VARCHAR(20) NOT NULL DEFAULT ''",
            // v22: ultima scuola indicata dal docente, proposta già compilata alle iscrizioni successive
            'scuola_codice'        => "ADD COLUMN scuola_codice VARCHAR(10) DEFAULT NULL",
            // v23: persona dell'anagrafe di Ateneo collegata al login (per email)
            'persona_id'           => "ADD COLUMN persona_id VARCHAR(80) DEFAULT NULL, ADD INDEX idx_persona (persona_id)",
            // v107: quando la persona ha confermato con il codice l'email scelta nel profilo (NULL: email del login, impostata dal pannello o scelta prima della verifica)
            'email_verificata_il'  => "ADD COLUMN email_verificata_il DATETIME DEFAULT NULL",
            // v174: il numero a caso con cui le passkey riconoscono la persona (WebAuthn user.id): fisso per persona e diverso dall'id del database
            'passkey_handle'       => "ADD COLUMN passkey_handle VARCHAR(90) DEFAULT NULL",
        ],
        'abilitazioni_attesa' => [
            // v29: perimetro dell'abilitazione in attesa del primo accesso ('area', 'attivita', 'progetti', 'eventi' o un tipo di abilitazioni_ambito)
            'ambito' => "ADD COLUMN ambito VARCHAR(40) NOT NULL DEFAULT 'area'",
        ],
    ];
    }

    /**
     * Indici da sostituire nei database più vecchi: [tabella, indice di prima, ALTER che lo toglie e mette quello nuovo]. Si fa solo dove
     * l'indice di prima c'è ancora, in un ALTER solo: se non riesce resta tutto com'era e si riprova alla richiesta dopo.
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    public static function indici(): array
    {
        return [
            // v172: un dispositivo, più ruoli. Le righe di oggi restano: avevano l'impronta unica, quindi stanno anche nella chiave nuova
            ['push_sottoscrizioni', 'uq_endpoint', 'DROP INDEX uq_endpoint, ADD UNIQUE KEY uq_endpoint_ruolo (endpoint_hash, ruolo)'],
        ];
    }

    /**
     * 3. Tipi di colonna da correggere nei database più vecchi: [tabella, colonna, da correggere(tipo attuale), MODIFY].
     *
     * @return list<array{0: string, 1: string, 2: callable(string): bool, 3: string}>
     */
    public static function tipi(): array
    {
        return [
            // stato era ENUM senza 'annullata' (prima controllato in config.php a ogni richiesta)
            ['prenotazioni', 'stato', static fn (string $t): bool => str_contains($t, 'enum'), "MODIFY COLUMN stato VARCHAR(50) DEFAULT 'confermata'"],
            // matricola nata numerica, ma può contenere lettere (prima ALTER in saml_login.php a ogni login)
            ['utenti', 'matricola', static fn (string $t): bool => !str_contains($t, 'varchar'), 'MODIFY COLUMN matricola VARCHAR(50) DEFAULT NULL'],
            // v14: descrizione breve con formattazione (l'HTML è più lungo dei 300 caratteri visibili)
            ['eventi', 'descrizione_breve', static fn (string $t): bool => str_contains($t, 'varchar'), 'MODIFY COLUMN descrizione_breve TEXT DEFAULT NULL'],
            // v129: «modulo_amministrazione» è lungo 21 caratteri e non stava nei 20 del perimetro (tipo)
            ['abilitazioni_ambito', 'tipo', static fn (string $t): bool => $t === 'varchar(20)', 'MODIFY COLUMN tipo VARCHAR(40) NOT NULL'],
            // v161: lo stesso per chi aspetta il primo accesso, così anche «tutta l'Amministrazione» si può mettere in attesa
            ['abilitazioni_attesa', 'ambito', static fn (string $t): bool => $t === 'varchar(20)', "MODIFY COLUMN ambito VARCHAR(40) NOT NULL DEFAULT 'area'"],
            // v174: nel registro degli accessi c'è anche «rientro dall'app con passkey», che nei 20 non sta
            ['log_accessi', 'tipo', static fn (string $t): bool => $t === 'varchar(20)', "MODIFY COLUMN tipo VARCHAR(40) DEFAULT 'sso'"],
        ];
    }
}
