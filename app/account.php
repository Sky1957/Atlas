<?php
declare(strict_types=1);
if (!defined('ATLAS_ROUTE')) { http_response_code(404); exit; } // Page ouverte seulement par router.php.
require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/twofa.php';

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
    $ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    $finish = static function (array $account): never {
        db()->prepare('UPDATE users SET last_login_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([$account['id']]);
        unset($_SESSION['login_pending'], $_SESSION['email_code']);
        login_user($account);
        audit('login', 'user', (int)$account['id']);
        redirect(route_url());
    };
    // Étape du code, après le mot de passe ('2fa'), à sa place ('code') ou s'il est oublié ('reset').
    $pending = $_SESSION['login_pending'] ?? null;
    if ($pending && $pending['expires'] < time()) {
        $pending = null;
        unset($_SESSION['login_pending']);
        $error = 'Le délai est dépassé. Recommencez.';
    }
    $askCode = static function (string $email, string $purpose, ?array $account): void {
        session_regenerate_id(true);
        $_SESSION['login_pending'] = ['email' => $email, 'purpose' => $purpose, 'account' => (int)($account['id'] ?? 0), 'password' => password_fingerprint((string)($account['password_hash'] ?? '')), 'expires' => time() + CODE_SECONDS];
    };
    // Sans mot de passe, la réponse ne doit pas révéler si le compte existe : l'e-mail part après elle.
    $sendQuietly = static function (?array $account, string $purpose) use ($ip): void {
        if (!$account || !($purpose === 'reset' ? mail_settings() : in_array('email', code_methods($account), true))) return;
        try {
            $send = email_code_prepare($account, $purpose, $ip);
        } catch (RuntimeException $ignored) {
            return;
        }
        ob_start();
        register_shutdown_function(static function () use ($send): void {
            send_response_first();
            try { $send(); } catch (Throwable $exception) { atlas_debug_log($exception); }
        });
    };
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        verify_csrf();
        $step = post_string('step', 20);
        if ($step === 'cancel') {
            unset($_SESSION['login_pending'], $_SESSION['email_code']);
            redirect(route_url('login'));
        } elseif ($step === 'forgot') {
            // Ouvert même après trop d'essais de mot de passe : c'est là qu'on en a besoin.
            $email = strtolower(post_string('email', 190));
            if (!mail_settings()) redirect(route_url('login', ['forgot' => 1]));
            if (valid_email($email)) {
                $account = login_account('email', $email);
                $askCode($email, 'reset', $account);
                $sendQuietly($account, 'reset');
                if (!$account) record_login_attempt(code_key('mail-reset', $email), $ip, true); // Même travail, donc même durée, si le compte n'existe pas.
                redirect(route_url('login'));
            }
            $error = 'Cet email est invalide.';
        } elseif (in_array($step, ['send_code', 'verify_code', 'set_password'], true)) {
            if (!$pending) redirect(route_url('login'));
            $purpose = $pending['purpose'];
            $account = $pending['account'] ? login_account('id', $pending['account']) : null;
            // Le compte a pu changer entre les deux étapes.
            if ($account && (($purpose !== 'reset' && login_mode($account) !== $purpose) || !hash_equals($pending['password'], password_fingerprint($account['password_hash'])))) $account = null;
            if ($step === 'send_code') {
                if ($purpose !== '2fa') {
                    $sendQuietly($account, $purpose);
                    flash('success', $purpose === 'reset' ? 'Si un compte utilise cet email, un nouveau code vient de partir.' : 'Si ce compte accepte les codes par e-mail, un code vient de partir.');
                } elseif ($account && in_array('email', code_methods($account), true)) {
                    try {
                        email_code_prepare($account, $purpose, $ip)();
                        flash('success', 'Code envoyé. Regardez aussi dans les indésirables.');
                    } catch (RuntimeException $exception) {
                        flash('error', $exception->getMessage());
                    }
                }
                redirect(route_url('login'));
            }
            if ($step === 'set_password') {
                if ($purpose !== 'reset' || empty($pending['verified'])) redirect(route_url('login'));
                if (!$account) {
                    unset($_SESSION['login_pending']);
                    flash('error', 'Ce compte a changé entre-temps. Recommencez.');
                    redirect(route_url('login'));
                }
                $password = post_secret('new_password');
                if (text_length($password) < security_setting('password_min')) {
                    $error = 'Le mot de passe doit contenir au moins ' . security_setting('password_min') . ' caractères.';
                } elseif ($password !== post_secret('new_password_confirmation')) {
                    $error = 'Les deux mots de passe sont différents.';
                } elseif (reset_needs_proof($account) && ($error = code_blocked('2fa', $account['email'], $ip)) === '') {
                    // Compté avant d'être vérifié, comme à la connexion. L'e-mail n'est pas accepté ici : aucun code '2fa' n'a été envoyé.
                    $key = code_key('2fa', $account['email']);
                    record_login_attempt($key, $ip, false);
                    $input = post_string('proof', 20);
                    if (attempts_since($key, 3600) > 10 || !login_code_valid($account, '2fa', $input)) $error = code_error('2fa', $account, $input);
                    else db()->prepare('DELETE FROM login_attempts WHERE email = ? AND successful = 0')->execute([$key]);
                }
                if ($error === '') {
                    set_user_password((int)$account['id'], $password);
                    db()->prepare('DELETE FROM login_attempts WHERE email = ? AND successful = 0')->execute([$account['email']]);
                    audit('forgot_password', 'user', (int)$account['id']);
                    unset($_SESSION['login_pending'], $_SESSION['email_code']);
                    session_regenerate_id(true);
                    remember_old(['email' => $account['email']]);
                    flash('success', 'Mot de passe modifié. Connectez-vous avec le nouveau.');
                    redirect(route_url('login'));
                }
            } elseif (($error = code_blocked($purpose, $pending['email'], $ip)) === '') {
                // L'essai est compté avant d'être vérifié, sinon des requêtes simultanées dépasseraient la limite.
                record_login_attempt(code_key($purpose, $pending['email']), $ip, false);
                $input = post_string('code', 20) ?: post_string('recovery', 20);
                if (attempts_since(code_key($purpose, $pending['email']), 3600) <= 10 && $account && ($purpose === 'reset' ? email_code_valid($account, 'reset', clean_code($input)) : login_code_valid($account, $purpose, $input))) {
                    db()->prepare('DELETE FROM login_attempts WHERE email = ? AND successful = 0')->execute([code_key($purpose, $pending['email'])]);
                    if ($purpose !== 'reset') $finish($account);
                    session_regenerate_id(true);
                    $_SESSION['login_pending'] = ['verified' => true, 'expires' => time() + CODE_SECONDS] + $pending;
                    redirect(route_url('login'));
                }
                usleep(250000);
                $error = code_error($purpose, $account, $input);
            }
        } else {
            $email = strtolower(post_string('email', 190));
            $password = post_secret('password');
            if (login_blocked($email, $ip)) {
                $error = login_blocked_message();
            } elseif ($step === 'use_code') {
                if (!valid_email($email)) {
                    $error = 'Indiquez d’abord votre email.';
                } else {
                    $account = login_account('email', $email);
                    if ($account && login_mode($account) !== 'code') $account = null;
                    $askCode($email, 'code', $account);
                    if ($account && !in_array('app', code_methods($account), true)) $sendQuietly($account, 'code');
                    redirect(route_url('login'));
                }
            } else {
                $user = login_account('email', $email);
                // Même durée de calcul si le compte n'existe pas, pour ne pas révéler quels emails sont inscrits.
                if ($user ? password_verify($password, $user['password_hash']) : !password_hash_secure($password)) {
                    record_login_attempt($email, $ip, true);
                    if (password_needs_rehash($user['password_hash'], defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT)) {
                        $user['password_hash'] = set_user_password((int)$user['id'], $password);
                    }
                    if (login_mode($user) !== '2fa') $finish($user);
                    $askCode($email, '2fa', $user);
                    if (!in_array('app', code_methods($user), true)) {
                        try {
                            email_code_prepare($user, '2fa', $ip)();
                        } catch (RuntimeException $exception) {
                            flash('error', $exception->getMessage());
                        }
                    }
                    redirect(route_url('login'));
                }
                record_login_attempt($email, $ip, false);
                usleep(250000);
                $error = 'Email ou mot de passe incorrect.';
            }
        }
    }
    $pendingAccount = $pending && $pending['purpose'] === '2fa' ? login_account('id', $pending['account']) : null;
    // Après le mot de passe, on peut dire précisément où est le code. Sans mot de passe, la page est la même pour tous.
    $methods = $pendingAccount ? code_methods($pendingAccount) : ['app', ...(mail_settings() ? ['email'] : [])];
    $codeHint = $methods === ['email'] ? 'Tapez le code à 6 chiffres reçu par e-mail.' : ($methods === ['app'] ? 'Tapez le code à 6 chiffres affiché par votre application d’authentification.' : 'Tapez le code à 6 chiffres de votre application d’authentification, ou celui reçu par e-mail.');
    $offerCode = !$pending && security_setting('allow_code') === 'yes' && !(defined('DISABLE_2FA') && DISABLE_2FA) && db()->query("SELECT 1 FROM users WHERE login_mode = 'code' AND is_active = 1 LIMIT 1")->fetchColumn();
    $canMail = mail_settings() !== null;
    $resetting = $pending && $pending['purpose'] === 'reset';
    $choosing = $resetting && !empty($pending['verified']);
    $forgot = !$pending && isset($_GET['forgot']);
    if ($resetting) {
        $methods = ['email'];
        $codeHint = 'Si un compte utilise ' . $pending['email'] . ', un code à 8 chiffres vient d’y partir. Regardez aussi dans les indésirables.';
        $resetAccount = $choosing ? login_account('id', $pending['account']) : null;
    }
    if ($error !== '') remember_old(['email' => $email ?? '']);
    $flash = get_flash();
