<?php
// genera_icone_app.php - Le icone per l'app Android (documentazione/piano_app_android.md, passo N5), ricavate da assets/icon-512.png
// (logo bianco su fondo rosso). Si rilancia solo se cambia il logo, dalla cartella del portale:
//   php -d extension=gd strumenti/genera_icone_app.php
//   assets/icon-maskable-512.png e -192.png   il logo tutto dentro il cerchio centrale dell'80% (zona sicura), fondo pieno #B30000
//   assets/icon-badge-96.png                  la sagoma bianca su trasparente per la barra delle notifiche di Android
if (PHP_SAPI !== 'cli') exit;
if (!function_exists('imagecreatefrompng')) exit("Manca GD: php -d extension=gd strumenti/genera_icone_app.php\n");

$assets = dirname(__DIR__) . '/assets';
$logo = imagecreatefrompng($assets . '/icon-512.png');
$lato = imagesx($logo);
[$fr, $fg, $fb] = [0xB3, 0x00, 0x00]; // lo stesso rosso di icon-512.png

// Quanto è bianco ogni punto (0 = fondo, 1 = logo): nel fondo rosso il verde è zero, nel logo è pieno. E il rettangolo che contiene il logo.
$bianco = [];
[$x0, $y0, $x1, $y1] = [$lato, $lato, 0, 0];
for ($y = 0; $y < $lato; $y++) {
    for ($x = 0; $x < $lato; $x++) {
        $bianco[$y][$x] = $a = ((imagecolorat($logo, $x, $y) >> 8) & 0xFF) / 255;
        if ($a > 0.25) [$x0, $y0, $x1, $y1] = [min($x0, $x), min($y0, $y), max($x1, $x), max($y1, $y)];
    }
}
$larg = $x1 - $x0 + 1;
$alt = $y1 - $y0 + 1;

// --- Maskable: il logo ridisegnato sul rosso #B30000 e rimpicciolito finché la sua diagonale sta nel cerchio dell'80% ---
$ritaglio = imagecreatetruecolor($larg, $alt);
for ($y = 0; $y < $alt; $y++) {
    for ($x = 0; $x < $larg; $x++) {
        $a = $bianco[$y0 + $y][$x0 + $x];
        imagesetpixel($ritaglio, $x, $y, ((int)round($fr + (255 - $fr) * $a) << 16) | ((int)round($fg + (255 - $fg) * $a) << 8) | (int)round($fb + (255 - $fb) * $a));
    }
}
foreach ([512, 192] as $s) {
    $scala = (0.40 * $s * 0.97) / (hypot($larg, $alt) / 2); // 0.97: un filo di margine dal bordo della zona sicura
    $w = (int)round($larg * $scala);
    $h = (int)round($alt * $scala);
    $img = imagecreatetruecolor($s, $s);
    imagefill($img, 0, 0, imagecolorallocate($img, $fr, $fg, $fb));
    imagecopyresampled($img, $ritaglio, intdiv($s - $w, 2), intdiv($s - $h, 2), 0, 0, $w, $h, $larg, $alt);
    imagepng($img, "$assets/icon-maskable-$s.png", 9);
    echo "icon-maskable-$s.png: logo {$w}x{$h}\n";
}

// --- Badge: la sagoma piena (le figure a contorno vengono riempite, se no a 96 punti le linee sottili spariscono) ---
// «Fuori» è il fondo che si raggiunge partendo dal bordo dell'immagine: tutto il resto è sagoma.
$fuori = [];
$coda = [[0, 0]];
$fuori[0][0] = true;
while ($coda) {
    [$x, $y] = array_pop($coda);
    foreach ([[$x + 1, $y], [$x - 1, $y], [$x, $y + 1], [$x, $y - 1]] as [$nx, $ny]) {
        if ($nx < 0 || $ny < 0 || $nx >= $lato || $ny >= $lato || isset($fuori[$ny][$nx]) || $bianco[$ny][$nx] > 0.25) continue;
        $fuori[$ny][$nx] = true;
        $coda[] = [$nx, $ny];
    }
}
$s = 96;
$passo = $larg / 90; // il logo largo 90 punti su 96
$ox = $x0 - ($s * $passo - $larg) / 2;
$oy = $y0 - ($s * $passo - $alt) / 2;
$img = imagecreatetruecolor($s, $s);
imagealphablending($img, false);
imagesavealpha($img, true);
for ($y = 0; $y < $s; $y++) {
    for ($x = 0; $x < $s; $x++) {
        // copertura del punto: media di 6x6 campioni dell'originale
        $somma = 0.0;
        for ($j = 0; $j < 6; $j++) {
            for ($i = 0; $i < 6; $i++) {
                $sx = (int)floor($ox + ($x + ($i + 0.5) / 6) * $passo);
                $sy = (int)floor($oy + ($y + ($j + 0.5) / 6) * $passo);
                if ($sx < 0 || $sy < 0 || $sx >= $lato || $sy >= $lato) continue;
                $a = $bianco[$sy][$sx];
                // dentro la sagoma (contorni compresi) è pieno; sul bordo esterno vale la sfumatura dell'originale
                $bordo = isset($fuori[$sy][$sx]) || isset($fuori[$sy][$sx - 1]) || isset($fuori[$sy][$sx + 1]) || isset($fuori[$sy - 1][$sx]) || isset($fuori[$sy + 1][$sx]);
                $somma += $bordo ? $a : 1.0;
            }
        }
        imagesetpixel($img, $x, $y, ((127 - (int)round(127 * $somma / 36)) << 24) | 0xFFFFFF);
    }
}
imagepng($img, "$assets/icon-badge-96.png", 9);
echo "icon-badge-96.png: fatto\n";
