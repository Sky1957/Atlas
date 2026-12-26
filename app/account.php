<?php
declare(strict_types=1);
if (!defined('ATLAS_ROUTE')) { http_response_code(404); exit; } // Page ouverte seulement par router.php.
require_once __DIR__ . '/../functions.php';

// Déconnexion
if (ATLAS_ROUTE === '/logout') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        redirect(route_url());
    }
    verify_csrf();
    if (current_user()) audit('logout', 'user', (int)$_SESSION['user_id']);
    logout_user();
    redirect(route_url('login'));
}

// Connexion
if (ATLAS_ROUTE === '/login') {
    require_installed();
    if (current_user()) redirect(route_url());
    $error = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        verify_csrf();
        $email = strtolower(post_string('email', 190));
        $password = post_secret('password');
        $ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
        if (login_blocked($email, $ip)) {
            $error = 'Trop de tentatives. Réessayez dans quelques minutes.';
        } else {
            $stmt = db()->prepare('SELECT * FROM users WHERE email = ? AND is_active = 1 LIMIT 1');
            $stmt->execute([$email]);
            $user = $stmt->fetch();
            // Même durée de calcul si le compte n'existe pas, pour ne pas révéler quels emails sont inscrits.
            if ($user ? password_verify($password, $user['password_hash']) : !password_hash_secure($password)) {
                record_login_attempt($email, $ip, true);
                if (password_needs_rehash($user['password_hash'], defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT)) {
                    $user['password_hash'] = set_user_password((int)$user['id'], $password);
                }
                db()->prepare('UPDATE users SET last_login_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([$user['id']]);
                login_user($user);
                audit('login', 'user', (int)$user['id']);
                redirect(route_url());
            }
            record_login_attempt($email, $ip, false);
            usleep(250000);
            $error = 'Email ou mot de passe incorrect.';
        }
    }
    if ($error !== '') remember_old(['email' => $email ?? '']);
    $flash = get_flash();
?><!doctype html><html lang="fr" data-theme="<?= e(current_theme()) ?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Connexion · Atlas</title><link rel="stylesheet" href="<?= e(asset_url('assets/app.css')) ?>"></head><body class="auth-body"><main class="auth-card compact auth-login"><div class="auth-brand"><span class="brand-mark">A</span><div><b>Atlas</b><small>Espace de pilotage</small></div></div><div class="auth-heading"><span class="eyebrow">Bon retour</span><h1>Connectez-vous à votre espace</h1><p>Retrouvez vos projets, vos équipes et vos priorités au même endroit.</p></div><?php if ($flash): ?><div class="flash <?= e($flash['type']) ?>" role="status" aria-live="polite"><span><?= e($flash['message']) ?></span><button type="button" class="flash-close" aria-label="Fermer">×</button></div><?php endif; ?><?php if ($error): ?><div class="flash error" role="alert" aria-live="assertive"><span><?= e($error) ?></span><button type="button" class="flash-close" aria-label="Fermer">×</button></div><?php endif; ?><form method="post" class="auth-form"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><label>Email<input name="email" type="email" required autocomplete="username" autofocus value="<?= old('email') ?>"></label><label>Mot de passe<input name="password" type="password" required autocomplete="current-password"></label><button class="button primary full" type="submit">Se connecter <span>→</span></button></form><p class="auth-footnote">Accès protégé par session sécurisée et limitation des tentatives.</p><footer class="auth-footer">© <?= date('Y') ?> Atlas · Propulsé par The1957Dev</footer></main><script src="<?= e(asset_url('assets/app.js')) ?>" defer></script></body></html><?php clear_old();
    exit;
}

// Mon profil
$user = require_login();
$currentTheme = current_theme();
$initials = initials($user['name']);
$themeOptions = [
    ['id' => 'light', 'name' => 'Clair', 'description' => 'Lumineux, façon tableau blanc', 'preview' => 'theme-preview-light'],
    ['id' => 'dark', 'name' => 'Sombre', 'description' => 'Noir neutre et discret', 'preview' => 'theme-preview-dark'],
    ['id' => 'midnight', 'name' => 'Minuit', 'description' => 'Bleu nuit élégant', 'preview' => 'theme-preview-midnight'],
    ['id' => 'graphite', 'name' => 'Graphite', 'description' => 'Gris profond et minimal', 'preview' => 'theme-preview-graphite'],
    ['id' => 'ember', 'name' => 'Braise', 'description' => 'Sombre avec une touche chaude', 'preview' => 'theme-preview-ember'],
    ['id' => 'plum', 'name' => 'Prune', 'description' => 'Violet sombre et raffiné', 'preview' => 'theme-preview-plum'],
    ['id' => 'ocean', 'name' => 'Océan', 'description' => 'Bleu frais et professionnel', 'preview' => 'theme-preview-ocean'],
    ['id' => 'forest', 'name' => 'Forêt', 'description' => 'Vert naturel et apaisant', 'preview' => 'theme-preview-forest'],
    ['id' => 'violet', 'name' => 'Violet', 'description' => 'Doux et créatif', 'preview' => 'theme-preview-violet'],
];
$currentThemeName = 'Clair';
foreach ($themeOptions as $option) {
    if ($option['id'] === $currentTheme) {
        $currentThemeName = $option['name'];
        break;
    }
}

layout_start('Mon profil', $user, 'profile');
?>
<section class="page-heading profile-page-heading">
    <div><span class="eyebrow">Compte personnel</span><h1>Mon profil</h1><p>Gérez votre identité, la sécurité de votre compte et l’apparence d’Atlas.</p></div>
    <span class="status-badge priority-low"><span class="profile-status-dot"></span>Compte <?= e(ucfirst($user['role'])) ?></span>
</section>

