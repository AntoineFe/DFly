<?php
// Aperçu de partage (Open Graph) d'un dossier de galerie — commun à dfly.fr et alphox.fr/photos.
//
// Quand on partage le lien d'un dossier (…/albums?path=<dossier>&i=<id client>, ou …/albums/<client>?path=…),
// le robot de WhatsApp / Facebook / Messenger visite l'URL SANS session : og-router.php appelle ce script pour
// lui servir le titre du dossier et sa première photo, au lieu de l'aperçu générique du site.
//
// Montre le titre du dossier (_meta.json), son sous-titre/message, et sa première photo — ou, s'il n'en contient
// pas directement, celle de son premier sous-dossier, comme la couverture affichée dans la galerie.
//
// L'image est servie par galerie-og-image.php et non par son adresse directe : les dossiers d'images sont
// protégés contre le hotlinking (requête sans « referer » refusée en 403), et les robots n'envoient pas de referer.

require_once __DIR__ . '/galerie-auth.php';

const GALERIE_OG_EXT = ['jpg', 'jpeg', 'png', 'webp', 'gif'];

/**
 * Dossier désigné par le lien : ['cfg', 'paths', 'dir' (chemin absolu), 'subPath'], ou null s'il n'existe pas.
 *   $entId    : ?i= (id du client), $entRoute : client donné dans le chemin (…/albums/<shortDesc>), $subPath : ?path=
 */
function galerie_og_resoudre($entId, $entRoute, $subPath) {
    $cfg = galerie_load_config(true);
    if (!$cfg) return null;

    $entId   = (int) $entId;
    $subPath = trim(str_replace('\\', '/', preg_replace('/\.\./', '', (string) $subPath)), '/');
    if ($entId <= 0 && !$entRoute) return null;

    $link = @mysqli_connect($cfg['db_host'], $cfg['db_user'], $cfg['db_pass'], $cfg['db_name'], $cfg['db_port'] ?? 3306);
    if (!$link) return null;
    mysqli_set_charset($link, 'utf8mb4');
    $where = $entId > 0
        ? 'id = ' . $entId
        : "shortDesc = '" . mysqli_real_escape_string($link, $entRoute) . "'";
    $res = mysqli_query($link, "SELECT shortDesc FROM Entreprise WHERE $where LIMIT 1");
    $row = $res ? mysqli_fetch_assoc($res) : null;
    mysqli_close($link);
    if (!$row) return null;

    $paths = galerie_ent_paths($cfg, galerie_ent_slug($row['shortDesc']));
    $root  = realpath($paths['galerie_root']);
    $dir   = realpath($subPath !== '' ? $paths['galerie_root'] . '/' . $subPath : $paths['galerie_root']);
    // Le dossier doit exister et rester DANS la galerie du client
    if (!$root || !$dir || !is_dir($dir) || ($dir !== $root && strpos($dir, $root . DIRECTORY_SEPARATOR) !== 0)) {
        return null;
    }
    return ['cfg' => $cfg, 'paths' => $paths, 'dir' => $dir, 'subPath' => $subPath];
}

/**
 * Renvoie ['title' => …, 'description' => …, 'image' => URL absolue ou null] pour le dossier demandé,
 * ou null si le lien ne désigne pas un dossier existant.
 *   $entRoute    : client donné dans le chemin (…/albums/<shortDesc>), ou null.
 *   $descDefaut  : description si le dossier n'a ni sous-titre ni texte (propre à chaque site, voir og-router.php).
 * Les paramètres ?i= et ?path= sont lus dans $_GET.
 */
function galerie_og_dossier($entRoute = null, $descDefaut = '') {
    $entId = $_GET['i'] ?? 0;
    $r = galerie_og_resoudre($entId, $entRoute, $_GET['path'] ?? '');
    if (!$r) return null;
    $dir = $r['dir'];
    $subPath = $r['subPath'];

    // ── Titre / texte : _meta.json de ce dossier ──
    $metaFile = $dir . '/_meta.json';
    $meta     = file_exists($metaFile) ? (json_decode(file_get_contents($metaFile), true) ?? []) : [];
    $title    = trim((string) ($meta['title'] ?? ''));
    // Sans titre : nom du dossier ; à la racine de la galerie, un texte neutre (pas le nom du site, déjà présent
    // dans la description et dans l'adresse du lien)
    if ($title === '') $title = $subPath !== '' ? basename($subPath) : 'Galerie photos';

    $descParts = [];
    if (!empty($meta['subtitle'])) $descParts[] = trim(strip_tags($meta['subtitle']));
    if (!empty($meta['message'])) {
        $descParts[] = trim(preg_replace('/\s+/', ' ', strip_tags($meta['message'])));
    } elseif (!empty($meta['videoHtml'])) {
        $txt = trim(preg_replace('/\s+/', ' ', strip_tags($meta['videoHtml'])));
        if ($txt !== '') $descParts[] = $txt;
    }
    $desc = trim(implode(' — ', array_filter($descParts)));
    if (mb_strlen($desc) > 200) $desc = mb_substr($desc, 0, 197) . '…';
    if ($desc === '') $desc = $descDefaut;

    // ── Image : servie par services/galerie-og-image.php (mêmes paramètres que le lien) ──
    $image = null;
    $fichier = galerie_og_fichier_image($r);
    if ($fichier !== null) {
        // Base du site qui sert la page : '' (dfly.fr), '/photos', '/dflyclaude'… (dossier de og-router.php)
        $base = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/');
        $qs   = http_build_query(array_filter([
            'i'    => (int) $entId > 0 ? (int) $entId : null,
            'e'    => (int) $entId > 0 ? null : $entRoute,
            'path' => $subPath !== '' ? $subPath : null,
            'v'    => filemtime($fichier),   // change si la photo de couverture change (caches WhatsApp/Facebook)
        ], function ($v) { return $v !== null; }));
        $image = galerie_og_origine() . $base . '/services/galerie-og-image.php?' . $qs;
    }

    return ['title' => $title, 'description' => $desc, 'image' => $image];
}

