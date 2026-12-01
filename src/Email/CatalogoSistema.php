<?php

declare(strict_types=1);

namespace App\Email;

/** Le email di sistema e della Direzione: riepilogo «Da fare per te», riepilogo settimanale delle email e controllo del sito. Formato dei testi: vedi ModelliEmail. */
final class CatalogoSistema
{
    /** @return array<string, array<string, mixed>> */
    public static function modelli(): array
    {
        $D = 'Direzione e sistema · Riepiloghi e controlli';
        $m = static fn (string $nome, string $quando, string $a, array $sp, string $oggetto, string $corpo, ?string $bottone = null, ?string $colore = null): array => CatalogoEmail::m($D, $nome, $quando, $a, $sp, $oggetto, $corpo, $bottone, $colore);
        $raw = static fn (string $d, string $esempio = ''): array => ['d' => $d, 'esempio' => $esempio];

        return [
            'riepilogo_persone' => $m('«Da fare per te» (riepilogo settimanale)', 'Una volta a settimana (dal lunedì al venerdì, dalle 7), solo a chi ha qualcosa da fare; al Direttore anche il suo cruscotto.', 'Chi lavora nel portale (docenti, uffici, Direttore…)',
                ['quante' => ['d' => 'Quante cose, per l\'oggetto: «1 cosa» oppure «5 cose»', 'esempio' => '5 cose'], 'quante_testo' => ['d' => 'Quante cose per il testo: «1 cosa» oppure «4 cose»', 'esempio' => '4 cose'],
                    '!elenco' => $raw('Gli elenchi delle cose da fare per modulo (li prepara il portale)', '<h3>Pratiche (2)</h3><ul><li>Richiesta tesi di Maria Verdi</li></ul>'),
                    '!disiscrizione' => $raw('Frase con il link per non riceverlo più (la prepara il portale)', "<p style='font-size:12px;color:#64748b;'>Ricevi questa email una volta a settimana, solo quando c'è qualcosa da fare. <a href='#'>Non voglio più riceverla</a>.</p>")],
                'Da fare questa settimana: {{quante}}',
                "Buongiorno,\n\nquesta settimana ti aspettano **{{quante_testo}}** nel portale MyDiBEST.\n\n{{!elenco}}\n\n{{!disiscrizione}}",
                'Apri la tua Area personale', '#047857'),
            'riepilogo_agenda' => $m('«La tua settimana» (agenda del riepilogo settimanale)', 'Una volta a settimana, solo se l\'amministratore ha acceso il riepilogo con l\'agenda, a chi ha qualcosa in agenda ma nulla da fare.', 'Chi ha eventi, aule o appuntamenti nei sette giorni a venire (studenti compresi)',
                ['quante' => ['d' => 'Quanti appuntamenti: «1 appuntamento» oppure «3 appuntamenti»', 'esempio' => '3 appuntamenti'],
                    '!elenco' => $raw('L\'agenda dei sette giorni (la prepara il portale)', '<h3>Questa settimana in agenda (3)</h3><ul><li>Open day DiBEST</li></ul>'),
                    '!disiscrizione' => $raw('Frase con il link per non riceverlo più (la prepara il portale)', "<p style='font-size:12px;color:#64748b;'>Ricevi questa email una volta a settimana. <a href='#'>Non voglio più riceverla</a>.</p>")],
                'La tua settimana: {{quante}} in agenda',
                "Buongiorno,\n\necco cosa hai in agenda nei prossimi sette giorni nel portale MyDiBEST.\n\n{{!elenco}}\n\n{{!disiscrizione}}",
                'Apri il tuo calendario', '#0d6efd'),
            'sistema_report_settimanale' => $m('Riepilogo settimanale delle email del portale', 'Una volta a settimana (primo cron del lunedì) o dal pulsante in Sistema.', 'Gli amministratori',
                ['simbolo' => ['d' => '⚠️ se ci sono problemi, altrimenti ✅', 'esempio' => '✅'], 'ok' => ['d' => 'Email accettate dal server', 'esempio' => '120'], 'ko' => ['d' => 'Email fallite', 'esempio' => '0'], 'data' => ['d' => 'Data e ora del riepilogo', 'esempio' => '15/03/2027 07:00'],
                    '!dettaglio' => $raw('Tabella delle email, errori raggruppati e stato del backup (li prepara il portale)', '<table><tr><td>✅ Accettate dal server</td><td><strong>120</strong></td></tr></table><p>Nessun invio fallito. 👍</p>')],
                '{{simbolo}} Riepilogo settimanale email MyDiBEST: {{ok}} inviate, {{ko}} fallite',
                "Riepilogo delle email inviate dal portale negli ultimi 7 giorni (fino al {{data}}).\n\n{{!dettaglio}}",
                'Apri il registro completo nel pannello'),
            'protocollo_iter_avviso' => $m('Titulus: un documento dell\'iter richiede attenzione', 'Titulus non avvia l\'iter «approva e firma», oppure il documento firmato che torna va controllato a mano.', 'L\'ufficio che segue il documento',
                ['situazione' => ['d' => 'Cosa è successo, in breve', 'esempio' => 'documento firmato da controllare'], 'documento' => ['d' => 'L\'oggetto del documento', 'esempio' => 'Convenzione con il Liceo Fermi'],
                    'motivo' => ['d' => 'Il motivo, con il messaggio di Titulus', 'esempio' => 'Il file in Titulus non è un PDF.']],
                'Titulus: {{situazione}}',
                "**{{situazione}}**\n\nDocumento: {{documento}}\n\n{{motivo}}"),
            'sistema_backup' => $m('Esito del backup', 'Il cron del backup, ogni settimana o ogni giorno, manda l\'esito. Il database non è mai allegato.', 'Gli indirizzi scritti in BACKUP_EMAIL',
                ['data' => ['d' => 'Data del backup', 'esempio' => '15/03/2027'], 'data_ora' => ['d' => 'Data e ora del backup', 'esempio' => '15/03/2027 03:00'],
                    '!istruzioni' => $raw('Dov\'è la copia del database, oppure l\'avviso che sul NAS manca (lo prepara il portale)', '<p>La copia del database è sul NAS.</p>'),
                    '!esito' => $raw('Esito del backup di oggi, riga per riga (lo prepara il portale)', "<p style='color:#64748b;font-size:13px;'>Esito del backup di oggi:<br>✅ Database salvato</p>")],
                'Backup MyDiBEST - {{data}}',
                "Backup del portale MyDiBEST del **{{data_ora}}**.\n\n{{!istruzioni}}\n\n{{!esito}}"),
            'sistema_backup_problemi' => $m('Backup con problemi', 'Il backup ha avuto problemi.', 'Gli amministratori',
                ['data_ora' => ['d' => 'Data e ora del backup', 'esempio' => '15/03/2027 03:00'], '!elenco' => $raw('Elenco dei problemi (lo prepara il portale)', '<ul><li>NAS non raggiungibile</li></ul>')],
                '⚠️ Backup MyDiBEST: problemi da controllare',
                "Il backup del portale MyDiBEST del **{{data_ora}}** ha avuto dei problemi:\n\n{{!elenco}}\n\nDettagli e stato nel pannello, in Sistema Email & Backup.",
                'Apri Sistema Email & Backup'),
            // Cambio dell'email del profilo (src/Auth/VerificaEmail): il codice al nuovo indirizzo e l'avviso al vecchio
            'profilo_codice_email' => CatalogoEmail::m('Profilo · Email della persona', 'Codice per confermare la nuova email', 'Una persona scrive una nuova email nel suo profilo.', 'Il nuovo indirizzo scelto dalla persona',
                ['codice' => ['d' => 'Il codice di 6 cifre', 'esempio' => '482913'], 'minuti' => ['d' => 'Per quanti minuti vale il codice', 'esempio' => '30']],
                'Codice per confermare la tua email',
                "Hai chiesto di usare questo indirizzo come email del tuo profilo sul portale MyDiBEST.\n\nIl codice per confermarlo è: **{{codice}}**\n\nScrivilo nella pagina del profilo entro {{minuti}} minuti. Se non sei stato tu, ignora questo messaggio: l'email del profilo non cambia."),
            'profilo_email_cambiata' => CatalogoEmail::m('Profilo · Email della persona', 'Avviso: l\'email del profilo è cambiata', 'La persona ha confermato con il codice una nuova email.', 'Il vecchio indirizzo della persona',
                ['email' => ['d' => 'La nuova email', 'esempio' => 'mario.rossi@gmail.com']],
                'L\'email del tuo profilo è cambiata',
                "L'email del tuo profilo sul portale MyDiBEST è stata cambiata in **{{email}}**.\n\nSe non sei stato tu, scrivi subito all'assistenza del portale."),
            'sistema_amministratore' => $m('Amministratori: qualcuno è entrato o uscito', 'Una persona diventa amministratore del portale, oppure smette di esserlo (pagina Utenti o Revisione dei permessi).', 'Tutti gli amministratori, anche chi è appena stato tolto',
                ['persona' => ['d' => 'La persona (nome ed email)', 'esempio' => 'Maria Verdi (maria.verdi@unical.it)'], 'cosa' => ['d' => 'Cosa è successo: «è ora amministratore del portale» o «non è più amministratore del portale»', 'esempio' => 'è ora amministratore del portale'],
                    'chi' => ['d' => 'Chi ha fatto la modifica', 'esempio' => 'Mario Rossi'], 'data_ora' => ['d' => 'Quando', 'esempio' => '15/03/2027 10:30']],
                'Amministratori del portale: {{persona}} {{cosa}}',
                "**{{persona}}** {{cosa}} MyDiBEST.\n\nModifica fatta da **{{chi}}** il {{data_ora}}.\n\nSe non te l'aspettavi, controlla subito chi sono gli amministratori nella pagina Utenti.",
                'Apri Utenti e abilitazioni'),
            'sistema_revisione_permessi' => $m('Revisione dei permessi da fare', "L'ultima revisione dei permessi ha più di 6 mesi (al massimo un'email ogni 7 giorni, finché non si chiude la revisione).", 'Gli amministratori',
                ['ultima' => ['d' => "Quando è stata chiusa l'ultima revisione, o «mai»", 'esempio' => '15/09/2026']],
                'Revisione dei permessi da fare',
                "È ora di controllare chi ha permessi nel portale MyDiBEST. Ultima revisione: **{{ultima}}**.\n\nNella pagina si conferma o si toglie ogni permesso, e alla fine si preme «Revisione finita».",
                'Apri la revisione dei permessi'),
            'sistema_email_prova' => $m('Email di prova della configurazione', 'Si preme «Invia email di prova» in Sistema.', "L'indirizzo scelto da chi prova", ['data_ora' => ['d' => "Data e ora della prova", 'esempio' => '15/03/2027 10:30']],
                'Email di prova - MyDiBEST',
                "Questa è un'email di prova inviata dal pannello **Sistema Email** il {{data_ora}}.\n\nSe la ricevi, la configurazione SMTP funziona."),
            'sistema_controllo_problemi' => $m('Controllo del sito: problemi rilevati', 'Il controllo automatico trova problemi (al massimo una volta al giorno per gli stessi problemi).', 'Gli amministratori',
                ['quanti' => ['d' => 'Quanti problemi', 'esempio' => '2'], '!elenco' => $raw('Elenco dei problemi (lo prepara il portale)', '<ul><li>Spazio su disco quasi esaurito</li></ul>')],
                'Portale MyDiBEST: {{quanti}} problemi rilevati',
                "Il controllo automatico del portale ha trovato **{{quanti}} problemi**:\n\n{{!elenco}}\n\nDettagli e nuovo controllo in Sistema → Controllo del sito.",
                'Apri il controllo del sito'),
            'sistema_controllo_ok' => $m('Controllo del sito: tutto a posto', 'Il controllo automatico non trova più i problemi segnalati prima.', 'Gli amministratori', [],
                'Portale MyDiBEST: tutto di nuovo a posto',
                'Il controllo automatico non trova più problemi. Dettagli in Sistema → Controllo del sito.',
                'Apri il controllo del sito'),
        ];
    }
}
