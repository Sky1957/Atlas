<?php
declare(strict_types=1);
if (!defined('ATLAS_ROUTE')) { http_response_code(404); exit; } // Page ouverte seulement par router.php.
require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/mail.php';

// Codes de connexion : par e-mail ou par application d'authentification (TOTP, RFC 6238).
// Chaque compte choisit : mot de passe seul, mot de passe + code (A2F), ou code à la place du mot de passe.

const LOGIN_MODES = [
    'password' => ['label' => 'Mot de passe seul', 'hint' => 'A2F désactivée.'],
    '2fa' => ['label' => 'Mot de passe + code (A2F)', 'hint' => 'Le plus sûr : il faut les deux.'],
    'code' => ['label' => 'Code à la place du mot de passe', 'hint' => 'Le mot de passe reste utilisable en secours.'],
];
const CODE_SECONDS = 600;
const UNLOCK_SECONDS = 600;
const BASE32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

/* ---------- Réglages d'un compte ---------- */
function login_account(string $column, string|int $value): ?array
{
    $stmt = db()->prepare('SELECT * FROM users WHERE ' . ($column === 'id' ? 'id' : 'email') . ' = ? AND is_active = 1 LIMIT 1');
    $stmt->execute([$value]);
    return $stmt->fetch() ?: null;
}

// Moyens d'obtenir un code utilisables maintenant : 'app', 'email'.
function code_methods(array $account): array
{
    return array_keys(array_filter(['app' => !empty($account['totp_secret']), 'email' => (int)$account['twofa_email'] === 1 && mail_settings() !== null]));
}

// Mode réellement appliqué : sans moyen d'obtenir un code, exiger un code fermerait le compte.
function login_mode(array $account): string
{
    if (defined('DISABLE_2FA') && DISABLE_2FA) return 'password';
    if ($account['login_mode'] === 'code' && security_setting('allow_code') === 'no') return 'password';
    return isset(LOGIN_MODES[$account['login_mode']]) && code_methods($account) ? $account['login_mode'] : 'password';
}

// Modes que ce compte peut choisir, selon les réglages de sécurité du panel admin.
function allowed_login_modes(array $account): array
{
    if (twofa_required($account)) return array_intersect_key(LOGIN_MODES, ['2fa' => true]);
    return security_setting('allow_code') === 'no' ? array_diff_key(LOGIN_MODES, ['code' => true]) : LOGIN_MODES;
}

function security_unlocked(): bool
{
    return time() - (int)($_SESSION['security_unlocked_at'] ?? 0) < UNLOCK_SECONDS;
}

/* ---------- Application d'authentification ---------- */
function base32_encode(string $bytes): string
{
    $bits = '';
    foreach (str_split($bytes) as $byte) $bits .= sprintf('%08b', ord($byte));
    return implode('', array_map(static fn(string $chunk): string => BASE32[bindec(str_pad($chunk, 5, '0'))], str_split($bits, 5)));
}

function base32_decode(string $text): string
{
    $bits = '';
    foreach (str_split($text) as $char) $bits .= sprintf('%05b', (int)strpos(BASE32, $char));
    return implode('', array_map(static fn(string $chunk): string => chr((int)bindec($chunk)), str_split(substr($bits, 0, intdiv(strlen($bits), 8) * 8), 8)));
}

function totp_code(string $secret, int $step): string
{
    $hash = hash_hmac('sha1', pack('J', $step), base32_decode($secret), true);
    $number = unpack('N', substr($hash, ord($hash[19]) & 15, 4))[1] & 0x7fffffff;
    return str_pad((string)($number % 1000000), 6, '0', STR_PAD_LEFT);
}

// Période de 30 s à laquelle correspond le code, ou 0. Une période d'écart est acceptée, pour les horloges décalées.
function totp_step(string $secret, string $code): int
{
    $now = intdiv(time(), 30);
    foreach ([$now, $now - 1, $now + 1] as $step) if (hash_equals(totp_code($secret, $step), $code)) return $step;
    return 0;
}

function totp_uri(string $secret, string $email): string
{
    // Le QR code a une taille fixe : une adresse très longue est coupée, elle ne sert que d'étiquette.
    return 'otpauth://totp/' . APP_NAME . ':' . substr(preg_replace('/[^a-z0-9@._+-]/i', '', $email), 0, 50) . '?secret=' . $secret . '&issuer=' . APP_NAME;
}

