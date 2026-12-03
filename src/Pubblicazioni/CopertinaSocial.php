<?php

declare(strict_types=1);

namespace App\Pubblicazioni;

use App\Infrastructure\Storage\Immagini;

/**
 * La copertina per i social (v160), fatta come dice la guida dell'ufficio (assets/modelli/Guida_locandina_social.pptx): una tela bianca 1080×1350 (4:5, il formato
 * dei post di Instagram e Facebook) con l'immagine ingrandita o ridotta finché ci sta tutta («contain»), al centro e senza deformarla; si salva in JPEG.
 * L'orientamento scritto dal telefono (EXIF) si rispetta e la trasparenza di un PNG diventa bianco. Serve l'estensione GD. Niente HTML e niente database.
 */
final class CopertinaSocial
{
    public const LARGHEZZA = 1080;
    public const ALTEZZA = 1350;
    public const QUALITA = 90;
    /** Oltre questi punti l'immagine non si apre: GD tiene in memoria circa 5 byte per punto e il processo si fermerebbe a metà. */
    public const MAX_PUNTI = 40000000;
    /** La memoria che serve per aprire un'immagine di MAX_PUNTI: si alza il limite solo mentre si lavora, e solo se è più basso. */
    private const MEMORIA = 384 * 1024 * 1024;

    public function __construct(private Immagini $immagini = new Immagini())
    {
    }

    /**
     * Dove va l'immagine sulla tela e quanto diventa grande (senza GD): tutta dentro, più grande possibile, proporzioni uguali, centrata.
     *
     * @return array{x: int, y: int, l: int, a: int}
     */
    public static function misure(int $l, int $a): array
    {
        $l = max(1, $l);
        $a = max(1, $a);
        $scala = min(self::LARGHEZZA / $l, self::ALTEZZA / $a);
        $nl = max(1, min(self::LARGHEZZA, (int) round($l * $scala)));
        $na = max(1, min(self::ALTEZZA, (int) round($a * $scala)));

        return ['x' => intdiv(self::LARGHEZZA - $nl, 2), 'y' => intdiv(self::ALTEZZA - $na, 2), 'l' => $nl, 'a' => $na];
    }

    public function disponibile(): bool
    {
        return $this->immagini->disponibile() && function_exists('imagecreatefrompng') && function_exists('imagecopyresampled');
    }

    /** Perché da questo file non si può fare la copertina (null se si può). */
    public function errore(string $percorso): ?string
    {
        $m = $this->immagini->misure($percorso);
        if ($m === null) {
            return 'Il portale non riesce a leggere l\'immagine: salvala di nuovo come JPG o PNG.';
        }
        if ($m[0] * $m[1] > self::MAX_PUNTI) {
            return 'L\'immagine è troppo grande (' . $m[0] . ' × ' . $m[1] . ' punti): caricane una più piccola, bastano ' . self::LARGHEZZA . ' × ' . self::ALTEZZA . '.';
        }

        return null;
    }

    /** Fa la copertina dal file JPG o PNG $sorgente e la scrive in $destinazione. False se non è possibile (e allora non resta nessun file). */
    public function crea(string $sorgente, string $destinazione): bool
    {
        if (!$this->disponibile() || $this->errore($sorgente) !== null) {
            return false;
        }
        $prima = (string) ini_get('memory_limit');
        if ($prima !== '-1' && self::byte($prima) < self::MEMORIA) {
            @ini_set('memory_limit', (string) self::MEMORIA);
        }
        try {
            return $this->disegna($sorgente, $destinazione);
        } finally {
            // se la memoria occupata è ancora più alta del limite di prima, PHP lo lascia com'è: va bene lo stesso
            @ini_set('memory_limit', $prima);
        }
    }

    private function disegna(string $sorgente, string $destinazione): bool
    {
        $tipo = (int) (@getimagesize($sorgente)[2] ?? 0);
        $img = match ($tipo) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($sorgente),
            IMAGETYPE_PNG => @imagecreatefrompng($sorgente),
            default => false,
        };
        if ($img === false) {
            return false;
        }
        if (!imageistruecolor($img)) {
            imagepalettetotruecolor($img);
        }
        // una foto «girata» (EXIF 6 o 8) si mostra con larghezza e altezza scambiate: le misure si fanno su come si vede
        $girata = $tipo === IMAGETYPE_JPEG && abs($this->immagini->gradiExif($sorgente)) === 90;
        [$l, $a] = [imagesx($img), imagesy($img)];
        $p = $girata ? self::misure($a, $l) : self::misure($l, $a);
        // prima si ridimensiona e poi si raddrizza: girare l'immagine piccola occupa molta meno memoria
        $piccola = self::bianca($girata ? $p['a'] : $p['l'], $girata ? $p['l'] : $p['a']);
        imagecopyresampled($piccola, $img, 0, 0, 0, 0, imagesx($piccola), imagesy($piccola), $l, $a);
        imagedestroy($img);
        if ($tipo === IMAGETYPE_JPEG) {
            $piccola = $this->immagini->raddrizza($piccola, $sorgente);
        }
        $tela = self::bianca(self::LARGHEZZA, self::ALTEZZA);
        imagecopy($tela, $piccola, $p['x'], $p['y'], 0, 0, imagesx($piccola), imagesy($piccola));
        imagedestroy($piccola);
        $ok = @imagejpeg($tela, $destinazione, self::QUALITA);
        imagedestroy($tela);
        if (!$ok) {
            @unlink($destinazione);
        }

        return $ok;
    }

    private static function bianca(int $l, int $a): \GdImage
    {
        $img = imagecreatetruecolor($l, $a);
        imagefilledrectangle($img, 0, 0, $l - 1, $a - 1, (int) imagecolorallocate($img, 255, 255, 255));

        return $img;
    }

    /** «128M» → byte. */
    private static function byte(string $v): int
    {
        $v = trim($v);

        return (int) $v * match (strtoupper(substr($v, -1))) {
            'G' => 1073741824,
            'M' => 1048576,
            'K' => 1024,
            default => 1,
        };
    }
}
