<?php

declare(strict_types=1);

namespace App\Auth\Passkey;

use App\Auth\ScadenzaSessione;
use App\Auth\SimulazioneAccesso;

/**
 * Quando si manda alla pagina «Conferma che sei tu» (regola pura, senza database: che il gettone valga lo controlla la pagina). Si usa quando
 * non è entrato nessuno (inc/rientro_app.php) e quando la sessione scade dopo 2 ore (inc/scadenza_sessione.php), al posto dell'uscita completa.
 */
final class RimandoConferma
{
    public const PAGINA = 'conferma_identita.php';

    /** Pagine dell'accesso e dell'uscita: non si mandano alla conferma. «Accedi» porta davvero al login di Ateneo. */
    private const MAI = [self::PAGINA, 'saml_login.php', 'esci.php', 'logout-success.php'];

    /**
     * L'indirizzo della conferma, con la pagina che la persona voleva in «torna»; null se non si deve rimandare: nessun gettone sul telefono,
     * persona entrata o simulata, richiesta di soli dati, o conferma chiusa da poco.
     *
     * @param array<array-key, mixed> $server   $_SERVER
     * @param array<array-key, mixed> $cookie   $_COOKIE
     * @param array<string, mixed>    $sessione $_SESSION
     */
    public static function indirizzo(array $server, array $cookie, array $sessione, string $nomeCookie): ?string
    {
        $gettone = $cookie[$nomeCookie] ?? '';
        if (!is_string($gettone) || !Gettone::ben_formato($gettone) || !empty($cookie[$nomeCookie . '_dopo'])) {
            return null;
        }
        if (!empty($sessione['utente_id']) || !empty($sessione[SimulazioneAccesso::CHIAVE])) {
            return null;
        }
        $script = (string) ($server['SCRIPT_NAME'] ?? '');
        if ($script === '' || in_array(basename($script), self::MAI, true) || ScadenzaSessione::chiedeDati($server)) {
            return null;
        }
        // solo le pagine, non i riquadri dentro un'altra pagina (immagini, script e fetch li ha già esclusi chiedeDati). «empty» è come il browser
        // segna l'apertura di una pagina passata dal service worker (sw.js, sempre attivo nell'app)
        if (!in_array((string) ($server['HTTP_SEC_FETCH_DEST'] ?? ''), ['', 'document', 'empty'], true)) {
            return null;
        }
        $cartella = (string) preg_replace('#/admin$#', '', rtrim(str_replace('\\', '/', dirname($script)), '/'));

        return $cartella . '/' . self::PAGINA . '?torna=' . rawurlencode((string) ($server['REQUEST_URI'] ?? ''));
    }

    public static function eLaPagina(string $script): bool
    {
        return basename($script) === self::PAGINA;
    }
}
