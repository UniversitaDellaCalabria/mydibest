<?php

declare(strict_types=1);

namespace App\Portale\Instradamento;

use App\Http\Rotta;
use App\Portale\Pagine\PaginaAllegatoPrenotazione;
use App\Portale\Pagine\PaginaAppChiSono;
use App\Portale\Pagine\PaginaAppAzioni;
use App\Portale\Pagine\PaginaAppDisponibilita;
use App\Portale\Pagine\PaginaAppEventi;
use App\Portale\Pagine\PaginaAppHome;
use App\Portale\Pagine\PaginaAppNotifiche;
use App\Portale\Pagine\PaginaAppPrenotazioniRisorse;
use App\Portale\Pagine\PaginaAppProfilo;
use App\Portale\Pagine\PaginaAppRisorse;
use App\Portale\Pagine\PaginaAppSos;
use App\Portale\Pagine\PaginaAppSosInterventi;
use App\Portale\Pagine\PaginaAppSosInvio;
use App\Portale\Pagine\PaginaAppSosSegnalazione;
use App\Portale\Pagine\PaginaApprovaPubblicazioni;
use App\Portale\Pagine\PaginaAppPubblicazioni;
use App\Portale\Pagine\PaginaConfermaIdentita;
use App\Portale\Pagine\PaginaContatti;
use App\Portale\Pagine\PaginaContattiPannello;
use App\Portale\Pagine\PaginaNumeriFsl;
use App\Portale\Pagine\PaginaScuoleFsl;
use App\Portale\Pagine\PaginaSos;
use App\Portale\Pagine\PaginaSosCartello;
use App\Portale\Pagine\PaginaSosPannello;
use App\Portale\Pagine\PaginaStampaRicevuta;
use App\Portale\Pagine\PaginaTelefonoCollegato;

/**
 * La tabella delle rotte del portale: una riga per pagina servita dal Nucleo (App\Http\Nucleo).
 *
 * Sta qui e non in src/Http perché è un ELENCO di pagine del portale: il meccanismo (src/Http) non deve conoscerle, e la prova di pulizia di
 * src/Http non ammette elenchi. Non porta permessi: chi apre una pagina del pannello lo dice PermessiPagine (la prova RotteTest verifica che
 * ogni rotta del pannello risolva a una pagina d'ingresso della mappa).
 *
 * Il percorso di una rotta è l'indirizzo vero del file di oggi, senza «.php» («admin/contatti», non «pannello/contatti»): il file vecchio resta
 * dov'è, come guscio di due righe, e nessun indirizzo cambia. Una rotta con un percorso a PROFONDITÀ DIVERSA da quella del suo file non
 * funzionerebbe finché header.php e admin_header.php hanno i link relativi (href="index.php" aprirebbe pannello/index.php): vedi la sezione
 * «Correzioni dopo la Fase 4» del piano. Una pagina nuova, senza file di oggi e senza layout, può avere il percorso che vuole (con almeno una «/»,
 * perché la regola del .htaccess lo mandi a nucleo.php).
 */
