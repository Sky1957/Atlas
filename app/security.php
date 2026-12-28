<?php
declare(strict_types=1);
// Réglages de sécurité du panel admin. Chargé par config.php avant l'ouverture de la session : la base n'est pas encore disponible ici.
// Chaque réglage n'accepte que les choix listés : aucune protection ne peut donc être coupée depuis le site.

const SECURITY_SETTINGS = [
    'require_2fa' => ['label' => 'A2F obligatoire', 'hint' => 'Les comptes concernés la règlent avant de continuer.', 'default' => 'off', 'options' => ['off' => 'Non, au choix de chacun', 'admins' => 'Pour les administrateurs', 'all' => 'Pour tout le monde']],
    'allow_code' => ['label' => 'Connexion par code seul', 'hint' => 'Sinon, ces comptes utilisent leur mot de passe.', 'default' => 'yes', 'options' => ['yes' => 'Autorisée', 'no' => 'Interdite']],
    'password_min' => ['label' => 'Longueur des mots de passe', 'hint' => 'Pour les nouveaux mots de passe.', 'default' => 12, 'options' => [10 => '10 caractères minimum', 12 => '12 caractères minimum', 14 => '14 caractères minimum', 16 => '16 caractères minimum', 20 => '20 caractères minimum']],
    'login_tries' => ['label' => 'Essais avant blocage', 'hint' => 'Mots de passe ou codes refusés.', 'default' => 8, 'options' => [5 => '5 essais', 8 => '8 essais', 10 => '10 essais', 15 => '15 essais']],
    'block_minutes' => ['label' => 'Durée du blocage', 'hint' => 'Comptée depuis chaque essai refusé.', 'default' => 15, 'options' => [15 => '15 minutes', 30 => '30 minutes', 60 => '1 heure']],
    'idle_minutes' => ['label' => 'Déconnexion sans activité', 'hint' => 'Une page de tableau ouverte compte comme une activité.', 'default' => 30, 'options' => [15 => 'Après 15 minutes', 30 => 'Après 30 minutes', 60 => 'Après 1 heure', 120 => 'Après 2 heures', 480 => 'Après 8 heures']],
    'session_hours' => ['label' => 'Durée maximale d’une session', 'hint' => 'Même avec de l’activité.', 'default' => 8, 'options' => [4 => '4 heures', 8 => '8 heures', 12 => '12 heures', 24 => '24 heures', 168 => '7 jours']],
];
const SECURITY_FILE_PREFIX = "<?php exit; ?>\n";

function security_path(): string
{
    return dirname(DB_PATH) . DIRECTORY_SEPARATOR . 'security-config.php';
}

// Réglages actifs. Une valeur absente ou hors de la liste reprend sa valeur par défaut.
function security_settings(bool $reload = false): array
{
    static $settings = null;
    if ($settings !== null && !$reload) return $settings;
    $stored = is_file(security_path()) ? json_decode(substr((string)file_get_contents(security_path()), strlen(SECURITY_FILE_PREFIX)), true) : [];
    $settings = [];
    foreach (SECURITY_SETTINGS as $key => $setting) {
        $value = $stored[$key] ?? null;
        $settings[$key] = in_array($value, array_keys($setting['options']), true) ? $value : $setting['default'];
    }
    return $settings;
}

function security_setting(string $key): string|int
{
    return security_settings()[$key];
}

/* ---------- Sessions ---------- */
// Debian et Ubuntu effacent les sessions du dossier commun après 24 minutes : une durée plus longue demande un dossier à part.
// null = dossier habituel de PHP.
function session_directory(int $idleMinutes): ?string
{
    if ($idleMinutes <= SECURITY_SETTINGS['idle_minutes']['default'] || ini_get('session.save_handler') !== 'files') return null;
    $directory = dirname(DB_PATH) . DIRECTORY_SEPARATOR . 'sessions';
    if (!is_dir($directory)) @mkdir($directory, 0700, true);
    return is_dir($directory) && is_writable($directory) ? $directory : null;
}

function prepare_session_storage(): void
{
    $idle = security_setting('idle_minutes');
    if ($idle <= SECURITY_SETTINGS['idle_minutes']['default']) return;
    ini_set('session.gc_maxlifetime', (string)($idle * 60));
    if (!$directory = session_directory($idle)) return;
    session_save_path($directory);
    ini_set('session.gc_probability', '1');
    ini_set('session.gc_divisor', '100');
}

/* ---------- A2F obligatoire ---------- */
function twofa_required(array $user): bool
{
    if (defined('DISABLE_2FA') && DISABLE_2FA) return false;
    $rule = security_setting('require_2fa');
    return $rule === 'all' || ($rule === 'admins' && $user['role'] === 'admin');
}

// Le compte doit encore régler son A2F : il n'a accès qu'à son profil. Il se connecte toujours, donc personne n'est enfermé dehors.
function twofa_missing(array $user): bool
{
    if (!twofa_required($user)) return false;
    require_once __DIR__ . '/twofa.php';
    $account = login_account('id', (int)$user['id']);
    return !$account || login_mode($account) !== '2fa';
}

