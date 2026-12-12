<?php

declare(strict_types=1);

namespace App\Auth\Passkey;

use App\Core\Database;
use App\Core\Sito;
use App\Sistema\FileEnv;
use mysqli;
use Throwable;

/**
 * «Esci» (pagine/esci.php): il telefono non resta collegato. esci.php non carica config.php, quindi la connessione si apre qui, solo se il telefono
 * ha il gettone. La passkey resta: si riusa alla prossima attivazione. Un guasto del database non deve mai impedire di uscire.
 */
final class UscitaTelefono
{
    public static function scollega(FileEnv $env, string $radice, string $gettone, bool $sicuro): void
    {
        $indirizzo = (new Sito($radice, $env->valore('URL_SITO'), null, $env->valore('HOST_AMMESSI')))->urlBase();
        (new CookieRientroNativo(rtrim((string) parse_url($indirizzo, PHP_URL_PATH), '/') . '/', $sicuro))->togliGettone();
        if (!Gettone::ben_formato($gettone)) {
            return;
        }
        try {
            mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
            $conn = new mysqli((string) ($env->valore('DB_HOST') ?? 'localhost'), (string) $env->valore('DB_USER'), (string) $env->valore('DB_PASS'), (string) $env->valore('DB_NAME'));
            mysqli_report(MYSQLI_REPORT_OFF);
            $conn->set_charset('utf8mb4');
            (new SessioniRicordateRepository(Database::per($conn)))->eliminaPerImpronta(Gettone::impronta($gettone));
            $conn->close();
        } catch (Throwable $e) {
            mysqli_report(MYSQLI_REPORT_OFF);
            error_log('[Passkey] uscita, telefono non scollegato nel database: ' . $e->getMessage());
        }
    }
}