final class Rotte
{
    /** @return list<Rotta> */
    public static function elenco(): array
    {
        return [
            new Rotta('contatti', PaginaContatti::class, 'Contatti', 'pagine/contatti.php'),
            new Rotta('installa_iphone', \App\Portale\Pagine\PaginaInstallaIphone::class, 'Usa MyDiBEST sul tuo iPhone', 'pagine/installa_iphone.php'),
            new Rotta('installa_android', \App\Portale\Pagine\PaginaInstallaAndroid::class, 'Usa MyDiBEST sul tuo Android', 'pagine/installa_android.php'),
            new Rotta('conferma_identita', PaginaConfermaIdentita::class, 'Conferma che sei tu', 'pagine/conferma_identita.php'),
            new Rotta('collega_telefono', PaginaTelefonoCollegato::class, 'Resta collegato su questo telefono', 'pagine/collega_telefono.php'),
            new Rotta('approva_pubblicazioni', PaginaApprovaPubblicazioni::class, 'Richieste di pubblicazione da approvare', 'pagine/approva_pubblicazioni.php'),
            new Rotta('sos', PaginaSos::class, 'SOS assistenza didattica', 'pagine/sos.php'),
            new Rotta('sos_interventi', \App\Portale\Pagine\PaginaSosInterventi::class, 'SOS aule · Interventi', 'pagine/sos_interventi.php'),
            new Rotta('admin/contatti', PaginaContattiPannello::class, 'Sito pubblico › Contatti', 'admin/contatti.php'),
            new Rotta('admin/pulsanti_telefono', \App\Portale\Pagine\PaginaPulsantiTelefono::class, 'Sito pubblico › Pulsanti «Cosa vuoi fare?»', 'admin/pulsanti_telefono.php'),
            new Rotta('admin/fsl', PaginaNumeriFsl::class, 'Formazione Scuola Lavoro › Numeri e report', 'admin/fsl.php'),
            new Rotta('admin/fsl_scuole', PaginaScuoleFsl::class, 'Formazione Scuola Lavoro › Scuole e convenzioni', 'admin/fsl_scuole.php'),
            new Rotta('admin/sos_aule', PaginaSosPannello::class, 'Amministrazione › SOS aule', 'admin/sos_aule.php'),
            new Rotta('admin/sos_cartello', PaginaSosCartello::class, 'Amministrazione › SOS aule › Cartelli', 'admin/sos_cartello.php'),
            new Rotta('admin/revisione_permessi', \App\Portale\Pagine\PaginaRevisionePermessi::class, 'Sistema › Revisione dei permessi', 'admin/revisione_permessi.php'),
            new Rotta('admin/rapporto_annuale', \App\Portale\Pagine\PaginaRapportoAnnuale::class, 'Sistema › Rapporto annuale', 'admin/rapporto_annuale.php'),
            new Rotta('admin/uso', \App\Portale\Pagine\PaginaUso::class, 'Sistema › Uso del portale', 'admin/uso.php'),
            new Rotta('admin/gestori', \App\Portale\Pagine\PaginaGestori::class, 'Persone e permessi › Chi gestisce cosa', 'admin/gestori.php'),
            new Rotta('stampa_ricevuta', PaginaStampaRicevuta::class, 'Ricevuta di prenotazione', 'pagine/stampa_ricevuta.php'),
            new Rotta('allegato_prenotazione', PaginaAllegatoPrenotazione::class, 'Allegato di una prenotazione', 'pagine/allegato_prenotazione.php'),
            new Rotta('i_miei_dati', \App\Portale\Pagine\PaginaIMieiDati::class, 'I miei dati', 'pagine/i_miei_dati.php'),
            new Rotta('notifiche', \App\Portale\Pagine\PaginaNotifiche::class, 'Notifiche', 'pagine/notifiche.php'),
            new Rotta('prenotazioni', \App\Portale\Pagine\PaginaPrenotazioni::class, 'Prenotazioni', 'pagine/prenotazioni.php'),
            new Rotta('risorsa_gestisci', \App\Portale\Pagine\PaginaGestisciRisorsa::class, 'Gestisci la risorsa', 'pagine/risorsa_gestisci.php'),
            new Rotta('richiesta_risorsa', \App\Portale\Pagine\PaginaRichiestaRisorsa::class, 'Richiesta a un laboratorio', 'pagine/richiesta_risorsa.php'),
            new Rotta('prenotazione_risorsa', \App\Portale\Pagine\PaginaPrenotazioneRisorsa::class, 'Scheda di una prenotazione', 'pagine/prenotazione_risorsa.php'),
            new Rotta('prenotazione_mezzo',\App\Portale\Pagine\PaginaMezzo::class, 'Ritiro e riconsegna di un mezzo', 'pagine/prenotazione_mezzo.php'),
            new Rotta('diario_bordo', \App\Portale\Pagine\PaginaDiarioBordo::class, 'Diario di bordo', 'pagine/diario_bordo.php'),
            new Rotta('richiesta_allegato', \App\Portale\Pagine\PaginaAllegatoRichiestaRisorsa::class, 'Allegato di una richiesta', 'pagine/richiesta_allegato.php'),
            new Rotta('prenotazione_risorsa_allegato', \App\Portale\Pagine\PaginaAllegatoPrenotazioneRisorsa::class, 'Allegato di un messaggio di una prenotazione', 'pagine/prenotazione_risorsa_allegato.php'),
            // «Fai subito» di «Il mio lavoro»: i pulsanti dell'area personale. Solo POST, con il token; il permesso si ricontrolla sulla singola riga
            new Rotta('azione_rapida', \App\Portale\Pagine\PaginaAzioneRapida::class, 'Azione rapida', 'pagine/azione_rapida.php'),
            // Statistiche d'uso: riceve da assets/js/uso.js (navigator.sendBeacon) l'apertura di una pagina o il clic su un pulsante
            new Rotta('conta_uso', \App\Portale\Pagine\PaginaContaUso::class, 'Conteggio d\'uso', 'pagine/conta_uso.php',
                senzaCsrf: 'sendBeacon non porta il token: aumenta solo un contatore, non tocca dati di nessuno e accetta solo richieste dello stesso sito'),
            // API dell'app Android: JSON, senza pagina di prima e senza guscio (il .htaccess le manda a nucleo.php); la versione sta nell'indirizzo
            new Rotta('api/app/v1/chi-sono', PaginaAppChiSono::class, 'App: chi sono', 'api/app/v1/chi-sono.php'),
            new Rotta('api/app/v1/home', PaginaAppHome::class, 'App: home', 'api/app/v1/home.php'),
            new Rotta('api/app/v1/azioni', PaginaAppAzioni::class, 'App: azioni della Home', 'api/app/v1/azioni.php'),
            new Rotta('api/app/v1/notifiche', PaginaAppNotifiche::class, 'App: notifiche', 'api/app/v1/notifiche.php'),
            new Rotta('api/app/v1/eventi', PaginaAppEventi::class, 'App: i miei eventi', 'api/app/v1/eventi.php'),
            new Rotta('api/app/v1/risorse', PaginaAppRisorse::class, 'App: risorse prenotabili', 'api/app/v1/risorse.php'),
            new Rotta('api/app/v1/risorse/disponibilita', PaginaAppDisponibilita::class, 'App: orari di una risorsa', 'api/app/v1/risorse/disponibilita.php'),
            new Rotta('api/app/v1/risorse/prenotazioni', PaginaAppPrenotazioniRisorse::class, 'App: prenotazioni di risorse', 'api/app/v1/risorse/prenotazioni.php'),
            new Rotta('api/app/v1/sos', PaginaAppSos::class, 'App: SOS aula', 'api/app/v1/sos.php'),
            new Rotta('api/app/v1/sos/invia', PaginaAppSosInvio::class, 'App: invio SOS', 'api/app/v1/sos/invia.php'),
            new Rotta('api/app/v1/sos/segnalazione', PaginaAppSosSegnalazione::class, 'App: stato di un SOS', 'api/app/v1/sos/segnalazione.php'),
            new Rotta('api/app/v1/sos/interventi', PaginaAppSosInterventi::class, 'App: interventi SOS', 'api/app/v1/sos/interventi.php'),
            new Rotta('api/app/v1/pubblicazioni', PaginaAppPubblicazioni::class, 'App: richieste di pubblicazione', 'api/app/v1/pubblicazioni.php'),
            new Rotta('api/app/v1/profilo', PaginaAppProfilo::class, 'App: profilo', 'api/app/v1/profilo.php'),
        ];
    }
}