/* ---------- Enregistrement ---------- */
// Contrôle et enregistre les réglages envoyés, puis renvoie les choix modifiés : ['password_min' => '14 caractères minimum'].
function security_save(array $user): array
{
    $before = security_settings();
    $settings = [];
    foreach (SECURITY_SETTINGS as $key => $setting) {
        $settings[$key] = null;
        foreach (array_keys($setting['options']) as $option) if ((string)$option === post_string($key, 20)) $settings[$key] = $option;
        if ($settings[$key] === null) throw new RuntimeException('Choix invalide pour « ' . $setting['label'] . ' ».');
    }
    $changed = array_diff_assoc($settings, $before);
    if (!$changed) return [];
    if (isset($changed['require_2fa']) && $settings['require_2fa'] !== 'off') {
        if (defined('DISABLE_2FA') && DISABLE_2FA) throw new RuntimeException('Retirez d’abord DISABLE_2FA du fichier data/local.php : il coupe l’A2F pour tout le monde.');
        if (login_mode(login_account('id', (int)$user['id'])) !== '2fa') throw new RuntimeException('Activez d’abord votre propre A2F dans votre profil, puis rendez-la obligatoire. Rien n’a été enregistré.');
    }
    $files = ini_get('session.save_handler') === 'files';
    $longer = $settings['idle_minutes'] > SECURITY_SETTINGS['idle_minutes']['default'];
    $directory = session_directory($settings['idle_minutes']);
    if ($files && $longer && $directory === null) throw new RuntimeException('Impossible de créer le dossier privé des sessions. Vérifiez que PHP peut écrire dans data/.');

    // Écrit à côté puis renommé : une page ouverte au même moment ne lit jamais un fichier incomplet.
    $temporary = security_path() . '.' . bin2hex(random_bytes(4)) . '.tmp';
    $content = SECURITY_FILE_PREFIX . json_encode($settings, JSON_THROW_ON_ERROR);
    if (@file_put_contents($temporary, $content) !== strlen($content) || !@chmod($temporary, 0600) || !@rename($temporary, security_path())) {
        @unlink($temporary);
        throw new RuntimeException('Impossible d’enregistrer les réglages dans le dossier privé des données.');
    }
    security_settings(true);

    // Les sessions changent de dossier : celle de l'administrateur suit, les autres se reconnectent.
    $current = session_save_path();
    $target = $directory ?? SYSTEM_SESSION_PATH;
    if ($files && $current !== $target) {
        $session = $_SESSION;
        session_destroy();
        session_save_path($target);
        // Le nouvel identifiant n'existe pas encore dans ce dossier : le mode strict le refuserait, pour cette ouverture seulement.
        ini_set('session.use_strict_mode', '0');
        session_id(session_create_id());
        session_start();
        $_SESSION = $session;
    }
    $labels = [];
    foreach ($changed as $key => $value) $labels[$key] = SECURITY_SETTINGS[$key]['options'][$value];
    return $labels;
}

/* ---------- Panel admin ---------- */
function security_admin_section(array $users): void
{
    $settings = security_settings();
    $hidden = static fn(string $action): string => '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '"><input type="hidden" name="action" value="' . $action . '">';
    $actionUrl = e(route_url('action'));
    $without = count(array_filter($users, static fn(array $item): bool => (int)$item['is_active'] === 1 && login_mode($item) !== '2fa'));
    ?>
            <article class="adm-card adm-span-2" id="reglages">
                <div class="adm-card-head"><div><h2>Réglages</h2><p><?= $without ? $without . ' compte(s) actif(s) sans A2F.' : 'Tous les comptes actifs ont l’A2F.' ?></p></div></div>
                <?php if (defined('DISABLE_2FA') && DISABLE_2FA): ?><p class="adm-update-note is-warn">L’A2F est coupée pour tout le monde par <code>DISABLE_2FA</code> dans <code>data/local.php</code>.</p><?php endif; ?>
                <form class="admin-form" method="post" action="<?= $actionUrl ?>"><?= $hidden('save_security') ?>
                    <div class="adm-create-fields"><?php foreach (SECURITY_SETTINGS as $key => $setting): ?>
                        <label><?= e($setting['label']) ?><select name="<?= e($key) ?>"><?php foreach ($setting['options'] as $value => $label): ?><option value="<?= e((string)$value) ?>" <?= $settings[$key] === $value ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select><small><?= e($setting['hint']) ?></small></label><?php endforeach; ?>
                    </div>
                    <button class="button primary" type="submit">Enregistrer</button>
                    <p class="adm-muted">Passer la déconnexion sans activité au-dessus de 30 minutes, ou revenir en dessous, déconnecte une fois les autres personnes.</p>
                </form>
            </article>
            <article class="adm-card adm-span-2">
                <div class="adm-card-head"><div><h2>Appareils connectés</h2><p>Déconnecte tout le monde, sauf vous sur cet appareil. Pour une seule personne, ouvrez son compte dans Utilisateurs.</p></div>
                <form method="post" action="<?= $actionUrl ?>" data-confirm="Déconnecter tous les appareils de tous les comptes ? Vous restez connecté ici."><?= $hidden('logout_sessions') ?><button class="button secondary" type="submit">Déconnecter tout le monde</button></form></div>
            </article>
    <?php
}