/**
 * Fichier (chemin absolu) de l'image de couverture du dossier résolu : la version web de la galerie
 * (la miniature est trop petite pour WhatsApp sur téléphone, qui ignore les images de moins de ~300 px).
 * 1re photo du dossier ; s'il n'en contient pas directement, 1re photo du 1er sous-dossier
 * (comme la couverture des dossiers dans la galerie, find_cover de galerie-browse.php). null si aucune.
 *   $miniature = true : la miniature si elle existe (secours si l'image ne peut pas être redimensionnée).
 */
function galerie_og_fichier_image($r, $miniature = false) {
    $trouvee = galerie_og_premiere_image($r['dir']);
    if ($trouvee === null) return null;
    if ($miniature) {
        $thumb = $r['paths']['thumbnails_root'] . '/' . ($r['subPath'] !== '' ? $r['subPath'] . '/' : '') . $trouvee;
        if (file_exists($thumb)) return $thumb;
    }
    return $r['dir'] . '/' . $trouvee;
}

/**
 * Chemin (relatif à $dir) de la première photo : d'abord les photos de $dir (ordre scandir, comme la galerie),
 * sinon dans ses sous-dossiers, dans l'ordre, jusqu'à 4 niveaux (même profondeur que find_cover). null si aucune.
 */
function galerie_og_premiere_image($dir, $niveau = 0) {
    if ($niveau > 4 || !is_dir($dir)) return null;
    $sousDossiers = [];
    foreach (scandir($dir) as $f) {
        if ($f === '.' || $f === '..') continue;
        $chemin = $dir . '/' . $f;
        if (is_file($chemin) && in_array(strtolower(pathinfo($f, PATHINFO_EXTENSION)), GALERIE_OG_EXT)) {
            return $f;
        }
        if (is_dir($chemin)) $sousDossiers[] = $f;
    }
    foreach ($sousDossiers as $s) {
        $r = galerie_og_premiere_image($dir . '/' . $s, $niveau + 1);
        if ($r !== null) return $s . '/' . $r;
    }
    return null;
}

function galerie_og_origine() {
    return (empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off' ? 'http' : 'https') . '://' . $_SERVER['HTTP_HOST'];
}

/**
 * Injecte l'aperçu dans le HTML de index.html : titre, description, image et URL partagée.
 */
function galerie_og_injecter($html, $og) {
    $t   = htmlspecialchars($og['title'], ENT_QUOTES);
    $d   = htmlspecialchars($og['description'], ENT_QUOTES);
    $url = htmlspecialchars(galerie_og_origine() . $_SERVER['REQUEST_URI'], ENT_QUOTES);
    $remplacer = function ($html, $attr, $nom, $valeur) {
        return preg_replace('~(<meta\s+' . $attr . '="' . preg_quote($nom, '~') . '"\s+content=")[^"]*("[^>]*>)~',
                            '${1}' . str_replace(['\\', '$'], ['\\\\', '\\$'], $valeur) . '$2', $html);
    };
    $html = preg_replace('~<title>.*?</title>~s', '<title>' . str_replace(['\\', '$'], ['\\\\', '\\$'], $t) . '</title>', $html);
    $html = $remplacer($html, 'name', 'description', $d);
    $html = $remplacer($html, 'property', 'og:title', $t);
    $html = $remplacer($html, 'property', 'og:description', $d);
    // og:url = le lien partagé lui-même (sinon Facebook suit og:url vers l'accueil et reprend son aperçu)
    $html = $remplacer($html, 'property', 'og:url', $url);
    $html = $remplacer($html, 'name', 'twitter:title', $t);
    $html = $remplacer($html, 'name', 'twitter:description', $d);
    if ($og['image']) {
        $i = htmlspecialchars($og['image'], ENT_QUOTES);
        $html = $remplacer($html, 'property', 'og:image', $i);
        $html = $remplacer($html, 'name', 'twitter:image', $i);
        // Les dimensions/type de l'image par défaut (1200×630 png) ne valent pas pour une photo : on les retire
        $html = preg_replace('~\s*<meta\s+property="og:image:(?:width|height|type)"[^>]*>~', '', $html);
    }
    return $html;
}
