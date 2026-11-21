<?php
// Open Graph dynamique pour l'application Photos (alphox.fr/photos).
//
// Lien partagé d'un dossier (…/albums?path=…&i=<id client>, ou …/albums/<client>?path=…) : le robot de
// WhatsApp / Facebook visite l'URL sans session ; on lui sert le titre du dossier et sa première photo
// (voir services/galerie-og.php, commun avec dfly.fr). Toute autre page : titre générique.
//
// Le chemin reçu comprend le sous-répertoire du site (/photos/albums) : on teste donc la FIN du chemin.

$path = rtrim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/') ?: '/';
$html = file_get_contents(__DIR__ . '/index.html');

$og = null;
if (preg_match('~/albums(?:/([^/]+))?$~', $path, $m)) {
    require __DIR__ . '/services/galerie-og.php';
    $og = galerie_og_dossier(isset($m[1]) ? urldecode($m[1]) : null, 'Photos de famille Hélène et Antoine');
    if ($og) $html = galerie_og_injecter($html, $og);
}

if (!$og) {
    $html = preg_replace('~<title>.*?</title>~s', '<title>Photos</title>', $html);
    $html = preg_replace('~(<meta\s+name="description"\s+content=")[^"]*("[^>]*>)~',       '${1}$2', $html);
    $html = preg_replace('~(<meta\s+property="og:title"\s+content=")[^"]*("[^>]*>)~',      '${1}Photos$2', $html);
    $html = preg_replace('~(<meta\s+property="og:description"\s+content=")[^"]*("[^>]*>)~', '${1}$2', $html);
    $html = preg_replace('~(<meta\s+name="twitter:title"\s+content=")[^"]*("[^>]*>)~',      '${1}Photos$2', $html);
    $html = preg_replace('~(<meta\s+name="twitter:description"\s+content=")[^"]*("[^>]*>)~', '${1}$2', $html);
}

echo $html;