<section class="profile-banner">
    <div class="profile-banner-main">
        <div class="profile-large-avatar avatar-green"><?= e($initials) ?></div>
        <div class="profile-identity"><span class="eyebrow">Identité active</span><h2><?= e($user['name']) ?></h2><p><?= e($user['email']) ?></p><div class="profile-identity-meta"><span class="status-badge priority-low"><?= e(ucfirst($user['role'])) ?></span><span><i class="profile-status-dot"></i>Compte actif</span></div></div>
    </div>
    <div class="profile-banner-side"><span class="profile-banner-label">Thème actuel</span><strong><?= e($currentThemeName) ?></strong><a href="#themes">Personnaliser →</a></div>
</section>

<div class="profile-dashboard">
    <section class="panel profile-card profile-info-card">
        <div class="profile-card-heading"><div class="profile-card-icon profile-icon-green">◎</div><div><span class="eyebrow">Identité</span><h2>Informations personnelles</h2><p>Ces informations apparaissent dans vos projets et activités.</p></div></div>
        <form class="profile-form" method="post" action="<?= e(route_url('action')) ?>">
            <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="update_profile">
            <label>Nom complet<input name="name" required maxlength="100" value="<?= e($user['name']) ?>" autocomplete="name"></label>
            <label>Adresse email<input name="email" type="email" required maxlength="190" value="<?= e($user['email']) ?>" autocomplete="email"></label>
            <button class="button primary" type="submit">Enregistrer les informations <span>→</span></button>
        </form>
    </section>

    <section class="panel profile-card profile-security-card">
        <div class="profile-card-heading"><div class="profile-card-icon profile-icon-purple">◆</div><div><span class="eyebrow">Protection</span><h2>Sécurité du compte</h2><p>Utilisez un mot de passe unique d’au moins 12 caractères.</p></div></div>
        <div class="security-status"><span class="security-check">✓</span><div><strong>Compte protégé</strong><small>Session sécurisée et protection CSRF actives.</small></div></div>
        <form class="profile-form" method="post" action="<?= e(route_url('action')) ?>">
            <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="change_password">
            <label>Mot de passe actuel<input name="current_password" type="password" required autocomplete="current-password"></label>
            <div class="profile-form-split"><label>Nouveau mot de passe<input name="new_password" type="password" required minlength="12" autocomplete="new-password"></label><label>Confirmation<input name="new_password_confirmation" type="password" required minlength="12" autocomplete="new-password"></label></div>
            <button class="button secondary" type="submit">Modifier le mot de passe</button>
        </form>
    </section>
</div>

<section class="panel profile-themes profile-themes-card" id="themes">
    <div class="profile-themes-heading"><div><span class="eyebrow">Personnalisation</span><h2>Choisissez votre ambiance</h2><p>Votre thème est sauvegardé et reste actif sur toutes les pages.</p></div><div class="profile-theme-current"><span>Thème actif</span><strong><?= e($currentThemeName) ?></strong></div></div>
    <div class="theme-grid"><?php foreach ($themeOptions as $option): ?><form method="post" action="<?= e(route_url('action')) ?>" class="theme-card-form"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="toggle_theme"><input type="hidden" name="theme" value="<?= e($option['id']) ?>"><input type="hidden" name="return_to" value="<?= e(route_url('profile')) ?>"><button class="theme-card <?= $currentTheme === $option['id'] ? 'selected' : '' ?>" type="submit" data-theme-choice="<?= e($option['id']) ?>"><span class="theme-preview <?= e($option['preview']) ?>"><i></i><i></i><i></i></span><span class="theme-card-copy"><strong><?= e($option['name']) ?></strong><small><?= e($option['description']) ?></small></span><?php if ($currentTheme === $option['id']): ?><span class="theme-check" aria-label="Thème actif">✓</span><?php endif; ?></button></form><?php endforeach; ?></div>
</section>
<?php
$activityStmt = db()->prepare("SELECT * FROM (SELECT e.text, e.created_at, t.id AS task_id, t.title, t.project_id, 'event' AS kind FROM card_events e JOIN tasks t ON t.id = e.task_id WHERE e.user_id = ? UNION ALL SELECT c.body AS text, c.created_at, t.id AS task_id, t.title, t.project_id, 'comment' AS kind FROM comments c JOIN tasks t ON t.id = c.task_id WHERE c.user_id = ?) a ORDER BY created_at DESC LIMIT 30");
$activityStmt->execute([$user['id'], $user['id']]);
$activity = array_values(array_filter($activityStmt->fetchAll(), static fn(array $row): bool => (bool)project_access((int)$row['project_id'], (int)$user['id'])));
?>
<section class="panel profile-activity" id="activite">
    <div class="profile-card-heading"><div class="profile-card-icon">≡</div><div><span class="eyebrow">Historique</span><h2>Activité</h2><p>Vos 30 dernières actions sur les cartes.</p></div></div>
    <?php if (!$activity): ?><p class="muted-block">Aucune activité pour l’instant.</p><?php endif; ?>
    <ul class="activity-list"><?php foreach ($activity as $row): ?><li><span class="avatar avatar-sm"><?= e(initials($user['name'])) ?></span><div><p><b><?= e($user['name']) ?></b> <?= $row['kind'] === 'comment' ? 'a commenté' : e($row['text']) ?> sur <a href="<?= e(route_url('', ['project' => (int)$row['project_id']], 'card-' . (int)$row['task_id'])) ?>"><?= e($row['title']) ?></a></p><?php if ($row['kind'] === 'comment'): ?><blockquote><?= e(text_substr($row['text'], 0, 240)) ?></blockquote><?php endif; ?><small><?= e(format_datetime($row['created_at'])) ?></small></div></li><?php endforeach; ?></ul>
</section>
<?php layout_end(); ?>