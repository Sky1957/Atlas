<?php
declare(strict_types=1);

const APP_NAME = 'Atlas';
const APP_ENV = 'production';

// À augmenter à chaque release : le tag GitHub doit porter le même numéro (v1.0.0 -> v1.1.0).
const APP_VERSION = '1.13.7';
// Dépôt GitHub des mises à jour, au format « proprietaire/depot ».
const ATLAS_REPO = 'Sky1957/Atlas';
// Fichiers des versions précédentes devenus inutiles : déplacés dans la sauvegarde s'ils sont encore là.
const OBSOLETE_FILES = ['action.php', 'admin.php', 'attachment.php', 'auth.php', 'discord.php', 'help.php', 'install.php', 'login.php', 'logout.php', 'profile.php', 'whiteboard.php', 'lancer.bat', 'reset.bat', 'robot.txt', 'humain.txt', 'huamin.txt'];

// Réglages propres à ce serveur (DB_PATH, GITHUB_TOKEN) : ce fichier n'est jamais remplacé par une mise à jour.
const LOCAL_CONFIG_PATH = __DIR__ . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'local.php';
if (is_file(LOCAL_CONFIG_PATH)) require_once LOCAL_CONFIG_PATH;
// (DISABLE_2FA à true dans ce fichier : se reconnecter avec le mot de passe seul, si plus aucun code n'arrive.)
// Jeton de lecture, utile seulement si le dépôt est privé.
defined('GITHUB_TOKEN') || define('GITHUB_TOKEN', '');

// ------------------------------------------------------------------//
// Base de données : SQLite local, MySQL ou MariaDB.
// Les identifiants distants sont enregistrés dans data/database.php,
// un fichier PHP bloqué par le serveur et ignoré par Git.
// ------------------------------------------------------------------//

// Le pilote réel est choisi dans data/database.php après l’installation.
const DRIVER = 'auto';
const DATABASE_CONFIG_PATH = __DIR__ . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'database.php';

// Ne jamais afficher les détails internes en production.
const ATLAS_DEBUG = false;
if (!ini_get('date.timezone')) date_default_timezone_set('Europe/Paris');
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');
// Les traces du journal ne doivent jamais contenir de mots de passe.
ini_set('zend.exception_ignore_args', '1');

function atlas_debug_log(Throwable $e): void
{
    try {
        $dir = defined('DB_PATH') ? dirname(DB_PATH) : __DIR__;
        if (!is_dir($dir)) @mkdir($dir, 0750, true);
        @file_put_contents(
            $dir . DIRECTORY_SEPARATOR . 'php-errors.log',
            '[' . date('Y-m-d H:i:s') . '] ' . $e->getMessage() . PHP_EOL . $e->getFile() . ':' . $e->getLine() . PHP_EOL . $e->getTraceAsString() . PHP_EOL . PHP_EOL,
            FILE_APPEND | LOCK_EX
        );
    } catch (Throwable $ignored) {
    }
}

set_exception_handler(function (Throwable $e): void {
    atlas_debug_log($e);
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    if (ATLAS_DEBUG) {
        echo 'Erreur interne : ' . $e->getMessage() . ' dans ' . $e->getFile() . ':' . $e->getLine() . PHP_EOL;
    } else {
        echo 'Le serveur a rencontré une erreur interne. Réessayez plus tard.';
    }
    exit;
});

set_error_handler(function (int $severity, string $message, string $file, int $line): bool {
    $fatal = in_array($severity, [E_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true);
    if ($fatal) {
        throw new ErrorException($message, 0, $severity, $file, $line);
    }
    atlas_debug_log(new ErrorException($message, 0, $severity, $file, $line));
    return false;
});

register_shutdown_function(function (): void {
    $error = error_get_last();
    if ($error !== null && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        atlas_debug_log(new ErrorException($error['message'], 0, $error['type'], $error['file'], $error['line']));
        if (!headers_sent()) {
            http_response_code(500);
            if (ATLAS_DEBUG) {
                echo 'Erreur fatale : ' . $error['message'] . ' dans ' . $error['file'] . ':' . $error['line'];
            } else {
                echo 'Le serveur a rencontré une erreur interne. Réessayez plus tard.';
            }
        }
    }
});
// Chemin du fichier SQLite local.
const DB_PATH_DEFAULT = __DIR__ . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'atlas.sqlite';
defined('DB_PATH') || define('DB_PATH', DB_PATH_DEFAULT);
// Apache : ce fichier caché se perd facilement à la copie. Le recréer avant d'écrire des données privées.
if (is_writable(__DIR__ . '/data') && !is_file(__DIR__ . '/data/.htaccess')) file_put_contents(__DIR__ . '/data/.htaccess', "Require all denied\nDeny from all\n");
const SESSION_NAME = 'atlas_session';
require_once __DIR__ . '/app/security.php';

// L'en-tête du proxy sert seulement à durcir les cookies : le falsifier n'apporte rien.
function request_is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}

