<?php

declare(strict_types=1);

namespace App\Portale\Pagine;

use App\Auth\Sessione;
use App\Auth\UtenteRepository;
use App\Core\Sito;
use App\Http\Pagina;
use App\Http\Richiesta;
use App\Http\Risposta;
use App\Iscrizioni\AccessoPrenotazione;
use App\Iscrizioni\Allegati;
use App\Iscrizioni\PrenotazioneRepository;
use App\Portale\Instradamento\SincronizzaAccesso;

/**
 * Un file caricato nel modulo di prenotazione (allegato_prenotazione.php?f=<nome>). La cartella è chiusa al web: si passa da qui.
 * Non collegato = login SSO e ritorno qui. Lo apre chi può vedere la prenotazione (App\Iscrizioni\AccessoPrenotazione). A tutti gli altri
 * «File non trovato.»: non si dice se il file esiste.
 */
final class PaginaAllegatoPrenotazione implements Pagina
{
    private const NON_TROVATO = 'File non trovato.';

    public function __construct(
        private readonly PrenotazioneRepository $prenotazioni,
        private readonly UtenteRepository $utenti,
        private readonly AccessoPrenotazione $accesso,
        private readonly Sessione $sessione,
        private readonly Sito $sito,
        private readonly SincronizzaAccesso $sincronizza,
    ) {
    }

    public function __invoke(Richiesta $r): Risposta
    {
        ($this->sincronizza)($r);
        $nome = $r->query('f');
        if (!is_string($nome) || !Allegati::nomeValido($nome)) {
            return Risposta::nonTrovata(self::NON_TROVATO);
        }
        $uid = (int) $this->sessione->leggi('utente_id');
        $utente = $uid > 0 ? $this->utenti->perId($uid) : null;
        if ($utente === null) {
            return Risposta::vai('saml_login.php?redirect=' . urlencode(Allegati::PAGINA . '?f=' . $nome), 302);
        }
        if (!$this->puoAprire($utente, Allegati::CARTELLA . $nome)) {
            return Risposta::nonTrovata(self::NON_TROVATO);
        }

        // Solo dentro la cartella degli allegati (realpath segue anche il collegamento al NAS, per cartella e file allo stesso modo)
        $base = realpath($this->sito->radice() . '/' . Allegati::CARTELLA);
        $percorso = realpath($this->sito->radice() . '/' . Allegati::CARTELLA . $nome);
        if ($base === false || $percorso === false || !str_starts_with($percorso, $base . DIRECTORY_SEPARATOR) || !is_file($percorso)) {
            return Risposta::nonTrovata(self::NON_TROVATO);
        }
        $inLinea = in_array(strtolower(pathinfo($nome, PATHINFO_EXTENSION)), ['pdf', 'jpg', 'jpeg', 'png'], true);

        return Risposta::file($percorso, $nome, null, false, $inLinea);
    }

    /** @param array<string, mixed> $utente la riga di utenti */
    private function puoAprire(array $utente, string $percorso): bool
    {
        foreach ($this->prenotazioni->conAllegato($percorso) as $p) {
            if ($this->accesso->puoVedere($utente, $p)) {
                return true;
            }
        }

        return false;
    }
}
