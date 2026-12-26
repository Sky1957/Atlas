<?php
declare(strict_types=1);
if (!defined('ATLAS_ROUTE')) { http_response_code(404); exit; } // Page ouverte seulement par router.php.
require_once __DIR__ . '/../db.php';

if (is_installed()) redirect(route_url('login'));

// Sur un serveur en ligne, le premier visiteur pourrait installer Atlas à votre place :
// il faut recopier un code que seul le propriétaire des fichiers peut lire. Inutile avec lancer.bat.
const INSTALL_CODE_PATH = __DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'install-code.php';
$needsCode = !(PHP_SAPI === 'cli-server' && in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true));
if ($needsCode && !is_file(INSTALL_CODE_PATH)) {
    if (!is_dir(dirname(INSTALL_CODE_PATH))) @mkdir(dirname(INSTALL_CODE_PATH), 0750, true);
    if (@file_put_contents(INSTALL_CODE_PATH, '<?php exit; // Code installation : ' . bin2hex(random_bytes(16)) . "\n", LOCK_EX) === false) throw new RuntimeException('Le dossier data doit être accessible en écriture.');
    @chmod(INSTALL_CODE_PATH, 0600);
}

function install_code_valid(string $code): bool
{
    return preg_match('/: ([a-f0-9]{32})$/', trim((string)@file_get_contents(INSTALL_CODE_PATH)), $match) === 1 && hash_equals($match[1], $code);
}