/* ---------- Limites d'essais ---------- */
// Les essais de code vont dans login_attempts, sous une clé sans adresse, pour partager la limite par IP de login_blocked().
function code_key(string $purpose, string $email): string
{
    return $purpose . ':' . sha1($email);
}

function attempts_since(string $key, int $seconds, bool $successful = false): int
{
    $stmt = db()->prepare('SELECT COUNT(*) FROM login_attempts WHERE email = ? AND successful = ? AND created_at >= ?');
    $stmt->execute([$key, $successful ? 1 : 0, db_datetime(time() - $seconds)]);
    return (int)$stmt->fetchColumn();
}

// Un code n'a que 6 chiffres. Sans mot de passe, la limite est donc par jour ; le mot de passe reste utilisable.
function code_blocked(string $purpose, string $email, string $ip): string
{
    $key = code_key($purpose, $email);
    if (in_array($purpose, ['code', 'reset'], true) && attempts_since($key, 86400) >= 10) return 'Trop de codes incorrects. ' . ($purpose === 'code' ? 'Connectez-vous avec votre mot de passe.' : 'Réessayez demain ou demandez à un administrateur.');
    if (attempts_since($key, 3600) >= 10) return 'Trop de codes incorrects. Réessayez dans une heure.';
    if (login_blocked($key, $ip)) return login_blocked_message('codes incorrects');
    return '';
}

/* ---------- Code par e-mail ---------- */
// Prépare un code en session et rend la fonction qui l'envoie.
function email_code_prepare(array $account, string $purpose, string $ip): callable
{
    $key = code_key('mail-' . $purpose, $account['email']);
    if (attempts_since($key, 900, true) >= 5 || attempts_since($key, 86400, true) >= 20) throw new RuntimeException('Trop de codes demandés. Réessayez plus tard.');
    record_login_attempt($key, $ip, true);
    // Mot de passe oublié : tous les comptes sont concernés, le code est donc plus long (8 chiffres).
    $digits = $purpose === 'reset' ? 8 : 6;
    $code = str_pad((string)random_int(0, 10 ** $digits - 1), $digits, '0', STR_PAD_LEFT);
    $_SESSION['email_code'] = ['hash' => hash('sha256', $code), 'account' => (int)$account['id'], 'email' => $account['email'], 'purpose' => $purpose, 'expires' => time() + CODE_SECONDS];
    $to = $account['email'];
    $mail = [
        'reset' => [
            'title' => 'Choisissez un nouveau mot de passe',
            'intro' => 'Tapez ce code sur la page ouverte dans votre navigateur pour changer le mot de passe de votre compte ' . APP_NAME . '.',
            'note' => 'Ne donnez ce code à personne. Si vous n’avez rien demandé, ignorez cet e-mail : votre mot de passe ne change pas.',
        ],
        '2fa' => [
            'title' => 'Votre code de connexion',
            'intro' => 'Votre mot de passe est accepté. Tapez ce code pour terminer la connexion à ' . APP_NAME . '.',
            'note' => 'Ne donnez ce code à personne. Si ce n’est pas vous, quelqu’un connaît votre mot de passe : changez-le dès maintenant.',
        ],
        'code' => [
            'title' => 'Votre code de connexion',
            'intro' => 'Tapez ce code pour vous connecter à ' . APP_NAME . ' sans mot de passe.',
            'note' => 'Ne donnez ce code à personne. Si vous n’avez rien demandé, ignorez cet e-mail.',
        ],
        'setup' => [
            'title' => 'Activez les codes par e-mail',
            'intro' => 'Tapez ce code dans votre profil ' . APP_NAME . ' pour recevoir vos prochains codes à cette adresse.',
            'note' => 'Ne donnez ce code à personne. Si vous n’avez rien demandé, ignorez cet e-mail.',
        ],
    ][$purpose] + ['code' => $code, 'validity' => 'Valable ' . intdiv(CODE_SECONDS, 60) . ' minutes'];
    return static fn() => mail_send($to, $purpose === 'reset' ? 'Mot de passe oublié' : 'Votre code : ' . $code, $mail);
}

function email_code_valid(array $account, string $purpose, string $code): bool
{
    $sent = $_SESSION['email_code'] ?? null;
    if (!$sent || $sent['account'] !== (int)$account['id'] || $sent['email'] !== $account['email'] || $sent['purpose'] !== $purpose || $sent['expires'] < time()) return false;
    if (!hash_equals($sent['hash'], hash('sha256', $code))) return false;
    unset($_SESSION['email_code']);
    return true;
}

