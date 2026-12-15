<?php

declare(strict_types=1);

namespace App\Portale\Pagine;

use App\Auth\Csrf;
use App\Auth\Sessione;
use App\Auth\UtenteRepository;
use App\Core\Orologio;
use App\Http\Pagina;
use App\Http\Richiesta;
use App\Http\Risposta;
use App\Http\Vista;
use App\Portale\AvvisiRicevuti;
use App\Portale\CategorieAvvisi;
use App\Portale\Instradamento\SincronizzaAccesso;

/**
 * «Notifiche» (notifiche.php): gli stessi avvisi dell'elenco dell'app (App\Portale\AvvisiRicevuti), per chi usa il sito. Ci sono anche senza nessun
 * dispositivo iscritto. Toccarne uno lo segna letto e porta dove dice l'avviso; «Segna tutte come lette» resta qui. Ognuno vede e segna solo i suoi.
 */
final class PaginaNotifiche implements Pagina
{
    public function __construct(
        private readonly Sessione $sessione,
        private readonly UtenteRepository $utenti,
        private readonly AvvisiRicevuti $avvisi,
        private readonly Csrf $csrf,
        private readonly Orologio $orologio,
        private readonly SincronizzaAccesso $sincronizza,
    ) {
    }

    public function __invoke(Richiesta $r): Risposta
    {
        ($this->sincronizza)($r);
        $uid = (int) $this->sessione->leggi('utente_id');
        if ($uid <= 0 || $this->utenti->perId($uid) === null) {
            return Risposta::vai('saml_login.php?redirect=notifiche.php', 302);
        }
        $elenco = $this->avvisi->ultimi($uid);
        if ($r->eUnPost()) {
            return $this->segna($r, $uid, $elenco);
        }
        $oggi = $this->orologio->adesso()->format('Y-m-d');

        return Risposta::html(Vista::pagina('Notifiche', Vista::rendi('pubblico/notifiche', [
            'csrfToken' => $this->csrf->token(),
            'nonLette' => $this->avvisi->nonLetti($uid),
            'avvisi' => array_map(static fn (array $a): array => [
                'id' => (int) $a['id'], 'titolo' => (string) $a['titolo'], 'testo' => (string) $a['testo'], 'letta' => (int) ($a['letto_il'] !== null),
                'categoria' => CategorieAvvisi::CATEGORIE[(string) $a['categoria']]['etichetta'] ?? 'Avviso',
                'quando' => date(str_starts_with((string) $a['creato_il'], $oggi) ? '\o\g\g\i H:i' : 'd/m/Y H:i', (int) strtotime((string) $a['creato_il'])),
            ], $elenco),
        ])));
    }

    /** @param list<array<string, mixed>> $elenco gli avvisi della persona: l'indirizzo si prende da lì, mai dalla richiesta */
    private function segna(Richiesta $r, int $uid, array $elenco): Risposta
    {
        if ((string) $r->post('azione', '') === 'tutte') {
            $this->avvisi->segnaTutti($uid);

            return Risposta::vai('notifiche.php');
        }
        $id = (int) $r->post('id', 0);
        foreach ($elenco as $a) {
            if ((int) $a['id'] === $id) {
                $this->avvisi->segnaLetto($uid, $id);

                return Risposta::vai((string) $a['link'] !== '' ? (string) $a['link'] : 'notifiche.php');
            }
        }

        return Risposta::vai('notifiche.php');
    }
}