?><!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="author" type="text/plain" href="<?= e(app_url('humans.txt')) ?>"><title><?= $forgot || $resetting ? 'Mot de passe oublié' : 'Connexion' ?> · Atlas</title><?= style_links() ?></head><body class="auth-split"><?= auth_panel((bool)$pending) ?><main class="auth-main"><div class="auth-content"><?php if ($choosing): ?><div class="auth-heading"><h1>Nouveau mot de passe</h1><p><?= security_setting('password_min') ?> caractères minimum. Vos autres appareils seront déconnectés.</p></div><?php elseif ($forgot): ?><div class="auth-heading"><h1>Mot de passe oublié</h1><p><?= $canMail ? 'Indiquez l’email de votre compte pour recevoir un code.' : 'Atlas ne peut pas encore envoyer d’e-mails. Demandez un nouveau mot de passe à un administrateur : il peut le changer dans Panel admin > Utilisateurs.' ?></p></div><?php elseif ($pending): ?><div class="auth-heading"><h1>Entrez votre code</h1><p><?= e($codeHint) ?></p></div><?php else: ?><div class="auth-heading"><h1>Connexion</h1></div><?php endif; ?><?php if ($flash): ?><div class="flash <?= e($flash['type']) ?>" role="status" aria-live="polite"><span><?= e($flash['message']) ?></span><button type="button" class="flash-close" aria-label="Fermer"><?= icon('close') ?></button></div><?php endif; ?><?php if ($error): ?><div class="flash error" role="alert" aria-live="assertive"><span><?= e($error) ?></span><button type="button" class="flash-close" aria-label="Fermer"><?= icon('close') ?></button></div><?php endif; ?><?php if ($choosing): ?><form method="post" class="auth-form"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="email" autocomplete="username" value="<?= e($pending['email']) ?>"><div class="auth-password"><label>Nouveau mot de passe<input name="new_password" type="password" required minlength="<?= security_setting('password_min') ?>" autocomplete="new-password" autofocus></label><button class="link-button" type="button" data-show-password hidden>Afficher</button></div><label>Confirmation<input name="new_password_confirmation" type="password" required minlength="<?= security_setting('password_min') ?>" autocomplete="new-password"></label><?php if ($resetAccount && reset_needs_proof($resetAccount)): ?><label><?= in_array('app', code_methods($resetAccount), true) ? 'Code de l’application ou code de secours' : 'Code de secours' ?><input name="proof" required maxlength="11" autocomplete="off"><small>Votre compte a l’A2F : l’e-mail seul ne suffit pas. Sans ce code, demandez à un administrateur.</small></label><?php endif; ?><button class="button primary full" type="submit" name="step" value="set_password">Changer le mot de passe</button><button class="link-button" type="submit" name="step" value="cancel" formnovalidate>Revenir à la connexion</button></form><?php elseif ($forgot): ?><?php if ($canMail): ?><form method="post" class="auth-form"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><label>Email<input name="email" type="email" required maxlength="190" autocomplete="username" autofocus value="<?= old('email') ?>"></label><button class="button primary full" type="submit" name="step" value="forgot">Recevoir un code</button><a class="link-button" href="<?= e(route_url('login')) ?>">Revenir à la connexion</a></form><?php else: ?><a class="button secondary full" href="<?= e(route_url('login')) ?>">Revenir à la connexion</a><?php endif; ?><?php elseif ($pending): ?><form method="post" class="auth-form"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><label>Code<input class="code-input" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="<?= $resetting ? 9 : 7 ?>" autofocus></label><?php if ($pending['purpose'] === '2fa'): ?><details class="auth-recovery"><summary>Utiliser un code de secours</summary><label>Code de secours<input name="recovery" maxlength="11" autocomplete="off" placeholder="xxxxx-xxxxx"></label></details><?php endif; ?><button class="button primary full" type="submit" name="step" value="verify_code"><?= $resetting ? 'Continuer' : 'Se connecter' ?></button><?php if (in_array('email', $methods, true)): ?><button class="button secondary full" type="submit" name="step" value="send_code"><?= $methods === ['email'] ? 'Renvoyer le code' : 'Recevoir un code par e-mail' ?></button><?php endif; ?><button class="link-button" type="submit" name="step" value="cancel">Revenir à la connexion</button></form><?php else: ?><form method="post" class="auth-form"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><label>Email<input name="email" type="email" required autocomplete="username" autofocus value="<?= old('email') ?>"></label><div class="auth-password"><label>Mot de passe<input name="password" type="password" required autocomplete="current-password"></label><button class="link-button" type="button" data-show-password hidden>Afficher</button></div><a class="link-button" href="<?= e(route_url('login', ['forgot' => 1])) ?>">Mot de passe oublié ?</a><button class="button primary full" type="submit">Se connecter</button><?php if ($offerCode): ?><button class="button secondary full" type="submit" name="step" value="use_code" formnovalidate>Utiliser un code à la place</button><?php endif; ?></form><?php endif; ?></div><footer class="auth-footer"><?= atlas_credit() ?></footer></main><script src="<?= e(asset_url('assets/app.js')) ?>" defer></script></body></html><?php clear_old();
    exit;
}