// Si l'A2F peut passer par e-mail, la boîte mail donnerait à la fois le mot de passe et le code :
// il faut alors aussi l'application ou un code de secours. Sinon, l'A2F est demandée à la connexion suivante.
function reset_needs_proof(array $account): bool
{
    return login_mode($account) === '2fa' && in_array('email', code_methods($account), true);
}

/* ---------- Vérification à la connexion ---------- */
// Garde les lettres et les chiffres : un code copié peut contenir des espaces, même insécables, ou un tiret.
function clean_code(string $input): string
{
    return (string)preg_replace('/[^a-z0-9]+/', '', strtolower($input));
}

// Explique un refus. Ne jamais dire ici que le code correspond à une autre heure : cela aiderait à en deviner un futur.
function code_error(string $purpose, ?array $account, string $input): string
{
    // Sans mot de passe, le message est le même pour tous : il ne révèle ni le compte ni son réglage.
    if ($purpose === 'code') return 'Code refusé. Si votre compte demande aussi un mot de passe, revenez à la connexion et tapez-le d’abord. Sinon, attendez le code suivant : chacun ne sert qu’une fois.' . clock_hint();
    if ($purpose === 'reset') return 'Code incorrect ou expiré.';
    $code = clean_code($input);
    if (!$account || !preg_match('/^\d{6}$/', $code) || !in_array('app', code_methods($account), true)) return 'Code incorrect ou expiré.';
    if (totp_step($account['totp_secret'], $code) > 0) return 'Ce code a déjà servi. Attendez que l’application affiche le suivant.';
    return 'Code incorrect ou expiré.' . clock_hint();
}

// Les codes d'une application dépendent de l'heure : la montrer permet de voir une horloge décalée.
function clock_hint(): string
{
    // Heure de Paris écrite en clair : PHP est souvent réglé sur UTC, ce qui ferait croire à une heure d'écart.
    $time = (new DateTimeImmutable('now', new DateTimeZone('Europe/Paris')))->format('H:i:s');
    return ' Heure du serveur : ' . $time . ' (heure de Paris). Avec une application, votre téléphone doit être à la même heure, à 30 secondes près.';
}

// $purpose : 'code' (à la place du mot de passe) ou '2fa' (après le mot de passe, codes de secours acceptés).
function login_code_valid(array $account, string $purpose, string $input): bool
{
    $code = clean_code($input);
    if (preg_match('/^\d{6}$/', $code)) {
        $methods = code_methods($account);
        if (in_array('app', $methods, true) && ($step = totp_step($account['totp_secret'], $code)) > 0) {
            // Un même code ne sert qu'une fois, même si deux requêtes arrivent ensemble.
            $stmt = db()->prepare('UPDATE users SET totp_last_step = ? WHERE id = ? AND totp_last_step < ?');
            $stmt->execute([$step, (int)$account['id'], $step]);
            if ($stmt->rowCount() === 1) return true;
        }
        return in_array('email', $methods, true) && email_code_valid($account, $purpose, $code);
    }
    if ($purpose !== '2fa' || !preg_match('/^[a-f0-9]{10}$/', $code)) return false;
    $stored = (string)$account['recovery_codes'];
    $hashes = json_decode($stored, true) ?: [];
    $left = array_values(array_diff($hashes, [hash('sha256', $code)]));
    if (count($left) === count($hashes)) return false;
    $stmt = db()->prepare('UPDATE users SET recovery_codes = ? WHERE id = ? AND recovery_codes = ?');
    $stmt->execute([json_encode($left), (int)$account['id'], $stored]);
    return $stmt->rowCount() === 1;
}

// 10 codes de 40 bits, montrés une seule fois ; seule leur empreinte est gardée.
function create_recovery_codes(int $userId): void
{
    $codes = array_map(static fn(): string => bin2hex(random_bytes(5)), range(1, 10));
    db()->prepare('UPDATE users SET recovery_codes = ? WHERE id = ?')->execute([json_encode(array_map(static fn(string $code): string => hash('sha256', $code), $codes)), $userId]);
    $_SESSION['new_recovery_codes'] = array_map(static fn(string $code): string => substr($code, 0, 5) . '-' . substr($code, 5), $codes);
}

