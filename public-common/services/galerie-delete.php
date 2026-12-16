<?php
// Suppression DÉFINITIVE de photos / vidéos d'un dossier de galerie (pas de corbeille).
// Droit requis : niveau D de la ressource « galerie ».
// Supprime les trois versions de chaque fichier (web 1440p, miniature, HD) et son entrée dans _meta_files.json.
//
// POST JSON : { ent: shortDesc du client, path: dossier, files: [noms de fichiers] }

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') exit;
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405); exit(json_encode(['ok' => false]));
}

require 'galerie-auth.php';
$session = galerie_require_auth();
galerie_require_level($session, 'galerie', 'D');

list(, $cfg) = galerie_db();

$body    = json_decode(file_get_contents('php://input'), true) ?? [];
$subPath = trim(preg_replace('/\.\./', '', (string) ($body['path'] ?? '')), '/');
$files   = is_array($body['files'] ?? null) ? $body['files'] : [];

// Client : le sien ou un de ceux auxquels l'utilisateur a accès ; un admin peut viser n'importe quel client
// (même règle que galerie-browse.php)
$entSlug = galerie_ent_slug($body['ent'] ?? $session['shortDescEnt']);
$isAdmin = galerie_has_auth($session, 'admin', 'R');
$allowed = array_map('galerie_ent_slug', array_column($session['ents'], 'shortDesc'));
$allowed[] = galerie_ent_slug($session['shortDescEnt']);
if (!$isAdmin && !in_array($entSlug, $allowed)) {
    http_response_code(403);
    exit(json_encode(['ok' => false, 'error' => 'Accès refusé à ce client']));
}

if (empty($files)) {
    http_response_code(400);
    exit(json_encode(['ok' => false, 'error' => 'Aucun fichier à supprimer']));
}

$paths = galerie_ent_paths($cfg, $entSlug);
$dir   = $paths['galerie_root'] . ($subPath !== '' ? '/' . $subPath : '');
if (!is_dir($dir)) {
    http_response_code(404);
    exit(json_encode(['ok' => false, 'error' => 'Dossier introuvable']));
}

$MEDIA_EXT = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'mp4', 'mov', 'avi', 'webm'];
$roots = [$paths['galerie_root'], $paths['thumbnails_root'], $paths['hd_root']];

$supprimes = [];
$erreurs   = [];
foreach ($files as $f) {
    $f = basename((string) $f);   // jamais de chemin : uniquement un fichier de CE dossier
    if ($f === '' || $f[0] === '.' || !in_array(strtolower(pathinfo($f, PATHINFO_EXTENSION)), $MEDIA_EXT)) continue;
    if (!is_file($dir . '/' . $f)) continue;
    $ok = true;
    foreach ($roots as $root) {
        $p = $root . ($subPath !== '' ? '/' . $subPath : '') . '/' . $f;
        if (is_file($p) && !@unlink($p)) $ok = false;
    }
    if ($ok) $supprimes[] = $f; else $erreurs[] = $f;
}

// Retirer les fichiers supprimés de _meta_files.json (ratios)
$metaFilesPath = $dir . '/_meta_files.json';
if ($supprimes && file_exists($metaFilesPath)) {
    $ratios = json_decode(file_get_contents($metaFilesPath), true) ?? [];
    foreach ($supprimes as $f) unset($ratios[$f]);
    file_put_contents($metaFilesPath, json_encode($ratios), LOCK_EX);
}

// Trace (qui a supprimé quoi) dans le dossier de logs de la config, hors du site public
if (!empty($cfg['log_dir']) && is_dir($cfg['log_dir'])) @file_put_contents($cfg['log_dir'] . '/galerie-suppressions.log',
    date('Y-m-d H:i:s') . ' | DELETE ' . count($supprimes) . ' fichier(s)'
    . ' | userId=' . ($session['userId'] ?? '?') . ' | ent=' . $entSlug . ' | path=' . $subPath
    . ' | ' . implode(', ', $supprimes) . ($erreurs ? ' | ERREURS : ' . implode(', ', $erreurs) : '')
    . PHP_EOL,
    FILE_APPEND | LOCK_EX
);

echo json_encode([
    'ok'        => !$erreurs,
    'supprimes' => count($supprimes),
    'error'     => $erreurs ? 'Suppression impossible : ' . implode(', ', $erreurs) : null,
]);