// Mon profil
$user = require_login();
$currentTheme = current_theme();
$customTheme = (string)($user['custom_theme'] ?? '');
$currentThemeName = THEMES[$currentTheme]['name'] ?? 'Mon thème';
$ownColors = explode('-', $customTheme !== '' ? $customTheme : theme_colors($currentTheme));

layout_start('Mon profil', $user, 'profile');
?>
<section class="page-heading profile-page-heading">
    <div><span class="eyebrow">Compte personnel</span><h1>Mon profil</h1><p>Gérez votre identité, la sécurité de votre compte et l’apparence d’Atlas.</p></div>
    <span class="status-badge priority-low"><span class="profile-status-dot"></span>Compte <?= e(ucfirst($user['role'])) ?></span>
</section>

<section class="profile-banner">
    <div class="profile-banner-main">
        <div class="profile-large-avatar"><?= avatar_face($user['name'], $user['avatar']) ?></div>
        <div class="profile-identity"><span class="eyebrow">Identité active</span><h2><?= e($user['name']) ?></h2><p><?= e($user['email']) ?></p><div class="profile-identity-meta"><span class="status-badge priority-low"><?= e(ucfirst($user['role'])) ?></span><span><i class="profile-status-dot"></i>Compte actif</span></div>
            <div class="profile-photo-actions">
                <form method="post" enctype="multipart/form-data" action="<?= e(route_url('action')) ?>" data-avatar-form><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save_avatar"><input type="hidden" name="whole" value="0"><input type="file" name="avatar" accept="image/png,image/jpeg,image/gif,image/webp" hidden><button class="button secondary" type="button" data-avatar-pick><?= icon('image') ?> <?= $user['avatar'] ? 'Changer la photo' : 'Ajouter une photo' ?></button></form>
                <?php if ($user['avatar']): ?><form method="post" action="<?= e(route_url('action')) ?>"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="remove_avatar"><button class="button secondary" type="submit">Retirer</button></form><?php endif; ?>
            </div></div>
    </div>
    <div class="profile-banner-side"><span class="profile-banner-label">Thème actuel</span><strong><?= e($currentThemeName) ?></strong><a href="#mon-theme">Personnaliser <?= icon('next') ?></a></div>