if (session_status() !== PHP_SESSION_ACTIVE) {
    $secure = request_is_https();
    session_name(SESSION_NAME);
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'domain' => '',
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');
    define('SYSTEM_SESSION_PATH', session_save_path());
    prepare_session_storage();
    session_start();
}

if (!headers_sent()) {
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('X-Permitted-Cross-Domain-Policies: none');
    header('X-DNS-Prefetch-Control: off');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    header('Cross-Origin-Opener-Policy: same-origin');
    header('Cross-Origin-Resource-Policy: same-origin');
    if (request_is_https()) header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; style-src-attr 'unsafe-inline'; img-src 'self' data:; base-uri 'self'; form-action 'self'; frame-ancestors 'none'; object-src 'none'");
}

require_once __DIR__ . '/app/theme.php';

// Le thème actif : une clé de THEMES, ou les cinq couleurs d'un thème personnel.
// Il est gardé avec le compte (functions.php) et dans un cookie, lu aussi sur la page de connexion.
function current_theme(): string
{
    $theme = $_SESSION['atlas_theme'] ?? $_COOKIE['atlas_theme'] ?? '';
    return clean_theme(is_string($theme) ? $theme : '');
}

function clean_theme(string $theme): string
{
    $theme = THEME_ALIASES[$theme] ?? $theme;
    return isset(THEMES[$theme]) || valid_theme_colors($theme) ? $theme : 'papier';
}

function theme_colors(string $theme): string
{
    return THEMES[$theme]['colors'] ?? $theme;
}

function use_theme(string $theme): void
{
    $_SESSION['atlas_theme'] = $theme;
    setcookie('atlas_theme', $theme, ['expires' => time() + 31536000, 'path' => '/', 'secure' => request_is_https(), 'httponly' => true, 'samesite' => 'Lax']);
}

// Icône d'onglet et feuilles de style de toutes les pages. Celle du thème passe par l'accueil : aucune règle de serveur à ajouter.
function style_links(): string
{
    $colors = theme_colors(current_theme());
    return '<meta name="theme-color" content="#' . substr($colors, 14, 6) . '"><link rel="icon" type="image/svg+xml" href="' . e(asset_url('assets/favicon.svg')) . '"><link rel="apple-touch-icon" href="' . e(asset_url('assets/apple-touch-icon.png')) . '"><link rel="stylesheet" href="' . e(asset_url('assets/app.css')) . '"><link rel="stylesheet" data-theme-link href="' . e(theme_url($colors)) . '">';
}

function theme_url(string $colors): string
{
    return route_url('', ['v' => (int)@filemtime(__DIR__ . '/app/theme.php'), 'theme' => $colors]);
}

function app_base_url(): string
{
    // The router dispatches root-level PHP files; SCRIPT_NAME is normalized there.
    $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
    $directory = str_replace('\\', '/', dirname($script));
    return ($directory === '/' || $directory === '.' || $directory === '\\') ? '' : rtrim($directory, '/');
}

function app_url(string $path = ''): string
{
    return app_base_url() . '/' . ltrim($path, '/');
}

// Le numéro change avec le fichier : le navigateur recharge le style et les scripts après une mise à jour.
function asset_url(string $path): string
{
    return app_url($path) . '?v=' . (int)@filemtime(__DIR__ . '/' . $path);
}

function route_url(string $route = '', array $query = [], string $fragment = ''): string
{
    $cleanRoutes = ['projects', 'profile', 'admin', 'login', 'logout', 'install', 'action', 'attachment', 'whiteboard'];
    $url = $route !== '' && in_array($route, $cleanRoutes, true) ? app_url($route) : app_url('');
    if ($query) $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    if ($fragment !== '') $url .= '#' . ltrim($fragment, '#');
    return $url;
}

function safe_return_path(string $path, string $fallback): string
{
    if (preg_match('/[\\x00-\\x1F\\x7F]/', $path)) return $fallback;
    $parts = parse_url($path);
    if ($parts === false || isset($parts['scheme']) || isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])) return $fallback;
    $requestPath = (string)($parts['path'] ?? '/');
    $base = app_base_url();
    if ($base !== '' && ($requestPath !== $base && !str_starts_with($requestPath, $base . '/'))) return $fallback;
    $relative = $base === '' ? $requestPath : (substr($requestPath, strlen($base)) ?: '/');
    $relative = rtrim($relative, '/') ?: '/';
    if (!in_array($relative, ['/', '/projects', '/profile', '/admin', '/index.php'], true)) return $fallback;
    $result = $requestPath;
    if (!empty($parts['query'])) $result .= '?' . $parts['query'];
    if (!empty($parts['fragment'])) $result .= '#' . $parts['fragment'];
    return $result;
}

