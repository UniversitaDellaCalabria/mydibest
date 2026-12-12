<?php

declare(strict_types=1);

namespace App\Portale\Pagine;

use App\Auth\CookieUscito;
use App\Auth\Csrf;
use App\Auth\Passkey\CookieRientro;
use App\Auth\Passkey\RimandoConferma;
use App\Auth\Passkey\ServizioPasskey;
use App\Auth\Passkey\TelefoniCollegati;
use App\Auth\RitornoInterno;
use App\Auth\ScadenzaSessione;
use App\Auth\Sessione;
use App\Core\IndirizzoClient;
use App\Http\Pagina;
use App\Http\Richiesta;
use App\Http\Risposta;
use App\Http\Vista;

/**
 * «Conferma che sei tu» (conferma_identita.php): ci si arriva quando non c'è la sessione ma il telefono è collegato (App\Auth\Passkey\RimandoConferma).
 * La pagina chiede la passkey; se la firma è giusta si torna dove si voleva andare. Chi non conferma sceglie il login di Ateneo o continua senza
 * accedere: se la sessione era scaduta per inattività, prima si passa sempre dall'uscita completa (esci.php?scaduta=1).
 */
final class PaginaConfermaIdentita implements Pagina
{
    private const PREDEFINITA = 'area_personale.php';

    public function __construct(
        private readonly TelefoniCollegati $telefoni,
        private readonly ServizioPasskey $passkey,
        private readonly Sessione $sessione,
        private readonly CookieRientro $cookie,
        private readonly IndirizzoClient $indirizzo,
        private readonly Csrf $csrf,
    ) {
    }

    public function __invoke(Richiesta $r): Risposta
    {
        return $r->eUnPost() ? $this->azione($r) : $this->mostra($r);
    }

    private function mostra(Richiesta $r): Risposta
    {
        $torna = self::ritorno($r->query('torna'));
        if (!empty($this->sessione->leggi('utente_id'))) {
            return Risposta::vai($torna);
        }
        $telefono = $this->telefoni->questo();
        if ($telefono === null) {
            if ($this->cookie->gettone() !== '') {
                $this->cookie->rimanda(); // troppi tentativi: il cookie c'è ancora, senza questo si tornerebbe qui all'infinito
            }

            return Risposta::vai($this->daChiudere() ? self::uscitaCompleta() : $torna);
        }

        if (!function_exists('ui_tema_script')) {
            require_once dirname(__DIR__, 3) . '/inc/ui.php';
        }

        return Risposta::html(Vista::rendi('pubblico/conferma_identita', [
            'temaHtml' => ui_tema_script(),
            'nome' => (string) ($telefono['utente']['nome'] ?? ''),
            'torna' => $torna,
            'csrfToken' => $this->csrf->token(),
        ]))->conIntestazione('X-Robots-Tag', 'noindex, nofollow');
    }

    private function azione(Richiesta $r): Risposta
    {
        $azione = (string) $r->post('azione', '');
        $torna = self::ritorno($r->post('torna'));

        if ($azione === 'opzioni') {
            $opzioni = $this->passkey->opzioniRientro();

            return Risposta::json($opzioni === null ? ['ok' => false, 'errore' => ServizioPasskey::MESSAGGIO_SCOLLEGATO] : ['ok' => true, 'opzioni' => $opzioni]);
        }
        if ($azione === 'verifica') {
            $risposta = json_decode((string) $r->post('risposta', ''), true);
            $errore = $this->passkey->rientra(
                is_array($risposta) ? $risposta : [],
                (string) $this->indirizzo->ip(),
                (string) $r->intestazione('user-agent'),
                static function (): void {
                    if (!headers_sent()) {
                        (new CookieUscito())->imposta(false);
                    }
                },
            );

            return Risposta::json($errore === null ? ['ok' => true, 'vai' => $torna] : ['ok' => false, 'errore' => $errore]);
        }
        if ($azione === 'ateneo' || $azione === 'continua') {
            $this->cookie->rimanda();
            if ($this->daChiudere()) {
                return Risposta::vai(self::uscitaCompleta());
            }

            return Risposta::vai($azione === 'ateneo' ? 'saml_login.php?redirect=' . rawurlencode($torna) : 'index.php');
        }

        return Risposta::json(['ok' => false, 'errore' => 'Azione non valida.']);
    }

    /** La sessione è scaduta per inattività e l'uscita completa (anche da SAML) non è ancora stata fatta. */
    private function daChiudere(): bool
    {
        return !empty($this->sessione->leggi(ScadenzaSessione::DA_CHIUDERE));
    }

    private static function uscitaCompleta(): string
    {
        return 'esci.php?scaduta=1';
    }

    /** La pagina dove tornare: solo del sito, e mai di nuovo la conferma, l'accesso o l'uscita. */
    private static function ritorno(mixed $torna): string
    {
        if (!is_string($torna) || !RitornoInterno::valido($torna)) {
            return self::PREDEFINITA;
        }
        foreach ([RimandoConferma::PAGINA, 'esci.php', 'logout-success', 'saml_login'] as $mai) {
            if (str_contains($torna, $mai)) {
                return self::PREDEFINITA;
            }
        }

        return $torna;
    }
}