</section>

<div class="profile-dashboard">
    <section class="panel profile-card profile-info-card">
        <div class="profile-card-heading"><div class="profile-card-icon profile-icon-green"><?= icon('person') ?></div><div><span class="eyebrow">Identité</span><h2>Informations personnelles</h2><p>Ces informations apparaissent dans vos projets et activités.</p></div></div>
        <form class="profile-form" method="post" action="<?= e(route_url('action')) ?>">
            <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="update_profile">
            <label>Nom complet<input name="name" required maxlength="100" value="<?= e($user['name']) ?>" autocomplete="name"></label>
            <label>Adresse email<input name="email" type="email" required maxlength="190" value="<?= e($user['email']) ?>" autocomplete="email"></label>
            <button class="button primary" type="submit">Enregistrer les informations <span><?= icon('next') ?></span></button>
        </form>
    </section>

    <section class="panel profile-card profile-security-card">
        <div class="profile-card-heading"><div class="profile-card-icon profile-icon-purple"><?= icon('shield') ?></div><div><span class="eyebrow">Protection</span><h2>Sécurité du compte</h2><p>Utilisez un mot de passe unique d’au moins <?= security_setting('password_min') ?> caractères.</p></div></div>
        <div class="security-status"><span class="security-check"><?= icon('check') ?></span><div><strong>Compte protégé</strong><small>Session sécurisée et protection CSRF actives.</small></div></div>
        <form class="profile-form" method="post" action="<?= e(route_url('action')) ?>">
            <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="change_password">
            <label>Mot de passe actuel<input name="current_password" type="password" required autocomplete="current-password"></label>
            <div class="profile-form-split"><label>Nouveau mot de passe<input name="new_password" type="password" required minlength="<?= security_setting('password_min') ?>" autocomplete="new-password"></label><label>Confirmation<input name="new_password_confirmation" type="password" required minlength="<?= security_setting('password_min') ?>" autocomplete="new-password"></label></div>
            <button class="button secondary" type="submit">Modifier le mot de passe</button>
        </form>
    </section>