function redirect(string $path): never
{
    header('Location: ' . $path);
    exit;
}

const TWOFA_ACTIONS = ['unlock_security', 'save_login_mode', 'start_totp', 'confirm_totp', 'cancel_setup', 'remove_totp', 'start_email_codes', 'confirm_email_codes', 'remove_email_codes', 'new_recovery_codes'];

function action_return_url(string $action): string
{
    if ($action === 'create_user') return route_url('admin', ['section' => 'users'], 'add-user');
    if (in_array($action, ['toggle_user', 'save_permissions', 'update_user', 'delete_user', 'reset_password', 'reset_twofa'], true)) return route_url('admin', ['section' => 'users', 'user' => post_int('user_id')]);
    if ($action === 'logout_sessions') return route_url('admin', post_int('user_id') > 0 ? ['section' => 'users', 'user' => post_int('user_id')] : ['section' => 'security']);
    if ($action === 'toggle_project_status') return route_url('admin', ['section' => 'projects']);
    if (in_array($action, ['maintenance_vacuum', 'maintenance_cleanup', 'export_audit', 'save_security'], true)) return route_url('admin', ['section' => 'security']);
    if (in_array($action, ['save_discord', 'repost_discord', 'disconnect_discord'], true)) return route_url('admin', ['section' => 'discord']);
    if (in_array($action, ['save_mail', 'disconnect_mail'], true)) return route_url('admin', ['section' => 'mail']);
    if (in_array($action, TWOFA_ACTIONS, true)) return route_url('profile', [], 'connexion');
    if (in_array($action, ['check_update', 'install_update'], true)) return route_url('admin', ['section' => 'updates']);
    if (in_array($action, ['update_profile', 'save_avatar', 'remove_avatar', 'change_password'], true)) return route_url('profile');
    if (in_array($action, ['move_task', 'delete_task', 'create_task', 'update_task', 'create_list', 'rename_list', 'move_list', 'delete_list', 'update_project', 'add_project_member', 'remove_project_member'], true)) {
        $projectId = post_int('project_id');
        if ($projectId <= 0 && post_int('task_id') > 0 && function_exists('task_project_id')) $projectId = (int)(task_project_id(post_int('task_id')) ?? 0);
        if ($projectId <= 0 && post_int('list_id') > 0 && function_exists('list_project_id')) $projectId = (int)(list_project_id(post_int('list_id')) ?? 0);
        if ($projectId > 0) return route_url('', ['project' => $projectId]);
    }
    if ($action === 'delete_workspace' || $action === 'create_workspace' || $action === 'switch_workspace') return route_url();
    return route_url();
}

function redirect_legacy_php_request(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') return;

    // THE_REQUEST is the browser's original URL; REQUEST_URI may be changed by an internal rewrite.
    $originalRequest = (string)($_SERVER['THE_REQUEST'] ?? '');
    if ($originalRequest === '') return;
    $requestParts = explode(' ', trim($originalRequest), 3);
    $target = (string)($requestParts[1] ?? '');
    if ($target === '') return;
    $path = parse_url((string)$target, PHP_URL_PATH) ?: '';
    $legacy = ['index.php' => '', 'profile.php' => 'profile', 'admin.php' => 'admin', 'login.php' => 'login', 'logout.php' => 'logout', 'install.php' => 'install', 'action.php' => 'action'];
    $file = basename($path);
    if (!isset($legacy[$file])) return;

    // index.php is now the canonical front controller. Only its legacy projects view needs migration.
    if ($file === 'index.php') {
        if (isset($_GET['route'])) return;
        if (($_GET['view'] ?? '') !== 'projects') return;
    }

    $query = [];
    $queryString = (string)(parse_url((string)$target, PHP_URL_QUERY) ?? '');
    if ($queryString !== '') parse_str($queryString, $query);
    if ($file === 'index.php' && (($query['view'] ?? '') === 'projects')) {
        unset($query['view']);
        redirect(route_url('projects', $query));
    }
    redirect(route_url($legacy[$file], $query));
}

function is_installed(): bool
{
    try {
        $pdo = db();
        return $pdo->query('SELECT 1 FROM users LIMIT 1')->fetchColumn() !== false;
    } catch (Throwable $e) {
        // Une base en panne ne doit pas rouvrir l'installation : un visiteur pourrait devenir administrateur.
        if (is_file(DATABASE_CONFIG_PATH) || is_file(DB_PATH)) throw $e;
        return false;
    }
}

