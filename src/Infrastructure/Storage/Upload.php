<?php

declare(strict_types=1);

namespace App\Infrastructure\Storage;

use App\Infrastructure\Sicurezza\Antivirus;

/**
 * Salvataggio sicuro dei file caricati: estensione e tipo MIME reale (finfo) ammessi, controllo antivirus, nome casuale.
 * Spostato da inc/sistema.php (secure_upload resta come facciata).
 */
final class Upload
{
    /**
     * Mai accettati, qualunque elenco passi il chiamante. SVG, HTML e XML possono contenere JavaScript: Apache serve
     * uploads/ senza la CSP del portale, quindi chi apre il file all'indirizzo diretto esegue lo script con la propria
     * sessione (anche quella di un amministratore). I file PHP verrebbero eseguiti dal server.
     */
    private const VIETATE = [
        'estensioni' => ['svg', 'svgz', 'html', 'htm', 'xhtml', 'xml', 'js', 'php', 'phtml', 'phar'],
        'mime' => ['image/svg+xml', 'text/html', 'application/xhtml+xml', 'text/xml', 'application/xml', 'application/javascript', 'text/javascript'],
    ];

    public function __construct(private ?Antivirus $antivirus = null)
    {
    }

    /**
     * @param array{error?: int, name?: string, tmp_name?: string} $file elemento di $_FILES
     * @param list<string> $estensioni
     * @param list<string> $mime
     * @param string $campo nome del campo del modulo, per il registro dell'antivirus
     * @return string|null nome del file salvato nella cartella, null se non valido
     */
    public function salva(array $file, string $cartella, array $estensioni, array $mime, string $campo = 'file'): ?string
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            return null;
        }
        $ext = strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
        if (in_array($ext, self::VIETATE['estensioni'], true) || !in_array($ext, $estensioni, true)) {
            return null;
        }
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo === false) {
            return null;
        }
        $tipo = finfo_file($finfo, (string) ($file['tmp_name'] ?? ''));
        finfo_close($finfo);
        if (in_array($tipo, self::VIETATE['mime'], true) || !in_array($tipo, $mime, true)) {
            return null;
        }
        if ($this->antivirus !== null && !$this->antivirus->accetta((string) ($file['tmp_name'] ?? ''), $campo)) {
            return null;
        }
        if (!file_exists($cartella)) {
            mkdir($cartella, 0755, true);
        }
        $nome = bin2hex(random_bytes(16)) . '.' . $ext;

        return move_uploaded_file((string) ($file['tmp_name'] ?? ''), $cartella . $nome) ? $nome : null;
    }

    /**
     * Crea la cartella (se manca) con il .htaccess dato, per le cartelle in cui l'indirizzo diretto di un file deve rimandare a una pagina del
     * portale (i link già spediti non muoiono). Un .htaccess che c'è già non si tocca.
     */
    public function cartellaRimandata(string $cartella, string $contenuto): void
    {
        if (!is_dir($cartella)) {
            @mkdir($cartella, 0755, true);
        }
        if (!is_file($cartella . '.htaccess')) {
            @file_put_contents($cartella . '.htaccess', $contenuto);
        }
    }

    /** Crea la cartella (se manca) con un .htaccess che la blocca al web: i file si scaricano solo dalle pagine del portale. */
    public function cartellaProtetta(string $cartella, string $motivo): void
    {
        if (!is_dir($cartella)) {
            @mkdir($cartella, 0755, true);
        }
        if (!is_file($cartella . '.htaccess')) {
            @file_put_contents($cartella . '.htaccess', "# $motivo\nRequire all denied\n");
        }
    }
}