</div>

<?php
$account = login_account('id', (int)$user['id']);
$hasApp = !empty($account['totp_secret']);
$hasEmailCodes = (int)$account['twofa_email'] === 1;
$canEmail = mail_settings() !== null;
$mode = login_mode($account);
$modes = allowed_login_modes($account);
$chosenMode = isset($modes[$account['login_mode']]) ? $account['login_mode'] : array_key_first($modes);
$mustSetTwofa = twofa_missing($user);
$newSecret = (string)($_SESSION['new_totp_secret'] ?? '');
$emailSetup = ($_SESSION['email_code']['purpose'] ?? '') === 'setup' && ($_SESSION['email_code']['expires'] ?? 0) > time();
$newCodes = $_SESSION['new_recovery_codes'] ?? [];
unset($_SESSION['new_recovery_codes']);
$recoveryLeft = count(json_decode((string)$account['recovery_codes'], true) ?: []);
$secureForm = static fn(string $action): string => '<form method="post" class="profile-form" action="' . e(route_url('action')) . '"><input type="hidden" name="_csrf" value="' . e(csrf_token()) . '"><input type="hidden" name="action" value="' . $action . '">';
?>
<section class="panel profile-card login-card" id="connexion">
    <div class="profile-card-heading"><div class="profile-card-icon"><?= icon('key') ?></div><div><span class="eyebrow">Connexion</span><h2>Codes et A2F</h2><p>Actuellement : <b><?= e(lcfirst(LOGIN_MODES[$mode]['label'])) ?></b>.</p></div></div>
    <?php if ($mustSetTwofa): ?><p class="adm-update-note" role="alert"><b>L’A2F est obligatoire pour votre compte.</b> Tapez votre mot de passe, puis ajoutez une application d’authentification<?= $canEmail ? ' ou les codes par e-mail' : '' ?>. Le reste d’Atlas s’ouvrira ensuite.</p><?php endif; ?>
    <?php if ($newCodes): ?><div class="recovery-codes"><b>Vos codes de secours</b><p>Gardez-les ailleurs que sur ce téléphone. Chacun marche une fois si vous n’avez plus vos codes. Ils ne seront plus affichés.</p><ul><?php foreach ($newCodes as $code): ?><li><code><?= e($code) ?></code></li><?php endforeach; ?></ul></div><?php endif; ?>
    <?php if (!security_unlocked()): ?>
    <?= $secureForm('unlock_security') ?><label>Mot de passe actuel<input name="current_password" type="password" required autocomplete="current-password"></label><button class="button secondary" type="submit">Modifier la connexion</button></form>
    <?php else: ?>
    <div class="login-methods">
        <div class="login-method"><div><b>Application d’authentification</b><small><?= $hasApp ? 'Active' : 'Google Authenticator, Microsoft Authenticator, Aegis, 2FAS…' ?></small></div>
            <?php if ($hasApp): ?><?= $secureForm('remove_totp') ?><button class="button secondary" type="submit">Retirer</button></form>
            <?php elseif ($newSecret === ''): ?><?= $secureForm('start_totp') ?><button class="button primary" type="submit">Ajouter</button></form><?php endif; ?></div>
        <?php if (!$hasApp && $newSecret !== ''): ?><div class="totp-setup"><?= qr_svg(totp_uri($newSecret, $account['email'])) ?><div><p>Scannez ce QR code avec l’application, ou tapez cette clé :</p><code class="totp-key"><?= e(trim(chunk_split($newSecret, 4, ' '))) ?></code>
            <?= $secureForm('confirm_totp') ?><label>Code affiché par l’application<input class="code-input" name="code" required inputmode="numeric" autocomplete="one-time-code" maxlength="7"></label><button class="button primary" type="submit">Valider</button></form>
            <?= $secureForm('cancel_setup') ?><button class="link-button" type="submit">Annuler</button></form></div></div><?php endif; ?>
        <div class="login-method"><div><b>Code par e-mail</b><small><?= $hasEmailCodes ? 'Actif : ' . e($account['email']) . ($canEmail ? '' : ' (en pause, l’envoi d’e-mails est arrêté)') : ($canEmail ? 'Envoyé à ' . e($account['email']) : 'Un administrateur doit d’abord régler l’envoi d’e-mails.') ?></small></div>
            <?php if ($hasEmailCodes): ?><?= $secureForm('remove_email_codes') ?><button class="button secondary" type="submit">Retirer</button></form>
            <?php elseif ($canEmail && !$emailSetup): ?><?= $secureForm('start_email_codes') ?><button class="button primary" type="submit">Ajouter</button></form>
            <?php elseif (!$canEmail && $user['role'] === 'admin'): ?><a class="button secondary" href="<?= e(route_url('admin', ['section' => 'mail'])) ?>">Régler l’envoi</a><?php endif; ?></div>
        <?php if (!$hasEmailCodes && $emailSetup): ?><div class="totp-setup"><div><?= $secureForm('confirm_email_codes') ?><label>Code reçu par e-mail<input class="code-input" name="code" required inputmode="numeric" autocomplete="one-time-code" maxlength="7"></label><button class="button primary" type="submit">Valider</button></form>
            <?= $secureForm('cancel_setup') ?><button class="link-button" type="submit">Annuler</button></form></div></div><?php endif; ?>
    </div>
    <?php if ($hasApp || $hasEmailCodes): ?>
    <?= $secureForm('save_login_mode') ?><fieldset class="adm-roles"><legend class="field-title">Pour me connecter</legend><?php foreach ($modes as $key => $option): ?><label class="adm-role-choice"><input type="radio" name="login_mode" value="<?= e($key) ?>" <?= $chosenMode === $key ? 'checked' : '' ?>><span><b><?= e($option['label']) ?></b><small><?= e($option['hint']) ?></small></span></label><?php endforeach; ?></fieldset><button class="button primary" type="submit">Enregistrer</button></form>
    <?php endif; ?>
    <?php if ($account['login_mode'] === '2fa'): ?><?= $secureForm('new_recovery_codes') ?><p class="muted-block"><?= $recoveryLeft ?> code(s) de secours restant(s).</p><button class="button secondary" type="submit">Créer de nouveaux codes de secours</button></form><?php endif; ?>
    <?php endif; ?>