$error = '';
$pendingDatabase = $_SESSION['install_database'] ?? null;
$pendingAdmin = $_SESSION['install_pending'] ?? null;
$step = is_array($pendingAdmin) ? 'workspace' : (is_array($pendingDatabase) ? 'admin' : 'database');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $installStep = post_string('install_step', 20);
    if (post_string('install_restart', 2) === '1') {
        unset($_SESSION['install_pending'], $_SESSION['install_database'], $_SESSION['_old']);
        redirect(route_url('install'));
    }

    if ($installStep === 'database') {
        try {
            if ($needsCode && !install_code_valid(post_string('install_code', 64))) throw new RuntimeException('Code d’installation incorrect.');
            $database = database_validate_config([
                'type' => post_string('database_type', 20),
                'host' => post_string('database_host', 255),
                'port' => post_string('database_port', 5),
                'name' => post_string('database_name', 128),
                'user' => post_string('database_user', 128),
                'password' => post_secret('database_password'),
            ]);
            database_test($database);
            $_SESSION['install_database'] = $database;
            unset($_SESSION['_old']);
            redirect(route_url('install'));
        } catch (Throwable $exception) {
            $error = $exception->getMessage();
            remember_old([
                'database_type' => post_string('database_type', 20),
                'database_host' => post_string('database_host', 255),
                'database_port' => post_string('database_port', 5),
                'database_name' => post_string('database_name', 128),
                'database_user' => post_string('database_user', 128),
            ]);
        }
        $step = 'database';
    } elseif ($installStep === 'admin') {
        if (!is_array($_SESSION['install_database'] ?? null)) {
            $error = 'Configurez d’abord la base de données.';
            $step = 'database';
        } else {
            $name = post_string('name', 100);
            $email = strtolower(post_string('email', 190));
            $password = post_secret('password');
            if (text_length($name) < 2 || !valid_email($email) || text_length($password) < 12) {
                $error = 'Utilisez un nom valide, un email valide et un mot de passe de 12 caractères minimum.';
                remember_old(['name' => $name, 'email' => $email]);
            } else {
                $_SESSION['install_pending'] = ['name' => $name, 'email' => $email, 'password_hash' => password_hash_secure($password), 'created_at' => time()];
                unset($_SESSION['_old']);
                redirect(route_url('install'));
            }
            $step = 'admin';
        }
    } elseif ($installStep === 'workspace') {
        $pendingAdmin = $_SESSION['install_pending'] ?? null;
        $workspaceName = post_string('workspace_name', 100);
        $workspaceDescription = post_string('workspace_description', 300);
        $workspaceColor = strtolower(post_string('workspace_color', 20));
        if (!is_array($pendingAdmin) || !isset($pendingAdmin['name'], $pendingAdmin['email'], $pendingAdmin['password_hash'], $pendingAdmin['created_at']) || (time() - (int)$pendingAdmin['created_at']) > 1800) {
            unset($_SESSION['install_pending']);
            $error = 'La première étape a expiré. Recommencez la création du compte administrateur.';
            $step = 'admin';
        } elseif (text_length($workspaceName) < 2) {
            $error = 'Le nom de l’espace de travail doit contenir au moins 2 caractères.';
            remember_old(['workspace_name' => $workspaceName, 'workspace_description' => $workspaceDescription, 'workspace_color' => $workspaceColor]);
            $step = 'workspace';
        } else {
            if (!valid_color($workspaceColor)) $workspaceColor = '#5c9973';
            try {
                $database = database_validate_config((array)($_SESSION['install_database'] ?? []));
                database_save_config($database);
                $pdo = db();
                $pdo->beginTransaction();
                $stmt = $pdo->prepare('INSERT INTO users (name, email, password_hash, role) VALUES (?, ?, ?, ?)');
                $stmt->execute([$pendingAdmin['name'], $pendingAdmin['email'], $pendingAdmin['password_hash'], 'admin']);
                $adminId = (int)$pdo->lastInsertId();
                $workspace = $pdo->prepare('INSERT INTO workspaces (name, description, color, owner_id) VALUES (?, ?, ?, ?)');
                $workspace->execute([$workspaceName, $workspaceDescription, $workspaceColor, $adminId]);
                $workspaceId = (int)$pdo->lastInsertId();
                $member = $pdo->prepare('INSERT INTO workspace_members (workspace_id, user_id, role) VALUES (?, ?, ?)');
                $member->execute([$workspaceId, $adminId, 'owner']);
                $pdo->commit();
                try { audit('installation_complete', 'system'); } catch (Throwable $ignored) { }
                unset($_SESSION['install_pending'], $_SESSION['install_database']);
                if (is_file(INSTALL_CODE_PATH)) @unlink(INSTALL_CODE_PATH);
                clear_old();
                flash('success', 'Installation terminée. Connectez-vous avec votre compte administrateur.');
                redirect(route_url('login'));
            } catch (Throwable $exception) {
                if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
                // Sans cela, une configuration inutilisable bloquerait la page d'installation.
                @unlink(DATABASE_CONFIG_PATH);
                db_reset();
                $error = 'Impossible de terminer l’installation. Vérifiez les informations de connexion et les droits de la base.';
                remember_old(['workspace_name' => $workspaceName, 'workspace_description' => $workspaceDescription, 'workspace_color' => $workspaceColor]);
            }
            $step = 'workspace';
        }
    } elseif ($installStep === 'restart') {
        unset($_SESSION['install_pending'], $_SESSION['install_database'], $_SESSION['_old']);
        redirect(route_url('install'));
    } else {
        $error = 'Étape d’installation invalide.';
    }
}

