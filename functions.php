<?php
declare(strict_types=1);
require_once __DIR__ . '/db.php';

// Fichiers laissés par une version précédente (la mise à jour depuis la v1.0.0 ne les retire pas).
foreach (OBSOLETE_FILES as $obsoleteFile) {
    if (!is_file(__DIR__ . '/' . $obsoleteFile)) continue;
    require_once __DIR__ . '/update.php';
    update_remove_obsolete(__DIR__);
    break;
}

/* ---------- Comptes, permissions et accès ---------- */

// Droits réglables compte par compte. 'roles' : rôles qui l'ont d'office (l'administrateur a toujours tout).
const PERMISSIONS = [
    'create_workspaces' => ['group' => 'Tableaux', 'label' => 'Créer et supprimer ses espaces de travail', 'hint' => '', 'roles' => ['manager', 'member']],
    'create_boards' => ['group' => 'Tableaux', 'label' => 'Créer des tableaux', 'hint' => 'Un membre propriétaire d’un espace peut toujours en créer dans cet espace.', 'roles' => ['manager']],
    'manage_boards' => ['group' => 'Tableaux', 'label' => 'Gérer ses tableaux', 'hint' => 'Modifier, partager et supprimer les tableaux dont la personne est propriétaire.', 'roles' => ['manager']],
    'manage_lists' => ['group' => 'Tableaux', 'label' => 'Gérer les listes', 'hint' => 'Ajouter, renommer, déplacer et archiver les listes.', 'roles' => ['manager', 'member']],
    'manage_automations' => ['group' => 'Tableaux', 'label' => 'Gérer les automatisations', 'hint' => 'Règles et boutons de carte.', 'roles' => ['manager', 'member']],
    'edit_whiteboard' => ['group' => 'Tableaux', 'label' => 'Dessiner sur le tableau blanc', 'hint' => 'Sans ce droit, il reste visible.', 'roles' => ['manager', 'member']],
    'create_cards' => ['group' => 'Cartes', 'label' => 'Créer des cartes', 'hint' => '', 'roles' => ['manager', 'member']],
    'edit_cards' => ['group' => 'Cartes', 'label' => 'Modifier les cartes', 'hint' => 'Contenu, dates, membres, étiquettes, checklists, déplacement, archivage et boutons.', 'roles' => ['manager', 'member']],
    'delete_cards' => ['group' => 'Cartes', 'label' => 'Supprimer des cartes', 'hint' => 'Nécessaire aussi pour supprimer une liste.', 'roles' => ['manager', 'member']],
    'attach_files' => ['group' => 'Cartes', 'label' => 'Ajouter et supprimer des pièces jointes', 'hint' => '', 'roles' => ['manager', 'member']],
    'comment' => ['group' => 'Cartes', 'label' => 'Commenter', 'hint' => '', 'roles' => ['manager', 'member']],
    'moderate_comments' => ['group' => 'Cartes', 'label' => 'Supprimer les commentaires des autres', 'hint' => '', 'roles' => []],
];

// Droits exigés par action (tous nécessaires), vérifiés une seule fois dans action.php.
const ACTION_PERMISSIONS = [
    'create_workspace' => ['create_workspaces'], 'delete_workspace' => ['create_workspaces'], 'color_workspace' => ['create_workspaces'],
    'create_list' => ['manage_lists'], 'rename_list' => ['manage_lists'], 'color_list' => ['manage_lists'], 'move_list' => ['manage_lists'], 'archive_list' => ['manage_lists'], 'restore_list' => ['manage_lists'], 'delete_list' => ['manage_lists', 'delete_cards'],
    'copy_list' => ['manage_lists', 'create_cards'], 'move_all_cards' => ['edit_cards'], 'archive_all_cards' => ['edit_cards'], 'sort_list' => ['manage_automations'],
    'save_automation' => ['manage_automations'], 'toggle_automation' => ['manage_automations'], 'delete_automation' => ['manage_automations'],
    'save_whiteboard' => ['edit_whiteboard'], 'upload_whiteboard_image' => ['edit_whiteboard'],
    'create_task' => ['create_cards'], 'copy_card' => ['create_cards'],
    'update_task' => ['edit_cards'], 'update_card' => ['edit_cards'], 'move_task' => ['edit_cards'], 'archive_card' => ['edit_cards'], 'restore_card' => ['edit_cards'], 'run_card_button' => ['edit_cards'],
    'toggle_card_label' => ['edit_cards'], 'toggle_card_member' => ['edit_cards'], 'save_label' => ['edit_cards'], 'delete_label' => ['edit_cards'], 'set_cover_image' => ['edit_cards'],
    'add_checklist' => ['edit_cards'], 'delete_checklist' => ['edit_cards'], 'add_check_item' => ['edit_cards'], 'toggle_check_item' => ['edit_cards'], 'update_check_item' => ['edit_cards'], 'delete_check_item' => ['edit_cards'],
    'delete_task' => ['delete_cards'],
    'upload_attachment' => ['attach_files'], 'delete_attachment' => ['attach_files'],
    'add_comment' => ['comment'],
];

// Ce qui a été réglé à la main pour ce compte : ['create_boards' => true, ...].
function permission_overrides(array $user): array
{
    $stored = json_decode((string)($user['permissions'] ?? ''), true);
    return is_array($stored) ? array_filter(array_intersect_key($stored, PERMISSIONS), 'is_bool') : [];
}

function user_can(array $user, string $permission): bool
{
    if ($user['role'] === 'admin') return true;
    return permission_overrides($user)[$permission] ?? in_array($user['role'], PERMISSIONS[$permission]['roles'], true);
}

// Convertit les cases cochées en réglages à enregistrer (null = rien de différent du rôle).
function encode_permissions(string $role, mixed $checked): ?string
{
    if ($role === 'admin') return null;
    $checked = is_array($checked) ? $checked : [];
    $overrides = [];
    foreach (PERMISSIONS as $key => $permission) {
        $allowed = in_array($key, $checked, true);
        if ($allowed !== in_array($role, $permission['roles'], true)) $overrides[$key] = $allowed;
    }
    return $overrides ? json_encode($overrides) : null;
}

function current_user(): ?array
{
    static $user = false;
    if ($user !== false) {
        return $user;
    }
    if (empty($_SESSION['user_id'])) {
        return $user = null;
    }
    $stmt = db()->prepare('SELECT id, name, email, role, permissions, avatar, theme, custom_theme, is_active, last_login_at, password_hash, session_version FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([(int)$_SESSION['user_id']]);
    $user = $stmt->fetch() ?: null;
    // Changer le mot de passe ou déconnecter les appareils ferme les autres sessions ouvertes sur ce compte.
    if (!$user || !(int)$user['is_active'] || !hash_equals(password_fingerprint($user['password_hash']), (string)($_SESSION['password_fingerprint'] ?? '')) || (int)$user['session_version'] !== (int)($_SESSION['session_version'] ?? 0)) {
        logout_user();
        return $user = null;
    }
    unset($user['password_hash']);
    // Le thème suit le compte d'un appareil à l'autre.
    if ($user['theme'] !== null && clean_theme($user['theme']) !== current_theme() && !headers_sent()) use_theme(clean_theme($user['theme']));
    return $user;
}

function password_fingerprint(string $hash): string
{
    return hash('sha256', $hash);
}

// Enregistre un mot de passe et renvoie son hash. La session courante reste ouverte si c'est son propre compte.
function set_user_password(int $userId, string $password): string
{
    $hash = password_hash_secure($password);
    db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([$hash, $userId]);
    if ((int)($_SESSION['user_id'] ?? 0) === $userId) {
        session_regenerate_id(true);
        $_SESSION['password_fingerprint'] = password_fingerprint($hash);
    }
    return $hash;
}

// Ferme les sessions d'un compte, ou de tous (0), sauf celle qui le demande.
function close_sessions(int $userId = 0): void
{
    $stmt = db()->prepare('UPDATE users SET session_version = session_version + 1' . ($userId ? ' WHERE id = ?' : ''));
    $stmt->execute($userId ? [$userId] : []);
    $mine = (int)($_SESSION['user_id'] ?? 0);
    if ($mine === 0 || ($userId !== 0 && $userId !== $mine)) return;
    $stmt = db()->prepare('SELECT session_version FROM users WHERE id = ?');
    $stmt->execute([$mine]);
    session_regenerate_id(true);
    $_SESSION['session_version'] = (int)$stmt->fetchColumn();
}

function login_user(array $user): void
{
    session_regenerate_id(true);
    $_SESSION['user_id'] = (int)$user['id'];
    $_SESSION['password_fingerprint'] = password_fingerprint($user['password_hash']);
    $_SESSION['session_version'] = (int)$user['session_version'];
    $_SESSION['created_at'] = time();
    $_SESSION['last_activity'] = time();
    $_SESSION['_csrf'] = bin2hex(random_bytes(32));
}

function logout_user(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], (bool)$params['secure'], (bool)$params['httponly']);
    }
    session_destroy();
}

// Envoie la réponse au navigateur, puis laisse le script finir un travail lent. Appeler ob_start() avant la réponse.
function send_response_first(): void
{
    session_write_close();
    ignore_user_abort(true);
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
        return;
    }
    if (!headers_sent() && ob_get_level() > 0 && !ini_get('zlib.output_compression')) {
        header('Content-Length: ' . ob_get_length());
        header('Connection: close');
    }
    while (ob_get_level() > 0) ob_end_flush();
    flush();
}

function require_login(): array
{
    require_installed();
    $user = current_user();
    if (!$user) {
        flash('error', 'Connectez-vous pour accéder à votre espace.');
        redirect(route_url('login'));
    }
    if (ATLAS_ROUTE !== '/profile' && twofa_missing($user) && !(ATLAS_ROUTE === '/action' && in_array(post_string('action', 60), TWOFA_ACTIONS, true))) redirect(route_url('profile', [], 'connexion'));
    return $user;
}

function require_role(string ...$roles): array
{
    $user = require_login();
    if (!in_array($user['role'], $roles, true)) {
        http_response_code(403);
        exit('Accès refusé.');
    }
    return $user;
}

function project_owner_id(int $projectId): ?int
{
    $stmt = db()->prepare('SELECT owner_id FROM projects WHERE id = ? LIMIT 1');
    $stmt->execute([$projectId]);
    $ownerId = $stmt->fetchColumn();
    return $ownerId === false ? null : (int)$ownerId;
}

function workspace_owner_id(int $workspaceId): ?int
{
    if ($workspaceId <= 0) return null;
    try {
        $stmt = db()->prepare('SELECT owner_id FROM workspaces WHERE id = ? LIMIT 1');
        $stmt->execute([$workspaceId]);
        $ownerId = $stmt->fetchColumn();
        return $ownerId === false ? null : (int)$ownerId;
    } catch (Throwable $e) {
        return null;
    }
}

function project_workspace_id(int $projectId): ?int
{
    if ($projectId <= 0) return null;
    try {
        $stmt = db()->prepare('SELECT workspace_id FROM projects WHERE id = ? LIMIT 1');
        $stmt->execute([$projectId]);
        $workspaceId = $stmt->fetchColumn();
        return $workspaceId === false ? null : (int)$workspaceId;
    } catch (Throwable $e) {
        return null;
    }
}

function can_manage_project(int $projectId, array $user): bool
{
    $workspaceId = project_workspace_id($projectId);
    if ($workspaceId === null || (int)($_SESSION['workspace_id'] ?? 0) !== $workspaceId) return false;
    if ($user['role'] === 'admin') return true;
    if ((permission_overrides($user)['manage_boards'] ?? null) === false) return false;
    return workspace_owner_id($workspaceId) === (int)$user['id']
        || (user_can($user, 'manage_boards') && project_owner_id($projectId) === (int)$user['id']);
}

