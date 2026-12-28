<?php
declare(strict_types=1);

// Apache peut servir Atlas depuis un sous-dossier : garder alors ce dossier dans les adresses.
$script = (string)($_SERVER['SCRIPT_NAME'] ?? '');
$_SERVER['SCRIPT_NAME'] = preg_match('#/(?:router|index)\.php$#', $script) ? dirname($script) . '/index.php' : '/index.php';
$_SERVER['SCRIPT_NAME'] = preg_replace('#^[/\\\\]+#', '/', $_SERVER['SCRIPT_NAME']);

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
$forwardedValue = $_GET['__route'] ?? '';
$forwardedPath = is_string($forwardedValue) ? $forwardedValue : '';
if ($forwardedPath !== '') unset($_GET['__route']);
$path = $forwardedPath !== '' ? $forwardedPath : (parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
$folder = dirname($_SERVER['SCRIPT_NAME']);
if ($forwardedPath === '' && strlen($folder) > 1 && str_starts_with($path, $folder . '/')) $path = substr($path, strlen($folder));
$decodedPath = rawurldecode($path);
if ($decodedPath === '' || str_contains($decodedPath, "\0") || str_contains($decodedPath, '\\') || preg_match('#(^|/)\.\.?(/|$)|(^|/)\.#', $decodedPath)) page_not_found();
$path = '/' . trim($decodedPath, '/');

// Nginx et Apache servent eux-mêmes assets/ et les .txt publics. Tout le reste doit correspondre à une route ci-dessous.

// Old addresses such as /login.php use the same routes.
$path = preg_replace('/\.php$/', '', $path);

// Couleurs du thème : ni session ni base, la réponse reste en cache.
if (($path === '/' || $path === '/index') && isset($_GET['theme'])) {
    require_once __DIR__ . '/app/theme.php';
    send_theme_css(is_string($_GET['theme']) ? $_GET['theme'] : '');
}

$routes = [
    '/' => ['file' => 'index.php'],
    '/index' => ['file' => 'index.php'],
    '/projects' => ['file' => 'index.php', 'query' => ['view' => 'projects']],
    '/profile' => ['file' => 'app/account.php'],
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