$pendingDatabase = $_SESSION['install_database'] ?? null;
$pendingAdmin = $_SESSION['install_pending'] ?? null;
$step = is_array($pendingAdmin) ? 'workspace' : (is_array($pendingDatabase) ? 'admin' : 'database');
$databaseType = old('database_type', 'sqlite');
?><!doctype html>
<html lang="fr" data-theme="<?= e(current_theme()) ?>">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Installation · Atlas</title><link rel="stylesheet" href="<?= e(asset_url('assets/app.css')) ?>"></head>
<body class="auth-body">
<main class="auth-card compact auth-install">
    <div class="auth-brand"><span class="brand-mark">A</span><div><b>Atlas</b><small>Installation sécurisée</small></div></div>
    <div class="auth-heading"><span class="eyebrow">Première configuration</span><h1><?= $step === 'database' ? 'Connectez votre base de données' : ($step === 'admin' ? 'Créez votre compte administrateur' : 'Configurez votre espace de travail') ?></h1><p><?= $step === 'database' ? 'Atlas fonctionne avec SQLite en local, ou MySQL/MariaDB sur votre VPS.' : ($step === 'admin' ? 'Commencez par créer le compte qui administrera votre installation.' : 'Votre compte est prêt. Définissez maintenant l’espace qui accueillera vos projets.') ?></p></div>
    <div class="install-steps" aria-label="Étapes de l’installation"><span class="install-step <?= $step === 'database' ? 'active' : '' ?>"><b>1</b><span>Base de données</span></span><i></i><span class="install-step <?= $step === 'admin' ? 'active' : '' ?>"><b>2</b><span>Compte admin</span></span><i></i><span class="install-step <?= $step === 'workspace' ? 'active' : '' ?>"><b>3</b><span>Espace</span></span></div>
    <?php if ($error): ?><div class="flash error" role="alert" aria-live="assertive"><span><?= e($error) ?></span><button type="button" class="flash-close" aria-label="Fermer">×</button></div><?php endif; ?>

    <?php if ($step === 'database'): ?>
    <form method="post" class="auth-form" autocomplete="off"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="install_step" value="database">
        <?php if ($needsCode): ?><label>Code d’installation<input name="install_code" required maxlength="64" autocomplete="off"><small>Ouvrez le fichier <b>data/install-code.php</b> sur votre serveur et recopiez le code.</small></label><?php endif; ?>
        <label>Type de base<select name="database_type" id="databaseType"><option value="sqlite" <?= $databaseType === 'sqlite' ? 'selected' : '' ?>>SQLite (local, sans serveur)</option><option value="mysql" <?= $databaseType === 'mysql' ? 'selected' : '' ?>>MySQL</option><option value="mariadb" <?= $databaseType === 'mariadb' ? 'selected' : '' ?>>MariaDB</option></select></label>
        <div id="remoteDatabaseFields" class="database-remote-fields"><label>Hôte<input name="database_host" value="<?= old('database_host') ?>" placeholder="127.0.0.1"></label><div class="admin-form-grid"><label>Port<input name="database_port" value="<?= old('database_port', '3306') ?>" inputmode="numeric"></label><label>Nom de la base<input name="database_name" value="<?= old('database_name') ?>" placeholder="atlas"></label></div><label>Utilisateur<input name="database_user" value="<?= old('database_user') ?>" autocomplete="username"></label><label>Mot de passe<input name="database_password" type="password" autocomplete="off"></label><small>Pour MySQL et MariaDB, créez la base et l’utilisateur sur le VPS avant de continuer.</small></div>
        <button class="button primary full" type="submit">Tester et continuer <span>→</span></button>
    </form>
    <?php elseif ($step === 'admin'): ?>
    <div class="install-summary"><span class="avatar avatar-green">✓</span><div><strong><?= e(strtoupper((string)$pendingDatabase['type'])) ?></strong><small><?= $pendingDatabase['type'] === 'sqlite' ? 'Base locale Atlas' : e((string)$pendingDatabase['host'] . ':' . (string)$pendingDatabase['port'] . ' · ' . (string)$pendingDatabase['name']) ?></small></div><span class="install-summary-status">Connexion validée</span></div>
    <form method="post" class="auth-form" autocomplete="off"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="install_step" value="admin"><label>Nom complet<input name="name" required maxlength="100" value="<?= old('name') ?>" autocomplete="name"></label><label>Email administrateur<input name="email" type="email" required maxlength="190" value="<?= old('email') ?>" autocomplete="email"></label><label>Mot de passe<input name="password" type="password" required minlength="12" autocomplete="new-password"><small>12 caractères minimum. Utilisez une phrase unique.</small></label><button class="button primary full" type="submit">Continuer vers l’espace de travail <span>→</span></button></form>
    <?php else: ?>
    <div class="install-summary"><span class="avatar avatar-green">✓</span><div><strong><?= e((string)$pendingAdmin['name']) ?></strong><small><?= e((string)$pendingAdmin['email']) ?></small></div><span class="install-summary-status">Compte prêt</span></div>
    <form method="post" class="auth-form" autocomplete="off"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="install_step" value="workspace"><div class="form-divider">Votre espace de travail</div><label>Nom de l’espace<input name="workspace_name" required maxlength="100" value="<?= old('workspace_name') ?>" placeholder="Ex. Mon équipe"></label><label>Description de l’espace<textarea name="workspace_description" rows="2" maxlength="300" placeholder="À quoi servira cet espace ?"><?= old('workspace_description') ?></textarea></label><div class="color-field"><span class="color-field-label">Couleur de l’espace</span><div class="color-picker" data-color-picker><input type="hidden" name="workspace_color_fallback" value="<?= old('workspace_color', '#5c9973') ?>" data-color-input><div class="color-options"><label class="color-choice" style="--choice-color:#5c9973"><input type="radio" name="workspace_color" value="#5c9973" <?= old('workspace_color', '#5c9973') === '#5c9973' ? 'checked' : '' ?>><span class="color-swatch"></span><span class="sr-only">Vert sauge</span></label><label class="color-choice" style="--choice-color:#4f8e70"><input type="radio" name="workspace_color" value="#4f8e70" <?= old('workspace_color') === '#4f8e70' ? 'checked' : '' ?>><span class="color-swatch"></span><span class="sr-only">Vert Atlas</span></label><label class="color-choice" style="--choice-color:#2d8490"><input type="radio" name="workspace_color" value="#2d8490" <?= old('workspace_color') === '#2d8490' ? 'checked' : '' ?>><span class="color-swatch"></span><span class="sr-only">Océan</span></label><label class="color-choice" style="--choice-color:#8067ad"><input type="radio" name="workspace_color" value="#8067ad" <?= old('workspace_color') === '#8067ad' ? 'checked' : '' ?>><span class="color-swatch"></span><span class="sr-only">Violet</span></label><label class="color-choice" style="--choice-color:#c66b39"><input type="radio" name="workspace_color" value="#c66b39" <?= old('workspace_color') === '#c66b39' ? 'checked' : '' ?>><span class="color-swatch"></span><span class="sr-only">Braise</span></label><label class="color-choice" style="--choice-color:#b96859"><input type="radio" name="workspace_color" value="#b96859" <?= old('workspace_color') === '#b96859' ? 'checked' : '' ?>><span class="color-swatch"></span><span class="sr-only">Corail</span></label><label class="color-choice" style="--choice-color:#d3a62e"><input type="radio" name="workspace_color" value="#d3a62e" <?= old('workspace_color') === '#d3a62e' ? 'checked' : '' ?>><span class="color-swatch"></span><span class="sr-only">Or</span></label><label class="color-choice" style="--choice-color:#3f6f9e"><input type="radio" name="workspace_color" value="#3f6f9e" <?= old('workspace_color') === '#3f6f9e' ? 'checked' : '' ?>><span class="color-swatch"></span><span class="sr-only">Bleu</span></label><label class="color-choice" style="--choice-color:#3d3d3d"><input type="radio" name="workspace_color" value="#3d3d3d" <?= old('workspace_color') === '#3d3d3d' ? 'checked' : '' ?>><span class="color-swatch"></span><span class="sr-only">Graphite</span></label><label class="color-choice" style="--choice-color:#141616"><input type="radio" name="workspace_color" value="#141616" <?= old('workspace_color') === '#141616' ? 'checked' : '' ?>><span class="color-swatch"></span><span class="sr-only">Noir</span></label></div><span class="color-preview" data-color-preview></span></div></div><p class="setup-note">Cet espace sera créé avec vous comme propriétaire. Vous pourrez ensuite créer vos projets et inviter votre équipe.</p><div class="install-actions"><button class="button secondary" type="submit" name="install_restart" value="1" formnovalidate>← Recommencer</button><button class="button primary" type="submit">Créer l’espace <span>→</span></button></div></form>
    <?php endif; ?>
    <p class="auth-footnote">Les informations de connexion sont uniquement utilisées par Atlas. Pour MySQL/MariaDB, le mot de passe est stocké dans un fichier PHP privé.</p><footer class="auth-footer">© <?= date('Y') ?> Atlas · Propulsé par The1957Dev</footer>
</main>
<script src="<?= e(asset_url('assets/app.js')) ?>" defer></script>
</body></html><?php clear_old(); ?>
