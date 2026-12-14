<?php

declare(strict_types=1);

namespace App\Portale;

use App\Core\File;

/**
 * Le pagine viste dentro l'app Android, che si presenta nello User-Agent (« MyDiBESTApp/<versione> (Android)»): la barra in basso è nativa,
 * quindi la testata e il menu del sito non si mostrano. La testata (header.php) non cambia: qui si aggiungono solo una classe sull'<html>
 * e il foglio di stile che la usa. Fuori dall'app i due metodi restituiscono la stringa vuota: la pagina del sito è identica, byte per byte.
 */
final class AppAndroid
{
    private const FOGLIO = 'assets/css/app-android.css';

    public static function eLaApp(?string $userAgent): bool
    {
        return str_contains((string) $userAgent, 'MyDiBESTApp/');
    }

    /** L'attributo per l'<html> (con lo spazio davanti). */
    public static function classeHtml(?string $userAgent): string
    {
        return self::eLaApp($userAgent) ? ' class="app-android"' : '';
    }

    /** Il collegamento al foglio di stile, da mettere in fondo all'<head>. `$radice` è la cartella del portale. */
    public static function stile(?string $userAgent, string $radice): string
    {
        return self::eLaApp($userAgent)
            ? '<link rel="stylesheet" href="' . self::FOGLIO . '?v=' . (int) File::modificato($radice . '/' . self::FOGLIO) . '">' . "\n"
            : '';
    }
}