/* ---------- Actions du profil ---------- */
function twofa_action(string $action, array $user): string
{
    $account = login_account('id', (int)$user['id']);
    $ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    $update = static fn(string $set, array $values = []) => db()->prepare('UPDATE users SET ' . $set . ' WHERE id = ?')->execute([...$values, (int)$account['id']]);
    if ($action === 'unlock_security') {
        if (login_blocked($account['email'], $ip)) throw new RuntimeException(login_blocked_message());
        if (!password_verify(post_secret('current_password'), $account['password_hash'])) {
            record_login_attempt($account['email'], $ip, false);
            throw new RuntimeException('Le mot de passe est incorrect.');
        }
        $_SESSION['security_unlocked_at'] = time();
        return '';
    }
    if (!security_unlocked()) throw new RuntimeException('Tapez d’abord votre mot de passe pour modifier la connexion.');
    $check = static function (callable $valid) use ($account, $ip): void {
        if ($blocked = code_blocked('setup', $account['email'], $ip)) throw new RuntimeException($blocked);
        if ($valid(clean_code(post_string('code', 20)))) return;
        record_login_attempt(code_key('setup', $account['email']), $ip, false);
        throw new RuntimeException('Code incorrect ou expiré.' . (post_string('action', 40) === 'confirm_totp' ? clock_hint() : ''));
    };
    $forgetUnused = static function () use ($account, $update): void {
        $now = login_account('id', (int)$account['id']);
        if (empty($now['totp_secret']) && (int)$now['twofa_email'] !== 1) $update("login_mode = 'password', recovery_codes = NULL");
    };
    $setMode = static function (string $mode) use ($account, $update): void {
        $update('login_mode = ?', [$mode]);
        if ($mode === '2fa' && !json_decode((string)$account['recovery_codes'], true)) create_recovery_codes((int)$account['id']);
    };
    // Si l'A2F est obligatoire, elle démarre dès qu'un moyen d'obtenir un code est ajouté.
    $afterAdding = static function () use ($account, $setMode): string {
        if (twofa_required($account) && $account['login_mode'] !== '2fa') {
            $setMode('2fa');
            return ' Votre A2F est active.';
        }
        return $account['login_mode'] === 'password' ? ' Choisissez maintenant comment vous connecter.' : '';
    };
    switch ($action) {
        case 'save_login_mode':
            $mode = post_string('login_mode', 20);
            if (!isset(LOGIN_MODES[$mode])) throw new RuntimeException('Choisissez un mode de connexion.');
            if ($mode !== 'password' && !code_methods($account)) throw new RuntimeException('Ajoutez d’abord une application ou les codes par e-mail.');
            if (!isset(allowed_login_modes($account)[$mode])) throw new RuntimeException('Un administrateur a interdit ce mode de connexion.');
            $setMode($mode);
            return 'Connexion : ' . lcfirst(LOGIN_MODES[$mode]['label']) . '.';
        case 'start_totp':
            $_SESSION['new_totp_secret'] = base32_encode(random_bytes(20));
            return '';
        case 'confirm_totp':
            $secret = (string)($_SESSION['new_totp_secret'] ?? '');
            if ($secret === '') throw new RuntimeException('Recommencez l’ajout de l’application.');
            $check(static fn(string $code): bool => totp_step($secret, $code) > 0);
            $update('totp_secret = ?, totp_last_step = 0', [$secret]);
            unset($_SESSION['new_totp_secret']);
            return 'Application ajoutée.' . $afterAdding();
        case 'cancel_setup':
            unset($_SESSION['new_totp_secret'], $_SESSION['email_code']);
            return '';
        case 'remove_totp':
            $update('totp_secret = NULL');
            $forgetUnused();
            return 'Application retirée.';
        case 'start_email_codes':
            email_code_prepare($account, 'setup', $ip)();
            return 'Code envoyé à ' . $account['email'] . '.';
        case 'confirm_email_codes':
            $check(static fn(string $code): bool => email_code_valid($account, 'setup', $code));
            $update('twofa_email = 1');
            return 'Codes par e-mail activés.' . $afterAdding();
        case 'remove_email_codes':
            $update('twofa_email = 0');
            $forgetUnused();
            return 'Codes par e-mail désactivés.';
        case 'new_recovery_codes':
            create_recovery_codes((int)$account['id']);
            return 'Les anciens codes de secours ne marchent plus.';
    }
    throw new RuntimeException('Action inconnue.');
}