function project_access(int $projectId, int $userId): bool
{
    $user = current_user();
    // Prevent callers from checking access on behalf of another account.
    if (!$user || (int)$user['id'] !== $userId) return false;
    $workspaceId = project_workspace_id($projectId);
    if ($workspaceId === null || (int)($_SESSION['workspace_id'] ?? 0) !== $workspaceId) return false;
    if ($user['role'] === 'admin') return true;
    $stmt = db()->prepare('SELECT 1 FROM project_members pm JOIN workspace_members wm ON wm.workspace_id = ? AND wm.user_id = pm.user_id WHERE pm.project_id = ? AND pm.user_id = ? LIMIT 1');
    $stmt->execute([$workspaceId, $projectId, $userId]);
    return (bool)$stmt->fetchColumn();
}

function task_project_id(int $taskId): ?int
{
    $stmt = db()->prepare('SELECT project_id FROM tasks WHERE id = ? LIMIT 1');
    $stmt->execute([$taskId]);
    $projectId = $stmt->fetchColumn();
    return $projectId === false ? null : (int)$projectId;
}

function task_access(int $taskId, int $userId): bool
{
    $projectId = task_project_id($taskId);
    return $projectId !== null && project_access($projectId, $userId);
}

function db_datetime(int $timestamp): string
{
    return date('Y-m-d H:i:s', $timestamp);
}

function login_blocked(string $email, string $ip): bool
{
    $failures = static function (string $where, array $values, int $minutes): int {
        $stmt = db()->prepare('SELECT COUNT(*) FROM login_attempts WHERE successful = 0 AND created_at >= ? AND ' . $where);
        $stmt->execute([db_datetime(time() - $minutes * 60), ...$values]);
        return (int)$stmt->fetchColumn();
    };
    if ($failures('email = ? AND ip_address = ?', [$email, $ip], security_setting('block_minutes')) >= security_setting('login_tries')) return true;
    // Seuils plus hauts et durée fixe pour l'email seul ou l'adresse IP seule : sinon n'importe qui pourrait bloquer les autres longtemps.
    return $failures('ip_address = ?', [$ip], 15) >= 30 || $failures('email = ?', [$email], 15) >= 50;
}

function login_blocked_message(string $what = 'tentatives'): string
{
    return 'Trop de ' . $what . '. Réessayez dans ' . security_setting('block_minutes') . ' minutes.';
}

function record_login_attempt(string $email, string $ip, bool $successful): void
{
    $stmt = db()->prepare('INSERT INTO login_attempts (email, ip_address, successful, created_at) VALUES (?, ?, ?, ?)');
    // Même horloge que login_blocked() : CURRENT_TIMESTAMP est en UTC avec SQLite.
    $stmt->execute([$email, $ip, $successful ? 1 : 0, db_datetime(time())]);
    $older = db_datetime(time() - 24 * 60 * 60);
    db()->prepare('DELETE FROM login_attempts WHERE created_at < ?')->execute([$older]);
}

/* ---------- Espaces, tableaux, cartes et mise en page ---------- */
function ensure_workspace_data(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $pdo = db();
        // Cas normal : un espace existe et aucun tableau n'est orphelin, il n'y a rien à réparer.
        if ($pdo->query('SELECT 1 FROM workspaces WHERE NOT EXISTS (SELECT 1 FROM projects WHERE workspace_id IS NULL) LIMIT 1')->fetchColumn()) return;
        $tables = db_table_names($pdo);
        if (!in_array('workspaces', $tables, true)) return;
        $workspaceCount = (int)$pdo->query('SELECT COUNT(*) FROM workspaces')->fetchColumn();
        if ($workspaceCount === 0) {
            $ownerId = (int)($pdo->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
            if ($ownerId > 0) {
                $pdo->prepare('INSERT INTO workspaces (name, description, owner_id) VALUES (?, ?, ?)')->execute(['Atelier Nova', 'Votre espace de travail', $ownerId]);
                $workspaceId = (int)$pdo->lastInsertId();
                $pdo->prepare(db_insert_ignore_prefix() . 'workspace_members (workspace_id, user_id, role) SELECT ?, id, CASE WHEN id = ? THEN \'owner\' ELSE \'member\' END FROM users WHERE is_active = 1')->execute([$workspaceId, $ownerId]);
                $pdo->prepare('UPDATE projects SET workspace_id = ? WHERE workspace_id IS NULL')->execute([$workspaceId]);
            }
        } else {
            $workspaceId = (int)$pdo->query('SELECT id FROM workspaces ORDER BY id LIMIT 1')->fetchColumn();
            $projectsTable = in_array('projects', $tables, true);
            if ($projectsTable) {
                $columns = db_table_columns($pdo, 'projects');
                if (in_array('workspace_id', $columns, true)) {
                    $pdo->prepare('UPDATE projects SET workspace_id = ? WHERE workspace_id IS NULL')->execute([$workspaceId]);
                }
            }
        }
    } catch (Throwable $e) {
        // Gracefully degrade if workspace migration is incomplete.
    }
}

function workspace_list(array $user): array
{
    static $cache = [];
    $key = $user['id'] . ':' . $user['role'];
    if (isset($cache[$key])) return $cache[$key];
    ensure_workspace_data();
    try {
        $pdo = db();
        if ($user['role'] === 'admin') {
            return $cache[$key] = $pdo->query('SELECT w.*, u.name AS owner_name FROM workspaces w JOIN users u ON u.id = w.owner_id ORDER BY w.created_at, w.id')->fetchAll();
        }
        $stmt = $pdo->prepare('SELECT w.*, u.name AS owner_name FROM workspaces w JOIN users u ON u.id = w.owner_id JOIN workspace_members wm ON wm.workspace_id = w.id WHERE wm.user_id = ? ORDER BY w.created_at, w.id');
        $stmt->execute([(int)$user['id']]);
        return $cache[$key] = $stmt->fetchAll();
    } catch (Throwable $e) {
        return [];
    }
}

function active_workspace(array $user): ?array
{
    try {
        $workspaces = workspace_list($user);
        if (!$workspaces) return null;
        $selectedId = (int)($_SESSION['workspace_id'] ?? 0);
        foreach ($workspaces as $workspace) {
            if ((int)$workspace['id'] === $selectedId) return $workspace;
        }
        $_SESSION['workspace_id'] = (int)$workspaces[0]['id'];
        return $workspaces[0];
    } catch (Throwable $e) {
        return null;
    }
}