</section>

<section class="panel profile-themes profile-themes-card" id="themes">
    <div class="profile-themes-heading"><div><span class="eyebrow">Personnalisation</span><h2>Choisissez votre ambiance</h2><p>Votre thème est sauvegardé et reste actif sur toutes les pages.</p></div><div class="profile-theme-current"><span>Thème actif</span><strong><?= e($currentThemeName) ?></strong></div></div>
    <div class="theme-grid"><?php foreach (THEMES + ($customTheme !== '' ? [$customTheme => ['name' => 'Mon thème', 'description' => 'Vos propres couleurs', 'colors' => $customTheme]] : []) as $themeId => $option): ?><form method="post" action="<?= e(route_url('action')) ?>" class="theme-card-form"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="toggle_theme"><input type="hidden" name="theme" value="<?= e($themeId) ?>"><input type="hidden" name="return_to" value="<?= e(route_url('profile', [], 'themes')) ?>"><button class="theme-card <?= $currentTheme === $themeId ? 'selected' : '' ?>" type="submit"><?= theme_preview($option['colors']) ?><span class="theme-card-copy"><strong><?= e($option['name']) ?></strong><small><?= e($option['description']) ?></small></span><?php if ($currentTheme === $themeId): ?><span class="theme-check" aria-label="Thème actif"><?= icon('check') ?></span><?php endif; ?></button></form><?php endforeach; ?></div>
    <form method="post" action="<?= e(route_url('action')) ?>" class="theme-own" id="mon-theme" data-theme-editor>
            <h3>Créer mon thème</h3><p>Choisissez cinq couleurs : toute la page change pendant que vous réglez. Atlas adapte les textes pour qu’ils restent lisibles. Si le fond est clair et les cartes sombres, ou l’inverse, le fond se rapproche des cartes.</p>
            <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save_theme">
            <label class="theme-start">Partir d’un thème<select data-theme-start><option value="">Choisir…</option><?php foreach (THEMES as $option): ?><option value="<?= e($option['colors']) ?>"><?= e($option['name']) ?></option><?php endforeach; ?></select></label>
            <div class="theme-parts"><?php foreach (array_keys(THEME_PARTS) as $index => $part): ?><label class="theme-part"><input type="color" data-live-color name="color_<?= e($part) ?>" value="#<?= e($ownColors[$index]) ?>"><span><b><?= e(THEME_PARTS[$part]) ?></b><code>#<?= e($ownColors[$index]) ?></code></span></label><?php endforeach; ?></div>
            <div class="theme-own-actions"><button class="button primary" type="submit">Enregistrer et utiliser</button><button class="button secondary" type="button" data-theme-cancel>Annuler</button></div>
    </form>
