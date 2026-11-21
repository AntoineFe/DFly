<?php
// Image de l'aperçu de partage d'un dossier de galerie (og:image), pour WhatsApp / Facebook / Messenger.
//
// Les dossiers d'images refusent les requêtes sans « referer » (protection contre le hotlinking), or les robots
// des réseaux n'en envoient pas : l'image de couverture du dossier est donc servie par ce script.
// Ne renvoie QUE la photo de couverture du dossier demandé (la même que l'aperçu et que la vignette de la
// galerie), jamais un fichier choisi librement.
//   ?i=<id client> ou ?e=<client>, ?path=<dossier> (facultatif), ?v=<date> (ignoré : sert à rafraîchir les caches)
//
// Taille : WhatsApp sur téléphone ignore les images trop petites (la miniature de la galerie, ~230 px, ne
// s'affiche que sur PC) et les trop lourdes. On sert donc la version web, ramenée à 1200 px au plus grand côté,
// en JPEG qualité 80 (quelques centaines de Ko au plus).

require __DIR__ . '/galerie-og.php';

const OG_COTE_MAX = 1200;

$r = galerie_og_resoudre($_GET['i'] ?? 0, isset($_GET['e']) ? (string) $_GET['e'] : null, $_GET['path'] ?? '');
$source = $r ? galerie_og_fichier_image($r) : null;
if ($source === null || !is_file($source)) {
    http_response_code(404);
    exit;
}

header('Cache-Control: public, max-age=86400');
header('X-Content-Type-Options: nosniff');

// ── Redimensionnement (GD) ──
$img = null;
if (function_exists('imagecreatetruecolor')) {
    $ext = strtolower(pathinfo($source, PATHINFO_EXTENSION));
    if (in_array($ext, ['jpg', 'jpeg'])) $img = @imagecreatefromjpeg($source);
    elseif ($ext === 'png')  $img = @imagecreatefrompng($source);
    elseif ($ext === 'webp' && function_exists('imagecreatefromwebp')) $img = @imagecreatefromwebp($source);
    elseif ($ext === 'gif')  $img = @imagecreatefromgif($source);
    // Photo non redressée (orientation EXIF) : on la tourne, sinon l'aperçu serait couché
    if ($img && in_array($ext, ['jpg', 'jpeg']) && function_exists('exif_read_data')) {
        $exif = @exif_read_data($source);
        $o = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;
        if ($o === 3) $img = imagerotate($img, 180, 0);
        elseif ($o === 6) $img = imagerotate($img, -90, 0);
        elseif ($o === 8) $img = imagerotate($img, 90, 0);
    }
}

if ($img) {
    $w = imagesx($img);
    $h = imagesy($img);
    $k = min(1, OG_COTE_MAX / max($w, $h));
    $nw = max(1, (int) round($w * $k));
    $nh = max(1, (int) round($h * $k));
    $out = imagecreatetruecolor($nw, $nh);
    imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));   // fond blanc pour PNG/GIF transparents
    imagecopyresampled($out, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
    header('Content-Type: image/jpeg');
    imagejpeg($out, null, 80);
    exit;
}

// ── Secours (GD absent ou image illisible) : la miniature telle quelle ──
$fichier = galerie_og_fichier_image($r, true);
$types = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif'];
header('Content-Type: ' . ($types[strtolower(pathinfo($fichier, PATHINFO_EXTENSION))] ?? 'application/octet-stream'));
header('Content-Length: ' . filesize($fichier));
readfile($fichier);
