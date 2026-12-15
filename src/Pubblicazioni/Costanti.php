<?php

declare(strict_types=1);

namespace App\Pubblicazioni;

/** Valori fissi delle richieste di pubblicazione: stati, modalità di svolgimento, destinatari, limiti dei testi e cartella degli allegati. */
final class Costanti
{
    /**
     * Stati di una richiesta, nell'ordine in cui si mostrano: Da controllare → In attesa del Direttore → Approvata → In lavorazione → Pubblicata (oppure Respinta).
     * «ricevuta» è lo stato di sempre e si legge «Approvata»: le richieste di prima dell'approvazione non si toccano e valgono come approvate.
     * I due stati di attesa (STATI_DI_ATTESA) sono i due passaggi dell'approvazione: chi controlla e il Direttore. Se nessuno che controlla ha un account il controllo si salta. Ci stanno in VARCHAR(12): la colonna non si allarga.
     * «da_inoltrare» (v159) e «da_approvare» (il primo approvatore, v171-v178) non esistono più: le migrazioni v171 e v179 hanno spostato le richieste nello stato giusto.
     */
    public const STATI = [
        'da_rivedere' => 'Da controllare',
        'da_decidere' => 'In attesa del Direttore',
        'ricevuta' => 'Approvata',
        'lavorazione' => 'In lavorazione',
        'pubblicata' => 'Pubblicata',
        'respinta' => 'Respinta',
    ];

    /** Gli stati in cui una richiesta aspetta una decisione: non va nel file Excel, non si crea a mano, non si imposta né si toglie dalla scheda. */
    public const STATI_DI_ATTESA = ['da_rivedere', 'da_decidere'];

    /**
     * I due passaggi dell'approvazione, nell'ordine: stato di attesa => [nome del passaggio, chi lo fa, colonna di chi l'ha fatto, colonna di quando].
     * «decisa_*» è anche dove sta ogni rifiuto, di qualunque passaggio.
     */
    public const PASSAGGI = [
        'da_rivedere' => ['Controllo', 'chi controlla', 'rivista_da', 'rivista_il'],
        'da_decidere' => ['Direttore', 'il Direttore', 'decisa_da', 'decisa_il'],
    ];

    /**
     * Il passaggio che non c'è più (primo approvatore, v171-v178), nella stessa forma di PASSAGGI: serve solo a raccontare la storia delle richieste che l'hanno fatto
     * (colonne primo_*, o respinta_fase = questa chiave). Nessuna richiesta ci passa più.
     */
    public const FASE_PRIMO_OK = 'da_approvare';
    public const PRIMO_OK = ['Primo approvatore', 'il primo approvatore', 'primo_da', 'primo_il'];

    /**
     * Le cinque liste di persone dell'approvazione (tabella pubblicazioni_persone), nell'ordine del flusso: chi controlla e corregge, chi è informato all'invio
     * (ognuno con le voci di «A chi è rivolto» a cui è collegato: legge e basta), il Direttore (approvazione finale), chi lavora e chi è informato alla fine.
     * La chiave «approvatore» è di quando quelle persone davano il primo ok (v171-v178): resta nel database perché le persone e le loro voci non si sono spostate, ma non dà nessuna decisione.
     */
    public const RUOLI_PERSONE = [
        'revisore' => 'Chi controlla e corregge',
        'approvatore' => 'Informati all\'invio',
        'direttore' => 'Approvazione finale (Direttore)',
        'ufficio' => 'Chi lavora',
        'conoscenza' => 'Chi è informato',
    ];

    /** Lunghezza massima del motivo con cui si respinge una richiesta (la colonna respinta_motivo è VARCHAR(1000)). */
    public const MAX_MOTIVO = 1000;

    /** Modalità di svolgimento (colonna I dell'Excel). */
    public const MODALITA = [
        'presenza' => 'In presenza',
        'online' => 'Online',
        'mista' => 'Mista',
    ];

    /**
     * Le caselle «Evento rivolto a» del docente: campo della tabella => [etichetta, colonna dell'Excel che si precompila con «SI»].
     * Quello che il docente ha spuntato resta nei campi per_*; le colonne L, P, Q, R sono testo libero degli operatori.
     */
    public const DESTINATARI = [
        'per_cittadinanza' => ['Cittadinanza', 'l_dest_cittadinanza'],
        'per_studenti' => ['Studenti universitari', 'p_dest_studenti'],
        'per_docenti' => ['Docenti', 'q_dest_docenti'],
        'per_pta' => ['Personale tecnico amministrativo', 'r_dest_pta'],
    ];

    /** Origine della riga: dal form del docente o aggiunta a mano dal pannello. */
    public const ORIGINI = ['form', 'manuale'];

    /**
     * Caratteri massimi (testo senza formattazione, spazi inclusi). Sottotitolo, contenuto, allegati e immagini sono solo i valori di partenza delle
     * impostazioni (ImpostazioniPubblicazioni::INIZIALI): i limiti veri li legge ImpostazioniPubblicazioni::limiti(). Il titolo resta fisso.
     */
    public const MAX_SOTTOTITOLO = 75;
    public const MAX_CONTENUTO = 3000;
    /** Il testo per i social (v160): anche questo è solo il valore di partenza dell'impostazione. */
    public const MAX_SOCIAL_TESTO = 500;
    public const MAX_TITOLO = 300;
    /** Numero massimo di file per richiesta, di partenza: allegati (PDF/JPG/PNG) e immagini (JPG/PNG). */
    public const MAX_ALLEGATI = 10;
    public const MAX_IMMAGINI = 10;
    /** Lunghezza massima degli indirizzi dell'URL del docente, tutti insieme (la colonna url_docente è VARCHAR(1000)). */
    public const MAX_URL = 1000;
    /** Lunghezza massima di una colonna degli operatori (testo libero). */
    public const MAX_COLONNA = 2000;

    /** Cartella degli allegati (relativa alla radice del sito, bloccata al web). */
    public const CARTELLA = 'uploads/pubblicazioni/';

    /** L'ufficio comunicazione: l'indirizzo a cui scrivere per correzioni (email e pagine di chi invia). Le richieste NON arrivano qui: vanno alle liste di persone. */
    public const EMAIL_PREDEFINITA = 'comunicazione.dibest@unical.it';
}
