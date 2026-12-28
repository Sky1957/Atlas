<?php
declare(strict_types=1);
if (!defined('ATLAS_ROUTE')) { http_response_code(404); exit; } // Page ouverte seulement par router.php.
require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/../update.php';
require_once __DIR__ . '/discord.php';
require_once __DIR__ . '/twofa.php';

$user = require_role('admin');
$pdo = db();

$sections = [
    'overview' => ['label' => 'Vue d’ensemble', 'icon' => 'home'],
    'users' => ['label' => 'Utilisateurs', 'icon' => 'person'],
    'projects' => ['label' => 'Tableaux', 'icon' => 'board'],
    'security' => ['label' => 'Sécurité', 'icon' => 'shield'],
    'mail' => ['label' => 'E-mails', 'icon' => 'mail'],
    'discord' => ['label' => 'Discord', 'icon' => 'channel'],
    'updates' => ['label' => 'Mises à jour', 'icon' => 'update'],
];
$requestedSection = $_GET['section'] ?? 'overview';
$activeSection = is_string($requestedSection) && isset($sections[$requestedSection]) ? $requestedSection : 'overview';

$users = $pdo->query('SELECT u.id, u.name, u.email, u.role, u.avatar, u.permissions, u.login_mode, u.twofa_email, u.totp_secret, u.is_active, u.last_login_at, u.created_at, (SELECT COUNT(*) FROM card_members cm JOIN tasks t ON t.id = cm.task_id WHERE cm.user_id = u.id AND t.archived = 0) AS card_count FROM users u ORDER BY u.created_at DESC, u.id DESC')->fetchAll();
$projects = $pdo->query('SELECT p.*, u.name AS owner_name, w.name AS workspace_name,
    (SELECT COUNT(*) FROM tasks t WHERE t.project_id = p.id AND t.archived = 0) AS task_count,
    (SELECT COUNT(*) FROM tasks t WHERE t.project_id = p.id AND t.archived = 0 AND t.completed = 1) AS done_count,
    (SELECT COUNT(*) FROM project_members pm WHERE pm.project_id = p.id) AS member_count
    FROM projects p JOIN users u ON u.id = p.owner_id LEFT JOIN workspaces w ON w.id = p.workspace_id ORDER BY p.created_at DESC, p.id DESC')->fetchAll();
$auditLogs = $pdo->query('SELECT a.*, u.name, u.avatar FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id ORDER BY a.created_at DESC, a.id DESC LIMIT 40')->fetchAll();
$failedStmt = $pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE successful = 0 AND created_at >= ?');
$failedStmt->execute([date('Y-m-d H:i:s', time() - 86400)]);
$overdueStmt = $pdo->prepare('SELECT COUNT(*) FROM tasks WHERE archived = 0 AND completed = 0 AND due_done = 0 AND due_date IS NOT NULL AND due_date < ?');
$overdueStmt->execute([date('Y-m-d')]);
$stats = [
    'users' => count($users),
    'active_users' => count(array_filter($users, static fn(array $u): bool => (int)$u['is_active'] === 1)),
    'projects' => count($projects),
    'tasks' => (int)$pdo->query('SELECT COUNT(*) FROM tasks WHERE archived = 0')->fetchColumn(),
    'done' => (int)$pdo->query('SELECT COUNT(*) FROM tasks WHERE archived = 0 AND completed = 1')->fetchColumn(),
    'overdue' => (int)$overdueStmt->fetchColumn(),
    'comments' => (int)$pdo->query('SELECT COUNT(*) FROM comments')->fetchColumn(),
    'failed_logins' => (int)$failedStmt->fetchColumn(),
];
$donePercent = $stats['tasks'] ? (int)round($stats['done'] * 100 / $stats['tasks']) : 0;

// Activité des 14 derniers jours : cartes créées et commentaires, par jour.
$days = [];
for ($i = 13; $i >= 0; $i--) $days[date('Y-m-d', strtotime('-' . $i . ' days'))] = ['cards' => 0, 'comments' => 0];
$from = array_key_first($days) . ' 00:00:00';
foreach ([['tasks', 'cards'], ['comments', 'comments']] as [$table, $key]) {
    $stmt = $pdo->prepare('SELECT created_at FROM ' . $table . ' WHERE created_at >= ?');
    $stmt->execute([$from]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $createdAt) {
        $day = substr((string)$createdAt, 0, 10);
        if (isset($days[$day])) $days[$day][$key]++;
    }
}
$maxDay = max(1, ...array_map(static fn(array $d): int => $d['cards'] + $d['comments'], array_values($days)));
$weekdays = ['dim.', 'lun.', 'mar.', 'mer.', 'jeu.', 'ven.', 'sam.'];
$roleNames = ['admin' => 'Administrateur', 'manager' => 'Manager', 'member' => 'Membre'];
$auditNames = ['login' => 'Connexion', 'logout' => 'Déconnexion', 'create' => 'Création', 'update' => 'Modification', 'delete' => 'Suppression', 'move' => 'Déplacement', 'comment' => 'Commentaire', 'automation' => 'Automatisation', 'labels' => 'Étiquettes', 'create_user' => 'Création d’un compte', 'toggle_user' => 'Compte activé / désactivé', 'toggle_active' => 'Compte activé / désactivé', 'change_role' => 'Changement de rôle', 'change_permissions' => 'Rôle et permissions modifiés', 'update_user' => 'Compte modifié', 'delete_user' => 'Compte supprimé', 'reset_password' => 'Mot de passe réinitialisé', 'forgot_password' => 'Mot de passe oublié, changé par e-mail', 'update_profile' => 'Profil modifié', 'change_password' => 'Mot de passe changé', 'add_member' => 'Membre ajouté', 'remove_member' => 'Membre retiré', 'install_update' => 'Mise à jour d’Atlas', 'save_discord' => 'Discord relié', 'disconnect_discord' => 'Discord déconnecté', 'save_mail' => 'Envoi d’e-mails réglé', 'disconnect_mail' => 'Envoi d’e-mails arrêté', 'change_login_mode' => 'Connexion ou A2F modifiée', 'reset_twofa' => 'A2F désactivée par un administrateur', 'logout_sessions' => 'Appareils déconnectés'];
foreach (SECURITY_SETTINGS as $key => $setting) $auditNames['security_' . $key] = 'Réglage « ' . $setting['label'] . ' »';
$account = null;
if ($activeSection === 'users' && isset($_GET['user'])) {
    foreach ($users as $item) if ((int)$item['id'] === (int)$_GET['user']) $account = $item;
}
if ($account) {
    $owned = [];
    foreach (['workspaces' => 'owner_id', 'projects' => 'owner_id', 'tasks' => 'created_by'] as $table => $column) {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM ' . $table . ' WHERE ' . $column . ' = ?');
        $stmt->execute([(int)$account['id']]);
        $owned[$table] = (int)$stmt->fetchColumn();
    }
}
// Choix du rôle et cases de permissions, communs à la création et à la gestion d'un compte.
$permissionFields = static function (string $role, array $account) use ($roleNames): void {
    $roleHints = ['admin' => 'Tous les droits et le panel admin', 'manager' => 'Crée et gère ses tableaux', 'member' => 'Travaille sur les tableaux partagés'];
    $probe = ['role' => $role, 'permissions' => $account['permissions'] ?? ''];
    ?><div data-permissions>
        <fieldset class="adm-roles"><legend class="field-title">Rôle</legend><?php foreach (array_reverse($roleNames, true) as $roleId => $roleName): ?><label class="adm-role-choice"><input type="radio" name="role" value="<?= e($roleId) ?>" <?= $role === $roleId ? 'checked' : '' ?>><span><b><?= e($roleName) ?></b><small><?= e($roleHints[$roleId]) ?></small></span></label><?php endforeach; ?></fieldset>
        <p class="adm-perm-all">Un administrateur a toutes les permissions, il n’y a rien à régler.</p>
        <div class="adm-perm-groups"><?php foreach (array_unique(array_column(PERMISSIONS, 'group')) as $group): ?><fieldset class="adm-perms"><legend class="field-title"><?= e($group) ?></legend><?php foreach (PERMISSIONS as $key => $permission): if ($permission['group'] !== $group) continue; ?><label class="check-row"><input type="checkbox" name="permissions[]" value="<?= e($key) ?>" data-roles="<?= e(implode(' ', $permission['roles'])) ?>" <?= user_can($probe, $key) ? 'checked' : '' ?>><span><b><?= e($permission['label']) ?></b><?php if ($permission['hint'] !== ''): ?><small><?= e($permission['hint']) ?></small><?php endif; ?></span></label><?php endforeach; ?></fieldset><?php endforeach; ?></div>
    </div><?php
};
$update = update_state();
$csrf = e(csrf_token());
$actionUrl = e(route_url('action'));
$sectionUrl = static fn(string $section): string => route_url('admin', ['section' => $section]);
$firstName = explode(' ', trim($user['name']))[0] ?? '';
layout_start('Administration · ' . $sections[$activeSection]['label'], $user, 'admin');
?>
<div class="adm">
    <header class="adm-hero">
        <div class="adm-hero-text"><span class="adm-kicker">Panel admin</span><h1>Bonjour <?= e($firstName) ?> <?= icon('spark') ?></h1><p>Tout ce qui se passe sur <?= e(APP_NAME) ?>, au même endroit.</p></div>
        <div class="adm-hero-meta"><span class="adm-pill adm-pill-ok"><?= icon('dot') ?> En ligne</span><span class="adm-pill"><?= e(db_driver() === 'mysql' ? 'MySQL' : 'SQLite') ?></span><span class="adm-pill">PHP <?= e(PHP_VERSION) ?></span><span class="adm-pill">v<?= e(APP_VERSION) ?></span></div>
    </header>

    <nav class="adm-tabs" aria-label="Sections de l’administration">
        <?php foreach ($sections as $key => $section): ?><a class="adm-tab <?= $activeSection === $key ? 'is-active' : '' ?>" href="<?= e($sectionUrl($key)) ?>" <?= $activeSection === $key ? 'aria-current="page"' : '' ?>><span aria-hidden="true"><?= icon($section['icon']) ?></span><?= e($section['label']) ?><?php if ($key === 'updates' && $update['available']): ?><b class="adm-badge" aria-label="1 mise à jour disponible">1</b><?php endif; ?></a><?php endforeach; ?>
    </nav>

    <?php /* Avec les règles fournies, Nginx envoie /admin à router.php. S'il passe par index.php, elles manquent et data/ est public. */
    if (defined('ATLAS_VIA_INDEX') && stripos((string)($_SERVER['SERVER_SOFTWARE'] ?? ''), 'nginx') !== false): ?><p class="adm-update-note is-warn" role="alert"><b>Vos données privées sont peut-être téléchargeables.</b> Les règles de <code>nginx-router.conf.example</code> ne sont pas actives sur ce serveur. Ajoutez-les à la configuration de Nginx, puis redémarrez-le (voir README, « Nginx »).</p><?php endif; ?>

    <?php if ($activeSection === 'overview'): ?>
        <section class="adm-kpis">
            <article class="adm-kpi kpi-blue"><span class="adm-kpi-icon"><?= icon('person') ?></span><div><small>Utilisateurs</small><strong><?= $stats['users'] ?></strong><span><?= $stats['active_users'] ?> actifs</span></div></article>
            <article class="adm-kpi kpi-purple"><span class="adm-kpi-icon"><?= icon('board') ?></span><div><small>Tableaux</small><strong><?= $stats['projects'] ?></strong><span><?= $stats['tasks'] ?> cartes</span></div></article>
            <article class="adm-kpi kpi-green"><span class="adm-kpi-icon"><?= icon('check') ?></span><div><small>Cartes terminées</small><strong><?= $donePercent ?> %</strong><span><?= $stats['done'] ?> sur <?= $stats['tasks'] ?></span></div></article>
            <article class="adm-kpi <?= $stats['overdue'] ? 'kpi-red' : 'kpi-orange' ?>"><span class="adm-kpi-icon"><?= icon('clock') ?></span><div><small>En retard</small><strong><?= $stats['overdue'] ?></strong><span>échéance dépassée</span></div></article>
        </section>
        <div class="adm-grid">
            <article class="adm-card adm-span-2">
                <div class="adm-card-head"><div><h2>Activité des 14 derniers jours</h2><p>Cartes créées et commentaires publiés.</p></div><div class="adm-legend"><span class="lg-cards">Cartes</span><span class="lg-comments">Commentaires</span></div></div>
                <div class="adm-chart" role="img" aria-label="Activité des 14 derniers jours">
                    <?php foreach ($days as $day => $count): $total = $count['cards'] + $count['comments']; ?>
                        <div class="adm-bar" title="<?= e(format_date($day)) ?> : <?= $count['cards'] ?> carte(s), <?= $count['comments'] ?> commentaire(s)">
                            <b><?= $total ?: '' ?></b>
                            <div class="adm-bar-track"><div class="adm-bar-stack bar-h-<?= (int)round($total * 20 / $maxDay) ?>"><i class="bar-share-<?= $total ? (int)round($count['comments'] * 10 / $total) : 0 ?>"></i></div></div>
                            <small><?= e($weekdays[(int)date('w', strtotime($day))]) ?></small>
                        </div>
                    <?php endforeach; ?>
                </div>
            </article>
            <article class="adm-card">
                <div class="adm-card-head"><div><h2>Santé de l’installation</h2><p>Les points à surveiller.</p></div></div>
                <ul class="adm-checks">
                    <li class="<?= $stats['failed_logins'] > 10 ? 'is-warn' : 'is-ok' ?>"><b><?= $stats['failed_logins'] ?> échec(s) de connexion</b><small>Dernières 24 heures</small></li>
                    <li class="<?= $stats['overdue'] ? 'is-warn' : 'is-ok' ?>"><b><?= $stats['overdue'] ?> carte(s) en retard</b><small>Échéance dépassée, non terminée</small></li>
                    <li class="is-ok"><b>Sessions et protection CSRF</b><small>Actives sur toutes les actions</small></li>
                    <li class="is-ok"><b><?= $stats['comments'] ?> commentaire(s)</b><small>Depuis l’installation</small></li>
                </ul>
            </article>
            <article class="adm-card">
                <div class="adm-card-head"><div><h2>Derniers inscrits</h2></div><a class="adm-link" href="<?= e($sectionUrl('users')) ?>">Tout voir <?= icon('next') ?></a></div>
                <ul class="adm-people"><?php foreach (array_slice($users, 0, 5) as $item): ?><li><span class="avatar avatar-sm"><?= avatar_face($item['name'], $item['avatar']) ?></span><span><b><?= e($item['name']) ?></b><small><?= e($roleNames[$item['role']] ?? $item['role']) ?> · <?= e(format_datetime($item['created_at'])) ?></small></span></li><?php endforeach; ?></ul>
            </article>
            <article class="adm-card adm-span-2">
                <div class="adm-card-head"><div><h2>Dernières actions</h2></div><a class="adm-link" href="<?= e($sectionUrl('security')) ?>">Journal complet <?= icon('next') ?></a></div>
                <ul class="adm-timeline"><?php foreach (array_slice($auditLogs, 0, 6) as $log): ?><li><span class="avatar avatar-xs"><?= avatar_face($log['name'] ?: 'Système', $log['avatar']) ?></span><span><b><?= e($log['name'] ?: 'Système') ?></b> · <?= e($auditNames[$log['action']] ?? $log['action']) ?></span><small><?= e(format_datetime($log['created_at'])) ?></small></li><?php endforeach; ?><?php if (!$auditLogs): ?><li class="muted-block">Rien pour l’instant.</li><?php endif; ?></ul>
            </article>
        </div>

    <?php elseif ($activeSection === 'users' && $account): $isMe = (int)$account['id'] === (int)$user['id']; $accountId = (int)$account['id']; $isOn = (int)$account['is_active'] === 1; ?>
        <a class="adm-link adm-back" href="<?= e($sectionUrl('users')) ?>"><?= icon('back') ?> Tous les comptes</a>
        <article class="adm-card adm-account-head"><span class="avatar avatar-lg"><?= avatar_face($account['name'], $account['avatar']) ?></span><div><h2><?= e($account['name']) ?><?= $isMe ? ' <em class="adm-you">vous</em>' : '' ?></h2><p class="adm-muted"><?= e($account['email']) ?> · inscrit le <?= e(format_datetime($account['created_at'])) ?> · dernière connexion : <?= $account['last_login_at'] ? e(format_datetime($account['last_login_at'])) : 'jamais' ?></p></div><span class="adm-status <?= $isOn ? 'is-on' : 'is-off' ?>"><?= $isOn ? 'Actif' : 'Désactivé' ?></span></article>
        <div class="adm-grid adm-grid-account">
            <article class="adm-card">
                <div class="adm-card-head"><div><h2>Rôle et permissions</h2><p>Le rôle donne les droits de départ. Cochez ou décochez ensuite pour cette personne.</p></div></div>
                <?php if ($isMe): ?><p class="muted-block">Vous êtes administrateur : vous avez tous les droits. Vous ne pouvez pas modifier les vôtres, pour ne pas perdre l’accès au panel.</p><?php else: ?>
                <form class="admin-form" method="post" action="<?= $actionUrl ?>"><input type="hidden" name="_csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="save_permissions"><input type="hidden" name="user_id" value="<?= $accountId ?>">
                    <?php $permissionFields($account['role'], $account); ?>
                    <button class="button primary" type="submit">Enregistrer les droits</button>
                </form><?php endif; ?>
            </article>
            <div class="adm-stack">
                <article class="adm-card">
                    <div class="adm-card-head"><h2>Identité</h2></div>
                    <form class="admin-form" method="post" action="<?= $actionUrl ?>"><input type="hidden" name="_csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="update_user"><input type="hidden" name="user_id" value="<?= $accountId ?>">
                        <label>Nom complet<input name="name" required minlength="2" maxlength="100" value="<?= e($account['name']) ?>" autocomplete="off"></label>
                        <label>Email<input name="email" type="email" required maxlength="190" value="<?= e($account['email']) ?>" autocomplete="off"></label>
                        <button class="button secondary" type="submit">Enregistrer</button>
                    </form>
                </article>
                <article class="adm-card">
                    <div class="adm-card-head"><h2>Mot de passe</h2></div>
                    <form class="admin-form" method="post" action="<?= $actionUrl ?>"><input type="hidden" name="_csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="reset_password"><input type="hidden" name="user_id" value="<?= $accountId ?>">
                        <label>Nouveau mot de passe<input name="password" type="password" required minlength="<?= security_setting('password_min') ?>" autocomplete="new-password"><small><?= security_setting('password_min') ?> caractères minimum.</small></label>
                        <button class="button secondary" type="submit">Changer le mot de passe</button>
                    </form>
                </article>
                <article class="adm-card">
                    <div class="adm-card-head"><div><h2>Connexion</h2><p><?= e(LOGIN_MODES[login_mode($account)]['label']) ?></p></div></div>
                    <?php if ($isMe): ?><a class="button secondary" href="<?= e(route_url('profile', [], 'connexion')) ?>">Régler mon A2F</a>
                    <?php elseif ($account['login_mode'] !== 'password'): ?><form method="post" action="<?= $actionUrl ?>" data-confirm="Désactiver l’A2F de <?= e($account['name']) ?> ? Ce compte se connectera avec son mot de passe seul."><input type="hidden" name="_csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="reset_twofa"><input type="hidden" name="user_id" value="<?= $accountId ?>"><button class="button secondary" type="submit">Désactiver les codes</button></form>
                    <?php else: ?><p class="muted-block">Chaque personne active son A2F depuis son profil.</p><?php endif; ?>
                    <form method="post" action="<?= $actionUrl ?>" data-confirm="<?= $isMe ? 'Déconnecter vos autres appareils ?' : 'Déconnecter tous les appareils de ' . e($account['name']) . ' ?' ?>"><input type="hidden" name="_csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="logout_sessions"><input type="hidden" name="user_id" value="<?= $accountId ?>"><button class="button secondary" type="submit"><?= $isMe ? 'Déconnecter mes autres appareils' : 'Déconnecter ses appareils' ?></button></form>
                </article>
                <?php if (!$isMe): ?>
                <article class="adm-card">
                    <div class="adm-card-head"><div><h2>Accès au compte</h2><p><?= $isOn ? 'Désactiver bloque la connexion sans rien effacer.' : 'Ce compte ne peut plus se connecter.' ?></p></div></div>
                    <form method="post" action="<?= $actionUrl ?>" data-confirm="<?= $isOn ? 'Désactiver' : 'Réactiver' ?> le compte de <?= e($account['name']) ?> ?"><input type="hidden" name="_csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="toggle_user"><input type="hidden" name="user_id" value="<?= $accountId ?>"><button class="button secondary" type="submit"><?= $isOn ? 'Désactiver le compte' : 'Réactiver le compte' ?></button></form>
                </article>
                <article class="adm-card adm-danger">
                    <div class="adm-card-head"><div><h2>Supprimer le compte</h2><p>Définitif. <?= $owned['workspaces'] ?> espace(s), <?= $owned['projects'] ?> tableau(x) et <?= $owned['tasks'] ?> carte(s) créée(s) passent à la personne choisie. Ses commentaires restent, signés « Ancien membre ».</p></div></div>
                    <form class="admin-form" method="post" action="<?= $actionUrl ?>" data-confirm="Supprimer définitivement le compte de <?= e($account['name']) ?> ? Cette action est irréversible."><input type="hidden" name="_csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="delete_user"><input type="hidden" name="user_id" value="<?= $accountId ?>">
                        <label>Transférer à<select name="heir_id"><?php foreach ($users as $item): if ((int)$item['id'] === $accountId || !(int)$item['is_active']) continue; ?><option value="<?= (int)$item['id'] ?>" <?= (int)$item['id'] === (int)$user['id'] ? 'selected' : '' ?>><?= e($item['name']) ?> · <?= e($item['email']) ?></option><?php endforeach; ?></select></label>
                        <button class="button danger" type="submit">Supprimer définitivement</button>
                    </form>
                </article>
                <?php endif; ?>
            </div>
        </div>

    <?php elseif ($activeSection === 'users'): ?>
        <article class="adm-card adm-table-card">
            <div class="adm-card-head"><div><h2>Comptes</h2><p><?= $stats['users'] ?> comptes, <?= $stats['active_users'] ?> actifs.</p></div><label class="adm-search"><span aria-hidden="true"><?= icon('search') ?></span><input type="search" placeholder="Filtrer les comptes…" data-adm-filter="users" aria-label="Filtrer les comptes"></label></div>
            <div class="adm-table" data-adm-rows="users">
                <div class="adm-row adm-row-head"><span>Utilisateur</span><span>Rôle</span><span>Statut</span><span>Dernière connexion</span><span></span></div>
                <?php foreach ($users as $item): $isMe = (int)$item['id'] === (int)$user['id']; ?>
                <div class="adm-row" data-adm-row>
                    <span class="adm-user"><span class="avatar avatar-sm"><?= avatar_face($item['name'], $item['avatar']) ?></span><span><b><?= e($item['name']) ?><?= $isMe ? ' <em class="adm-you">vous</em>' : '' ?></b><small><?= e($item['email']) ?> · <?= (int)$item['card_count'] ?> carte(s)</small></span></span>
                    <span class="adm-role"><?= e($roleNames[$item['role']] ?? $item['role']) ?><?php if ($item['role'] !== 'admin' && permission_overrides($item)): ?> <em class="adm-you">personnalisé</em><?php endif; ?></span>
                    <span><span class="adm-status <?= (int)$item['is_active'] ? 'is-on' : 'is-off' ?>"><?= (int)$item['is_active'] ? 'Actif' : 'Désactivé' ?></span></span>
                    <span class="adm-muted"><?= $item['last_login_at'] ? e(format_datetime($item['last_login_at'])) : 'Jamais' ?></span>
                    <span class="adm-row-actions"><a class="mini-button" href="<?= e(route_url('admin', ['section' => 'users', 'user' => (int)$item['id']])) ?>" aria-label="Gérer le compte de <?= e($item['name']) ?>">Gérer</a></span>
                </div>
                <?php endforeach; ?>
            </div>
        </article>
        <article class="adm-card" id="add-user">
            <div class="adm-card-head"><div><h2><?= icon('plus') ?> Nouveau compte</h2><p>Ajouté à l’espace de travail actif.</p></div></div>
            <form class="admin-form" method="post" action="<?= $actionUrl ?>"><input type="hidden" name="_csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="create_user">
                <div class="adm-create-fields">
                    <label>Nom complet<input name="name" required minlength="2" maxlength="100" value="<?= old('name') ?>" autocomplete="off"></label>
                    <label>Email<input name="email" type="email" required maxlength="190" value="<?= old('email') ?>" autocomplete="off"></label>
                    <label>Mot de passe<input name="password" type="password" required minlength="<?= security_setting('password_min') ?>" autocomplete="new-password"><small><?= security_setting('password_min') ?> caractères minimum.</small></label>
                </div>
                <?php $permissionFields(old('role', 'member'), ['permissions' => $_SESSION['_old']['permissions'] ?? '']); ?>
                <button class="button primary" type="submit">Créer le compte</button>
            </form>
        </article>

    <?php elseif ($activeSection === 'projects'): ?>
        <div class="adm-card-head adm-section-head"><div><h2>Tous les tableaux</h2><p><?= $stats['projects'] ?> tableaux, tous espaces confondus.</p></div><label class="adm-search"><span aria-hidden="true"><?= icon('search') ?></span><input type="search" placeholder="Filtrer les tableaux…" data-adm-filter="projects" aria-label="Filtrer les tableaux"></label></div>
        <div class="adm-boards" data-adm-rows="projects">
            <?php foreach ($projects as $project): $percent = (int)$project['task_count'] ? (int)round((int)$project['done_count'] * 100 / (int)$project['task_count']) : 0; $paused = $project['status'] !== 'active'; ?>
            <article class="adm-board<?= $paused ? ' is-paused' : '' ?>"<?= color_style('tile', $project['color'] ?? null) ?> data-adm-row>
                <a class="adm-board-top" href="<?= e(route_url('', ['project' => (int)$project['id']])) ?>"><b><?= e($project['name']) ?></b><small><?= e($project['workspace_name'] ?? 'Sans espace') ?><?= $paused ? ' · en pause' : '' ?></small></a>
                <div class="adm-board-body">
                    <div class="adm-board-stats"><span><b><?= (int)$project['task_count'] ?></b> cartes</span><span><b><?= (int)$project['member_count'] ?></b> membres</span><span><b><?= $percent ?> %</b> terminées</span></div>
                    <div class="adm-progress"><i class="bar-share-<?= (int)round($percent / 10) ?>"></i></div>
                    <div class="adm-board-foot"><small>Créé par <?= e($project['owner_name']) ?></small><form method="post" action="<?= $actionUrl ?>" data-confirm="<?= $paused ? 'Réactiver' : 'Mettre en pause' ?> le tableau « <?= e($project['name']) ?> » ?"><input type="hidden" name="_csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="toggle_project_status"><input type="hidden" name="project_id" value="<?= (int)$project['id'] ?>"><button class="mini-button" type="submit"><?= $paused ? 'Réactiver' : 'Mettre en pause' ?></button></form></div>
                </div>
            </article>
            <?php endforeach; ?>
            <?php if (!$projects): ?><p class="muted-block">Aucun tableau pour l’instant.</p><?php endif; ?>
        </div>

    <?php elseif ($activeSection === 'mail'): mail_admin_section($user); ?>

    <?php elseif ($activeSection === 'discord'): discord_admin_section($projects); ?>

    <?php elseif ($activeSection === 'updates'): $blocker = update_blocker(); $release = $update['release']; ?>
        <article class="adm-card adm-update">
            <div class="adm-card-head"><div><h2><?= $update['available'] ? 'Version ' . e($release['version']) . ' disponible' : 'Version ' . e(APP_VERSION) ?></h2><p><?= $update['available'] ? 'Vous utilisez la version ' . e(APP_VERSION) . '.' : ($release ? 'Vous avez la dernière version publiée.' : 'Aucune version publiée trouvée pour l’instant.') ?></p></div>
                <?php if (update_configured()): ?><form method="post" action="<?= $actionUrl ?>"><input type="hidden" name="_csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="check_update"><button class="button secondary" type="submit">Vérifier maintenant</button></form><?php endif; ?></div>
            <?php if ($update['error'] !== ''): ?><p class="adm-update-note is-warn"><?= e($update['error']) ?></p><?php endif; ?>
            <?php if ($blocker !== ''): ?><p class="adm-update-note is-warn"><?= e($blocker) ?></p><?php endif; ?>
            <?php if ($update['available']): ?>
                <?php if (trim($release['notes']) !== ''): ?><h3>Nouveautés</h3><div class="adm-update-text"><?= update_notes_html($release['notes']) ?></div><?php endif; ?>
                <?php if ($blocker === ''): ?>
                <form method="post" action="<?= $actionUrl ?>" data-confirm="Installer la version <?= e($release['version']) ?> ? Atlas sera sauvegardé avant le remplacement des fichiers."><input type="hidden" name="_csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="install_update"><button class="button primary" type="submit">Installer la version <?= e($release['version']) ?></button></form>
                <p class="adm-muted">Vos comptes, tableaux et pièces jointes sont conservés.<?= db_driver() === 'mysql' ? ' La base MySQL n’est pas sauvegardée automatiquement : faites-en une copie avant.' : ' Les anciens fichiers et la base sont copiés dans le dossier privé « backups ».' ?></p>
                <?php endif; ?>
            <?php endif; ?>
            <?php if ($update['checked_at']): ?><p class="adm-muted">Dernière vérification : <?= e(format_datetime(date('Y-m-d H:i:s', (int)$update['checked_at']))) ?></p><?php endif; ?>
        </article>
        <article class="adm-card">
            <div class="adm-card-head"><div><h2>Historique des versions</h2><p>Les versions publiées et leurs nouveautés.</p></div></div>
            <?php if (empty($update['history'])): ?><p class="adm-muted">Aucune version à afficher pour l’instant.</p><?php endif; ?>
            <?php foreach ($update['history'] ?? [] as $item): $installed = $item['version'] === APP_VERSION; $published = strtotime($item['published_at']); ?>
            <details class="adm-version" <?= $installed ? 'open' : '' ?>>
                <summary><?= icon('right') ?><h3>Version <?= e($item['version']) ?></h3><?php if ($installed): ?><span class="adm-version-tag">Installée</span><?php elseif (version_compare($item['version'], APP_VERSION, '>')): ?><span class="adm-version-tag is-new">Nouvelle</span><?php endif; ?><?php if ($published): ?><time datetime="<?= date('Y-m-d', $published) ?>"><?= e(format_date(date('Y-m-d', $published)) . date(' Y', $published)) ?></time><?php endif; ?></summary>
                <div class="adm-update-text"><?= update_notes_html($item['notes']) ?: '<p>Aucune note pour cette version.</p>' ?></div>
            </details>
            <?php endforeach; ?>
        </article>

    <?php else: ?>
        <div class="adm-grid">
            <?php security_admin_section($users); ?>
            <article class="adm-card">
                <div class="adm-card-head"><div><h2>Protections actives</h2></div></div>
                <ul class="adm-checks">
                    <li class="is-ok"><b>Sessions sécurisées</b><small>Cookies HttpOnly et SameSite, identifiant renouvelé</small></li>
                    <li class="is-ok"><b>Protection CSRF</b><small>Jeton vérifié sur chaque action</small></li>
                    <li class="<?= $stats['failed_logins'] > 10 ? 'is-warn' : 'is-ok' ?>"><b>Limitation des tentatives</b><small><?= security_setting('login_tries') ?> essais, puis <?= security_setting('block_minutes') ?> minutes d’attente. <?= $stats['failed_logins'] ?> échec(s) sur 24 h</small></li>
                    <li class="is-ok"><b>Pièces jointes protégées</b><small>Servies seulement aux membres du tableau</small></li>
                </ul>
            </article>
            <article class="adm-card">
                <div class="adm-card-head"><div><h2>Maintenance</h2><p>Entretien de la base de données.</p></div></div>
                <div class="adm-maint">
                    <form method="post" action="<?= $actionUrl ?>"><input type="hidden" name="_csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="maintenance_vacuum"><button class="adm-maint-btn" type="submit"><span><?= icon('settings') ?></span><b>Optimiser la base</b><small>Compacte et accélère la base</small></button></form>
                    <form method="post" action="<?= $actionUrl ?>"><input type="hidden" name="_csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="maintenance_cleanup"><button class="adm-maint-btn" type="submit"><span><?= icon('broom') ?></span><b>Nettoyer les tentatives</b><small>Efface les anciens essais de connexion</small></button></form>
                    <form method="post" action="<?= $actionUrl ?>"><input type="hidden" name="_csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="export_audit"><button class="adm-maint-btn" type="submit"><span><?= icon('download') ?></span><b>Exporter le journal</b><small>Fichier CSV : actions, comptes, IP, dates</small></button></form>
                </div>
            </article>
            <article class="adm-card adm-span-2">
                <div class="adm-card-head"><div><h2>Journal d’audit</h2><p>Les 40 dernières actions.</p></div><label class="adm-search"><span aria-hidden="true"><?= icon('search') ?></span><input type="search" placeholder="Filtrer…" data-adm-filter="audit" aria-label="Filtrer le journal"></label></div>
                <ul class="adm-timeline" data-adm-rows="audit"><?php foreach ($auditLogs as $log): ?><li data-adm-row><span class="avatar avatar-xs"><?= avatar_face($log['name'] ?: 'Système', $log['avatar']) ?></span><span><b><?= e($log['name'] ?: 'Système') ?></b> · <?= e($auditNames[$log['action']] ?? $log['action']) ?> <span class="adm-muted"><?= e($log['entity_type']) ?><?= $log['entity_id'] !== null ? ' #' . e((string)$log['entity_id']) : '' ?></span></span><small><?= e(format_datetime($log['created_at'])) ?></small></li><?php endforeach; ?></ul>
            </article>
        </div>
    <?php endif; ?>
</div>
<?php layout_end(); ?>
