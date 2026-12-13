<?php

declare(strict_types=1);

namespace App\Auth;

use App\Auth\Abilitazioni\ModuliAree;
use App\Auth\Passkey\CookieRientro;
use App\Auth\Passkey\CookieRientroNativo;
use App\Auth\Passkey\TelefoniCollegati;
use App\Auth\Passkey\WebAuthn;
use App\Core\Config;
use App\Core\Container;
use App\Core\Sito;
use App\Portale\ModuliAreePortale;

/** Servizi del modulo Auth nel container: sessione PHP, modulo delle aree e «Resta collegato su questo telefono» (App\Auth\Passkey). Le abilitazioni nei JSON e il collegamento all'anagrafe sono di Anagrafi. */
final class Registrazione
{
    public static function registra(Container $c): void
    {
        $c->set(Sessione::class, static fn (): Sessione => new SessioneNativa());
        $c->set(ModuliAree::class, static fn (): ModuliAree => new ModuliAreePortale());
        // Il cookie del gettone vale per la cartella del portale; rpId e origine della passkey sono quelli del suo indirizzo (URL_SITO), più
        // l'origine dell'app Android se il .env ha l'impronta del suo certificato
        $c->set(CookieRientro::class, static fn (Container $c): CookieRientro => new CookieRientroNativo(
            rtrim((string) parse_url($c->get(Sito::class)->urlBase(), PHP_URL_PATH), '/') . '/',
            !(defined('AMBIENTE_LOCALE') && AMBIENTE_LOCALE),
        ));
        $c->set(WebAuthn::class, static fn (Container $c): WebAuthn => WebAuthn::daIndirizzo($c->get(Sito::class)->urlBase(), $c->get(Config::class)->testo('APP_ANDROID_IMPRONTE')));
        $c->set(DopoAccesso::class, static fn (Container $c): DopoAccesso => $c->get(TelefoniCollegati::class));
    }
}