function require_installed(): void
{
    if (!is_installed()) {
        redirect(route_url('install'));
    }
}

function e(?string $value): string
{
    return htmlspecialchars($value ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function old(string $key, string $default = ''): string
{
    return e((string)($_SESSION['_old'][$key] ?? $default));
}

function flash(string $type, string $message): void
{
    $_SESSION['_flash'] = ['type' => $type, 'message' => $message];
}

function get_flash(): ?array
{
    $flash = $_SESSION['_flash'] ?? null;
    unset($_SESSION['_flash']);
    return $flash;
}

function remember_old(array $values): void
{
    $_SESSION['_old'] = $values;
}

function clear_old(): void
{
    unset($_SESSION['_old']);
}

function csrf_token(): string
{
    if (empty($_SESSION['_csrf'])) {
        $_SESSION['_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['_csrf'];
}

function verify_csrf(): void
{
    $token = post_string('_csrf', 128);
    if ($token === '' || !hash_equals((string)($_SESSION['_csrf'] ?? ''), $token)) {
        http_response_code(419);
        exit('Requête expirée ou invalide.');
    }
}

function text_length(string $value): int
{
    return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
}

function text_substr(string $value, int $start, ?int $length = null): string
{
    if (function_exists('mb_substr')) return $length === null ? mb_substr($value, $start, null, 'UTF-8') : mb_substr($value, $start, $length, 'UTF-8');
    return $length === null ? substr($value, $start) : substr($value, $start, $length);
}

function raw_post_value(string $key): mixed
{
    $value = $_POST[$key] ?? null;
    return is_array($value) ? null : $value;
}

function post_string(string $key, int $max = 255): string
{
    $value = raw_post_value($key);
    return is_string($value) ? text_substr(trim($value), 0, $max) : '';
}

function post_secret(string $key, int $max = 1024): string
{
    $value = raw_post_value($key);
    return is_string($value) ? text_substr($value, 0, $max) : '';
}

function post_int(string $key): int
{
    $value = raw_post_value($key);
    return is_string($value) && preg_match('/^-?\\d+$/', $value) ? (int)$value : 0;
}

function valid_email(string $email): bool
{
    return (bool)filter_var($email, FILTER_VALIDATE_EMAIL);
}

function valid_color(string $color): bool
{
    return (bool)preg_match('/^#[0-9a-fA-F]{6}$/', $color);
}

function color_value(?string $color, string $fallback = '#5c9973'): string
{
    return $color !== null && valid_color($color) ? strtolower($color) : $fallback;
}

// Couleurs affichées par Atlas pour la palette enregistrée en base (les codes stockés ne changent pas).
const ATLAS_PALETTE = ['#0c66e4' => '#3a5bd9', '#1f845a' => '#0d7a6f', '#b38600' => '#c7921c', '#c25100' => '#d0612b', '#c9372c' => '#c8423a', '#6e5dc6' => '#7a4fd0', '#ae4787' => '#b8487e', '#227d9b' => '#1f7fa0', '#5b7f24' => '#5d8a2a', '#44546f' => '#4b5565', '#5c9973' => '#0d7a6f'];

function display_color(?string $color, string $fallback = '#5c9973'): string
{
    $value = color_value($color, $fallback);
    return ATLAS_PALETTE[$value] ?? $value;
}

// Attribut style d'un élément coloré : la couleur choisie et le texte lisible dessus.
function color_style(string $name, ?string $color, string $fallback = '#5c9973'): string
{
    $shown = display_color($color, $fallback);
    return ' style="--' . $name . '-color:' . $shown . ';--' . $name . '-ink:' . ink_on($shown) . '"';
}

function valid_date(?string $date): bool
{
    if ($date === null || $date === '') return true;
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    return $parsed !== false && $parsed->format('Y-m-d') === $date;
}

function password_hash_secure(string $password): string
{
    $algorithm = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
    return password_hash($password, $algorithm);
}

function enforce_session_limits(): void
{
    if (empty($_SESSION['user_id'])) {
        return;
    }
    $now = time();
    if (($now - (int)($_SESSION['last_activity'] ?? $now)) > security_setting('idle_minutes') * 60 ||
        ($now - (int)($_SESSION['created_at'] ?? $now)) > security_setting('session_hours') * 3600) {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], (bool)$params['secure'], (bool)$params['httponly']);
        }
        session_destroy();
        session_start();
        flash('error', 'Votre session a expiré.');
        redirect(route_url('login'));
    }
    // L’accueil resté ouvert se met à jour seul : ce n’est pas une activité de la personne.
    if (!isset($_GET['home'])) $_SESSION['last_activity'] = $now;
}

redirect_legacy_php_request();
enforce_session_limits();