</section>
<?php
$activityStmt = db()->prepare("SELECT * FROM (SELECT e.text, e.created_at, t.id AS task_id, t.title, t.project_id, 'event' AS kind FROM card_events e JOIN tasks t ON t.id = e.task_id WHERE e.user_id = ? UNION ALL SELECT c.body AS text, c.created_at, t.id AS task_id, t.title, t.project_id, 'comment' AS kind FROM comments c JOIN tasks t ON t.id = c.task_id WHERE c.user_id = ?) a ORDER BY created_at DESC LIMIT 30");
$activityStmt->execute([$user['id'], $user['id']]);
$activity = array_values(array_filter($activityStmt->fetchAll(), static fn(array $row): bool => (bool)project_access((int)$row['project_id'], (int)$user['id'])));
?>
<section class="panel profile-activity" id="activite">
    <div class="profile-card-heading"><div class="profile-card-icon"><?= icon('activity') ?></div><div><span class="eyebrow">Historique</span><h2>Activité</h2><p>Vos 30 dernières actions sur les cartes.</p></div></div>
    <?php if (!$activity): ?><p class="muted-block">Aucune activité pour l’instant.</p><?php endif; ?>
    <ul class="activity-list"><?php foreach ($activity as $row): ?><li><span class="avatar avatar-sm"><?= avatar_face($user['name'], $user['avatar']) ?></span><div><p><b><?= e($user['name']) ?></b> <?= $row['kind'] === 'comment' ? 'a commenté' : e($row['text']) ?> sur <a href="<?= e(route_url('', ['project' => (int)$row['project_id']], 'card-' . (int)$row['task_id'])) ?>"><?= e($row['title']) ?></a></p><?php if ($row['kind'] === 'comment'): ?><blockquote><?= e(text_substr($row['text'], 0, 240)) ?></blockquote><?php endif; ?><small><?= e(format_datetime($row['created_at'])) ?></small></div></li><?php endforeach; ?></ul>
</section>
<?php layout_end(); ?>