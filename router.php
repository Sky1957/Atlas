<?php
declare(strict_types=1);

// Apache peut servir Atlas depuis un sous-dossier : garder alors ce dossier dans les adresses.
$script = (string)($_SERVER['SCRIPT_NAME'] ?? '');
$_SERVER['SCRIPT_NAME'] = PHP_SAPI !== 'cli-server' && str_ends_with($script, '/router.php') ? substr($script, 0, -strlen('router.php')) . 'index.php' : '/index.php';

function page_not_found(): never
{
    // Une image ou un script manquant n'a pas besoin d'une page complète.
    if (str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'text/html')) {
        require_once __DIR__ . '/functions.php';
        render_not_found();
    }
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Page introuvable.');
}

// Nginx and Apache internally dispatch to /router.php, so keep the original public path explicit.
// Avec le serveur intégré de PHP, ce paramètre viendrait du visiteur et contournerait les blocages.
$forwardedValue = PHP_SAPI === 'cli-server' ? '' : ($_GET['__route'] ?? '');
$forwardedPath = is_string($forwardedValue) ? $forwardedValue : '';
if ($forwardedPath !== '') unset($_GET['__route']);
$path = $forwardedPath !== '' ? $forwardedPath : (parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
$decodedPath = rawurldecode($path);
if ($decodedPath === '' || str_contains($decodedPath, "\0") || str_contains($decodedPath, '\\') || preg_match('#(^|/)\.\.?(/|$)|(^|/)\.#', $decodedPath)) page_not_found();
$path = '/' . trim($decodedPath, '/');

// Only these files are served as is. Everything else (data, sources, notes, backups) must match a route below.
if (in_array($path, ['/robots.txt', '/robot.txt', '/humain.txt', '/huamin.txt'], true)) return false;
if (preg_match('#^/assets/.+\.(?:css|js|png|jpe?g|gif|svg|webp|ico|woff2?)$#i', $path) && is_file(__DIR__ . $path)) return false;

// Old addresses such as /login.php use the same routes.
$path = preg_replace('/\.php$/', '', $path);

$routes = [
    '/' => ['file' => 'index.php'],
    '/index' => ['file' => 'index.php'],
    '/projects' => ['file' => 'index.php', 'query' => ['view' => 'projects']],
    '/profile' => ['file' => 'app/account.php'],
    '/help' => ['file' => 'help.php'],
    '/admin' => ['file' => 'app/admin.php'],
    '/login' => ['file' => 'app/account.php'],
    '/logout' => ['file' => 'app/account.php'],
    '/install' => ['file' => 'app/install.php'],
    '/action' => ['file' => 'app/action.php'],
    '/attachment' => ['file' => 'app/attachment.php'],
    '/whiteboard' => ['file' => 'app/whiteboard.php'],
];

if (isset($routes[$path])) {
    if (!empty($routes[$path]['query'])) $_GET = array_merge($_GET, $routes[$path]['query']);
    define('ATLAS_ROUTE', $path);
    require __DIR__ . DIRECTORY_SEPARATOR . $routes[$path]['file'];
    return true;
}

page_not_found();