function workspace_access(int $workspaceId, array $user): bool
{
    if ($workspaceId <= 0) return false;
    if ($user['role'] === 'admin') return true;
    try {
        $stmt = db()->prepare('SELECT 1 FROM workspace_members WHERE workspace_id = ? AND user_id = ? LIMIT 1');
        $stmt->execute([$workspaceId, (int)$user['id']]);
        return (bool)$stmt->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

function initials(?string $name, string $fallback = '?'): string
{
    $letters = '';
    foreach (preg_split('/[\s\-_.]+/u', trim((string)$name)) ?: [] as $part) {
        if ($part === '') continue;
        $letters .= text_substr($part, 0, 1);
        if (text_length($letters) >= 2) break;
    }
    if (text_length($letters) < 2) $letters = text_substr(trim((string)$name), 0, 2);
    $letters = function_exists('mb_strtoupper') ? mb_strtoupper($letters, 'UTF-8') : strtoupper($letters);
    return $letters !== '' ? $letters : $fallback;
}

function avatar_url(?string $photo): string
{
    return $photo ? route_url('attachment', ['avatar' => $photo]) : '';
}

// Contenu d'une pastille : la photo de la personne, sinon ses initiales.
function avatar_face(?string $name, ?string $photo): string
{
    return $photo ? '<img src="' . e(avatar_url($photo)) . '" alt="" draggable="false">' : e(initials($name));
}

function layout_start(string $title, array $user, string $active = 'dashboard', array $options = []): void
{
    global $layout_workspaces, $layout_workspace, $layout_user;
    $layout_user = $user;
    // Une mise à jour en direct ne doit pas consommer le message destiné à la prochaine page.
    $flash = is_fetch_request() ? null : get_flash();
    $theme = current_theme();
    $userFace = avatar_face($user['name'], $user['avatar']);
    $layout_workspaces = workspace_list($user);
    $layout_workspace = active_workspace($user);
    $workspace = $layout_workspace;
    $boards = $workspace ? project_list((int)$user['id'], $user['role']) : [];
    $currentBoardId = (int)($options['board_id'] ?? 0);
    $boardColor = isset($options['board_color']) ? color_value($options['board_color']) : null;
    $bodyClass = trim(($boardColor ? 'is-board' : '') . ' ' . ($options['body_class'] ?? ''));
    ?><!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="csrf-token" content="<?= e(csrf_token()) ?>"><meta name="atlas-icons" content="<?= e(asset_url('assets/icons.svg')) ?>"><meta name="action-endpoint" content="<?= e(route_url('action')) ?>"><link rel="author" type="text/plain" href="<?= e(app_url('humans.txt')) ?>"><title><?= e($title) ?> · <?= APP_NAME ?></title><?= style_links() ?></head><body class="<?= e($bodyClass) ?>" data-deny="<?= e(implode(' ', array_filter(array_keys(PERMISSIONS), static fn(string $key): bool => !user_can($user, $key)))) ?>"<?= $boardColor ? color_style('board', $boardColor) : '' ?>>
<header class="topnav"><button class="topnav-icon" type="button" data-sidebar-toggle aria-label="Afficher ou masquer le menu" aria-expanded="true"><?= icon('menu') ?></button><a class="topnav-brand" href="<?= e(route_url()) ?>"><?= atlas_logo() ?></a><button class="topnav-workspace" type="button" data-open-workspace><span class="ws-mark"<?= color_style('mark', $workspace['color'] ?? null) ?>><?= e(initials($workspace['name'] ?? 'Atlas')) ?></span><span><?= e($workspace['name'] ?? 'Aucun espace') ?></span><i><?= icon('down') ?></i></button><?php if ($workspace && can_create_project($user, $workspace)): ?><button class="topnav-create" type="button" data-open-project>Créer</button><?php endif; ?><span class="topnav-spacer"></span><label class="topnav-search"><span aria-hidden="true"><?= icon('search') ?></span><input id="globalSearch" type="search" placeholder="Rechercher (Ctrl+K)" autocomplete="off"></label><div class="notif" data-notif><button class="topnav-icon notif-bell" type="button" data-notif-toggle aria-label="Notifications" aria-expanded="false"><?= icon('bell') ?><span class="notif-count" data-notif-count hidden>0</span></button><div class="notif-panel" data-notif-panel hidden><div class="notif-head"><b>Notifications</b><button type="button" class="link-button" data-notif-read-all>Tout marquer comme lu</button></div><div class="notif-list" data-notif-list><p class="notif-empty">Chargement…</p></div></div></div><details class="user-menu"><summary class="avatar" title="<?= e($user['name']) ?>"><?= $userFace ?></summary><div class="user-menu-panel"><span class="um-section">Compte</span><div class="user-menu-head"><span class="avatar avatar-lg"><?= $userFace ?></span><span><b><?= e($user['name']) ?></b><small><?= e($user['email']) ?></small></span></div><a href="<?= e(route_url('profile')) ?>">Gérer le compte</a><hr><span class="um-section"><?= e(APP_NAME) ?></span><a href="<?= e(route_url('profile')) ?>">Profil et visibilité</a><a href="<?= e(route_url('profile', [], 'activite')) ?>">Activité</a><a href="<?= e(route_url('', [], 'mes-cartes')) ?>">Cartes</a><a href="<?= e(route_url('profile', [], 'themes')) ?>">Paramètres</a><?php if ($user['role'] === 'admin'): ?><a href="<?= e(route_url('admin')) ?>">Panel admin</a><?php endif; ?><details class="um-sub"><summary>Thème <i><?= icon('right') ?></i></summary><div class="um-themes"><?php foreach (array_map(static fn(array $item): string => $item['name'], THEMES) + ($user['custom_theme'] ? [$user['custom_theme'] => 'Mon thème'] : []) as $themeId => $themeName): $themeVars = theme_variables(theme_colors($themeId)); ?><form method="post" action="<?= e(route_url('action')) ?>"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="toggle_theme"><input type="hidden" name="theme" value="<?= e($themeId) ?>"><input type="hidden" name="return_to" value="<?= e($_SERVER['REQUEST_URI'] ?? route_url()) ?>"><button type="submit" class="<?= $theme === $themeId ? 'is-current' : '' ?>"><svg class="um-dot" viewBox="0 0 12 12" aria-hidden="true"><path fill="<?= $themeVars['bg'] ?>" d="M0 0h12v12H0z"/><path fill="<?= $themeVars['fill'] ?>" d="M12 0v12H0z"/></svg><?= e($themeName) ?><?= $theme === $themeId ? ' ' . icon('check') : '' ?></button></form><?php endforeach; ?><a href="<?= e(route_url('profile', [], 'mon-theme')) ?>">Créer mon thème…</a></div></details><hr><button type="button" data-open-workspace>Créer un espace de travail</button><hr><button type="button" data-open-shortcuts>Raccourcis</button><hr><form method="post" action="<?= e(route_url('logout')) ?>"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><button type="submit">Se déconnecter</button></form></div></details></header>
<div class="app-shell"><aside class="sidebar" id="sidebar"><div class="sidebar-section"><span class="nav-label">Vos tableaux</span><?php if ($workspace && can_create_project($user, $workspace)): ?><button class="sidebar-add" type="button" data-open-project title="Créer un tableau"><?= icon('plus') ?></button><?php endif; ?></div><nav class="board-nav" data-live="nav"><?php foreach ($boards as $board): ?><a class="board-nav-item <?= (int)$board['id'] === $currentBoardId ? 'active' : '' ?>" href="<?= e(route_url('', ['project' => (int)$board['id']])) ?>"><span class="board-nav-swatch"<?= color_style('mark', $board['color'] ?? null) ?>></span><span><?= e($board['name']) ?></span></a><?php endforeach; ?><?php if (!$boards): ?><p class="sidebar-empty">Aucun tableau pour l’instant.</p><?php endif; ?></nav><p class="sidebar-credit"><?= atlas_credit() ?></p></aside><main class="main-content"><?php if ($flash): ?><div class="flash <?= e($flash['type']) ?>" role="status" aria-live="polite"><span><?= e($flash['message']) ?></span><button type="button" class="flash-close" aria-label="Fermer"><?= icon('close') ?></button></div><?php endif; ?><div class="page-content">
    <?php
}

// Mention exigée par la licence (LICENSE, partie 3) : ne pas la retirer. Une version modifiée ajoute ici « Version modifiée par … ».
function atlas_credit(): string
{
    return 'Atlas, créé par <a href="https://github.com/Sky1957/Atlas" target="_blank" rel="noopener">Sky1957 et The1957Dev</a>';
}

// Page 404, affichée aussi aux visiteurs non connectés : elle ne lit pas la base.
function render_not_found(): never
{
    http_response_code(404);
    ?><!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Page introuvable · Atlas</title><?= style_links() ?></head><body class="auth-split"><?= auth_panel(lost: true) ?><main class="auth-main"><div class="auth-content"><div class="auth-heading"><h1>Cette page est introuvable</h1><p>L’adresse est peut-être incorrecte, ou la page a été déplacée.</p></div><a class="button primary full" href="<?= e(route_url()) ?>">Retour à l’accueil</a></div><footer class="auth-footer"><?= atlas_credit() ?></footer></main></body></html><?php
    exit;
}

function color_swatches(string $selected = '#0c66e4', string $name = 'color'): string
{
    $colors = ['#0c66e4' => 'Bleu', '#1f845a' => 'Vert', '#b38600' => 'Jaune', '#c25100' => 'Orange', '#c9372c' => 'Rouge', '#6e5dc6' => 'Violet', '#ae4787' => 'Rose', '#227d9b' => 'Turquoise', '#5b7f24' => 'Citron vert', '#44546f' => 'Gris'];
    $html = '<div class="color-picker" data-color-picker><input type="hidden" name="' . $name . '" value="' . e(color_value($selected, '#0c66e4')) . '" data-color-input><div class="color-options">';
    foreach ($colors as $hex => $label) $html .= '<button type="button" class="color-swatch" data-color="' . $hex . '" data-display="' . display_color($hex) . '" style="background:' . display_color($hex) . ';color:' . ink_on(display_color($hex)) . '" aria-label="' . e($label) . '" title="' . e($label) . '"></button>';
    return $html . '<label class="color-swatch color-free" data-color-free title="Choisir ma couleur">' . icon('plus') . '<input type="color" aria-label="Choisir ma couleur" value="' . display_color($selected, '#0c66e4') . '"></label></div></div>';
}

function layout_end(): void
{
    global $layout_workspaces, $layout_workspace, $layout_user;
    $workspaces = $layout_workspaces ?? [];
    $workspace = $layout_workspace ?? null;
    $user = $layout_user ?? null;
    ?></div></main></div><div class="modal-backdrop" id="workspaceModal" hidden><div class="modal" role="dialog" aria-modal="true" aria-label="Espaces de travail"><div class="modal-header"><div><span class="eyebrow">Organisation</span><h2>Vos espaces de travail</h2></div><button class="mini-button" type="button" data-close-workspace aria-label="Fermer"><?= icon('close') ?></button></div><form method="post" action="<?= e(route_url('action')) ?>" class="workspace-switch-form"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="switch_workspace"><label>Espace actif<select name="workspace_id" data-workspace-submit><?php foreach ($workspaces as $item): ?><option value="<?= (int)$item['id'] ?>" <?= $workspace && (int)$workspace['id'] === (int)$item['id'] ? 'selected' : '' ?>><?= e($item['name']) ?></option><?php endforeach; ?></select></label></form><div class="workspace-management-list"><?php foreach ($workspaces as $item): ?><div class="workspace-management-row"><div class="workspace-management-info"><?php $canDeleteWorkspace = $user && ($user['role'] === 'admin' || (int)($item['owner_id'] ?? 0) === (int)$user['id']); if ($canDeleteWorkspace && user_can($user, 'create_workspaces')): ?><form method="post" action="<?= e(route_url('action')) ?>"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="color_workspace"><input type="hidden" name="workspace_id" value="<?= (int)$item['id'] ?>"><label class="ws-mark color-edit" title="Changer la couleur"<?= color_style('mark', $item['color'] ?? null) ?>><?= e(initials($item['name'])) ?><input type="color" name="color" value="<?= e(display_color($item['color'] ?? null)) ?>" aria-label="Couleur de l’espace <?= e($item['name']) ?>" data-submit-color></label></form><?php else: ?><span class="ws-mark"<?= color_style('mark', $item['color'] ?? null) ?>><?= e(initials($item['name'])) ?></span><?php endif; ?><span><b><?= e($item['name']) ?></b><small><?= e($item['owner_name'] ?? '') ?></small></span></div><?php if ($canDeleteWorkspace): ?><form method="post" action="<?= e(route_url('action')) ?>" data-confirm="Supprimer l’espace « <?= e($item['name']) ?> » et tout son contenu ? Cette action est définitive."><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="delete_workspace"><input type="hidden" name="workspace_id" value="<?= (int)$item['id'] ?>"><button class="mini-button danger-mini" type="submit">Supprimer</button></form><?php endif; ?></div><?php endforeach; ?></div><div class="form-divider">Créer un nouvel espace</div><form method="post" action="<?= e(route_url('action')) ?>" class="stack-form"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="create_workspace"><label>Nom de l’espace<input name="name" required maxlength="100" placeholder="Ex. Équipe marketing"></label><label>Description<textarea name="description" rows="2" maxlength="300" placeholder="À quoi sert cet espace ?"></textarea></label><div class="field"><span class="field-title">Couleur</span><?= color_swatches() ?></div><div class="modal-actions"><button class="button secondary" type="button" data-close-workspace>Annuler</button><button class="button primary" type="submit">Créer l’espace</button></div></form></div></div><?php if ($user && $workspace && can_create_project($user, $workspace)): ?><div class="modal-backdrop" id="projectModal" hidden><div class="modal modal-sm" role="dialog" aria-modal="true" aria-label="Créer un tableau"><div class="modal-header"><div><span class="eyebrow">Nouveau</span><h2>Créer un tableau</h2></div><button class="mini-button" type="button" data-close-project aria-label="Fermer"><?= icon('close') ?></button></div><form method="post" action="<?= e(route_url('action')) ?>" class="stack-form"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="create_project"><div class="board-preview" data-board-preview><i></i><i></i><i></i></div><div class="field"><span class="field-title">Fond du tableau</span><?= color_swatches() ?></div><label>Titre du tableau<input name="name" required maxlength="120" placeholder="Ex. Lancement du site"></label><label>Description<textarea name="description" rows="2" maxlength="500"></textarea></label><div class="modal-actions"><button class="button secondary" type="button" data-close-project>Annuler</button><button class="button primary" type="submit">Créer</button></div></form></div></div><?php endif; ?><div class="modal-backdrop" id="shortcutsModal" hidden><div class="modal modal-sm" role="dialog" aria-modal="true" aria-label="Raccourcis clavier"><div class="modal-header"><div><span class="eyebrow">Aide</span><h2>Raccourcis clavier</h2></div><button class="mini-button" type="button" data-close-shortcuts aria-label="Fermer"><?= icon('close') ?></button></div><dl class="shortcut-list"><dt><kbd>Ctrl</kbd>+<kbd>K</kbd> ou <kbd>/</kbd></dt><dd>Rechercher / filtrer les cartes</dd><dt><kbd>Échap</kbd></dt><dd>Fermer une fenêtre, annuler un glisser-déposer</dd><dt>Clic droit sur une carte</dt><dd>Menu rapide</dd><dt><kbd>Entrée</kbd></dt><dd>Valider l’ajout d’une carte ou d’une liste</dd><dt><kbd>Ctrl</kbd>+<kbd>V</kbd> dans une carte</dt><dd>Coller une image en pièce jointe</dd><dt>Glisser une image sur une carte ouverte</dt><dd>L’ajouter en pièce jointe</dd></dl></div></div><script src="<?= e(asset_url('assets/app.js')) ?>" defer></script></body></html><?php
}

function nav_link(string $href, string $key, string $icon, string $label, string $active): string
{
    $class = $active === $key ? 'nav-item active' : 'nav-item';
    return '<a class="' . $class . '" href="' . e($href) . '"><span class="nav-item-icon">' . e($icon) . '</span><span class="nav-item-label">' . e($label) . '</span></a>';
}

function can_create_project(array $user, array $workspace): bool
{
    if (user_can($user, 'create_boards')) return true;
    return !isset(permission_overrides($user)['create_boards']) && workspace_owner_id((int)$workspace['id']) === (int)$user['id'];
}

function project_list(int $userId, string $role): array
{
    static $cache = [];
    $workspaceId = (int)($_SESSION['workspace_id'] ?? 0);
    if ($workspaceId <= 0) return [];
    $key = $workspaceId . ':' . $userId . ':' . $role;
    if (isset($cache[$key])) return $cache[$key];
    $select = "SELECT p.*, u.name AS owner_name FROM projects p JOIN users u ON u.id = p.owner_id";
    if ($role === 'admin') {
        $stmt = db()->prepare($select . ' WHERE p.workspace_id = ? ORDER BY p.created_at DESC, p.id DESC');
        $stmt->execute([$workspaceId]);
    } else {
        $stmt = db()->prepare($select . ' JOIN project_members pm ON pm.project_id = p.id WHERE p.workspace_id = ? AND pm.user_id = ? ORDER BY p.created_at DESC, p.id DESC');
        $stmt->execute([$workspaceId, $userId]);
    }
    return $cache[$key] = $stmt->fetchAll();
}

function selected_project(array $projects, int $requestedId = 0): ?array
{
    if (!$projects) return null;
    foreach ($projects as $project) if ((int)$project['id'] === $requestedId) return $project;
    return $requestedId > 0 ? null : $projects[0];
}

// Repère de l'état d'un tableau : s'il change, les pages ouvertes se mettent à jour. La date y est pour la couleur des échéances.
function board_revision(int $projectId): string
{
    $stmt = db()->prepare('SELECT revision FROM projects WHERE id = ?');
    $stmt->execute([$projectId]);
    return (int)$stmt->fetchColumn() . '-' . date('Ymd');
}

// À appeler une fois la modification enregistrée. 0 = tous les tableaux (nom d'une personne, liste des tableaux…).
function touch_board(int $projectId): void
{
    db()->prepare('UPDATE projects SET revision = revision + 1' . ($projectId > 0 ? ' WHERE id = ?' : ''))->execute($projectId > 0 ? [$projectId] : []);
}

function is_fetch_request(): bool
{
    return ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch';
}

function project_lists(int $projectId, bool $archived = false): array
{
    $pdo = db();
    $stmt = $pdo->prepare('SELECT id, name, color, position, sort_every, sort_by FROM lists WHERE project_id = ? AND archived = ? ORDER BY position, id');
    $stmt->execute([$projectId, $archived ? 1 : 0]);
    $lists = $stmt->fetchAll();
    if (!$lists && !$archived) {
        $any = $pdo->prepare('SELECT COUNT(*) FROM lists WHERE project_id = ?');
        $any->execute([$projectId]);
        if ((int)$any->fetchColumn() === 0) create_default_lists($pdo, $projectId);
        else $pdo->prepare('UPDATE lists SET archived = 0 WHERE id = (SELECT id FROM (SELECT id FROM lists WHERE project_id = ? ORDER BY position, id LIMIT 1) AS first_list)')->execute([$projectId]);
        $stmt->execute([$projectId, 0]);
        $lists = $stmt->fetchAll();
    }
    return $lists;
}

// Cartes d'un tableau (non archivées par défaut), avec leurs étiquettes, membres et compteurs. $taskId : une seule carte, archivée ou non.
function project_tasks(int $projectId, bool $archived = false, int $taskId = 0): array
{
    $pdo = db();
    $filter = $taskId > 0 ? ' AND t.id = ?' : '';
    $values = $taskId > 0 ? [$projectId, $taskId] : [$projectId];
    $stmt = $pdo->prepare('SELECT t.*,
        (SELECT COUNT(*) FROM comments c WHERE c.task_id = t.id) AS comment_count,
        (SELECT COUNT(*) FROM attachments a WHERE a.task_id = t.id) AS attachment_count,
        (SELECT a.cover_name FROM attachments a WHERE a.id = t.cover_attachment_id) AS cover_name,
        (SELECT COUNT(*) FROM checklist_items i JOIN checklists k ON k.id = i.checklist_id WHERE k.task_id = t.id) AS check_total,
        (SELECT COUNT(*) FROM checklist_items i JOIN checklists k ON k.id = i.checklist_id WHERE k.task_id = t.id AND i.done = 1) AS check_done
        FROM tasks t WHERE t.project_id = ?' . ($taskId > 0 ? $filter : ' AND t.archived = ' . ($archived ? 1 : 0)) . ' ORDER BY t.position ASC, t.id ASC');
    $stmt->execute($values);
    $tasks = [];
    foreach ($stmt->fetchAll() as $task) { $task['label_ids'] = []; $task['member_ids'] = []; $task['button_ids'] = []; $task['hidden_button_ids'] = []; $tasks[(int)$task['id']] = $task; }
    if (!$tasks) return [];
    $labels = $pdo->prepare('SELECT cl.task_id, cl.label_id FROM card_labels cl JOIN tasks t ON t.id = cl.task_id JOIN labels l ON l.id = cl.label_id WHERE t.project_id = ?' . $filter . ' ORDER BY l.position, l.id');
    $labels->execute($values);
    foreach ($labels->fetchAll() as $row) if (isset($tasks[(int)$row['task_id']])) $tasks[(int)$row['task_id']]['label_ids'][] = (int)$row['label_id'];
    $members = $pdo->prepare('SELECT cm.task_id, cm.user_id FROM card_members cm JOIN tasks t ON t.id = cm.task_id JOIN users u ON u.id = cm.user_id WHERE t.project_id = ?' . $filter . ' ORDER BY u.name');
    $members->execute($values);
    foreach ($members->fetchAll() as $row) if (isset($tasks[(int)$row['task_id']])) $tasks[(int)$row['task_id']]['member_ids'][] = (int)$row['user_id'];
    $buttons = $pdo->prepare('SELECT cb.task_id, cb.automation_id, cb.removed FROM card_buttons cb JOIN tasks t ON t.id = cb.task_id WHERE t.project_id = ?' . $filter);
    $buttons->execute($values);
    foreach ($buttons->fetchAll() as $row) if (isset($tasks[(int)$row['task_id']])) $tasks[(int)$row['task_id']][(int)$row['removed'] === 1 ? 'hidden_button_ids' : 'button_ids'][] = (int)$row['automation_id'];
    return array_values($tasks);
}

function task_row(int $taskId): ?array
{
    $stmt = db()->prepare('SELECT project_id FROM tasks WHERE id = ?');
    $stmt->execute([$taskId]);
    $projectId = $stmt->fetchColumn();
    if ($projectId === false) return null;
    return project_tasks((int)$projectId, false, $taskId)[0] ?? null;
}

function board_labels(int $projectId): array
{
    $stmt = db()->prepare('SELECT id, name, color FROM labels WHERE project_id = ? ORDER BY position, id');
    $stmt->execute([$projectId]);
    $labels = [];
    foreach ($stmt->fetchAll() as $label) $labels[(int)$label['id']] = $label;
    return $labels;
}

// Couleur d'une étiquette ou d'une couverture : un nom de LABEL_COLORS ou une couleur libre.
function label_color(string $color, string $fallback = 'green'): string
{
    if (valid_color($color)) return strtolower($color);
    return array_key_exists($color, LABEL_COLORS) ? $color : $fallback;
}

function label_attributes(string $class, string $color): string
{
    if (!valid_color($color)) return 'class="' . $class . ' lc-' . e($color) . '"';
    return 'class="' . $class . ' lc-free" style="--lc:' . e($color) . ';--lc-text:' . ink_on($color) . '"';
}

function card_due_state(array $task): string
{
    if (empty($task['due_date'])) return 'none';
    if ((int)($task['due_done'] ?? 0) === 1) return 'done';
    return due_state($task['due_date']) ?: 'later';
}

// Adresse de l'image de couverture. Le nom du recadrage y est pour que le navigateur recharge l'image quand il change.
function cover_url(array $task): string
{
    if (empty($task['cover_attachment_id'])) return '';
    return route_url('attachment', ['id' => (int)$task['cover_attachment_id']] + ($task['cover_name'] ? ['cover' => $task['cover_name']] : []));
}

function render_card_front(array $task, array $labels, array $membersById): string
{
    $id = (int)$task['id'];
    $labelIds = array_values(array_filter($task['label_ids'] ?? [], static fn(int $labelId): bool => isset($labels[$labelId])));
    $memberIds = array_values(array_filter($task['member_ids'] ?? [], static fn(int $userId): bool => isset($membersById[$userId])));
    $due = card_due_state($task);
    $html = '<article class="card' . ((int)($task['completed'] ?? 0) === 1 ? ' is-complete' : '') . '" id="card-' . $id . '" tabindex="0" data-card data-id="' . $id . '" data-labels="' . e(implode(' ', $labelIds)) . '" data-members="' . e(implode(' ', $memberIds)) . '" data-buttons="' . e(implode(' ', $task['button_ids'] ?? [])) . '" data-hidden-buttons="' . e(implode(' ', $task['hidden_button_ids'] ?? [])) . '" data-due="' . e($due) . '">';
    if (!empty($task['cover_attachment_id'])) $html .= '<img class="card-cover-img" src="' . e(cover_url($task)) . '" alt="" draggable="false">';
    elseif (label_color((string)$task['cover'], '') !== '') $html .= '<div ' . label_attributes('card-cover', $task['cover']) . '></div>';
    if ($labelIds) {
        $html .= '<div class="card-labels">';
        foreach ($labelIds as $labelId) { $label = $labels[$labelId]; $color = label_color($label['color']); $html .= '<span ' . label_attributes('card-label', $color) . ' title="' . e($label['name'] ?: LABEL_COLORS[$color] ?? $color) . '">' . e($label['name']) . '</span>'; }
        $html .= '</div>';
    }
    $completed = (int)($task['completed'] ?? 0) === 1;
    $html .= '<button type="button" class="card-edit" data-card-edit aria-label="Modifier la carte" title="Modifier">' . icon('pencil') . '</button>';
    $html .= '<span class="card-title">' . ($completed ? '<span class="card-done-icon" title="Terminée">' . icon('check') . '</span>' : '') . e($task['title']) . '</span>';
    $badges = '';
    $start = empty($task['start_date']) ? '' : format_date($task['start_date']);
    if (!empty($task['due_date'])) $badges .= '<span class="badge badge-due ' . e($due) . '" title="' . ($start !== '' ? 'Début et échéance' : 'Échéance') . '">' . icon($due === 'done' ? 'check' : 'date') . ' ' . e(($start !== '' ? $start . ' – ' : '') . format_date($task['due_date'])) . '</span>';
    elseif ($start !== '') $badges .= '<span class="badge" title="Début">' . icon('date') . ' dès le ' . e($start) . '</span>';
    if (trim((string)$task['description']) !== '') $badges .= '<span class="badge" title="Cette carte a une description">' . icon('text') . '</span>';
    if ((int)($task['attachment_count'] ?? 0) > 0) $badges .= '<span class="badge" title="Pièces jointes">' . icon('clip') . ' ' . (int)$task['attachment_count'] . '</span>';
    if ((int)($task['comment_count'] ?? 0) > 0) $badges .= '<span class="badge" title="Commentaires">' . icon('comment') . ' ' . (int)$task['comment_count'] . '</span>';
    if ((int)($task['check_total'] ?? 0) > 0) $badges .= '<span class="badge' . ((int)$task['check_done'] === (int)$task['check_total'] ? ' badge-complete' : '') . '" title="Checklist">' . icon('checklist') . ' ' . (int)$task['check_done'] . '/' . (int)$task['check_total'] . '</span>';
    if ($memberIds) {
        $badges .= '<span class="card-members">';
        foreach ($memberIds as $userId) $badges .= '<span class="avatar avatar-xs" title="' . e($membersById[$userId]['name']) . '">' . avatar_face($membersById[$userId]['name'], $membersById[$userId]['avatar']) . '</span>';
        $badges .= '</span>';
    }
    if ($badges !== '') $html .= '<div class="card-badges">' . $badges . '</div>';
    return $html . '</article>';
}

// $otherListId : l'autre liste concernée par un déplacement, pour prévenir aussi les personnes qui la suivent.
function card_event(int $taskId, string $text, int $otherListId = 0): void
{
    notify_list_watchers($taskId, $text, $otherListId);
    try {
        db()->prepare('INSERT INTO card_events (task_id, user_id, text) VALUES (?, ?, ?)')->execute([$taskId, isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null, text_substr($text, 0, 500)]);
    } catch (Throwable $e) {
        atlas_debug_log($e);
    }
}

// Le logo est blanc : il se pose toujours sur un fond foncé (--logo-bg).
function atlas_logo(): string
{
    return '<img class="brand-logo" src="' . e(asset_url('assets/logo.svg')) . '" width="316" height="84" alt="Atlas">';
}

// Le panneau de la connexion, de l'installation et de la page 404 : le A du logo en grand, dont la colonne est une liste de cartes.
// La dernière carte se pose ($placed) quand on passe à l'étape du code. Sur la page 404 ($lost), elle porte « 404 » et sa place reste vide.
function auth_panel(bool $placed = false, bool $lost = false): string
{
    $card = static fn(int $y, string $class = ''): string => '<g class="auth-block' . $class . '"><rect x="352" y="' . $y . '" width="150" height="104" rx="10"/><path d="M372 ' . ($y + 28) . 'h74M372 ' . ($y + 50) . 'h104"/></g>';
    return '<div class="auth-panel">' . atlas_logo() . '<p>Vos projets, vos équipes et vos échéances, au même endroit.</p><svg class="auth-art" viewBox="0 0 560 560" aria-hidden="true"><path class="auth-bar" d="M-20 560H136L334 120H178Z"/>'
        . $card(456) . $card(342) . ($lost
            ? '<rect class="auth-slot" x="355" y="231" width="144" height="98" rx="8"/><g class="auth-block is-lost"><rect x="352" y="228" width="150" height="104" rx="10"/><text x="427" y="301" text-anchor="middle">404</text></g>'
            : $card(228, $placed ? ' is-placed' : ' is-held')) . '</svg></div>';
}

// Une icône de assets/icons.svg. Elle prend la couleur et la taille du texte.
function icon(string $name): string
{
    return '<svg class="ic" aria-hidden="true"><use href="' . e(asset_url('assets/icons.svg')) . '#' . $name . '"></use></svg>';
}

// Nom d'une étiquette pour l'activité, ou sa couleur si elle n'a pas de nom.
function label_title(int $labelId): string
{
    $stmt = db()->prepare('SELECT name, color FROM labels WHERE id = ?');
    $stmt->execute([$labelId]);
    $label = $stmt->fetch() ?: ['name' => '', 'color' => ''];
    return '« ' . ($label['name'] !== '' ? $label['name'] : (LABEL_COLORS[$label['color']] ?? $label['color'])) . ' »';
}

function user_name(int $userId): string
{
    $stmt = db()->prepare('SELECT name FROM users WHERE id = ?');
    $stmt->execute([$userId]);
    return (string)$stmt->fetchColumn();
}

function date_event(string $what, ?string $date): string
{
    return $date ? 'a fixé ' . $what . ' au ' . format_date($date) : 'a retiré ' . $what;
}

// Note dans l'activité ce qui a changé dans les champs d'une carte.
function card_change_events(int $taskId, array $before, array $fields): void
{
    foreach ($fields as $field => $value) {
        if ((string)$value === (string)$before[$field]) continue;
        $text = match ($field) {
            'title' => 'a renommé cette carte, avant « ' . $before['title'] . ' »',
            'description' => 'a modifié la description',
            'start_date' => date_event('le début', $value),
            'due_date' => date_event('l’échéance', $value),
            'due_done' => $value ? 'a marqué l’échéance comme terminée' : (array_key_exists('due_date', $fields) && !$fields['due_date'] ? '' : 'a marqué l’échéance comme non terminée'),
            'cover' => $value ? 'a changé la couverture' : 'a retiré la couverture',
            'completed' => $value ? 'a marqué cette carte comme terminée' : 'a marqué cette carte comme non terminée',
            default => '',
        };
        if ($text !== '') card_event($taskId, $text);
    }
}

function starred_project_ids(int $userId): array
{
    $stmt = db()->prepare('SELECT project_id FROM board_stars WHERE user_id = ?');
    $stmt->execute([$userId]);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

function format_datetime(?string $value): string
{
    $time = $value ? strtotime($value) : false;
    return $time ? format_date(date('Y-m-d', $time)) . ' à ' . date('H:i', $time) : '';
}

function list_project_id(int $listId): ?int
{
    $stmt = db()->prepare('SELECT project_id FROM lists WHERE id = ? LIMIT 1');
    $stmt->execute([$listId]);
    $projectId = $stmt->fetchColumn();
    return $projectId === false ? null : (int)$projectId;
}

function priority_label(string $priority): string
{
    return ['low' => 'Basse', 'medium' => 'Moyenne', 'high' => 'Haute'][$priority] ?? 'Moyenne';
}

function due_state(?string $date): string
{
    if (!$date) return '';
    $today = date('Y-m-d');
    if ($date < $today) return 'overdue';
    if ($date <= date('Y-m-d', strtotime('+2 days'))) return 'soon';
    return '';
}

function project_members(int $projectId): array
{
    $stmt = db()->prepare('SELECT u.id, u.name, u.email, u.role, u.avatar FROM users u JOIN project_members pm ON pm.user_id = u.id WHERE pm.project_id = ? AND u.is_active = 1 ORDER BY u.name');
    $stmt->execute([$projectId]);
    return $stmt->fetchAll();
}

function format_date(?string $date): string
{
    if (!$date) return '';
    $time = strtotime($date);
    if ($time === false) return '';
    $months = ['janv.', 'févr.', 'mars', 'avr.', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.'];
    return (int)date('j', $time) . ' ' . $months[(int)date('n', $time) - 1];
}

function card_details(int $taskId, array $user): array
{
    $pdo = db();
    $task = task_row($taskId);
    if (!$task) throw new RuntimeException('Carte introuvable.');
    $checklists = [];
    $stmt = $pdo->prepare('SELECT id, title FROM checklists WHERE task_id = ? ORDER BY position, id');
    $stmt->execute([$taskId]);
    $items = $pdo->prepare('SELECT id, text, done, start_date, due_date, user_id FROM checklist_items WHERE checklist_id = ? ORDER BY position, id');
    foreach ($stmt->fetchAll() as $checklist) {
        $items->execute([(int)$checklist['id']]);
        $checklists[] = ['id' => (int)$checklist['id'], 'title' => $checklist['title'], 'items' => array_map(static fn(array $item): array => ['id' => (int)$item['id'], 'text' => $item['text'], 'done' => (int)$item['done'] === 1, 'start' => $item['start_date'] ?? '', 'due' => $item['due_date'] ?? '', 'user_id' => (int)$item['user_id']], $items->fetchAll())];
    }
    $feed = [];
    $stmt = $pdo->prepare('SELECT c.id, c.body, c.created_at, c.user_id, u.name, u.avatar FROM comments c LEFT JOIN users u ON u.id = c.user_id WHERE c.task_id = ? ORDER BY c.created_at DESC, c.id DESC LIMIT 100');
    $stmt->execute([$taskId]);
    foreach ($stmt->fetchAll() as $row) $feed[] = ['type' => 'comment', 'id' => (int)$row['id'], 'author' => $row['name'] ?? 'Ancien membre', 'initials' => initials($row['name'] ?? '?'), 'photo' => avatar_url($row['avatar']), 'text' => $row['body'], 'at' => $row['created_at'], 'when' => format_datetime($row['created_at']), 'can_delete' => (int)$row['user_id'] === (int)$user['id'] || user_can($user, 'moderate_comments')];
    $stmt = $pdo->prepare('SELECT e.id, e.text, e.created_at, u.name, u.avatar FROM card_events e LEFT JOIN users u ON u.id = e.user_id WHERE e.task_id = ? ORDER BY e.created_at DESC, e.id DESC LIMIT 100');
    $stmt->execute([$taskId]);
    foreach ($stmt->fetchAll() as $row) $feed[] = ['type' => 'event', 'id' => (int)$row['id'], 'author' => $row['name'] ?? 'Ancien membre', 'initials' => initials($row['name'] ?? '?'), 'photo' => avatar_url($row['avatar']), 'text' => $row['text'], 'at' => $row['created_at'], 'when' => format_datetime($row['created_at'])];
    usort($feed, static fn(array $a, array $b): int => [$b['at'], $b['id']] <=> [$a['at'], $a['id']]);
    $attachments = [];
    $stmt = $pdo->prepare('SELECT id, filename, mime, size, created_at FROM attachments WHERE task_id = ? ORDER BY created_at DESC, id DESC');
    $stmt->execute([$taskId]);
    foreach ($stmt->fetchAll() as $row) $attachments[] = ['id' => (int)$row['id'], 'filename' => $row['filename'], 'is_image' => isset(UPLOAD_IMAGE_TYPES[$row['mime']]), 'size' => (int)$row['size'], 'when' => format_datetime($row['created_at']), 'url' => route_url('attachment', ['id' => (int)$row['id']]), 'download_url' => route_url('attachment', ['id' => (int)$row['id'], 'download' => 1])];
    $listName = $pdo->prepare('SELECT name FROM lists WHERE id = ?');
    $listName->execute([(int)$task['list_id']]);
    return [
        'id' => (int)$task['id'],
        'title' => $task['title'],
        'description' => $task['description'],
        'list_id' => (int)$task['list_id'],
        'list_name' => (string)$listName->fetchColumn(),
        'start_date' => $task['start_date'] ?? '',
        'due_date' => $task['due_date'] ?? '',
        'due_done' => (int)$task['due_done'] === 1,
        'due_state' => card_due_state($task),
        'cover' => $task['cover'] ?? '',
        'cover_attachment_id' => (int)($task['cover_attachment_id'] ?? 0),
        'cover_url' => cover_url($task),
        'completed' => (int)($task['completed'] ?? 0) === 1,
        'attachments' => $attachments,
        'archived' => (int)$task['archived'] === 1,
        'label_ids' => $task['label_ids'],
        'member_ids' => $task['member_ids'],
        'me_member' => in_array((int)$user['id'], $task['member_ids'], true),
        'checklists' => $checklists,
        'buttons' => $task['button_ids'] ?? [],
        'hidden_buttons' => $task['hidden_button_ids'] ?? [],
        'feed' => $feed,
    ];
}

/* ---------- Accueil ---------- */
// Une carte est faite si elle est terminée ou si son échéance l’est, comme dans le Gantt.
const CARD_DONE_SQL = '(t.completed = 1 OR (t.due_date IS NOT NULL AND t.due_done = 1))';

// Repère de l’état de l’accueil, comme board_revision(). La minute y est pour les « il y a 5 min ».
function home_revision(array $user, ?array $workspace, array $projects, array $starred): string
{
    return md5(json_encode([$user['name'], $user['role'], $user['permissions'], $workspace, $projects, $starred, date('YmdHi')]));
}

// Listes, membres et avancement de tous ces tableaux, en trois requêtes quel que soit leur nombre.
// $projects vient de project_list() : seulement les tableaux que la personne peut ouvrir.
function home_boards(array $projects): array
{
    $boards = [];
    foreach ($projects as $project) $boards[(int)$project['id']] = ['lists' => [], 'members' => [], 'total' => 0, 'done' => 0, 'late' => 0, 'next' => null];
    if (!$boards) return [];
    $in = implode(',', array_keys($boards));
    foreach (db()->query("SELECT id, project_id, name FROM lists WHERE project_id IN ($in) AND archived = 0 ORDER BY position, id")->fetchAll() as $list) {
        $boards[(int)$list['project_id']]['lists'][(int)$list['id']] = ['name' => $list['name'], 'total' => 0, 'done' => 0, 'late' => 0];
    }
    $done = CARD_DONE_SQL;
    $stmt = db()->prepare("SELECT t.project_id, t.list_id, COUNT(*) AS total, SUM(CASE WHEN $done THEN 1 ELSE 0 END) AS done, SUM(CASE WHEN t.due_date < ? AND NOT $done THEN 1 ELSE 0 END) AS late, MIN(CASE WHEN t.due_date >= ? AND NOT $done THEN t.due_date END) AS next_due FROM tasks t WHERE t.project_id IN ($in) AND t.archived = 0 GROUP BY t.project_id, t.list_id");
    $stmt->execute([date('Y-m-d'), date('Y-m-d')]);
    foreach ($stmt->fetchAll() as $row) {
        $board = &$boards[(int)$row['project_id']];
        if (!isset($board['lists'][(int)$row['list_id']])) continue; // liste archivée
        foreach (['total', 'done', 'late'] as $key) {
            $board['lists'][(int)$row['list_id']][$key] = (int)$row[$key];
            $board[$key] += (int)$row[$key];
        }
        if ($row['next_due'] !== null && ($board['next'] === null || $row['next_due'] < $board['next'])) $board['next'] = $row['next_due'];
    }
    unset($board);
    foreach (db()->query("SELECT pm.project_id, u.name, u.avatar FROM project_members pm JOIN users u ON u.id = pm.user_id WHERE pm.project_id IN ($in) AND u.is_active = 1 ORDER BY u.name")->fetchAll() as $member) {
        $boards[(int)$member['project_id']]['members'][] = $member;
    }
    return $boards;
}

// Cartes à faire confiées à la personne, les plus pressées d’abord.
function home_cards(int $userId, array $projectIds): array
{
    if (!$projectIds) return [];
    $stmt = db()->prepare('SELECT t.id, t.title, t.due_date, t.due_done, p.id AS project_id, p.name AS project_name, p.color AS project_color, l.name AS list_name FROM tasks t JOIN card_members cm ON cm.task_id = t.id JOIN projects p ON p.id = t.project_id JOIN lists l ON l.id = t.list_id WHERE cm.user_id = ? AND t.project_id IN (' . implode(',', $projectIds) . ') AND t.archived = 0 AND l.archived = 0 AND NOT ' . CARD_DONE_SQL . ' ORDER BY CASE WHEN t.due_date IS NULL THEN 1 ELSE 0 END, t.due_date, t.id DESC');
    $stmt->execute([$userId]);
    return $stmt->fetchAll();
}

function home_card_group(?string $due): string
{
    if (!$due) return 'Sans échéance';
    if ($due < date('Y-m-d')) return 'En retard';
    if ($due === date('Y-m-d')) return 'Aujourd’hui';
    return $due <= date('Y-m-d', strtotime('+7 days')) ? 'Dans les 7 jours' : 'Plus tard';
}

// Derniers changements et commentaires. Ceux d’une même personne sur une même carte, à la suite, ne font qu’une ligne.
function home_activity(array $projectIds, int $limit = 8): array
{
    if (!$projectIds) return [];
    $rows = [];
    foreach (['card_events' => 'text', 'comments' => 'body'] as $table => $column) {
        $sql = "SELECT x.id, x.$column AS text, x.created_at, x.user_id, x.task_id, t.title, t.project_id, u.name, u.avatar FROM $table x JOIN tasks t ON t.id = x.task_id LEFT JOIN users u ON u.id = x.user_id WHERE t.project_id IN (" . implode(',', $projectIds) . ') ORDER BY x.id DESC LIMIT 40';
        foreach (db()->query($sql)->fetchAll() as $row) $rows[] = $row + ['comment' => $table === 'comments'];
    }
    usort($rows, static fn(array $a, array $b): int => [$b['created_at'], $b['id']] <=> [$a['created_at'], $a['id']]);
    $lines = [];
    foreach ($rows as $row) {
        $last = array_key_last($lines);
        if ($last !== null && !$row['comment'] && !$lines[$last]['comment'] && $lines[$last]['task_id'] === $row['task_id'] && $lines[$last]['user_id'] === $row['user_id']) {
            $lines[$last]['count']++;
            continue;
        }
        if (count($lines) === $limit) break;
        $lines[] = $row + ['count' => 1];
    }
    return $lines;
}

// « il y a 5 min ». $now vient de la base : son horloge n’a pas toujours le fuseau de PHP (SQLite est en UTC).
function format_ago(string $date, string $now): string
{
    $seconds = max(0, strtotime($now . ' UTC') - strtotime($date . ' UTC'));
    if ($seconds < 60) return 'à l’instant';
    if ($seconds < 3600) return 'il y a ' . intdiv($seconds, 60) . ' min';
    if ($seconds < 86400) return 'il y a ' . intdiv($seconds, 3600) . ' h';
    if ($seconds < 172800) return 'hier';
    if ($seconds < 604800) return 'il y a ' . intdiv($seconds, 86400) . ' jours';
    return 'le ' . format_date(date('Y-m-d', time() - $seconds));
}

function count_label(int $count, string $one, string $many): string
{
    return $count . ' ' . ($count > 1 ? $many : $one);
}

/* ---------- Notifications ---------- */
function notify(int $userId, ?int $taskId, string $type, string $text): void
{
    $actorId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
    if ($userId <= 0 || (!in_array($type, ['due', 'update'], true) && $userId === $actorId)) return;
    try {
        db()->prepare('INSERT INTO notifications (user_id, actor_id, task_id, type, text) VALUES (?, ?, ?, ?, ?)')->execute([$userId, $actorId, $taskId, $type, text_substr($text, 0, 600)]);
    } catch (Throwable $e) {
        atlas_debug_log($e);
    }
}

// Prévient les personnes qui suivent la liste de cette carte. Un avis non lu sur la même carte est remplacé : une seule ligne par carte.
function notify_list_watchers(int $taskId, string $text, int $otherListId = 0, array $except = []): void
{
    $actorId = (int)($_SESSION['user_id'] ?? 0);
    try {
        // Une personne retirée du tableau garde ses réglages, mais n'est plus prévenue.
        $stmt = db()->prepare("SELECT DISTINCT lp.user_id, t.title FROM tasks t JOIN list_prefs lp ON lp.watched = 1 AND lp.list_id IN (t.list_id, ?) JOIN projects p ON p.id = t.project_id JOIN users u ON u.id = lp.user_id AND u.is_active = 1 WHERE t.id = ? AND lp.user_id != ? AND (u.role = 'admin' OR EXISTS (SELECT 1 FROM project_members pm JOIN workspace_members wm ON wm.user_id = pm.user_id AND wm.workspace_id = p.workspace_id WHERE pm.project_id = p.id AND pm.user_id = lp.user_id))");
        $stmt->execute([$otherListId, $taskId, $actorId]);
        $watchers = $stmt->fetchAll();
        if (!$watchers) return;
        $card = 'la carte « ' . $watchers[0]['title'] . ' »';
        $message = user_name($actorId) . ' ' . (str_contains($text, 'cette carte') ? str_replace('cette carte', $card, $text) : $text . ' sur ' . $card);
        foreach ($watchers as $watcher) {
            if (in_array((int)$watcher['user_id'], $except, true)) continue;
            db()->prepare("DELETE FROM notifications WHERE user_id = ? AND task_id = ? AND type = 'watch' AND read_at IS NULL")->execute([(int)$watcher['user_id'], $taskId]);
            notify((int)$watcher['user_id'], $taskId, 'watch', $message);
        }
    } catch (Throwable $e) {
        atlas_debug_log($e);
    }
}

// Crée au plus une fois par carte les rappels d'échéance (moins de 24 h) pour l'utilisateur.
function generate_due_notifications(int $userId): void
{
    try {
        $stmt = db()->prepare("SELECT t.id, t.title, t.due_date FROM tasks t JOIN card_members cm ON cm.task_id = t.id WHERE cm.user_id = ? AND t.archived = 0 AND t.completed = 0 AND t.due_done = 0 AND t.due_date IS NOT NULL AND t.due_date <= ? AND NOT EXISTS (SELECT 1 FROM notifications n WHERE n.user_id = cm.user_id AND n.task_id = t.id AND n.type = 'due')");
        $stmt->execute([$userId, date('Y-m-d', strtotime('+1 day'))]);
        foreach ($stmt->fetchAll() as $task) {
            $late = $task['due_date'] < date('Y-m-d');
            notify($userId, (int)$task['id'], 'due', ($late ? 'L’échéance est dépassée pour « ' : 'L’échéance approche pour « ') . $task['title'] . ' » (' . format_date($task['due_date']) . ').');
        }
    } catch (Throwable $e) {
        atlas_debug_log($e);
    }
}

// Prévient un administrateur une seule fois par version, et retire l'avis une fois la version installée ou dépassée.
function generate_update_notification(int $userId): void
{
    try {
        $update = update_state(false, true);
        $text = $update['available'] ? 'La version ' . $update['release']['version'] . ' d’Atlas est disponible.' : '';
        $stmt = db()->prepare("SELECT id, text FROM notifications WHERE user_id = ? AND type = 'update'");
        $stmt->execute([$userId]);
        $known = array_column($stmt->fetchAll(), 'text', 'id');
        foreach ($known as $id => $old) if ($old !== $text) db()->prepare('DELETE FROM notifications WHERE id = ?')->execute([$id]);
        if ($text !== '' && !in_array($text, $known, true)) notify($userId, null, 'update', $text);
    } catch (Throwable $e) {
        atlas_debug_log($e);
    }
}

function user_notifications(int $userId, int $limit = 30): array
{
    $stmt = db()->prepare('SELECT n.id, n.type, n.text, n.read_at, n.created_at, n.task_id, t.project_id, u.name AS actor_name, u.avatar AS actor_avatar FROM notifications n LEFT JOIN tasks t ON t.id = n.task_id LEFT JOIN users u ON u.id = n.actor_id WHERE n.user_id = ? ORDER BY n.created_at DESC, n.id DESC LIMIT ' . max(1, min(100, $limit)));
    $stmt->execute([$userId]);
    $unread = db()->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND read_at IS NULL');
    $unread->execute([$userId]);
    return [
        'unread' => (int)$unread->fetchColumn(),
        'items' => array_map(static fn(array $row): array => [
            'id' => (int)$row['id'], 'type' => $row['type'], 'text' => $row['text'], 'read' => $row['read_at'] !== null, 'when' => format_datetime($row['created_at']),
            'actor' => $row['actor_name'] ?? '', 'initials' => initials($row['type'] === 'due' ? 'Échéance' : ($row['actor_name'] ?? 'Atlas')), 'photo' => avatar_url($row['actor_avatar']),
            'url' => $row['type'] === 'update' ? route_url('admin', ['section' => 'updates']) : ($row['task_id'] && $row['project_id'] ? route_url('', ['project' => (int)$row['project_id']], 'card-' . (int)$row['task_id']) : ''),
        ], $stmt->fetchAll()),
    ];
}

// Mentions « @prénom » ou « @prénomnom » parmi les membres du tableau.
function mentioned_user_ids(string $body, array $members): array
{
    preg_match_all('/@([\p{L}\p{N}._-]{2,})/u', $body, $matches);
    $ids = [];
    $norm = static fn(string $value): string => function_exists('mb_strtolower') ? mb_strtolower(preg_replace('/[\s._-]+/u', '', $value), 'UTF-8') : strtolower(preg_replace('/[\s._-]+/', '', $value));
    foreach ($matches[1] as $token) {
        $token = $norm($token);
        foreach ($members as $member) {
            $first = $norm(explode(' ', trim($member['name']))[0] ?? '');
            if ($token === $norm($member['name']) || $token === $first) $ids[(int)$member['id']] = true;
        }
    }
    return array_keys($ids);
}

// Cartes d'un tableau et leurs sous-tâches (éléments de checklist), dans l'ordre des listes, pour le diagramme de Gantt.
function gantt_rows(int $projectId, array $lists, array $tasks): array
{
    $subtasks = [];
    $stmt = db()->prepare('SELECT i.id, i.text, i.done, i.start_date, i.due_date, i.user_id, k.task_id FROM checklist_items i JOIN checklists k ON k.id = i.checklist_id JOIN tasks t ON t.id = k.task_id WHERE t.project_id = ? AND t.archived = 0 ORDER BY k.position, k.id, i.position, i.id');
    $stmt->execute([$projectId]);
    foreach ($stmt->fetchAll() as $row) $subtasks[(int)$row['task_id']][] = ['id' => (int)$row['id'], 'title' => $row['text'], 'start' => $row['start_date'] ?? '', 'due' => $row['due_date'] ?? '', 'done' => (int)$row['done'] === 1, 'user_id' => (int)$row['user_id']];
    $rows = array_fill_keys(array_map(static fn(array $list): int => (int)$list['id'], $lists), []);
    foreach ($tasks as $task) {
        if (!isset($rows[(int)$task['list_id']])) continue;
        $rows[(int)$task['list_id']][] = ['id' => (int)$task['id'], 'title' => $task['title'], 'list_id' => (int)$task['list_id'], 'cover' => (string)$task['cover'], 'label_ids' => array_values($task['label_ids'] ?? []), 'start' => $task['start_date'] ?? '', 'due' => $task['due_date'] ?? '', 'done' => (int)$task['completed'] === 1 || (!empty($task['due_date']) && (int)$task['due_done'] === 1), 'member_ids' => $task['member_ids'], 'subtasks' => $subtasks[(int)$task['id']] ?? []];
    }
    return array_merge(...array_values($rows));
}

function card_title(int $taskId): string
{
    $stmt = db()->prepare('SELECT title FROM tasks WHERE id = ?');
    $stmt->execute([$taskId]);
    return (string)$stmt->fetchColumn();
}

// Insère une carte à une position d’une liste puis renumérote les listes concernées.
function place_task(PDO $pdo, int $taskId, int $listId, int $position): void
{
    $current = $pdo->prepare('SELECT list_id FROM tasks WHERE id = ?');
    $current->execute([$taskId]);
    $oldListId = (int)$current->fetchColumn();
    $idsStmt = $pdo->prepare('SELECT id FROM tasks WHERE list_id = ? AND id != ? AND archived = 0 ORDER BY position, id');
    $idsStmt->execute([$listId, $taskId]);
    $ids = array_map('intval', $idsStmt->fetchAll(PDO::FETCH_COLUMN));
    array_splice($ids, min($position, count($ids)), 0, [$taskId]);
    $update = $pdo->prepare('UPDATE tasks SET list_id = ?, position = ?, updated_at = CASE WHEN id = ? THEN CURRENT_TIMESTAMP ELSE updated_at END WHERE id = ?');
    foreach ($ids as $index => $id) $update->execute([$listId, $index, $taskId, $id]);
    if ($oldListId > 0 && $oldListId !== $listId) {
        $idsStmt->execute([$oldListId, $taskId]);
        $renumber = $pdo->prepare('UPDATE tasks SET position = ? WHERE id = ?');
        foreach (array_map('intval', $idsStmt->fetchAll(PDO::FETCH_COLUMN)) as $index => $id) $renumber->execute([$index, $id]);
    }
}

// Place une liste parmi celles qu'on voit ; les listes archivées restent à la fin.
function place_list(PDO $pdo, int $projectId, int $listId, int $position): void
{
    $stmt = $pdo->prepare('SELECT id FROM lists WHERE project_id = ? AND id != ? ORDER BY archived, position, id');
    $stmt->execute([$projectId, $listId]);
    $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    array_splice($ids, min(max(0, $position), count($ids)), 0, [$listId]);
    $update = $pdo->prepare('UPDATE lists SET position = ? WHERE id = ?');
    foreach ($ids as $index => $id) $update->execute([$index, $id]);
}

// Réglages personnels des listes d'un tableau : [liste => ['collapsed' => 0, 'pinned' => 1, 'watched' => 0]].
function list_prefs(int $projectId, int $userId): array
{
    $stmt = db()->prepare('SELECT lp.list_id, lp.collapsed, lp.pinned, lp.watched FROM list_prefs lp JOIN lists l ON l.id = lp.list_id WHERE l.project_id = ? AND lp.user_id = ?');
    $stmt->execute([$projectId, $userId]);
    $prefs = [];
    foreach ($stmt->fetchAll() as $row) $prefs[(int)$row['list_id']] = $row;
    return $prefs;
}

/* ---------- Tri automatique des listes ---------- */
const LIST_SORTS = ['due' => 'échéance', 'name' => 'nom', 'newest' => 'plus récentes d’abord', 'oldest' => 'plus anciennes d’abord'];

function sort_list(PDO $pdo, int $listId, string $by): void
{
    $stmt = $pdo->prepare('SELECT id, title, due_date FROM tasks WHERE list_id = ? AND archived = 0 ORDER BY position, id');
    $stmt->execute([$listId]);
    $cards = $stmt->fetchAll();
    $collator = $by === 'name' && class_exists('Collator') ? new Collator('fr_FR') : null;
    usort($cards, static fn(array $a, array $b): int => match ($by) {
        'due' => ($a['due_date'] ?? '9999') <=> ($b['due_date'] ?? '9999'),
        'name' => $collator ? $collator->compare($a['title'], $b['title']) : strnatcasecmp($a['title'], $b['title']),
        'newest' => (int)$b['id'] <=> (int)$a['id'],
        default => (int)$a['id'] <=> (int)$b['id'],
    });
    $update = $pdo->prepare('UPDATE tasks SET position = ? WHERE id = ?');
    foreach ($cards as $index => $card) $update->execute([$index, (int)$card['id']]);
}

// Atlas n'a pas de tâche de fond : le tri du jour se fait à la première ouverture du tableau, avant de l'afficher.
// Une page restée ouverte la redemande d'elle-même à minuit (board_revision).
function run_list_sorts(int $projectId): void
{
    try {
        $pdo = db();
        $since = ['day' => date('Y-m-d'), 'monday' => date('Y-m-d', strtotime('monday this week'))];
        $stmt = $pdo->prepare('SELECT id, sort_every, sort_by, sorted_on FROM lists WHERE project_id = ? AND sort_every IS NOT NULL AND archived = 0');
        $stmt->execute([$projectId]);
        $sorted = false;
        foreach ($stmt->fetchAll() as $list) {
            $day = $since[$list['sort_every']] ?? '';
            if ($day === '' || (string)$list['sorted_on'] >= $day) continue;
            // Deux pages ouvertes en même temps : une seule fait le tri.
            $claim = $pdo->prepare('UPDATE lists SET sorted_on = ? WHERE id = ? AND (sorted_on IS NULL OR sorted_on < ?)');
            $claim->execute([date('Y-m-d'), (int)$list['id'], $day]);
            if ($claim->rowCount() === 0) continue;
            $pdo->beginTransaction();
            sort_list($pdo, (int)$list['id'], (string)$list['sort_by']);
            $pdo->commit();
            $sorted = true;
        }
        if ($sorted) touch_board($projectId);
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        atlas_debug_log($e);
    }
}

/* ---------- Automatisations (règles et boutons de carte) ---------- */
// Se lit « Quand [une personne] … ». Une nouvelle interaction : l’ajouter ici, puis appeler fire_automations() dans action.php.
const AUTOMATION_TRIGGERS = [
    'button_pressed' => 'appuie sur un bouton',
    'card_created' => 'ajoute une carte',
    'card_moved' => 'déplace une carte',
    'card_entered' => 'ajoute une carte ou en déplace une',
    'card_copied' => 'copie une carte',
    'card_renamed' => 'renomme une carte',
    'description_changed' => 'modifie la description d’une carte',
    'cover_changed' => 'change la couverture d’une carte',
    'card_completed' => 'marque une carte comme terminée',
    'card_uncompleted' => 'marque une carte comme non terminée',
    'card_archived' => 'archive une carte',
    'card_restored' => 'restaure une carte archivée',
    'label_added' => 'ajoute une étiquette',
    'label_removed' => 'retire une étiquette',
    'member_added' => 'ajoute un membre à une carte',
    'member_removed' => 'retire un membre d’une carte',
    'due_set' => 'fixe ou change une échéance',
    'due_removed' => 'retire une échéance',
    'due_done' => 'marque une échéance comme terminée',
    'due_undone' => 'marque une échéance comme non terminée',
    'checklist_added' => 'ajoute une checklist',
    'checklist_deleted' => 'supprime une checklist',
    'check_item_added' => 'ajoute un élément à une checklist',
    'check_item_done' => 'coche un élément de checklist',
    'check_item_undone' => 'décoche un élément de checklist',
    'check_item_deleted' => 'supprime un élément de checklist',
    'checklist_done' => 'termine toutes les checklists d’une carte',
    'comment_added' => 'publie un commentaire',
    'comment_deleted' => 'supprime un commentaire',
    'attachment_added' => 'ajoute une pièce jointe',
    'attachment_deleted' => 'supprime une pièce jointe',
];
// Ce que la règle peut préciser ; l’identifiant choisi est dans automations.trigger_list_id (0 = n’importe lequel).
const AUTOMATION_TARGETS = [
    'card_created' => 'list', 'card_moved' => 'list', 'card_entered' => 'list',
    'label_added' => 'label', 'label_removed' => 'label',
    'member_added' => 'member', 'member_removed' => 'member',
    'button_pressed' => 'button',
];
const AUTOMATION_ACTIONS = [
    'move_list' => 'Déplacer la carte vers la liste',
    'move_top' => 'Mettre la carte en haut de sa liste',
    'add_label' => 'Ajouter l’étiquette',
    'remove_label' => 'Retirer l’étiquette',
    'add_member' => 'Ajouter le membre',
    'remove_member' => 'Retirer le membre',
    'join' => 'M’ajouter à la carte',
    'complete' => 'Marquer la carte comme terminée',
    'uncomplete' => 'Marquer la carte comme non terminée',
    'due_in' => 'Fixer l’échéance dans N jours',
    'due_done' => 'Marquer l’échéance comme terminée',
    'due_remove' => 'Retirer l’échéance',
    'add_checklist' => 'Ajouter une checklist',
    'comment' => 'Publier un commentaire',
    'archive' => 'Archiver la carte',
    'add_button' => 'Ajouter le bouton à la carte',
    'remove_button' => 'Retirer le bouton de la carte',
];

function board_automations(int $projectId, ?string $kind = null): array
{
    $sql = 'SELECT * FROM automations WHERE project_id = ?' . ($kind ? ' AND kind = ?' : '') . ' ORDER BY kind, id';
    $stmt = db()->prepare($sql);
    $stmt->execute($kind ? [$projectId, $kind] : [$projectId]);
    return array_map(static function (array $row): array {
        $row['id'] = (int)$row['id'];
        $row['trigger_list_id'] = (int)$row['trigger_list_id'];
        $row['trigger_user_id'] = (int)$row['trigger_user_id'];
        $row['enabled'] = (int)$row['enabled'] === 1;
        $row['only_added'] = (int)($row['only_added'] ?? 0) === 1;
        $row['members_only'] = (int)($row['members_only'] ?? 0) === 1;
        $row['actions'] = json_decode((string)$row['actions'], true) ?: [];
        return $row;
    }, $stmt->fetchAll());
}

// Valide une liste d'actions envoyée par le navigateur (on ne garde que ce qui appartient au tableau).
function sanitize_automation_actions(array $raw, int $projectId, string $kind = 'rule'): array
{
    $buttons = array_map(static fn(array $b): int => $b['id'], board_automations($projectId, 'card_button'));
    $lists = array_map(static fn(array $l): int => (int)$l['id'], project_lists($projectId));
    $labels = array_map(static fn(array $l): int => (int)$l['id'], board_labels($projectId));
    $members = array_map(static fn(array $m): int => (int)$m['id'], project_members($projectId));
    $clean = [];
    foreach (array_slice($raw, 0, 10) as $action) {
        if (!is_array($action) || !isset(AUTOMATION_ACTIONS[$action['type'] ?? ''])) continue;
        $type = $action['type'];
        $item = ['type' => $type];
        if ($type === 'move_list') { $item['list_id'] = (int)($action['list_id'] ?? 0); if (!in_array($item['list_id'], $lists, true)) continue; }
        if ($type === 'add_label' || $type === 'remove_label') { $item['label_id'] = (int)($action['label_id'] ?? 0); if (!in_array($item['label_id'], $labels, true)) continue; }
        if ($type === 'add_member' || $type === 'remove_member') { $item['user_id'] = (int)($action['user_id'] ?? 0); if (!in_array($item['user_id'], $members, true)) continue; }
        if ($type === 'due_in') $item['days'] = max(0, min(365, (int)($action['days'] ?? 0)));
        if ($type === 'add_button' || $type === 'remove_button') { $item['button_id'] = (int)($action['button_id'] ?? 0); if (!in_array($item['button_id'], $buttons, true)) continue; }
        if ($type === 'add_checklist' || $type === 'comment') { $item['text'] = text_substr(trim((string)($action['text'] ?? '')), 0, $type === 'comment' ? 1000 : 160); if ($item['text'] === '') continue; }
        $clean[] = $item;
    }
    return $clean;
}

function automation_summary(array $automation, array $listNames, array $labelsById, array $membersById): string
{
    $parts = [];
    foreach ($automation['actions'] as $action) {
        $text = AUTOMATION_ACTIONS[$action['type']] ?? $action['type'];
        if (isset($action['list_id'])) $text .= ' « ' . ($listNames[$action['list_id']] ?? '?') . ' »';
        if (isset($action['label_id'])) { $label = $labelsById[$action['label_id']] ?? null; $text .= ' « ' . ($label ? ($label['name'] !== '' ? $label['name'] : (LABEL_COLORS[$label['color']] ?? $label['color'])) : '?') . ' »'; }
        if (isset($action['user_id'])) $text .= ' ' . ($membersById[$action['user_id']]['name'] ?? '?');
        if ($action['type'] === 'due_in') $text = 'Fixer l’échéance dans ' . $action['days'] . ' jour' . ($action['days'] > 1 ? 's' : '');
        if (isset($action['text'])) $text .= ' « ' . $action['text'] . ' »';
        $parts[] = $text;
    }
    return implode(', puis ', $parts) ?: 'Aucune action';
}

// Exécute des actions sur une carte. Renvoie les déclencheurs provoqués (ex. un déplacement).
function run_automation_actions(int $taskId, array $actions, array $user, string $origin, bool $evenArchived = false): array
{
    $pdo = db();
    $fired = [];
    foreach ($actions as $action) {
        $state = $pdo->prepare('SELECT list_id, archived, completed, due_date, due_done FROM tasks WHERE id = ?');
        $state->execute([$taskId]);
        $task = $state->fetch();
        if (!$task || ((int)$task['archived'] === 1 && !$evenArchived)) break;
        switch ($action['type']) {
            case 'move_list':
                if ((int)$task['list_id'] !== (int)$action['list_id'] && list_project_id((int)$action['list_id']) === task_project_id($taskId)) {
                    $pdo->beginTransaction();
                    place_task($pdo, $taskId, (int)$action['list_id'], PHP_INT_MAX);
                    $pdo->commit();
                    card_event($taskId, 'a déplacé cette carte vers « ' . list_name_of((int)$action['list_id']) . ' » (' . $origin . ')', (int)$task['list_id']);
                    $fired[] = ['card_moved', (int)$action['list_id']];
                }
                break;
            case 'move_top':
                $pdo->beginTransaction();
                place_task($pdo, $taskId, (int)$task['list_id'], 0);
                $pdo->commit();
                break;
            case 'add_label':
                $exists = $pdo->prepare('SELECT 1 FROM card_labels WHERE task_id = ? AND label_id = ?');
                $exists->execute([$taskId, $action['label_id']]);
                if (!$exists->fetchColumn()) {
                    $pdo->prepare('INSERT INTO card_labels (task_id, label_id) VALUES (?, ?)')->execute([$taskId, $action['label_id']]);
                    card_event($taskId, 'a ajouté l’étiquette ' . label_title((int)$action['label_id']) . ' (' . $origin . ')');
                    $fired[] = ['label_added', (int)$action['label_id']];
                }
                break;
            case 'remove_label':
                $removed = $pdo->prepare('DELETE FROM card_labels WHERE task_id = ? AND label_id = ?');
                $removed->execute([$taskId, $action['label_id']]);
                if ($removed->rowCount() === 0) break;
                card_event($taskId, 'a retiré l’étiquette ' . label_title((int)$action['label_id']) . ' (' . $origin . ')');
                $fired[] = ['label_removed', (int)$action['label_id']];
                break;
            case 'add_member':
            case 'join':
                $memberId = $action['type'] === 'join' ? (int)$user['id'] : (int)$action['user_id'];
                if (!in_array($memberId, array_map(static fn(array $m): int => (int)$m['id'], project_members((int)task_project_id($taskId))), true)) break;
                $exists = $pdo->prepare('SELECT 1 FROM card_members WHERE task_id = ? AND user_id = ?');
                $exists->execute([$taskId, $memberId]);
                if (!$exists->fetchColumn()) {
                    $pdo->prepare('INSERT INTO card_members (task_id, user_id) VALUES (?, ?)')->execute([$taskId, $memberId]);
                    notify($memberId, $taskId, 'member', $user['name'] . ' vous a ajouté à la carte « ' . card_title($taskId) . ' » (automatisation).');
                    card_event($taskId, ($memberId === (int)$user['id'] ? 'a rejoint cette carte' : 'a ajouté ' . user_name($memberId) . ' à cette carte') . ' (' . $origin . ')');
                    $fired[] = ['member_added', $memberId];
                }
                break;
            case 'remove_member':
                $removed = $pdo->prepare('DELETE FROM card_members WHERE task_id = ? AND user_id = ?');
                $removed->execute([$taskId, $action['user_id']]);
                if ($removed->rowCount() === 0) break;
                card_event($taskId, 'a retiré ' . user_name((int)$action['user_id']) . ' de cette carte (' . $origin . ')');
                $fired[] = ['member_removed', (int)$action['user_id']];
                break;
            case 'complete':
            case 'uncomplete':
                $value = $action['type'] === 'complete' ? 1 : 0;
                if ((int)$task['completed'] !== $value) {
                    $pdo->prepare('UPDATE tasks SET completed = ? WHERE id = ?')->execute([$value, $taskId]);
                    card_event($taskId, ($value ? 'a marqué cette carte comme terminée' : 'a marqué cette carte comme non terminée') . ' (' . $origin . ')');
                    $fired[] = [$value ? 'card_completed' : 'card_uncompleted', 0];
                }
                break;
            case 'due_in':
                $due = date('Y-m-d', strtotime('+' . (int)$action['days'] . ' days'));
                $pdo->prepare('UPDATE tasks SET due_date = ?, due_done = 0 WHERE id = ?')->execute([$due, $taskId]);
                if ($due === $task['due_date']) break;
                card_event($taskId, date_event('l’échéance', $due) . ' (' . $origin . ')');
                $fired[] = ['due_set', 0];
                break;
            case 'due_done':
                if ($task['due_date'] === null || (int)$task['due_done'] === 1) break;
                $pdo->prepare('UPDATE tasks SET due_done = 1 WHERE id = ?')->execute([$taskId]);
                card_event($taskId, 'a marqué l’échéance comme terminée (' . $origin . ')');
                $fired[] = ['due_done', 0];
                break;
            case 'due_remove':
                $pdo->prepare('UPDATE tasks SET due_date = NULL, due_done = 0 WHERE id = ?')->execute([$taskId]);
                if ($task['due_date'] === null) break;
                card_event($taskId, date_event('l’échéance', null) . ' (' . $origin . ')');
                $fired[] = ['due_removed', 0];
                break;
            case 'add_checklist':
                $position = $pdo->prepare('SELECT COALESCE(MAX(position), -1) + 1 FROM checklists WHERE task_id = ?');
                $position->execute([$taskId]);
                $pdo->prepare('INSERT INTO checklists (task_id, title, position) VALUES (?, ?, ?)')->execute([$taskId, $action['text'], (int)$position->fetchColumn()]);
                card_event($taskId, 'a ajouté la checklist « ' . $action['text'] . ' » (' . $origin . ')');
                $fired[] = ['checklist_added', 0];
                break;
            case 'comment':
                $pdo->prepare('INSERT INTO comments (task_id, user_id, body) VALUES (?, ?, ?)')->execute([$taskId, $user['id'], $action['text']]);
                notify_list_watchers($taskId, 'a commenté cette carte');
                $fired[] = ['comment_added', 0];
                break;
            case 'archive':
                if ((int)$task['archived'] === 1) break;
                $pdo->prepare('UPDATE tasks SET archived = 1 WHERE id = ?')->execute([$taskId]);
                card_event($taskId, 'a archivé cette carte (' . $origin . ')');
                $fired[] = ['card_archived', 0];
                break 2;
            case 'add_button':
            case 'remove_button':
                // Retirer masque le bouton sur cette carte, même s'il est normalement visible partout.
                $pdo->prepare('DELETE FROM card_buttons WHERE task_id = ? AND automation_id = ?')->execute([$taskId, $action['button_id']]);
                $pdo->prepare('INSERT INTO card_buttons (task_id, automation_id, removed) VALUES (?, ?, ?)')->execute([$taskId, $action['button_id'], $action['type'] === 'remove_button' ? 1 : 0]);
                break;
        }
    }
    return $fired;
}

function list_name_of(int $listId): string
{
    $stmt = db()->prepare('SELECT name FROM lists WHERE id = ?');
    $stmt->execute([$listId]);
    return (string)$stmt->fetchColumn();
}

// Lance les règles actives correspondant à ce que $user vient de faire. $targetId : liste, étiquette, membre ou bouton concerné (AUTOMATION_TARGETS).
// Une règle agit au plus une fois par carte et par requête : pas de boucle entre règles (ex. un commentaire qui en publie un autre).
function fire_automations(int $taskId, string $trigger, int $targetId, array $user, int $depth = 0): bool
{
    static $done = [];
    if ($depth > 3) return false;
    try {
        $projectId = (int)task_project_id($taskId);
        $ran = false;
        foreach (board_automations($projectId, 'rule') as $rule) {
            $matches = $rule['trigger_type'] === $trigger || ($rule['trigger_type'] === 'card_entered' && in_array($trigger, ['card_created', 'card_moved'], true));
            if (!$rule['enabled'] || !$matches) continue;
            if ($rule['trigger_list_id'] > 0 && $rule['trigger_list_id'] !== $targetId) continue;
            if ($rule['trigger_user_id'] > 0 && $rule['trigger_user_id'] !== (int)$user['id']) continue;
            if (isset($done[$taskId][$rule['id']])) continue;
            $done[$taskId][$rule['id']] = true;
            $ran = true;
            $origin = $rule['name'] !== '' ? 'règle « ' . $rule['name'] . ' »' : 'automatisation';
            // La carte vient peut-être d’être archivée par l’interaction elle-même.
            $evenArchived = in_array($trigger, ['card_archived', 'button_pressed'], true);
            foreach (run_automation_actions($taskId, $rule['actions'], $user, $origin, $evenArchived) as [$next, $nextTarget]) {
                fire_automations($taskId, $next, $nextTarget, $user, $depth + 1);
            }
        }
        return $ran;
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        atlas_debug_log($e);
        return false;
    }
}

function checklists_all_done(int $taskId): bool
{
    $stmt = db()->prepare('SELECT COUNT(*) AS total, SUM(CASE WHEN i.done = 1 THEN 1 ELSE 0 END) AS done FROM checklist_items i JOIN checklists k ON k.id = i.checklist_id WHERE k.task_id = ?');
    $stmt->execute([$taskId]);
    $row = $stmt->fetch();
    return (int)$row['total'] > 0 && (int)$row['total'] === (int)$row['done'];
}
