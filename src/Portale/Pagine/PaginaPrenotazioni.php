<?php

declare(strict_types=1);

namespace App\Portale\Pagine;

use App\Auth\Sessione;
use App\Auth\UtenteRepository;
use App\Http\Pagina;
use App\Http\Richiesta;
use App\Http\Risposta;
use App\Http\Vista;
use App\Portale\Instradamento\SincronizzaAccesso;
use App\Risorse\AreePrenotabili;
use App\Risorse\PermessiRisorsa;

/**
 * La pagina «Prenotazioni» (prenotazioni.php, R11): da qui si arriva a laboratori, aule e parco auto. È un FILE: la cartella /prenotazioni/ di LibreBooking è un'altra cosa e non si tocca
 * (a gennaio 2027, quando LibreBooking si spegne, quell'indirizzo rimanderà qui).
 *
 * Mostra le aree di tipo «calendario» divise per tipo di risorsa (App\Risorse\AreePrenotabili): ogni area con il suo sottotitolo, il numero di risorse di quel tipo e il link alla sua
 * pagina; le nascoste, con l'etichetta «Nascosta», solo a chi le gestisce. In alto, a chi ha fatto l'accesso, «Le mie prenotazioni e richieste» e, a chi gestisce almeno una risorsa,
 * «Le mie risorse». Chi non è collegato vede l'elenco, senza i collegamenti personali e con l'invito ad accedere.
 * Pubblica e di sola lettura: niente POST. La voce di menu la aggiunge chi amministra il sito dal pannello: la testata del sito non si tocca. Il disegno è in viste/pubblico/prenotazioni.php.
 */
final class PaginaPrenotazioni implements Pagina
{
    public function __construct(
        private readonly AreePrenotabili $aree,
        private readonly PermessiRisorsa $permessi,
        private readonly UtenteRepository $utenti,
        private readonly Sessione $sessione,
        private readonly SincronizzaAccesso $sincronizza,
    ) {
    }

    public function __invoke(Richiesta $r): Risposta
    {
        ($this->sincronizza)($r);
        $uid = (int) $this->sessione->leggi('utente_id');
        $utente = $uid > 0 ? $this->utenti->perId($uid) : null;

        $mie = [];
        if ($utente !== null) {
            $mie[] = ['titolo' => 'Le mie prenotazioni e richieste', 'testo' => 'Le prenotazioni di aule e mezzi e le richieste ai laboratori che hai fatto, con lo stato di ognuna.',
                'url' => 'miei_eventi.php#mie-richieste', 'icona' => 'fa-calendar-check', 'colore' => '#0056B3'];
            if ($this->permessi->gestisceAlmenoUna($utente)) {
                $mie[] = ['titolo' => 'Le mie risorse', 'testo' => 'Le risorse che gestisci: richieste da prendere in carico, prenotazioni da approvare, orari e indisponibilità.',
                    'url' => 'risorse_responsabile.php', 'icona' => 'fa-user-shield', 'colore' => '#0f766e'];
            }
        }

        $gruppi = array_map(static fn (array $g): array => ['aree' => array_map(static fn (array $a): array => $a + [
            'url' => rawurlencode($a['slug']) . '.php',   // rawurlencode: uno «slug» con i due punti non diventa mai un indirizzo «qualcosa:»
            'risorse' => $a['n'] === 1 ? '1 risorsa' : $a['n'] . ' risorse',
        ], $g['aree'])] + $g, $this->aree->perTipo($utente));

        $this->caricaIncludi();

        return Risposta::html(Vista::pagina('Prenotazioni', Vista::rendi('pubblico/prenotazioni', [
            'collegato' => $utente !== null ? 1 : 0,
            'mie' => $mie,
            'gruppi' => $gruppi,
            'accedi' => 'saml_login.php?redirect=' . urlencode('prenotazioni.php'),
            'temaHtml' => ui_tema_script(),
        ])));
    }

    /** Il disegno si compone PRIMA della testata: stesse funzioni delle altre pagine del modulo. */
    private function caricaIncludi(): void
    {
        if (!function_exists('ui_tema_script')) {
            require_once dirname(__DIR__, 3) . '/inc/ui.php';
        }
        if (!function_exists('csp_nonce')) {
            require_once dirname(__DIR__, 3) . '/inc/csp.php';
        }
    }
}
