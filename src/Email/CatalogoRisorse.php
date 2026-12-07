<?php

declare(strict_types=1);

namespace App\Email;

/** Le email delle prenotazioni di risorse (aule, laboratori, auto): a chi prenota, ai gestori e ai responsabili. Formato dei testi: vedi ModelliEmail. */
final class CatalogoRisorse
{
    /** @return array<string, array<string, mixed>> */
    public static function modelli(): array
    {
        $P = 'Risorse · A chi prenota';
        $G = 'Risorse · Ai gestori e ai responsabili';
        $m = static fn (string $g, string $nome, string $quando, string $a, array $sp, string $oggetto, string $corpo, ?string $bottone = null): array => CatalogoEmail::m($g, $nome, $quando, $a, $sp, $oggetto, $corpo, $bottone);
        $raw = static fn (string $d, string $esempio = ''): array => ['d' => $d, 'esempio' => $esempio];
        $nome = ['d' => 'Nome e cognome di chi ha prenotato', 'esempio' => 'Maria Verdi'];
        $risorsa = ['d' => 'Nome della risorsa', 'esempio' => 'Aula Magna'];
        $quando = ['d' => 'Data e ora della prenotazione', 'esempio' => 'lunedì 15/03/2027, 10:00–12:00'];
        $pren = [
            'nome' => $nome, 'risorsa' => $risorsa,
            'luogo_testo' => ['d' => 'Il luogo tra parentesi (vuoto se non c\'è)', 'esempio' => ' (Cubo 15B)'],
            '!elenco' => $raw('Elenco delle date prenotate con il codice (lo prepara il portale)', '<ul><li>lunedì 15/03/2027, 10:00–12:00 · codice <strong>R-123</strong></li></ul>'),
            '!motivo' => $raw('Il motivo, se è stato scritto (vuoto altrimenti)', '<p>Motivo: riunione di corso.</p>'),
            '!dettagli' => $raw('Quantità e risposte ai campi della risorsa (vuoto se non ce ne sono)', ''),
            '!saltate' => $raw('Date non prenotate perché non disponibili (vuoto se non ce ne sono)', ''),
            '!ics' => $raw('Pulsante «Aggiungi al calendario» (.ics)', "<p><a href='#' style='background:#334155;color:#fff;padding:8px 14px;text-decoration:none;border-radius:4px;font-weight:bold;'>📥 Aggiungi al calendario (.ics)</a></p>"),
        ];
        $senzaIcs = array_diff_key($pren, ['!ics' => 1]);
        $coda = "Le tue prenotazioni sono nella tua Area personale, dove puoi anche annullarle.";
        $corpo = static fn (string $titolo, string $extra = '', bool $ics = true): string => "Gentile **{{nome}}**,\n\n**$titolo**: {{risorsa}}{{luogo_testo}}.\n\n{{!elenco}}\n\n{{!motivo}}\n\n{{!dettagli}}\n\n{{!saltate}}\n\n" . ($extra !== '' ? "$extra\n\n" : '') . ($ics ? "{{!ics}}\n\n" : '') . $coda;
        $btn = "Apri l'Area personale";
        $gest = [
            'persona' => ['d' => 'Nome e cognome di chi ha prenotato', 'esempio' => 'Maria Verdi'], 'email' => ['d' => 'Email di chi ha prenotato', 'esempio' => 'maria.verdi@studenti.unical.it'],
            'risorsa' => $risorsa, 'quando' => $quando, 'quando_breve' => ['d' => 'Data e ora in breve', 'esempio' => '15/03 10:00'],
            'altre_date' => ['d' => 'Se la serie ha più date: « e altre N date (ogni settimana)» (vuoto altrimenti)', 'esempio' => ' e altre 3 date (ogni settimana)'],
            '!motivo' => $raw('Il motivo, se è stato scritto (vuoto altrimenti)', ''), '!dettagli' => $raw('Quantità e risposte ai campi della risorsa (vuoto se non ce ne sono)', ''),
        ];

        // v163: le richieste ai laboratori a campioni: i segnaposto, scelti modello per modello con $rq(...)
        $tuttiRq = [
            'nome' => $nome, 'persona' => ['d' => 'Nome e cognome di chi ha fatto la richiesta', 'esempio' => 'Maria Verdi'],
            'email' => ['d' => 'Email di chi ha fatto la richiesta', 'esempio' => 'maria.verdi@studenti.unical.it'], 'autore' => ['d' => 'Chi ha scritto il messaggio', 'esempio' => 'Maria Verdi'],
            'risorsa' => $risorsa, 'titolo' => ['d' => 'Cosa si chiede, in breve', 'esempio' => 'Analisi XRF di 6 campioni di roccia'],
            'codice' => ['d' => 'Il codice della richiesta', 'esempio' => 'RQ-1A2B3C4D'], 'campioni' => ['d' => 'Quanti campioni', 'esempio' => '6'],
            'consegna' => ['d' => 'La data di consegna stimata dal laboratorio', 'esempio' => '15/03/2027'], 'data_prima' => ['d' => 'La data stimata prima del cambio', 'esempio' => '20/03/2027'],
            'motivo' => ['d' => 'Il motivo scritto da chi ha respinto', 'esempio' => 'Strumento fermo fino a settembre.'],
            '!descrizione' => $raw('La descrizione scritta da chi chiede (vuota se non c\'è)', '<blockquote>Campioni di roccia da analizzare.</blockquote>'),
            '!dettagli' => $raw('Le risposte ai campi della risorsa (vuoto se non ce ne sono)', ''),
            '!nota' => $raw('La nota scritta in più, se c\'è (vuota altrimenti)', '<blockquote>Portare i campioni già polverizzati.</blockquote>'),
            '!messaggio' => $raw('Il testo del messaggio (e il nome del file allegato, se c\'è)', '<blockquote>Possiamo portare i campioni giovedì?</blockquote>'),
            '!cambiamenti' => $raw('Cosa è cambiato, con il prima e il dopo (lo prepara il portale)', '<ul><li>Campioni: <s>6</s> → <strong>8</strong></li></ul>'),
        ];
        $rq = static fn (string ...$chiavi): array => array_intersect_key($tuttiRq, array_flip($chiavi));
        $btnRq = 'Apri la richiesta';

        // v168: le prenotazioni a orario che chi gestisce modifica, e i messaggi sulla scheda della prenotazione
        $tuttiPm = [
            'nome' => $nome, 'autore' => ['d' => 'Chi ha scritto il messaggio', 'esempio' => 'Gino Rossi'], 'risorsa' => $risorsa,
            'codice' => ['d' => 'Il codice della prenotazione', 'esempio' => 'RS-1A2B3C4D'], 'quando' => $quando,
            '!cambiamenti' => $raw('Cosa è cambiato, con il prima e il dopo (lo prepara il portale)', '<ul><li>Quando: <s>lunedì 15/03/2027, 10:00–11:00</s> → <strong>martedì 16/03/2027, 10:00–12:00</strong></li></ul>'),
            '!nota' => $raw('La nota scritta da chi ha modificato, se c\'è (vuota altrimenti)', '<blockquote>Lo strumento è libero solo martedì.</blockquote>'),
            '!messaggio' => $raw('Il testo del messaggio (e il nome del file allegato, se c\'è)', '<blockquote>Per le analisi ci vogliono circa dieci giorni.</blockquote>'),
        ];
        $pm = static fn (string ...$chiavi): array => array_intersect_key($tuttiPm, array_flip($chiavi));
        $btnPm = 'Apri la prenotazione';

        return [
            'risorsa_registrata' => $m($P, 'Prenotazione confermata', 'Chi prenota una risorsa con conferma immediata.', 'Chi ha prenotato', $pren,
                'Prenotazione confermata: {{risorsa}}', $corpo('Prenotazione confermata'), $btn),
            'risorsa_in_attesa' => $m($P, 'Richiesta ricevuta, in attesa di approvazione', 'Chi prenota una risorsa che richiede l\'approvazione del gestore.', 'Chi ha prenotato', $pren,
                'Richiesta ricevuta, in attesa di approvazione: {{risorsa}}', $corpo('Richiesta ricevuta, in attesa di approvazione', "Riceverai un'email quando la richiesta sarà approvata."), $btn),
            'risorsa_approvata' => $m($P, 'Prenotazione approvata', 'Il gestore approva la richiesta.', 'Chi ha prenotato', $pren,
                'Prenotazione approvata: {{risorsa}}', $corpo('Prenotazione approvata'), $btn),
            'risorsa_rifiutata' => $m($P, 'Prenotazione non approvata', 'Chi gestisce la risorsa rifiuta la richiesta, scrivendo il motivo.', 'Chi ha prenotato',
                $senzaIcs + ['!nota' => $raw('Il motivo scritto da chi ha rifiutato (vuoto se non c\'è)', '<p>Motivo:<strong>Strumento fermo per manutenzione.</strong></p>')],
                'Prenotazione non approvata: {{risorsa}}', $corpo('Prenotazione non approvata', '{{!nota}}', false), $btn),
            'risorsa_annullata_gestore' => $m($P, 'Prenotazione annullata dal gestore', 'Chi gestisce la risorsa (gestore o referente) annulla una prenotazione.', 'Chi ha prenotato',
                $senzaIcs + ['!nota' => $raw('La nota scritta da chi ha annullato, se c\'è (vuota altrimenti)', '<p>Nota di chi gestisce la risorsa: <strong>Strumento fermo per manutenzione.</strong></p>')],
                'Prenotazione annullata: {{risorsa}}', $corpo('Prenotazione annullata', '{{!nota}}', false), $btn),
            'risorsa_promemoria' => $m($P, 'Promemoria della prenotazione (automatico)', 'Il cron avvisa il giorno prima della prenotazione.', 'Chi ha prenotato', $pren,
                'Promemoria: prenotazione di domani: {{risorsa}}', $corpo('Promemoria: prenotazione di domani'), $btn),
            'risorsa_slot_libero' => $m($P, "Si è liberato uno slot (lista d'attesa)", "Una prenotazione viene annullata e la persona in coda riceve l'avviso.", "Chi è in lista d'attesa",
                ['nome' => $nome, 'risorsa' => $risorsa, 'quando' => $quando, 'quando_breve' => ['d' => 'Data e ora in breve', 'esempio' => '15/03 10:00'], 'ore' => ['d' => "Ore a disposizione per prenotare", 'esempio' => '24']],
                'Si è liberato uno slot: {{risorsa}} – {{quando_breve}}',
                "Gentile **{{nome}}**,\n\nsi è liberato lo slot per cui eri in lista d'attesa: **{{risorsa}}**, {{quando}}.\n\nHai tempo fino a circa {{ore}} ore per prenotarlo: poi l'avviso passa alla persona successiva in coda. Lo slot non resta riservato, quindi conviene non aspettare.",
                'Prenota ora'),
            // D3: uno al giorno finché il viaggio non ha una tratta (al massimo 10); dal terzo anche a chi gestisce il mezzo (risorsa_diario_gestori)
            'risorsa_diario' => $m($P, 'Diario di bordo da compilare (automatico)', 'Il cron, alla fine del viaggio (dopo 2 ore) e poi una volta al giorno finché il diario non ha almeno una tratta, per al massimo 10 giorni.', 'Chi ha prenotato e i co-conducenti',
                ['nome' => $nome, 'risorsa' => $risorsa, 'quando' => $quando, '!copia' => $raw('Dal terzo promemoria: la riga che dice che l\'avviso va anche a chi gestisce il mezzo (vuota prima)', '<p>Da oggi questo promemoria arriva in copia anche a chi gestisce il mezzo.</p>')],
                'Diario di bordo da compilare: {{risorsa}}',
                "Gentile **{{nome}}**,\n\nhai usato **{{risorsa}}** ({{quando}}): ti chiediamo di compilare il **diario di bordo** del viaggio (da dove sei partito, dove sei arrivato, i km). Chi ha indicato altri conducenti può compilarlo anche da loro.\n\n**Finché non lo compili non puoi prenotare di nuovo i mezzi del Dipartimento.** Ti scriviamo ogni giorno finché il diario non c'è.\n\n{{!copia}}",
                'Compila il diario di bordo'),

            // v164: mezzi prenotati «dal… al…»: un'email al giorno finché il mezzo non è segnato come riconsegnato
            'risorsa_da_riconsegnare' => $m($P, 'Mezzo da riconsegnare (automatico)', 'Il cron, una volta al giorno, a chi ha prenotato un mezzo la cui prenotazione è finita da più di 2 ore senza che sia stata segnata la riconsegna.', 'Chi ha prenotato',
                ['nome' => $nome, 'risorsa' => $risorsa, 'quando' => $quando],
                'Hai riconsegnato il mezzo? {{risorsa}}',
                "Gentile **{{nome}}**,

la tua prenotazione di **{{risorsa}}** ({{quando}}) è finita, ma non risulta ancora la **riconsegna**.

Se hai già riportato il mezzo, apri la prenotazione e scrivi i km letti al contachilometri: così torna libero per gli altri e l'avviso non ti arriva più. Se ti serve ancora, scrivi a chi gestisce il mezzo.",
                'Segna la riconsegna'),

            'risorsa_gestori_nuova' => $m($G, 'Nuova prenotazione', 'Qualcuno prenota una risorsa (conferma immediata).', 'I gestori e i responsabili della risorsa', $gest,
                'Nuova prenotazione: {{risorsa}} – {{quando_breve}}',
                "**{{persona}}** ({{email}}) ha prenotato **{{risorsa}}**: {{quando}}{{altre_date}}.\n\n{{!motivo}}\n\n{{!dettagli}}", 'Apri le prenotazioni'),
            'risorsa_gestori_da_approvare' => $m($G, 'Richiesta da approvare', 'Qualcuno chiede di prenotare una risorsa che richiede approvazione.', 'I gestori e i responsabili della risorsa', $gest,
                'Da approvare: {{risorsa}} – {{quando_breve}}',
                "**{{persona}}** ({{email}}) chiede di prenotare **{{risorsa}}**: {{quando}}{{altre_date}}.\n\n{{!motivo}}\n\n{{!dettagli}}", 'Approva o rifiuta'),
            'risorsa_gestori_annullata' => $m($G, 'Prenotazione annullata da chi aveva prenotato', 'Chi aveva prenotato annulla.', 'I gestori e i responsabili della risorsa', $gest,
                'Annullata: {{risorsa}} – {{quando_breve}}',
                "**{{persona}}** ({{email}}) ha annullato la prenotazione **{{risorsa}}**: {{quando}}{{altre_date}}.\n\n{{!motivo}}\n\n{{!dettagli}}", 'Apri le prenotazioni'),
            'risorsa_diario_gestori' => $m($G, 'Diario di bordo non compilato (automatico)', 'Dal terzo promemoria del diario a chi ha prenotato (uno al giorno, al massimo 10), la copia a chi gestisce il mezzo.', 'I responsabili e gli indirizzi di notifica del mezzo',
                ['persona' => $gest['persona'], 'email' => $gest['email'], 'risorsa' => $risorsa, 'quando' => $quando, 'codice' => ['d' => 'Il codice della prenotazione', 'esempio' => 'RS-1A2B3C4D'], 'numero' => ['d' => 'Quanti promemoria sono partiti, questo compreso', 'esempio' => '3']],
                'Diario di bordo non compilato: {{risorsa}} – {{persona}}',
                "**{{persona}}** ({{email}}) non ha ancora compilato il **diario di bordo** di **{{risorsa}}** ({{quando}}, {{codice}}): gli abbiamo scritto {{numero}} volte.\n\nFinché il diario non c'è non può prenotare di nuovo i mezzi del Dipartimento. Se il viaggio non è stato fatto, o se il diario lo scrivi tu, apri la scheda del viaggio.", 'Apri la scheda del viaggio'),
            'risorsa_scadenza_in_arrivo' => $m($G, 'Scadenza in arrivo', 'Il cron avvisa prima della scadenza di una voce della risorsa (assicurazione, revisione…).', 'I responsabili e gli indirizzi di notifica della risorsa',
                ['voce' => ['d' => 'Nome della scadenza', 'esempio' => 'Assicurazione'], 'risorsa' => $risorsa, 'data' => ['d' => 'Data di scadenza', 'esempio' => '30/06/2027'], '!note' => $raw('Le note della scadenza (vuote se non ci sono)', '')],
                'In scadenza: {{voce}} – {{risorsa}}',
                "**{{voce}}** di **{{risorsa}}** scade il {{data}}.\n\n{{!note}}\n\nQuando è stata rinnovata inserisci la nuova data dal cruscotto della risorsa, così l'avviso si azzera.", 'Apri il cruscotto'),
            'risorsa_scadenza_scaduta' => $m($G, 'Scadenza superata', 'Il cron avvisa quando la scadenza è passata.', 'I responsabili e gli indirizzi di notifica della risorsa',
                ['voce' => ['d' => 'Nome della scadenza', 'esempio' => 'Assicurazione'], 'risorsa' => $risorsa, 'data' => ['d' => 'Data di scadenza', 'esempio' => '30/06/2027'], '!note' => $raw('Le note della scadenza (vuote se non ci sono)', '')],
                'Scaduta: {{voce}} – {{risorsa}}',
                "**{{voce}}** di **{{risorsa}}** è scaduta il {{data}}.\n\n{{!note}}\n\nQuando è stata rinnovata inserisci la nuova data dal cruscotto della risorsa, così l'avviso si azzera.", 'Apri il cruscotto'),

            // v163: laboratori a campioni. Le richieste di lavorazione (richiesta_risorsa.php): a chi chiede, e a chi gestisce la risorsa
            'risorsa_richiesta_presa_in_carico' => $m($P, 'Richiesta presa in carico (laboratorio a campioni)', 'Il laboratorio prende in carico la richiesta e indica quando pensa di consegnare.', 'Chi ha fatto la richiesta', $rq('nome', 'risorsa', 'titolo', 'codice', 'consegna', '!nota'),
                'Richiesta presa in carico: {{risorsa}}',
                "Gentile **{{nome}}**,\n\nla tua richiesta **{{titolo}}** ({{codice}}) per **{{risorsa}}** è stata **presa in carico**.\n\nConsegna stimata: **{{consegna}}**.\n\n{{!nota}}\n\nSe i tempi cambiano ti avvisiamo; puoi scrivere al laboratorio dalla pagina della richiesta.", $btnRq),
            'risorsa_richiesta_stima_cambiata' => $m($P, 'Stima di consegna cambiata (laboratorio a campioni)', 'Il laboratorio cambia la data di consegna stimata.', 'Chi ha fatto la richiesta', $rq('nome', 'risorsa', 'titolo', 'codice', 'consegna', 'data_prima', '!nota'),
                'Consegna stimata cambiata: {{risorsa}}',
                "Gentile **{{nome}}**,\n\nper la tua richiesta **{{titolo}}** ({{codice}}) la consegna stimata è passata dal {{data_prima}} al **{{consegna}}**.\n\n{{!nota}}", $btnRq),
            'risorsa_richiesta_in_lavorazione' => $m($P, 'Richiesta in lavorazione (laboratorio a campioni)', 'Il laboratorio comincia a lavorare i campioni.', 'Chi ha fatto la richiesta', $rq('nome', 'risorsa', 'titolo', 'codice', 'consegna', '!nota'),
                'In lavorazione: {{risorsa}}',
                "Gentile **{{nome}}**,\n\nil laboratorio ha cominciato a lavorare la tua richiesta **{{titolo}}** ({{codice}}).\n\nConsegna stimata: **{{consegna}}**.\n\n{{!nota}}", $btnRq),
            'risorsa_richiesta_pronta' => $m($P, 'Richiesta pronta (laboratorio a campioni)', 'Il laboratorio ha finito: i risultati o i campioni sono pronti.', 'Chi ha fatto la richiesta', $rq('nome', 'risorsa', 'titolo', 'codice', '!nota'),
                'Pronta: {{risorsa}}',
                "Gentile **{{nome}}**,\n\nla tua richiesta **{{titolo}}** ({{codice}}) per **{{risorsa}}** è **pronta**.\n\n{{!nota}}\n\nQuando hai ritirato quanto serve puoi chiuderla dalla pagina della richiesta.", $btnRq),
            'risorsa_richiesta_respinta' => $m($P, 'Richiesta respinta (laboratorio a campioni)', 'Il laboratorio non può accettare la richiesta e ne spiega il motivo.', 'Chi ha fatto la richiesta', $rq('nome', 'risorsa', 'titolo', 'codice', 'motivo'),
                'Richiesta respinta: {{risorsa}}',
                "Gentile **{{nome}}**,\n\nla tua richiesta **{{titolo}}** ({{codice}}) per **{{risorsa}}** non è stata accettata.\n\nMotivo: **{{motivo}}**.", $btnRq),
            'risorsa_richiesta_msg_referente' => $m($P, 'Messaggio dal laboratorio (laboratorio a campioni)', 'Chi gestisce il laboratorio scrive un messaggio sulla richiesta.', 'Chi ha fatto la richiesta', $rq('nome', 'autore', 'risorsa', 'titolo', 'codice', '!messaggio'),
                'Messaggio dal laboratorio: {{risorsa}}',
                "Gentile **{{nome}}**,\n\n**{{autore}}** ha scritto sulla tua richiesta **{{titolo}}** ({{codice}}):\n\n{{!messaggio}}\n\nPuoi rispondere dalla pagina della richiesta.", $btnRq),

            'risorsa_richiesta_modificata' => $m($P, 'Richiesta modificata dal laboratorio (laboratorio a campioni)', 'Chi gestisce il laboratorio cambia servizi, quantità, campioni o la consegna stimata di una richiesta.', 'Chi ha fatto la richiesta', $rq('nome', 'risorsa', 'titolo', 'codice', '!cambiamenti', '!nota'),
                'Richiesta modificata: {{risorsa}}',
                "Gentile **{{nome}}**,\n\nil laboratorio ha modificato la tua richiesta **{{titolo}}** ({{codice}}) per **{{risorsa}}**.\n\nCosa è cambiato:\n\n{{!cambiamenti}}\n\n{{!nota}}\n\nPuoi scrivere al laboratorio dalla pagina della richiesta.", $btnRq),

            'risorsa_modificata' => $m($P, 'Prenotazione modificata da chi gestisce la risorsa', 'Chi gestisce la risorsa cambia quando, il motivo, i servizi o i campi di una prenotazione.', 'Chi ha prenotato', $pm('nome', 'risorsa', 'codice', 'quando', '!cambiamenti', '!nota'),
                'Prenotazione modificata: {{risorsa}}',
                "Gentile **{{nome}}**,\n\nchi gestisce **{{risorsa}}** ha modificato la tua prenotazione ({{codice}}). Adesso è: **{{quando}}**.\n\nCosa è cambiato:\n\n{{!cambiamenti}}\n\n{{!nota}}\n\nSe non va bene puoi scrivere a chi gestisce la risorsa dalla pagina della prenotazione, oppure annullarla.", $btnPm),
            'risorsa_msg_gestore' => $m($P, 'Messaggio da chi gestisce la risorsa (prenotazione)', 'Chi gestisce la risorsa scrive un messaggio sulla prenotazione.', 'Chi ha prenotato', $pm('nome', 'autore', 'risorsa', 'codice', 'quando', '!messaggio'),
                'Messaggio su una prenotazione: {{risorsa}}',
                "Gentile **{{nome}}**,\n\n**{{autore}}** ha scritto sulla tua prenotazione di **{{risorsa}}** ({{quando}}, {{codice}}):\n\n{{!messaggio}}\n\nPuoi rispondere dalla pagina della prenotazione.", $btnPm),

            'risorsa_richiesta_nuova' => $m($G, 'Nuova richiesta (laboratorio a campioni)', 'Qualcuno invia una richiesta di lavorazione per una risorsa a richiesta.', 'I referenti della risorsa (e i suoi indirizzi di notifica)', $rq('persona', 'email', 'risorsa', 'titolo', 'campioni', 'codice', '!descrizione', '!dettagli'),
                'Nuova richiesta: {{risorsa}} – {{titolo}}',
                "**{{persona}}** ({{email}}) ha inviato una richiesta a **{{risorsa}}**: **{{titolo}}**, {{campioni}} campioni ({{codice}}).\n\n{{!descrizione}}\n\n{{!dettagli}}\n\nPrendila in carico indicando quando pensi di consegnare.", 'Apri la richiesta'),
            'risorsa_richiesta_msg_richiedente' => $m($G, 'Messaggio di chi ha fatto la richiesta (laboratorio a campioni)', 'Chi ha fatto la richiesta scrive un messaggio.', 'I referenti della risorsa (e i suoi indirizzi di notifica)', $rq('autore', 'risorsa', 'titolo', 'codice', '!messaggio'),
                'Messaggio sulla richiesta: {{risorsa}} – {{titolo}}',
                "**{{autore}}** ha scritto sulla richiesta **{{titolo}}** ({{codice}}) per **{{risorsa}}**:\n\n{{!messaggio}}", 'Apri la richiesta'),
            'risorsa_msg_prenotante' => $m($G, 'Messaggio di chi ha prenotato (prenotazione)', 'Chi ha prenotato scrive un messaggio sulla propria prenotazione.', 'I referenti della risorsa (e i suoi indirizzi di notifica)', $pm('autore', 'risorsa', 'codice', 'quando', '!messaggio'),
                'Messaggio su una prenotazione: {{risorsa}} – {{autore}}',
                "**{{autore}}** ha scritto sulla prenotazione di **{{risorsa}}** ({{quando}}, {{codice}}):\n\n{{!messaggio}}", $btnPm),
            'risorsa_richiesta_annullata' => $m($G, 'Richiesta annullata da chi l\'aveva fatta (laboratorio a campioni)', 'Chi aveva fatto la richiesta la annulla.', 'I referenti della risorsa (e i suoi indirizzi di notifica)', $rq('persona', 'email', 'risorsa', 'titolo', 'codice', '!nota'),
                'Richiesta annullata: {{risorsa}} – {{titolo}}',
                "**{{persona}}** ({{email}}) ha annullato la richiesta **{{titolo}}** ({{codice}}) per **{{risorsa}}**.\n\n{{!nota}}", 'Apri la richiesta'),
        ];
    }
}
