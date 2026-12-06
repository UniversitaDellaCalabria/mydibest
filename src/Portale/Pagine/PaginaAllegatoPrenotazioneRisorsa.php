<?php

declare(strict_types=1);

namespace App\Portale\Pagine;

use App\Auth\Sessione;
use App\Auth\UtenteRepository;
use App\Http\Pagina;
use App\Http\Richiesta;
use App\Http\Risposta;
use App\Portale\Instradamento\SincronizzaAccesso;
use App\Risorse\ServizioMessaggiPrenotazione;

/**
 * Un file allegato a un messaggio di una prenotazione a orario (prenotazione_risorsa_allegato.php?id=N, con N = il messaggio che porta il file). La cartella è chiusa al web:
 * si passa da qui. Non collegato = login SSO e ritorno qui. Lo scarica chi vede la scheda della prenotazione (ServizioMessaggiPrenotazione::allegato); a tutti gli altri
 * «File non trovato.», uguale per un file che non c'è: non si dice se esiste. Si scarica col nome vero; PDF e immagini si aprono nella pagina.
 */
final class PaginaAllegatoPrenotazioneRisorsa implements Pagina
{
    private const NON_TROVATO = 'File non trovato.';

    public function __construct(
        private readonly ServizioMessaggiPrenotazione $servizio,
        private readonly UtenteRepository $utenti,
        private readonly Sessione $sessione,
        private readonly SincronizzaAccesso $sincronizza,
    ) {
    }

    public function __invoke(Richiesta $r): Risposta
    {
        ($this->sincronizza)($r);
        $id = (int) $r->query('id', 0);
        if ($id <= 0) {
            return Risposta::nonTrovata(self::NON_TROVATO);
        }
        $uid = (int) $this->sessione->leggi('utente_id');
        $utente = $uid > 0 ? $this->utenti->perId($uid) : null;
        if ($utente === null) {
            return Risposta::vai('saml_login.php?redirect=' . urlencode('prenotazione_risorsa_allegato.php?id=' . $id), 302);
        }
        $file = $this->servizio->allegato($utente, $id);
        if ($file === null) {
            return Risposta::nonTrovata(self::NON_TROVATO);
        }
        [$percorso, $nome] = $file;
        $inLinea = in_array(strtolower(pathinfo($percorso, PATHINFO_EXTENSION)), ['pdf', 'jpg', 'jpeg', 'png'], true);

        return Risposta::file($percorso, $nome, null, false, $inLinea);
    }
}