/* ---------- QR code ---------- */
// QR code de version 6, correction L : une seule taille suffit (134 caractères au plus), sans bibliothèque externe.
function qr_svg(string $text): string
{
    if (strlen($text) > 134) throw new LengthException('Texte trop long pour le QR code.');
    $size = 41;
    // Données : mode octet, longueur, texte, fin, puis remplissage jusqu'à 136 octets.
    $bits = '0100' . sprintf('%08b', strlen($text));
    foreach (str_split($text) as $char) $bits .= sprintf('%08b', ord($char));
    $bytes = array_map('bindec', str_split(str_pad($bits . '0000', (int)ceil((strlen($bits) + 4) / 8) * 8, '0'), 8));
    for ($i = 0; count($bytes) < 136; $i++) $bytes[] = $i % 2 ? 17 : 236;

    // Correction d'erreurs de Reed-Solomon : 2 blocs de 68 octets, 18 octets de contrôle chacun.
    $multiply = static function (int $a, int $b): int {
        for ($product = 0; $b > 0; $b >>= 1) {
            if ($b & 1) $product ^= $a;
            $a = $a << 1 ^ ($a & 128 ? 285 : 0);
        }
        return $product;
    };
    $generator = [1];
    for ($i = 0, $root = 1; $i < 18; $i++, $root = $multiply($root, 2)) {
        $generator[] = 0;
        for ($j = count($generator) - 1; $j > 0; $j--) $generator[$j] ^= $multiply($generator[$j - 1], $root);
    }
    $blocks = array_chunk($bytes, 68);
    $checks = [];
    foreach ($blocks as $block) {
        $rest = array_merge($block, array_fill(0, 18, 0));
        for ($i = 0; $i < 68; $i++) {
            $factor = $rest[$i];
            foreach ($generator as $j => $coefficient) $rest[$i + $j] ^= $multiply($coefficient, $factor);
        }
        $checks[] = array_slice($rest, 68);
    }
    $stream = '';
    foreach ([$blocks, $checks] as $parts) foreach (array_keys($parts[0]) as $i) foreach ($parts as $part) $stream .= sprintf('%08b', $part[$i]);
    $stream .= '0000000';

    // Motifs fixes : trois repères, un alignement, deux lignes de synchronisation, format.
    $grid = [];
    foreach ([[0, 0], [0, $size - 7], [$size - 7, 0]] as [$top, $left]) {
        for ($y = -1; $y <= 7; $y++) for ($x = -1; $x <= 7; $x++) {
            if ($top + $y < 0 || $left + $x < 0 || $top + $y >= $size || $left + $x >= $size) continue;
            $ring = max(abs($y - 3), abs($x - 3));
            $grid[$top + $y][$left + $x] = $ring !== 2 && $ring !== 4;
        }
    }
    for ($y = -2; $y <= 2; $y++) for ($x = -2; $x <= 2; $x++) $grid[34 + $y][34 + $x] = max(abs($y), abs($x)) !== 1;
    for ($i = 8; $i < $size - 8; $i++) $grid[6][$i] = $grid[$i][6] = $i % 2 === 0;
    $grid[$size - 8][8] = true;
    // Format « correction L, masque 0 », déjà protégé par son propre contrôle, écrit deux fois.
    foreach (str_split('111011111000100') as $i => $bit) {
        [$y, $x] = $i < 6 ? [8, $i] : ($i < 8 ? [8, $i + 1] : ($i === 8 ? [7, 8] : [14 - $i, 8]));
        $grid[$y][$x] = $bit === '1';
        [$y, $x] = $i < 7 ? [$size - 1 - $i, 8] : [8, $size - 15 + $i];
        $grid[$y][$x] = $bit === '1';
    }
    // Données, par colonnes doubles de droite à gauche, en montant puis en descendant.
    $position = 0;
    for ($right = $size - 1, $up = true; $right > 0; $right -= 2, $up = !$up) {
        if ($right === 6) $right--;
        for ($i = 0; $i < $size; $i++) {
            $y = $up ? $size - 1 - $i : $i;
            foreach ([$right, $right - 1] as $x) {
                if (isset($grid[$y][$x])) continue;
                $grid[$y][$x] = ($stream[$position++] === '1') !== (($y + $x) % 2 === 0);
            }
        }
    }
    $path = '';
    foreach ($grid as $y => $row) foreach ($row as $x => $dark) if ($dark) $path .= 'M' . ($x + 4) . ' ' . ($y + 4) . 'h1v1h-1z';
    return '<svg class="qr-code" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 49 49" shape-rendering="crispEdges" role="img" aria-label="QR code à scanner avec l’application"><rect width="49" height="49" fill="#fff"/><path d="' . $path . '" fill="#000"/></svg>';
}
